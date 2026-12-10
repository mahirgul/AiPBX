<?php

declare(strict_types=1);

/**
 * Loopback-only internal endpoint for PBX AI Tools (PbxToolRegistry).
 * GET  -> list JSON Schema tool catalog
 * POST -> execute a tool call {tool, args, caller}
 */
$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remote, ['127.0.0.1', '::1'], true)
    || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
    || !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
    || !empty($_SERVER['HTTP_FORWARDED'])) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'text' => 'Forbidden']);
    exit(1);
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/ai/AiAppService.php';
require_once dirname(__DIR__) . '/src/services/ai/PbxToolRegistry.php';

header('Content-Type: application/json; charset=utf-8');

$expectedKey = strtolower(trim(AiAppService::dialplanKey()));
$rawKey = $_SERVER['HTTP_X_AIPBX_KEY'] ?? '';
if ($rawKey === '') {
    $rawKey = $_GET['key'] ?? '';
}
$givenKey = strtolower(trim((string) $rawKey));
if ($expectedKey === '' || !hash_equals($expectedKey, $givenKey)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'text' => 'Unauthorized']);
    exit(1);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'GET') {
    echo json_encode(['ok' => true, 'tools' => PbxToolRegistry::all()], JSON_UNESCAPED_UNICODE);
    exit(0);
}
if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'text' => 'Method Not Allowed']);
    exit(1);
}

$raw = (string) file_get_contents('php://input', false, null, 0, 65537);
if (strlen($raw) > 65536) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'text' => 'Payload too large']);
    exit(1);
}
$body = json_decode($raw, true);
if (!is_array($body) || !is_string($body['tool'] ?? null) || $body['tool'] === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'text' => 'Invalid request']);
    exit(1);
}

$callerCtx = is_array($body['caller'] ?? null) ? $body['caller'] : [];
$callerCtx['auth_ext'] = is_string($callerCtx['auth_ext'] ?? null)
    ? (string) preg_replace('/[^0-9]/', '', $callerCtx['auth_ext'])
    : '';

$res = PbxToolRegistry::execute(
    $body['tool'],
    is_array($body['args'] ?? null) ? $body['args'] : [],
    $callerCtx
);
echo json_encode($res, JSON_UNESCAPED_UNICODE);
exit(0);
