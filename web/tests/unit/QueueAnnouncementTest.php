<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/queue_helper.php';

/** Queue position and periodic announcements reach queues_details (Asterisk realtime). */
final class QueueAnnouncementTest extends TestCase
{
    private const Q = 'zz_ann_test';

    protected function tearDown(): void
    {
        getDB()->prepare('DELETE FROM queues_details WHERE id = ?')->execute([self::Q]);
    }

    private function details(): array
    {
        $st = getDB()->prepare('SELECT keyword, data FROM queues_details WHERE id = ?');
        $st->execute([self::Q]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function testDefaultsKeepTheBuiltInAnnouncements(): void
    {
        QueueHelper::syncQueueToDetails(['queue_name' => self::Q]);
        $d = $this->details();
        $this->assertSame(['yes', '45', 'queue-youarenext,queue-thankyou'], [$d['announce-position'], $d['periodic-announce-frequency'], $d['periodic-announce']]);
    }

    public function testOwnSettings(): void
    {
        QueueHelper::syncQueueToDetails(['queue_name' => self::Q, 'announce_position' => 'no', 'periodic_frequency' => 0, 'periodic_announce' => 'custom/please_hold.wav']);
        $d = $this->details();
        $this->assertSame(['no', '0', 'custom/please_hold'], [$d['announce-position'], $d['periodic-announce-frequency'], $d['periodic-announce']]);
    }

    public function testSavingQueueJoinAnnounceMarksDestinationDomainsAndGeneratesPlayback(): void
    {
        require_once dirname(__DIR__) . '/Fixtures.php';
        require_once dirname(__DIR__, 2) . '/src/services/QueueService.php';
        require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';

        Fixtures::load();
        $db = getDB();
        $sessionBackup = $_SESSION;
        $_SESSION['csrf_token'] = 'queue-join-announce-test';
        $_SESSION['user_id'] = null;

        try {
            $db->prepare("INSERT INTO pbx_announcements (title, audio_file, is_active) VALUES (?, ?, 1)")
                ->execute(['Join Test', 'custom/zz_join_test.wav']);

            $base = [
                'csrf_token' => 'queue-join-announce-test',
                'queue_name' => self::Q,
                'title' => 'Join Announce Queue',
                'strategy' => 'ringall',
                'internal_number' => '7791',
                'is_active' => 1,
            ];
            $save1 = QueueService::saveQueue($base + ['join_announce' => '']);
            $this->assertTrue($save1['success'], $save1['error'] ?? '');

            $queueId = (int) $db->query('SELECT id FROM pbx_queues WHERE queue_name = ' . $db->quote(self::Q))->fetchColumn();
            $this->assertGreaterThan(0, $queueId);

            $db->prepare('INSERT INTO pbx_dids (did_number, title, dest_type, dest_id) VALUES (?, ?, ?, ?)')
                ->execute(['9997791', 'Join Announce DID', 'queue', (string) $queueId]);
            markPendingSync('inbound_dialplan', 'did_route', '9997791', 'Join Announce DID', 'create', null);

            $apply1 = applyPendingSync();
            $this->assertNotEmpty($apply1);
            foreach ($apply1 as $domain => $res) {
                $this->assertTrue($res['success'], "{$domain}: " . ($res['error'] ?? ''));
            }

            $inboundBefore = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
            $this->assertStringContainsString('Queue(' . self::Q . ',', $inboundBefore);
            $this->assertStringNotContainsString('Playback(custom/zz_join_test)', $inboundBefore);

            $save2 = QueueService::saveQueue($base + [
                'queue_id' => $queueId,
                'join_announce' => 'custom/zz_join_test.wav',
            ]);
            $this->assertTrue($save2['success'], $save2['error'] ?? '');

            $pendingDomains = $db->query('SELECT DISTINCT domain FROM sys_pending_sync')->fetchAll(PDO::FETCH_COLUMN);
            foreach (['queues', 'inbound_dialplan', 'ivrs', 'time_conditions', 'ring_groups', 'widgets', 'parking', 'internal_numbers'] as $expectedDomain) {
                $this->assertContains($expectedDomain, $pendingDomains, "Missing pending sync domain: {$expectedDomain}");
            }

            $apply2 = applyPendingSync();
            $this->assertTrue($apply2['inbound_dialplan']['success'] ?? false, $apply2['inbound_dialplan']['error'] ?? '');
            foreach ($apply2 as $domain => $res) {
                $this->assertTrue($res['success'], "{$domain}: " . ($res['error'] ?? ''));
            }

            $inboundAfter = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
            $playPos = strpos($inboundAfter, 'Playback(custom/zz_join_test)');
            $queuePos = strpos($inboundAfter, 'Queue(' . self::Q . ',', $playPos ?: 0);
            $this->assertNotFalse($playPos, 'Inbound dialplan must contain Playback(custom/zz_join_test) after Apply');
            $this->assertNotFalse($queuePos, 'Inbound dialplan must contain Queue(...) after Playback(...)');
            $this->assertLessThan($queuePos, $playPos);

            $internalFile = ASTERISK_PBX_DIR . '/extensions_internalnumbers.conf';
            $this->assertFileExists($internalFile);
            $internalAfter = (string) file_get_contents($internalFile);
            $this->assertStringContainsString('Playback(custom/zz_join_test)', $internalAfter);
        } finally {
            $_SESSION = $sessionBackup;
            $db->exec('DELETE FROM sys_pending_sync');
            $db->prepare('DELETE FROM pbx_dids WHERE did_number = ?')->execute(['9997791']);
            $db->prepare('DELETE FROM pbx_queues WHERE queue_name = ?')->execute([self::Q]);
            $db->prepare('DELETE FROM queues_details WHERE id = ?')->execute([self::Q]);
            $db->prepare('DELETE FROM pbx_announcements WHERE audio_file = ?')->execute(['custom/zz_join_test.wav']);
        }
    }
}
