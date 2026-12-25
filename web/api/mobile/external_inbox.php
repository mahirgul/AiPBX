<?php
/**
 * Mobile External Inbox API (Bearer-authenticated).
 *
 * Bridges mobile clients to all enabled external messaging plugins that declare
 * `hooks.mobile_inbox: true` and ship `user/mobile_inbox.php` (WhatsApp,
 * Telegram, Messenger, SMS, or future community inbox plugins).
 *
 *   GET  ?op=list[&channel=<slug>]
 *   GET  ?op=thread&channel=<slug>&thread_id=<id>[&before=<msg_id>]
 *   GET  ?op=templates&channel=<slug>&account_id=<id>
 *   GET  ?op=attachment&channel=<slug>&media_id=<id>
 *   POST (JSON or multipart/form-data) op=send | op=action
 */
require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, POST, OPTIONS');

require_once __DIR__ . '/../../src/helpers.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/services/MobileExternalInboxService.php';

$user = requireMobileAuth();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    $op = trim((string) ($_GET['op'] ?? 'list'));
    if ($op === 'channels') {
        mobileJson([
            'success'  => true,
            'channels' => MobileExternalInboxService::visibleChannels($user),
        ]);
    }
    if ($op === 'list') {
        $channelFilter = isset($_GET['channel']) ? trim((string) $_GET['channel']) : null;
        $data = MobileExternalInboxService::listThreads($user, $channelFilter);
        mobileJson(['success' => true] + $data);
    }
    $channel = trim((string) ($_GET['channel'] ?? ''));
    $res = MobileExternalInboxService::dispatch($user, $channel, $op, $_GET, null);
    if ($op === 'attachment' && isset($res['binary'])) {
        $bin = $res['binary'];
        header('Content-Type: ' . $bin['mime']);
        header('Content-Disposition: attachment; filename="' . $bin['name'] . '"');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: no-store, private');
        echo $bin['data'];
        exit;
    }
    mobileJson($res['payload'] ?? ['success' => false, 'error' => 'Invalid response.'], $res['status']);
}

if ($method === 'POST') {
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $params = mobileInput();
    } else {
        $params = $_POST;
    }
    $op = trim((string) ($params['op'] ?? ''));
    $channel = trim((string) ($params['channel'] ?? ''));
    $upload = is_array($_FILES['attachment'] ?? null) ? $_FILES['attachment'] : null;

    $res = MobileExternalInboxService::dispatch($user, $channel, $op, $params, $upload);
    mobileJson($res['payload'] ?? ['success' => false, 'error' => 'Invalid response.'], $res['status']);
}

mobileError('Method not allowed.', 405);
