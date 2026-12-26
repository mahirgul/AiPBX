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
     *   by_agent: array<string, array{name: string, count: int, seconds: int, reasons: array<string, int>}>,
     *   count: int, seconds: int, active_agents: int
     * }
     */
    public static function summary(string $startDate, string $endDate, bool $canViewAll, string $userExt, string $agentFilter, string $reasonFilter): array
    {
        $from = $startDate . ' 00:00:00';
        // The end day is whole: up to the next midnight, not included.
        $endTs = strtotime($endDate . ' 00:00:00 +1 day');   // not + 86400: a daylight saving day is 23 or 25 hours
        $to = $endTs === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $endTs);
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
        uasort($out['by_reason'], static fn(array $a, array $b): int => $b['seconds'] <=> $a['seconds']);
        uasort($out['by_agent'], static fn(array $a, array $b): int => $b['seconds'] <=> $a['seconds']);
        $out['active_agents'] = count($activeAgents);
        return $out;
    }

    public static function distinctAgents(): array
    {
        return static::db()->query("SELECT DISTINCT agent_extension, agent_name FROM cc_pause_logs WHERE agent_extension != '' ORDER BY agent_extension ASC")->fetchAll();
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
