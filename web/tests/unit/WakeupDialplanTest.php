<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/services/ai/ReminderService.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncFeatureCodes.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncGeneralDialplan.php';

final class WakeupDialplanTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $this->cleanup();
        $this->db->exec(
            "INSERT INTO sys_users (username, password_hash, full_name, extension, role, extension_type, is_active)
             VALUES ('zz_w4_wakeup_7699', 'x', 'Wakeup User', '7699', 'user', 'sip', 1)"
        );
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        @unlink(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
        @unlink(ASTERISK_PBX_DIR . '/extensions_general.conf');
    }

    private function cleanup(): void
    {
        $this->db->exec("DELETE FROM ai_reminders WHERE extension = '7699'");
        $this->db->exec("DELETE FROM sys_users WHERE username = 'zz_w4_wakeup_7699'");
    }

    public function testPhoneScheduleSameDayNextDayValidationAndCancelAll(): void
    {
        // Reject invalid HHMM
        $bad = ReminderService::scheduleWakeupFromPhone('7699', '2599');
        $this->assertFalse($bad['ok']);

        // Same day scheduling (at 06:00 scheduling 07:30)
        $morning = strtotime(date('Y-m-d') . ' 06:00:00');
        $sameDay = ReminderService::scheduleWakeupFromPhone('7699', '0730', $morning);
        $this->assertTrue($sameDay['ok']);
        $this->assertSame(date('Y-m-d') . ' 07:30:00', $sameDay['remind_at']);

        // Next day rollover (at 10:00 scheduling 07:30 -> tomorrow)
        $lateMorning = strtotime(date('Y-m-d') . ' 10:00:00');
        $nextDay = ReminderService::scheduleWakeupFromPhone('7699', '0730', $lateMorning);
        $this->assertTrue($nextDay['ok']);
        $this->assertSame(date('Y-m-d', strtotime('+1 day', $lateMorning)) . ' 07:30:00', $nextDay['remind_at']);

        // 0000 cancels all pending wake-ups for extension 7699
        $cancelled = ReminderService::scheduleWakeupFromPhone('7699', '0000');
        $this->assertTrue($cancelled['ok']);
        $this->assertTrue((bool) ($cancelled['cancelled_all'] ?? false));
        $this->assertSame(2, (int) ($cancelled['cancelled'] ?? 0));
    }

    public function testBuildOriginateFieldsAndAckSnoozeLifecycle(): void
    {
        $ttsUuid = '12345678-1234-4234-8234-1234567890ab';
        $wakeupFields = ReminderService::buildOriginateFields(['id' => 91, 'extension' => '7699', 'kind' => 'wakeup'], $ttsUuid);
        $this->assertSame('aipbx-wakeup-answer', $wakeupFields['Context']);
        $this->assertSame('s', $wakeupFields['Exten']);
        $this->assertSame('1', $wakeupFields['Priority']);
        $this->assertStringContainsString('AIPBX_REMINDER_ID=91', $wakeupFields['Variable']);
        $this->assertStringContainsString("AIPBX_WAKEUP_TTS_UUID={$ttsUuid}", $wakeupFields['Variable']);

        // Regular reminder preserves direct Playback / AudioSocket application
        $remFields = ReminderService::buildOriginateFields(['id' => 92, 'extension' => '7699', 'kind' => 'reminder'], '');
        $this->assertSame('Playback', $remFields['Application']);
        $this->assertSame('beep', $remFields['Data']);

        // Create due wake-up, dispatch it (becomes 'completed'), then snooze 10 minutes
        $created = ReminderService::create([
            'extension' => '7699',
            'kind' => 'wakeup',
            'remind_at' => date('Y-m-d H:i:s', time() - 30),
            'recurrence' => 'none',
        ]);
        $this->assertTrue($created['ok']);
        $id = (int) $created['id'];
        $dueRow = $this->db->query("SELECT * FROM ai_reminders WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(ReminderService::dispatchOne($dueRow, static fn(): bool => true));
        $this->assertSame('completed', $this->db->query("SELECT status FROM ai_reminders WHERE id = {$id}")->fetchColumn());

        $this->assertTrue(ReminderService::snooze($id, 10, null, true));
        $afterSnooze = $this->db->query("SELECT status, remind_at FROM ai_reminders WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('pending', $afterSnooze['status']);
        $this->assertGreaterThan(time() + 500, strtotime((string) $afterSnooze['remind_at']));

        $this->assertTrue(ReminderService::acknowledge($id));
        $this->assertSame('completed', $this->db->query("SELECT status FROM ai_reminders WHERE id = {$id}")->fetchColumn());
    }

    public function testWakeupSetupAndAnswerDialplanContexts(): void
    {
        $exists = $this->db->query("SELECT id FROM pbx_feature_codes WHERE feature_key = 'wakeup'")->fetchColumn();
        $inserted = false;
        if (!$exists) {
            $this->db->exec(
                "INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active)
                 VALUES ('wakeup', 'Wake-up Call', '*88', 'admin,cc_manager,cc_agent,user', 1)"
            );
            $inserted = true;
        }

        try {
            $this->assertTrue(syncFeatureCodes());
            $fcConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
            $this->assertStringContainsString('[aipbx-wakeup-setup]', $fcConf);
            $this->assertStringContainsString('Goto(aipbx-wakeup-setup,s,1)', $fcConf);
            $this->assertStringContainsString('Read(WAKEUP_HHMM,,4,,3,10)', $fcConf);
            $this->assertStringContainsString('wakeup_dialplan.php schedule', $fcConf);
            $this->assertStringContainsString('wakeup_dialplan.php cancel', $fcConf);
            $this->assertStringContainsString('SayDigits(${WAKEUP_HHMM})', $fcConf);

            $this->assertTrue(syncGeneralDialplan());
            $genConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
            $this->assertStringContainsString('[aipbx-wakeup-answer]', $genConf);
            $this->assertStringContainsString('AudioSocket(${AIPBX_WAKEUP_TTS_UUID},127.0.0.1:8791)', $genConf);
            $this->assertStringContainsString('SayUnixTime(,,kM)', $genConf);
            $this->assertStringContainsString('Read(WAKEUP_CHOICE,beep,1,,2,10)', $genConf);
            $this->assertStringContainsString('wakeup_dialplan.php ack', $genConf);
            $this->assertStringContainsString('wakeup_dialplan.php snooze', $genConf);
        } finally {
            if ($inserted) {
                $this->db->exec("DELETE FROM pbx_feature_codes WHERE feature_key = 'wakeup'");
            }
        }
    }
}
