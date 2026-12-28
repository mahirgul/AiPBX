<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Clean up expired (>45d) and duplicate same-model reinstall rows in
 * sys_mobile_devices so users no longer see ghost entries from old installs.
 */
final class CleanupDuplicateAndStaleMobileDevices extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_mobile_devices')) {
            return;
        }

        // 1. Deactivate expired device registrations (mobile tokens expire after 30 days).
        $this->execute(
            "UPDATE sys_mobile_devices
             SET is_active = 0, voip_token = NULL
             WHERE is_active = 1
               AND updated_at < (NOW() - INTERVAL 45 DAY)"
        );

        // 2. For specific (non-generic) device names, keep only the latest active row
        //    per (user_id, platform, device_name) and deactivate older reinstall ghosts.
        $this->execute(
            "UPDATE sys_mobile_devices d
             INNER JOIN (
                 SELECT user_id, platform, device_name, MAX(updated_at) AS max_upd, MAX(id) AS max_id
                 FROM sys_mobile_devices
                 WHERE is_active = 1
                   AND device_name IS NOT NULL
                   AND LOWER(TRIM(device_name)) NOT IN ('', 'iphone', 'ipad', 'android', 'ios', 'mobile')
                 GROUP BY user_id, platform, device_name
                 HAVING COUNT(*) > 1
             ) latest
               ON latest.user_id = d.user_id
              AND latest.platform = d.platform
              AND latest.device_name = d.device_name
             SET d.is_active = 0, d.voip_token = NULL
             WHERE d.is_active = 1
               AND (d.updated_at < latest.max_upd OR (d.updated_at = latest.max_upd AND d.id < latest.max_id))"
        );
    }

    public function down(): void
    {
        // Non-destructive cleanup.
    }
}
