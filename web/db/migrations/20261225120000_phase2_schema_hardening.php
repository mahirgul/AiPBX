<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

require_once dirname(__DIR__, 2) . '/src/db/SecurityViews.php';

/**
 * Phase 2 database integrity, privacy, foreign-key, and index hardening:
 *  - Redefines non-PII scheduled export views (`v_export_cdrs`, `v_export_queue_logs`)
 *    and re-asserts canonical `v_chat_users` (INVOKER) / `v_chat_settings` (DEFINER).
 *  - Widens `sys_users.role` to VARCHAR(64) (matching `sys_roles.role_key`) and
 *    `sys_call_history_hidden.call_key` to VARCHAR(150) (matching `asteriskcdr.uniqueid`).
 *  - Purges orphan rows and adds `ON DELETE CASCADE` FKs on `sys_mobile_devices`,
 *    `sys_microsoft_identity`, `pbx_fax_number_users`, and `pbx_fax_cover_templates`.
 *  - Adds missing composite/lookup indexes on high-volume tables and removes strictly
 *    prefix-subsumed redundant non-unique indexes.
 *  - Normalizes legacy MariaDB 11 `utf8mb4_uca1400_*` metadata tables to `utf8mb4_unicode_ci`.
 */
final class Phase2SchemaHardening extends AbstractMigration
{
    /** @var list<array{table: string, name: string, cols: string}> */
    private const ADDED_INDEXES = [
        ['table' => 'callcenter_notes', 'name' => 'idx_cc_notes_call_id', 'cols' => '`call_id`'],
        ['table' => 'callcenter_notes', 'name' => 'idx_cc_notes_phone', 'cols' => '`phone`'],
        ['table' => 'callcenter_notes', 'name' => 'idx_cc_notes_created', 'cols' => '`created_at`'],
        ['table' => 'asteriskcdr', 'name' => 'idx_cdr_userfield', 'cols' => '`userfield`(191)'],
        ['table' => 'cc_queue_logs', 'name' => 'idx_qlog_queue_time', 'cols' => '`queue_name`, `time_id`'],
        ['table' => 'cc_queue_logs', 'name' => 'idx_qlog_event_time', 'cols' => '`event`, `time_id`'],
        ['table' => 'cc_queue_logs', 'name' => 'idx_qlog_agent_time', 'cols' => '`agent`, `time_id`'],
        ['table' => 'pbx_signaling_events', 'name' => 'idx_sig_call_ts', 'cols' => '`call_id`, `ts`'],
        ['table' => 'pbx_signaling_events', 'name' => 'idx_sig_proto_ts', 'cols' => '`proto`, `ts`'],
        ['table' => 'chat_messages', 'name' => 'idx_chat_msg_attachment', 'cols' => '`attachment_url`(191)'],
        ['table' => 'sys_webhook_queue', 'name' => 'idx_whq_webhook_status', 'cols' => '`webhook_id`, `status`'],
        ['table' => 'sys_audit_log', 'name' => 'idx_audit_domain_created', 'cols' => '`domain`, `created_at`'],
        ['table' => 'sys_audit_log', 'name' => 'idx_audit_entity', 'cols' => '`entity_type`, `entity_id`'],
        ['table' => 'sys_login_logs', 'name' => 'idx_login_created', 'cols' => '`created_at`'],
    ];

    /** @var list<array{table: string, drop: string, coveredBy: string, restoreCols: string}> */
    private const REDUNDANT_INDEXES = [
        ['table' => 'asteriskcdr', 'drop' => 'calldate', 'coveredBy' => 'idx_cdr_date_disp', 'restoreCols' => '`calldate`'],
        ['table' => 'asteriskcdr', 'drop' => 'dst', 'coveredBy' => 'idx_cdr_dst_date', 'restoreCols' => '`dst`'],
        ['table' => 'cc_pause_logs', 'drop' => 'idx_agent', 'coveredBy' => 'idx_agent_status', 'restoreCols' => '`agent_extension`'],
        ['table' => 'fax_sent', 'drop' => 'idx_user', 'coveredBy' => 'idx_user_created', 'restoreCols' => '`user_id`'],
        ['table' => 'pbx_signaling_events', 'drop' => 'ts', 'coveredBy' => 'ts_2', 'restoreCols' => '`ts`'],
        ['table' => 'queues_details', 'drop' => 'idx_id', 'coveredBy' => 'PRIMARY', 'restoreCols' => '`id`'],
        ['table' => 'sip', 'drop' => 'idx_id', 'coveredBy' => 'PRIMARY', 'restoreCols' => '`id`'],
        ['table' => 'sys_pending_sync', 'drop' => 'domain', 'coveredBy' => 'uniq_pending_entity', 'restoreCols' => '`domain`'],
        ['table' => 'sys_role_permissions', 'drop' => 'role_key', 'coveredBy' => 'role_module', 'restoreCols' => '`role_key`'],
        ['table' => 'sys_user_qr_tokens', 'drop' => 'user_id', 'coveredBy' => 'user_id_2', 'restoreCols' => '`user_id`'],
        ['table' => 'voicemail_archive', 'drop' => 'mailbox', 'coveredBy' => 'mailbox_2', 'restoreCols' => '`mailbox`'],
    ];

    /** @var list<string> Metadata tables previously created without explicit COLLATE */
    private const UCA1400_CANDIDATE_TABLES = [
        'pbx_phone_model_settings',
        'pbx_phone_regions',
        'pbx_transports',
        'pbx_fax_number_users',
        'pbx_fax_cover_templates',
        'fw_disabled_rules',
    ];

    public function up(): void
    {
        // 1. Canonical privilege-boundary views (masks PII in v_export_cdrs & v_export_queue_logs).
        $pdo = $this->getAdapter()->getConnection();
        if ($pdo instanceof \PDO) {
            SecurityViews::reapply($pdo);
        }

        // 2. Widen sys_users.role to VARCHAR(64) to match sys_roles.role_key.
        if ($this->hasTable('sys_users') && $this->table('sys_users')->hasColumn('role')) {
            $roleCol = $this->fetchRow(
                "SELECT COLLATION_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_roles' AND COLUMN_NAME = 'role_key'"
            );
            $collation = (string) ($roleCol['COLLATION_NAME'] ?? 'utf8mb4_general_ci');
            if (!preg_match('/^[a-z0-9_]+$/i', $collation)) {
                $collation = 'utf8mb4_general_ci';
            }
            $hadRoleFk = $this->hasConstraint('sys_users', 'fk_users_role');
            if ($hadRoleFk) {
                $this->execute('ALTER TABLE `sys_users` DROP FOREIGN KEY `fk_users_role`');
            }
            $this->execute(
                "ALTER TABLE `sys_users` MODIFY COLUMN `role` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE {$collation} NOT NULL DEFAULT 'fax_user'"
            );
            if ($hadRoleFk && $this->hasTable('sys_roles')) {
                $this->execute(
                    'ALTER TABLE `sys_users` ADD CONSTRAINT `fk_users_role` FOREIGN KEY (`role`) REFERENCES `sys_roles` (`role_key`) ON UPDATE CASCADE'
                );
            }
        }

        // 3. Widen sys_call_history_hidden.call_key to VARCHAR(150) (matching asteriskcdr.uniqueid/linkedid).
        if ($this->hasTable('sys_call_history_hidden') && $this->table('sys_call_history_hidden')->hasColumn('call_key')) {
            $this->execute(
                'ALTER TABLE `sys_call_history_hidden` MODIFY COLUMN `call_key` VARCHAR(150) NOT NULL'
            );
        }

        // 4. Normalize any metadata tables created under MariaDB 11's default utf8mb4_uca1400_* collation.
        foreach (self::UCA1400_CANDIDATE_TABLES as $tbl) {
            if (!$this->hasTable($tbl)) {
                continue;
            }
            $row = $this->fetchRow(
                "SELECT TABLE_COLLATION FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tbl}'"
            );
            $tblColl = (string) ($row['TABLE_COLLATION'] ?? '');
            if (str_starts_with($tblColl, 'utf8mb4_uca1400')) {
                $this->execute("ALTER TABLE `{$tbl}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }
        }

        // 5. Purge orphans and add ON DELETE CASCADE foreign keys.
        $this->addCascadingFk('sys_mobile_devices', 'fk_mobile_devices_user', 'user_id', 'sys_users', 'id');
        $this->addCascadingFk('sys_microsoft_identity', 'fk_ms_identity_user', 'user_id', 'sys_users', 'id');
        $this->addCascadingFk('pbx_fax_number_users', 'fk_fax_num_users_user', 'user_id', 'sys_users', 'id');
        $this->addCascadingFk('pbx_fax_number_users', 'fk_fax_num_users_did', 'did_mapping_id', 'sys_did_mappings', 'id');
        $this->addCascadingFk('pbx_fax_cover_templates', 'fk_fax_cover_user', 'user_id', 'sys_users', 'id');

        // 6. Add missing composite/hot-path indexes.
        foreach (self::ADDED_INDEXES as $idx) {
            if ($this->hasTable($idx['table']) && !$this->hasIndexNamed($idx['table'], $idx['name'])) {
                $this->execute("ALTER TABLE `{$idx['table']}` ADD INDEX `{$idx['name']}` ({$idx['cols']})");
            }
        }

        // 7. Drop strictly prefix-subsumed redundant non-unique indexes.
        foreach (self::REDUNDANT_INDEXES as $idx) {
            if (
                $this->hasTable($idx['table'])
                && $this->hasIndexNamed($idx['table'], $idx['drop'])
                && $this->hasIndexNamed($idx['table'], $idx['coveredBy'])
            ) {
                $this->execute("ALTER TABLE `{$idx['table']}` DROP INDEX `{$idx['drop']}`");
            }
        }
    }

    public function down(): void
    {
        // Restore dropped redundant indexes.
        foreach (self::REDUNDANT_INDEXES as $idx) {
            if ($this->hasTable($idx['table']) && !$this->hasIndexNamed($idx['table'], $idx['drop'])) {
                $this->execute("ALTER TABLE `{$idx['table']}` ADD INDEX `{$idx['drop']}` ({$idx['restoreCols']})");
            }
        }

        // Drop added composite indexes.
        foreach (array_reverse(self::ADDED_INDEXES) as $idx) {
            if ($this->hasTable($idx['table']) && $this->hasIndexNamed($idx['table'], $idx['name'])) {
                $this->execute("ALTER TABLE `{$idx['table']}` DROP INDEX `{$idx['name']}`");
            }
        }

        // Drop added foreign keys.
        foreach ([
            ['pbx_fax_cover_templates', 'fk_fax_cover_user'],
            ['pbx_fax_number_users', 'fk_fax_num_users_did'],
            ['pbx_fax_number_users', 'fk_fax_num_users_user'],
            ['sys_microsoft_identity', 'fk_ms_identity_user'],
            ['sys_mobile_devices', 'fk_mobile_devices_user'],
        ] as [$table, $fkName]) {
            if ($this->hasTable($table) && $this->hasConstraint($table, $fkName)) {
                $this->execute("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$fkName}`");
            }
        }

        // Narrow call_key back safely if data fits.
        if ($this->hasTable('sys_call_history_hidden') && $this->table('sys_call_history_hidden')->hasColumn('call_key')) {
            $this->execute('DELETE FROM `sys_call_history_hidden` WHERE CHAR_LENGTH(`call_key`) > 64');
            $this->execute('ALTER TABLE `sys_call_history_hidden` MODIFY COLUMN `call_key` VARCHAR(64) NOT NULL');
        }

        // Restore prior v_export_cdrs and v_export_queue_logs definitions.
        if ($this->hasTable('cdrs')) {
            $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_cdrs` AS
                SELECT
                    `id`, `call_id`, `linkedid`,
                    CASE
                        WHEN `caller_num` IS NULL OR `caller_num` = '' THEN ''
                        WHEN CHAR_LENGTH(`caller_num`) <= 4 THEN '****'
                        ELSE CONCAT(REPEAT('*', CHAR_LENGTH(`caller_num`) - 4), RIGHT(`caller_num`, 4))
                    END AS `caller_num_masked`,
                    `queue_name`, `agent_extension`, `start_time`, `answer_time`, `end_time`,
                    `duration`, `billsec`, `ring_sec`, `status`, `did`, `device_type`, `created_at`
                FROM `cdrs`");
        }
        if ($this->hasTable('cc_queue_logs')) {
            $this->execute("CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_export_queue_logs` AS
                SELECT `id`, `created_at`, `time_id`, `call_id`, `queue_name`, `agent`, `event`,
                       `data1`, `data2`, `data3`, `data4`, `data5`
                FROM `cc_queue_logs`");
        }
    }

    private function hasIndexNamed(string $table, string $indexName): bool
    {
        $row = $this->fetchRow(
            "SELECT 1 AS ok FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND INDEX_NAME = '{$indexName}' LIMIT 1"
        );
        return !empty($row);
    }

    private function hasConstraint(string $table, string $constraintName): bool
    {
        $row = $this->fetchRow(
            "SELECT 1 AS ok FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND CONSTRAINT_NAME = '{$constraintName}' LIMIT 1"
        );
        return !empty($row);
    }

    private function addCascadingFk(string $table, string $fkName, string $col, string $refTable, string $refCol): void
    {
        if (!$this->hasTable($table) || !$this->hasTable($refTable) || $this->hasConstraint($table, $fkName)) {
            return;
        }
        // Purge orphan rows that would block FK creation on long-lived databases.
        $this->execute(
            "DELETE c FROM `{$table}` c LEFT JOIN `{$refTable}` p ON p.`{$refCol}` = c.`{$col}` WHERE p.`{$refCol}` IS NULL"
        );
        $this->execute(
            "ALTER TABLE `{$table}` ADD CONSTRAINT `{$fkName}` FOREIGN KEY (`{$col}`) REFERENCES `{$refTable}` (`{$refCol}`) ON DELETE CASCADE"
        );
    }
}
