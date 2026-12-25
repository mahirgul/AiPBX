<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/secret_box.php';

/**
 * Plugin settings (`sys_plugin_settings`) and bounded key-value store (`sys_plugin_kv`).
 *
 * Extracted from PluginManager to keep encrypted settings persistence and
 * per-collection KV pruning cleanly isolated from plugin lifecycle logic.
 */
final class PluginKeyValueStore
{
    public static function getSetting(string $slug, string $key, string $default = ''): string
    {
        try {
            $row = DBHelper::fetchOne(
                'SELECT setting_value, is_secret FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?',
                [$slug, $key]
            );
            if (!$row || $row['setting_value'] === null || $row['setting_value'] === '') {
                return $default;
            }
            if (!empty($row['is_secret'])) {
                $dec = SecretBox::decrypt((string)$row['setting_value']);
                return $dec !== '' ? $dec : $default;
            }
            return (string)$row['setting_value'];
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public static function setSetting(string $slug, string $key, string $value, bool $isSecret = false): void
    {
        $stored = ($isSecret && $value !== '') ? SecretBox::encrypt($value) : $value;
        $stmt = getDB()->prepare(
            "INSERT INTO sys_plugin_settings (plugin_slug, setting_key, setting_value, is_secret, updated_at)
             VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = VALUES(is_secret), updated_at = NOW()"
        );
        $stmt->execute([$slug, $key, $stored, $isSecret ? 1 : 0]);
    }

    /**
     * @param list<array<string, mixed>> $settingsSchema
     * @return array<string, mixed>
     */
    public static function getAllSettings(string $slug, array $settingsSchema = [], bool $maskSecrets = false): array
    {
        $out = [];
        foreach ($settingsSchema as $f) {
            $k = (string)($f['key'] ?? '');
            if ($k !== '') {
                $out[$k] = $f['default'] ?? '';
            }
        }
        try {
            $rows = DBHelper::fetchAll(
                'SELECT setting_key, setting_value, is_secret FROM sys_plugin_settings WHERE plugin_slug = ?',
                [$slug]
            );
            foreach ($rows as $r) {
                $k = (string)$r['setting_key'];
                if (str_starts_with($k, '_')) {
                    continue;
                }
                if (!empty($r['is_secret'])) {
                    $dec = SecretBox::decrypt((string)$r['setting_value']);
                    $out[$k] = $maskSecrets ? ($dec !== '' ? SecretBox::mask($dec) : '') : $dec;
                } else {
                    $out[$k] = (string)$r['setting_value'];
                }
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function kvGet(string $slug, string $collection, string $itemKey): ?array
    {
        $row = DBHelper::fetchOne(
            'SELECT payload_json, updated_at FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? AND item_key = ?',
            [$slug, $collection, $itemKey]
        );
        if (!$row) {
            return null;
        }
        return [
            'key'        => $itemKey,
            'value'      => json_decode((string)$row['payload_json'], true),
            'updated_at' => $row['updated_at'],
        ];
    }

    public static function kvSet(string $slug, string $collection, string $itemKey, mixed $value): void
    {
        $col = mb_substr($collection, 0, 64);
        $key = mb_substr($itemKey, 0, 128);
        $json = (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > 65536) {
            throw new \InvalidArgumentException('Plugin KV value exceeds the 64 KiB limit.');
        }
        $db = getDB();
        $stmt = $db->prepare(
            "INSERT INTO sys_plugin_kv (plugin_slug, collection, item_key, payload_json, updated_at)
             VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), updated_at = NOW()"
        );
        $stmt->execute([$slug, $col, $key, $json]);

        // Cap collection size at 500 items per (plugin_slug, collection) with deterministic tie-breaker.
        $cutoffStmt = $db->prepare(
            "SELECT updated_at, item_key FROM sys_plugin_kv
             WHERE plugin_slug = ? AND collection = ?
             ORDER BY updated_at DESC, item_key DESC
             LIMIT 1 OFFSET 500"
        );
        $cutoffStmt->execute([$slug, $col]);
        $cutoffRow = $cutoffStmt->fetch(\PDO::FETCH_ASSOC);
        if (is_array($cutoffRow) && isset($cutoffRow['updated_at'], $cutoffRow['item_key'])) {
            $pruneStmt = $db->prepare(
                "DELETE FROM sys_plugin_kv
                 WHERE plugin_slug = ? AND collection = ?
                   AND (updated_at < ? OR (updated_at = ? AND item_key <= ?))
                 ORDER BY updated_at ASC, item_key ASC
                 LIMIT 100"
            );
            $pruneStmt->execute([
                $slug,
                $col,
                (string)$cutoffRow['updated_at'],
                (string)$cutoffRow['updated_at'],
                (string)$cutoffRow['item_key'],
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function kvList(string $slug, string $collection, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $rows = DBHelper::fetchAll(
            "SELECT item_key, payload_json, updated_at FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? ORDER BY updated_at DESC LIMIT {$limit}",
            [$slug, $collection]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'key'        => $r['item_key'],
                'value'      => json_decode((string)$r['payload_json'], true),
                'updated_at' => $r['updated_at'],
            ];
        }
        return $out;
    }

    public static function kvDelete(string $slug, string $collection, string $itemKey): bool
    {
        $stmt = getDB()->prepare('DELETE FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? AND item_key = ?');
        $stmt->execute([$slug, $collection, $itemKey]);
        return $stmt->rowCount() > 0;
    }
}
