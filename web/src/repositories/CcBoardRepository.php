<?php

class CcBoardRepository extends BaseRepository
{
    protected static string $table = 'pbx_queues';

    public static function activeQueuesForSupervisorScope(): array
    {
        return static::db()->query(
            "SELECT queue_name, title, members_json, supervisors_json, supervisor_extension FROM pbx_queues WHERE is_active = 1 ORDER BY queue_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Is the user a supervisor of this queue (through the multiple
     * supervisors_json OR the old single supervisor_extension field)? Used for
     * both the access check and the "My queues" filter — the same scope logic
     * as the access control (queue_monitor).
     */
    public static function isSupervisorOf(array $queue, string $userExt): bool
    {
        if ($userExt === '') {
            return false;
        }
        $sups = json_decode($queue['supervisors_json'] ?? '[]', true) ?: [];
        if (!empty($queue['supervisor_extension']) && !in_array($queue['supervisor_extension'], $sups)) {
            $sups[] = $queue['supervisor_extension'];
        }
        return in_array($userExt, array_map('strval', $sups));
    }

    /** Is the extension a supervisor of at least one active queue? */
    public static function supervisesAnyQueue(string $userExt): bool
    {
        if ($userExt === '') {
            return false;
        }
        foreach (static::activeQueuesForSupervisorScope() as $queue) {
            if (static::isSupervisorOf($queue, $userExt)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Queue names visible on supervisor/wallboard endpoints for this user.
     * Returns null when the user has global board/monitor visibility (all active queues),
     * or a list of active queue names the user explicitly supervises.
     *
     * @param array<string, mixed> $user
     * @return list<string>|null
     */
    public static function boardVisibleQueues(array $user, string $userExt): ?array
    {
        if (
            userHasRole('admin')
            || !empty($user['can_view_queue_monitor'])
            || hasModulePermission('cc_board', 'view')
            || hasModulePermission('queue_monitor', 'view')
        ) {
            return null;
        }
        if ($userExt === '') {
            return [];
        }
        $visible = [];
        foreach (static::activeQueuesForSupervisorScope() as $queue) {
            if (static::isSupervisorOf($queue, $userExt)) {
                $visible[] = (string) $queue['queue_name'];
            }
        }
        return $visible;
    }

    /**
     * Queue names whose waiting callers this user may view (global monitor, supervised queues,
     * or queues the extension is assigned to as an agent). Returns null for global access.
     *
     * @param array<string, mixed> $user
     * @return list<string>|null
     */
    public static function liveVisibleQueues(array $user, string $userExt): ?array
    {
        $boardQueues = static::boardVisibleQueues($user, $userExt);
        if ($boardQueues === null) {
            return null;
        }
        if ($userExt === '') {
            return $boardQueues;
        }
        $visible = $boardQueues;
        foreach (static::activeQueuesForSupervisorScope() as $queue) {
            $members = array_map('strval', json_decode((string) ($queue['members_json'] ?? '[]'), true) ?: []);
            if (in_array($userExt, $members, true)) {
                $visible[] = (string) $queue['queue_name'];
            }
        }
        return array_values(array_unique($visible));
    }

    /**
     * Unique extensions assigned to any of the given active queues.
     *
     * @param list<string> $queueNames
     * @return list<string>
     */
    public static function membersOfQueues(array $queueNames): array
    {
        if ($queueNames === []) {
            return [];
        }
        $wanted = array_flip($queueNames);
        $exts = [];
        foreach (static::activeQueuesForSupervisorScope() as $queue) {
            if (!isset($wanted[(string) $queue['queue_name']])) {
                continue;
            }
            foreach (json_decode((string) ($queue['members_json'] ?? '[]'), true) ?: [] as $ext) {
                $extStr = (string) preg_replace('/[^0-9]/', '', (string) $ext);
                if ($extStr !== '') {
                    $exts[$extStr] = true;
                }
            }
        }
        return array_map('strval', array_keys($exts));
    }
}
