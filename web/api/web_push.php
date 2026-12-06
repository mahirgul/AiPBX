<?php

declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/push/WebPushProvider.php';

use App\Services\Push\WebPushProvider;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
};

$user = getCurrentUser();
$userId = (int)($user['id'] ?? 0);
if (!$userId || !hasModulePermission('my_phone', 'view')) {
    $reply(['success' => false, 'error' => t('api.err_no_permission')], 403);
    return;
}

$extension = preg_replace('/[^0-9A-Za-z_-]/', '', (string)($user['extension'] ?? ''));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    session_abort();
    $enabled = (string)getSystemSetting('push_enabled', '0') === '1'
        && (string)getSystemSetting('push_web_enabled', '0') === '1';
    $publicKey = trim((string)getSystemSetting('push_web_vapid_public', ''));
    if (!$enabled || $publicKey === '') {
        $reply(['success' => true, 'enabled' => false, 'public_key' => '']);
        return;
    }

    $reply([
        'success'    => true,
        'enabled'    => true,
        'public_key' => $publicKey,
    ]);
    return;
}

if ($method !== 'POST') {
    $reply(['success' => false, 'error' => 'Method not allowed'], 405);
    return;
}

$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
if (!is_string($csrf) || !verifyCSRFToken($csrf)) {
    $reply(['success' => false, 'error' => t('common.invalid_csrf')], 403);
    return;
}

$raw = file_get_contents('php://input');
$input = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $_POST;
if (!is_array($input)) {
    $reply(['success' => false, 'error' => 'Invalid JSON payload'], 400);
    return;
}

$action = (string)($input['action'] ?? 'subscribe');
$endpoint = trim((string)($input['endpoint'] ?? ''));
if (!WebPushProvider::isValidEndpoint($endpoint)) {
    $reply(['success' => false, 'error' => 'Invalid HTTPS push endpoint'], 422);
    return;
}
$endpointHash = hash('sha256', $endpoint);

$pdo = getDB();
if ($action === 'unsubscribe') {
    $stmt = $pdo->prepare('DELETE FROM web_push_subscriptions WHERE endpoint_hash = ? AND user_id = ?');
    $stmt->execute([$endpointHash, $userId]);
    $reply(['success' => true, 'subscribed' => false]);
    return;
}

$p256dh = trim((string)($input['p256dh'] ?? ($input['keys']['p256dh'] ?? '')));
$auth = trim((string)($input['auth'] ?? ($input['keys']['auth'] ?? '')));
if ($p256dh === '' || $auth === '' || strlen($p256dh) > 250 || strlen($auth) > 250) {
    $reply(['success' => false, 'error' => 'Missing subscription keys'], 422);
    return;
}

$ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);
$stmt = $pdo->prepare(
    'INSERT INTO web_push_subscriptions (user_id, extension, endpoint, endpoint_hash, p256dh, auth, user_agent, last_error, last_seen_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NOW())
     ON DUPLICATE KEY UPDATE
       user_id = VALUES(user_id),
       extension = VALUES(extension),
       endpoint = VALUES(endpoint),
       p256dh = VALUES(p256dh),
       auth = VALUES(auth),
       user_agent = VALUES(user_agent),
       last_error = NULL,
       last_seen_at = NOW()'
);
$stmt->execute([$userId, $extension, $endpoint, $endpointHash, $p256dh, $auth, $ua]);

$reply(['success' => true, 'subscribed' => true]);
