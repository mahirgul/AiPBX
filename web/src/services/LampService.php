<?php
require_once dirname(__DIR__) . '/asterisk_helper.php';

/**
 * BLF lamps on desk phones beyond the extensions themselves: do-not-disturb,
 * call forwarding and queue login of each user. A phone watches them like an
 * extension, with the key value DND1001, CF1001 or QUEUE1001
 * (SyncGeneralDialplan writes the hints). The states are Asterisk custom
 * device states (Custom:DND1001 …):
 *
 *   DND   INUSE while do-not-disturb is on
 *   CF    INUSE while unconditional call forwarding is set
 *   QUEUE INUSE while logged in to a queue and not on a break
 *   BREAK INUSE while on a break whose reason blocks direct calls
 *         (cc_pause_reasons.block_direct_calls): the extension's dialplan reads it
 *         and answers busy. No key toggles it (it is not in KINDS).
 *
 * Only changed lamps are sent (pbx_lamp_states keeps what was pushed last).
 * Every change of a break calls refresh() or refreshBreak(); refresh() also
 * puts right any state that went astray.
 */
class LampService
{
    const KINDS = ['DND', 'CF', 'QUEUE'];

    /** Maps a time condition override mode or lamp state into an Asterisk custom device state. */
    public static function tcLampState(string $modeOrState): string
    {
        return match ($modeOrState) {
            'force_closed', 'BUSY' => 'BUSY',
            'force_open', 'RINGING' => 'RINGING',
            default => 'NOT_INUSE',
        };
    }

    /** @return array<string, string> lamp name (e.g. DND1001) => INUSE | NOT_INUSE */
    public static function desired(): array
    {
        $users = getDB()->query(
            "SELECT extension, dnd_enabled, call_forward_number FROM sys_users
             WHERE extension IS NOT NULL AND extension <> '' AND is_active = 1 AND extension_type = 'sip'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $inQueue = self::loggedInToQueues();
        $onBreak = self::blockingBreaks();
        $out = [];
        foreach ($users as $u) {
            $ext = preg_replace('/[^0-9]/', '', (string) $u['extension']);
            if ($ext === '') {
                continue;
            }
            $out["DND{$ext}"] = !empty($u['dnd_enabled']) ? 'INUSE' : 'NOT_INUSE';
            $out["CF{$ext}"] = trim((string) ($u['call_forward_number'] ?? '')) !== '' ? 'INUSE' : 'NOT_INUSE';
            $out["QUEUE{$ext}"] = isset($inQueue[$ext]) ? 'INUSE' : 'NOT_INUSE';
            $out["BREAK{$ext}"] = isset($onBreak[$ext]) ? 'INUSE' : 'NOT_INUSE';
        }
        try {
            $tcs = getDB()->query(
                "SELECT id, override_mode FROM pbx_time_conditions WHERE is_active = 1"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tcs as $tc) {
                $tcId = (int) ($tc['id'] ?? 0);
                if ($tcId <= 0) {
                    continue;
                }
                $out["TC{$tcId}"] = self::tcLampState((string) ($tc['override_mode'] ?? 'auto'));
            }
        } catch (\Throwable $e) {
            // Pre-migration safety: ignore until override_mode column exists.
        }
        return $out;
    }

    /**
     * Extensions that are a member of at least one queue and not paused there,
     * read from `queue show` (dynamic logins live only in Asterisk).
     *
     * @return array<string, true>
     */
    public static function loggedInToQueues(?string $queueShow = null): array
    {
        if ($queueShow === null) {
            $res = AsteriskHelper::execCLI('queue show');
            $queueShow = (string) ($res['output'] ?? '');
        }
        $out = [];
        foreach (preg_split('/\r?\n/', $queueShow) as $line) {
            if (preg_match('#Local/(\d+)@from-internal-pbx(?:-ortak)?/n#', $line, $m) && stripos($line, '(paused') === false) {
                $out[$m[1]] = true;
            }
        }
        return $out;
    }

    /**
     * Extensions on a break (open cc_pause_logs row) whose reason blocks direct calls.
     * $ext limits it to one extension. Before the migration (no column) nobody is blocked.
     *
     * @return array<string, true>
     */
    public static function blockingBreaks(?string $ext = null): array
    {
        $sql = "SELECT DISTINCT p.agent_extension
                FROM cc_pause_logs p
                JOIN cc_pause_reasons r
                  ON r.name COLLATE utf8mb4_unicode_ci = p.pause_reason COLLATE utf8mb4_unicode_ci
                WHERE p.status = 'PAUSED' AND r.block_direct_calls = 1";
        $out = [];
        try {
            if ($ext !== null) {
                $stmt = getDB()->prepare($sql . ' AND p.agent_extension = ?');
                $stmt->execute([$ext]);
            } else {
                $stmt = getDB()->query($sql);
            }
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $e) {
                $out[(string) $e] = true;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * Pushes a single extension's break state now, after its break started or ended.
     */
    public static function refreshBreak(string $extension): void
    {
        if (preg_match('/^[0-9]+$/D', $extension)) {
            $blocked = isset(self::blockingBreaks($extension)[$extension]);
            self::pushStates(['BREAK' . $extension => $blocked ? 'INUSE' : 'NOT_INUSE'], false, false);
        }
    }

    /**
     * Puts every extension's break state right (sync_queue_logs.php, each minute): only the
     * ones that changed are sent, so a missed refresh lasts a minute at most.
     */
    public static function refreshBreaks(): int
    {
        $onBreak = self::blockingBreaks();
        $want = [];
        try {
            $exts = getDB()->query(
                "SELECT extension FROM sys_users
                 WHERE extension IS NOT NULL AND extension <> '' AND is_active = 1 AND extension_type = 'sip'"
            )->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($exts as $ext) {
            $ext = preg_replace('/[^0-9]/', '', (string) $ext);
            if ($ext !== '') {
                $want['BREAK' . $ext] = isset($onBreak[$ext]) ? 'INUSE' : 'NOT_INUSE';
            }
        }
        return $want === [] ? 0 : self::pushStates($want, false, false);
    }

    /**
     * Pushes a single extension's DND lamp state immediately.
     */
    public static function refreshDnd(string $extension, bool $enabled): void
    {
        if (preg_match('/^[0-9]+$/D', $extension)) {
            self::pushStates(['DND' . $extension => $enabled ? 'INUSE' : 'NOT_INUSE'], false, false);
        }
    }

    /**
     * Reconciles every extension's Custom:DND<ext> state (only changed lamps are sent).
     */
    public static function refreshDnds(): int
    {
        $want = [];
        try {
            $rows = getDB()->query(
                "SELECT extension, dnd_enabled FROM sys_users
                 WHERE extension IS NOT NULL AND extension <> '' AND is_active = 1 AND extension_type = 'sip'"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($rows as $row) {
            $ext = preg_replace('/[^0-9]/', '', (string) ($row['extension'] ?? ''));
            if ($ext !== '') {
                $want['DND' . $ext] = !empty($row['dnd_enabled']) ? 'INUSE' : 'NOT_INUSE';
            }
        }
        return $want === [] ? 0 : self::pushStates($want, false, false);
    }

    /**
     * Pushes a single time condition Day/Night override lamp state immediately.
     */
    public static function refreshTimeCondition(int $id, string $state): void
    {
        if ($id > 0) {
            self::pushStates(['TC' . $id => self::tcLampState($state)], false, false);
        }
    }

    /**
     * Pushes the lamps that changed since the last push (all of them with
     * $force, e.g. after an install when Asterisk's own store may be empty).
     *
     * @return int number of lamps sent
     */
    public static function refresh(bool $force = false): int
    {
        return self::pushStates(null, $force, true);
    }

    private static function pushStates(?array $states, bool $force, bool $forgetMissing): int
    {
        try {
            $db = getDB();
            $want = $states ?? self::desired();
            $have = $force ? [] : $db->query('SELECT name, state FROM pbx_lamp_states')->fetchAll(PDO::FETCH_KEY_PAIR);
            $upsert = $db->prepare('INSERT INTO pbx_lamp_states (name, state, updated_at) VALUES (?, ?, NOW())
                                    ON DUPLICATE KEY UPDATE state = VALUES(state), updated_at = NOW()');
            $sent = 0;
            foreach ($want as $name => $state) {
                if (($have[$name] ?? null) === $state) {
                    continue;
                }
                $res = AsteriskHelper::execCLI("devstate change Custom:{$name} {$state}");
                if (!empty($res['success'])) {
                    $upsert->execute([$name, $state]);
                    $sent++;
                }
            }
            // Users that are gone: forget their lamps.
            $gone = $forgetMissing ? array_diff(array_keys($have), array_keys($want)) : [];
            if ($gone) {
                $del = $db->prepare('DELETE FROM pbx_lamp_states WHERE name = ?');
                foreach ($gone as $name) {
                    $del->execute([$name]);
                }
            }
            return $sent;
        } catch (\Throwable $e) {
            // A lamp must never break saving a setting or a feature code.
            error_log('LampService::refresh: ' . $e->getMessage());
            return 0;
        }
    }
}
