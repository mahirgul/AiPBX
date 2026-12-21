<?php
/**
 * Days of the month and months of a time group.
 *
 * A time group says "these hours on these weekdays". These two optional
 * fields narrow it to dates that come back every year, for example
 * "24 and 31 of December from 18:00": Asterisk's GotoIfTime() already takes
 * a day-of-month and a month field, the time group only had to fill them.
 *
 * Stored as typed, normalized: days "24,31" or "1-7,15" (1-31), months
 * "1,12" or "11-2" (1-12, a range may wrap past December). Empty = every day /
 * every month, as before.
 */
final class TimeGroupDates
{
    private const MONTHS = [1 => 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /** "24, 31" -> "24,31"; '' -> ''. Throws \InvalidArgumentException on anything else. */
    public static function normalizeDays(string $raw): string
    {
        return self::normalize($raw, 31);
    }

    /**
     * Months from the form's checkboxes (["12", "1"]) or from the API ("11-2", "1,12").
     * Throws \InvalidArgumentException on anything else.
     */
    public static function normalizeMonths($raw): string
    {
        if (is_array($raw)) {
            $raw = implode(',', array_map('strval', $raw));
        }
        return self::normalize((string) $raw, 12);
    }

    /** The day-of-month field of GotoIfTime(): "24&31", "1-7&15", or "*". */
    public static function asteriskDays(string $normalized): string
    {
        return $normalized === '' ? '*' : str_replace(',', '&', $normalized);
    }

    /** The month field of GotoIfTime(): "dec", "nov-feb&jun", or "*". */
    public static function asteriskMonths(string $normalized): string
    {
        if ($normalized === '') {
            return '*';
        }
        $parts = [];
        foreach (explode(',', $normalized) as $part) {
            $parts[] = implode('-', array_map(static fn(string $m): string => self::MONTHS[(int) $m], explode('-', $part)));
        }
        return implode('&', $parts);
    }

    /** Whether the date of $ts is inside the group's days and months (the time and weekday are checked elsewhere). */
    public static function matches(string $days, string $months, int $ts): bool
    {
        return self::inList($days, (int) date('j', $ts), 31) && self::inList($months, (int) date('n', $ts), 12);
    }

    /** Short text for the list of groups: "24, 31 · Dec", '' when the group has no dates. */
    public static function label(string $days, string $months, array $monthNames): string
    {
        $out = [];
        if ($days !== '') {
            $out[] = str_replace(',', ', ', $days);
        }
        if ($months !== '') {
            $names = [];
            foreach (explode(',', $months) as $part) {
                $names[] = implode('-', array_map(static fn(string $m): string => $monthNames[(int) $m] ?? $m, explode('-', $part)));
            }
            $out[] = implode(', ', $names);
        }
        return implode(' · ', $out);
    }

    private static function normalize(string $raw, int $max): string
    {
        $raw = preg_replace('/\s+/', '', $raw);
        if ($raw === '') {
            return '';
        }
        $out = [];
        foreach (explode(',', $raw) as $part) {
            if (!preg_match('/^(\d{1,2})(?:-(\d{1,2}))?$/D', $part, $m)) {
                throw new \InvalidArgumentException($part);
            }
            $a = (int) $m[1];
            $b = isset($m[2]) ? (int) $m[2] : $a;
            if ($a < 1 || $a > $max || $b < 1 || $b > $max) {
                throw new \InvalidArgumentException($part);
            }
            $one = $a === $b ? (string) $a : "{$a}-{$b}";
            if (!in_array($one, $out, true)) {
                $out[] = $one;
            }
        }
        return implode(',', $out);
    }

    private static function inList(string $normalized, int $value, int $max): bool
    {
        if ($normalized === '') {
            return true;
        }
        foreach (explode(',', $normalized) as $part) {
            [$a, $b] = array_map('intval', array_pad(explode('-', $part), 2, $part));
            // A range may wrap (Nov-Feb), as in Asterisk.
            if ($a <= $b ? ($value >= $a && $value <= $b) : ($value >= $a || $value <= $b)) {
                return true;
            }
        }
        return false;
    }
}
