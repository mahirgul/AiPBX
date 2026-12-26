<?php
/**
 * Web QR Code Generator & Status Check API
 * Generates the mobile pairing QR code of the user signed in on the My Phone
 * screen and checks the state once the mobile app has read it.
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/QrLoginService.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => t('api.err_login_required')], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = trim($_REQUEST['action'] ?? 'generate');
$sessionUserId = (int) $_SESSION['user_id'];
$isAdmin = userHasRole('admin');

if ($action === 'generate') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => t('api.err_post_only')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verifyCSRFToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $targetUserId = isset($_POST['user_id']) && (int) $_POST['user_id'] > 0 ? (int) $_POST['user_id'] : $sessionUserId;
    if ($targetUserId !== $sessionUserId && !$isAdmin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('auth.permission_denied')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($targetUserId === $sessionUserId && !$isAdmin && (array_diff(userRoles(), ['read_only_admin']) === [] || !hasModulePermission('my_phone', 'view'))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('auth.permission_denied')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $isAdminModal = $isAdmin && isset($_POST['user_id']) && (int) $_POST['user_id'] > 0;
    $res = QrLoginService::generateQr($targetUserId, 600, $isAdminModal ? 'admin_qr' : 'screen');
    if (!$res['success']) {
        http_response_code(400);
    } elseif ($targetUserId !== $sessionUserId && function_exists('writeAuditLog')) {
        writeAuditLog('security', 'user_account', (string) $targetUserId, "Admin issued mobile pairing QR for user #{$targetUserId}", 'create', $sessionUserId);
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
} elseif ($action === 'email_qr') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => t('api.err_post_only')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verifyCSRFToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('auth.permission_denied')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $targetUserId = (int) ($_POST['user_id'] ?? 0);
    $recipient = trim((string) ($_POST['recipient'] ?? 'user'));
    if ($targetUserId <= 0 || !in_array($recipient, ['admin', 'user'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $lookupId = $recipient === 'admin' ? $sessionUserId : $targetUserId;
    $st = getDB()->prepare('SELECT email, language_preference FROM sys_users WHERE id = ? LIMIT 1');
    $st->execute([$lookupId]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $toEmail = trim((string) ($row['email'] ?? ''));
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t($recipient === 'admin' ? 'system_users.qr_admin_no_email' : 'system_users.qr_user_no_email')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $lang = (string) ($row['language_preference'] ?? (function_exists('getUserLanguage') ? getUserLanguage() : 'en'));
    $res = QrLoginService::emailQrTo($targetUserId, $toEmail, $lang);
    if (empty($res['success'])) {
        http_response_code(400);
    } elseif (function_exists('writeAuditLog')) {
        writeAuditLog('security', 'user_account', (string) $targetUserId, "Admin emailed mobile pairing QR for user #{$targetUserId} to {$recipient}", 'mail_sent', $sessionUserId);
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
} elseif ($action === 'status') {
    $token = trim($_REQUEST['token'] ?? '');
    if (empty($token)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t('mobile_api.qr_token_required')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $targetUserId = isset($_REQUEST['user_id']) && (int) $_REQUEST['user_id'] > 0 ? (int) $_REQUEST['user_id'] : $sessionUserId;
    if ($targetUserId !== $sessionUserId && !$isAdmin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('auth.permission_denied')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $status = QrLoginService::checkStatus($token, $targetUserId);
    echo json_encode(['success' => true, 'data' => $status], JSON_UNESCAPED_UNICODE);
    exit;
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')], JSON_UNESCAPED_UNICODE);
    exit;
}
