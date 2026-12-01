<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/web/src/core/ApiRequestContext.php';
require_once dirname(__DIR__) . '/PbxMcpAccess.php';
require_once dirname(__DIR__) . '/PbxMcpOAuth.php';

return static function (string $subPath, array $settings): void {
    $oauth = PbxMcpOAuth::configuration();
    if ($subPath === 'oauth-metadata' && $oauth !== null && isHttpsRequest()) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(PbxMcpOAuth::metadata($oauth), JSON_THROW_ON_ERROR);
        return;
    }
    if ($subPath !== '') {
        http_response_code(404);
        return;
    }
    if (!isHttpsRequest() || array_key_exists('HTTP_ORIGIN', $_SERVER)) {
        http_response_code(403);
        return;
    }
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
    ApiRequestContext::rateLimitClient('mcp-ip:' . getClientIP(), 120, false);
    $principal = null;
    $authorization = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if ($oauth !== null && !preg_match('/^Bearer\s+apbx_/i', $authorization)) {
        if (!preg_match('/^Bearer\s+([A-Za-z0-9._~+\/=-]{1,4096})$/i', $authorization, $matches)) {
            PbxMcpOAuth::challenge();
        }
        $principal = PbxMcpOAuth::authenticate($matches[1], $oauth);
    } else {
        ApiRequestContext::authenticate(PbxMcpAccess::SCOPE, PbxMcpAccess::additionalScopes());
    }

    $maxBody = 16384;
    $body = file_get_contents('php://input', false, null, 0, $maxBody + 1);
    if ($body === false || strlen($body) > $maxBody) {
        http_response_code(413);
        return;
    }

    require_once dirname(__DIR__) . '/PbxMcpServer.php';
    $selection = PbxMcpAccess::effectiveSelection(PbxMcpQueries::savedToolSelection(), ApiRequestContext::grantedScopes());
    [$status, $response] = PbxMcpServer::dispatch($body, $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '', $selection, $principal);
    if ($status === 403 && $principal !== null) {
        PbxMcpOAuth::challenge(403, 'insufficient_scope', PbxMcpOAuth::READ . ' ' . $response['error']['data']['required_scope']);
    }
    http_response_code($status);
    if ($response !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
};
