<?php
define('AIPBX_API_PASSIVE_SESSION', true);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/ConferenceService.php';

if (!hasModulePermission('conferences', 'view')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_unauthorized')]);
    exit;
}
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$action = $_GET['action'] ?? '';
$room = trim($_GET['room'] ?? '');

if ($action === 'members') {
    $members = ConferenceService::getLiveMembers($room);
    echo json_encode(['success' => true, 'members' => $members]);
    exit;
}

echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
