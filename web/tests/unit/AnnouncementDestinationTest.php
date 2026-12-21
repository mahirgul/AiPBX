<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/helpers.php';
require_once __DIR__ . '/../../src/services/SoundService.php';
require_once __DIR__ . '/../../src/sync/DialplanDestinationBuilder.php';

/**
 * "After the announcement": the form and the API store where the call goes
 * when an announcement ends, and the dialplan follows it.
 */
final class AnnouncementDestinationTest extends TestCase
{
    private int $ancId = 0;

    protected function setUp(): void
    {
        $_SESSION['csrf_token'] = 'test_csrf_anc_dest';
        $db = getDB();
        $db->prepare("INSERT INTO pbx_announcements (title, audio_file, post_dest_type, post_dest_id, is_active) VALUES (?, ?, 'hangup', '', 1)")
            ->execute(['Unit Welcome', 'custom/unit_welcome_' . bin2hex(random_bytes(3))]);
        $this->ancId = (int) $db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->prepare('DELETE FROM pbx_announcements WHERE id = ?')->execute([$this->ancId]);
        $db->prepare("DELETE FROM sys_pending_sync WHERE entity_type = 'announcement' AND entity_id = ?")->execute([(string) $this->ancId]);
    }

    public function testPostDestinationIsWhitelistedAndNeverItself(): void
    {
        $this->assertNull(SoundService::postDestination(['title' => 'x'], 5), 'not sent: keep the stored one');
        $this->assertSame(['hangup', 'hangup'], SoundService::postDestination(['post_dest_type' => 'hangup', 'post_dest_id' => ''], 5));
        $this->assertSame(['hangup', 'hangup'], SoundService::postDestination(['post_dest_type' => 'evil);System(x', 'post_dest_id' => ''], 5), 'unknown type: hang up');
        $this->assertSame(['time_condition', '3'], SoundService::postDestination(['post_dest_type' => 'time_condition', 'post_dest_id' => ' 3 '], 5));
        $this->assertSame(['announcement', '6'], SoundService::postDestination(['post_dest_type' => 'announcement', 'post_dest_id' => '6'], 5));
        $this->assertSame(['hangup', 'hangup'], SoundService::postDestination(['post_dest_type' => ['bad'], 'post_dest_id' => ['5']], 5), 'non-scalar payload safely defaults to hangup');

        foreach ([
            ['post_dest_type' => 'announcement', 'post_dest_id' => '5'],
            ['post_dest_type' => 'announcement', 'post_dest_id' => '05'],
            ['post_dest_type' => 'announcement', 'post_dest_id' => 'custom/welcome'],
        ] as $selfCase) {
            $threw = false;
            try {
                SoundService::postDestination($selfCase, 5, 'custom/welcome');
            } catch (\Exception $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'self-reference must be refused: ' . json_encode($selfCase));
        }
    }

    public function testSaveStoresTheDestinationAndMarksTheDialplans(): void
    {
        $db = getDB();
        $res = SoundService::saveAnnouncement([
            'csrf_token' => 'test_csrf_anc_dest', 'anc_id' => $this->ancId, 'title' => 'Unit Welcome',
            'post_dest_type' => 'time_condition', 'post_dest_id' => '7',
        ]);
        $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));
        $row = $db->query("SELECT post_dest_type, post_dest_id FROM pbx_announcements WHERE id = {$this->ancId}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['post_dest_type' => 'time_condition', 'post_dest_id' => '7'], $row);

        $marked = $db->query("SELECT domain FROM sys_pending_sync WHERE entity_type = 'announcement' AND entity_id = '{$this->ancId}'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['inbound_dialplan', 'ivrs', 'time_conditions', 'ring_groups', 'widgets', 'internal_numbers'] as $domain) {
            $this->assertContains($domain, $marked);
        }

        // A save without the field (an older form, a script) keeps the destination.
        $keep = SoundService::saveAnnouncement(['csrf_token' => 'test_csrf_anc_dest', 'anc_id' => $this->ancId, 'title' => 'Unit Welcome 2']);
        $this->assertTrue($keep['success']);
        $this->assertSame('time_condition', $db->query("SELECT post_dest_type FROM pbx_announcements WHERE id = {$this->ancId}")->fetchColumn());

        $self = SoundService::saveAnnouncement([
            'csrf_token' => 'test_csrf_anc_dest', 'anc_id' => $this->ancId, 'title' => 'Unit Welcome',
            'post_dest_type' => 'announcement', 'post_dest_id' => (string) $this->ancId,
        ]);
        $this->assertFalse($self['success']);
        $this->assertSame('time_condition', $db->query("SELECT post_dest_type FROM pbx_announcements WHERE id = {$this->ancId}")->fetchColumn());
    }

    public function testDialplanGoesOnAfterTheAnnouncement(): void
    {
        getDB()->prepare("UPDATE pbx_announcements SET post_dest_type = 'time_condition', post_dest_id = '7' WHERE id = ?")->execute([$this->ancId]);
        $lines = buildDestinationLines('announcement', (string) $this->ancId);
        $this->assertMatchesRegularExpression('/Playback\(custom\/unit_welcome_[0-9a-f]+\)/', $lines);
        $this->assertStringContainsString('Goto(app-timecondition-7,s,1)', $lines);
        $this->assertLessThan(strpos($lines, 'Goto(app-timecondition-7'), strpos($lines, 'Playback('), 'the audio plays first');
    }
}
