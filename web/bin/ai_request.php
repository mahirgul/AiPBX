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
require_once dirname(__DIR__) . '/src/services/MailTemplateService.php';
require_once dirname(__DIR__) . '/src/services/PrivacyService.php';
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

$get = function (string $path) use ($key): array {
    $ch = curl_init('http://127.0.0.1:8790' . $path . (str_contains($path, '?') ? '&' : '?') . 'key=' . $key);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROXY => '']);
    $body = curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
};

try {
    $app = AiAppService::get($appId);
    if ($app === null) {
        exit(0);
    }
    $status = 0;
    $body = '';
    for ($try = 0; $try < 10; $try++) {
        [$status, $body] = $get('/v1/calls/' . $uuid);
        if ($status !== 404) {
            break;
        }
        usleep(500000);
    }
    $call = $status === 200 ? json_decode($body, true) : null;
    if (!is_array($call)) {
        fwrite(STDERR, "ai_request: no result for {$uuid} (HTTP {$status})\n");
        exit(0);
    }
    $intentId = (string) ($call['intent'] ?? '');
    $intent = null;
    $cfg = AiAppService::config($app);
    foreach ($cfg['intents'] ?? [] as $i) {
        if ($i['id'] === $intentId) {
            $intent = $i;
        }
    }
    $builtin = ($app['app_type'] ?? '') === AiAppService::BUILTIN_AGENT;
    if ($intent === null && $builtin && $intentId !== '') {
        foreach ($cfg['transfers'] ?? [] as $t) {
            if (($t['id'] ?? '') === $intentId) {
                $intent = ['id' => $intentId, 'name' => (string) ($t['usage'] ?? $intentId)];
                break;
            }
        }
    }
    $transcript = PrivacyService::redactTranscriptIfEnabled(AiAppService::callText($call, $builtin, MailTemplateService::systemLanguage()));
    $caller = mb_substr((string) ($call['caller'] ?? ''), 0, 40);
    $callerName = mb_substr((string) ($call['caller_name'] ?? ''), 0, 80);
    $result = preg_replace('/[^a-z_]/', '', (string) ($call['result'] ?? '')) ?? '';
    $turns = count(array_filter((array) ($call['conversation'] ?? []), static fn ($t) => is_array($t) && ($t['role'] ?? '') === 'caller'))
        ?: count(array_filter(array_map('strval', (array) ($call['transcripts'] ?? []))));
    getDB()->prepare('INSERT IGNORE INTO ai_requests (app_id, call_uuid, caller, caller_name, intent_id, intent_name, transcript, score, result, turns)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$appId, $uuid, $caller, $callerName, $intent ? $intentId : 'none',
                   $intent['name'] ?? '', $transcript, (float) ($call['score'] ?? 0), substr($result, 0, 20), min(255, $turns)]);

    if ($builtin && $caller !== '' && $transcript !== '') {
        try {
            $memLang = (string) ($cfg['stt_lang'] ?? MailTemplateService::systemLanguage());
            if (internalDispatchIsPortalUser()) {
                require_once dirname(__DIR__) . '/src/services/ai/AiMemoryService.php';
                if (AiMemoryService::isEnabled()) {
                    AiMemoryService::extractAndStore('caller', $caller, $transcript, 'ai_call:' . $uuid, $memLang);
                }
            } else {
                $resp = internalDispatchCall('ai_memory', [
                    'entity_type' => 'caller',
                    'entity_key' => $caller,
                    'transcript' => $transcript,
                    'source' => 'ai_call:' . $uuid,
                    'lang' => $memLang,
                ], 30);
                if ($resp === null || empty($resp['ok'])) {
                    fwrite(STDERR, "ai_request: memory dispatch failed\n");
                }
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'ai_request: memory extract failed: ' . $e->getMessage() . "\n");
        }
    }

    $to = (string) ($intent['email'] ?? '');
    if ($to === '' && $builtin) {                                  // the agent's "send each call to" address
        $to = (string) (AiAppService::config($app)['summary_email'] ?? '');
    }
    if ($to !== '') {
        $attachments = [];
        $tmp = null;
        try {
            if (!empty($call['audio'])) {
                [$st, $wav] = $get('/v1/calls/' . $uuid . '/audio');
                if ($st === 200 && str_starts_with($wav, 'RIFF')) {
                    $tmp = tempnam(sys_get_temp_dir(), 'aireq');
                    if ($tmp !== false) {
                        @chmod($tmp, 0600);
                        file_put_contents($tmp, $wav);
                        $attachments[] = ['path' => $tmp, 'name' => 'request-' . date('Ymd-His') . '.wav', 'type' => 'audio/wav'];
                    } else {
                        $tmp = null;
                    }
                }
            }
            $lang = MailTemplateService::systemLanguage();
            $domain = getSystemSetting('pjsip_external_domain', '') ?: portalEnv('PORTAL_DOMAIN', gethostname() ?: 'localhost');
            $res = MailTemplateService::send('ai_request', $to, $lang, [
                'request' => $intent['name'] ?? (string) $app['title'], 'caller' => trim($callerName . ' ' . $caller), 'caller_name' => $callerName,
                'caller_number' => $caller, 'transcript' => $transcript !== '' ? $transcript : '—', 'app' => (string) $app['title'],
                'date' => formatDateTime(), 'portal_link' => 'https://' . $domain . '/ai-agent',
            ], [], $attachments);
            if (!empty($res['success'])) {
                getDB()->prepare('UPDATE ai_requests SET mail_sent = 1 WHERE call_uuid = ?')->execute([$uuid]);
            } else {
                fwrite(STDERR, 'ai_request: mail failed: ' . ($res['error'] ?? '?') . "\n");
            }
        } finally {
            if ($tmp) {
                @unlink($tmp);
            }
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'ai_request: ' . $e->getMessage() . "\n");
}
