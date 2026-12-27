<?php

declare(strict_types=1);

/**
 * Canonical definitions of AiPBX's privilege-boundary SQL views.
 *
 * Foundational schema layer (zero dependency on services, controllers, or
 * config.php): shared by forward migrations, post-restore/HA view re-appliers,
 * and schema integrity tests so restored or synced dumps can never silently
 * strip `SQL SECURITY INVOKER` or tamper view projections.
 */
final class SecurityViews
{
    /** @var list<string> Exact columns exposed to the Go chat service via v_chat_users */
    public const CHAT_USERS_COLUMNS = [
        'id',
        'username',
        'extension',
        'full_name',
        'email',
        'role',
        'is_active',
        'is_device',
        'extension_type',
        'token_epoch',
    ];

    /** @var list<string> Exact sys_settings keys exposed to the Go chat service via v_chat_settings */
    public const CHAT_SETTINGS_KEYS = [
        'chat_delete_window_minutes',
        'ldap_server_enabled',
        'ldap_server_password',
        'ldap_server_anonymous',
        // The phone networks: the chat's LDAP phonebook answers only them (chat/ldap.go clientAllowed).
        'provision_allowed_networks',
        'storage_backend',
        'storage_s3_endpoint',
        'storage_s3_region',
        'storage_s3_bucket',
        'storage_s3_prefix',
        'storage_s3_access_key',
        'storage_s3_secret_key',
        'storage_s3_path_style',
    ];

    /**
     * Canonical SQL view definitions in dependency order.
     *
     * @return array<string, array{requires: list<string>, security: 'INVOKER'|'DEFINER', sql: string}>
     */
    public static function definitions(): array
    {
        $chatKeysSql = implode(', ', array_map(
            static fn(string $k): string => "'" . str_replace("'", "''", $k) . "'",
            self::CHAT_SETTINGS_KEYS
        ));

        return [
            'v_chat_users' => [
                'requires' => ['sys_users'],
                'security' => 'INVOKER',
                'sql' => 'CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_chat_users` AS SELECT
                    `id`, `username`, `extension`, `full_name`, `email`, `role`, `is_active`, `is_device`, `extension_type`, `token_epoch`
                    FROM `sys_users`',
            ],
            'v_chat_settings' => [
                'requires' => ['sys_settings'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_chat_settings` AS
                    SELECT `setting_key`, `setting_value` FROM `sys_settings`
                    WHERE `setting_key` IN ({$chatKeysSql})",
            ],
            'v_export_cdrs' => [
                'requires' => ['cdrs'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_cdrs` AS
                    SELECT
                        `id`,
                        `call_id`,
                        `linkedid`,
                        CASE
                            WHEN `caller_num` IS NULL OR `caller_num` = '' THEN ''
                            WHEN CHAR_LENGTH(`caller_num`) <= 4 THEN '****'
                            ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`caller_num`) - 4), RIGHT(`caller_num`, 4))
                        END AS `caller_num_masked`,
                        `queue_name`,
                        CASE
                            WHEN `agent_extension` IS NULL THEN NULL
                            WHEN `agent_extension` = '' THEN ''
                            WHEN `agent_extension` REGEXP '^[0-9]{1,6}$' THEN `agent_extension`
                            WHEN CHAR_LENGTH(`agent_extension`) <= 4 THEN '****'
                            ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`agent_extension`) - 4), RIGHT(`agent_extension`, 4))
                        END AS `agent_extension`,
                        `start_time`,
                        `answer_time`,
                        `end_time`,
                        `duration`,
                        `billsec`,
                        `ring_sec`,
                        `status`,
                        `did`,
                        `device_type`,
                        `created_at`
                    FROM `cdrs`",
            ],
            'v_export_cdrs_pii' => [
                'requires' => ['cdrs'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_cdrs_pii` AS
                    SELECT
                        `id`,
                        `call_id`,
                        `linkedid`,
                        `caller_num`,
                        `queue_name`,
                        `agent_extension`,
                        `agent_name`,
                        `start_time`,
                        `answer_time`,
                        `end_time`,
                        `duration`,
                        `billsec`,
                        `ring_sec`,
                        `status`,
                        `did`,
                        `device_type`,
                        `created_at`
                    FROM `cdrs`",
            ],
            'v_export_queue_logs' => [
                'requires' => ['cc_queue_logs'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_queue_logs` AS
                    SELECT
                        `id`,
                        `created_at`,
                        `time_id`,
                        `call_id`,
                        `queue_name`,
                        `agent`,
                        `event`,
                        CASE
                            WHEN `event` IN ('TRANSFER', 'BLINDTRANSFER', 'ATTENDEDTRANSFER') THEN
                                CASE
                                    WHEN `data1` IS NULL OR `data1` = '' THEN ''
                                    WHEN `data1` REGEXP '^[0-9]{1,6}$' THEN `data1`
                                    WHEN CHAR_LENGTH(`data1`) <= 4 THEN '****'
                                    ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`data1`) - 4), RIGHT(`data1`, 4))
                                END
                            ELSE `data1`
                        END AS `data1`,
                        CASE
                            WHEN `event` = 'ENTERQUEUE' THEN
                                CASE
                                    WHEN `data2` IS NULL OR `data2` = '' THEN ''
                                    WHEN CHAR_LENGTH(`data2`) <= 4 THEN '****'
                                    ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`data2`) - 4), RIGHT(`data2`, 4))
                                END
                            ELSE `data2`
                        END AS `data2`,
                        `data3`,
                        `data4`,
                        `data5`
                    FROM `cc_queue_logs`",
            ],
            'v_export_extensions' => [
                'requires' => ['sys_users'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_extensions` AS
                    SELECT
                        `id`,
                        `extension`,
                        `role`,
                        `extension_type`,
                        `pickup_group`,
                        `outbound_group`,
                        `dnd_enabled`,
                        `is_active`,
                        `is_device`,
                        `created_at`
                    FROM `sys_users`",
            ],
            'v_export_extensions_pii' => [
                'requires' => ['sys_users'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_extensions_pii` AS
                    SELECT
                        `id`,
                        `username`,
                        `full_name`,
                        `email`,
                        `extension`,
                        `role`,
                        `extension_type`,
                        `pickup_group`,
                        `outbound_group`,
                        `dnd_enabled`,
                        `call_forward_number`,
                        `cid_internal`,
                        `cid_external`,
                        `is_active`,
                        `is_device`,
                        `created_at`
                    FROM `sys_users`",
            ],
            'v_export_faxes' => [
                'requires' => ['fax_received', 'fax_sent'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_faxes` AS
                    SELECT
                        'inbound' AS `direction`,
                        `id`,
                        `did_extension` AS `local_extension`,
                        CASE
                            WHEN `caller_id` IS NULL OR `caller_id` = '' THEN ''
                            WHEN CHAR_LENGTH(`caller_id`) <= 4 THEN '****'
                            ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`caller_id`) - 4), RIGHT(`caller_id`, 4))
                        END AS `remote_party_masked`,
                        `pages`,
                        `file_size`,
                        `status`,
                        `error_message`,
                        `is_read`,
                        `email_sent`,
                        `received_at` AS `created_at`,
                        `received_at` AS `completed_at`
                    FROM `fax_received`
                    UNION ALL
                    SELECT
                        'outbound' AS `direction`,
                        `id`,
                        `sender_extension` AS `local_extension`,
                        CASE
                            WHEN `destination_number` IS NULL OR `destination_number` = '' THEN ''
                            WHEN CHAR_LENGTH(`destination_number`) <= 4 THEN '****'
                            ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`destination_number`) - 4), RIGHT(`destination_number`, 4))
                        END AS `remote_party_masked`,
                        `pages`,
                        0 AS `file_size`,
                        `status`,
                        `error_message`,
                        1 AS `is_read`,
                        0 AS `email_sent`,
                        `created_at`,
                        `completed_at`
                    FROM `fax_sent`",
            ],
            'v_export_voicemail' => [
                'requires' => ['voicemail_archive'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_voicemail` AS
                    SELECT
                        `id`,
                        `mailbox`,
                        CASE
                            WHEN `callerid` IS NULL OR `callerid` = '' THEN ''
                            WHEN CHAR_LENGTH(`callerid`) <= 4 THEN '****'
                            ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`callerid`) - 4), RIGHT(`callerid`, 4))
                        END AS `callerid_masked`,
                        `origtime`,
                        `duration`,
                        `archived_at`
                    FROM `voicemail_archive`",
            ],
            'v_export_phonebook_pii' => [
                'requires' => ['phonebook_contacts'],
                'security' => 'DEFINER',
                'sql' => "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_phonebook_pii` AS
                    SELECT
                        `id`,
                        `source`,
                        `external_id`,
                        `display_name`,
                        `first_name`,
                        `last_name`,
                        `company`,
                        `sub_extension`,
                        `phone_work`,
                        `phone_mobile`,
                        `phone_other`,
                        `email`,
                        `is_vip`,
                        `created_at`,
                        `updated_at`
                    FROM `phonebook_contacts`",
            ],
        ];
    }

    /**
     * Re-creates every canonical security view whose base tables/views exist.
     * Must be executed with migrator/DDL privileges so DEFINER views belong to
     * the local migrator account and INVOKER views keep SQL SECURITY INVOKER.
     *
     * @return list<string> Reapplied view names
     */
    public static function reapply(\PDO $pdo): array
    {
        $existing = $pdo->query(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchAll(\PDO::FETCH_COLUMN);
        $have = array_fill_keys(array_map('strval', $existing ?: []), true);

        $applied = [];
        foreach (self::definitions() as $name => $def) {
            $ready = true;
            foreach ($def['requires'] as $dep) {
                if (!isset($have[$dep])) {
                    $ready = false;
                    break;
                }
            }
            if (!$ready) {
                continue;
            }
            $pdo->exec($def['sql']);
            $have[$name] = true;
            $applied[] = $name;
        }
        return $applied;
    }
}
