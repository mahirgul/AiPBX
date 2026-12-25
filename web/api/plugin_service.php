<?php

declare(strict_types=1);

/**
 * Isolated Plugin Service API (admin only).
 *
 * GET  ?slug=<slug>&action=status        -> systemd unit + Unix socket status
 * GET  ?slug=<slug>&action=logs&lines=N  -> recent journalctl logs
 * POST action=restart&slug=<slug>        -> restart isolated systemd service
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/core/PluginManager.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$slug = trim((string)($_GET['slug'] ?? $_POST['slug'] ?? ''));

if (preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $slug) !== 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid plugin slug']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    session_write_close();
    if ($action === 'status') {
        echo json_encode([
            'success' => true,
            'status'  => PluginManager::serviceStatus($slug),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'logs') {
        $lines = (int)($_GET['lines'] ?? 100);
        echo json_encode(PluginManager::serviceLogs($slug, $lines), JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid action']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$rawCsrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
$csrf = is_string($rawCsrf) ? $rawCsrf : '';
if (!verifyCSRFToken($csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

if ($action === 'restart') {
    $res = PluginManager::restartService($slug, $csrf);
    $res['status'] = PluginManager::serviceStatus($slug);
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Invalid action']);
