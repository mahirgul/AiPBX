<?php
/**
 * Local-only internal dispatcher executed under Apache (`www-data`) for
 * Asterisk-triggered CLI scripts (`bin/feature_code_action.php`,
 * `bin/push_dispatcher.php`, `bin/voicemail_notify.php`, `bin/ai_request.php`)
 * that run as user `asterisk` and cannot read `www-data` secrets or write
 * generated Asterisk configs.
 */

declare(strict_types=1);

if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}

require_once __DIR__ . '/../src/core/LoopbackAuth.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/internal_dispatch.php';

header('Content-Type: application/json; charset=utf-8');

$token = (string) ($_SERVER['HTTP_X_AIPBX_INTERNAL'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !LoopbackAuth::isStrictLoopback()) {
    http_response_code(403);
    echo '{"ok":false}';
    exit;
}

try {
    $expected = internalDispatchToken();
} catch (\Throwable $e) {
    http_response_code(500);
    echo '{"ok":false}';
    exit;
}

if (!hash_equals($expected, $token)) {
    http_response_code(403);
    echo '{"ok":false}';
    exit;
}

$raw = (string) file_get_contents('php://input', false, null, 0, 65537);
if (strlen($raw) > 65536) {
    http_response_code(413);
    echo '{"ok":false,"error":"payload_too_large"}';
    exit;
}
$req = json_decode($raw, true);
if (!is_array($req)) {
    http_response_code(400);
    echo '{"ok":false,"error":"invalid_json"}';
    exit;
}

$action = (string) ($req['action'] ?? '');
$payload = is_array($req['payload'] ?? null) ? $req['payload'] : [];

try {
    switch ($action) {
        case 'push':
            $ext = preg_replace('/[^0-9]/', '', (string) ($payload['ext'] ?? ''));
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $pushAction = (string) ($data['action'] ?? '');
            $allowedPushActions = ['incoming_call', 'voicemail', 'new_message', 'external_message', 'group_created', 'group_member_added'];
            if ($ext === '' || !in_array($pushAction, $allowedPushActions, true)) {
                http_response_code(400);
                echo '{"ok":false,"error":"invalid_push"}';
                exit;
            }
            $allowedKeys = [
                'action', 'caller_id', 'caller_name', 'timestamp', 'title', 'body',
                'caller', 'duration', 'new_count', 'text',
                'conversation_id', 'sender_ext', 'sender_name', 'msg_id', 'msg_type',
                'conversation_type', 'group_title', 'system_event', 'call_id', 'call_video',
                'channel', 'thread_id', 'external_channel', 'external_thread_id', 'app_slug', 'app_focus',
            ];
            $cleanData = [];
            foreach ($allowedKeys as $k) {
                if (isset($data[$k]) && (is_string($data[$k]) || is_numeric($data[$k]))) {
                    $val = str_replace("\0", '', (string) $data[$k]);
                    $cleanData[$k] = mb_substr($val, 0, 1000);
                }
            }
            require_once __DIR__ . '/../src/services/push/PushService.php';
            if (!\App\Services\Push\PushService::isEnabled()) {
                echo json_encode(['ok' => true, 'disabled' => true], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $provider = \App\Services\Push\PushService::getProvider();
            if (!$provider->isConfigured()) {
                echo json_encode(['ok' => true, 'disabled' => true], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $result = $provider->sendToExtension($ext, $cleanData);
            if ((int) ($result['failed'] ?? 0) > 0) {
                $errSummary = implode('; ', array_slice(array_map('strval', (array) ($result['errors'] ?? [])), 0, 3));
                error_log('internal_dispatch [push] ext=' . $ext . ' action=' . $pushAction
                    . ' delivered=' . (int) ($result['delivered'] ?? 0)
                    . ' failed=' . (int) ($result['failed'] ?? 0)
                    . ($errSummary !== '' ? ' errors=' . mb_substr($errSummary, 0, 300) : ''));
            }
            echo json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_UNICODE);
            exit;

        case 'ai_memory':
            $entityType = (string) ($payload['entity_type'] ?? '');
            $entityKey = mb_substr(trim((string) ($payload['entity_key'] ?? '')), 0, 40);
            $transcript = mb_substr((string) ($payload['transcript'] ?? ''), 0, 32000);
            $source = (string) ($payload['source'] ?? '');
            $lang = preg_replace('/[^a-z]/', '', strtolower((string) ($payload['lang'] ?? 'tr'))) ?: 'tr';
            if ($entityType !== 'caller' || $entityKey === '' || $transcript === '' || !preg_match('/^ai_call:[0-9a-f-]{36}$/D', $source)) {
                http_response_code(400);
                echo '{"ok":false,"error":"invalid_memory"}';
                exit;
            }
            require_once __DIR__ . '/../src/services/ai/AiGateway.php';
            require_once __DIR__ . '/../src/services/ai/AiMemoryService.php';
            if (AiMemoryService::isEnabled()) {
                AiGateway::runAsTrustedMemory(static function () use ($entityType, $entityKey, $transcript, $source, $lang): void {
                    AiMemoryService::extractAndStore($entityType, $entityKey, $transcript, $source, $lang);
                });
            }
            echo '{"ok":true}';
            exit;

        case 'ai_request_log':
            $appId = (int) ($payload['app_id'] ?? 0);
            $uuid = strtolower((string) ($payload['uuid'] ?? ''));
            if ($appId <= 0 || !preg_match('/^[0-9a-f-]{36}$/D', $uuid)) {
                http_response_code(400);
                echo '{"ok":false,"error":"invalid_ai_request"}';
                exit;
            }
            require_once __DIR__ . '/../src/services/ai/AiAppService.php';
            require_once __DIR__ . '/../src/services/ai/AiGateway.php';
            require_once __DIR__ . '/../src/services/ai/AiMemoryService.php';
            require_once __DIR__ . '/../src/services/MailTemplateService.php';
            require_once __DIR__ . '/../src/services/PrivacyService.php';
            $key = strtolower(trim(AiAppService::dialplanKey()));
            $app = AiAppService::get($appId);
            if ($app === null || !preg_match('/^[0-9a-f]{64}$/D', $key)) {
                echo '{"ok":true}';
                exit;
            }
            $getCall = static function (string $path) use ($key): array {
                $ch = curl_init('http://127.0.0.1:8790' . $path . (str_contains($path, '?') ? '&' : '?') . 'key=' . $key);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROXY => '']);
                $body = curl_exec($ch);
                return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
            };
            $status = 0;
            $body = '';
            for ($try = 0; $try < 10; $try++) {
                [$status, $body] = $getCall('/v1/calls/' . $uuid);
                if ($status !== 404) {
                    break;
                }
                usleep(500000);
            }
            $call = $status === 200 ? json_decode($body, true) : null;
            if (!is_array($call)) {
                echo '{"ok":true}';
                exit;
            }
            $intentId = (string) ($call['intent'] ?? '');
            $intent = null;
            $cfg = AiAppService::config($app);
            foreach ($cfg['intents'] ?? [] as $i) {
                if (($i['id'] ?? '') === $intentId) {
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
            if ($builtin && $caller !== '' && $transcript !== '' && AiMemoryService::isEnabled()) {
                $memLang = (string) ($cfg['stt_lang'] ?? MailTemplateService::systemLanguage());
                AiGateway::runAsTrustedMemory(static function () use ($caller, $transcript, $uuid, $memLang): void {
                    AiMemoryService::extractAndStore('caller', $caller, $transcript, 'ai_call:' . $uuid, $memLang);
                });
            }
            $to = (string) ($intent['email'] ?? '');
            if ($to === '' && $builtin) {
                $to = (string) ($cfg['summary_email'] ?? '');
            }
            if ($to !== '') {
                $attachments = [];
                $tmp = null;
                try {
                    if (!empty($call['audio'])) {
                        [$st, $wav] = $getCall('/v1/calls/' . $uuid . '/audio');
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
                    }
                } finally {
                    if ($tmp) {
                        @unlink($tmp);
                    }
                }
            }
            echo '{"ok":true}';
            exit;

        case 'sync_general_dialplan':
            require_once __DIR__ . '/../src/sync/SyncGeneralDialplan.php';
            $ok = (bool) syncGeneralDialplan();
            echo json_encode(['ok' => $ok], JSON_UNESCAPED_UNICODE);
            exit;

        default:
            http_response_code(400);
            echo '{"ok":false,"error":"unknown_action"}';
            exit;
    }
} catch (\Throwable $e) {
    error_log('internal_dispatch [' . $action . ']: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'dispatch_failed'], JSON_UNESCAPED_UNICODE);
    exit;
}
