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
