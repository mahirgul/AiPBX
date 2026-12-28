<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Enable the official stateless AiPBX Push Relay (https://push.aipbx.bid) by
 * default for both Android (FCM) and iOS (APNs + PushKit VoIP) on fresh
 * installations, while preserving existing administrators' direct FCM/APNs
 * keys or explicit opt-out choices on upgrades.
 */
final class EnableDefaultPushRelay extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_settings')) {
            return;
        }

        $existing = $this->fetchRow(
            "SELECT COUNT(*) AS cnt FROM sys_settings
             WHERE setting_key IN ('push_enabled', 'push_provider', 'push_apns_enabled', 'push_fcm_service_account', 'push_apns_key')"
        );
        $hasExistingPushConfig = (int)($existing['cnt'] ?? 0) > 0;

        if (!$hasExistingPushConfig) {
            $defaults = [
                'push_enabled' => '1',
                'push_provider' => 'relay',
                'push_apns_enabled' => '1',
                'push_apns_mode' => 'relay',
                'push_relay_url' => 'https://push.aipbx.bid',
                'push_wait_seconds' => '8',
            ];
            foreach ($defaults as $k => $v) {
                $this->execute(sprintf(
                    "INSERT IGNORE INTO sys_settings (setting_key, setting_value) VALUES ('%s', '%s')",
                    $k,
                    $v
                ));
            }
            return;
        }

        // Existing install: preserve push_enabled/push_provider/direct keys, only backfill relay URL and apns_mode.
        $this->execute(
            "INSERT IGNORE INTO sys_settings (setting_key, setting_value)
             VALUES ('push_relay_url', 'https://push.aipbx.bid')"
        );

        $apnsKeyRow = $this->fetchRow("SELECT setting_value FROM sys_settings WHERE setting_key = 'push_apns_key' LIMIT 1");
        $apnsEnabledRow = $this->fetchRow("SELECT setting_value FROM sys_settings WHERE setting_key = 'push_apns_enabled' LIMIT 1");
        $hasDirectApnsKey = !empty(trim((string)($apnsKeyRow['setting_value'] ?? '')));
        $apnsEnabled = (string)($apnsEnabledRow['setting_value'] ?? '0') === '1';

        $inferredApnsMode = $hasDirectApnsKey ? 'direct' : ($apnsEnabled ? 'relay' : 'none');
        $this->execute(sprintf(
            "INSERT IGNORE INTO sys_settings (setting_key, setting_value) VALUES ('push_apns_mode', '%s')",
            $inferredApnsMode
        ));
    }

    public function down(): void
    {
        // Non-destructive: keep admin-configured settings on rollback.
    }
}
