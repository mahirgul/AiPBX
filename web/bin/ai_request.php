#!/usr/bin/env php
<?php
/**
 * Started by the dialplan of a voice-requests AI application after the call
 * has left the AI service (src/sync/SyncAiApps.php), in the background:
 * reads the call's result from the local AI service, writes it to the request
 * log (ai_requests) and, when the recognised request has an e-mail address,
 * sends the "AI request" mail with the caller's recording attached.
 *
 * Usage: ai_request.php <app id> <call uuid> <dialplan key> [<caller name, URI-encoded>]
 * (The dialplan passes the name through URIENCODE, so nothing reaches the
 * shell of System() but letters, digits and %.)
 * Runs as the asterisk user, which cannot read the API token: the service
 * accepts the dialplan key for this call's details.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/ai/AiAppService.php';
require_once dirname(__DIR__) . '/src/services/ai/AiRequestIngestService.php';
require_once dirname(__DIR__) . '/src/internal_dispatch.php';

$appId = (int) ($argv[1] ?? 0);
$uuid = strtolower((string) ($argv[2] ?? ''));
$key = strtolower((string) ($argv[3] ?? ''));
if ($appId <= 0 || !preg_match('/^[0-9a-f-]{36}$/D', $uuid) || ($key !== '' && !preg_match('/^[0-9a-f]{64}$/D', $key))) {
    fwrite(STDERR, "usage: ai_request.php <app id> <uuid> [key]\n");
    exit(2);
}

// Keep secrets out of /proc/cmdline: when run as asterisk without an explicit key,
// delegate to the signed www-data internal dispatcher instead of passing dialplanKey in argv.
if ($key === '') {
    if (internalDispatchIsPortalUser()) {
        $key = strtolower(trim(AiAppService::dialplanKey()));
        if (!preg_match('/^[0-9a-f]{64}$/D', $key)) {
            fwrite(STDERR, "ai_request: dialplan key unavailable\n");
            exit(0);
        }
    } else {
        $resp = internalDispatchCall('ai_request_log', ['app_id' => $appId, 'uuid' => $uuid], 30);
        if ($resp === null || empty($resp['ok'])) {
            fwrite(STDERR, "ai_request: internal dispatch failed for {$uuid}\n");
        }
        exit(0);
    }
}

try {
    AiRequestIngestService::ingestFinishedCall(
        $appId,
        $uuid,
        $key,
        static function (string $err): void {
            fwrite(STDERR, "ai_request: {$err}\n");
        }
    );
} catch (\Throwable $e) {
    fwrite(STDERR, 'ai_request: ' . $e->getMessage() . "\n");
}
