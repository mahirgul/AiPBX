<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/web/src/core/ApiRequestContext.php';

return static function (string $subPath, array $settings): void {
    if ($subPath !== '') {
        http_response_code(404);
        return;
    }
    if (!isHttpsRequest() || array_key_exists('HTTP_ORIGIN', $_SERVER)) {
        http_response_code(403);
        return;
    }
    ApiRequestContext::authenticate('mcp:read');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        return;
    }
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($contentType !== 'application/json') {
        http_response_code(415);
        return;
    }
    $maxBody = 16384;
    $body = file_get_contents('php://input', false, null, 0, $maxBody + 1);
    if ($body === false || strlen($body) > $maxBody) {
        http_response_code(413);
        return;
    }

    require_once dirname(__DIR__) . '/PbxMcpServer.php';
    [$status, $response] = PbxMcpServer::dispatch($body, $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '');
    http_response_code($status);
    if ($response !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
};
