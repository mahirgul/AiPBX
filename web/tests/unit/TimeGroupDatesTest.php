<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/helpers.php';
require_once __DIR__ . '/../../src/services/TimeGroupDates.php';
require_once __DIR__ . '/../../src/services/TimeConditionService.php';
require_once __DIR__ . '/../../src/services/WebWidgetService.php';
require_once __DIR__ . '/../../src/sync/SyncTimeConditions.php';

/**
 * Days of the month and months of a time group: the Christmas example of
 * docs/time-conditions.md, from the form to GotoIfTime().
 */
final class TimeGroupDatesTest extends TestCase
{
    public function testNormalizesWhatTheFormAndTheApiSend(): void
    {
        $this->assertSame('', TimeGroupDates::normalizeDays(''));
        $this->assertSame('24,31', TimeGroupDates::normalizeDays(' 24, 31 ,24'));
        $this->assertSame('1-7,15', TimeGroupDates::normalizeDays('1-7,15'));
        $this->assertSame('12', TimeGroupDates::normalizeMonths(['12']));
        $this->assertSame('11-2', TimeGroupDates::normalizeMonths('11-2'));
        $this->assertSame('', TimeGroupDates::normalizeMonths([]));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function badInput(): array
    {
        return [
            'day 0' => ['0', false], 'day 32' => ['32', false], 'letters' => ['24,xx', false],
            'semicolon' => ['24;31', false], 'month 13' => ['13', true], 'half range' => ['3-', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badInput')]
    public function testRejectsWhatIsNotADayOrAMonth(string $raw, bool $isMonth): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $isMonth ? TimeGroupDates::normalizeMonths($raw) : TimeGroupDates::normalizeDays($raw);
    }

    public function testWritesTheGotoIfTimeFields(): void
    {
        $this->assertSame('*', TimeGroupDates::asteriskDays(''));
        $this->assertSame('24&31', TimeGroupDates::asteriskDays('24,31'));
        $this->assertSame('*', TimeGroupDates::asteriskMonths(''));
        $this->assertSame('dec', TimeGroupDates::asteriskMonths('12'));
        $this->assertSame('nov-feb&jun', TimeGroupDates::asteriskMonths('11-2,6'));
    }

    public function testMatchesTheDateLikeAsterisk(): void
    {
        $eve = mktime(19, 0, 0, 12, 24, 2026);
        $this->assertTrue(TimeGroupDates::matches('24,31', '12', $eve));
        $this->assertFalse(TimeGroupDates::matches('24,31', '12', mktime(19, 0, 0, 12, 23, 2026)));
        $this->assertFalse(TimeGroupDates::matches('24,31', '12', mktime(19, 0, 0, 1, 24, 2027)));
        $this->assertTrue(TimeGroupDates::matches('', '11-2', mktime(12, 0, 0, 1, 10, 2027)), 'a month range wraps past December');
        $this->assertFalse(TimeGroupDates::matches('', '11-2', mktime(12, 0, 0, 6, 10, 2027)));
        $this->assertTrue(TimeGroupDates::matches('', '', $eve), 'no dates: every day');
    }

    public function testSavesTheDatesAndRefusesBadOnes(): void
    {
        $_SESSION['csrf_token'] = 'test_csrf_tg_dates';
        $db = getDB();
        $res = TimeConditionService::saveTimeGroup([
            'csrf_token' => 'test_csrf_tg_dates', 'tg_id' => 0, 'title' => 'Unit Christmas Eve evening',
            'time_start' => '18:00', 'time_end' => '23:59', 'days' => ['1', '2', '3', '4', '5', '6', '7'],
            'days_of_month' => '24, 31', 'months' => ['12'],
        ]);
        $tgId = (int) $db->query("SELECT MAX(id) FROM pbx_time_groups WHERE title = 'Unit Christmas Eve evening'")->fetchColumn();
        try {
            $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));
            $row = $db->query("SELECT days_of_month, months FROM pbx_time_groups WHERE id = {$tgId}")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['days_of_month' => '24,31', 'months' => '12'], $row);

            $bad = TimeConditionService::saveTimeGroup([
                'csrf_token' => 'test_csrf_tg_dates', 'tg_id' => $tgId, 'title' => 'Unit Christmas Eve evening',
                'days_of_month' => '32',
            ]);
            $this->assertFalse($bad['success']);
            $this->assertStringContainsString('32', (string) ($bad['error'] ?? ''));

            // Saved without dates: every day again, stored as NULL.
            $plain = TimeConditionService::saveTimeGroup([
                'csrf_token' => 'test_csrf_tg_dates', 'tg_id' => $tgId, 'title' => 'Unit Christmas Eve evening',
            ]);
            $this->assertTrue($plain['success']);
            $row = $db->query("SELECT days_of_month, months FROM pbx_time_groups WHERE id = {$tgId}")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['days_of_month' => null, 'months' => null], $row);
        } finally {
            $db->prepare('DELETE FROM pbx_time_groups WHERE id = ?')->execute([$tgId]);
            $db->prepare("DELETE FROM sys_pending_sync WHERE entity_type = 'time_group' AND entity_id = ?")->execute([(string) $tgId]);
        }
    }

    public function testChristmasTimeConditionDialplan(): void
    {
        $db = getDB();
        $groups = [];
        $insert = $db->prepare('INSERT INTO pbx_time_groups (title, time_start, time_end, days_of_week, days_of_month, months) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ([
            ['Unit Eve evenings', '18:00:00', '23:59:00', '24,31', '12'],
            ['Unit morning after', '00:00:00', '06:59:00', '26', '12'],
            ['Unit every day', '09:00:00', '18:00:00', null, null],
        ] as [$title, $start, $end, $days, $months]) {
            $insert->execute([$title, $start, $end, '1,2,3,4,5,6,7', $days, $months]);
            $groups[] = (int) $db->lastInsertId();
        }
        $rules = json_encode(array_map(static fn(int $id): array => ['time_group_id' => $id, 'match_dest_type' => 'hangup', 'match_dest_id' => ''], $groups));
        $db->prepare("INSERT INTO pbx_time_conditions (title, time_group_id, match_dest_type, match_dest_id, nomatch_dest_type, nomatch_dest_id, rules_json, timezone, is_active) VALUES (?, ?, 'hangup', '', 'hangup', '', ?, 'Europe/Madrid', 1)")
            ->execute(['Unit Christmas', $groups[0], $rules]);
        $tcId = (int) $db->lastInsertId();

        $confFile = rtrim(getenv('ASTERISK_PBX_DIR') ?: '/etc/asterisk', '/') . "/extensions_timecondition_{$tcId}.conf";
        try {
            syncTimeCondition($tcId);
            $conf = (string) file_get_contents($confFile);
            $this->assertStringContainsString('GotoIfTime(18:00-23:59,mon&tue&wed&thu&fri&sat&sun,24&31,dec,Europe/Madrid?tc_rule_0)', $conf);
            $this->assertStringContainsString('GotoIfTime(00:00-06:59,mon&tue&wed&thu&fri&sat&sun,26,dec,Europe/Madrid?tc_rule_1)', $conf);
            $this->assertStringContainsString('GotoIfTime(09:00-18:00,mon&tue&wed&thu&fri&sat&sun,*,*,Europe/Madrid?tc_rule_2)', $conf, 'a group without dates is unchanged');
        } finally {
            @unlink($confFile);
            $db->prepare('DELETE FROM pbx_time_conditions WHERE id = ?')->execute([$tcId]);
            foreach ($groups as $id) {
                $db->prepare('DELETE FROM pbx_time_groups WHERE id = ?')->execute([$id]);
            }
        }
    }

    public function testWebWidgetHoursFollowTheDates(): void
    {
        $db = getDB();
        $db->prepare('INSERT INTO pbx_time_groups (title, time_start, time_end, days_of_week, days_of_month, months) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['Unit widget Christmas Eve', '18:00:00', '23:59:00', '1,2,3,4,5,6,7', '24', '12']);
        $tgId = (int) $db->lastInsertId();
        try {
            $this->assertTrue(WebWidgetService::isWithinTimeGroup($tgId, mktime(19, 0, 0, 12, 24, 2026)));
            $this->assertFalse(WebWidgetService::isWithinTimeGroup($tgId, mktime(19, 0, 0, 12, 23, 2026)));
            $this->assertFalse(WebWidgetService::isWithinTimeGroup($tgId, mktime(17, 0, 0, 12, 24, 2026)));
        } finally {
            $db->prepare('DELETE FROM pbx_time_groups WHERE id = ?')->execute([$tgId]);
        }
    }
}
