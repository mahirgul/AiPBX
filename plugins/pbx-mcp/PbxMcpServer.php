<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpQueries.php';
require_once __DIR__ . '/PbxMcpProposals.php';
require_once __DIR__ . '/PbxMcpCallControl.php';
require_once __DIR__ . '/PbxMcpAccess.php';

final class PbxMcpServer
{
    private const VERSIONS = ['2025-11-25', '2025-06-18'];

    /**
     * @param list<string>|null $enabledTools
     * @param array<string, mixed>|null $principal
     * @param list<string>|null $grantedScopes
     * @return array{int, array<string, mixed>|null}
     */
    public static function dispatch(
        string $body,
        string $versionHeader,
        ?array $enabledTools = null,
        ?array $principal = null,
        ?array $grantedScopes = null,
        string $callerIdentity = ''
    ): array {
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
        $name = $params->name ?? null;
        $tools = in_array($request->method, ['tools/list', 'tools/call'], true)
            ? self::tools($enabledTools, $principal, $grantedScopes)
            : [];
        if ($request->method === 'tools/call' && $principal !== null && is_string($name)
            && isset($tools[$name])) {
            $scope = PbxMcpOAuth::toolScope($name);
            if ($scope !== null && !PbxMcpOAuth::hasToolScope($scope, $principal)) {
                $failure = self::error($id, -32602, 'Additional OAuth scope required');
                $failure['error']['data'] = ['required_scope' => $scope];
                return [403, $failure];
            }
        }

        try {
            $result = match ($request->method) {
                'initialize' => self::initialize($params),
                'ping' => self::ping($params),
                'tools/list' => self::listTools($params, $tools),
                'tools/call' => self::call($params, $tools, $principal, $grantedScopes, $callerIdentity),
                default => null,
            };
        } catch (InvalidArgumentException $e) {
            return [200, self::error($id, -32602, $e->getMessage())];
        }
        return [200, $result === null
            ? self::error($id, -32601, 'Method not found')
            : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]];
    }

    /** @return array<string, mixed> */
    private static function initialize(stdClass $params): array
    {
        $version = $params->protocolVersion ?? null;
        if (!is_string($version) || $version === '' || strlen($version) > 32) {
            throw new InvalidArgumentException('protocolVersion is required');
        }
        return [
            'protocolVersion' => in_array($version, self::VERSIONS, true) ? $version : self::VERSIONS[0],
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'aipbx-pbx-mcp', 'version' => '0.2.0'],
        ];
    }

    /**
     * @param list<string>|null $enabled
     * @param array<string, mixed>|null $principal
     * @param list<string>|null $grantedScopes
     * @return array<string, array<string, mixed>>
     */
    private static function tools(?array $enabled, ?array $principal, ?array $grantedScopes): array
    {
        $tools = PbxMcpQueries::enabledTools($enabled);
        if ($principal === null) {
            $filtered = array_filter($tools, static fn(string $name): bool => PbxMcpOAuth::toolScope($name) === null, ARRAY_FILTER_USE_KEY);
            foreach (PbxMcpAccess::effectiveCallControlSelection($grantedScopes ?? []) as $toolName) {
                if (isset(PbxMcpCallControl::TOOLS[$toolName])) {
                    $filtered[$toolName] = PbxMcpCallControl::TOOLS[$toolName];
                }
            }
            return $filtered;
        }
        if (!empty($principal['subject']) && !empty($principal['issuer'])) {
            $tools[PbxMcpProposals::STATUS_TOOL] = PbxMcpProposals::STATUS_DESCRIPTOR;
        }
        if (PbxMcpProposals::enabled()) {
            $tools[PbxMcpProposals::TOOL] = PbxMcpProposals::DESCRIPTOR;
        }
        if (PbxMcpCallControl::enabled()) {
            $tools += PbxMcpCallControl::enabledTools();
        }
        foreach ($tools as $name => &$tool) {
            $extraScope = PbxMcpOAuth::toolScope($name);
            $scopes = $extraScope === null ? [PbxMcpOAuth::READ] : [PbxMcpOAuth::READ, $extraScope];
            $tool['securitySchemes'] = [['type' => 'oauth2', 'scopes' => $scopes]];
            $tool['_meta']['securitySchemes'] = $tool['securitySchemes'];
        }
        unset($tool);
        return $tools;
    }

    private static function ping(stdClass $params): stdClass
    {
        if (array_diff_key(get_object_vars($params), ['_meta' => true]) !== []) {
            throw new InvalidArgumentException('Unexpected parameter');
        }
        return new stdClass();
    }

    /**
     * @param array<string, array<string, mixed>> $tools
     * @return array<string, mixed>
     */
    private static function listTools(stdClass $params, array $tools): array
    {
        if (array_diff_key(get_object_vars($params), ['cursor' => true, '_meta' => true]) !== []) {
            throw new InvalidArgumentException('Unexpected parameter');
        }
        return ['tools' => array_values($tools)];
    }

    /**
     * @param array<string, array<string, mixed>> $tools
     * @param array<string, mixed>|null $principal
     * @param list<string>|null $grantedScopes
     * @return array<string, mixed>
     */
    private static function call(stdClass $params, array $tools, ?array $principal, ?array $grantedScopes, string $callerIdentity): array
    {
        if (array_diff_key(get_object_vars($params), ['name' => true, 'arguments' => true, '_meta' => true]) !== []) {
            throw new InvalidArgumentException('Unexpected parameter');
        }
        $name = $params->name ?? null;
        $arguments = property_exists($params, 'arguments') ? $params->arguments : new stdClass();
        if (!is_string($name) || !isset($tools[$name]) || !$arguments instanceof stdClass) {
            throw new InvalidArgumentException('Unknown tool or invalid arguments');
        }
        try {
            $args = get_object_vars($arguments);
            $resolvedScopes = $grantedScopes ?? (is_array($principal['scopes'] ?? null) ? $principal['scopes'] : []);
            $data = match (true) {
                $name === PbxMcpProposals::TOOL => PbxMcpProposals::submit($args, $principal ?? []),
                $name === PbxMcpProposals::STATUS_TOOL => PbxMcpProposals::status($args, $principal ?? []),
                isset(PbxMcpCallControl::TOOLS[$name]) => PbxMcpCallControl::run($name, $args, $principal, $resolvedScopes, $callerIdentity),
                default => PbxMcpQueries::run($name, $args),
            };
        } catch (InvalidArgumentException $e) {
            return ['isError' => true, 'content' => [['type' => 'text', 'text' => $e->getMessage()]]];
        }
        return [
            'structuredContent' => $data,
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]],
        ];
    }

    /** @return array<string, mixed> */
    private static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
