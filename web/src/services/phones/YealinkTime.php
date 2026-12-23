<?php
require_once __DIR__ . '/PhoneTemplate.php';

/**
 * Time zone and daylight saving time of Yealink phones. The change dates are written as a rule instead
 * of left to the phone (summer_time = 2): that needs the zone's name in the phone's own list, which
 * differs between firmware versions and follows the laws of its time.
 */
final class YealinkTime
{
    /** Years a "last Sunday of March" must hold for to be written as a rule. */
    private const YEARS = 6;

    /**
     * @param string $zone IANA name
     * @param int $offset minutes east of UTC now, used when the zone is unknown
     * @param int|null $now Unix time, for tests
     * @return array<string, string> setting => value
     */
    public static function settings(string $zone, int $offset, ?int $now = null): array
    {
        $changes = self::changes($zone, $now ?? time());
        $next = [];
        foreach ($changes as $change) {
            $next[$change['to'] > $change['from'] ? 'start' : 'end'] ??= $change;
        }
        if (count($next) < 2) {
            // No daylight saving time, or it is being abolished: the offset of today.
            return ['local_time.time_zone' => PhoneTemplate::offsetHours($offset), 'local_time.summer_time' => '0'];
        }
        $start = self::rule($changes, $next['start']);
        $end = self::rule($changes, $next['end']);
        $byWeek = $start !== null && $end !== null;
        return [
            'local_time.time_zone' => PhoneTemplate::offsetHours($next['start']['from']),
            'local_time.summer_time' => '1',
            'local_time.dst_time_type' => $byWeek ? '1' : '0',
            'local_time.start_time' => $byWeek ? $start : $next['start']['local']->format('n/j/G'),
            'local_time.end_time' => $byWeek ? $end : $next['end']['local']->format('n/j/G'),
            'local_time.offset_time' => (string) ($next['start']['to'] - $next['start']['from']),
        ];
    }

    /**
     * Clock changes from now on. "local" is the time the clock shows just as it changes.
     *
     * @return list<array{from: int, to: int, local: \DateTimeImmutable}> offsets in minutes
     */
    private static function changes(string $zone, int $now): array
    {
        try {
            $transitions = (new \DateTimeZone($zone))->getTransitions($now, $now + self::YEARS * 366 * 86400) ?: [];
        } catch (\Exception $e) {
            return [];
        }
        $out = [];
        for ($i = 1; $i < count($transitions); $i++) {
            [$from, $to] = [$transitions[$i - 1]['offset'], $transitions[$i]['offset']];
            if ($from !== $to) {
                $out[] = ['from' => intdiv($from, 60), 'to' => intdiv($to, 60),
                    'local' => new \DateTimeImmutable('@' . ($transitions[$i]['ts'] + $from))];
            }
        }
        return $out;
    }

    /**
     * Month/week of the month/day of the week/hour (week 5 = the last one, day 1 = Monday), or null
     * when the changes of the coming years do not follow such a rule.
     *
     * @param list<array{from: int, to: int, local: \DateTimeImmutable}> $changes
     * @param array{from: int, to: int, local: \DateTimeImmutable} $first
     */
    private static function rule(array $changes, array $first): ?string
    {
        $common = null;
        foreach ($changes as $change) {
            if (($change['to'] > $change['from']) !== ($first['to'] > $first['from'])) {
                continue;
            }
            $local = $change['local'];
            $day = (int) $local->format('j');
            // Days 22 to 28 may be the fourth or the last one: the other years tell which.
            $weeks = $day <= 28 ? [intdiv($day - 1, 7) + 1] : [];
            if ($day + 7 > (int) $local->format('t')) {
                $weeks[] = 5;
            }
            $rules = array_map(static fn(int $week): string => $local->format('n') . "/{$week}/" . $local->format('N/G'), $weeks);
            $common = $common === null ? $rules : array_values(array_intersect($common, $rules));
        }
        return $common[0] ?? null;
    }
}
