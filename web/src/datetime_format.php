<?php

/**
 * Portal-wide display date and time formatting.
 *
 * Reads the administrator's `date_format` and `time_format` preferences from
 * sys_settings, validates them strictly against safe format presets or a
 * whitelisted token parser, and formats timestamps for HTML views, emails,
 * PDFs, Excel exports, and client-side table sorting. Database values, filenames,
 * and machine-readable ISO parameters are never modified by these helpers.
 */

const DATE_FORMAT_PRESETS = [
    'd.m.Y'    => 'DD.MM.YYYY',
    'Y-m-d'    => 'YYYY-MM-DD',
    'd/m/Y'    => 'DD/MM/YYYY',
    'm/d/Y'    => 'MM/DD/YYYY',
    'Y年n月j日' => 'YYYY年M月D日',
];

const TIME_FORMAT_PRESETS = ['24h', '12h'];

/**
 * Compile a preset key or a custom token pattern (e.g. `YYYY-MM-DD`, `M/D/YY`)
 * into a PHP date() format string. Never passes arbitrary characters to date().
 */
function compileDateFormat(string $pattern): ?string
{
    $pattern = trim($pattern);
    if ($pattern === '') {
        return null;
    }
    if (array_key_exists($pattern, DATE_FORMAT_PRESETS)) {
        return $pattern;
    }
    if (!mb_check_encoding($pattern, 'UTF-8')) {
        return null;
    }
    $charLen = mb_strlen($pattern, 'UTF-8');
    if ($charLen < 4 || $charLen > 24) {
        return null;
    }

    $tokenMap = [
        'YYYY' => 'Y',
        'YY'   => 'y',
        'MM'   => 'm',
        'M'    => 'n',
        'DD'   => 'd',
        'D'    => 'j',
    ];
    $allowedSeps = ['-', '.', '/', ' ', ',', '年', '月', '日'];

    $out = '';
    $hasYear = false;
    $hasMonth = false;
    $hasDay = false;
    $i = 0;
    $byteLen = strlen($pattern);

    while ($i < $byteLen) {
        $matched = false;
        foreach ($tokenMap as $tok => $phpCode) {
            $tLen = strlen($tok);
            if (substr($pattern, $i, $tLen) === $tok) {
                $out .= $phpCode;
                if ($tok === 'YYYY' || $tok === 'YY') {
                    $hasYear = true;
                } elseif ($tok === 'MM' || $tok === 'M') {
                    $hasMonth = true;
                } else {
                    $hasDay = true;
                }
                $i += $tLen;
                $matched = true;
                break;
            }
        }
        if ($matched) {
            continue;
        }
        $ch = mb_substr(substr($pattern, $i), 0, 1, 'UTF-8');
        if ($ch === '' || !in_array($ch, $allowedSeps, true)) {
            return null;
        }
        $out .= $ch;
        $i += strlen($ch);
    }

    return ($hasYear && $hasMonth && $hasDay) ? $out : null;
}

function isValidDateFormat(string $pattern): bool
{
    return compileDateFormat($pattern) !== null;
}

function isValidTimeFormat(string $format): bool
{
    return in_array($format, TIME_FORMAT_PRESETS, true);
}

/**
 * In-request cache accessor/resetter so multiple rows on a report page do not
 * hit sys_settings repeatedly, while setSystemSetting() clears it cleanly.
 *
 * @return array{date: ?string, time: ?string}
 */
function &_dateTimeFormatCache(bool $reset = false): array
{
    static $cache = ['date' => null, 'time' => null];
    if ($reset) {
        $cache = ['date' => null, 'time' => null];
    }
    return $cache;
}

function resetDateTimeFormatCache(): void
{
    _dateTimeFormatCache(true);
}

/**
 * Returns the stored date format preference (`d.m.Y`, `Y-m-d`, ... or valid custom token pattern).
 */
function getDateFormatSetting(): string
{
    $cache = &_dateTimeFormatCache();
    if ($cache['date'] !== null) {
        return $cache['date'];
    }
    $raw = function_exists('getSystemSetting') ? (string) getSystemSetting('date_format', 'd.m.Y') : 'd.m.Y';
    $raw = trim($raw);
    $cache['date'] = compileDateFormat($raw) !== null ? $raw : 'd.m.Y';
    return $cache['date'];
}

/**
 * Returns the stored time format preference ('24h' or '12h').
 */
function getTimeFormatSetting(): string
{
    $cache = &_dateTimeFormatCache();
    if ($cache['time'] !== null) {
        return $cache['time'];
    }
    $raw = function_exists('getSystemSetting') ? (string) getSystemSetting('time_format', '24h') : '24h';
    $cache['time'] = $raw === '12h' ? '12h' : '24h';
    return $cache['time'];
}

function resolveDisplayTimestamp(int|string|null $value = null): ?int
{
    if ($value === null) {
        return time();
    }
    if (is_int($value)) {
        return $value;
    }
    $trimmed = trim($value);
    if ($trimmed === '' || str_starts_with($trimmed, '0000-00-00')) {
        return null;
    }
    if (preg_match('/^-?\d+$/', $trimmed) === 1) {
        return (int) $trimmed;
    }
    $ts = strtotime($trimmed);
    return $ts === false ? null : $ts;
}

function dateFormatPhpSpec(): string
{
    return compileDateFormat(getDateFormatSetting()) ?? 'd.m.Y';
}

function timeFormatPhpSpec(bool $withSeconds = false): string
{
    if (getTimeFormatSetting() === '12h') {
        return $withSeconds ? 'g:i:s A' : 'g:i A';
    }
    return $withSeconds ? 'H:i:s' : 'H:i';
}

function formatDate(int|string|null $value = null): string
{
    $ts = resolveDisplayTimestamp($value);
    return $ts === null ? '' : date(dateFormatPhpSpec(), $ts);
}

function formatTime(int|string|null $value = null, bool $withSeconds = false): string
{
    $ts = resolveDisplayTimestamp($value);
    return $ts === null ? '' : date(timeFormatPhpSpec($withSeconds), $ts);
}

function formatDateTime(int|string|null $value = null, bool $withSeconds = false): string
{
    $ts = resolveDisplayTimestamp($value);
    return $ts === null ? '' : date(dateFormatPhpSpec() . ' ' . timeFormatPhpSpec($withSeconds), $ts);
}

function shortDateFormatPhpSpec(): string
{
    $setting = getDateFormatSetting();
    $presetMap = [
        'd.m.Y'    => 'd.m',
        'Y-m-d'    => 'm-d',
        'd/m/Y'    => 'd/m',
        'm/d/Y'    => 'm/d',
        'Y年n月j日' => 'n月j日',
    ];
    if (isset($presetMap[$setting])) {
        return $presetMap[$setting];
    }
    // Strip the year token and its adjacent separator from a custom pattern.
    $stripped = (string) preg_replace('/Y{2,4}(?:年|[-.\/\s,]+)?|(?:[-.\/\s,]+)Y{2,4}/u', '', dateTimeTokenPattern($setting));
    $stripped = trim($stripped, "-./ ,\t");
    if ($stripped !== '') {
        $php = strtr($stripped, [
            'MM' => 'm',
            'M'  => 'n',
            'DD' => 'd',
            'D'  => 'j',
        ]);
        if (preg_match('/[mn].*[dj]|[dj].*[mn]/', $php) === 1 && preg_match('/^[mndj.\-\/ ,年月日]+$/u', $php) === 1) {
            return $php;
        }
    }
    return 'd.m';
}

function formatShortDate(int|string|null $value = null): string
{
    $ts = resolveDisplayTimestamp($value);
    return $ts === null ? '' : date(shortDateFormatPhpSpec(), $ts);
}

function formatShortDateTime(int|string|null $value = null, bool $withSeconds = false): string
{
    $ts = resolveDisplayTimestamp($value);
    return $ts === null ? '' : date(shortDateFormatPhpSpec() . ' ' . timeFormatPhpSpec($withSeconds), $ts);
}

function dateTimeTokenPattern(?string $setting = null): string
{
    $raw = trim($setting ?? getDateFormatSetting());
    if (isset(DATE_FORMAT_PRESETS[$raw])) {
        return DATE_FORMAT_PRESETS[$raw];
    }
    return $raw !== '' ? $raw : DATE_FORMAT_PRESETS['d.m.Y'];
}

function xlsxDateTimeFormatCode(): string
{
    $tokens = dateTimeTokenPattern();
    $datePart = '';
    $len = strlen($tokens);
    $i = 0;
    $map = [
        'YYYY' => 'yyyy',
        'YY'   => 'yy',
        'MM'   => 'mm',
        'M'    => 'm',
        'DD'   => 'dd',
        'D'    => 'd',
    ];
    while ($i < $len) {
        $matched = false;
        foreach ($map as $tok => $xl) {
            $tLen = strlen($tok);
            if (substr($tokens, $i, $tLen) === $tok) {
                $datePart .= $xl;
                $i += $tLen;
                $matched = true;
                break;
            }
        }
        if ($matched) {
            continue;
        }
        $ch = mb_substr(substr($tokens, $i), 0, 1, 'UTF-8');
        if ($ch === '年' || $ch === '月' || $ch === '日') {
            $datePart .= '"' . $ch . '"';
        } else {
            $datePart .= $ch;
        }
        $i += strlen($ch);
    }
    $timePart = getTimeFormatSetting() === '12h' ? 'h:mm:ss AM/PM' : 'hh:mm:ss';
    return trim($datePart) . ' ' . $timePart;
}

/** @return array{date_format: string, time_format: string, order: string} */
function dateTimeFormatJsConfig(): array
{
    $tokens = dateTimeTokenPattern();
    $mPos = strpos($tokens, 'M');
    $dPos = strpos($tokens, 'D');
    $yPos = strpos($tokens, 'Y');
    $order = 'dmy';
    if ($yPos !== false && $mPos !== false && $dPos !== false) {
        if ($yPos < $mPos && $yPos < $dPos) {
            $order = 'ymd';
        } elseif ($mPos < $dPos) {
            $order = 'mdy';
        }
    }
    return [
        'date_format' => getDateFormatSetting(),
        'time_format' => getTimeFormatSetting(),
        'order'       => $order,
    ];
}
