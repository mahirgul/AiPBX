<?php

declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', true);
require_once __DIR__ . '/_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=60');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    return;
}

$user = getCurrentUser();
if (empty($user['id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    return;
}

$canLookup = hasModulePermission('my_phone', 'view')
    || hasModulePermission('contacts', 'view')
    || hasModulePermission('extensions', 'view')
    || hasModulePermission('queue_monitor', 'view')
    || hasModulePermission('cc_agent', 'view');

if (!$canLookup) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
    return;
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}

try {
    $rows = getDB()->query(
        "SELECT extension, full_name FROM sys_users WHERE is_active = 1 AND extension IS NOT NULL AND extension != '' ORDER BY full_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    echo json_encode(['success' => true, 'extensions' => $rows], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Lookup failed']);
}
