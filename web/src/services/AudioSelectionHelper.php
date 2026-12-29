<?php

declare(strict_types=1);

require_once __DIR__ . '/../db_helper.php';
require_once __DIR__ . '/../file_helper.php';

/**
 * Shared backend helper for announcement audio selection (single or multi-select).
 *
 * Centralizes parsing (array, JSON array, or legacy comma-separated string),
 * validation against `pbx_announcements`, JSON encoding, and dialplan path
 * sanitization so queues, dialplan builders, and reference guards share one rule.
 */
final class AudioSelectionHelper
{
    public const DEFAULT_MAX_ITEMS = 10;

    /**
     * Decodes an array, JSON array string, or legacy comma-separated string into
     * a deduplicated, order-preserving list of trimmed non-empty strings.
     *
     * @return list<string>
     */
    public static function decodeList(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === false) {
            return [];
        }

        $items = [];
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $items = $decoded;
                }
            } else {
                $items = explode(',', $trimmed);
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_string($entry) || is_int($entry)) {
                    $str = trim((string) $entry);
                    if ($str === '') {
                        continue;
                    }
                    if (str_starts_with($str, '[')) {
                        $decoded = json_decode($str, true);
                        if (is_array($decoded)) {
                            foreach ($decoded as $sub) {
                                $items[] = $sub;
                            }
                            continue;
                        }
                    }
                    foreach (explode(',', $str) as $part) {
                        $items[] = $part;
                    }
                }
            }
        } else {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_int($item)) {
                continue;
            }
            $clean = trim((string) $item);
            if ($clean !== '' && !in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }
        return $out;
    }

    /**
     * Fetches the set of registered announcement `audio_file` paths from `pbx_announcements`.
     *
     * @return array<string, true>
     */
    public static function existingAudioFiles(bool $activeOnly = false): array
    {
        $sql = $activeOnly
            ? 'SELECT audio_file FROM pbx_announcements WHERE is_active = 1'
            : 'SELECT audio_file FROM pbx_announcements';
        $rows = DBHelper::fetchAll($sql);
        $map = [];
        foreach ($rows as $row) {
            $file = trim((string) ($row['audio_file'] ?? ''));
            if ($file !== '') {
                $map[$file] = true;
            }
        }
        return $map;
    }

    /**
     * Validates a single announcement path against `pbx_announcements`.
     * Returns the validated `audio_file` string, or `''` if empty or unknown.
     */
    public static function validateSingle(mixed $raw, bool $activeOnly = false): string
    {
        if (!is_string($raw) && !is_int($raw)) {
            return '';
        }
        $val = trim((string) $raw);
        if ($val === '') {
            return '';
        }
        $sql = $activeOnly
            ? 'SELECT 1 FROM pbx_announcements WHERE audio_file = ? AND is_active = 1 LIMIT 1'
            : 'SELECT 1 FROM pbx_announcements WHERE audio_file = ? LIMIT 1';
        return DBHelper::fetchColumn($sql, [$val]) ? $val : '';
    }

    /**
     * Validates a single or multi-select list of announcement paths against `pbx_announcements`,
     * preserving selection order, deduplicating, and capping at `$max` items.
     *
     * @return list<string>
     */
    public static function validateMultiple(mixed $raw, int $max = self::DEFAULT_MAX_ITEMS, bool $activeOnly = false): array
    {
        $candidates = self::decodeList($raw);
        if ($candidates === [] || $max <= 0) {
            return [];
        }
        $allowed = self::existingAudioFiles($activeOnly);
        $valid = [];
        foreach ($candidates as $file) {
            if (isset($allowed[$file])) {
                $valid[] = $file;
                if (count($valid) >= $max) {
                    break;
                }
            }
        }
        return $valid;
    }

    /**
     * Encodes a validated announcement list as JSON for DB storage (`null` when empty).
     *
     * @param list<string> $files
     */
    public static function encodeList(array $files): ?string
    {
        $clean = [];
        foreach ($files as $file) {
            $str = trim((string) $file);
            if ($str !== '' && !in_array($str, $clean, true)) {
                $clean[] = $str;
            }
        }
        if ($clean === []) {
            return null;
        }
        $json = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : null;
    }

    /**
     * Decodes a stored announcement list and sanitizes every entry for Asterisk dialplan use.
     *
     * @return list<string>
     */
    public static function sanitizeForDialplan(mixed $raw): array
    {
        $out = [];
        foreach (self::decodeList($raw) as $item) {
            $safe = FileHelper::sanitizeAudioPath($item);
            if ($safe !== '' && !in_array($safe, $out, true)) {
                $out[] = $safe;
            }
        }
        return $out;
    }

    /**
     * Checks whether `$audioFile` is contained in a stored JSON or comma-separated list.
     */
    public static function containsFile(mixed $rawList, string $audioFile): bool
    {
        $needle = trim($audioFile);
        if ($needle === '') {
            return false;
        }
        return in_array($needle, self::decodeList($rawList), true);
    }
}
