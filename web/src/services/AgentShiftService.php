<?php

declare(strict_types=1);

/**
 * Working time of queue agents (cc_agent_shifts): a shift starts when the agent signs in to the
 * web interface and ends when they sign out. A session that ran out (the browser was closed,
 * 60 minutes without activity, see _isSessionActivityFresh()) ends the shift at the agent's last
 * activity (sys_users.last_seen_at). Signing in again while a shift is open (a second tab or
 * device) goes on with it.
 *
 * Only for agents: users assigned to an active queue (static or dynamic) or with the cc_agent
 * role. The pause report sets the breaks against this time.
 */
final class AgentShiftService
{
    /** As _isSessionActivityFresh() in config.php: a session without activity ends after this. */
    public const IDLE_LIMIT = 3600;

    /** Is this extension a call center agent? */
    public static function isAgent(PDO $db, string $ext, string $role = ''): bool
    {
        if (!preg_match('/^[0-9]{1,20}$/D', $ext)) {
            return false;
        }
        if ($role === 'cc_agent') {
            return true;
        }
        foreach ($db->query('SELECT members_json, static_members_json FROM pbx_queues WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC) as $q) {
            foreach (['members_json', 'static_members_json'] as $col) {
                $members = json_decode((string) ($q[$col] ?? '[]'), true);
                if (is_array($members) && in_array($ext, array_map('strval', $members), true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The user signed in: start a shift, or go on with the open one. One that was left open by a
     * session that ran out is ended first, at the last activity.
     *
     * @param array<string, mixed> $user sys_users row (id, extension, full_name, role)
     */
    public static function start(PDO $db, array $user): void
    {
        $uid = (int) ($user['id'] ?? 0);
        $ext = (string) ($user['extension'] ?? '');
        if ($uid <= 0 || !self::isAgent($db, $ext, (string) ($user['role'] ?? ''))) {
            return;
        }
        try {
            self::closeIdle($db, $ext);
            // Activity now: until the first page touches it, last_seen_at may still be the day before,
            // and closeIdle() would end the new shift at once.
            $db->prepare('UPDATE sys_users SET last_seen_at = NOW() WHERE id = ?')->execute([$uid]);
            $open = $db->prepare("SELECT id FROM cc_agent_shifts WHERE agent_extension = ? AND status = 'OPEN' LIMIT 1");
            $open->execute([$ext]);
            if ($open->fetchColumn() !== false) {
                return;
            }
            $name = trim((string) ($user['full_name'] ?? '')) ?: (string) ($user['username'] ?? '');
            $db->prepare("INSERT INTO cc_agent_shifts (user_id, agent_extension, agent_name, start_time, status) VALUES (?, ?, ?, NOW(), 'OPEN')")
                ->execute([$uid, $ext, mb_substr($name, 0, 100)]);
        } catch (\PDOException $e) {
            // Mid-upgrade before cc_agent_shifts migration: never block portal sign-in.
        }
    }

    /** The user signed out: end their open shift now. */
    public static function end(PDO $db, string $ext): void
    {
        if ($ext === '') {
            return;
        }
        try {
            $db->prepare("UPDATE cc_agent_shifts SET end_time = NOW(), end_reason = 'logout', status = 'CLOSED'
                          WHERE agent_extension = ? AND status = 'OPEN'")
                ->execute([$ext]);
        } catch (\PDOException $e) {
            // Mid-upgrade before cc_agent_shifts migration: never abort logout queue/pause cleanup.
        }
    }

    /**
     * End the shifts whose session ran out (no activity for IDLE_LIMIT), at the last activity:
     * every minute from sync_queue_logs.php, and before a new shift. $ext limits it to one agent.
     *
     * @return int shifts ended
     */
    public static function closeIdle(PDO $db, ?string $ext = null): int
    {
        $sql = "UPDATE cc_agent_shifts s
                LEFT JOIN sys_users u ON u.id = s.user_id
                SET s.end_time = GREATEST(s.start_time, COALESCE(u.last_seen_at, s.start_time)),
                    s.end_reason = 'idle', s.status = 'CLOSED'
                WHERE s.status = 'OPEN'
                  AND COALESCE(u.last_seen_at, s.start_time) < NOW() - INTERVAL " . self::IDLE_LIMIT . " SECOND";
        $params = [];
        if ($ext !== null) {
            $sql .= ' AND s.agent_extension = ?';
            $params[] = $ext;
        }
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (\PDOException $e) {
            return 0;
        }
    }
}
