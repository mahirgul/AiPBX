<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpQueries.php';

final class PbxMcpAccess
{
    public const SCOPE = 'mcp:read';
    private const RESTRICTED = 'mcp:restricted';
    private const TOOL_PREFIX = 'mcp-tool:';

    public static function additionalScopes(): array
    {
        return [self::SCOPE, self::RESTRICTED, ...array_map(static fn(string $tool): string => self::TOOL_PREFIX . $tool, array_keys(PbxMcpQueries::TOOLS))];
    }

    public static function scopesForSelection(bool $inherits, array $submitted): array
    {
        if ($inherits) {
            return [self::SCOPE];
        }
        $tools = array_intersect_key(PbxMcpQueries::TOOLS, array_fill_keys(array_filter($submitted, 'is_string'), true));
        return [
            self::SCOPE,
            self::RESTRICTED,
            ...array_map(static fn(string $tool): string => self::TOOL_PREFIX . $tool, array_keys($tools)),
        ];
    }

    /** Null is an existing or unrestricted key that follows the global tool policy. */
    public static function keySelection(array $scopes): ?array
    {
        $selection = array_keys(array_filter(PbxMcpQueries::TOOLS, static fn(string $tool): bool => in_array(self::TOOL_PREFIX . $tool, $scopes, true), ARRAY_FILTER_USE_KEY));
        if ($selection === [] && !in_array(self::RESTRICTED, $scopes, true)) {
            return null;
        }
        return $selection;
    }

    public static function effectiveSelection(?array $global, array $scopes): array
    {
        $key = self::keySelection($scopes);
        $enabled = array_keys(PbxMcpQueries::enabledTools($global));
        return $key === null ? $enabled : array_values(array_intersect($enabled, $key));
    }
}
