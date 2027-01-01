<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/queue_helper.php';
require_once dirname(__DIR__, 2) . '/src/services/QueueService.php';
require_once dirname(__DIR__, 2) . '/src/services/ExtensionImportExportService.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginArchiveInstaller.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginManager.php';

/**
 * Regression tests for community issues #309, #310, #311, #312, and #313.
 */
final class CommunityIssues309To313Test extends TestCase
{
    use \ResetsSuperglobals;

    private PDO $db;
    private string $tempDir = '';

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $_SESSION['csrf_token'] = 'test-token';
        $_SESSION['user_id'] = 1;
        $_SESSION['user_role'] = 'admin';
        $_SESSION['user_roles'] = ['admin'];
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            @chmod($this->tempDir, 0755);
            foreach (glob($this->tempDir . '/.*') ?: [] as $f) {
                if (basename($f) === '.' || basename($f) === '..') {
                    continue;
                }
                @chmod($f, 0644);
                @unlink($f);
            }
            PluginArchiveInstaller::removeDirectoryRecursive($this->tempDir);
        }
    }

    private function cleanup(): void
    {
        $this->db->exec("DELETE FROM pbx_queues WHERE queue_name IN ('zz_iss313_q1', 'zz_iss313_q2')");
        $this->db->exec("DELETE FROM queues_details WHERE id IN ('zz_iss313_q1', 'zz_iss313_q2')");
        $this->db->exec("DELETE FROM cc_pause_logs WHERE agent_extension IN ('7313', '7314')");
        $this->db->exec("DELETE FROM sys_users WHERE extension IN ('7313', '7314', '7315', '7316') OR username IN ('ext7315', 'ext7316')");
        $this->db->exec("DELETE FROM sip WHERE id IN ('7315', '7316')");
        $this->db->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'zz-iss312-plugin'");
        $this->db->exec("DELETE FROM sys_plugins WHERE slug = 'zz-iss312-plugin'");
    }

    // ---- Issue #313: Removing paused static queue member closes cc_pause_logs ----

    public function testIssue313RemovingPausedStaticMemberClosesPauseWhenNoOtherQueueRemains(): void
    {
        $this->db->exec(
            "INSERT INTO sys_users (username, password_hash, full_name, extension, role, extension_type, is_active)
             VALUES ('iss313_a', 'hash', 'Agent 7313', '7313', 'cc_agent', 'sip', 1)"
        );

        $save1 = QueueService::saveQueue([
            'csrf_token' => 'test-token',
            'queue_name' => 'zz_iss313_q1',
            'title' => 'Issue 313 Q1',
            'member_mode' => ['7313' => 'static'],
            'is_active' => 1,
        ]);
        $this->assertTrue($save1['success']);
        $q1Id = (int) DBHelper::fetchColumn("SELECT id FROM pbx_queues WHERE queue_name = 'zz_iss313_q1'");

        $this->assertTrue(QueueHelper::pauseMember('7313', 'Coffee'));
        $openBefore = (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM cc_pause_logs WHERE agent_extension = '7313' AND status = 'PAUSED'");
        $this->assertSame(1, $openBefore);

        // Remove 7313 from q1 -> pause log must close automatically
        $save2 = QueueService::saveQueue([
            'csrf_token' => 'test-token',
            'queue_id' => $q1Id,
            'queue_name' => 'zz_iss313_q1',
            'title' => 'Issue 313 Q1',
            'member_mode' => [],
            'is_active' => 1,
        ]);
        $this->assertTrue($save2['success']);

        $row = DBHelper::fetchOne("SELECT status, end_time, duration FROM cc_pause_logs WHERE agent_extension = '7313' ORDER BY id DESC LIMIT 1");
        $this->assertSame('COMPLETED', $row['status']);
        $this->assertNotNull($row['end_time']);
    }

    public function testIssue313KeepsPauseOpenWhenMemberStillInAnotherActiveQueueAndClosesOnDisableOrDelete(): void
    {
        $this->db->exec(
            "INSERT INTO sys_users (username, password_hash, full_name, extension, role, extension_type, is_active)
             VALUES ('iss313_b', 'hash', 'Agent 7314', '7314', 'cc_agent', 'sip', 1)"
        );

        QueueService::saveQueue([
            'csrf_token' => 'test-token',
            'queue_name' => 'zz_iss313_q1',
            'title' => 'Q1',
            'member_mode' => ['7314' => 'static'],
            'is_active' => 1,
        ]);
        QueueService::saveQueue([
            'csrf_token' => 'test-token',
            'queue_name' => 'zz_iss313_q2',
            'title' => 'Q2',
            'member_mode' => ['7314' => 'static'],
            'is_active' => 1,
        ]);
        $q1Id = (int) DBHelper::fetchColumn("SELECT id FROM pbx_queues WHERE queue_name = 'zz_iss313_q1'");
        $q2Id = (int) DBHelper::fetchColumn("SELECT id FROM pbx_queues WHERE queue_name = 'zz_iss313_q2'");

        QueueHelper::pauseMember('7314', 'Lunch');

        // Disable q1 while 7314 is still static in q2 -> break must stay open
        $this->assertTrue(QueueService::toggleStatus($q1Id, 'test-token')['success']);
        $openAfterQ1 = (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM cc_pause_logs WHERE agent_extension = '7314' AND status = 'PAUSED'");
        $this->assertSame(1, $openAfterQ1);

        // Delete q2 (last remaining active queue) -> break must close
        $this->assertTrue(QueueService::deleteQueue($q2Id, 'test-token')['success']);
        $openAfterQ2 = (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM cc_pause_logs WHERE agent_extension = '7314' AND status = 'PAUSED'");
        $this->assertSame(0, $openAfterQ2);

        // Direct test of excludeQueue filtering stale Asterisk `queue show` lines before Apply
        QueueHelper::pauseMember('7314', 'StaleQueueCheck');
        $staleQueueShow = [
            'zz_iss313_q1 has 0 calls (max unlimited)',
            '   Members:',
            '      Agent 7314 (Local/7314@from-internal-pbx/n) (paused) has taken no calls yet',
        ];
        $this->assertFalse(QueueHelper::closeAgentPauseIfNotInAnyQueue($this->db, '7314', [], true, $staleQueueShow, 'other_queue'));
        $this->assertTrue(QueueHelper::closeAgentPauseIfNotInAnyQueue($this->db, '7314', [], true, $staleQueueShow, 'zz_iss313_q1'));
    }

    // ---- Issue #311: Plugin lock recovery on stale non-writable lock file ----

    public function testIssue311AcquirePluginLockRecoversStaleReadOnlyLockAndRemovesOnRelease(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/aipbx-lock-test-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0755, true);

        $lockPath = PluginArchiveInstaller::lockPath($this->tempDir, 'my-custom');
        file_put_contents($lockPath, 'stale');
        chmod($lockPath, 0444);

        $lock = PluginArchiveInstaller::acquirePluginLock($this->tempDir, 'my-custom');
        $this->assertIsResource($lock);
        PluginArchiveInstaller::releasePluginLock($lock, $lockPath, true);
        $this->assertFileDoesNotExist($lockPath);
    }

    // ---- Issue #312: Plugin sidebar group setting override & dashboard support ----

    public function testIssue312PluginSidebarGroupSettingOverrideAndDashboardGroup(): void
    {
        $this->assertTrue(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'zz-iss312-plugin',
            'hooks' => ['admin_page' => ['group' => 'integrations', 'group_setting' => 'menu_group']],
        ]));
        $this->assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'zz-iss312-plugin',
            'hooks' => ['admin_page' => ['group_setting' => '../bad key!']],
        ]));

        $plugin = [
            'slug' => 'zz-iss312-plugin',
            'category' => 'integration',
            'hooks' => ['admin_page' => ['group' => 'integrations', 'group_setting' => 'menu_group']],
        ];
        $this->assertSame('integrations', PluginManager::resolveAdminSidebarGroup($plugin));

        PluginManager::setSetting('zz-iss312-plugin', 'menu_group', 'dashboard', false);
        $this->assertSame('dashboard', PluginManager::resolveAdminSidebarGroup($plugin));

        PluginManager::setSetting('zz-iss312-plugin', 'menu_group', 'invalid_group_name', false);
        $this->assertSame('integrations', PluginManager::resolveAdminSidebarGroup($plugin));

        $sidebarSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/sidebar_menu.php');
        $this->assertStringContainsString("PluginManager::dynamicSidebarItems(\$isAdmin, 'dashboard')", $sidebarSrc);
    }

    // ---- Issue #309: Trunk transport dropdown has no hardcoded ports & is localized ----

    public function testIssue309TrunkTransportOptionsLocalizedWithoutHardcodedPorts(): void
    {
        $viewSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/views/trunks/index.php');
        $this->assertStringNotContainsString('UDP (5060 Standard)', $viewSrc);
        $this->assertStringNotContainsString('TCP (5060)', $viewSrc);
        $this->assertStringNotContainsString('TLS (5061 Encrypted SIP)', $viewSrc);
        $this->assertStringContainsString("t('trunks.transport_udp')", $viewSrc);
        $this->assertStringContainsString("t('trunks.transport_tls')", $viewSrc);
    }

    // ---- Issue #310: Extension CSV export & import ----

    public function testIssue310ExtensionCsvExportOmitsSecretsAndRoundTripImportsAndUpdates(): void
    {
        $csv = "\xEF\xBB\xBFextension;full_name;extension_type;is_active;outbound_group;transport;codecs;max_contacts\r\n"
            . "7315;Alice Csv;sip;1;2;udp;opus,alaw;3\r\n"
            . "7316;Bob Csv;sip;1;1;tls;alaw,ulaw;2\r\n";

        $parsed = ExtensionImportExportService::parse($csv);
        $this->assertTrue($parsed['success'], $parsed['error'] ?? '');
        $this->assertCount(2, $parsed['rows']);

        $validated = ExtensionImportExportService::validate($parsed['rows'], false);
        $this->assertSame([], $validated[2]['errors']);
        $this->assertSame('create', $validated[2]['mode']);

        $validOnly = array_map(static fn(array $item): array => $item['row'], $validated);
        $res = ExtensionImportExportService::import($validOnly, false, 'test-token');
        $this->assertSame(2, $res['created']);
        $this->assertSame(0, $res['updated']);
        $this->assertSame([], $res['failed']);
        $this->assertCount(2, $res['generated']);

        $origPw7315 = (string) DBHelper::fetchColumn("SELECT sip_password FROM sys_users WHERE extension = '7315'");
        $this->assertGreaterThanOrEqual(12, strlen($origPw7315));

        // Export must never contain the SIP password
        $exported = ExtensionImportExportService::exportCsv(
            [DBHelper::fetchOne("SELECT * FROM sys_users WHERE extension = '7315'")],
            ExtensionSipOptions::allStored()
        );
        $this->assertStringContainsString('7315;Alice Csv;sip', $exported);
        $this->assertStringNotContainsString($origPw7315, $exported);

        // Re-importing without updateExisting flags conflict; with updateExisting updates full_name and preserves SIP password
        $updateCsv = "extension;full_name;outbound_group\r\n7315;Alice Updated;3\r\n";
        $p2 = ExtensionImportExportService::parse($updateCsv);
        $this->assertTrue($p2['success']);

        $vNoUpdate = ExtensionImportExportService::validate($p2['rows'], false);
        $this->assertNotEmpty($vNoUpdate[2]['errors']);

        $vUpdate = ExtensionImportExportService::validate($p2['rows'], true);
        $this->assertSame([], $vUpdate[2]['errors']);
        $this->assertSame('update', $vUpdate[2]['mode']);

        $res2 = ExtensionImportExportService::import([2 => $vUpdate[2]['row']], true, 'test-token');
        $this->assertSame(0, $res2['created']);
        $this->assertSame(1, $res2['updated']);
        $this->assertSame('Alice Updated', DBHelper::fetchColumn("SELECT full_name FROM sys_users WHERE extension = '7315'"));
        $this->assertSame($origPw7315, DBHelper::fetchColumn("SELECT sip_password FROM sys_users WHERE extension = '7315'"));
    }
}
