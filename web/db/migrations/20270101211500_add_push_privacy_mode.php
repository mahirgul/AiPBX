<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds the optional push_privacy_mode setting (default '0' = full previews;
 * '1' = minimal wake-up alerts without caller ID, chat previews, or voicemail text).
 * Preserves existing installations' current push provider and enabled state.
 */
final class AddPushPrivacyMode extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_settings')) {
            return;
        }
        $this->execute(
            "INSERT IGNORE INTO sys_settings (setting_key, setting_value) VALUES ('push_privacy_mode', '0')"
        );
    }

    public function down(): void
    {
        // Non-destructive: keep admin-configured privacy preference on rollback.
    }
}
