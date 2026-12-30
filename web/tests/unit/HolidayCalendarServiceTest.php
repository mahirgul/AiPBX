<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/HolidayCalendarService.php';

final class HolidayCalendarServiceTest extends TestCase
{
    public function testTypedDaysAndRanges(): void
    {
        $d = HolidayCalendarService::parseText("2026-01-01 New Year\n\n# note\n2026-12-24..2026-12-26 Christmas\n2026-05-01");
        $this->assertSame([
            '2026-01-01' => 'New Year', '2026-05-01' => '',
            '2026-12-24' => 'Christmas', '2026-12-25' => 'Christmas', '2026-12-26' => 'Christmas',
        ], $d);
        $this->assertSame("2026-01-01 New Year\n2026-05-01\n2026-12-24 Christmas\n2026-12-25 Christmas\n2026-12-26 Christmas", HolidayCalendarService::formatText($d));

        $this->expectException(InvalidArgumentException::class);
        HolidayCalendarService::parseText("2026-02-30 Nope");
    }

    public function testIcsAllDayMultiDayAndYearlyEvents(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20260423\r\nDTEND;VALUE=DATE:20260424\r\nSUMMARY:National Sovereignty\\, Children's Day\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20260320\r\nDTEND;VALUE=DATE:20260323\r\nSUMMARY:Ramadan\r\n Feast\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20200101\r\nRRULE:FREQ=YEARLY\r\nSUMMARY:New Year\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART:20261029T090000Z\r\nSUMMARY:Republic Day\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
        $d = HolidayCalendarService::parseIcs($ics, 2026);
        $this->assertSame("National Sovereignty, Children's Day", $d['2026-04-23']);
        $this->assertArrayNotHasKey('2026-04-24', $d); // DTEND is the day after
        $this->assertSame('RamadanFeast', $d['2026-03-20']); // a folded line joins without the space
        $this->assertArrayHasKey('2026-03-22', $d);
        $this->assertArrayNotHasKey('2026-03-23', $d);
        $this->assertSame('New Year', $d['2026-01-01']);
        $this->assertArrayHasKey('2028-01-01', $d);
        $this->assertArrayNotHasKey('2025-01-01', $d); // past years are not written out
        $this->assertArrayNotHasKey('2029-01-01', $d);
        $this->assertSame('Republic Day', $d['2026-10-29']);

        $rruleIcs = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20250101\r\nRRULE:FREQ=YEARLY;COUNT=2\r\nSUMMARY:Two Years\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20250202\r\nRRULE:FREQ=YEARLY;INTERVAL=2\r\nSUMMARY:Biennial\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20250303\r\nRRULE:FREQ=YEARLY;UNTIL=20261231\r\nSUMMARY:Until 2026\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
        $r = HolidayCalendarService::parseIcs($rruleIcs, 2025);
        $this->assertArrayHasKey('2025-01-01', $r);
        $this->assertArrayHasKey('2026-01-01', $r);
        $this->assertArrayNotHasKey('2027-01-01', $r);
        $this->assertArrayHasKey('2025-02-02', $r);
        $this->assertArrayNotHasKey('2026-02-02', $r);
        $this->assertArrayHasKey('2027-02-02', $r);
        $this->assertArrayHasKey('2025-03-03', $r);
        $this->assertArrayHasKey('2026-03-03', $r);
        $this->assertArrayNotHasKey('2027-03-03', $r);

        $this->expectException(InvalidArgumentException::class);
        HolidayCalendarService::parseIcs('<html>not a calendar</html>');
    }

    public function testYearlyWeekdayRulesAndEventScopedExclusions(): void
    {
        $ics = "BEGIN:VCALENDAR\n"
            . "BEGIN:VEVENT\nDTSTART;VALUE=DATE:20240115\nDTEND;VALUE=DATE:20240117\n"
            . "RRULE:FREQ=YEARLY;BYMONTH=1;BYDAY=3MO\nEXDATE;VALUE=DATE:20270118\n"
            . "EXDATE;VALUE=DATE:20280117\nSUMMARY:Winter holiday\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nDTSTART;VALUE=DATE:20270118\nSUMMARY:Other holiday\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nDTSTART;VALUE=DATE:20250526\nRRULE:FREQ=YEARLY;BYMONTH=5;BYDAY=MO;BYSETPOS=-1;COUNT=2\n"
            . "SUMMARY:Last Monday\nEND:VEVENT\nEND:VCALENDAR\n";

        $this->assertSame([
            '2026-01-19' => 'Winter holiday',
            '2026-01-20' => 'Winter holiday',
            '2026-05-25' => 'Last Monday',
            '2027-01-18' => 'Other holiday',
        ], HolidayCalendarService::parseIcs($ics, 2026));
    }

    public function testAddressesMustBeWebAddresses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HolidayCalendarService::fetchIcs('file:///etc/passwd');
    }

    public function testTimeGroupClosesOnItsCalendarDays(): void
    {
        $db = getDB();
        $next = date('Y-m-d', strtotime('+10 days'));
        $past = date('Y-m-d', strtotime('-10 days'));
        $db->prepare('INSERT INTO pbx_holiday_calendars (name, dates_json) VALUES (?, ?)')
            ->execute(['zz_hc_test', json_encode([$past => 'Old', $next => 'Coming'])]);
        $calId = (int) $db->lastInsertId();
        $db->exec("INSERT INTO pbx_time_groups (id, title, time_start, time_end, days_of_week, holiday_calendar_ids, is_active)
                   VALUES (7931, 'zz_hc_tg', '09:00:00', '18:00:00', '1,2,3,4,5', '{$calId}', 1)");
        $db->exec("INSERT INTO pbx_time_conditions (id, title, time_group_id, match_dest_type, match_dest_id, nomatch_dest_type, nomatch_dest_id, is_active)
                   VALUES (7931, 'zz_hc_tc', 7931, 'hangup', '', 'hangup', '', 1)");
        try {
            $this->assertTrue(syncTimeCondition(7931));
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_timecondition_7931.conf');
            $this->assertStringContainsString("\"\${BUGUN}\" = \"{$next}\"]?tc_nomatch", $conf);
            $this->assertStringNotContainsString($past, $conf);

            $this->assertSame([$next], HolidayCalendarService::datesFor("{$calId},0,abc", date('Y-m-d')));
            $this->assertSame((string) $calId, HolidayCalendarService::idCsv([(string) $calId, '0', 'x', (string) $calId]));
        } finally {
            $db->exec('DELETE FROM pbx_time_conditions WHERE id = 7931');
            $db->exec('DELETE FROM pbx_time_groups WHERE id = 7931');
            $db->prepare('DELETE FROM pbx_holiday_calendars WHERE id = ?')->execute([$calId]);
            @unlink(ASTERISK_PBX_DIR . '/extensions_timecondition_7931.conf');
        }
    }

    public function testIcsSplitSeparatesClosedHolidaysAndOpenMakeUpWorkdays(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20260101\r\nDTEND;VALUE=DATE:20260102\r\nSUMMARY:New Year Holiday\r\nSTATUS:CONFIRMED\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART:20260103T090000\r\nDTEND:20260103T180000\r\nSUMMARY:Make-up workday\r\nSTATUS:TENTATIVE\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART;TZID=Asia/Shanghai:20260214T090000\r\nDTEND;TZID=Asia/Shanghai:20260214T180000\r\nSUMMARY:Spring Festival Make-up\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";

        $auto = HolidayCalendarService::parseIcsSplit($ics, HolidayCalendarService::PARSE_MODE_AUTO, 2026);
        $this->assertSame(['2026-01-01' => 'New Year Holiday'], $auto['closed']);
        $this->assertSame([
            '2026-01-03' => 'Make-up workday',
            '2026-02-14' => 'Spring Festival Make-up',
        ], $auto['open']);

        $allClosed = HolidayCalendarService::parseIcsSplit($ics, HolidayCalendarService::PARSE_MODE_ALL_CLOSED, 2026);
        $this->assertSame([], $allClosed['open']);
        $this->assertSame([
            '2026-01-01' => 'New Year Holiday',
            '2026-01-03' => 'Make-up workday',
            '2026-02-14' => 'Spring Festival Make-up',
        ], $allClosed['closed']);
    }

    public function testMakeUpWorkdaysOverrideWeekendsAndClosedHolidaysInDialplan(): void
    {
        $db = getDB();
        $closedDay = date('Y-m-d', strtotime('+10 days'));
        $openDay = date('Y-m-d', strtotime('+12 days'));
        $overlapDay = date('Y-m-d', strtotime('+14 days'));
        $pastOpen = date('Y-m-d', strtotime('-10 days'));

        $db->prepare('INSERT INTO pbx_holiday_calendars (name, dates_json, work_days_json, ics_parse_mode) VALUES (?, ?, ?, ?)')
            ->execute([
                'zz_hc_workday_test',
                json_encode([$closedDay => 'Holiday', $overlapDay => 'Superseded Holiday']),
                json_encode([$pastOpen => 'Past Open', $openDay => 'Make-up Saturday', $overlapDay => 'Make-up Override']),
                'auto',
            ]);
        $calId = (int) $db->lastInsertId();

        // Two rules (morning + afternoon) sharing the same calendar, plus overlapDay also in manual holidays_json.
        $db->prepare("INSERT INTO pbx_time_groups (id, title, time_start, time_end, days_of_week, holidays_json, holiday_calendar_ids, is_active)
            VALUES (7932, 'zz_hc_morning', '08:00:00', '12:00:00', '1,2,3,4,5', ?, ?, 1)")
            ->execute([json_encode([$overlapDay]), (string) $calId]);
        $db->prepare("INSERT INTO pbx_time_groups (id, title, time_start, time_end, days_of_week, holiday_calendar_ids, is_active)
            VALUES (7933, 'zz_hc_afternoon', '13:00:00', '17:00:00', '1,2,3,4,5', ?, 1)")
            ->execute([(string) $calId]);

        $rulesJson = json_encode([
            ['time_group_id' => 7932, 'match_dest_type' => 'hangup', 'match_dest_id' => ''],
            ['time_group_id' => 7933, 'match_dest_type' => 'hangup', 'match_dest_id' => ''],
        ]);
        $db->prepare("INSERT INTO pbx_time_conditions (id, title, time_group_id, match_dest_type, match_dest_id, nomatch_dest_type, nomatch_dest_id, rules_json, timezone, is_active)
            VALUES (7932, 'zz_hc_tc_workday', 7932, 'hangup', '', 'hangup', '', ?, 'Asia/Shanghai', 1)")
            ->execute([$rulesJson]);

        try {
            $overrides = HolidayCalendarService::overridesFor((string) $calId, date('Y-m-d'));
            $this->assertSame([$closedDay, $overlapDay], $overrides['closed']);
            $this->assertSame([$openDay, $overlapDay], $overrides['open']);
            $this->assertSame([$openDay, $overlapDay], HolidayCalendarService::workDaysFor((string) $calId, date('Y-m-d')));

            $this->assertTrue(syncTimeCondition(7932));
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_timecondition_7932.conf');

            // Open overrides come before closed holidays and share one tc_open_0 branch.
            $openPos = strpos($conf, "\"\${BUGUN}\" = \"{$openDay}\"]?tc_open_0");
            $overlapPos = strpos($conf, "\"\${BUGUN}\" = \"{$overlapDay}\"]?tc_open_0");
            $closedPos = strpos($conf, "\"\${BUGUN}\" = \"{$closedDay}\"]?tc_nomatch");
            $this->assertNotFalse($openPos);
            $this->assertNotFalse($overlapPos);
            $this->assertNotFalse($closedPos);
            $this->assertLessThan($closedPos, $openPos, 'Open date checks must precede closed holiday checks');
            $this->assertLessThan($closedPos, $overlapPos, 'Open override must take precedence over closed holiday');
            $this->assertStringNotContainsString("\"\${BUGUN}\" = \"{$overlapDay}\"]?tc_nomatch", $conf, 'Open > closed priority removes overlap from closed jump');
            $this->assertStringNotContainsString($pastOpen, $conf, 'Past open workdays are not emitted');

            // The open branch evaluates both rules by time-of-day only (*,*,*) with the condition timezone.
            $this->assertStringContainsString('same => n(tc_open_0),NoOp(Time Condition 7932 Open Workday Override)', $conf);
            $this->assertStringContainsString('GotoIfTime(08:00-12:00,*,*,*,Asia/Shanghai?tc_rule_0)', $conf);
            $this->assertStringContainsString('GotoIfTime(13:00-17:00,*,*,*,Asia/Shanghai?tc_rule_1)', $conf);
        } finally {
            $db->exec('DELETE FROM pbx_time_conditions WHERE id = 7932');
            $db->exec('DELETE FROM pbx_time_groups WHERE id IN (7932, 7933)');
            $db->prepare('DELETE FROM pbx_holiday_calendars WHERE id = ?')->execute([$calId]);
            @unlink(ASTERISK_PBX_DIR . '/extensions_timecondition_7932.conf');
        }
    }
}
