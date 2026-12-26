<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once __DIR__ . '/ApiTokenScopes.php';

/**
 * L1 Plugin Worker API Token Store (`sys_api_tokens`).
 *
 * Extracted from ApiTokenService so core/PluginManager stays strictly lower-triangular
 * (never depending upward on domain services/) while enforcing strict scope allowlists
 * on plugin worker tokens.
 */
final class PluginTokenStore
{
    /**
     * Scopes that third-party / custom plugins may request on loopback worker tokens.
     * Wildcard `*`, `system:write`, `users:write`, `mcp:*`, `clientfence:*`, and cross-plugin
     * `plugin:*` scopes are strictly forbidden here.
     */
    private const CUSTOM_PLUGIN_ALLOWED_SCOPES = [
        'calls:read',
        'calls:write',
        'pbx:read',
        'pbx:write',
        'cdr:read',
        'recordings:read',
        'queues:read',
        'queues:write',
        'phonebook:read',
        'phonebook:write',
        'voicemail:read',
        'fax:read',
        'fax:write',
        'chat:read',
        'chat:write',
        'ai:read',
        'ai:write',
        'users:read',
        'external_db.read',
        'external_db.write',
        'chat.notice',
    ];

    /** Additional scopes permitted only for bundled official plugins shipped in-repo. */
    private const OFFICIAL_ONLY_SCOPES = [
        'users:write',
    ];

    /**
     * Validate and normalize requested plugin worker token scopes.
     * Rejects wildcard `*`, cross-plugin `plugin:*`, `mcp:*`, `clientfence:*`, `system:write`,
     * and unknown scopes.
     *
     * @param array<mixed> $scopes
     * @return list<string>
     */
    public static function validatePluginScopes(string $pluginSlug, array $scopes, bool $isOfficial = false): array
    {
        $allowed = $isOfficial
            ? array_merge(self::CUSTOM_PLUGIN_ALLOWED_SCOPES, self::OFFICIAL_ONLY_SCOPES)
            : self::CUSTOM_PLUGIN_ALLOWED_SCOPES;

        $clean = [];
        foreach ($scopes as $raw) {
            if (!is_string($raw)) {
                throw new \InvalidArgumentException('Invalid plugin scope entry.');
            }
            $scope = trim($raw);
            if ($scope === '') {
                continue;
            }
            if ($scope === '*' || str_starts_with($scope, 'mcp:') || str_starts_with($scope, 'mcp-') || str_starts_with($scope, 'clientfence:')) {
                throw new \InvalidArgumentException("Forbidden plugin token scope: {$scope}");
            }
            if (str_starts_with($scope, 'plugin:')) {
                if ($scope !== 'plugin:' . $pluginSlug) {
                    throw new \InvalidArgumentException("Cross-plugin scope is forbidden: {$scope}");
                }
                continue;
            }
            if (!in_array($scope, $allowed, true)) {
                throw new \InvalidArgumentException("Disallowed plugin token scope: {$scope}");
            }
            $clean[] = $scope;
        }
        return array_values(array_unique($clean));
    }

    /**
     * Issue or rotate a loopback-only (`127.0.0.1, ::1`) API token for a plugin worker.
     *
     * @param array<mixed> $scopes
     */
    public static function issuePluginToken(string $pluginSlug, string $pluginName, array $scopes = [], bool $isOfficial = false): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $pluginSlug) !== 1) {
            throw new \InvalidArgumentException("Invalid plugin slug: {$pluginSlug}");
        }
        $validated = self::validatePluginScopes($pluginSlug, $scopes, $isOfficial);
        self::revokePluginWorkerTokens($pluginSlug);

        $finalScopes = array_values(array_unique(array_merge(['plugin:' . $pluginSlug], $validated)));
        $rawToken = 'apbx_' . bin2hex(random_bytes(24));
        $prefix = substr($rawToken, 0, 13) . '…';
        $hash = hash('sha256', $rawToken);

        DBHelper::insert('sys_api_tokens', [
            'name'               => 'Plugin Worker: ' . mb_substr($pluginName, 0, 90),
            'token_prefix'       => $prefix,
            'token_hash'         => $hash,
            'scopes_json'        => json_encode($finalScopes, JSON_THROW_ON_ERROR),
            'allowed_ips'        => '127.0.0.1, ::1',
            'rate_limit_per_min' => 600,
            'expires_at'         => null,
            'created_by'         => $_SESSION['user_id'] ?? null,
            'plugin_slug'        => $pluginSlug,
            'is_active'          => 1,
            'created_at'         => date('Y-m-d H:i:s'),
        ]);

        return $rawToken;
    }

    public static function revokePluginWorkerTokens(string $pluginSlug): void
    {
        getDB()->prepare("DELETE FROM sys_api_tokens WHERE plugin_slug = ? AND name LIKE 'Plugin Worker:%'")->execute([$pluginSlug]);
    }

    public static function revokePluginTokens(string $pluginSlug): void
    {
        getDB()->prepare('DELETE FROM sys_api_tokens WHERE plugin_slug = ?')->execute([$pluginSlug]);
    }
}
