<?php
/**
 * Passive session-liveness probe for the browser SPA router.
 *
 * Checks whether the current portal session is still active without refreshing
 * `last_activity` or touching the PHP session file mtime (`session_abort()`),
 * so an idle tab expires on schedule and redirects cleanly to `/login?timeout=1`.
 */
declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', true);
require_once __DIR__ . '/_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    return;
}

$idleLimit = 3600;
$lastActivity = isset($_SESSION['last_activity']) ? (int) $_SESSION['last_activity'] : time();
$expiresIn = max(0, $idleLimit - (time() - $lastActivity));

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}

echo json_encode([
    'success'       => true,
    'authenticated' => true,
    'expires_in'    => $expiresIn,
]);
