<?php
/**
 * System Update API (admin only).
 *   GET  ?action=status  → state + log tail (the page polls progress)
 *   POST action=check       → is a newer release available on GitHub
 *   POST action=set_channel → switch release channel (stable | next) and re-check
 *   POST action=start       → start the update in the background (calls=wait or calls=end)
 *   POST action=apt_upgrade → start apt update && apt upgrade in the background
 *   POST action=save_policy        → save scheduled automatic update policy
 *   POST action=auto_run           → trigger scheduled automatic update immediately
 *   POST action=save_reboot_policy → save optional scheduled automatic reboot policy
 *   POST action=reboot_now         → trigger server reboot when /var/run/reboot-required exists
 *   POST action=end_calls / action=cancel → while it waits for calls
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/SystemUpdateService.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (!userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'status') {
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    echo json_encode([
        'success' => true,
        'current' => SystemUpdateService::currentVersion(),
        'channel' => SystemUpdateService::channel(),
        'status' => SystemUpdateService::status(),
        'apt_status' => SystemUpdateService::aptStatus(),
        'apt_log' => SystemUpdateService::aptLogTail(),
        'auto_status' => SystemUpdateService::autoStatus(),
        'auto_log' => SystemUpdateService::autoLogTail(),
        'policy' => SystemUpdateService::policy(),
        'reboot_required' => SystemUpdateService::rebootRequired(),
        'reboot_packages' => SystemUpdateService::rebootPackages(),
        'reboot_policy' => SystemUpdateService::rebootPolicy(),
        'reboot_status' => SystemUpdateService::rebootStatus(),
        'check' => SystemUpdateService::lastCheck(),
        'log' => SystemUpdateService::logTail(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}
if (!verifyCSRFToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

if ($action === 'check') {
    echo json_encode(SystemUpdateService::check(), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'set_channel') {
    echo json_encode(SystemUpdateService::setChannel((string) ($_POST['channel'] ?? '')), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'start') {
    echo json_encode(SystemUpdateService::start((string) ($_POST['calls'] ?? 'wait')), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'apt_upgrade') {
    echo json_encode(SystemUpdateService::startAptUpgrade(), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'save_policy') {
    echo json_encode(SystemUpdateService::savePolicy($_POST), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'auto_run') {
    echo json_encode(SystemUpdateService::startAutoRun(), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'save_reboot_policy') {
    echo json_encode(SystemUpdateService::saveRebootPolicy($_POST), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'reboot_now') {
    echo json_encode(SystemUpdateService::rebootNow(), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'end_calls' || $action === 'cancel') {
    echo json_encode(SystemUpdateService::whileWaiting($action === 'end_calls' ? 'end' : 'cancel'), JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Invalid action']);
