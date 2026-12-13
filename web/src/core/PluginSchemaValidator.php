<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';

/**
 * Plugin SQL Schema Validator & DDL Executor (`plg_*` sandbox).
 *
 * Strictly lower-triangular module extracted from PluginManager:
 * zero dependency on PluginManager. Enforces the `plg_` table prefix
 * allowlist, runs schema.sql + PluginSchemaMigrations, and drops
 * unshared plugin tables on uninstall.
 */
final class PluginSchemaValidator
{
    /**
     * Parse raw SQL from a plugin's `schema.sql` and enforce the `plg_` table sandbox.
     * Only `CREATE TABLE [IF NOT EXISTS] plg_<name> (...)` statements are permitted.
     * Self-contained (no `self::` calls) so integration harnesses can extract and eval it directly.
     *
     * @return list<array{table: string, sql: string}>
     */
    public static function parseAndValidate(string $rawSql): array
    {
        $len = strlen($rawSql);
        $i = 0;
        $cleanBuf = '';
        $unquotedBuf = '';
        $parts = [];

        while ($i < $len) {
            $ch = $rawSql[$i];
            if ($ch === "'") {
                $cleanBuf .= "'";
                $unquotedBuf .= "''";
                $i++;
                $closed = false;
                while ($i < $len) {
                    $c = $rawSql[$i];
                    $cleanBuf .= $c;
                    $i++;
                    if ($c === "'") {
                        if ($i < $len && $rawSql[$i] === "'") {
                            $cleanBuf .= "'";
                            $i++;
                            continue;
                        }
                        $closed = true;
                        break;
                    }
                }
                if (!$closed) {
                    throw new \Exception('Plugin schema security violation: unterminated string literal in schema.sql.');
                }
                continue;
            }
            if ($ch === '`') {
                $cleanBuf .= '`';
                $unquotedBuf .= '`';
                $i++;
                $closed = false;
                while ($i < $len) {
                    $c = $rawSql[$i];
                    $cleanBuf .= $c;
                    $unquotedBuf .= $c;
                    $i++;
                    if ($c === '`') {
                        if ($i < $len && $rawSql[$i] === '`') {
                            $cleanBuf .= '`';
                            $unquotedBuf .= '`';
                            $i++;
                            continue;
                        }
                        $closed = true;
                        break;
                    }
                }
                if (!$closed) {
                    throw new \Exception('Plugin schema security violation: unterminated identifier in schema.sql.');
                }
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $rawSql[$i + 1] === '*') {
                if ($i + 2 < $len && $rawSql[$i + 2] === '!') {
                    throw new \Exception('Plugin schema security violation: executable SQL comments are not allowed in schema.sql.');
                }
                $end = strpos($rawSql, '*/', $i + 2);
                if ($end === false) {
                    throw new \Exception('Plugin schema security violation: unterminated block comment in schema.sql.');
                }
                $cleanBuf .= ' ';
                $unquotedBuf .= ' ';
                $i = $end + 2;
                continue;
            }
            if (($ch === '-' && $i + 1 < $len && $rawSql[$i + 1] === '-') || $ch === '#') {
                $nl = strpos($rawSql, "\n", $i);
                $i = ($nl === false) ? $len : $nl;
                $cleanBuf .= ' ';
                $unquotedBuf .= ' ';
                continue;
            }
            if ($ch === ';') {
                $cleanTrim = trim($cleanBuf);
                $unquotedTrim = trim($unquotedBuf);
                if ($cleanTrim !== '' || $unquotedTrim !== '') {
                    $parts[] = ['clean' => $cleanTrim, 'unquoted' => $unquotedTrim];
                }
                $cleanBuf = '';
                $unquotedBuf = '';
                $i++;
                continue;
            }
            $cleanBuf .= $ch;
            $unquotedBuf .= $ch;
            $i++;
        }

        $cleanTrim = trim($cleanBuf);
        $unquotedTrim = trim($unquotedBuf);
        if ($cleanTrim !== '' || $unquotedTrim !== '') {
            $parts[] = ['clean' => $cleanTrim, 'unquoted' => $unquotedTrim];
        }

        $validated = [];

        foreach ($parts as $part) {
            $stmt = $part['clean'];
            $unquoted = $part['unquoted'];
            if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(plg_[a-z0-9_]{2,58})`?\s*\(.+\)\s*(?:ENGINE\s*=\s*[A-Za-z0-9_]+)?(?:\s+DEFAULT\s+CHARSET\s*=\s*[A-Za-z0-9_]+)?(?:\s+COLLATE\s*=\s*[A-Za-z0-9_]+)?$/is', $stmt, $m)) {
                throw new \Exception('Plugin schema security violation: only CREATE TABLE [IF NOT EXISTS] plg_<name> (...) statements are allowed in schema.sql.');
            }
            $tableName = strtolower($m[1]);
            // Block subqueries, file/directory directives, generated columns, core tables, and CREATE TABLE ... AS
            if (preg_match('/\b(DROP|TRUNCATE|ALTER|GRANT|REVOKE|INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD_FILE|SELECT|UNION|INSERT|REPLACE|LIKE|DATA\s+DIRECTORY|INDEX\s+DIRECTORY|REFERENCES|GENERATED|sys_[a-z0-9_]+|pbx_[a-z0-9_]+)\b/i', $unquoted)
                || preg_match('/\)\s*AS\b|^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?plg_[a-z0-9_]{2,58}`?\s+AS\b/is', $unquoted)) {
                throw new \Exception("Plugin schema security violation in table {$tableName}: forbidden SQL keyword or core table reference.");
            }
            $validated[] = [
                'table' => $tableName,
                'sql'   => $stmt,
            ];
        }

        return $validated;
    }

    /**
     * Collect valid `plg_*` table names claimed by a plugin manifest or schema files.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, true>
     */
    public static function claimedTables(array $manifest): array
    {
        $tables = [];
        if (!empty($manifest['tables']) && is_array($manifest['tables'])) {
            foreach ($manifest['tables'] as $t) {
                $tName = strtolower(trim((string) $t));
                if (preg_match('/^plg_[a-z0-9_]{2,58}$/', $tName)) {
                    $tables[$tName] = true;
                }
            }
        }
        $pluginDir = (string) ($manifest['dir'] ?? '');
        if ($pluginDir !== '') {
            foreach ([$pluginDir . '/schema.sql', $pluginDir . '/migrations/install.sql'] as $candidate) {
                if (is_file($candidate)) {
                    try {
                        foreach (self::parseAndValidate((string) @file_get_contents($candidate)) as $st) {
                            $tables[$st['table']] = true;
                        }
                    } catch (\Throwable $e) {
                    }
                    break;
                }
            }
        }
        return $tables;
    }

    /**
     * Obtain a PDO connection capable of DDL (`CREATE TABLE` / `DROP TABLE` for `plg_*`).
     * Uses `MIGRATOR_DB_USER` / `MIGRATOR_DB_PASS` when configured, falling back to `getDB()`.
     */
    public static function getSchemaDB(): \PDO
    {
        $migUser = function_exists('portalEnv') ? (string) portalEnv('MIGRATOR_DB_USER', '') : '';
        $migPass = function_exists('portalEnv') ? (string) portalEnv('MIGRATOR_DB_PASS', '') : '';
        if ($migUser === '' || $migPass === '') {
            $migFile = getenv('AIPBX_MIGRATOR_ENV_FILE') ?: '/etc/ai-pbx-migrator.env';
            if (is_readable($migFile)) {
                $lines = @file($migFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#') {
                        continue;
                    }
                    if (str_contains($line, '=')) {
                        [$k, $v] = explode('=', $line, 2);
                        $k = trim($k);
                        $v = trim($v, " \t\"'");
                        if ($k === 'MIGRATOR_DB_USER') {
                            $migUser = $v;
                        } elseif ($k === 'MIGRATOR_DB_PASS') {
                            $migPass = $v;
                        }
                    }
                }
            }
        }
        if ($migUser !== '' && $migPass !== '') {
            try {
                $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                return new \PDO($dsn, $migUser, $migPass, [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES   => false,
                ]);
            } catch (\Throwable $e) {
                // Fall back to getDB() if migrator connection fails
            }
        }
        return getDB();
    }

    /**
     * Validate and apply `schema.sql` (or `migrations/install.sql`) and migrations for a plugin.
     *
     * @param array<string, array<string, mixed>> $allManifests Discovered plugin manifests keyed by slug
     * @return list<string> Names of `plg_*` tables created/verified
     */
    public static function applyPluginSchema(string $slug, string $pluginDir, array $allManifests): array
    {
        $schemaFile = '';
        foreach ([$pluginDir . '/schema.sql', $pluginDir . '/migrations/install.sql'] as $candidate) {
            if (is_file($candidate)) {
                $schemaFile = $candidate;
                break;
            }
        }
        if ($schemaFile === '') {
            return [];
        }

        $rawSql = (string) @file_get_contents($schemaFile);
        if (trim($rawSql) === '') {
            return [];
        }

        $statements = self::parseAndValidate($rawSql);
        $tables = array_column($statements, 'table');
        require_once __DIR__ . '/PluginSchemaMigrations.php';
        $versions = PluginSchemaMigrations::load($pluginDir, $tables);
        if ($versions !== []) {
            $manifest = json_decode((string) file_get_contents($pluginDir . '/plugin.json'), true);
            $declared = $manifest['tables'] ?? [];
            if (array_diff($tables, $declared) !== []) {
                throw new \RuntimeException('Migrated plugin tables must be declared in the manifest.');
            }
            foreach ($allManifests as $otherSlug => $other) {
                if ($otherSlug === $slug) {
                    continue;
                }
                $otherTables = (array) ($other['tables'] ?? []);
                foreach (['/schema.sql', '/migrations/install.sql'] as $candidate) {
                    $file = ($other['dir'] ?? '') . $candidate;
                    if (is_file($file)) {
                        try {
                            $otherTables = array_merge($otherTables, array_column(self::parseAndValidate((string) file_get_contents($file)), 'table'));
                        } catch (\Throwable $e) {
                            // Invalid schemas could not have created tables through this path.
                        }
                        break;
                    }
                }
                if (array_intersect($tables, $otherTables) !== []) {
                    throw new \RuntimeException('Plugin migrations cannot modify a table declared by another plugin.');
                }
            }
        }

        $tablesExist = self::tablesExist($tables);
        if ($tablesExist && PluginSchemaMigrations::pending(getDB(), $slug, $versions) === []) {
            return $tables;
        }
        if (self::delegatePrivilegedSchema('apply', $slug)) {
            return $tables;
        }

        $db = self::getSchemaDB();
        if ($db->inTransaction()) {
            throw new \RuntimeException('Plugin schema changes require a connection outside the current transaction.');
        }
        if (!$tablesExist) {
            foreach ($statements as $item) {
                $db->exec($item['sql']);
            }
        }
        PluginSchemaMigrations::apply($db, $slug, $versions);
        return $tables;
    }

    /**
     * Drop `plg_*` tables owned exclusively by a plugin when it is uninstalled.
     *
     * @param array<string, mixed> $manifest
     * @param list<array<string, mixed>> $otherInstalledManifests
     */
    public static function dropPluginTables(string $slug, array $manifest, array $otherInstalledManifests): void
    {
        $tables = self::claimedTables($manifest);
        if (empty($tables)) {
            return;
        }

        foreach ($otherInstalledManifests as $otherManifest) {
            foreach (array_keys(self::claimedTables($otherManifest)) as $sharedTable) {
                unset($tables[$sharedTable]);
            }
        }

        if (empty($tables)) {
            return;
        }

        if (self::delegatePrivilegedSchema('drop', $slug)) {
            return;
        }

        $db = self::getSchemaDB();
        foreach (array_keys($tables) as $tableName) {
            if (preg_match('/^plg_[a-z0-9_]{2,58}$/', $tableName)) {
                try {
                    $db->exec("DROP TABLE IF EXISTS `{$tableName}`");
                } catch (\Throwable $e) {
                }
            }
        }
        $db->prepare('DELETE FROM sys_plugin_schema_versions WHERE plugin_slug = ?')->execute([$slug]);
    }

    /** @param list<string> $tables */
    public static function tablesExist(array $tables): bool
    {
        if ($tables === []) {
            return true;
        }
        try {
            $st = getDB()->prepare('SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
                . implode(',', array_fill(0, count($tables), '?')) . ')');
            $st->execute($tables);
            return (int) $st->fetchColumn() === count(array_unique($tables));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Delegate plugin schema DDL operations to the root privilege broker when running
     * in an unprivileged context without direct migrator credentials.
     *
     * @return bool True if delegated and successfully executed, false if local execution should proceed.
     * @throws \Exception If delegation was required but failed.
     */
    public static function delegatePrivilegedSchema(string $action, string $slug): bool
    {
        $migFile = getenv('AIPBX_MIGRATOR_ENV_FILE') ?: '/etc/ai-pbx-migrator.env';
        $isRoot = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : false;
        $isTest = (getenv('DB_NAME') === 'asterisk_test');
        if (!is_readable($migFile) && !$isRoot && !$isTest) {
            if (!preg_match('/^[a-z0-9_-]{2,64}$/', $slug)) {
                throw new \InvalidArgumentException('Invalid plugin slug');
            }
            require_once __DIR__ . '/../priv_helper.php';
            $res = \PrivHelper::run(['plugin-schema', $action, $slug]);
            if (!$res['success']) {
                throw new \Exception("Failed to {$action} plugin schema via privilege broker: " . $res['output']);
            }
            return true;
        }
        return false;
    }
}
