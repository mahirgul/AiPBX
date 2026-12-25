<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpQueries.php';
require_once __DIR__ . '/PbxMcpCallControl.php';
require_once __DIR__ . '/PbxMcpOAuth.php';

final class PbxMcpAccess
{
    public const SCOPE = 'mcp:read';
    public const CALL_CONTROL = PbxMcpOAuth::CALL_CONTROL;
    private const RESTRICTED = 'mcp:restricted';
    private const TOOL_PREFIX = 'mcp-tool:';

    /** @return list<string> */
    public static function allToolNames(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(PbxMcpQueries::TOOLS),
            array_keys(PbxMcpCallControl::TOOLS)
        )));
    }

    /** @return list<string> */
    public static function additionalScopes(): array
    {
        return [
            self::SCOPE,
            self::CALL_CONTROL,
            self::RESTRICTED,
            ...array_map(static fn(string $tool): string => self::TOOL_PREFIX . $tool, self::allToolNames()),
        ];
    }

    /**
     * @param list<mixed> $submitted
     * @return list<string>
     */
    public static function scopesForSelection(bool $inherits, array $submitted, bool $allowCallControl = false): array
    {
        $base = $allowCallControl ? [self::SCOPE, self::CALL_CONTROL] : [self::SCOPE];
        if ($inherits) {
            return $base;
        }
        // Exclude OAuth-only read tools (call_history, recording_search) from API-key tool scopes.
        $apiKeyQueryTools = array_values(array_filter(
            array_keys(PbxMcpQueries::TOOLS),
            static fn(string $t): bool => PbxMcpOAuth::toolScope($t) === null
        ));
        $allowed = array_fill_keys(
            $allowCallControl ? array_merge($apiKeyQueryTools, array_keys(PbxMcpCallControl::TOOLS)) : $apiKeyQueryTools,
            true
        );
        $tools = array_intersect_key($allowed, array_fill_keys(array_filter($submitted, 'is_string'), true));
        return [
            ...$base,
            self::RESTRICTED,
            ...array_map(static fn(string $tool): string => self::TOOL_PREFIX . $tool, array_keys($tools)),
        ];
    }

    /** @param list<string> $scopes */
    public static function hasCallControl(array $scopes): bool
    {
        return in_array(self::CALL_CONTROL, $scopes, true);
    }

    /**
     * Null is an existing or unrestricted key that follows the global tool policy.
     *
     * @param list<string> $scopes
     * @return list<string>|null
     */
    public static function keySelection(array $scopes): ?array
    {
        $selection = array_values(array_filter(
            self::allToolNames(),
            static fn(string $tool): bool => in_array(self::TOOL_PREFIX . $tool, $scopes, true)
        ));
        if ($selection === [] && !in_array(self::RESTRICTED, $scopes, true)) {
            return null;
        }
        return $selection;
    }

    /**
     * @param list<string>|null $global
     * @param list<string> $scopes
     * @return list<string>
     */
    public static function effectiveSelection(?array $global, array $scopes): array
    {
        $key = self::keySelection($scopes);
        $enabled = array_keys(PbxMcpQueries::enabledTools($global));
        return $key === null ? $enabled : array_values(array_intersect($enabled, $key));
    }

    /**
     * @param list<string> $scopes
     * @return list<string>
     */
    public static function effectiveCallControlSelection(array $scopes): array
    {
        if (!PbxMcpCallControl::enabled() || !self::hasCallControl($scopes)) {
            return [];
        }
        $enabled = array_keys(PbxMcpCallControl::enabledTools());
        if (!in_array(self::RESTRICTED, $scopes, true)) {
            return $enabled;
        }
        $selection = self::keySelection($scopes) ?? [];
        return array_values(array_intersect($enabled, $selection));
    }
}
