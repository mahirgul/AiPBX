<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/MobileAuthService.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => t('api.err_post_only')], JSON_UNESCAPED_UNICODE);
    exit;
}

$csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!verifyCSRFToken($csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = getCurrentUser();
if (!$user || empty($user['extension'])) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => t('api.err_no_active_ext')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!hasModulePermission('chat', 'access') && !hasModulePermission('chat', 'view')) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => t('api.err_no_chat')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$token = MobileAuthService::generateChatToken($user, 86400); // web chat only, refused by the mobile API

echo json_encode([
    'success' => true,
    'token' => $token,
    'user' => [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'extension' => (string)$user['extension'],
        'full_name' => (string)($user['full_name'] ?? $user['username']),
        'role' => (string)$user['role']
    ]
], JSON_UNESCAPED_UNICODE);
