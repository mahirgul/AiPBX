<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/repositories/QueueRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/QueueService.php';
require_once dirname(__DIR__, 2) . '/src/queue_helper.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncQueues.php';

final class QueueMembershipTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
        $db = getDB();

        // Seed users for testing queue membership & role separation
        $db->exec("DELETE FROM sys_users WHERE extension IN ('2001', '2002', '2003', '2004', '2005', '2006')");
        $stmt = $db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, extension, role, extension_type, is_active)
             VALUES (?, 'hash', ?, ?, ?, ?, ?)"
        );
        $stmt->execute(['agent1', 'Agent One', '2001', 'cc_agent', 'sip', 1]);
        $stmt->execute(['user1', 'User One', '2002', 'user', 'sip', 1]);
        $stmt->execute(['admin1', 'Admin One', '2003', 'admin', 'sip', 1]);
        $stmt->execute(['manager1', 'Manager One', '2004', 'cc_manager', 'sip', 1]);
        $stmt->execute(['fax1', 'Fax One', '2005', 'fax_user', 'fax', 1]);
        $stmt->execute(['inactive_agent', 'Inactive Agent', '2006', 'cc_agent', 'sip', 0]);
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_users WHERE extension IN ('2001', '2002', '2003', '2004', '2005', '2006')");
    }

    public function testQueueAgentsIncludesAdminsManagersAndFiltersOutFaxAndInactive(): void
    {
        $agents = QueueRepository::queueAgents();
        $agentExts = array_column($agents, 'extension');

        $this->assertContains('2001', $agentExts, 'cc_agent must be included in queue agents');
        $this->assertContains('2002', $agentExts, 'user must be included in queue agents');
        $this->assertContains('2003', $agentExts, 'admin with extension must be included in queue agents');
        $this->assertContains('2004', $agentExts, 'cc_manager with extension must be included in queue agents');
        $this->assertNotContains('2005', $agentExts, 'fax_user must NOT be included in queue agents');
        $this->assertNotContains('2006', $agentExts, 'inactive agent must NOT be included in queue agents');
    }

    public function testQueueManagersFiltersOutAgentsFaxAndInactive(): void
    {
        $managers = QueueRepository::queueManagers();
        $managerExts = array_column($managers, 'extension');

        $this->assertContains('2003', $managerExts, 'admin must be included in queue managers');
        $this->assertContains('2004', $managerExts, 'cc_manager must be included in queue managers');
        $this->assertNotContains('2001', $managerExts, 'cc_agent must NOT be included in queue managers');
        $this->assertNotContains('2002', $managerExts, 'user must NOT be included in queue managers');
        $this->assertNotContains('2005', $managerExts, 'fax_user must NOT be included in queue managers');
        $this->assertNotContains('2006', $managerExts, 'inactive manager must NOT be included in queue managers');
    }

    public function testQueueServiceSavesStaticAndDynamicMembers(): void
    {
        $_SESSION['csrf_token'] = 'test-token';
        $_SESSION['user_id'] = 1;

        $post = [
            'csrf_token' => 'test-token',
            'queue_name' => 'sales_queue',
            'title' => 'Sales Queue',
            'strategy' => 'rrmemory',
            'member_mode' => [
                '2001' => 'static',
                '2002' => 'dynamic',
                '2003' => '', // none
            ],
            'supervisors' => ['2004'],
            'is_active' => 1,
        ];

        $res = QueueService::saveQueue($post);
        $this->assertTrue($res['success']);

        $db = getDB();
        $row = $db->query("SELECT members_json, static_members_json, supervisors_json FROM pbx_queues WHERE queue_name = 'sales_queue'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row);

        $members = json_decode($row['members_json'], true);
        $static = json_decode($row['static_members_json'], true);
        $supervisors = json_decode($row['supervisors_json'], true);

        $this->assertEquals(['2001', '2002'], $members);
        $this->assertEquals(['2001'], $static);
        $this->assertEquals(['2004'], $supervisors);

        // Helper tests
        $this->assertTrue(QueueHelper::isStaticMember('2001', 'sales_queue'));
        $this->assertFalse(QueueHelper::isStaticMember('2002', 'sales_queue'));
        $this->assertFalse(QueueHelper::isStaticMember('2003', 'sales_queue'));

        $this->assertEquals(['sales_queue'], QueueHelper::staticQueuesOf('2001'));
        $this->assertEmpty(QueueHelper::staticQueuesOf('2002'));

        // Static member cannot exit queue
        $this->assertFalse(QueueHelper::setMembership('2001', 'sales_queue', false), 'Static member must not be allowed to leave');
    }

    public function testSyncQueuesGeneratesStaticMemberDirective(): void
    {
        $_SESSION['csrf_token'] = 'test-token';
        $_SESSION['user_id'] = 1;

        $post = [
            'csrf_token' => 'test-token',
            'queue_name' => 'support_queue',
            'title' => 'Support Queue',
            'strategy' => 'ringall',
            'member_mode' => [
                '2001' => 'static',
                '2002' => 'dynamic',
            ],
            'is_active' => 1,
        ];

        QueueService::saveQueue($post);
        syncAllQueues();

        $confPath = ASTERISK_PBX_DIR . '/queues_pbx.conf';
        $this->assertFileExists($confPath);
        $confContent = (string)file_get_contents($confPath);

        $this->assertStringContainsString('[support_queue]', $confContent);
        $this->assertStringContainsString('member => Local/2001@from-internal-pbx/n,0,Agent 2001,hint:2001@from-internal-pbx', $confContent);
        // Dynamic member (2002) should NOT be statically written in queues.conf
        $this->assertStringNotContainsString('member => Local/2002@from-internal-pbx/n', $confContent);
    }

    public function testDisablingQueueRemovesItsGeneratedConfiguration(): void
    {
        $_SESSION['csrf_token'] = 'test-token';
        $_SESSION['user_id'] = 1;
        $name = 'zz_disabled_queue_test';
        try {
            $result = QueueService::saveQueue([
                'csrf_token' => 'test-token', 'queue_name' => $name,
                'title' => 'Disabled queue test', 'strategy' => 'ringall',
                'member_mode' => ['2001' => 'static'], 'is_active' => 1,
            ]);
            $this->assertTrue($result['success']);
            syncAllQueues();
            $file = ASTERISK_PBX_DIR . '/queues_pbx.conf';
            $this->assertStringContainsString('[' . $name . ']', file_get_contents($file));
            $queueId = (int) DBHelper::fetchColumn('SELECT id FROM pbx_queues WHERE queue_name = ?', [$name]);
            $this->assertTrue(QueueService::toggleStatus($queueId, 'test-token')['success']);
            syncAllQueues();
            $this->assertStringNotContainsString('[' . $name . ']', file_get_contents($file));
        } finally {
            getDB()->prepare('DELETE FROM pbx_queues WHERE queue_name = ?')->execute([$name]);
            syncAllQueues();
        }
    }

    public function testPartialQueueEditPreservesSettingsAndBindsTheStoredId(): void
    {
        $_SESSION['csrf_token'] = 'test-token';
        $name = 'zz_partial_queue';
        try {
            $saved = QueueService::saveQueue([
                'csrf_token' => 'test-token', 'queue_name' => $name, 'title' => 'Partial edit',
                'record_mode' => 'off', 'members' => ['2001', '2002'], 'static_members' => ['2001'],
                'supervisors' => ['2004'],
            ]);
            $this->assertTrue($saved['success']);
            $read = static fn() => DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE queue_name = ?', [$name]);
            // The database can retain an entry trigger while recording is disabled.
            getDB()->prepare("UPDATE pbx_queues SET record_mode = 'enter' WHERE queue_name = ?")->execute([$name]);
            $before = $read();
            $edit = QueueService::editPayload($before, [
                'csrf_token' => 'test-token', 'queue_id' => 0, 'timeout' => 23,
            ]);
            $this->assertSame((int) $before['id'], $edit['queue_id']);
            $this->assertTrue(QueueService::saveQueue($edit)['success']);
            $after = $read();
            $this->assertSame(23, (int) $after['timeout']);
            $this->assertSame(0, (int) $after['record_enabled']);
            $this->assertSame('enter', $after['record_mode']);
            foreach (['members_json', 'static_members_json', 'supervisors_json'] as $field) {
                $this->assertSame($before[$field], $after[$field]);
            }

            $this->assertTrue(QueueService::saveQueue(QueueService::editPayload($after, [
                'csrf_token' => 'test-token', 'supervisors' => [], 'record_mode' => 'enter',
            ]))['success']);
            $after = $read();
            $this->assertSame('[]', $after['supervisors_json']);
            $this->assertNull($after['supervisor_extension']);
            $this->assertSame(1, (int) $after['record_enabled']);
            $this->assertSame('enter', $after['record_mode']);
        } finally {
            $id = (int) DBHelper::fetchColumn('SELECT id FROM pbx_queues WHERE queue_name = ?', [$name]);
            if ($id > 0) {
                QueueService::deleteQueue($id, 'test-token');
            }
        }
    }

    public function testQueuePauseAndUnpauseHelper(): void
    {
        $db = getDB();

        // 1. Pause member with reason
        $this->assertTrue(QueueHelper::pauseMember('2001', 'Yemek Molası'));

        $row = $db->query("SELECT * FROM cc_pause_logs WHERE agent_extension = '2001' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row);
        $this->assertSame('PAUSED', $row['status']);
        $this->assertSame('Yemek Molası', $row['pause_reason']);
        $this->assertNull($row['end_time']);

        // 2. Unpause member
        $this->assertTrue(QueueHelper::unpauseMember('2001'));

        $rowAfter = $db->query("SELECT * FROM cc_pause_logs WHERE id = " . intval($row['id']))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('COMPLETED', $rowAfter['status']);
        $this->assertNotNull($rowAfter['end_time']);
    }

    public function testSyncFeatureCodesGeneratesPauseAndUnpause(): void
    {
        require_once dirname(__DIR__, 2) . '/src/sync/SyncFeatureCodes.php';

        syncFeatureCodes();

        $confPath = ASTERISK_PBX_DIR . '/extensions_featurecodes.conf';
        $this->assertFileExists($confPath);
        $conf = (string)file_get_contents($confPath);

        // *22 default pause (bound to authenticated PJSIP endpoint FC_EXT, not spoofable CALLERID)
        $this->assertStringContainsString('exten => *22,1,NoOp(Feature Code queue_pause (default)', $conf);
        $this->assertStringContainsString('Set(FC_EXT=${FILTER(0-9,${CUT(CHANNEL(endpoint),-,1)})})', $conf);
        $this->assertStringContainsString('feature_code_action.php queue_pause ${FC_EXT} 1', $conf);

        // *22<id> custom break reason
        $this->assertStringContainsString('exten => _*22.,1,NoOp(Feature Code queue_pause', $conf);
        $this->assertStringContainsString('Set(REASON_ID=${FILTER(0-9,${EXTEN:3})})', $conf);
        $this->assertStringContainsString('feature_code_action.php queue_pause ${FC_EXT} ${REASON_ID}', $conf);

        // *23 unpause
        $this->assertStringContainsString('exten => *23,1,NoOp(Feature Code queue_unpause', $conf);
        $this->assertStringContainsString('feature_code_action.php queue_unpause ${FC_EXT}', $conf);
    }
}
