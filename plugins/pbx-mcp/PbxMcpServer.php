<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpQueries.php';

final class PbxMcpServer
{
    private const VERSIONS = ['2025-11-25', '2025-06-18'];

    /** @return array{int, array<string, mixed>|null} */
    public static function dispatch(string $body, string $versionHeader): array
    {
        try {
            $request = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return [400, self::error(null, -32700, 'Parse error')];
        }
        if (!$request instanceof stdClass || ($request->jsonrpc ?? null) !== '2.0'
            || !is_string($request->method ?? null) || $request->method === '') {
            return [400, self::error(null, -32600, 'Invalid request')];
        }

        $hasId = property_exists($request, 'id');
        $id = $request->id ?? null;
        if ($hasId && !is_int($id) && !is_string($id)) {
            return [400, self::error(null, -32600, 'Invalid request ID')];
        }
        if ($versionHeader !== '' && !in_array($versionHeader, self::VERSIONS, true)) {
            return [400, self::error($id, -32600, 'Unsupported MCP-Protocol-Version header')];
        }
        $params = property_exists($request, 'params') ? $request->params : new stdClass();
        if (!$params instanceof stdClass) {
            return [400, self::error($id, -32602, 'Parameters must be an object')];
        }
        if (!$hasId) {
            return [202, null];
        }

        try {
            $result = match ($request->method) {
                'initialize' => self::initialize($params),
                'ping' => new stdClass(),
                'tools/list' => ['tools' => array_values(PbxMcpQueries::TOOLS)],
                'tools/call' => self::call($params),
                default => null,
            };
        } catch (InvalidArgumentException $e) {
            return [200, self::error($id, -32602, $e->getMessage())];
        }
        return [200, $result === null
            ? self::error($id, -32601, 'Method not found')
            : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]];
    }

    private static function initialize(stdClass $params): array
    {
        $version = $params->protocolVersion ?? null;
        if (!is_string($version)) {
            throw new InvalidArgumentException('protocolVersion is required');
        }
        return [
            'protocolVersion' => in_array($version, self::VERSIONS, true) ? $version : self::VERSIONS[0],
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'aipbx-pbx-mcp', 'version' => '0.1.0'],
        ];
    }

    private static function call(stdClass $params): array
    {
        $name = $params->name ?? null;
        $arguments = property_exists($params, 'arguments') ? $params->arguments : new stdClass();
        if (!is_string($name) || !isset(PbxMcpQueries::TOOLS[$name]) || !$arguments instanceof stdClass) {
            throw new InvalidArgumentException('Unknown tool or invalid arguments');
        }
        try {
            $data = PbxMcpQueries::run($name, get_object_vars($arguments));
        } catch (InvalidArgumentException $e) {
            return ['isError' => true, 'content' => [['type' => 'text', 'text' => $e->getMessage()]]];
        }
        return [
            'structuredContent' => $data,
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]],
        ];
    }

    private static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
