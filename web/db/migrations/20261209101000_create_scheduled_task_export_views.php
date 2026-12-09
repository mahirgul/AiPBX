<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Creates least-privilege SQL SECURITY DEFINER read-only views for Wave 2
 * Scheduled Task isolated data exports.
 *
 * Ephemeral per-run MariaDB export users receive SELECT ONLY on the subset of
 * v_export_* views enabled by the task's configured data_scopes and
 * allow_personal_data flag. Sensitive columns (password_hash, sip_password,
 * reset tokens, SecretBox keys, storage object paths) are never exposed.
 */
final class CreateScheduledTaskExportViews extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_cdrs` AS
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
                `agent_extension`,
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
            FROM `cdrs`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_cdrs_pii` AS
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
                `recording_path`,
                `did`,
                `device_type`,
                `created_at`
            FROM `cdrs`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_queue_logs` AS
            SELECT
                `id`,
                `created_at`,
                `time_id`,
                `call_id`,
                `queue_name`,
                `agent`,
                `event`,
                `data1`,
                `data2`,
                `data3`,
                `data4`,
                `data5`
            FROM `cc_queue_logs`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_extensions` AS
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
            FROM `sys_users`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_extensions_pii` AS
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
            FROM `sys_users`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_faxes` AS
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
            FROM `fax_sent`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_voicemail` AS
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
            FROM `voicemail_archive`");

        $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_phonebook_pii` AS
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
            FROM `phonebook_contacts`");
    }

    public function down(): void
    {
        $views = [
            'v_export_phonebook_pii',
            'v_export_voicemail',
            'v_export_faxes',
            'v_export_extensions_pii',
            'v_export_extensions',
            'v_export_queue_logs',
            'v_export_cdrs_pii',
            'v_export_cdrs',
        ];
        foreach ($views as $view) {
            $this->execute("DROP VIEW IF EXISTS `{$view}`");
        }
    }
}
