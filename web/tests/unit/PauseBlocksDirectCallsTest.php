<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/LampService.php';
require_once dirname(__DIR__, 2) . '/src/repositories/PauseReasonRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/PauseReportRepository.php';

/**
 * A break whose reason blocks direct calls makes the extension busy (Custom:BREAK<ext>, read
 * by the extension's dialplan when the call comes), and the pause report sums the time per
 * reason and per agent over the whole period.
 */
final class PauseBlocksDirectCallsTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->db->beginTransaction();
        $this->db->exec("DELETE FROM cc_pause_logs WHERE agent_extension IN ('7961', '7962', '7963')");
        $this->db->exec("DELETE FROM cc_pause_reasons WHERE code IN ('T961', 'T962')");
        $this->db->exec("INSERT INTO cc_pause_reasons (code, reason_key, name, name_is_custom, icon, max_minutes, warn_on_exceed, auto_unpause, block_direct_calls, sort_order, is_active)
            VALUES ('T961', NULL, 'Test bathroom', 1, '🚻', 10, 1, 0, 1, 900, 1),
                   ('T962', NULL, 'Test paperwork', 1, '📄', 30, 1, 0, 0, 901, 1)");
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    private function pause(string $ext, string $reason, string $start, ?string $end): void
    {
        $this->db->prepare("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, end_time, duration, status)
                VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$ext, "Agent {$ext}", $reason, $start, $end, $end === null ? 0 : strtotime($end) - strtotime($start), $end === null ? 'PAUSED' : 'COMPLETED']);
    }

    public function testTheExtensionDialplanAnswersBusyOnABlockingBreak(): void
    {
        $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role, outbound_group, record_policy, voicemail_enabled, vm_on_busy)
                VALUES ('pb_7961', '', 'PB 7961', '7961', 'Pass7961!', 1, 'sip', 1, 'user', 1, 'always', 1, 1)")->execute();
        $d = implode("\n", buildExtensionDialLines('7961', $this->db)['lines']);
        $check = strpos($d, 'GotoIf($["${DEVICE_STATE(Custom:BREAK7961)}" = "INUSE"]?lbl_busy_7961_');
        $this->assertNotFalse($check, 'the break is read when the call comes');
        $this->assertMatchesRegularExpression('/n\(lbl_busy_7961_\d+\),NoOp/', $d, 'the busy label it jumps to exists');
        $this->assertLessThan(strpos($d, 'MixMonitor('), $check, 'before the recording starts');
        $this->assertLessThan(strpos($d, 'Dial('), $check, 'before anything rings');
        $this->assertStringContainsString('VoiceMail(7961@default,b)', $d, 'busy goes on to voicemail on busy, as on a call');
    }

    public function testOnlyReasonsThatBlockMakeTheExtensionBusy(): void
    {
        $this->pause('7961', 'Test bathroom', date('Y-m-d H:i:s', time() - 120), null);
        $this->pause('7962', 'Test paperwork', date('Y-m-d H:i:s', time() - 120), null);
        $this->pause('7963', 'Test bathroom', date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() - 1800));
        $this->pause('7963', 'Some unknown reason', date('Y-m-d H:i:s', time() - 60), null);
        $blocked = LampService::blockingBreaks();
        $this->assertArrayHasKey('7961', $blocked, 'open break with a blocking reason');
        $this->assertArrayNotHasKey('7962', $blocked, 'a reason that does not block');
        $this->assertArrayNotHasKey('7963', $blocked, 'a closed break, or a reason not in the list');
        $this->assertSame(['7961' => true], LampService::blockingBreaks('7961'));
        $this->assertSame([], LampService::blockingBreaks('7962'));
    }

    public function testTheBreakStateIsOneOfTheLampsButNoKeyTogglesIt(): void
    {
        $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role, outbound_group)
                VALUES ('pb_7962', '', 'PB 7962', '7962', 'Pass7962!', 1, 'sip', 1, 'user', 1)")->execute();
        $this->pause('7962', 'Test bathroom', date('Y-m-d H:i:s', time() - 60), null);
        $want = LampService::desired();
        $this->assertSame('INUSE', $want['BREAK7962'] ?? null);
        $this->assertNotContains('BREAK', LampService::KINDS, 'no BLF key switches a break');
    }

    public function testTheSavedReasonKeepsTheChoice(): void
    {
        PauseReasonRepository::saveReason(0, 'T963', 'Test meeting', '📋', null, 902, 1, 1, 0, 1);
        $row = $this->db->query("SELECT block_direct_calls FROM cc_pause_reasons WHERE code = 'T963'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) $row['block_direct_calls']);
        $id = (int) $this->db->query("SELECT id FROM cc_pause_reasons WHERE code = 'T963'")->fetchColumn();
        PauseReasonRepository::saveReason($id, 'T963', 'Test meeting', '📋', null, 902, 1, 1, 0);
        $this->assertSame(0, (int) $this->db->query("SELECT block_direct_calls FROM cc_pause_reasons WHERE id = {$id}")->fetchColumn(), 'off by default');
    }

    public function testTheSummarySumsEachReasonOverThePeriodOnly(): void
    {
        $day = '2026-03-10';
        $this->pause('7961', 'Test bathroom', "{$day} 10:00:00", "{$day} 10:05:00");             // 300 s
        $this->pause('7961', 'Test bathroom', "{$day} 15:00:00", "{$day} 15:04:00");             // 240 s
        $this->pause('7961', 'Test paperwork', "{$day} 11:00:00", "{$day} 11:30:00");            // 1800 s
        $this->pause('7962', 'Test paperwork', '2026-03-09 23:50:00', "{$day} 00:10:00");         // 600 s inside
        $this->pause('7962', 'Test bathroom', "{$day} 23:55:00", '2026-03-11 00:05:00');          // 300 s inside
        $this->pause('7963', 'Test bathroom', '2026-03-08 10:00:00', '2026-03-08 10:10:00');      // other day
        $s = PauseReportRepository::summary($day, $day, true, '', '', '');
        $mine = array_values(array_filter($s['rows'], static fn(array $r): bool => in_array($r['ext'], ['7961', '7962', '7963'], true)));
        $sum = [];
        foreach ($mine as $r) {
            $sum[$r['ext']][$r['reason']] = [$r['count'], $r['seconds']];
        }
        $this->assertSame([2, 540], $sum['7961']['Test bathroom']);
        $this->assertSame([1, 1800], $sum['7961']['Test paperwork']);
        $this->assertSame([1, 600], $sum['7962']['Test paperwork'], 'a break from the night before counts from midnight');
        $this->assertSame([1, 300], $sum['7962']['Test bathroom'], 'a break into the next day counts until midnight');
        $this->assertArrayNotHasKey('7963', $sum, 'a break on another day is left out');
        $this->assertSame(2340, $s['by_agent']['7961']['seconds']);
        $this->assertSame(540, $s['by_agent']['7961']['reasons']['Test bathroom']);

        $own = PauseReportRepository::summary($day, $day, false, '7962', '', '');
        $this->assertSame(['7962'], array_map('strval', array_keys($own['by_agent'])), 'an agent sees only their own time');
        $none = PauseReportRepository::summary($day, $day, false, '', '', '');
        $this->assertSame(0, $none['count'], 'no extension, nothing');
        $only = PauseReportRepository::summary($day, $day, true, '', '7961', 'Test bathroom');
        $this->assertSame(['Test bathroom'], array_keys($only['by_reason']));
        $this->assertSame(540, $only['seconds']);
    }

    public function testTheSummaryIsNotCutAtTheListedRows(): void
    {
        $day = '2026-03-11';
        for ($i = 0; $i < 520; $i++) {
            $start = strtotime("{$day} 08:00:00") + $i * 60;
            $this->pause('7963', 'Test bathroom', date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $start + 30));
        }
        $this->assertCount(500, PauseReportRepository::search($day, $day, true, '', '7963', ''), 'the list stops at 500');
        $s = PauseReportRepository::summary($day, $day, true, '', '7963', '');
        $this->assertSame(520, $s['by_agent']['7963']['count']);
        $this->assertSame(520 * 30, $s['by_agent']['7963']['seconds']);
    }
}
