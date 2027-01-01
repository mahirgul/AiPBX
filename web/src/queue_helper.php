<?php
/**
 * Flexible Key-Value Queue Details Helper Module
 * Interacts with MariaDB `queues_details` table (`id`, `keyword`, `data`, `flags`)
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/asterisk_helper.php';

class QueueHelper {

    /**
     * Get raw details array for a queue name
     */
    public static function getDetails($q_name) {
        $db = getDB();
        $stmt = $db->prepare("SELECT keyword, data, flags FROM queues_details WHERE id = ? ORDER BY flags ASC, keyword ASC");
        $stmt->execute([$q_name]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Get details as associative map ['keyword' => 'data']
     */
    public static function getDetailsMap($q_name) {
        $rows = self::getDetails($q_name);
        $map = [];
        foreach ($rows as $r) {
            $map[$r['keyword']] = $r['data'];
        }
        return $map;
    }

    /**
     * Bulk upsert multiple queue details
     */
    public static function setDetails($q_name, array $pairs, $flags = 0) {
        $db = getDB();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare("INSERT INTO queues_details (id, keyword, data, flags) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), flags = VALUES(flags)");
            foreach ($pairs as $key => $val) {
                if ($val === null) continue;
                $stmt->execute([$q_name, (string)$key, (string)$val, (int)$flags]);
            }
            if ($startedTx) {
                $db->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($startedTx) {
                try {
                    $db->rollBack();
                } catch (\Throwable $_) {
                }
            }
            throw $e;
        }
    }

    /**
     * Delete all details for a queue
     */
    public static function deleteDetails($q_name) {
        $db = getDB();
        $stmt = $db->prepare("DELETE FROM queues_details WHERE id = ?");
        return $stmt->execute([$q_name]);
    }

    /**
     * Populate standard queue parameters into `queues_details`
     */
    public static function syncQueueToDetails(array $q) {
        $q_name = trim($q['queue_name'] ?? '');
        if (empty($q_name)) return false;

        $strategy = !empty($q['strategy']) ? $q['strategy'] : 'rrmemory';
        $timeout = intval($q['timeout'] ?? 15) ?: 15;
        $retry = intval($q['retry'] ?? 5) ?: 5;
        // 0 is valid for wrapuptime (no post-call delay) and announce_frequency (disable queue prompts).
        $wrapuptime = max(0, intval($q['wrapuptime'] ?? 10));
        $announce_frequency = max(0, intval($q['announce_frequency'] ?? 30));
        $announce_holdtime = !empty($q['announce_holdtime']) ? $q['announce_holdtime'] : 'yes';
        $announce_position = ($q['announce_position'] ?? 'yes') === 'no' ? 'no' : 'yes';
        $periodic_frequency = max(0, intval($q['periodic_frequency'] ?? 45));
        require_once __DIR__ . '/file_helper.php';
        $periodic_file = implode(',', array_filter(array_map(
            static fn(string $f): string => FileHelper::sanitizeAudioPath(trim($f)),
            explode(',', (string) ($q['periodic_announce'] ?? ''))
        )));
        $ringinuse = ($q['ringinuse'] ?? 'no') === 'yes' ? 'yes' : 'no';
        $joinempty = ($q['joinempty'] ?? 'yes') === 'no' ? 'no' : 'yes';
        $leavewhenempty = ($q['leavewhenempty'] ?? 'no') === 'yes' ? 'yes' : 'no';
        $maxlen = intval($q['maxlen'] ?? 0);

        // The per-queue monitor-type directive is missing here on purpose:
        // Asterisk 22 accepts it only in the queues.conf [general] section (see
        // the global "monitor-type = MixMonitor" line in SyncQueues.php);
        // written in a per-queue section it gives an "Unknown keyword" warning.
        $defaults = [
            'context' => !empty($q['callback_enabled']) ? 'aipbx-callback-' . (int) $q['id'] : '',
            'strategy' => $strategy,
            'timeout' => (string)$timeout,
            'retry' => (string)$retry,
            'wrapuptime' => (string)$wrapuptime,
            'autofill' => 'yes',
            'ringinuse' => $ringinuse,
            'announce-frequency' => (string)$announce_frequency,
            'announce-holdtime' => $announce_holdtime,
            'announce-position' => $announce_position,
            'periodic-announce-frequency' => (string)$periodic_frequency,
            // Built-in periodic hold prompt (shipped in asterisk-core-sounds-tr
            // and Asterisk's core packs). Previously defaulted to
            // queue-youarenext,queue-thankyou as an old workaround, which told
            // every waiting caller they were next in line regardless of position.
            'periodic-announce' => $periodic_file !== '' ? $periodic_file : 'queue-periodic-announce',
            'random-periodic-announce' => !empty($q['periodic_random']) ? 'yes' : 'no',
            'joinempty' => $joinempty,
            'leavewhenempty' => $leavewhenempty,
            'maxlen' => (string)$maxlen,
            'setinterfacevar' => 'yes',
            'setqueueentryvar' => 'yes',
            'setqueuevar' => 'yes'
        ];

        // Agent announcements moved out of queues.conf into the member Dial U()
        // gosub (_AIPBX_AGENT_ANNOUNCE); drop any legacy row so setDetails()
        // (upsert-only) cannot leave a stale announce= directive behind.
        getDB()->prepare("DELETE FROM queues_details WHERE id = ? AND keyword = 'announce'")->execute([$q_name]);

        return self::setDetails($q_name, $defaults);
    }

    /**
     * Checks whether an extension is assigned to a queue in the DB ($members_json).
     * Independent of the live Asterisk membership — the question is "may this
     * person work in this queue".
     */
    public static function isAssignedMember($ext, $queue_name) {
        $db = getDB();
        $stmt = $db->prepare("SELECT members_json FROM pbx_queues WHERE queue_name = ? AND is_active = 1");
        $stmt->execute([$queue_name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        $members = json_decode($row['members_json'] ?? '[]', true) ?: [];
        return in_array((string)$ext, array_map('strval', $members), true);
    }

    /**
     * Static agent: written to queues_pbx.conf as a "member =>" line, is in
     * the queue as soon as Asterisk starts and CANNOT be removed from the
     * queue by CLI/panel/feature code — it can only pause. A dynamic agent
     * logs in and out of the queue itself.
     * static_members_json is always a subset of members_json (see QueueService).
     */
    public static function staticMembersOf(array $q_row) {
        $members = array_map('strval', json_decode($q_row['members_json'] ?? '[]', true) ?: []);
        $static = array_map('strval', json_decode($q_row['static_members_json'] ?? '[]', true) ?: []);
        return array_values(array_intersect($static, $members));
    }

    /** Skill level of a member in a queue (0 = rung first; a higher level only when the lower ones are busy or away). */
    public static function memberLevel($ext, $queue_name): int {
        $stmt = getDB()->prepare("SELECT member_levels_json FROM pbx_queues WHERE queue_name = ?");
        $stmt->execute([$queue_name]);
        $levels = json_decode((string) $stmt->fetchColumn(), true);
        return is_array($levels) ? max(0, min(9, (int) ($levels[(string) $ext] ?? 0))) : 0;
    }

    public static function isStaticMember($ext, $queue_name) {
        $db = getDB();
        $stmt = $db->prepare("SELECT members_json, static_members_json FROM pbx_queues WHERE queue_name = ? AND is_active = 1");
        $stmt->execute([$queue_name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        return in_array((string)$ext, self::staticMembersOf($row), true);
    }

    /**
     * Names of the active queues the extension is a static agent of.
     */
    public static function staticQueuesOf($ext) {
        $db = getDB();
        $result = [];
        foreach ($db->query("SELECT queue_name, members_json, static_members_json FROM pbx_queues WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (in_array((string)$ext, self::staticMembersOf($row), true)) {
                $result[] = $row['queue_name'];
            }
        }
        return $result;
    }

    /** Queue login lamp of desk phones (QUEUE<ext>, see LampService). */
    private static function refreshLamps(): void
    {
        require_once __DIR__ . '/services/LampService.php';
        LampService::refresh();
    }

    /**
     * Adds/removes an extension to/from a queue live (asterisk -rx "queue
     * add/remove member ..."). Both the "Join/Leave queue" button in the web
     * panel (api/cc_actions/queues.php) and the phone feature codes (*81/*80,
     * see feature_code_action.php) use this single place.
     */
    public static function setMembership($ext, $queue_name, $join) {
        $ext = preg_replace('/[^0-9]/', '', (string)$ext);
        $queue_name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$queue_name);
        if ($ext === '' || $queue_name === '') return false;

        // A static agent cannot be removed from the queue (Asterisk refuses
        // with "Not dynamic" anyway); membership from the config is left
        // alone and false is returned. On login it is only unpaused (the pause
        // record is closed together with the login).
        if (self::isStaticMember($ext, $queue_name)) {
            if (!$join) return false;
            $unpauseRes = AsteriskHelper::execCLI("queue unpause member Local/$ext@from-internal-pbx/n queue $queue_name");
            if (empty($unpauseRes['success']) && stripos((string) ($unpauseRes['output'] ?? ''), 'not paused') === false) {
                error_log("QueueHelper::setMembership static unpause failed ({$ext} -> {$queue_name}): " . trim((string) ($unpauseRes['output'] ?? '')));
                return false;
            }
            self::refreshLamps();
            return true;
        }

        if ($join) {
            $addRes = AsteriskHelper::execCLI("queue add member Local/$ext@from-internal-pbx/n to $queue_name penalty " . self::memberLevel($ext, $queue_name) . " as \"Agent $ext\" state_interface hint:$ext@from-internal-pbx");
            if (empty($addRes['success']) && stripos((string) ($addRes['output'] ?? ''), 'Already there') === false) {
                error_log("QueueHelper::setMembership add failed ({$ext} -> {$queue_name}): " . trim((string) ($addRes['output'] ?? '')));
                return false;
            }
            $is_paused = false;
            try {
                $chk = getDB()->prepare("SELECT 1 FROM cc_pause_logs WHERE agent_extension = ? AND status = 'PAUSED' LIMIT 1");
                $chk->execute([$ext]);
                $is_paused = (bool)$chk->fetchColumn();
            } catch (\Throwable $e) {
            }
            if ($is_paused) {
                $pRes = AsteriskHelper::execCLI("queue pause member Local/$ext@from-internal-pbx/n queue $queue_name");
                if (empty($pRes['success'])) {
                    error_log("QueueHelper::setMembership pause failed ({$ext} -> {$queue_name}): " . trim((string) ($pRes['output'] ?? '')));
                }
            } else {
                $uRes = AsteriskHelper::execCLI("queue unpause member Local/$ext@from-internal-pbx/n queue $queue_name");
                if (empty($uRes['success']) && stripos((string) ($uRes['output'] ?? ''), 'not paused') === false) {
                    error_log("QueueHelper::setMembership unpause failed ({$ext} -> {$queue_name}): " . trim((string) ($uRes['output'] ?? '')));
                }
            }
        } else {
            $remLocal = AsteriskHelper::execCLI("queue remove member Local/$ext@from-internal-pbx/n from $queue_name");
            $remPjsip = AsteriskHelper::execCLI("queue remove member PJSIP/$ext from $queue_name");
            $combined = trim((string) ($remLocal['output'] ?? '') . ' ' . (string) ($remPjsip['output'] ?? ''));
            if (empty($remLocal['success']) && empty($remPjsip['success']) && preg_match("/don't have permissions|unable to connect|no such command/i", $combined)) {
                error_log("QueueHelper::setMembership remove failed ({$ext} <- {$queue_name}): {$combined}");
                return false;
            }
        }
        self::refreshLamps();
        try {
            require_once __DIR__ . '/services/WebhookService.php';
            WebhookService::emit($join ? 'queue.member_logged_in' : 'queue.member_logged_out', [
                'extension'  => $ext,
                'queue_name' => $queue_name,
            ]);
        } catch (\Throwable $e) {
        }
        return true;
    }

    /** Clean a pause reason before storing in DB or passing to Asterisk CLI. */
    public static function sanitizePauseReason(string $reason, string $fallback = 'Break'): string
    {
        $clean = trim(mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\;]/', '', $reason)), 0, 64));
        return $clean !== '' ? $clean : $fallback;
    }

    /**
     * Pauses the agent in the queues (queue pause member).
     * Both the "Pause" button in the web panel and the phone feature code
     * (*22<pause_id>) use this shared function.
     *
     * @param string|int $ext Extension number
     * @param string $reason Pause reason (e.g. "Lunch break")
     * @param string|null $queue_name A specific queue name or null (all assigned queues)
     * @return bool
     */
    public static function pauseMember($ext, $reason = 'Mola', $queue_name = null) {
        $ext = preg_replace('/[^0-9]/', '', (string)$ext);
        if ($ext === '') return false;
        $reason_cli = self::sanitizePauseReason((string) $reason, 'Mola');

        self::pauseInAsterisk($ext, $reason_cli, $queue_name);

        $db = getDB();
        // Get the agent's name from sys_users
        $stmt_user = $db->prepare("SELECT full_name FROM sys_users WHERE extension = ?");
        $stmt_user->execute([$ext]);
        $agent_name = $stmt_user->fetchColumn() ?: "Agent $ext";

        // Record it in cc_pause_logs
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $stmt_close = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
            $stmt_close->execute([$ext]);

            $stmt_insert = $db->prepare("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status) VALUES (?, ?, ?, NOW(), 'PAUSED')");
            $stmt_insert->execute([$ext, $agent_name, $reason_cli]);
            if ($startedTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx) {
                try {
                    $db->rollBack();
                } catch (\Throwable $_) {
                }
            }
            throw $e;
        }

        self::refreshLamps();
        try {
            require_once __DIR__ . '/services/WebhookService.php';
            WebhookService::emit('queue.member_paused', [
                'extension'  => $ext,
                'paused'     => true,
                'reason'     => $reason_cli,
                'queue_name' => $queue_name,
            ]);
        } catch (\Throwable $e) {
        }
        return true;
    }

    /**
     * Applies the pause on the Asterisk side only (does not touch cc_pause_logs).
     *
     * Asterisk syntax: queue pause member <member> [queue <queue> [reason <reason>]]
     * — a reason can ONLY be given together with a queue. The
     * "…member X reason Y" form is rejected with "Usage" (which is why the
     * Pause button on the agent screen never paused in Asterisk at all).
     * First a general pause without a reason, then a pause with the reason in
     * every queue the agent is a member of.
     */
    public static function pauseInAsterisk(string $ext, string $reason, ?string $queue_name = null): void {
        $ext = preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '' || getenv('AIPBX_NO_ASTERISK') === '1') return;
        $reason_cli = self::sanitizePauseReason($reason, 'Mola');

        $target_queues = [];
        if (!empty($queue_name)) {
            $target_queues = [preg_replace('/[^a-zA-Z0-9_-]/', '', $queue_name)];
        } else {
            $stmt = getDB()->query("SELECT queue_name, members_json FROM pbx_queues WHERE is_active = 1");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $q_row) {
                $mems = json_decode($q_row['members_json'] ?? '[]', true) ?: [];
                if (in_array($ext, array_map('strval', $mems), true)) {
                    $target_queues[] = $q_row['queue_name'];
                }
            }
        }

        AsteriskHelper::execCLI("queue pause member Local/$ext@from-internal-pbx/n");
        AsteriskHelper::execCLI("queue pause member PJSIP/$ext");
        foreach ($target_queues as $qn) {
            $qn = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $qn);
            if ($qn === '') continue;
            AsteriskHelper::execCLI("queue pause member Local/$ext@from-internal-pbx/n queue $qn reason \"$reason_cli\"");
            AsteriskHelper::execCLI("queue pause member PJSIP/$ext queue $qn reason \"$reason_cli\"");
        }
    }

    /**
     * Unpauses the agent (queue unpause member).
     *
     * @param string|int $ext Extension number
     * @param string|null $queue_name A specific queue name or null (all queues)
     * @return bool
     */
    public static function unpauseMember($ext, $queue_name = null) {
        $ext = preg_replace('/[^0-9]/', '', (string)$ext);
        if ($ext === '') return false;

        $db = getDB();
        if (!empty($queue_name)) {
            $qn = preg_replace('/[^a-zA-Z0-9_-]/', '', $queue_name);
            if ($qn !== '') {
                AsteriskHelper::execCLI("queue unpause member Local/$ext@from-internal-pbx/n queue $qn");
                AsteriskHelper::execCLI("queue unpause member PJSIP/$ext queue $qn");
            }
        } else {
            AsteriskHelper::execCLI("queue unpause member Local/$ext@from-internal-pbx/n");
            AsteriskHelper::execCLI("queue unpause member PJSIP/$ext");
        }

        // Close the cc_pause_logs record
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $stmt_close = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
            $stmt_close->execute([$ext]);
            if ($startedTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx) {
                try {
                    $db->rollBack();
                } catch (\Throwable $_) {
                }
            }
            throw $e;
        }

        self::refreshLamps();
        try {
            require_once __DIR__ . '/services/WebhookService.php';
            WebhookService::emit('queue.member_paused', [
                'extension'  => $ext,
                'paused'     => false,
                'queue_name' => $queue_name,
            ]);
        } catch (\Throwable $e) {
        }
        return true;
    }

    /**
     * Serializes per-agent mutations on `cc_pause_logs` with a MySQL named lock and
     * refreshes the extension's BLF break lamp afterwards.
     */
    public static function withAgentPauseLock(PDO $db, string $ext, callable $fn): mixed
    {
        $cleanExt = (string) preg_replace('/[^0-9]/', '', $ext);
        $lockName = 'cc_pause_' . $cleanExt;
        $got = $db->query('SELECT GET_LOCK(' . $db->quote($lockName) . ', 3)')->fetchColumn();
        if ((int) $got !== 1) {
            return false;
        }
        try {
            return $fn();
        } finally {
            $db->query('SELECT RELEASE_LOCK(' . $db->quote($lockName) . ')');
            require_once __DIR__ . '/services/LampService.php';
            LampService::refreshBreak($cleanExt);
        }
    }

    /**
     * Close any open `PAUSED` record for an agent once they are no longer a member of any
     * active static or dynamic queue (optionally ignoring `$excludeQueue`, which may still
     * appear in live Asterisk `queue show` until pending queue config Apply completes).
     *
     * @param list<string>|null $staticQueues
     * @param list<string>|null $queueShowLines Optional live `queue show` lines (for tests)
     */
    public static function closeAgentPauseIfNotInAnyQueue(
        PDO $db,
        string $userExt,
        ?array $staticQueues = null,
        bool $checkRemainingDynamic = true,
        ?array $queueShowLines = null,
        ?string $excludeQueue = null
    ): bool {
        $userExt = (string) preg_replace('/[^0-9]/', '', $userExt);
        if ($userExt === '') {
            return false;
        }
        $staticQ = $staticQueues ?? self::staticQueuesOf($userExt);
        if (!empty($staticQ)) {
            return false;
        }
        if ($checkRemainingDynamic) {
            $lines = $queueShowLines;
            if ($lines === null) {
                $lines = [];
                if (getenv('AIPBX_NO_ASTERISK') !== '1') {
                    @exec('asterisk -rx ' . escapeshellarg('queue show'), $lines);
                }
            }
            $excludeNorm = ($excludeQueue !== null && $excludeQueue !== '') ? strtolower($excludeQueue) : null;
            $currentQueue = null;
            foreach ($lines as $line) {
                $cleanLine = (string) preg_replace("/\x1b\[[0-9;]*[a-zA-Z]/", '', (string) $line);
                $trimmed = trim($cleanLine);
                if (preg_match('/^([a-zA-Z0-9_-]+)\s+has\s+\d+\s+calls/i', $trimmed, $qm)) {
                    $currentQueue = strtolower($qm[1]);
                    continue;
                }
                if ($excludeNorm !== null && $currentQueue === $excludeNorm) {
                    continue;
                }
                if (preg_match('/(?:PJSIP|Local)\/' . preg_quote($userExt, '/') . '\b/i', $trimmed)) {
                    return false;
                }
            }
        }
        $closed = false;
        self::withAgentPauseLock($db, $userExt, static function () use ($db, $userExt, &$closed): void {
            $stmt = $db->prepare(
                "UPDATE cc_pause_logs
                 SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED'
                 WHERE agent_extension = ? AND status = 'PAUSED'"
            );
            $stmt->execute([$userExt]);
            $closed = $stmt->rowCount() > 0;
        });
        if ($closed && getenv('AIPBX_NO_ASTERISK') !== '1') {
            AsteriskHelper::execCLI("queue unpause member Local/{$userExt}@from-internal-pbx/n");
            AsteriskHelper::execCLI("queue unpause member PJSIP/{$userExt}");
        }
        return $closed;
    }
}
