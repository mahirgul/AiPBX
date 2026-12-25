<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/web/src/core/ApiRequestContext.php';
require_once dirname(__DIR__, 3) . '/web/src/audit_log.php';
require_once dirname(__DIR__) . '/PbxMcpAccess.php';
require_once dirname(__DIR__) . '/PbxMcpOAuth.php';
require_once dirname(__DIR__) . '/PbxMcpCallControl.php';

return static function (string $subPath, array $settings): void {
    $oauth = PbxMcpOAuth::configuration();
    $clientIp = getClientIP();
    if ($subPath === '__oauth_metadata__' && $oauth !== null && isHttpsRequest()) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            return;
        }
        ApiRequestContext::rateLimitClient('mcp-meta:' . $clientIp, 30, false, 'anon');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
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
    // Validate Host header against configured portal domain (DNS-rebinding defense-in-depth).
    $reqHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($reqHost !== '' && function_exists('portalBaseUrl')) {
        $expectedParts = parse_url(portalBaseUrl());
        $expectedHost = strtolower((string) ($expectedParts['host'] ?? ''));
        $reqHostOnly = strtolower(preg_replace('/:\d+$/', '', $reqHost) ?? $reqHost);
        if ($expectedHost !== '' && !in_array($reqHostOnly, ['127.0.0.1', 'localhost', '[::1]', $expectedHost], true)) {
            http_response_code(403);
            return;
        }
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
    // Keep unauthenticated IP throttling in its own shard bucket, isolated from authenticated API keys.
    ApiRequestContext::rateLimitClient('mcp-ip:' . $clientIp, 120, false, 'mcp_ip');
    $principal = null;
    $authorization = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if ($authorization === '' && function_exists('getallheaders')) {
        $hdrs = getallheaders();
        if (is_array($hdrs)) {
            $authorization = trim((string) ($hdrs['Authorization'] ?? $hdrs['authorization'] ?? ''));
        }
    }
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
    $peek = json_decode($body, false, 32);
    $peekMethod = ($peek instanceof stdClass && is_string($peek->method ?? null)) ? $peek->method : '';
    $peekParams = ($peek instanceof stdClass && ($peek->params ?? null) instanceof stdClass) ? $peek->params : null;
    $peekTool = ($peekMethod === 'tools/call' && $peekParams !== null && is_string($peekParams->name ?? null))
        ? $peekParams->name
        : '';
    $peekArgs = ($peekMethod === 'tools/call' && $peekParams !== null && ($peekParams->arguments ?? null) instanceof stdClass)
        ? get_object_vars($peekParams->arguments)
        : [];
    $tokenRow = ApiRequestContext::tokenRow();
    $callerBucket = $principal !== null ? 'oauth' : 'mcp_token';
    $callerIdentity = $principal !== null
        ? 'user:' . (int) $principal['user_id']
        : ($tokenRow !== null ? 'token:' . (int) $tokenRow['id'] : 'ip:' . $clientIp);

    $heavyReadTools = [
        'queue_performance' => true,
        'call_history' => true,
        'recording_search' => true,
        'call_statistics' => true,
        'registration_summary' => true,
        'trunk_registration_summary' => true,
    ];
    if ($peekMethod === 'tools/list') {
        ApiRequestContext::rateLimitClient('mcp-disc:' . $callerIdentity, 30, true, $callerBucket);
    } elseif ($peekTool === 'propose_extension_dnd') {
        ApiRequestContext::rateLimitClient('mcp-write:' . $callerIdentity, 10, true, $callerBucket);
    } elseif (isset(PbxMcpCallControl::TOOLS[$peekTool])) {
        $callLimit = $peekTool === 'call_originate' ? 5 : 10;
        ApiRequestContext::rateLimitClient('mcp-call:' . $callerIdentity, $callLimit, true, $callerBucket);
        $peekExt = is_string($peekArgs['extension'] ?? null) ? $peekArgs['extension'] : '';
        if ($peekExt !== '' && preg_match('/^[0-9]{2,10}$/D', $peekExt) === 1) {
            ApiRequestContext::rateLimitClient('mcp-call-ext:' . $peekExt, 5, false, $callerBucket);
        }
    } elseif ($peekMethod === 'tools/call' && $peekTool !== '') {
        $readLimit = isset($heavyReadTools[$peekTool]) ? 15 : 60;
        ApiRequestContext::rateLimitClient('mcp-read:' . $callerIdentity, $readLimit, true, $callerBucket);
    }

    $grantedScopes = $principal !== null ? (is_array($principal['scopes'] ?? null) ? $principal['scopes'] : []) : ApiRequestContext::grantedScopes();
    $selection = PbxMcpAccess::effectiveSelection(PbxMcpQueries::savedToolSelection(), $grantedScopes);
    try {
        [$status, $response] = PbxMcpServer::dispatch($body, $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '', $selection, $principal, $grantedScopes, $callerIdentity);
    } catch (\Throwable $e) {
        // Shield the MCP server from transient DB/AMI exceptions tripping PluginManager Safe Mode.
        error_log('pbx-mcp dispatch error (' . $callerIdentity . '): ' . $e->getMessage());
        $auditUserId = $principal !== null ? (int) $principal['user_id'] : null;
        writeAuditLog('plugins', 'mcp_tool', $peekTool !== '' ? substr($peekTool, 0, 100) : 'dispatch', 'MCP internal error (' . $callerIdentity . ')', 'mcp_error', $auditUserId);
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        $reqId = ($peek instanceof stdClass && (is_int($peek->id ?? null) || is_string($peek->id ?? null))) ? $peek->id : null;
        echo json_encode(['jsonrpc' => '2.0', 'id' => $reqId, 'error' => ['code' => -32603, 'message' => 'Internal error']], JSON_UNESCAPED_SLASHES);
        return;
    }

    $auditUserId = $principal !== null ? (int) $principal['user_id'] : null;
    $subTag = ($principal !== null && is_string($principal['subject'] ?? null))
        ? ' sub=' . substr(hash('sha256', (string) $principal['subject']), 0, 8)
        : '';
    if ($peekMethod === 'tools/list' && $status === 200) {
        writeAuditLog('plugins', 'mcp_tool', 'tools_list', 'MCP tools/list (' . $callerIdentity . $subTag . ')', 'view', $auditUserId);
    } elseif ($peekMethod === 'tools/call' && $peekTool !== '' && ($status === 403 || $status === 200)) {
        $auditEntity = substr(preg_replace('/[^A-Za-z0-9._-]/', '_', $peekTool) ?: 'unknown', 0, 100);
        $auditAction = $status === 403 ? 'mcp_denied' : ((!empty($response['result']['isError']) || isset($response['error'])) ? 'mcp_error' : 'mcp_call');
        $targetHint = '';
        if (is_string($peekArgs['extension'] ?? null) && preg_match('/^[0-9]{2,10}$/D', $peekArgs['extension']) === 1) {
            $targetHint = ' ext=' . $peekArgs['extension'];
        } elseif (is_int($peekArgs['queue_id'] ?? null)) {
            $targetHint = ' queue=' . $peekArgs['queue_id'];
        }
        writeAuditLog('plugins', 'mcp_tool', $auditEntity, 'MCP tool ' . $auditEntity . $targetHint . ' (' . $callerIdentity . $subTag . ')', $auditAction, $auditUserId);
    }
    if ($status === 403 && $principal !== null) {
        PbxMcpOAuth::challenge(403, 'insufficient_scope', PbxMcpOAuth::READ . ' ' . $response['error']['data']['required_scope']);
    }
    http_response_code($status);
    if ($response !== null) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
};
