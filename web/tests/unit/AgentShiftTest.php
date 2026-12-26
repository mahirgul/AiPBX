<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/AgentShiftService.php';
require_once dirname(__DIR__, 2) . '/src/repositories/PauseReportRepository.php';

/**
 * Working time of queue agents: from signing in to the portal to signing out (or the last
 * activity when the session ran out), and the pause report set against it.
 */
final class AgentShiftTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->db->beginTransaction();
        $this->db->exec("DELETE FROM cc_agent_shifts WHERE agent_extension IN ('7971', '7972', '7973', '7974')");
        $this->db->exec("DELETE FROM cc_pause_logs WHERE agent_extension IN ('7971', '7972', '7973', '7974')");
        $this->db->exec("INSERT INTO pbx_queues (queue_name, title, is_active, members_json, static_members_json)
            VALUES ('zzshift', 'ZZ shift', 1, '[\"7971\",\"7972\"]', '[\"7972\"]'),
                   ('zzoff', 'ZZ off', 0, '[\"7974\"]', '[]')");
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    private function user(string $ext, string $role = 'user', ?string $lastSeen = null): array
    {
        $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role, outbound_group, last_seen_at)
                VALUES (?, '', ?, ?, ?, 1, 'sip', 1, ?, 1, ?)")
            ->execute(["sh_{$ext}", "Shift {$ext}", $ext, "Pass{$ext}!", $role, $lastSeen]);
        return ['id' => (int) $this->db->lastInsertId(), 'username' => "sh_{$ext}", 'full_name' => "Shift {$ext}", 'extension' => $ext, 'role' => $role];
    }

    /** The database clock (it may be in another time zone than PHP), moved by $offset seconds. */
    private function dbTime(int $offset): string
    {
        $now = (string) $this->db->query('SELECT NOW()')->fetchColumn();
        return date('Y-m-d H:i:s', (int) strtotime($now) + $offset);
    }

    /** @return list<array<string, mixed>> */
    private function shiftsOf(string $ext): array
    {
        $st = $this->db->prepare('SELECT * FROM cc_agent_shifts WHERE agent_extension = ? ORDER BY id');
        $st->execute([$ext]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testOnlyQueueAgentsHaveShifts(): void
    {
        $this->assertTrue(AgentShiftService::isAgent($this->db, '7971'), 'dynamic member');
        $this->assertTrue(AgentShiftService::isAgent($this->db, '7972'), 'static member');
        $this->assertTrue(AgentShiftService::isAgent($this->db, '7973', 'cc_agent'), 'agent role');
        $this->assertFalse(AgentShiftService::isAgent($this->db, '7973'), 'no queue, no agent role');
        $this->assertFalse(AgentShiftService::isAgent($this->db, '7974'), 'only in a switched-off queue');
        $this->assertFalse(AgentShiftService::isAgent($this->db, "7971' OR 1=1"), 'odd extension');

        AgentShiftService::start($this->db, $this->user('7973'));
        $this->assertSame([], $this->shiftsOf('7973'), 'a user who is no agent gets no shift');
    }

    public function testSigningInStartsOneShiftAndSigningOutEndsIt(): void
    {
        $u = $this->user('7971');
        AgentShiftService::start($this->db, $u);
        AgentShiftService::start($this->db, $u);   // a second tab or device
        $shifts = $this->shiftsOf('7971');
        $this->assertCount(1, $shifts, 'signing in again goes on with the open shift');
        $this->assertSame('OPEN', $shifts[0]['status']);
        $this->assertSame('Shift 7971', $shifts[0]['agent_name']);

        AgentShiftService::end($this->db, '7971');
        $shifts = $this->shiftsOf('7971');
        $this->assertSame('CLOSED', $shifts[0]['status']);
        $this->assertSame('logout', $shifts[0]['end_reason']);
        $this->assertNotNull($shifts[0]['end_time']);
    }

    public function testARunOutSessionEndsTheShiftAtTheLastActivity(): void
    {
        $lastSeen = $this->dbTime(-2 * 3600);
        $u = $this->user('7971', 'user', $lastSeen);
        $this->db->prepare("INSERT INTO cc_agent_shifts (user_id, agent_extension, agent_name, start_time, status) VALUES (?, '7971', 'Shift 7971', ?, 'OPEN')")
            ->execute([$u['id'], $this->dbTime(-6 * 3600)]);
        $fresh = $this->user('7972', 'user', $this->dbTime(-60));
        $this->db->prepare("INSERT INTO cc_agent_shifts (user_id, agent_extension, agent_name, start_time, status) VALUES (?, '7972', 'Shift 7972', ?, 'OPEN')")
            ->execute([$fresh['id'], $this->dbTime(-3600)]);

        $this->assertGreaterThanOrEqual(1, AgentShiftService::closeIdle($this->db));
        $old = $this->shiftsOf('7971')[0];
        $this->assertSame('CLOSED', $old['status']);
        $this->assertSame('idle', $old['end_reason']);
        $this->assertSame($lastSeen, $old['end_time'], 'ended at the last activity, not when it was noticed');
        $this->assertSame('OPEN', $this->shiftsOf('7972')[0]['status'], 'an agent still working keeps the shift');
    }

    public function testSigningInTheNextDayEndsYesterdaysShiftFirst(): void
    {
        $yesterday = $this->dbTime(-20 * 3600);
        $u = $this->user('7971', 'user', $yesterday);
        $this->db->prepare("INSERT INTO cc_agent_shifts (user_id, agent_extension, agent_name, start_time, status) VALUES (?, '7971', 'Shift 7971', ?, 'OPEN')")
            ->execute([$u['id'], $this->dbTime(-28 * 3600)]);
        AgentShiftService::start($this->db, $u);
        $shifts = $this->shiftsOf('7971');
        $this->assertCount(2, $shifts);
        $this->assertSame(['CLOSED', 'idle', $yesterday], [$shifts[0]['status'], $shifts[0]['end_reason'], $shifts[0]['end_time']]);
        $this->assertSame('OPEN', $shifts[1]['status']);
        $this->assertSame(0, AgentShiftService::closeIdle($this->db, '7971'), 'the new shift is not taken for an old one');
    }

    public function testSigningInToThePortalStartsTheShift(): void
    {
        $u = $this->user('7972');
        // Other tests may have reset the hooks: wire them again as an entrypoint does (idempotent).
        require dirname(__DIR__, 2) . '/src/bootstrap_hooks.php';
        $saved = $_SESSION ?? [];
        $_SESSION = [];
        try {
            establishUserSession($u);
        } finally {
            $_SESSION = $saved;
        }
        $this->assertCount(1, $this->shiftsOf('7972'));
    }

    public function testTheReportSetsBreaksAgainstTheWorkingTime(): void
    {
        $day = '2026-03-12';
        $u = $this->user('7971');
        $v = $this->user('7972');
        $ins = $this->db->prepare("INSERT INTO cc_agent_shifts (user_id, agent_extension, agent_name, start_time, end_time, end_reason, status) VALUES (?, ?, ?, ?, ?, 'logout', 'CLOSED')");
        $ins->execute([$u['id'], '7971', 'Shift 7971', "{$day} 08:00:00", "{$day} 12:00:00"]);   // 4 h
        $ins->execute([$u['id'], '7971', 'Shift 7971', "{$day} 13:00:00", "{$day} 17:00:00"]);   // 4 h
        $ins->execute([$v['id'], '7972', 'Shift 7972', '2026-03-11 22:00:00', "{$day} 06:00:00"]);  // night: 6 h on the day
        $this->db->prepare("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, end_time, duration, status)
                VALUES ('7971', 'Shift 7971', 'Lunch', '{$day} 12:00:00', '{$day} 13:00:00', 3600, 'COMPLETED'),
                       ('7971', 'Shift 7971', 'Break', '{$day} 10:00:00', '{$day} 10:12:00', 720, 'COMPLETED')")->execute();

        $s = PauseReportRepository::summary($day, $day, true, '', '', '');
        $this->assertSame(8 * 3600, $s['by_agent']['7971']['shift_seconds']);
        $this->assertSame(2, $s['by_agent']['7971']['shifts']);
        $this->assertSame(4320, $s['by_agent']['7971']['seconds'], 'breaks of the day');
        $this->assertSame(6 * 3600, $s['by_agent']['7972']['shift_seconds'], 'a night shift counts from midnight');
        $this->assertSame(0, $s['by_agent']['7972']['seconds'], 'an agent without breaks is listed too');
        $this->assertGreaterThanOrEqual(14 * 3600, $s['shift_seconds']);

        $own = PauseReportRepository::summary($day, $day, false, '7972', '', '');
        $this->assertSame([7972], array_keys($own['by_agent']), 'an agent sees only their own shifts');
        $list = PauseReportRepository::shifts($day, $day, true, '', '7971');
        $this->assertCount(2, $list);
        $this->assertSame("{$day} 13:00:00", $list[0]['start_time'], 'newest first');

        $distinct = array_column(PauseReportRepository::distinctAgents(), 'agent_extension');
        $this->assertContains('7972', $distinct, 'an agent with shifts but no breaks still appears in the agent filter');
    }

    public function testThePeriodChoices(): void
    {
        $today = date('Y-m-d');
        $ago = static fn(int $d): string => date('Y-m-d', (int) strtotime("{$today} -{$d} days"));
        $this->assertSame([$today, $today, 'today'], PauseReportRepository::period('today', '', ''));
        $this->assertSame([$ago(1), $ago(1), 'yesterday'], PauseReportRepository::period('yesterday', '', ''));
        $this->assertSame([$ago(6), $today, 'week'], PauseReportRepository::period('week', '', ''));
        $this->assertSame([$ago(29), $today, 'month'], PauseReportRepository::period('month', '', ''));
        $this->assertSame([$ago(89), $today, 'quarter'], PauseReportRepository::period('quarter', '', ''));
        $this->assertSame(['2026-01-01', '2026-03-31', 'custom'], PauseReportRepository::period('custom', '2026-01-01', '2026-03-31'));
        $this->assertSame(['2025-03-31', '2026-03-31', 'custom'], PauseReportRepository::period('custom', '2020-01-01', '2026-03-31'), 'at most a year');
        $this->assertSame([$today, $today, 'today'], PauseReportRepository::period('custom', '2026-03-31', '2026-01-01'), 'end before start');
        $this->assertSame([$today, $today, 'today'], PauseReportRepository::period('custom', "2026-01-01' OR 1=1", '2026-03-31'), 'odd date');
        $this->assertSame([$today, $today, 'today'], PauseReportRepository::period('forever', '', ''), 'unknown choice');
        $this->assertSame(['2026-03-29 00:00:00', '2026-03-30 00:00:00'], PauseReportRepository::bounds('2026-03-29', '2026-03-29'), 'a daylight saving day ends at midnight');
    }
}
