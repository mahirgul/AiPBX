<?php
// Returns the SIP credentials of the signed-in user.
// The password needed for the WebRTC softphone registration is no longer
// embedded in the page source; it is handed out only after session + CSRF checks.
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/helpers.php';
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verifyCSRFToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
        exit;
    }
} else {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$canUseWebPhone = (array_diff(userRoles(), ['read_only_admin']) !== [])
    && (hasNonReadOnlyModulePermission('my_phone', 'edit')
        || canOperateOwnCallCenterAgent()
        || hasNonReadOnlyModulePermission('queue_monitor', 'edit'));
if (!$canUseWebPhone) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$db = getDB();
$stmt = $db->prepare('SELECT extension, sip_password, extension_type, is_active, allowed_phone_mode FROM sys_users WHERE id = ?');
$stmt->execute([$userId]);
$user = $stmt->fetch();

if (!$user) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => t('srv_2fa.err_user')]);
    exit;
}

$allowed_modes = parsePhoneModes($user['allowed_phone_mode'] ?? null);
if (($user['extension_type'] ?? '') !== 'sip' || empty($user['is_active']) || !in_array('web', $allowed_modes, true)) {
    echo json_encode([
        'success' => false,
        'disabled' => true,
        'error' => t('api.err_webrtc_disabled')
    ]);
    exit;
}

$webrtc_suffix = getSystemSetting('webrtc_username_suffix', '-webrtc');

// TURN REST API: a user-specific, time-limited credential valid for 1 hour
// (HMAC-SHA1 with the coturn static-auth-secret) — no static TURN password ever
// exists in code/JS; a fresh one is generated before every call.
// A fresh, time-limited TURN credential before every call; no static TURN password exists.
$turn = turnIceServer((string) ($user['extension'] ?? 'guest'));

echo json_encode([
    'success' => true,
    'extension' => $user['extension'] ?? '',
    // Dual endpoint: the WebRTC side's credential username is "<extension><suffix>";
    // the suffix comes from sys_settings; standard SIP devices use "<extension>".
    'sip_username' => ($user['extension'] ?? '') . $webrtc_suffix,
    'sip_password' => $user['sip_password'] ?? '',
    'turn' => $turn
]);
