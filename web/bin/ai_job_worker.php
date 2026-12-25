#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Faz 4: CLI worker for `ai_jobs` (`ai-voicemail` and `ai-call-analysis`).
 *
 * Usage:
 *   php web/bin/ai_job_worker.php --once
 *   php web/bin/ai_job_worker.php [--sleep=2] [--lease=120]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$webRoot = dirname(__DIR__);
require_once $webRoot . '/config.php';
require_once $webRoot . '/src/services/ai/AiJobService.php';
require_once $webRoot . '/src/services/ai/AiGateway.php';
require_once $webRoot . '/src/services/VoicemailAiService.php';
require_once $webRoot . '/src/services/CdrAiService.php';

$cliArgs = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$once = in_array('--once', $cliArgs, true);
$drain = in_array('--drain', $cliArgs, true);
$sleepSeconds = 2;
$leaseSeconds = 120;

foreach ($cliArgs as $arg) {
    if (str_starts_with($arg, '--sleep=')) {
        $sleepSeconds = max(1, (int) substr($arg, 8));
    } elseif (str_starts_with($arg, '--lease=')) {
        $leaseSeconds = max(10, (int) substr($arg, 8));
    }
}

$workerId = (gethostname() ?: 'worker') . ':' . getmypid();
$running = true;

// Prevent overlapping cron `--drain` / daemon runs from piling up.
$lockFp = null;
if (!$once) {
    $lockDir = is_dir('/var/lib/aipbx/sync-locks') && is_writable('/var/lib/aipbx/sync-locks')
        ? '/var/lib/aipbx/sync-locks'
        : sys_get_temp_dir();
    $lockPath = $lockDir . '/aipbx-ai-job-worker.lock';
    if (!is_link($lockPath)) {
        $fp = @fopen($lockPath, 'c+');
        if (is_resource($fp)) {
            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                fclose($fp);
                exit(0);
            }
            $lockFp = $fp;
        }
    }
}

if (!$once && function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $stop = static function () use (&$running): void {
        $running = false;
    };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGINT, $stop);
}

$nonRetryableGatewayCodes = [
    'feature_disabled',
    'permission_denied',
    'policy_blocked',
    'binding_unresolved',
    'provider_auth_failed',
    'budget_exceeded',
    'configuration_changed',
];

$isNonRetryableError = static function (\Throwable $e): bool {
    $code = (int) $e->getCode();
    if (in_array($code, [400, 401, 403, 404], true)) {
        return true;
    }
    $msg = strtolower($e->getMessage());
    return (bool) preg_match('/\b(401|403|404)\b|invalid api key|unauthorized|quota exceeded|budget exceeded|plugin is disabled|blocked by privacy/', $msg);
};

$dispatch = static function (array $job) use ($nonRetryableGatewayCodes, $isNonRetryableError): void {
    $jobId = (int) $job['id'];
    $attempts = max(1, (int) ($job['attempts'] ?? 1));
    $leaseOwner = isset($job['lease_owner']) ? (string) $job['lease_owner'] : null;
    $entityType = (string) ($job['entity_type'] ?? '');
    $feature = (string) ($job['feature'] ?? '');

    try {
        if ($entityType === 'voicemail' || $feature === 'ai_voicemail') {
            $result = VoicemailAiService::processJob($job);
            AiJobService::complete($jobId, $result, $leaseOwner);
        } elseif ($entityType === 'cdr' || $feature === 'ai_call_analysis') {
            $result = CdrAiService::processJob($job);
            $status = (string) ($result['status'] ?? '');
            $reason = (string) ($result['reason'] ?? '');
            if ($status === 'succeeded' || in_array($reason, ['cdr_deleted', 'no_recording', 'empty_transcript'], true)) {
                AiJobService::complete($jobId, $result, $leaseOwner);
            } elseif ($reason !== 'lease_lost') {
                $retryable = !in_array($reason, ['no_binding', 'plugin_disabled', 'cloud_blocked', 'quota_exceeded'], true);
                $backoff = $retryable ? AiJobService::backoffSeconds($attempts) : 0;
                AiJobService::fail($jobId, $reason !== '' ? $reason : 'skipped', $retryable, $leaseOwner, $backoff);
            }
        } else {
            AiJobService::fail($jobId, 'Unsupported job target: ' . $feature . '/' . $entityType, false, $leaseOwner);
        }
    } catch (AiGatewayException $e) {
        $retryable = !in_array($e->errorCode, $nonRetryableGatewayCodes, true);
        $backoff = $retryable ? AiJobService::backoffSeconds($attempts) : 0;
        AiJobService::fail($jobId, $e->getMessage(), $retryable, $leaseOwner, $backoff);
        fwrite(STDERR, "[ai_job_worker] job #{$jobId} gateway error ({$e->errorCode}): {$e->getMessage()}\n");
    } catch (\Throwable $e) {
        $retryable = !$isNonRetryableError($e);
        $backoff = $retryable ? AiJobService::backoffSeconds($attempts) : 0;
        AiJobService::fail($jobId, $e->getMessage(), $retryable, $leaseOwner, $backoff);
        fwrite(STDERR, "[ai_job_worker] job #{$jobId} error: {$e->getMessage()}\n");
    }
};

try {
    AiJobService::recoverStaleLeases();
} catch (\Throwable $e) {
    fwrite(STDERR, '[ai_job_worker] recoverStaleLeases warning: ' . $e->getMessage() . "\n");
}

if ($once) {
    $job = AiJobService::claimNext($workerId, $leaseSeconds);
    if ($job !== null) {
        $dispatch($job);
    }
    exit(0);
}

if ($drain) {
    for ($i = 0; $i < 25; $i++) {
        $job = AiJobService::claimNext($workerId, $leaseSeconds);
        if ($job === null) {
            break;
        }
        $dispatch($job);
    }
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
    exit(0);
}

$lastRecoveryAt = time();
$processed = 0;
$maxDaemonJobs = 500;
$maxMemoryBytes = 256 * 1024 * 1024;
while ($running && $processed < $maxDaemonJobs && memory_get_usage(true) < $maxMemoryBytes) {
    if ((time() - $lastRecoveryAt) >= 30) {
        try {
            AiJobService::recoverStaleLeases();
        } catch (\Throwable $e) {
            fwrite(STDERR, '[ai_job_worker] recoverStaleLeases warning: ' . $e->getMessage() . "\n");
        }
        $lastRecoveryAt = time();
    }

    $job = AiJobService::claimNext($workerId, $leaseSeconds);
    if ($job !== null) {
        $dispatch($job);
        $processed++;
        continue;
    }

    sleep($sleepSeconds);
}

if (is_resource($lockFp)) {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
exit(0);
