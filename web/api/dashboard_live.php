<?php
/**
 * Live call figures for the dashboard (admin only), polled every few seconds.
 */
define('AIPBX_API_PASSIVE_SESSION', true);
require_once __DIR__ . '/_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (!userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

echo json_encode(['success' => true] + DashboardRepository::getLiveStats(), JSON_UNESCAPED_UNICODE);
