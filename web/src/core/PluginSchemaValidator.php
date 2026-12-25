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
        if (str_contains($rawSql, "\0")) {
            throw new \Exception('Plugin schema security violation: NUL bytes are not allowed in schema.sql.');
        }

        // Strict single-pass tokenizer:
        // - Forbids double-quoted literals/identifiers (avoids ANSI_QUOTES / string desync)
        // - Forbids backslash inside single-quoted literals (eliminates NO_BACKSLASH_ESCAPES desync)
        // - Rejects executable /*! / /*M! comments and unterminated tokens
        $len = strlen($rawSql);
        $i = 0;
        $cleanBuf = '';
        $unquotedBuf = '';
        $parts = [];

        while ($i < $len) {
            $ch = $rawSql[$i];
            if ($ch === '"') {
                throw new \Exception('Plugin schema security violation: double-quoted literals are not allowed in schema.sql.');
            }
            if ($ch === "'") {
                $cleanBuf .= "'";
                $unquotedBuf .= "''";
                $i++;
                $closed = false;
                while ($i < $len) {
                    $c = $rawSql[$i];
                    if ($c === '\\') {
                        throw new \Exception('Plugin schema security violation: backslash escapes are not allowed in schema.sql literals.');
                    }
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
                    if ($c === '\\') {
                        throw new \Exception('Plugin schema security violation: backslashes are not allowed in schema.sql identifiers.');
                    }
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
                $c2 = $i + 2 < $len ? $rawSql[$i + 2] : '';
                $c3 = $i + 3 < $len ? $rawSql[$i + 3] : '';
                if ($c2 === '!' || (($c2 === 'M' || $c2 === 'm') && $c3 === '!')) {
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
            if ($ch === '\\') {
                throw new \Exception('Plugin schema security violation: unexpected backslash in schema.sql.');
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
            if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(plg_[a-z0-9_]{2,58})`?\s*\(/is', $unquoted, $headMatch)) {
                throw new \Exception('Plugin schema security violation: only CREATE TABLE [IF NOT EXISTS] plg_<name> (...) statements are allowed in schema.sql.');
            }
            $tableName = strtolower($headMatch[1]);

            // Walk balanced parentheses on $unquoted to isolate the exact column-definition body
            // and strictly validate trailing table options (blocks PARTITION / CONNECTION smuggling).
            $openPos = strpos($unquoted, '(');
            if ($openPos === false) {
                throw new \Exception('Plugin schema security violation: missing column list in schema.sql.');
            }
            $depth = 0;
            $closePos = -1;
            $uLen = strlen($unquoted);
            for ($p = $openPos; $p < $uLen; $p++) {
                if ($unquoted[$p] === '(') {
                    $depth++;
                } elseif ($unquoted[$p] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $closePos = $p;
                        break;
                    }
                    if ($depth < 0) {
                        throw new \Exception("Plugin schema security violation in table {$tableName}: unbalanced parentheses.");
                    }
                }
            }
            if ($closePos === -1 || $depth !== 0) {
                throw new \Exception("Plugin schema security violation in table {$tableName}: unbalanced parentheses.");
            }
            $bodyUnquoted = trim(substr($unquoted, $openPos + 1, $closePos - $openPos - 1));
            if ($bodyUnquoted === '') {
                throw new \Exception("Plugin schema security violation in table {$tableName}: empty column list.");
            }
            $tail = trim(substr($unquoted, $closePos + 1));
            if ($tail !== '' && !preg_match('/^(?:ENGINE\s*=\s*(?:InnoDB|Aria))?(?:\s*(?:DEFAULT\s+)?CHARSET\s*=\s*(?:utf8mb4|utf8|ascii|latin1))?(?:\s*COLLATE\s*=\s*[A-Za-z0-9_]+)?$/iD', $tail)) {
                throw new \Exception("Plugin schema security violation in table {$tableName}: unsupported table options in schema.sql.");
            }

            // Block subqueries, file/directory directives, generated/expression defaults, core tables, and CREATE TABLE ... AS
            if (preg_match('/\b(DROP|TRUNCATE|ALTER|GRANT|REVOKE|INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD_FILE|SELECT|UNION|INSERT|REPLACE|LIKE|DATA\s+DIRECTORY|INDEX\s+DIRECTORY|REFERENCES|GENERATED|PARTITION|CONNECTION|TABLESPACE|CHECK|TRIGGER|PROCEDURE|FUNCTION|EVENT|VIEW|sys_[a-z0-9_]+|pbx_[a-z0-9_]+)\b/i', $unquoted)
                || preg_match('/\bDEFAULT\s*\(/i', $bodyUnquoted)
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
                $opts = [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES   => false,
                ];
                if (class_exists(\Pdo\Mysql::class)) {
                    $opts[\Pdo\Mysql::ATTR_MULTI_STATEMENTS] = false;
                    $opts[\Pdo\Mysql::ATTR_LOCAL_INFILE] = false;
                }
                $pdo = new \PDO($dsn, $migUser, $migPass, $opts);
                $pdo->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES')");
                return $pdo;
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
        // Always prevent cross-plugin table collisions, even when migrations/versions.json is absent.
        foreach ($allManifests as $otherSlug => $other) {
            if ($otherSlug === $slug) {
                continue;
            }
            $otherTables = array_keys(self::claimedTables($other));
            if (array_intersect($tables, $otherTables) !== []) {
                throw new \RuntimeException('Plugin schema cannot declare or modify a table owned by another plugin.');
            }
        }

        require_once __DIR__ . '/PluginSchemaMigrations.php';
        $versions = PluginSchemaMigrations::load($pluginDir, $tables);
        if ($versions !== []) {
            $manifest = json_decode((string) file_get_contents($pluginDir . '/plugin.json'), true);
            $declared = $manifest['tables'] ?? [];
            if (array_diff($tables, $declared) !== []) {
                throw new \RuntimeException('Migrated plugin tables must be declared in the manifest.');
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

        foreach ($otherInstalledManifests as $otherManifest) {
            foreach (array_keys(self::claimedTables($otherManifest)) as $sharedTable) {
                unset($tables[$sharedTable]);
            }
        }

        if (empty($tables)) {
            try {
                getDB()->prepare('DELETE FROM sys_plugin_schema_versions WHERE plugin_slug = ?')->execute([$slug]);
            } catch (\Throwable $e) {
            }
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
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $slug)) {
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
