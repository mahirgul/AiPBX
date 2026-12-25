<?php

declare(strict_types=1);

/** Additive migrations from data-only manifests. Executable SQL never comes from the manifest. */
final class PluginSchemaMigrations
{
    /** @return array<int, array{sql: list<string>, checksum: string}> */
    public static function load(string $directory, array $ownedTables): array
    {
        $path = $directory . '/migrations/versions.json';
        if (!is_file($path)) {
            return [];
        }
        $bytes = file_get_contents($path, false, null, 0, 65537);
        if (!is_string($bytes) || strlen($bytes) > 65536) {
            throw new RuntimeException('Plugin migration manifest is unreadable or too large.');
        }
        $versions = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($versions) || !array_is_list($versions) || count($versions) > 100) {
            throw new RuntimeException('Plugin migrations must be a list of at most 100 versions.');
        }

        $out = [];
        foreach ($versions as $offset => $entry) {
            $version = $offset + 1;
            if (!is_array($entry) || ($entry['version'] ?? null) !== $version || !is_array($entry['steps'] ?? null)
                || !array_is_list($entry['steps']) || $entry['steps'] === [] || count($entry['steps']) > 20) {
                throw new RuntimeException('Plugin migration versions must be consecutive and have 1–20 steps.');
            }
            $sql = [];
            foreach ($entry['steps'] as $step) {
                if (!is_array($step)) {
                    throw new RuntimeException('Invalid plugin migration step.');
                }
                $table = self::identifier($step['table'] ?? null);
                if (!in_array($table, $ownedTables, true)) {
                    throw new RuntimeException('Plugin migration table is outside the package schema.');
                }
                $name = self::identifier($step['name'] ?? null);
                if (($step['operation'] ?? null) === 'add_column') {
                    $type = match ($step['type'] ?? null) {
                        'boolean' => 'TINYINT(1)',
                        'integer' => 'INT',
                        'datetime' => 'DATETIME',
                        'text' => 'TEXT',
                        'string' => 'VARCHAR(255)',
                        default => throw new RuntimeException('Unsupported plugin migration column type.'),
                    };
                    $sql[] = "ALTER TABLE `{$table}` ADD COLUMN IF NOT EXISTS `{$name}` {$type} NULL";
                } elseif (($step['operation'] ?? null) === 'add_index') {
                    $columns = $step['columns'] ?? null;
                    if (!is_array($columns) || !array_is_list($columns) || $columns === [] || count($columns) > 8) {
                        throw new RuntimeException('Plugin migration index columns are invalid.');
                    }
                    $quoted = implode(', ', array_map(static fn($column): string => '`' . self::identifier($column) . '`', $columns));
                    $sql[] = "ALTER TABLE `{$table}` ADD INDEX IF NOT EXISTS `{$name}` ({$quoted})";
                } else {
                    throw new RuntimeException('Unsupported plugin migration operation.');
                }
            }
            $out[$version] = ['sql' => $sql, 'checksum' => hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR))];
        }
        return $out;
    }

    private static function identifier(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $value)) {
            throw new RuntimeException('Invalid plugin migration identifier.');
        }
        return $value;
    }

    public static function pending(PDO $db, string $slug, array $versions): array
    {
        if ($versions === []) {
            return [];
        }
        $stmt = $db->prepare('SELECT version, checksum FROM sys_plugin_schema_versions WHERE plugin_slug = ?');
        $stmt->execute([$slug]);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $version => $checksum) {
            if (isset($versions[$version]) && !hash_equals($versions[$version]['checksum'], $checksum)) {
                throw new RuntimeException('An applied plugin migration was modified.');
            }
            unset($versions[$version]);
        }
        return $versions;
    }

    public static function apply(PDO $db, string $slug, array $versions): void
    {
        if ($versions === []) {
            return;
        }
        $lock = 'plugin_schema_' . substr(hash('sha256', $slug . ':' . DB_NAME), 0, 32);
        $get = $db->prepare('SELECT GET_LOCK(?, 10)');
        $get->execute([$lock]);
        if ((int) $get->fetchColumn() !== 1) {
            throw new RuntimeException('Could not lock plugin migrations.');
        }
        try {
            $mark = $db->prepare('INSERT INTO sys_plugin_schema_versions (plugin_slug, version, checksum) VALUES (?, ?, ?)');
            foreach (self::pending($db, $slug, $versions) as $version => $migration) {
                foreach ($migration['sql'] as $sql) {
                    $db->exec($sql);
                }
                // MariaDB DDL commits implicitly. On interruption each additive statement
                // can be replayed safely before the version is recorded.
                $mark->execute([$slug, $version, $migration['checksum']]);
            }
        } finally {
            $db->prepare('DO RELEASE_LOCK(?)')->execute([$lock]);
        }
    }
}
