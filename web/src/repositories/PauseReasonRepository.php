<?php

/**
 * Repository for call-center break / pause reason definitions (cc_pause_reasons).
 */
class PauseReasonRepository extends BaseRepository
{
    protected static string $table = 'cc_pause_reasons';

    /** @var array<string, string> */
    public const BUILTIN_DEFAULTS = [
        'break'    => 'Break',
        'lunch'    => 'Lunch',
        'meeting'  => 'Meeting',
        'training' => 'Training',
    ];

    /**
     * Presentation-only localized label for a pause reason row.
     * Unmodified built-in rows translate via pause_reasons.items.<reason_key>;
     * administrator-defined labels always take priority untouched.
     *
     * @param array<string, mixed> $row
     */
    public static function displayName(array $row): string
    {
        $raw = (string) ($row['name'] ?? '');
        $key = trim((string) ($row['reason_key'] ?? ''));
        $isCustom = !empty($row['name_is_custom']);
        if (!$isCustom && $key !== '' && isset(self::BUILTIN_DEFAULTS[$key])) {
            return (string) t('pause_reasons.items.' . $key, $raw !== '' ? $raw : self::BUILTIN_DEFAULTS[$key]);
        }
        return $raw;
    }

    /**
     * Enriches a row with `display_name` while preserving raw `name`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function localizeRow(array $row): array
    {
        $row['display_name'] = self::displayName($row);
        return $row;
    }

    /**
     * Resolves a localized display label for a raw pause_reason value (from logs,
     * filters, or active break status) without changing the underlying raw identifier.
     *
     * @param array<string, array<string, mixed>>|null $metaMap
     */
    public static function displayNameForRaw(string $rawName, ?array $metaMap = null): string
    {
        if ($rawName === '') {
            return '';
        }
        try {
            $map = $metaMap ?? static::mapByName();
        } catch (\Throwable $e) {
            return $rawName;
        }
        if (isset($map[$rawName])) {
            return self::displayName($map[$rawName]);
        }
        return $rawName;
    }

    /**
     * Builds both legacy (`reasons`, `reason_icons`) and localized (`reason_options`)
     * break reason payloads for Web and mobile APIs.
     *
     * @return array{
     *   reasons: list<string>,
     *   reason_icons: array<string, string>,
     *   reason_options: list<array{value: string, reason_key: ?string, label: string, icon: string}>
     * }
     */
    public static function activeReasonPayload(string $fallbackRawSetting = ''): array
    {
        $reasons = [];
        $reasonIcons = [];
        $reasonOptions = [];
        try {
            foreach (static::activeOrdered() as $br) {
                $rawName = trim((string) ($br['name'] ?? ''));
                if ($rawName === '') {
                    continue;
                }
                $icon = !empty($br['icon']) ? (string) $br['icon'] : '☕';
                $label = (string) ($br['display_name'] ?? self::displayName($br));
                $rawKey = trim((string) ($br['reason_key'] ?? ''));
                $reasons[] = $rawName;
                $reasonIcons[$rawName] = $icon;
                $reasonOptions[] = [
                    'value' => $rawName,
                    'reason_key' => $rawKey !== '' ? $rawKey : null,
                    'label' => $label !== '' ? $label : $rawName,
                    'icon' => $icon,
                ];
            }
        } catch (\Throwable $e) {
            $reasons = [];
            $reasonIcons = [];
            $reasonOptions = [];
        }

        if ($reasons === []) {
            $raw = $fallbackRawSetting !== '' ? $fallbackRawSetting : (string) t('api_cc.default_break_reasons');
            foreach (array_values(array_filter(array_map('trim', explode(',', $raw)))) as $item) {
                $reasons[] = $item;
                $reasonOptions[] = [
                    'value' => $item,
                    'reason_key' => null,
                    'label' => $item,
                    'icon' => '⏸️',
                ];
            }
        }

        return [
            'reasons' => $reasons,
            'reason_icons' => $reasonIcons,
            'reason_options' => $reasonOptions,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function allOrdered(): array
    {
        $rows = static::db()
            ->query('SELECT * FROM cc_pause_reasons ORDER BY sort_order ASC, id ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'localizeRow'], $rows);
    }

    /** @return list<array<string, mixed>> */
    public static function activeOrdered(): array
    {
        $rows = static::db()
            ->query('SELECT * FROM cc_pause_reasons WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'localizeRow'], $rows);
    }

    /** @return array<string, array<string, mixed>> */
    public static function mapByName(): array
    {
        $map = [];
        foreach (static::allOrdered() as $r) {
            $map[(string) $r['name']] = $r;
        }
        return $map;
    }

    /**
     * Normalizes a pause reason name identically to QueueHelper::sanitizePauseReason()
     * so cc_pause_reasons.name always matches cc_pause_logs.pause_reason in SQL joins.
     */
    public static function sanitizeName(string $name): string
    {
        return trim(mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\;]/', '', $name)), 0, 64));
    }

    public static function saveReason(
        int $id,
        string $code,
        string $name,
        string $icon,
        ?int $maxMinutes,
        int $sortOrder,
        int $isActive,
        int $warnOnExceed = 1,
        int $autoUnpause = 0,
        int $blockDirectCalls = 0
    ): int {
        $code = trim($code);
        $name = self::sanitizeName($name);
        $icon = trim($icon);
        if ($icon === '') {
            $icon = '☕';
        }
        if ($code === '' || $name === '') {
            throw new RuntimeException(t('common.error') . ': Code and name are required.');
        }
        $db = static::db();
        if ($id > 0) {
            $curStmt = $db->prepare('SELECT name, name_is_custom FROM cc_pause_reasons WHERE id = ? LIMIT 1');
            $curStmt->execute([$id]);
            $existing = $curStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $nameIsCustom = (!empty($existing['name_is_custom']) || $name !== (string) ($existing['name'] ?? '')) ? 1 : 0;
            $stmt = $db->prepare('UPDATE cc_pause_reasons SET code = ?, name = ?, name_is_custom = ?, icon = ?, max_minutes = ?, warn_on_exceed = ?, auto_unpause = ?, block_direct_calls = ?, sort_order = ?, is_active = ? WHERE id = ?');
            $stmt->execute([$code, $name, $nameIsCustom, $icon, $maxMinutes, $warnOnExceed, $autoUnpause, $blockDirectCalls ? 1 : 0, $sortOrder, $isActive, $id]);
            return $id;
        }
        $stmt = $db->prepare('INSERT INTO cc_pause_reasons (code, reason_key, name, name_is_custom, icon, max_minutes, warn_on_exceed, auto_unpause, block_direct_calls, sort_order, is_active) VALUES (?, NULL, ?, 1, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$code, $name, $icon, $maxMinutes, $warnOnExceed, $autoUnpause, $blockDirectCalls ? 1 : 0, $sortOrder, $isActive]);
        return (int) $db->lastInsertId();
    }

    public static function findLabelById(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $stmt = static::db()->prepare('SELECT code, name FROM cc_pause_reasons WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return '#' . $id;
        }
        $code = trim((string) ($row['code'] ?? ''));
        $name = trim((string) ($row['name'] ?? ''));
        return $code !== '' ? "{$name} ({$code})" : ($name !== '' ? $name : '#' . $id);
    }

    public static function toggleActive(int $id): void
    {
        $stmt = static::db()->prepare('UPDATE cc_pause_reasons SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?');
        $stmt->execute([$id]);
    }

    public static function deleteById(int $id): void
    {
        $stmt = static::db()->prepare('DELETE FROM cc_pause_reasons WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * Returns extensions whose active pause exceeded max_minutes for an active
     * auto_unpause=1 pause reason. Side effects (Asterisk unpause, snapshot
     * invalidation, live signal) are performed in PauseReasonService.
     *
     * @return list<string>
     */
    public static function findExpiredAutoUnpauseExtensions(): array
    {
        $sql = "SELECT DISTINCT p.agent_extension
                FROM cc_pause_logs p
                JOIN cc_pause_reasons r
                  ON r.name COLLATE utf8mb4_unicode_ci = p.pause_reason COLLATE utf8mb4_unicode_ci
                WHERE p.status = 'PAUSED'
                  AND r.is_active = 1
                  AND r.auto_unpause = 1
                  AND r.max_minutes IS NOT NULL
                  AND r.max_minutes > 0
                  AND TIMESTAMPDIFF(MINUTE, p.start_time, NOW()) >= r.max_minutes";
        $rows = static::db()->query($sql)->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_map('strval', $rows ?: []));
    }
}
