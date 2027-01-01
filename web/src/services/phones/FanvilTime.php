<?php
require_once __DIR__ . '/PhoneTemplate.php';

/**
 * Time zone and daylight saving time for Fanvil SIP phones.
 *
 * Fanvil encodes <TimeZone> in quarter-hours east of UTC (UTC+0 = 0, UTC+1 = 4,
 * UTC+3 = 12, UTC+5:30 = 22, UTC-5 = -20) alongside a <TimeZoneName> label
 * ("UCT", "UTC+3", "UTC-05"). When a zone follows a recurring weekly DST rule
 * over the coming years, manual by-week DST rules (EnableDST = 2, DSTFixedType = 2)
 * are emitted using the zone's standard (winter) offset so the phone shifts its
 * clock automatically without depending on firmware-specific city tables.
 */
final class FanvilTime
{
    /** Years a weekly DST transition must hold to be written as a recurring rule. */
    private const YEARS = 6;

    /**
     * Settings for modern Fanvil <sysConf> XML (<phone><date>).
     *
     * @param string $zone IANA time zone name
     * @param int $offset current UTC offset in minutes east of UTC (fallback when zone is unknown)
     * @param int|null $now Unix timestamp, for deterministic tests
     * @return array<string, string>
     */
    public static function settings(string $zone, int $offset, ?int $now = null): array
    {
        $spec = self::compute($zone, $offset, $now ?? time());
        $out = [
            'TimeZone' => (string) self::quarterHours($spec['std_minutes']),
            'TimeZoneName' => self::zoneName($spec['std_minutes']),
        ];
        if (!$spec['dst']) {
            $out['EnableDST'] = '0';
            return $out;
        }
        return $out + [
            'EnableDST' => '2',
            'DSTFixedType' => '2',
            'DSTMinOffset' => (string) $spec['save_minutes'],
            'DSTStartMon' => (string) $spec['start']['month'],
            'DSTStartWeek' => (string) $spec['start']['week'],
            'DSTStartWday' => (string) $spec['start']['wday'],
            'DSTStartHour' => (string) $spec['start']['hour'],
            'DSTEndMon' => (string) $spec['end']['month'],
            'DSTEndWeek' => (string) $spec['end']['week'],
            'DSTEndWday' => (string) $spec['end']['wday'],
            'DSTEndHour' => (string) $spec['end']['hour'],
        ];
    }

    /**
     * Settings for legacy Fanvil <VOIP_CONFIG_FILE> XML (<GLOBAL_CONFIG_MODULE>).
     *
     * @return array<string, string>
     */
    public static function legacySettings(string $zone, int $offset, ?int $now = null): array
    {
        $spec = self::compute($zone, $offset, $now ?? time());
        $out = [
            'Time_Zone' => (string) self::quarterHours($spec['std_minutes']),
            'Time_Zone_Name' => self::zoneName($spec['std_minutes']),
        ];
        if (!$spec['dst']) {
            $out['Enable_DST'] = '0';
            return $out;
        }
        return $out + [
            'Enable_DST' => '2',
            'DST_Fixed_Type' => '2',
            'DST_Min_Offset' => (string) $spec['save_minutes'],
            'DST_Start_Mon' => (string) $spec['start']['month'],
            'DST_Start_Week' => (string) $spec['start']['week'],
            'DST_Start_Wday' => (string) $spec['start']['wday'],
            'DST_Start_Hour' => (string) $spec['start']['hour'],
            'DST_End_Mon' => (string) $spec['end']['month'],
            'DST_End_Week' => (string) $spec['end']['week'],
            'DST_End_Wday' => (string) $spec['end']['wday'],
            'DST_End_Hour' => (string) $spec['end']['hour'],
        ];
    }

    /** Quarter-hours east of UTC (clamped to Fanvil's [-48, +56] range). */
    public static function quarterHours(int $minutes): int
    {
        return max(-48, min(56, (int) round($minutes / 15)));
    }

    /** Fanvil <TimeZoneName> label: "UCT", "UTC+3", "UTC-05", "UTC+5:30". */
    public static function zoneName(int $minutes): string
    {
        if ($minutes === 0) {
            return 'UCT';
        }
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);
        $h = intdiv($abs, 60);
        $m = $abs % 60;
        if ($m > 0) {
            return sprintf('UTC%s%d:%02d', $sign, $h, $m);
        }
        if ($minutes < 0 && $h < 10) {
            return sprintf('UTC-0%d', $h);
        }
        return sprintf('UTC%s%d', $sign, $h);
    }

    /**
     * @return array{
     *   std_minutes: int,
     *   dst: bool,
     *   save_minutes: int,
     *   start: array{month: int, week: int, wday: int, hour: int},
     *   end: array{month: int, week: int, wday: int, hour: int}
     * }
     */
    private static function compute(string $zone, int $offset, int $now): array
    {
        $empty = ['month' => 0, 'week' => 0, 'wday' => 0, 'hour' => 0];
        $changes = self::changes($zone, $now);
        $next = [];
        foreach ($changes as $change) {
            $next[$change['to'] > $change['from'] ? 'start' : 'end'] ??= $change;
        }
        if (count($next) < 2) {
            return ['std_minutes' => $offset, 'dst' => false, 'save_minutes' => 0, 'start' => $empty, 'end' => $empty];
        }
        $start = self::weekRule($changes, $next['start']);
        $end = self::weekRule($changes, $next['end']);
        if ($start === null || $end === null) {
            return ['std_minutes' => $offset, 'dst' => false, 'save_minutes' => 0, 'start' => $empty, 'end' => $empty];
        }
        return [
            'std_minutes' => $next['start']['from'],
            'dst' => true,
            'save_minutes' => max(15, min(120, $next['start']['to'] - $next['start']['from'])),
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * @return list<array{from: int, to: int, local: \DateTimeImmutable}>
     */
    private static function changes(string $zone, int $now): array
    {
        if ($zone === '') {
            return [];
        }
        try {
            $transitions = (new \DateTimeZone($zone))->getTransitions($now, $now + self::YEARS * 366 * 86400) ?: [];
        } catch (\Exception $e) {
            return [];
        }
        $out = [];
        for ($i = 1; $i < count($transitions); $i++) {
            [$from, $to] = [$transitions[$i - 1]['offset'], $transitions[$i]['offset']];
            if ($from !== $to) {
                $out[] = [
                    'from' => intdiv($from, 60),
                    'to' => intdiv($to, 60),
                    'local' => new \DateTimeImmutable('@' . ($transitions[$i]['ts'] + $from)),
                ];
            }
        }
        return $out;
    }

    /**
     * Recurring by-week rule: month 1..12, week 1..5 (5 = last week), wday 0..6 (0 = Sunday), hour 0..23.
     *
     * @param list<array{from: int, to: int, local: \DateTimeImmutable}> $changes
     * @param array{from: int, to: int, local: \DateTimeImmutable} $first
     * @return array{month: int, week: int, wday: int, hour: int}|null
     */
    private static function weekRule(array $changes, array $first): ?array
    {
        $common = null;
        foreach ($changes as $change) {
            if (($change['to'] > $change['from']) !== ($first['to'] > $first['from'])) {
                continue;
            }
            $local = $change['local'];
            $day = (int) $local->format('j');
            $weeks = $day <= 28 ? [intdiv($day - 1, 7) + 1] : [];
            if ($day + 7 > (int) $local->format('t')) {
                $weeks[] = 5;
            }
            $month = (int) $local->format('n');
            $wday = (int) $local->format('w'); // 0 = Sunday .. 6 = Saturday
            $hour = min(23, (int) $local->format('G'));
            $rules = array_map(static fn (int $w): string => "{$month}/{$w}/{$wday}/{$hour}", $weeks);
            $common = $common === null ? $rules : array_values(array_intersect($common, $rules));
        }
        if ($common === null || $common === []) {
            return null;
        }
        [$month, $week, $wday, $hour] = array_map('intval', explode('/', $common[0]));
        return ['month' => $month, 'week' => $week, 'wday' => $wday, 'hour' => $hour];
    }
}
