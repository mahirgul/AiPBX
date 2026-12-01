<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class PreserveClientFenceSettings extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("INSERT IGNORE INTO sys_settings (setting_key, setting_value)
            SELECT CONCAT('clientfence_', s.setting_key), s.setting_value
            FROM sys_plugin_settings s JOIN sys_plugins p ON p.slug = s.plugin_slug
            WHERE s.plugin_slug = 'clientfence-orders' AND p.enabled = 1 AND s.is_secret = 0 AND s.setting_value <> ''
              AND s.setting_key IN ('extension_start', 'extension_end', 'permission_group', 'outbound_group')
              AND (SELECT COUNT(*) FROM sys_plugin_settings m WHERE m.plugin_slug = p.slug AND m.is_secret = 0 AND m.setting_value <> ''
                   AND m.setting_key IN ('extension_start', 'extension_end', 'permission_group', 'outbound_group')) = 4
              AND NOT EXISTS (SELECT 1 FROM sys_settings WHERE setting_key IN ('clientfence_extension_start', 'clientfence_extension_end', 'clientfence_permission_group', 'clientfence_outbound_group'))");
    }

    public function down(): void
    {
        // Keep the copied settings for the next upgrade.
    }
}
