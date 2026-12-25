<?php

declare(strict_types=1);

/**
 * High Availability API (admin only).
 *   GET  ?action=status          -> cluster status, health evaluation, log tail
 *   POST action=ensure_key       -> ensure/generate local Ed25519 HA SSH keypair
 *   POST action=scan_host        -> fetch peer SSH host key (known_hosts)
 *   POST action=init_primary     -> configure node as primary
 *   POST action=init_standby     -> configure node as fenced standby
 *   POST action=sync             -> trigger immediate replication sync
 *   POST action=check            -> run preflight / split-brain audit
 *   POST action=promote          -> promote standby to primary (requires confirmation + password)
 *   POST action=demote           -> demote primary to fenced standby (requires confirmation + password)
 *   POST action=disable          -> disable HA and return to standalone (requires confirmation + password)
 *   POST action=install_keepalived -> install Keepalived package for Floating VIP
 *   POST action=vip_configure    -> configure optional Keepalived VRRP Virtual IP
 *   POST action=vip_disable      -> disable Keepalived VRRP Virtual IP
 *   POST action=watchdog_configure -> configure automatic failover & failback watchdog
 *   POST action=watchdog_disable -> disable automatic failover watchdog
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/HighAvailabilityService.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (!userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

if ($action === 'status') {
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $status = HighAvailabilityService::status();
    [$healthStatus, $healthMessage] = HighAvailabilityService::healthEvaluation($status, time());
    echo json_encode([
        'success' => true,
        'status' => $status,
        'health' => ['status' => $healthStatus, 'message' => $healthMessage],
        'log' => HighAvailabilityService::logTail(),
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

$userId = (int) ($_SESSION['user_id'] ?? 0);

$response = match ($action) {
    'ensure_key' => HighAvailabilityService::ensureKey(),
    'scan_host' => HighAvailabilityService::scanHost($_POST),
    'init_primary' => HighAvailabilityService::initPrimary($_POST),
    'init_standby' => HighAvailabilityService::initStandby($_POST),
    'sync' => HighAvailabilityService::syncNow(),
    'check' => HighAvailabilityService::checkCluster(),
    'promote' => HighAvailabilityService::promote($_POST, $userId),
    'demote' => HighAvailabilityService::demote($_POST, $userId),
    'disable' => HighAvailabilityService::disable($_POST, $userId),
    'install_keepalived' => HighAvailabilityService::installKeepalived(),
    'vip_configure' => HighAvailabilityService::configureVip($_POST),
    'vip_disable' => HighAvailabilityService::disableVip(),
    'watchdog_configure' => HighAvailabilityService::configureWatchdog($_POST),
    'watchdog_disable' => HighAvailabilityService::disableWatchdog(),
    default => null,
};

if ($response === null) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid action']);
    exit;
}

echo json_encode($response, JSON_UNESCAPED_UNICODE);
