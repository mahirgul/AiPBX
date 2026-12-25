<?php
/**
 * The top bar's bell (administrators): GET lists the open problems and the
 * recent changes, POST action=seen marks them seen for the signed-in user.
 * GET polling is passive so background bell refreshes never keep an idle
 * session alive indefinitely.
 */
define('AIPBX_API_PASSIVE_SESSION', ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/NoticeService.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (!userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
    return;
}
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 8192), true) ?: $_POST;
    if (!verifyCSRFToken((string) ($in['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('pending_sync.msg_csrf_error')]);
        return;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (($in['action'] ?? '') !== 'seen') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
        return;
    }
    NoticeService::markSeen($userId);
    echo json_encode(['success' => true]);
    return;
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
echo json_encode(['success' => true] + NoticeService::forUser($userId));
