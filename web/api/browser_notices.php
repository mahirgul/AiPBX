<?php
/** Read-only, short-lived ticket for the signed-in user's browser notifications. */
declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', true);
require_once __DIR__ . '/_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo '{}';
    return;
}

$user = getCurrentUser();
$allowed = hasModulePermission('my_phone', 'view');
$epoch = (string) ($_SESSION['session_epoch'] ?? '');
session_abort(); // Background ticket renewal must not keep the portal session active.

$extension = (string) ($user['extension'] ?? '');
$secret = (string) CHAT_JWT_SECRET;
if (!$allowed || !preg_match('/^\d{2,8}$/D', $extension) || !preg_match('/^\d+:\d+$/D', $epoch) || strlen($secret) < 32) {
    http_response_code(403);
    echo '{}';
    return;
}

[$userId, $epochNumber] = explode(':', $epoch, 2);
$expires = time() + 300;
$claim = "{$userId}.{$extension}.{$epochNumber}.{$expires}";
$ticket = $claim . '.' . hash_hmac('sha256', 'browser-notices:' . $claim, $secret);
echo json_encode(['ticket' => $ticket], JSON_THROW_ON_ERROR);
