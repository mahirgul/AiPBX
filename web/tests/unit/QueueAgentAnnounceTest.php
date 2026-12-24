<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/queue_helper.php';

/**
 * "Announcement to the agent": played on the agent's own phone by the U() gosub
 * of the member's Dial, after the agent answers and before the queue connects.
 * Never queues.conf "announce" (app_queue's path that loses the agent's audio
 * with Local/.../n members and WebRTC agents).
 */
final class QueueAgentAnnounceTest extends TestCase
{
    private const Q = 'zz_agent_ann_test';
    private const FILE = 'custom/zz_agent_ann.wav';

    protected function tearDown(): void
    {
        $db = getDB();
        $db->prepare('DELETE FROM queues_details WHERE id = ?')->execute([self::Q]);
        $db->prepare('DELETE FROM pbx_queues WHERE queue_name = ?')->execute([self::Q]);
        $db->prepare('DELETE FROM pbx_announcements WHERE audio_file = ?')->execute([self::FILE]);
        $db->exec('DELETE FROM sys_pending_sync');
    }

    public function testQueuesConfNeverGetsTheAnnounceOption(): void
    {
        require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';

        $db = getDB();
        $db->prepare("INSERT INTO pbx_queues (queue_name, title, strategy, agent_announce, is_active) VALUES (?, 'Stale Announce Queue', 'ringall', ?, 1)")
            ->execute([self::Q, self::FILE]);
        // Simulate a legacy row left over from queues.conf "announce=".
        $db->prepare("INSERT INTO queues_details (id, keyword, data, flags) VALUES (?, 'announce', 'custom/zz_agent_ann', 0)")
            ->execute([self::Q]);

        // Even before re-saving, SyncQueues must never emit announce= into queues_pbx.conf.
        syncAllQueues();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/queues_pbx.conf');
        $start = strpos($conf, '[' . self::Q . ']');
        $this->assertNotFalse($start);
        $next = strpos($conf, "\n[", $start + 1);
        $section = $next === false ? substr($conf, $start) : substr($conf, $start, $next - $start);
        $this->assertStringNotContainsString("\nannounce=", $section);

        // And syncQueueToDetails() removes the stale row from queues_details.
        QueueHelper::syncQueueToDetails(['queue_name' => self::Q, 'agent_announce' => self::FILE]);
        $st = $db->prepare('SELECT keyword FROM queues_details WHERE id = ?');
        $st->execute([self::Q]);
        $this->assertNotContains('announce', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testTheAgentHearsItFromTheMemberDialBeforeTheBridge(): void
    {
        require_once dirname(__DIR__, 2) . '/src/sync/DialplanDestinationBuilder.php';
        require_once dirname(__DIR__, 2) . '/src/sync/DialplanExtensionBuilder.php';
        require_once dirname(__DIR__, 2) . '/src/sync/SyncGeneralDialplan.php';

        $db = getDB();
        $db->prepare("INSERT INTO pbx_queues (queue_name, title, strategy, agent_announce, is_active) VALUES (?, 'Agent Announce Queue', 'ringall', ?, 1)")
            ->execute([self::Q, self::FILE]);
        $queueId = (int) $db->lastInsertId();

        // The queue destination hands the file to the member's Local channel only (one underscore), then clears it.
        $lines = buildDestinationLines('queue', (string) $queueId);
        $set = strpos($lines, 'Set(_AIPBX_AGENT_ANNOUNCE=custom/zz_agent_ann)');
        $queue = strpos($lines, 'Queue(' . self::Q . ',');
        $clear = strrpos($lines, 'Set(_AIPBX_AGENT_ANNOUNCE=)');
        $this->assertNotFalse($set);
        $this->assertNotFalse($queue);
        $this->assertNotFalse($clear);
        $this->assertTrue($set < $queue && $queue < $clear, 'set before Queue(), cleared after');

        // The member's Dial (a queue rings Local/<ext>@from-internal-pbx/n) passes it to the answer gosub,
        // which plays it on the agent's phone. Extension 1000 is the CI admin's (bootstrap / CI seed).
        $dial = implode("\n", buildExtensionDialLines('1000', $db)['lines']);
        $clearBlind = strpos($dial, 'ExecIf($["${BLINDTRANSFER}" != ""]?Set(_AIPBX_AGENT_ANNOUNCE=))');
        $dialPos = strpos($dial, 'U(aipbx-callback-answered^${FILTER(0-9+,${CALLERID(num)})}^1000^${AIPBX_AGENT_ANNOUNCE})');
        $this->assertNotFalse($clearBlind, 'blind transfer out of a queue clears _AIPBX_AGENT_ANNOUNCE before Dial');
        $this->assertNotFalse($dialPos);
        $this->assertLessThan($dialPos, $clearBlind);
        $this->assertStringContainsString('ExecIf($["${BLINDTRANSFER}" != ""]?Set(AIPBX_AGENT_ANNOUNCE=))', $dial);

        $general = buildGeneralDialplanConf($db);
        $start = strpos($general, "[aipbx-callback-answered]\n");
        $this->assertNotFalse($start);
        $gosub = substr($general, $start, strpos($general, "\n\n", $start) - $start);
        $play = strpos($gosub, 'ExecIf($["${ARG3}" != "" & "${BLINDTRANSFER}" = ""]?Playback(${FILTER(A-Za-z0-9_/.-,${ARG3})}))');
        $this->assertNotFalse($play, 'the answer gosub plays ARG3 only when BLINDTRANSFER is empty');
        $clearAfterPlay = strpos($gosub, 'Set(_AIPBX_AGENT_ANNOUNCE=)');
        $this->assertNotFalse($clearAfterPlay, 'the answer gosub clears _AIPBX_AGENT_ANNOUNCE after playing');
        $this->assertLessThan($clearAfterPlay, $play);
        $this->assertLessThan(strpos($gosub, 'Return()'), $clearAfterPlay, 'before it returns to Dial, so before the bridge');

        // No announcement: the variable is set empty, so a previous queue's file never leaks into the next one.
        $db->prepare('UPDATE pbx_queues SET agent_announce = ? WHERE id = ?')->execute(['', $queueId]);
        $this->assertStringContainsString('Set(_AIPBX_AGENT_ANNOUNCE=)', buildDestinationLines('queue', (string) $queueId));
        $this->assertStringNotContainsString('custom/zz_agent_ann', buildDestinationLines('queue', (string) $queueId));

        // Ring groups also clear _AIPBX_AGENT_ANNOUNCE so blind-transferring a queue caller to a ring group never replays it.
        $db->prepare("INSERT INTO pbx_ring_groups (group_number, name, ring_strategy, ring_timeout, numbers_list, is_active) VALUES ('6999', 'ZZ Blind RG', 'ringall', 20, '1000', 1)")
            ->execute();
        try {
            syncRingGroups();
            $rgConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_ringgroups.conf');
            $this->assertStringContainsString('Set(_AIPBX_AGENT_ANNOUNCE=)', $rgConf);
        } finally {
            $db->exec("DELETE FROM pbx_ring_groups WHERE group_number = '6999'");
        }
    }

    public function testSaveKeepsOnlyAnExistingAnnouncementWhichThenCannotBeDeleted(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/QueueService.php';
        require_once dirname(__DIR__, 2) . '/src/services/SoundService.php';
        require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';

        $db = getDB();
        $sessionBackup = $_SESSION;
        $_SESSION['csrf_token'] = 'queue-agent-announce-test';
        $_SESSION['user_id'] = null;
        try {
            $db->prepare('INSERT INTO pbx_announcements (title, audio_file, is_active) VALUES (?, ?, 1)')
                ->execute(['Call from Support', self::FILE]);
            $ancId = (int) $db->lastInsertId();
            $base = [
                'csrf_token' => 'queue-agent-announce-test',
                'queue_name' => self::Q,
                'title' => 'Agent Announce Queue',
                'strategy' => 'ringall',
                'is_active' => 1,
            ];

            $save = QueueService::saveQueue($base + ['agent_announce' => self::FILE]);
            $this->assertTrue($save['success'], $save['error'] ?? '');
            $queueId = (int) $db->query('SELECT id FROM pbx_queues WHERE queue_name = ' . $db->quote(self::Q))->fetchColumn();
            $this->assertSame(self::FILE, $db->query("SELECT agent_announce FROM pbx_queues WHERE id = {$queueId}")->fetchColumn());
            $this->assertSame('', $db->query("SELECT join_announce FROM pbx_queues WHERE id = {$queueId}")->fetchColumn(), 'the caller hears nothing new');

            $del = SoundService::deleteAnnouncement($ancId, 'queue-agent-announce-test');
            $this->assertFalse($del['success'], 'an announcement in use by a queue cannot be deleted');

            foreach (['custom/does_not_exist.wav', ['custom/zz_agent_ann.wav'], 42] as $bad) {
                $res = QueueService::saveQueue($base + ['queue_id' => $queueId, 'agent_announce' => $bad]);
                $this->assertTrue($res['success'], $res['error'] ?? '');
                $this->assertSame('', $db->query("SELECT agent_announce FROM pbx_queues WHERE id = {$queueId}")->fetchColumn());
            }
        } finally {
            $_SESSION = $sessionBackup;
        }
    }
}
