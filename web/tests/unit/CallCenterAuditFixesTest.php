<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/core/BaseRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/PauseReasonRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/PauseReasonService.php';
require_once dirname(__DIR__, 2) . '/src/repositories/QueueLogRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/CcBoardRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/QueueService.php';
require_once dirname(__DIR__, 2) . '/src/queue_helper.php';

if (!defined('CC_DISPATCH_ACTIVE')) {
    define('CC_DISPATCH_ACTIVE', true);
}
require_once dirname(__DIR__, 2) . '/api/cc_actions/cc_lib.php';
require_once dirname(__DIR__, 2) . '/api/cc_actions/agent_state.php';
$action = '';
require_once dirname(__DIR__, 2) . '/api/cc_actions/board.php';

final class CallCenterAuditFixesTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
        putenv('AIPBX_NO_ASTERISK=1');
    }

    public function testPauseReasonEnforceAutoUnpauseClosesExpiredAutoBreakOnly(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM cc_pause_reasons WHERE code IN ('zz_auto', 'zz_manual')");
        $db->exec("DELETE FROM cc_pause_logs WHERE agent_extension IN ('9891', '9892', '9893')");
        try {
            PauseReasonRepository::saveReason(0, 'zz_auto', 'ZZ Auto Break', '☕', 10, 99, 1, 1, 1);
            PauseReasonRepository::saveReason(0, 'zz_manual', 'ZZ Manual Break', '☕', 10, 100, 1, 1, 0);

            // 9891: auto_unpause=1, 15 min elapsed -> must be unpaused
            $db->exec("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status)
                VALUES ('9891', 'A1', 'ZZ Auto Break', DATE_SUB(NOW(), INTERVAL 15 MINUTE), 'PAUSED')");
            // 9892: auto_unpause=1, 3 min elapsed -> must stay paused
            $db->exec("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status)
                VALUES ('9892', 'A2', 'ZZ Auto Break', DATE_SUB(NOW(), INTERVAL 3 MINUTE), 'PAUSED')");
            // 9893: auto_unpause=0, 20 min elapsed -> must stay paused
            $db->exec("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status)
                VALUES ('9893', 'A3', 'ZZ Manual Break', DATE_SUB(NOW(), INTERVAL 20 MINUTE), 'PAUSED')");

            $count = PauseReasonService::enforceAutoUnpause();
            $this->assertGreaterThanOrEqual(1, $count);

            $st = $db->query("SELECT agent_extension, status FROM cc_pause_logs WHERE agent_extension IN ('9891','9892','9893')")->fetchAll(PDO::FETCH_KEY_PAIR);
            $this->assertSame('COMPLETED', $st['9891']);
            $this->assertSame('PAUSED', $st['9892']);
            $this->assertSame('PAUSED', $st['9893']);
        } finally {
            $db->exec("DELETE FROM cc_pause_logs WHERE agent_extension IN ('9891', '9892', '9893')");
            $db->exec("DELETE FROM cc_pause_reasons WHERE code IN ('zz_auto', 'zz_manual')");
        }
    }

    public function testSyncFromAsteriskPreservesSameSecondMultiQueueEventsAndDeduplicates(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM asteriskqueue WHERE queuename IN ('zz_sync_q1', 'zz_sync_q2')");
        $db->exec("DELETE FROM cc_queue_logs WHERE queue_name IN ('zz_sync_q1', 'zz_sync_q2')");
        try {
            $maxTs = max(time(), (int) $db->query('SELECT IFNULL(MAX(time_id), 0) FROM cc_queue_logs')->fetchColumn());
            $tsStr = date('Y-m-d H:i:s', $maxTs + 60);
            $ins = $db->prepare('INSERT INTO asteriskqueue (time, callid, queuename, agent, event, data1) VALUES (?, ?, ?, ?, ?, ?)');
            // Same timestamp, callid, event, agent across TWO distinct queues
            $ins->execute([$tsStr . '.100000', 'NONE', 'zz_sync_q1', 'Local/9891@from-internal-pbx/n', 'PAUSE', 'Lunch']);
            $ins->execute([$tsStr . '.200000', 'NONE', 'zz_sync_q2', 'Local/9891@from-internal-pbx/n', 'PAUSE', 'Lunch']);

            $first = QueueLogRepository::syncFromAsterisk($db);
            $this->assertGreaterThanOrEqual(2, $first, 'Both queues must sync even when events share the same second');

            $second = QueueLogRepository::syncFromAsterisk($db);
            $this->assertSame(0, $second, 'Re-syncing must not insert duplicate rows');

            $queues = $db->query("SELECT queue_name FROM cc_queue_logs WHERE queue_name IN ('zz_sync_q1', 'zz_sync_q2') ORDER BY queue_name")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['zz_sync_q1', 'zz_sync_q2'], $queues);
        } finally {
            $db->exec("DELETE FROM asteriskqueue WHERE queuename IN ('zz_sync_q1', 'zz_sync_q2')");
            $db->exec("DELETE FROM cc_queue_logs WHERE queue_name IN ('zz_sync_q1', 'zz_sync_q2')");
        }
    }

    public function testZeroWrapupAndZeroAnnounceFrequencyArePreserved(): void
    {
        $_SESSION['csrf_token'] = 'cc-audit-csrf';
        $_SESSION['user_id'] = 1;
        $qName = 'zz_zero_timers_q';
        $db = getDB();
        $db->prepare('DELETE FROM pbx_queues WHERE queue_name = ?')->execute([$qName]);
        QueueHelper::deleteDetails($qName);
        try {
            $res = QueueService::saveQueue([
                'csrf_token' => 'cc-audit-csrf',
                'queue_name' => $qName,
                'title' => 'Zero Timers Queue',
                'wrapuptime' => '0',
                'announce_frequency' => '0',
                'is_active' => 1,
            ]);
            $this->assertTrue($res['success']);
            $row = DBHelper::fetchOne('SELECT wrapuptime, announce_frequency FROM pbx_queues WHERE queue_name = ?', [$qName]);
            $this->assertSame(0, (int) $row['wrapuptime']);
            $this->assertSame(0, (int) $row['announce_frequency']);

            $details = QueueHelper::getDetailsMap($qName);
            $this->assertSame('0', $details['wrapuptime']);
            $this->assertSame('0', $details['announce-frequency']);
        } finally {
            $db->prepare('DELETE FROM pbx_queues WHERE queue_name = ?')->execute([$qName]);
            QueueHelper::deleteDetails($qName);
        }
    }

    public function testBoardLiveStatsDeduplicatesAgentsAcrossMultipleQueues(): void
    {
        $raw = [
            'q_sales has 2 calls (max unlimited) in \'rrmemory\' strategy',
            '   Members:',
            '      Agent 1001 (Local/1001@from-internal-pbx/n) (dynamic) (In use) has taken 1 calls',
            '      Agent 1002 (Local/1002@from-internal-pbx/n) (dynamic) (Not in use) has taken 0 calls',
            '      Agent 1003 (Local/1003@from-internal-pbx/n) (dynamic) (paused:Lunch was 45 secs ago) (Not in use) has taken 0 calls',
            'q_support has 1 calls (max unlimited) in \'rrmemory\' strategy',
            '   Members:',
            '      Agent 1001 (Local/1001@from-internal-pbx/n) (dynamic) (In use) has taken 1 calls',
            '      Agent 1002 (Local/1002@from-internal-pbx/n) (dynamic) (Not in use) has taken 0 calls',
            '      Agent 1004 (Local/1004@from-internal-pbx/n) (dynamic) (Unavailable) has taken 0 calls',
        ];
        $parsed = parseAsteriskQueuesOutput($raw);
        $this->assertSame('Lunch', $parsed['q_sales']['members']['1003']['pause_reason']);
        $this->assertSame(45, $parsed['q_sales']['members']['1003']['pause_secs']);

        $dbQueues = [
            ['queue_name' => 'q_sales', 'members_json' => '["1001","1002","1003"]'],
            ['queue_name' => 'q_support', 'members_json' => '["1001","1002","1004"]'],
        ];

        $all = ccBoardLiveStats($dbQueues, $parsed, null);
        $this->assertSame(3, $all['waiting_calls']);
        $this->assertSame(4, $all['agents_total'], '4 unique extensions across both queues, not 6');
        $this->assertSame(3, $all['agents_logged_in'], '1001, 1002, 1003 reachable (1004 unavailable), deduplicated');
        $this->assertSame(1, $all['agents_available'], 'only 1002 is idle & unpaused');
        $this->assertSame(1, $all['active_calls'], '1001 is on 1 call, not counted twice');

        $scoped = ccBoardLiveStats($dbQueues, $parsed, ['q_support']);
        $this->assertSame(1, $scoped['waiting_calls']);
        $this->assertSame(3, $scoped['agents_total']);
        $this->assertSame(2, $scoped['agents_logged_in']);
    }

    public function testCcLiveCallsRespectsQueueAndExtensionScope(): void
    {
        $qLines = [
            'q_sales has 1 calls (max unlimited) in \'rrmemory\' strategy',
            '   Callers:',
            '      1. PJSIP/trunk-00000001 (wait: 0:15, prio: 0)',
            'q_vip has 1 calls (max unlimited) in \'rrmemory\' strategy',
            '   Callers:',
            '      1. PJSIP/trunk-00000002 (wait: 0:30, prio: 0)',
        ];
        $chLines = [
            'PJSIP/trunk-00000001!from-trunk!s!1!Up!Queue!q_sales!05321111111!!0!3!15!!1700.1',
            'PJSIP/trunk-00000002!from-trunk!s!1!Up!Queue!q_vip!05322222222!!0!3!30!!1700.2',
            'PJSIP/1001-sip-00000003!from-internal!1001!1!Up!AppQueue!!05323333333!!0!3!42!b1!1700.3',
            'PJSIP/9000-sip-00000004!from-internal!9000!1!Up!Dial!!05329999999!!0!3!99!b2!1700.4',
        ];

        $scoped = ccLiveCalls(getDB(), $qLines, $chLines, ['q_sales'], ['1001']);
        $this->assertCount(1, $scoped['waiting_calls']);
        $this->assertSame('q_sales', $scoped['waiting_calls'][0]['queue']);
        $this->assertCount(1, $scoped['active_calls']);
        $this->assertSame('PJSIP/1001-sip-00000003', $scoped['active_calls'][0]['channel']);
    }

    public function testCloseAgentPauseIfNotInAnyQueueClosesWhenEmptyAndKeepsWhenInOtherQueue(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM cc_pause_logs WHERE agent_extension = '9895'");
        try {
            $db->exec("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status)
                VALUES ('9895', 'Agent 9895', 'Break', NOW(), 'PAUSED')");

            $stillInOther = ['q_other has 0 calls', '   Agent 9895 (Local/9895@from-internal-pbx/n) (dynamic) (Not in use)'];
            $this->assertFalse(closeAgentPauseIfNotInAnyQueue($db, '9895', [], true, $stillInOther));
            $this->assertSame('PAUSED', $db->query("SELECT status FROM cc_pause_logs WHERE agent_extension = '9895'")->fetchColumn());

            $this->assertTrue(closeAgentPauseIfNotInAnyQueue($db, '9895', [], true, ['q_other has 0 calls']));
            $this->assertSame('COMPLETED', $db->query("SELECT status FROM cc_pause_logs WHERE agent_extension = '9895'")->fetchColumn());
        } finally {
            $db->exec("DELETE FROM cc_pause_logs WHERE agent_extension = '9895'");
        }
    }

    public function testSanitizePauseReasonStripsCliMetacharacters(): void
    {
        $this->assertSame('Lunch break', QueueHelper::sanitizePauseReason("  Lunch \"break\";\n"));
        $this->assertSame('Break', QueueHelper::sanitizePauseReason("\"\n;"));
    }

    public function testPauseReasonSaveSanitizesConsistentlyWithQueueHelperForAutoUnpause(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM cc_pause_reasons WHERE code IN ('zz_san_auto', 'zz_san_empty')");
        $db->exec("DELETE FROM cc_pause_logs WHERE agent_extension = '9896'");
        try {
            $rawName = '  "Lunch"; \\Break ' . str_repeat('X', 70);
            $expected = QueueHelper::sanitizePauseReason($rawName);
            $this->assertSame(64, mb_strlen($expected));
            $this->assertStringNotContainsString('"', $expected);
            $this->assertStringNotContainsString(';', $expected);
            $this->assertStringNotContainsString('\\', $expected);

            PauseReasonRepository::saveReason(0, 'zz_san_auto', $rawName, '☕', 5, 101, 1, 1, 1);
            $stored = (string) $db->query("SELECT name FROM cc_pause_reasons WHERE code = 'zz_san_auto'")->fetchColumn();
            $this->assertSame($expected, $stored, 'stored pause reason must match QueueHelper::sanitizePauseReason()');

            // Verify enforceAutoUnpause() SQL join matches the sanitized pause_reason in cc_pause_logs.
            $loggedReason = QueueHelper::sanitizePauseReason($stored);
            $db->prepare("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status)
                VALUES ('9896', 'Agent 9896', ?, DATE_SUB(NOW(), INTERVAL 10 MINUTE), 'PAUSED')")
                ->execute([$loggedReason]);

            $count = PauseReasonService::enforceAutoUnpause();
            $this->assertGreaterThanOrEqual(1, $count);
            $this->assertSame('COMPLETED', $db->query("SELECT status FROM cc_pause_logs WHERE agent_extension = '9896'")->fetchColumn());

            // Pure metacharacter names become empty after sanitization and must be rejected.
            $threw = false;
            try {
                PauseReasonRepository::saveReason(0, 'zz_san_empty', "\";\\\n", '☕', 5, 102, 1, 1, 0);
            } catch (\RuntimeException $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'pause reason made solely of stripped metacharacters must be rejected');
        } finally {
            $db->exec("DELETE FROM cc_pause_logs WHERE agent_extension = '9896'");
            $db->exec("DELETE FROM cc_pause_reasons WHERE code IN ('zz_san_auto', 'zz_san_empty')");
        }
    }
}
