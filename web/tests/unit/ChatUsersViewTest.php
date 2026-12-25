<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/db/SecurityViews.php';

/**
 * The chat service reads users through v_chat_users, not sys_users: the view's columns are the contract between the two.
 * Every column below is read by chat/*.go; a column added to sys_users reaches chat only when it is added here on purpose.
 */
final class ChatUsersViewTest extends TestCase
{
    private const COLUMNS = SecurityViews::CHAT_USERS_COLUMNS;

    protected function setUp(): void
    {
        Fixtures::load();
    }

    public function testTheViewHoldsExactlyWhatChatReads(): void
    {
        $cols = getDB()->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_users' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(self::COLUMNS, $cols);
        $view = (string) getDB()->query("SELECT SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_users'")->fetchColumn();
        $this->assertSame('INVOKER', $view, 'the view must not give chat more than its own database user may read');
    }

    public function testChatSettingsViewOnlyExposesAllowlistedKeys(): void
    {
        $db = getDB();
        $cols = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_settings' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['setting_key', 'setting_value'], $cols);
        $sec = (string) $db->query("SELECT SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_settings'")->fetchColumn();
        $this->assertSame('DEFINER', $sec);

        // Insert a non-allowlisted sensitive key and an allowlisted key, then verify projection.
        $db->prepare("REPLACE INTO sys_settings (setting_key, setting_value) VALUES ('zz_secret_key_test', 'topsecret'), ('chat_delete_window_minutes', '15')")->execute();
        try {
            $keys = $db->query('SELECT setting_key FROM v_chat_settings')->fetchAll(PDO::FETCH_COLUMN);
            $this->assertNotContains('zz_secret_key_test', $keys, 'non-allowlisted sys_settings key leaked through v_chat_settings');
            $this->assertContains('chat_delete_window_minutes', $keys);
            foreach ($keys as $k) {
                $this->assertContains($k, SecurityViews::CHAT_SETTINGS_KEYS);
            }
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key = 'zz_secret_key_test'");
        }
    }

    public function testSecurityViewsReapplyRestoresTamperedInvokerView(): void
    {
        $db = getDB();
        // Simulate a tampered or downgraded backup view (DEFINER exposing password_hash).
        $db->exec('CREATE OR REPLACE SQL SECURITY DEFINER VIEW `v_chat_users` AS SELECT `id`, `password_hash` FROM `sys_users`');
        $tamperedSec = (string) $db->query("SELECT SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_users'")->fetchColumn();
        $this->assertSame('DEFINER', $tamperedSec);

        $reapplied = SecurityViews::reapply($db);
        $this->assertContains('v_chat_users', $reapplied);
        $this->assertContains('v_chat_settings', $reapplied);

        $restoredSec = (string) $db->query("SELECT SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_users'")->fetchColumn();
        $this->assertSame('INVOKER', $restoredSec);
        $restoredCols = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v_chat_users' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(self::COLUMNS, $restoredCols);
    }

    public function testChatSourceNamesNoUserTableButTheView(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/chat/*.go');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            if (str_ends_with($file, '_test.go')) {
                continue;
            }
            $this->assertStringNotContainsString('sys_users', (string) file_get_contents($file), basename($file) . ' reads sys_users directly');
        }
    }

    public function testViewRowsFollowTheUserTable(): void
    {
        $db = getDB();
        $row = $db->query("SELECT id, extension, role FROM sys_users WHERE extension IS NOT NULL AND extension != '' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row, 'the fixtures hold a user with an extension');
        $st = $db->prepare('SELECT extension, role FROM v_chat_users WHERE id = ?');
        $st->execute([$row['id']]);
        $this->assertSame([(string) $row['extension'], (string) $row['role']], array_map('strval', array_values((array) $st->fetch(PDO::FETCH_ASSOC))));
    }
}
