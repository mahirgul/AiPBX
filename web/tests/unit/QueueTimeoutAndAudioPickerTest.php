<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/AudioSelectionHelper.php';
require_once __DIR__ . '/../../src/services/QueueService.php';
require_once __DIR__ . '/../../src/services/SoundService.php';
require_once __DIR__ . '/../../src/sync/DialplanDestinationBuilder.php';
require_once __DIR__ . '/../../src/ui_helpers.php';

/**
 * Verifies Issues #322, #319, and #321:
 *  - Shared AudioSelectionHelper validation & encoding
 *  - Every allowed queue fallback_action persists cleanly and emits matching Asterisk dialplan
 *  - Timeout closing announcement supports single, multi-select sequential, and random single-pick
 *  - SoundService::deleteAnnouncement() guards announcements referenced in queue timeout/periodic lists
 *  - Shared uiAudioPicker() helper renders single and multi-select pickers consistently
 */
final class QueueTimeoutAndAudioPickerTest extends TestCase
{
    private const Q = 'zz_fb_test_q';
    private const ANC_A = 'custom/zz_fb_test_a';
    private const ANC_B = 'custom/zz_fb_test_b';
    private const ANC_C = 'custom/zz_fb_test_c';
    private const ANC_INACTIVE = 'custom/zz_fb_test_off';
    private array $sessionBackup = [];

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION;
        $_SESSION['csrf_token'] = 'fb-timeout-csrf';
        $_SESSION['user_id'] = null;

        $db = getDB();
        $this->cleanup();
        $st = $db->prepare('INSERT INTO pbx_announcements (title, audio_file, is_active) VALUES (?, ?, ?)');
        $st->execute(['Closing A', self::ANC_A, 1]);
        $st->execute(['Closing B', self::ANC_B, 1]);
        $st->execute(['Closing C', self::ANC_C, 1]);
        $st->execute(['Inactive Closing', self::ANC_INACTIVE, 0]);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = getDB();
        $db->prepare('DELETE FROM pbx_queues WHERE queue_name = ?')->execute([self::Q]);
        $db->prepare('DELETE FROM queues_details WHERE id = ?')->execute([self::Q]);
        $db->prepare('DELETE FROM pbx_announcements WHERE audio_file IN (?, ?, ?, ?)')->execute([
            self::ANC_A, self::ANC_B, self::ANC_C, self::ANC_INACTIVE,
        ]);
        $db->exec('DELETE FROM sys_pending_sync');
    }

    private function baseQueuePost(array $overrides = []): array
    {
        return $overrides + [
            'csrf_token' => 'fb-timeout-csrf',
            'queue_name' => self::Q,
            'title' => 'Timeout Fallback Test',
            'strategy' => 'rrmemory',
            'is_active' => 1,
        ];
    }

    public function testAudioSelectionHelperDecodesValidatesAndSanitizes(): void
    {
        $this->assertSame(['a', 'b'], AudioSelectionHelper::decodeList('["a","b","a",""]'));
        $this->assertSame(['a', 'b'], AudioSelectionHelper::decodeList('a, b, a'));
        $this->assertSame(['a', 'b'], AudioSelectionHelper::decodeList(['a', 'b,a']));

        $this->assertSame(self::ANC_A, AudioSelectionHelper::validateSingle(self::ANC_A, true));
        $this->assertSame('', AudioSelectionHelper::validateSingle(self::ANC_INACTIVE, true));
        $this->assertSame(self::ANC_INACTIVE, AudioSelectionHelper::validateSingle(self::ANC_INACTIVE, false));
        $this->assertSame('', AudioSelectionHelper::validateSingle('custom/does_not_exist', false));

        $valid = AudioSelectionHelper::validateMultiple([
            self::ANC_A,
            'custom/unknown',
            self::ANC_INACTIVE,
            self::ANC_B,
            self::ANC_A,
        ], 10, true);
        $this->assertSame([self::ANC_A, self::ANC_B], $valid);

        $json = AudioSelectionHelper::encodeList($valid);
        $this->assertSame('["custom/zz_fb_test_a","custom/zz_fb_test_b"]', $json);
        $this->assertTrue(AudioSelectionHelper::containsFile($json, self::ANC_B));
        $this->assertFalse(AudioSelectionHelper::containsFile($json, self::ANC_C));
    }

    public function testFallbackActionAnnouncementPersistsAndGeneratesSingleAndSequentialDialplan(): void
    {
        // Single announcement
        $res1 = QueueService::saveQueue($this->baseQueuePost([
            'fallback_action' => 'announcement',
            'fallback_announcements' => [self::ANC_A],
            'fallback_random' => '0',
        ]));
        $this->assertTrue($res1['success'], $res1['error'] ?? '');

        $row = DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE queue_name = ?', [self::Q]);
        $this->assertIsArray($row);
        $this->assertSame('announcement', $row['fallback_action']);
        $this->assertSame('["custom/zz_fb_test_a"]', $row['fallback_announcements_json']);
        $this->assertSame(0, (int) $row['fallback_random']);

        $dp1 = buildDestinationLines('queue', self::Q);
        $this->assertStringContainsString('Playback(custom/zz_fb_test_a)', $dp1);
        $this->assertStringEndsWith(' same => n,Hangup()', $dp1);

        // Multiple announcements played sequentially
        $res2 = QueueService::saveQueue($this->baseQueuePost([
            'queue_id' => (int) $row['id'],
            'fallback_action' => 'announcement',
            'fallback_announcements' => [self::ANC_A, self::ANC_B],
            'fallback_random' => '0',
        ]));
        $this->assertTrue($res2['success'], $res2['error'] ?? '');

        $dp2 = buildDestinationLines('queue', self::Q);
        $posA = strpos($dp2, 'Playback(custom/zz_fb_test_a)');
        $posB = strpos($dp2, 'Playback(custom/zz_fb_test_b)');
        $this->assertNotFalse($posA);
        $this->assertNotFalse($posB);
        $this->assertLessThan($posB, $posA);
        $this->assertStringNotContainsString('${RAND(', $dp2);
    }

    public function testFallbackActionAnnouncementRandomModeEmitsRandBranching(): void
    {
        $res = QueueService::saveQueue($this->baseQueuePost([
            'fallback_action' => 'announcement',
            'fallback_announcements' => [self::ANC_A, self::ANC_B, self::ANC_C],
            'fallback_random' => '1',
        ]));
        $this->assertTrue($res['success'], $res['error'] ?? '');

        $row = DBHelper::fetchOne('SELECT * FROM pbx_queues WHERE queue_name = ?', [self::Q]);
        $this->assertSame(1, (int) $row['fallback_random']);

        $dp = buildDestinationLines('queue', self::Q);
        $this->assertStringContainsString('Set(AIPBX_FB_IDX=${RAND(1,3)})', $dp);
        $this->assertStringContainsString('Playback(custom/zz_fb_test_a)', $dp);
        $this->assertStringContainsString('Playback(custom/zz_fb_test_b)', $dp);
        $this->assertStringContainsString('Playback(custom/zz_fb_test_c)', $dp);
        $this->assertMatchesRegularExpression('/same => n\(qfb_\d+_end\),Hangup\(\)/', $dp);
    }

    public function testFallbackActionAnnouncementRejectsEmptyOrUnknownSelection(): void
    {
        $resEmpty = QueueService::saveQueue($this->baseQueuePost([
            'fallback_action' => 'announcement',
            'fallback_announcements' => [],
        ]));
        $this->assertFalse($resEmpty['success']);
        $this->assertStringContainsString(t('srv_queue.err_timeout_announcement'), $resEmpty['error'] ?? '');

        // Legacy closed_msg submitted without any valid announcement must also fail loudly instead of silently becoming hangup.
        $resLegacyEmpty = QueueService::saveQueue($this->baseQueuePost([
            'fallback_action' => 'closed_msg',
            'fallback_announcements' => ['custom/nonexistent'],
        ]));
        $this->assertFalse($resLegacyEmpty['success']);
    }

    public function testLegacyClosedMsgActionNormalizesToAnnouncementWhenValidAudioProvided(): void
    {
        $res = QueueService::saveQueue($this->baseQueuePost([
            'fallback_action' => 'closed_msg',
            'fallback_announcements' => [self::ANC_A],
        ]));
        $this->assertTrue($res['success'], $res['error'] ?? '');

        $row = DBHelper::fetchOne('SELECT fallback_action, fallback_announcements_json FROM pbx_queues WHERE queue_name = ?', [self::Q]);
        $this->assertSame('announcement', $row['fallback_action']);
        $this->assertSame('["custom/zz_fb_test_a"]', $row['fallback_announcements_json']);
    }

    public function testFallbackActionHangupAndForwardEmitExpectedDialplan(): void
    {
        $this->assertSame([' same => n,Hangup()'], buildCallCenterFallbackLines('hangup', ''));

        $fwd = buildCallCenterFallbackLines('forward', '1001');
        $joined = implode("\n", $fwd);
        $this->assertStringContainsString('from-internal-pbx-ortak,1001,1', $joined);

        $resMissingTarget = QueueService::saveQueue($this->baseQueuePost([
            'fallback_action' => 'forward',
            'fallback_target' => '',
        ]));
        $this->assertFalse($resMissingTarget['success']);
        $this->assertStringContainsString(t('srv_queue.err_timeout_ext'), $resMissingTarget['error'] ?? '');
    }

    public function testDeleteAnnouncementBlockedWhenUsedInQueueFallbackOrPeriodicList(): void
    {
        $res = QueueService::saveQueue($this->baseQueuePost([
            'periodic_announce' => [self::ANC_A, self::ANC_B],
            'fallback_action' => 'announcement',
            'fallback_announcements' => [self::ANC_B, self::ANC_C],
        ]));
        $this->assertTrue($res['success'], $res['error'] ?? '');

        $ancCId = (int) DBHelper::fetchColumn('SELECT id FROM pbx_announcements WHERE audio_file = ?', [self::ANC_C]);
        $delC = SoundService::deleteAnnouncement($ancCId, 'fb-timeout-csrf');
        $this->assertFalse($delC['success'], 'Announcement referenced in fallback_announcements_json must not be deletable');

        $ancBId = (int) DBHelper::fetchColumn('SELECT id FROM pbx_announcements WHERE audio_file = ?', [self::ANC_B]);
        $delB = SoundService::deleteAnnouncement($ancBId, 'fb-timeout-csrf');
        $this->assertFalse($delB['success'], 'Announcement referenced in multi-item periodic_announce must not be deletable');
    }

    public function testUiAudioPickerRendersSingleAndMultipleModesCleanly(): void
    {
        $anns = [
            ['id' => 1, 'title' => 'Welcome', 'audio_file' => 'custom/welcome'],
            ['id' => 2, 'title' => 'Closed', 'audio_file' => 'custom/closed'],
        ];

        $singleHtml = uiAudioPicker([
            'name' => 'join_announce',
            'id' => 'test_join_announce',
            'announcements' => $anns,
            'empty_option' => 'None',
            'show_manage_link' => false,
        ]);
        $this->assertStringContainsString('data-audio-picker', $singleHtml);
        $this->assertStringContainsString('data-audio-file="welcome"', $singleHtml);
        $this->assertStringContainsString('UIHelper.toggleAudioPickerPreview(', $singleHtml);
        $this->assertStringNotContainsString(' title="', $singleHtml);

        $multiHtml = uiAudioPicker([
            'name' => 'fallback_announcements[]',
            'id' => 'test_fb_ann',
            'announcements' => $anns,
            'mode' => 'multiple',
            'selected' => ['custom/closed'],
            'random_name' => 'fallback_random',
            'random_id' => 'test_fb_rand',
            'random_label' => 'Random order',
            'show_manage_link' => false,
        ]);
        $this->assertStringContainsString('data-audio-picker-list', $multiHtml);
        $this->assertStringContainsString('type="checkbox" name="fallback_announcements[]" value="custom/welcome"', $multiHtml);
        $this->assertStringContainsString('value="custom/closed" data-audio-file="closed" class="u-accent" checked', $multiHtml);
        $this->assertStringContainsString('UIHelper.toggleAudioFilePreview(', $multiHtml);
        $this->assertStringContainsString('name="fallback_random"', $multiHtml);
        $this->assertStringNotContainsString(' title="', $multiHtml);
    }
}
