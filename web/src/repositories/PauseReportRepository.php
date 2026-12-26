<?php

require_once __DIR__ . '/../helpers.php';

/**
 * Database access for the Pause reports (call center).
 * Tables: cc_pause_logs.
 * Used by PauseReportController.
 */
class PauseReportRepository extends BaseRepository
{
    protected static string $table = 'cc_pause_logs';

    public static function search(string $startDate, string $endDate, bool $canViewAll, string $userExt, string $agentFilter, string $reasonFilter, int $limit = 500): array
    {
        $sql = "SELECT p.*, TIMESTAMPDIFF(SECOND, p.start_time, IFNULL(p.end_time, NOW())) AS duration_sec
                FROM cc_pause_logs p WHERE p.start_time >= ? AND p.start_time <= ?";
        $params = [$startDate . ' 00:00:00', $endDate . ' 23:59:59'];

        if (!$canViewAll) {
            if (trim($userExt) === '') {
                $sql .= " AND 1=0";
            } else {
                $sql .= " AND p.agent_extension = ?";
                $params[] = $userExt;
            }
        } elseif (!empty($agentFilter)) {
            $sql .= " AND (p.agent_extension = ? OR p.agent_name LIKE ?)";
            $params[] = $agentFilter;
            $params[] = '%' . addcslashes($agentFilter, '%_\\') . '%';
        }

        if (!empty($reasonFilter)) {
            $sql .= " AND p.pause_reason = ?";
            $params[] = $reasonFilter;
        }

        $sql .= " ORDER BY p.start_time DESC LIMIT " . max(1, $limit);
        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Time on each break reason per agent in the period, for the summary: every break that
     * overlaps the period counts, with only its part inside the period (a break across
     * midnight is split between the two days; one still going on counts until now). Not
     * limited like search(), so the totals are right for any number of agents.
     *
     * @return array{
     *   rows: list<array{ext: string, name: string, reason: string, count: int, seconds: int, active: int}>,
     *   by_reason: array<string, array{count: int, seconds: int}>,
     *   by_agent: array<string, array{name: string, count: int, seconds: int, reasons: array<string, int>, shift_seconds: int, shifts: int}>,
     *   count: int, seconds: int, active_agents: int, shift_seconds: int
     * }
     */
    public static function summary(string $startDate, string $endDate, bool $canViewAll, string $userExt, string $agentFilter, string $reasonFilter): array
    {
        // The end day is whole: up to the next midnight, not included.
        [$from, $to] = self::bounds($startDate, $endDate);
        $sql = "SELECT p.agent_extension, MAX(p.agent_name) AS agent_name, p.pause_reason, COUNT(*) AS n,
                       COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, GREATEST(p.start_time, ?), LEAST(IFNULL(p.end_time, NOW()), ?)))), 0) AS secs,
                       SUM(CASE WHEN p.status = 'PAUSED' THEN 1 ELSE 0 END) AS active
                FROM cc_pause_logs p
                WHERE p.start_time < ? AND (p.end_time IS NULL OR p.end_time > ?) AND p.agent_extension != ''";
        $params = [$from, $to, $to, $from];
        if (!$canViewAll) {
            if (trim($userExt) === '') {
                $sql .= " AND 1=0";
            } else {
                $sql .= " AND p.agent_extension = ?";
                $params[] = $userExt;
            }
        } elseif ($agentFilter !== '') {
            $sql .= " AND (p.agent_extension = ? OR p.agent_name LIKE ?)";
            $params[] = $agentFilter;
            $params[] = '%' . addcslashes($agentFilter, '%_\\') . '%';
        }
        if ($reasonFilter !== '') {
            $sql .= " AND p.pause_reason = ?";
            $params[] = $reasonFilter;
        }
        $sql .= " GROUP BY p.agent_extension, p.pause_reason";
        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);

        $out = ['rows' => [], 'by_reason' => [], 'by_agent' => [], 'count' => 0, 'seconds' => 0, 'active_agents' => 0];
        $activeAgents = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row = [
                'ext' => (string) $r['agent_extension'],
                'name' => (string) ($r['agent_name'] ?? ''),
                'reason' => (string) $r['pause_reason'],
                'count' => (int) $r['n'],
                'seconds' => (int) $r['secs'],
                'active' => (int) $r['active'],
            ];
            $out['rows'][] = $row;
            $reason = $row['reason'];
            $out['by_reason'][$reason]['count'] = ($out['by_reason'][$reason]['count'] ?? 0) + $row['count'];
            $out['by_reason'][$reason]['seconds'] = ($out['by_reason'][$reason]['seconds'] ?? 0) + $row['seconds'];
            $agent = &$out['by_agent'][$row['ext']];
            $agent['name'] = ($agent['name'] ?? '') !== '' ? $agent['name'] : $row['name'];
            $agent['count'] = ($agent['count'] ?? 0) + $row['count'];
            $agent['seconds'] = ($agent['seconds'] ?? 0) + $row['seconds'];
            $agent['reasons'][$reason] = ($agent['reasons'][$reason] ?? 0) + $row['seconds'];
            unset($agent);
            $out['count'] += $row['count'];
            $out['seconds'] += $row['seconds'];
            if ($row['active'] > 0) {
                $activeAgents[$row['ext']] = true;
            }
        }
        // Working time (cc_agent_shifts), clipped the same way: agents who worked without a break are listed too.
        $out['shift_seconds'] = 0;
        foreach (self::shiftTotals($from, $to, $canViewAll, $userExt, $agentFilter) as $ext => $sh) {
            $agent = &$out['by_agent'][$ext];
            $agent['name'] = ($agent['name'] ?? '') !== '' ? $agent['name'] : $sh['name'];
            $agent['count'] ??= 0;
            $agent['seconds'] ??= 0;
            $agent['reasons'] ??= [];
            $agent['shift_seconds'] = $sh['seconds'];
            $agent['shifts'] = $sh['count'];
            unset($agent);
            $out['shift_seconds'] += $sh['seconds'];
        }
        $out['by_agent'] = array_map(static fn(array $a): array => $a + ['shift_seconds' => 0, 'shifts' => 0], $out['by_agent']);
        uasort($out['by_reason'], static fn(array $a, array $b): int => $b['seconds'] <=> $a['seconds']);
        uasort($out['by_agent'], static fn(array $a, array $b): int => [$b['shift_seconds'], $b['seconds']] <=> [$a['shift_seconds'], $a['seconds']]);
        $out['active_agents'] = count($activeAgents);
        return $out;
    }

    /**
     * Working time per agent between $from (included) and $to (excluded), each shift clipped to
     * it (one still open counts until now). Empty before the cc_agent_shifts migration.
     *
     * @return array<string, array{name: string, count: int, seconds: int}>
     */
    private static function shiftTotals(string $from, string $to, bool $canViewAll, string $userExt, string $agentFilter): array
    {
        [$where, $params] = self::shiftWhere($from, $to, $canViewAll, $userExt, $agentFilter);
        $sql = "SELECT s.agent_extension, MAX(s.agent_name) AS agent_name, COUNT(*) AS n,
                       COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, GREATEST(s.start_time, ?), LEAST(IFNULL(s.end_time, NOW()), ?)))), 0) AS secs
                FROM cc_agent_shifts s WHERE {$where} GROUP BY s.agent_extension";
        $out = [];
        try {
            $stmt = static::db()->prepare($sql);
            $stmt->execute(array_merge([$from, $to], $params));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['agent_extension']] = ['name' => (string) ($r['agent_name'] ?? ''), 'count' => (int) $r['n'], 'seconds' => (int) $r['secs']];
            }
        } catch (\PDOException $e) {
            return [];
        }
        return $out;
    }

    /**
     * The shifts of the period, newest first (at most $limit), for the list under the summary.
     *
     * @return list<array<string, mixed>>
     */
    public static function shifts(string $startDate, string $endDate, bool $canViewAll, string $userExt, string $agentFilter, int $limit = 500): array
    {
        [$from, $to] = self::bounds($startDate, $endDate);
        [$where, $params] = self::shiftWhere($from, $to, $canViewAll, $userExt, $agentFilter);
        try {
            $stmt = static::db()->prepare("SELECT s.*, TIMESTAMPDIFF(SECOND, s.start_time, IFNULL(s.end_time, NOW())) AS duration_sec
                FROM cc_agent_shifts s WHERE {$where} ORDER BY s.start_time DESC LIMIT " . max(1, $limit));
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
    }

    /** @return array{0: string, 1: list<string>} */
    private static function shiftWhere(string $from, string $to, bool $canViewAll, string $userExt, string $agentFilter): array
    {
        $where = 's.start_time < ? AND (s.end_time IS NULL OR s.end_time > ?)';
        $params = [$to, $from];
        if (!$canViewAll) {
            if (trim($userExt) === '') {
                $where .= ' AND 1=0';
            } else {
                $where .= ' AND s.agent_extension = ?';
                $params[] = $userExt;
            }
        } elseif ($agentFilter !== '') {
            $where .= ' AND (s.agent_extension = ? OR s.agent_name LIKE ?)';
            $params[] = $agentFilter;
            $params[] = '%' . addcslashes($agentFilter, '%_\\') . '%';
        }
        return [$where, $params];
    }

    /**
     * The period as [first second, next midnight after the end day (excluded)].
     *
     * @return array{0: string, 1: string}
     */
    public static function bounds(string $startDate, string $endDate): array
    {
        $endTs = strtotime($endDate . ' 00:00:00 +1 day');   // not + 86400: a daylight saving day is 23 or 25 hours
        return [$startDate . ' 00:00:00', $endTs === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $endTs)];
    }

    /**
     * The period chosen on the report: today, yesterday, the last 7/30/90 days, or custom dates
     * (at most a year). Odd values fall back to today.
     *
     * @return array{0: string, 1: string, 2: string} start date, end date, range
     */
    public static function period(string $range, string $startDate, string $endDate): array
    {
        $today = date('Y-m-d');
        $back = static fn(int $days): string => date('Y-m-d', (int) strtotime("{$today} -{$days} days"));
        switch ($range) {
            case 'yesterday':
                return [$back(1), $back(1), $range];
            case 'week':
                return [$back(6), $today, $range];
            case 'month':
                return [$back(29), $today, $range];
            case 'quarter':
                return [$back(89), $today, $range];
            case 'custom':
                $ok = static fn(string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1 && strtotime($d) !== false;
                if ($ok($startDate) && $ok($endDate) && $endDate >= $startDate) {
                    $yearBack = date('Y-m-d', (int) strtotime("{$endDate} -365 days"));
                    return [max($startDate, $yearBack), $endDate, $range];
                }
                return [$today, $today, 'today'];
            default:
                return [$today, $today, 'today'];
        }
    }

    /**
     * @return list<array{agent_extension: string, agent_name: string}>
     */
    public static function distinctAgents(): array
    {
        $byExt = [];
        $rows = static::db()->query(
            "SELECT agent_extension, COALESCE(MAX(NULLIF(agent_name, '')), '') AS agent_name
             FROM cc_pause_logs
             WHERE agent_extension != ''
             GROUP BY agent_extension"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $ext = (string) $row['agent_extension'];
            $byExt[$ext] = (string) ($row['agent_name'] ?? '');
        }
        try {
            $shiftRows = static::db()->query(
                "SELECT agent_extension, COALESCE(MAX(NULLIF(agent_name, '')), '') AS agent_name
                 FROM cc_agent_shifts
                 WHERE agent_extension != ''
                 GROUP BY agent_extension"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($shiftRows as $row) {
                $ext = (string) $row['agent_extension'];
                $name = (string) ($row['agent_name'] ?? '');
                if (!isset($byExt[$ext]) || ($byExt[$ext] === '' && $name !== '')) {
                    $byExt[$ext] = $name;
                }
            }
        } catch (\PDOException $e) {
            // Mid-upgrade before cc_agent_shifts migration.
        }
        ksort($byExt, SORT_STRING);
        $out = [];
        foreach ($byExt as $ext => $name) {
            $out[] = ['agent_extension' => (string) $ext, 'agent_name' => $name];
        }
        return $out;
    }

    public static function distinctReasons(): array
    {
        return static::db()->query("SELECT DISTINCT pause_reason FROM cc_pause_logs WHERE pause_reason != ''")->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Turns seconds into readable text like "1h 20min 5s" / "20min 5s" (units from the language files).
     */
    public static function formatSeconds(int $sec): string
    {
        return formatDuration($sec);
    }
}
