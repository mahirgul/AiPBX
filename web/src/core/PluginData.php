<?php

declare(strict_types=1);

require_once __DIR__ . '/PluginManager.php';
require_once dirname(__DIR__) . '/repositories/ExternalDbRepository.php';
require_once dirname(__DIR__) . '/services/DataSourceService.php';
require_once dirname(__DIR__) . '/services/ExternalDbQueryService.php';
require_once dirname(__DIR__) . '/services/ExternalDbService.php';

/**
 * External databases for plugins (Database connections page).
 *
 * A plugin names a saved connection by id and never sees its host, user or
 * password. Its manifest must ask for the scope: "external_db.read" to query,
 * "external_db.write" to write; writing also needs "Allow writing" on the
 * connection. Variables work as everywhere else (DataSourceService): :name in
 * SQL is always a bound parameter.
 */
final class PluginData
{
    public const SCOPE_READ = 'external_db.read';
    public const SCOPE_WRITE = 'external_db.write';
    /** Rows a plugin may read at once (a campaign list, not a data export). */
    public const MAX_ROWS = 50000;

    private static function requireScope(string $slug, string $scope): void
    {
        $p = PluginManager::getPlugin($slug);
        if (!$p || !PluginManager::isEnabled($slug) || !in_array($scope, (array) ($p['scopes'] ?? []), true)) {
            throw new RuntimeException("Plugin {$slug} may not use external databases ({$scope})");
        }
    }

    /**
     * The active connections, without anything secret.
     *
     * @return list<array{id: int, name: string, driver: string, allow_write: bool}>
     */
    public static function connections(string $slug): array
    {
        self::requireScope($slug, self::SCOPE_READ);
        $out = [];
        foreach (ExternalDbRepository::findActive() as $c) {
            $out[] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'driver' => (string) $c['driver'], 'allow_write' => !empty($c['allow_write'])];
        }
        return $out;
    }

    /**
     * A read-only query (SELECT / WITH).
     *
     * @param array<string, string> $values variables for :name
     * @return list<array<string, mixed>>
     */
    public static function query(string $slug, int $connectionId, string $sql, array $values = []): array
    {
        self::requireScope($slug, self::SCOPE_READ);
        [$bound, $params] = DataSourceService::bindSql($sql, DataSourceService::withDefaults($values));
        $rows = ExternalDbService::executeQuery($connectionId, $bound, $params, self::MAX_ROWS);
        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /**
     * One INSERT or UPDATE (DataSourceService::write). Returns the rows changed.
     *
     * @param array<string, string> $values
     */
    public static function write(string $slug, int $connectionId, string $sql, array $values): int
    {
        self::requireScope($slug, self::SCOPE_WRITE);
        return DataSourceService::write($connectionId, $sql, $values);
    }

    /** A write template is checked when it is saved, not when the first call ends. */
    public static function writeProblem(string $sql, array $allowed): ?string
    {
        return DataSourceService::writeProblem($sql, $allowed);
    }

    /** Allowed saved-query access modes (fail closed on anything else). */
    private const ALLOWED_MODES = ['read', 'public', 'write'];

    /**
     * Active saved queries from Integrations -> Database Connections -> Saved Queries.
     *
     * @return list<array{id: int, query_key: string, description: string, connection_name: string, external_db_id: int, access_mode: string, allow_write: bool}>
     */
    public static function savedQueries(string $slug, string $mode = 'read'): array
    {
        if (!in_array($mode, self::ALLOWED_MODES, true)) {
            throw new InvalidArgumentException("Invalid saved query mode '{$mode}'.");
        }
        self::requireScope($slug, $mode === 'write' ? self::SCOPE_WRITE : self::SCOPE_READ);
        $out = [];
        foreach (ExternalDbQueryService::all() as $q) {
            if (empty($q['is_active']) || empty($q['connection_active'])) {
                continue;
            }
            $isWrite = ($q['access_mode'] ?? '') === 'write';
            if ($mode === 'write' && (!$isWrite || empty($q['allow_write']))) {
                continue;
            }
            if ($mode === 'public' && ($isWrite || !empty($q['allow_write']) || ($q['access_mode'] ?? '') !== 'public')) {
                continue;
            }
            if ($mode === 'read' && $isWrite) {
                continue;
            }
            $out[] = [
                'id' => (int) ($q['id'] ?? 0),
                'query_key' => (string) $q['query_key'],
                'description' => (string) ($q['description'] ?? ''),
                'connection_name' => (string) ($q['connection_name'] ?? ''),
                'external_db_id' => (int) $q['external_db_id'],
                'access_mode' => (string) ($q['access_mode'] ?? 'read'),
                'allow_write' => !empty($q['allow_write']),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function savedQuery(string $slug, int|string $key, string $mode = 'read'): ?array
    {
        if (!in_array($mode, self::ALLOWED_MODES, true)) {
            throw new InvalidArgumentException("Invalid saved query mode '{$mode}'.");
        }
        self::requireScope($slug, $mode === 'write' ? self::SCOPE_WRITE : self::SCOPE_READ);
        $q = ExternalDbQueryService::find($key);
        if (!$q || empty($q['is_active']) || empty($q['connection_active'])) {
            return null;
        }
        $isWrite = ($q['access_mode'] ?? '') === 'write';
        if ($mode === 'write' && (!$isWrite || empty($q['allow_write']))) {
            return null;
        }
        if ($mode === 'public' && ($isWrite || !empty($q['allow_write']) || ($q['access_mode'] ?? '') !== 'public')) {
            return null;
        }
        if ($mode === 'read' && $isWrite) {
            return null;
        }
        return $q;
    }

    /**
     * @param array<string, string> $values
     * @return list<array<string, mixed>>
     */
    public static function runSavedQuery(string $slug, int|string $key, array $values = [], string $mode = 'read'): array
    {
        $q = self::savedQuery($slug, $key, $mode === 'public' ? 'public' : 'read');
        if ($q === null) {
            throw new RuntimeException("Saved read query '{$key}' is missing or inactive.");
        }
        return self::query($slug, (int) $q['external_db_id'], (string) $q['query_sql'], $values);
    }

    /** @param array<string, string> $values */
    public static function runSavedWrite(string $slug, string $key, array $values): int
    {
        $q = self::savedQuery($slug, $key, 'write');
        if ($q === null) {
            throw new RuntimeException("Saved write query '{$key}' is missing or inactive.");
        }
        return self::write($slug, (int) $q['external_db_id'], (string) $q['query_sql'], $values);
    }
}
