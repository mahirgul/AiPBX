<?php

/**
 * Database access for the Push settings page.
 * Tables: sys_settings, sys_mobile_devices, sys_users.
 * Used by PushSettingsController, PushSettingsService.
 */
class PushSettingsRepository extends BaseRepository
{
    protected static string $table = 'sys_settings';

    /**
     * Fetch all push settings with defaults
     */
    public static function currentSettings(): array
    {
        $keys = [
            'push_enabled' => '0',
            'push_provider' => 'none',
            'push_relay_url' => 'https://push.aipbx.bid',
            'push_privacy_mode' => '0',
            'push_fcm_project_id' => '',
            'push_fcm_service_account' => '',
            'push_fcm_app_id' => '',
            'push_fcm_api_key' => '',
            'push_fcm_sender_id' => '',
            'push_wait_seconds' => '15',
            'push_apns_enabled' => '0',
            'push_apns_mode' => 'none',
            'push_apns_key_id' => '',
            'push_apns_team_id' => '',
            'push_apns_bundle_id' => 'mhrgl.AiPBX.bid',
            'push_apns_key' => '',
            'push_apns_environment' => 'production',
            'push_web_enabled' => '0',
            'push_web_vapid_public' => '',
            'push_web_vapid_private' => '',
            'push_web_vapid_subject' => 'mailto:admin@aipbx.local',
        ];

        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = static::db()->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ($placeholders)");
        $stmt->execute(array_keys($keys));
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        $merged = array_merge($keys, $rows);
        // Legacy rows before push_apns_mode: infer direct when a key exists or none when disabled.
        if (!array_key_exists('push_apns_mode', $rows)) {
            if (($merged['push_apns_enabled'] ?? '0') !== '1') {
                $merged['push_apns_mode'] = 'none';
            } elseif (trim((string)($merged['push_apns_key'] ?? '')) !== '') {
                $merged['push_apns_mode'] = 'direct';
            } else {
                $merged['push_apns_mode'] = 'relay';
            }
        }
        return $merged;
    }

    /**
     * Get list of active mobile devices for testing
     */
    public static function activeMobileDevices(): array
    {
        $stmt = static::db()->query("
            SELECT d.id, d.extension, d.device_name, d.platform, d.app_version, d.fcm_token, d.updated_at, u.full_name
            FROM sys_mobile_devices d
            LEFT JOIN sys_users u ON u.id = d.user_id
            WHERE d.is_active = 1
              AND d.updated_at >= (NOW() - INTERVAL 45 DAY)
              AND d.push_type <> 'none'
              AND ((d.fcm_token IS NOT NULL AND d.fcm_token <> '') OR (d.voip_token IS NOT NULL AND d.voip_token <> ''))
            ORDER BY d.updated_at DESC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
