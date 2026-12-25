<?php

require_once __DIR__ . '/../secret_box.php';

/**
 * Database access for the Microsoft Teams page.
 * Tables: sys_settings, teams_user_mappings, sys_users.
 * Used by MsTeamsController, MsTeamsService.
 */
class MsTeamsRepository extends BaseRepository
{
    protected static string $table = 'teams_user_mappings';

    /**
     * Returns the default MS Teams settings and the current values in the database.
     */
    public static function currentSettings(): array
    {
        $defaults = [
            'teams_enabled'              => '0',
            'teams_domain'               => '',
            'teams_sip_port'             => '5061',
            'teams_tls_cert_source'      => 'system',
            'teams_tls_cert_path'        => '/etc/asterisk/keys/fullchain.pem',
            'teams_tls_key_path'         => '/etc/asterisk/keys/privkey.pem',
            'teams_sbc_name'             => '',
            'teams_webhook_enabled'      => '0',
            'teams_webhook_url'          => '',
            'teams_notify_missed_calls'  => '1',
            'teams_notify_voicemail'     => '1',
            'teams_notify_queue_alerts'  => '1',
            'teams_notify_cdr_summary'   => '0',
            'teams_notify_fax'           => '1',
            'teams_mask_numbers'         => '0',
        ];

        $placeholders = implode(',', array_fill(0, count($defaults), '?'));
        $stmt = static::db()->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ($placeholders)");
        $stmt->execute(array_keys($defaults));
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $merged = array_merge($defaults, $rows ?: []);
        // Backwards compatibility: if an existing install saved a custom cert path before
        // teams_tls_cert_source existed, preserve it as 'custom'; legacy placeholder or
        // managed system paths default to 'system'.
        if (!isset($rows['teams_tls_cert_source'])) {
            $savedPath = trim((string)($rows['teams_tls_cert_path'] ?? ''));
            $managedPaths = ['', '/etc/asterisk/keys/teams_cert.pem', '/etc/asterisk/keys/fullchain.pem', '/etc/ssl/aipbx/active.crt'];
            if (!in_array($savedPath, $managedPaths, true)) {
                $merged['teams_tls_cert_source'] = 'custom';
            }
        }
        $rawWebhookUrl = trim((string)($merged['teams_webhook_url'] ?? ''));
        if (str_starts_with($rawWebhookUrl, 'sb1:')) {
            $merged['teams_webhook_url'] = SecretBox::decrypt($rawWebhookUrl);
        }
        return $merged;
    }

    /**
     * Saves the settings to the sys_settings table.
     */
    public static function saveSettings(array $settings): bool
    {
        $db = static::db();
        $allowedKeys = [
            'teams_enabled',
            'teams_domain',
            'teams_sip_port',
            'teams_tls_cert_source',
            'teams_tls_cert_path',
            'teams_tls_key_path',
            'teams_sbc_name',
            'teams_webhook_enabled',
            'teams_webhook_url',
            'teams_notify_missed_calls',
            'teams_notify_voicemail',
            'teams_notify_queue_alerts',
            'teams_notify_cdr_summary',
            'teams_notify_fax',
            'teams_mask_numbers',
        ];

        $stmt = $db->prepare("
            INSERT INTO sys_settings (setting_key, setting_value) 
            VALUES (?, ?) 
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");

        foreach ($settings as $key => $value) {
            if (in_array($key, $allowedKeys, true)) {
                $val = (string)$value;
                if ($key === 'teams_webhook_url') {
                    $trimmed = trim($val);
                    $val = ($trimmed !== '' && !str_starts_with($trimmed, 'sb1:'))
                        ? SecretBox::encrypt($trimmed)
                        : $trimmed;
                }
                $stmt->execute([$key, $val]);
            }
        }

        resetSystemSettingsCache();
        return true;
    }

    /**
     * Lists all user & extension mappings with the user details.
     */
    public static function allUserMappings(): array
    {
        $stmt = static::db()->query("
            SELECT m.*, u.full_name, u.email as user_email
            FROM teams_user_mappings m
            LEFT JOIN sys_users u ON u.extension = m.extension
            ORDER BY m.extension ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Returns a single mapping record.
     */
    public static function findUserMapping(int $id): ?array
    {
        $stmt = static::db()->prepare("SELECT * FROM teams_user_mappings WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Adds a new mapping or updates the existing one.
     */
    public static function saveUserMapping(array $data): array
    {
        $db = static::db();
        $id = !empty($data['id']) ? (int)$data['id'] : 0;
        $extension = trim($data['extension'] ?? '');
        $teams_upn = trim($data['teams_upn'] ?? '');
        $display_name = trim($data['display_name'] ?? '');
        $phone_number = trim($data['phone_number'] ?? '');
        $direct_routing_enabled = !empty($data['direct_routing_enabled']) ? 1 : 0;
        $notes = trim($data['notes'] ?? '');

        if ($extension === '' || !preg_match('/^[0-9]{1,20}$/', $extension)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_ext_required')];
        }
        if ($teams_upn === '' || !filter_var($teams_upn, FILTER_VALIDATE_EMAIL) || preg_match('/[\x00-\x1F\x7F\'"`$]/', $teams_upn)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_upn')];
        }
        if ($display_name !== '' && preg_match('/[\x00-\x1F\x7F\'"`$]/', $display_name)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_upn')];
        }
        if ($phone_number !== '' && !preg_match('/^\+?[0-9]{3,20}$/', $phone_number)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_upn')];
        }

        // Uniqueness checks
        if ($id > 0) {
            $stmt = $db->prepare("SELECT id FROM teams_user_mappings WHERE extension = ? AND id != ?");
            $stmt->execute([$extension, $id]);
            if ($stmt->fetch()) {
                return ['success' => false, 'error' => t('ms_teams.msg_err_ext_exists')];
            }
            $stmt = $db->prepare("SELECT id FROM teams_user_mappings WHERE teams_upn = ? AND id != ?");
            $stmt->execute([$teams_upn, $id]);
            if ($stmt->fetch()) {
                return ['success' => false, 'error' => t('ms_teams.msg_err_upn_exists')];
            }

            $updateStmt = $db->prepare("
                UPDATE teams_user_mappings 
                SET extension = ?, teams_upn = ?, phone_number = ?, direct_routing_enabled = ?, notes = ?, updated_at = NOW() 
                WHERE id = ?
            ");
            $updateStmt->execute([$extension, $teams_upn, $phone_number, $direct_routing_enabled, $notes, $id]);
            return ['success' => true, 'message' => t('ms_teams.msg_mapping_saved'), 'id' => $id];
        } else {
            $stmt = $db->prepare("SELECT id FROM teams_user_mappings WHERE extension = ?");
            $stmt->execute([$extension]);
            if ($stmt->fetch()) {
                return ['success' => false, 'error' => t('ms_teams.msg_err_ext_exists')];
            }
            $stmt = $db->prepare("SELECT id FROM teams_user_mappings WHERE teams_upn = ?");
            $stmt->execute([$teams_upn]);
            if ($stmt->fetch()) {
                return ['success' => false, 'error' => t('ms_teams.msg_err_upn_exists')];
            }

            $insertStmt = $db->prepare("
                INSERT INTO teams_user_mappings (extension, teams_upn, phone_number, direct_routing_enabled, notes, created_at, updated_at) 
                VALUES (?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $insertStmt->execute([$extension, $teams_upn, $phone_number, $direct_routing_enabled, $notes]);
            $newId = (int)$db->lastInsertId();
            return ['success' => true, 'message' => t('ms_teams.msg_mapping_saved'), 'id' => $newId];
        }
    }

    /**
     * Deletes a mapping.
     */
    public static function deleteUserMapping(int $id): bool
    {
        $stmt = static::db()->prepare("DELETE FROM teams_user_mappings WHERE id = ?");
        return $stmt->execute([$id]);
    }

    /**
     * Toggles direct_routing_enabled (1 <-> 0) for a Teams user mapping.
     *
     * @return array{success: bool, message?: string, error?: string, enabled?: bool}
     */
    public static function toggleUserMapping(int $id): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => t('ms_teams.msg_invalid_id')];
        }
        $row = self::findUserMapping($id);
        if (!$row) {
            return ['success' => false, 'error' => t('ms_teams.msg_invalid_id')];
        }
        $next = empty($row['direct_routing_enabled']) ? 1 : 0;
        $stmt = static::db()->prepare("UPDATE teams_user_mappings SET direct_routing_enabled = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$next, $id]);
        return [
            'success' => true,
            'enabled' => $next === 1,
            'message' => t('common.status_updated', 'Status updated.'),
        ];
    }

    /**
     * Returns all active extension subscribers defined in the system.
     */
    public static function availableExtensions(): array
    {
        $stmt = static::db()->query("
            SELECT extension, full_name, email 
            FROM sys_users 
            WHERE extension IS NOT NULL AND extension != '' AND is_active = 1 
            ORDER BY CAST(extension AS UNSIGNED) ASC, extension ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
