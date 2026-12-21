<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/queue_helper.php';

/**
 * "Announcement to the agent": queues.conf "announce", played to the agent who
 * answers and never to the caller.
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

    private function details(): array
    {
        $st = getDB()->prepare('SELECT keyword, data FROM queues_details WHERE id = ?');
        $st->execute([self::Q]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function testDetailsCarryTheAnnounceOption(): void
    {
        QueueHelper::syncQueueToDetails(['queue_name' => self::Q, 'agent_announce' => self::FILE]);
        $this->assertSame('custom/zz_agent_ann', $this->details()['announce']);

        // Cleared: stored empty, and SyncQueues writes no "announce=" line for an empty value.
        QueueHelper::syncQueueToDetails(['queue_name' => self::Q, 'agent_announce' => '']);
        $this->assertSame('', $this->details()['announce']);
    }

    public function testSaveKeepsOnlyAnExistingAnnouncementAndQueuesConfPlaysItToTheAgent(): void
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

            syncAllQueues();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/queues_pbx.conf');
            $section = substr($conf, (int) strpos($conf, '[' . self::Q . ']'));
            $section = substr($section, 0, (int) (strpos($section, "\n[", 1) ?: strlen($section)));
            $this->assertStringContainsString("announce=custom/zz_agent_ann\n", $section);

            // An announcement in use by a queue cannot be deleted.
            $del = SoundService::deleteAnnouncement($ancId, 'queue-agent-announce-test');
            $this->assertFalse($del['success']);

            // Unknown files and non-string values are dropped, never written.
            foreach (['custom/does_not_exist.wav', ['custom/zz_agent_ann.wav'], 42] as $bad) {
                $res = QueueService::saveQueue($base + ['queue_id' => $queueId, 'agent_announce' => $bad]);
                $this->assertTrue($res['success'], $res['error'] ?? '');
                $this->assertSame('', $db->query("SELECT agent_announce FROM pbx_queues WHERE id = {$queueId}")->fetchColumn());
            }
            syncAllQueues();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/queues_pbx.conf');
            $this->assertStringNotContainsString('announce=custom/zz_agent_ann', $conf);
        } finally {
            $_SESSION = $sessionBackup;
        }
    }
}
