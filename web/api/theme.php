<?php
require_once __DIR__ . '/_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
    exit;
}

$raw = (string) file_get_contents('php://input', false, null, 0, 4097);
if (strlen($raw) > 4096) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
    exit;
}
$input = json_decode($raw, true);
if (!is_array($input)) {
    $input = [];
}
$csrf = (string) ($input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!verifyCSRFToken($csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
    exit;
}

if (portalThemeLocked()) {
    echo json_encode(['success' => false, 'theme' => portalTheme()]);
    exit;
}

$theme = (string) ($input['theme'] ?? 'light');

if (!in_array($theme, ['dark', 'light'], true)) {
    $theme = 'light';
}

$db = getDB();
$stmt = $db->prepare('UPDATE sys_users SET theme_preference = ? WHERE id = ?');
$stmt->execute([$theme, $_SESSION['user_id']]);
$_SESSION['theme'] = $theme;

echo json_encode(['success' => true, 'theme' => $theme]);
