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
                'action', 'caller_id', 'caller_name', 'timestamp', 'title', 'body', 'badge',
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
            if (!isset($cleanData['badge']) && \App\Services\Push\PushService::resolvedApnsMode() !== 'none') {
                require_once __DIR__ . '/../src/services/push/PushBadgeService.php';
                if (\App\Services\Push\PushBadgeService::hasActiveApnsDevice($ext)) {
                    $badge = \App\Services\Push\PushBadgeService::badgeForAlertAction($ext, $pushAction, $cleanData);
                    if ($badge !== null) {
                        $cleanData['badge'] = (string) $badge;
                    }
                }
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
            require_once __DIR__ . '/../src/services/ai/AiRequestIngestService.php';
            AiRequestIngestService::ingestFinishedCall($appId, $uuid);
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
