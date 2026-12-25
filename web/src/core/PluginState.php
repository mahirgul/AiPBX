<?php

declare(strict_types=1);

/**
 * L1 read-only probe for sys_plugins enabled state.
 *
 * Used by auth.php RBAC checks without requiring PluginManager.php (which pulls
 * helpers.php and domain services).
 */
final class PluginState
{
    /** @var array<string, bool>|null */
    private static ?array $enabledMap = null;

    public static function isEnabled(string $slug): bool
    {
        if (self::$enabledMap === null) {
            self::$enabledMap = [];
            try {
                $stmt = getDB()->query('SELECT slug, enabled FROM sys_plugins');
                if ($stmt !== false) {
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        self::$enabledMap[(string) $row['slug']] = !empty($row['enabled']);
                    }
                }
            } catch (\Throwable $e) {
                self::$enabledMap = [];
            }
        }
        return !empty(self::$enabledMap[$slug]);
    }

    public static function resetCache(): void
    {
        self::$enabledMap = null;
    }
}
