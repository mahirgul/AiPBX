<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

/**
 * Guards Phase 2 database architectural, migration, FK, collation, and seed invariants.
 */
final class DatabaseSchemaIntegrityTest extends TestCase
{
    public function testMigrationsFollowArchitecturalAndReversibilityInvariants(): void
    {
        $migDir = dirname(__DIR__, 2) . '/db/migrations';
        $files = glob($migDir . '/*.php') ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $base = basename($file);
            $raw = (string) file_get_contents($file);

            // 1. No UTF-8 BOM
            $this->assertFalse(str_starts_with($raw, "\xEF\xBB\xBF"), "{$base} has a UTF-8 BOM");

            // 2. Axiomatic Design: migrations must never couple upward to services/controllers/config.php
            $this->assertDoesNotMatchRegularExpression(
                '#(?:require|include)(?:_once)?[^;]*(?:src/services/|src/controllers/|/config\.php)#i',
                $raw,
                "{$base} couples upward to portal runtime layers"
            );

            // 3. Migrations must never execute host filesystem deletes
            $this->assertDoesNotMatchRegularExpression(
                '#\b(?:unlink|rmdir)\s*\(#i',
                $raw,
                "{$base} modifies host filesystem directly"
            );

            // 4. Guarded change() breaks Phinx rollback (ProxyAdapter skips guarded blocks)
            if (preg_match('/function\s+change\s*\([^)]*\).*?(?=\n    (?:public|protected|private)\s+function|\z)/s', $raw, $m)) {
                foreach (['hasTable(', 'hasColumn(', 'hasIndex('] as $guard) {
                    $this->assertStringNotContainsString(
                        $guard,
                        $m[0],
                        "{$base} uses {$guard} inside change() — use explicit up()/down() instead"
                    );
                }
            }

            // 5. Raw SQL CREATE TABLE statements must specify COLLATE explicitly (avoids MariaDB 11 uca1400 drift)
            if (preg_match_all('/CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?\w+`?.*?ENGINE=InnoDB[^"\';]*/si', $raw, $matches)) {
                foreach ($matches[0] as $ddl) {
                    $this->assertStringContainsStringIgnoringCase(
                        'COLLATE',
                        $ddl,
                        "{$base} executes raw CREATE TABLE without explicit COLLATE"
                    );
                }
            }
        }
    }

    public function testSchemaColumnsCollationsIndexesAndCascadingForeignKeys(): void
    {
        $db = getDB();

        // sys_users.role matches sys_roles.role_key (64 chars)
        $roleLen = (int) $db->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_users' AND COLUMN_NAME = 'role'"
        )->fetchColumn();
        $this->assertSame(64, $roleLen);

        // sys_call_history_hidden.call_key matches asteriskcdr.uniqueid/linkedid (150 chars)
        $callKeyLen = (int) $db->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_call_history_hidden' AND COLUMN_NAME = 'call_key'"
        )->fetchColumn();
        $this->assertSame(150, $callKeyLen);

        // Zero MariaDB 11 default utf8mb4_uca1400_* collation drift on core tables
        $ucaTables = $db->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
               AND TABLE_NAME NOT LIKE 'plg\\_%'
               AND TABLE_COLLATION LIKE 'utf8mb4_uca1400%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([], $ucaTables, 'Tables still have MariaDB 11 uca1400 collation drift');

        // Required cascading FKs exist
        foreach ([
            ['sys_mobile_devices', 'fk_mobile_devices_user'],
            ['sys_microsoft_identity', 'fk_ms_identity_user'],
            ['pbx_fax_number_users', 'fk_fax_num_users_user'],
            ['pbx_fax_number_users', 'fk_fax_num_users_did'],
            ['pbx_fax_cover_templates', 'fk_fax_cover_user'],
        ] as [$tbl, $fk]) {
            $rule = $db->query(
                "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '{$tbl}' AND CONSTRAINT_NAME = '{$fk}'"
            )->fetchColumn();
            $this->assertSame('CASCADE', $rule, "Missing ON DELETE CASCADE FK {$fk} on {$tbl}");
        }

        // Functional cascade check: deleting a user deletes their mobile devices & Microsoft identity bindings
        $uname = 'zz_fk_cascade_' . bin2hex(random_bytes(4));
        $db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, extension, extension_type, is_active, role)
             VALUES (?, 'x', 'FK Cascade Test', '9981', 'sip', 1, 'user')"
        )->execute([$uname]);
        $uid = (int) $db->lastInsertId();
        $idKey = hash('sha256', $uname);
        $appKey = hash('sha256', 'app-' . $uname);
        try {
            $db->prepare(
                "INSERT INTO sys_mobile_devices (user_id, extension, fcm_token, push_type, device_id, platform, is_active)
                 VALUES (?, '9981', 'tok', 'fcm', 'dev_fk_test', 'android', 1)"
            )->execute([$uid]);
            $db->prepare(
                'INSERT INTO sys_microsoft_identity (identity_key, app_key, user_id) VALUES (?, ?, ?)'
            )->execute([$idKey, $appKey, $uid]);

            $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$uid]);

            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sys_mobile_devices WHERE user_id = {$uid}")->fetchColumn());
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sys_microsoft_identity WHERE user_id = {$uid}")->fetchColumn());
        } finally {
            $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$uid]);
        }

        // Key hot-path composite indexes exist
        foreach ([
            ['callcenter_notes', 'idx_cc_notes_call_id'],
            ['asteriskcdr', 'idx_cdr_userfield'],
            ['cc_queue_logs', 'idx_qlog_queue_time'],
            ['pbx_signaling_events', 'idx_sig_call_ts'],
            ['chat_messages', 'idx_chat_msg_attachment'],
            ['sys_webhook_queue', 'idx_whq_webhook_status'],
            ['sys_audit_log', 'idx_audit_domain_created'],
            ['sys_login_logs', 'idx_login_created'],
        ] as [$tbl, $idx]) {
            $found = $db->query(
                "SELECT 1 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tbl}' AND INDEX_NAME = '{$idx}' LIMIT 1"
            )->fetchColumn();
            $this->assertNotFalse($found, "Missing hot-path index {$idx} on {$tbl}");
        }
    }

    public function testSeedSqlIsCleanAndIncludesPhonebookPermissions(): void
    {
        $seed = (string) file_get_contents(dirname(__DIR__, 3) . '/db/seed.sql');
        $this->assertStringNotContainsString('UNIQUE_CHECKS=0', $seed);
        $this->assertStringNotContainsString('LOCK TABLES', $seed);
        $this->assertStringNotContainsString('phinx_migrations', $seed);

        foreach (['admin', 'cc_manager', 'cc_agent', 'user', 'fax_user', 'read_only_admin'] as $role) {
            $this->assertStringContainsString("('{$role}','phonebook',", $seed, "Missing phonebook permission for {$role} in db/seed.sql");
        }
    }
}
