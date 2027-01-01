<?php

/**
 * Database access for the My phone page (the user's own phone, devices, calls).
 * Tables: sys_users, sys_mobile_devices, asteriskcdr, sys_call_history_hidden, sys_roles.
 * Used by MyPhoneController.
 */
class MyPhoneRepository extends BaseRepository
{
    protected static string $table = 'sys_users';

    /**
     * Get user details and extension info
     */
    public static function getUserExtensionDetails(int $userId): ?array
    {
        $stmt = static::db()->prepare(
            "SELECT u.id, u.username, u.full_name, u.email, u.extension, u.sip_password, u.sip_auth_digest,
                    u.role, COALESCE(r.role_name, u.role) AS role_name, u.allowed_phone_mode, dnd_enabled, call_screening_enabled,
                    auto_answer_mode, auto_answer_allowed, call_forward_number,
                    cf_busy_number, cf_noanswer_number, cf_noanswer_timeout,
                    followme_numbers, followme_mode, followme_ring_time, followme_confirm,
                    cid_internal, cid_external, outbound_group, is_active,
                    voicemail_enabled, voicemail_pin, voicemail_email, voicemail_email_notify, voicemail_attach_audio,
                    vm_on_noanswer, vm_on_busy, vm_on_unavail, vm_always
             FROM sys_users u
             LEFT JOIN sys_roles r ON r.role_key = u.role
             WHERE u.id = ?"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? localizeRole($row) : null;
    }

    /**
     * Get call statistics for a specific extension
     */
    public static function getCallStats(string $ext, ?int $userId = null): array
    {
        if ($ext === '') {
            return [
                'total_calls' => 0,
                'incoming_calls' => 0,
                'outgoing_calls' => 0,
                'missed_calls' => 0,
                'total_billsec' => 0,
            ];
        }

        $allCalls = static::getRecentCalls($ext, null, null, 500, $userId);
        $total = count($allCalls);
        $in = 0;
        $out = 0;
        $missed = 0;
        $billsec = 0;

        foreach ($allCalls as $c) {
            if ($c['direction'] === 'in') {
                $in++;
                $billsec += (int)$c['billsec'];
            } elseif ($c['direction'] === 'out') {
                $out++;
                $billsec += (int)$c['billsec'];
            } elseif ($c['direction'] === 'missed') {
                $missed++;
            }
        }

        return [
            'total_calls' => $total,
            'incoming_calls' => $in,
            'outgoing_calls' => $out,
            'missed_calls' => $missed,
            'total_billsec' => $billsec,
        ];
    }

    /**
     * Get recent calls for a specific extension with filtering
     */
    public static function getRecentCalls(string $ext, ?string $filter = null, ?string $search = null, int $limit = 50, ?int $userId = null): array
    {
        if ($ext === '') {
            return [];
        }

        // EXPLICIT PRIORITY: the same value can be one user's extension and
        // another user's cid_internal. Without ORDER BY, LIMIT 1 did not
        // guarantee which row came back, and the whole CDR query is derived
        // from this row — the wrong row means SOMEBODY ELSE's call history
        // (2026-09-05 audit, bulgu2.md B2-2). The real extension always wins.
        $userStmt = static::db()->prepare(
            "SELECT extension, cid_internal FROM sys_users
              WHERE extension = ? OR cid_internal = ?
              ORDER BY (extension = ?) DESC, id ASC
              LIMIT 1"
        );
        $userStmt->execute([$ext, $ext, $ext]);
        $u = $userStmt->fetch(PDO::FETCH_ASSOC);
        $extPrimary = !empty($u['extension']) ? $u['extension'] : $ext;
        $cidInternal = !empty($u['cid_internal']) ? $u['cid_internal'] : $extPrimary;

        $extList = array_values(array_unique(array_filter([$extPrimary, $cidInternal])));
        $inPlaceholders = implode(',', array_fill(0, count($extList), '?'));

        // Fetch user full_name directory map for resolving party names (both by extension and cid_internal)
        $nameRows = [];
        $users = static::db()->query("SELECT extension, cid_internal, full_name FROM sys_users WHERE full_name IS NOT NULL AND full_name != ''")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as $u) {
            $fn = trim($u['full_name'] ?? '');
            if ($fn === '') {
                continue;
            }
            if (!empty($u['extension'])) {
                $nameRows[$u['extension']] = $fn;
            }
            if (!empty($u['cid_internal'])) {
                $nameRows[$u['cid_internal']] = $fn;
            }
        }

        $fetchLimit = max((int)$limit * 3, 100);
        // A group call from the chat (dst cc<room>) is left out: it is no number to call back,
        // and redialled from the history its digits went out as an ordinary call.
        $sql = "SELECT id, calldate, clid, src, dst, duration, billsec, disposition, channel, dstchannel, linkedid, uniqueid, userfield, lastapp, lastdata, dcontext
                FROM asteriskcdr
                WHERE (
                    src IN ($inPlaceholders)
                    OR dst IN ($inPlaceholders)
                    OR channel LIKE ?
                    OR dstchannel LIKE ?
                )
                AND channel NOT LIKE 'Local/%'
                AND channel NOT LIKE 'CLIEval/%'
                AND dst != 's'
                AND dst NOT REGEXP '^cc[0-9]+\$'
                %CLEARED%
                ORDER BY calldate DESC, id DESC LIMIT " . (int)$fetchLimit;

        $params = array_merge($extList, $extList, ["PJSIP/{$extPrimary}-%", "PJSIP/{$extPrimary}-%"]);

        // Calls the user removed from their history (#10): the CDR stays, they are only left out here.
        $hidden = [];
        $clearedAt = $userId ? static::callHistoryClearedAt($userId) : null;
        if ($clearedAt !== null) {
            $params[] = $clearedAt;
        }
        $sql = str_replace('%CLEARED%', $clearedAt !== null ? 'AND calldate > ?' : '', $sql);
        if ($userId) {
            $st = static::db()->prepare('SELECT call_key FROM sys_call_history_hidden WHERE user_id = ?');
            $st->execute([$userId]);
            $hidden = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        }
        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Quality scoring function to select the primary leg of multi-leg calls
        $statusWords = ['CHANUNAVAIL', 'NOANSWER', 'BUSY', 'CONGESTION', 'CANCEL', 'ANSWER', 'DONTCALL', 'TORTURE', 'INVALIDARGS', 'S', 'H', 'T', 'I', 'E'];
        $legScore = function(array $r) use ($extList, $statusWords): int {
            $score = 0;
            if (($r['disposition'] ?? '') === 'ANSWERED') {
                $score += 1000;
            }
            $score += min((int)($r['billsec'] ?? 0), 500);

            $dstUpper = strtoupper(trim((string)($r['dst'] ?? '')));
            $isStatusDst = in_array($dstUpper, $statusWords, true);

            // Deprioritize sub-outbound-status context and Hangup trampoline legs
            if (($r['dcontext'] ?? '') === 'sub-outbound-status') {
                $score -= 200;
            }
            if (($r['lastapp'] ?? '') === 'Dial') {
                $score += 100;
            } elseif (($r['lastapp'] ?? '') === 'Queue') {
                $score += 80;
            } elseif (($r['lastapp'] ?? '') === 'Hangup') {
                $score -= 50;
            }

            // Reward real destination number (not status word or self-extension)
            if (!$isStatusDst && $dstUpper !== '' && !in_array($r['dst'], $extList, true)) {
                $score += 50;
            }
            if (!empty($r['userfield'])) {
                $score += 20;
            }
            if (!empty($r['dstchannel'])) {
                $score += 10;
            }
            return $score;
        };

        // Deduplicate multi-leg records of the same call (linkedid/uniqueid)
        $dedup = [];
        foreach ($rows as $row) {
            $linkId = !empty($row['linkedid']) ? $row['linkedid'] : $row['uniqueid'];
            if (!isset($dedup[$linkId])) {
                $dedup[$linkId] = $row;
            } else {
                $prev = $dedup[$linkId];
                if ($legScore($row) > $legScore($prev)) {
                    // Row is higher quality; preserve missing metadata from prev if row lacks them
                    if (empty($row['userfield']) && !empty($prev['userfield'])) {
                        $row['userfield'] = $prev['userfield'];
                    }
                    if (empty($row['dstchannel']) && !empty($prev['dstchannel'])) {
                        $row['dstchannel'] = $prev['dstchannel'];
                    }
                    if (empty($row['lastdata']) && !empty($prev['lastdata'])) {
                        $row['lastdata'] = $prev['lastdata'];
                    }
                    $dedup[$linkId] = $row;
                } else {
                    // Prev is better; absorb missing metadata from row
                    if (empty($prev['userfield']) && !empty($row['userfield'])) {
                        $dedup[$linkId]['userfield'] = $row['userfield'];
                    }
                    if (empty($prev['dstchannel']) && !empty($row['dstchannel'])) {
                        $dedup[$linkId]['dstchannel'] = $row['dstchannel'];
                    }
                    if (empty($prev['lastdata']) && !empty($row['lastdata'])) {
                        $dedup[$linkId]['lastdata'] = $row['lastdata'];
                    }
                }
            }
        }

        $calls = [];
        foreach ($dedup as $callKey => $row) {
            if (isset($hidden[(string)$callKey])) {
                continue;
            }
            $isOutgoing = (
                in_array($row['src'], $extList, true)
                || (isset($row['channel']) && strpos($row['channel'], "PJSIP/{$extPrimary}-") === 0)
            );

            if ($isOutgoing) {
                $dir = 'out';
                $dstRaw = trim((string)($row['dst'] ?? ''));
                $dstUpper = strtoupper($dstRaw);
                $isInvalidDst = (
                    $dstRaw === '' ||
                    $dstRaw === 's' ||
                    in_array($dstUpper, $statusWords, true) ||
                    in_array($dstRaw, $extList, true)
                );

                // 1. Extract destination from recording userfield (/.../outbound_..._to_<num>[_<uniqueid>].wav)
                $targetFromUserfield = '';
                if (!empty($row['userfield']) && preg_match('/[_\/]to_([0-9+*#]+)(?:_[0-9A-Za-z._]+)?\.[a-zA-Z0-9]+$/i', $row['userfield'], $m)) {
                    $targetFromUserfield = $m[1];
                }

                // 2. Extract destination from lastdata (e.g. PJSIP/<num>@trunk)
                $targetFromLastdata = '';
                if (!empty($row['lastdata']) && preg_match('~(?:PJSIP|SIP|Local)/([0-9+*#]+)@~i', $row['lastdata'], $m)) {
                    $targetFromLastdata = $m[1];
                }

                if ($targetFromUserfield !== '' && !in_array($targetFromUserfield, $extList, true)) {
                    $party = $targetFromUserfield;
                } elseif ($targetFromLastdata !== '' && !in_array($targetFromLastdata, $extList, true)) {
                    $party = $targetFromLastdata;
                } elseif (!$isInvalidDst) {
                    $party = $dstRaw;
                } else {
                    $party = $targetFromUserfield !== '' ? $targetFromUserfield : ($targetFromLastdata !== '' ? $targetFromLastdata : $dstRaw);
                }
            } else {
                $isMissed = ($row['disposition'] !== 'ANSWERED');
                $dir = $isMissed ? 'missed' : 'in';
                $party = trim((string)($row['src'] ?? ''));
                if (($party === '' || $party === 's') && !empty($row['clid']) && preg_match('/<(\+?[0-9]+)>/', $row['clid'], $m)) {
                    $party = $m[1];
                }
                if ($party === '' || $party === 's') {
                    if (!empty($row['userfield']) && preg_match('/inbound_[0-9]+_[0-9]+_([0-9+*#]+)_to_/i', $row['userfield'], $m)) {
                        $party = $m[1];
                    }
                }
            }

            if (empty($party) || $party === 's') {
                continue;
            }

            // Apply filter
            if ($filter === 'in' && $dir !== 'in') {
                continue;
            }
            if ($filter === 'out' && $dir !== 'out') {
                continue;
            }
            if ($filter === 'missed' && $dir !== 'missed') {
                continue;
            }

            // Extract party name:
            // For INCOMING calls, caller name is in clid ("Name" <num>).
            // For OUTGOING calls, clid is the caller's own identity, so recipient name must ONLY come from directory.
            $partyName = '';
            if (!$isOutgoing && !empty($row['clid']) && preg_match('/"([^"]+)"/', $row['clid'], $m)) {
                $partyName = trim($m[1]);
            }
            if (empty($partyName) && isset($nameRows[$party])) {
                $partyName = $nameRows[$party];
            }

            // Apply search
            if (!empty($search)) {
                $q = mb_strtolower($search, 'UTF-8');
                $matched = (
                    str_contains(mb_strtolower($party, 'UTF-8'), $q) ||
                    str_contains(mb_strtolower($partyName, 'UTF-8'), $q)
                );
                if (!$matched) {
                    continue;
                }
            }

            $dev = '';
            $allChans = ($row['channel'] ?? '') . ' ' . ($row['dstchannel'] ?? '');
            if (str_contains($allChans, '-mob-webrtc')) {
                $dev = 'mobil';
            } elseif (str_contains($allChans, '-webrtc')) {
                $dev = 'webrtc';
            } elseif (str_contains($allChans, '-sip')) {
                $dev = 'sip';
            }

            require_once dirname(__DIR__) . '/core/StoragePath.php';
            $recPath = $row['userfield'] ?? '';
            $hasRec = !empty($recPath) && (StoragePath::isRemote($recPath) || file_exists($recPath));
            $dur = (int)$row['duration'];
            $bill = (int)$row['billsec'];
            $totalDur = max($dur, $bill);
            $ringSec = max(0, $totalDur - $bill);

            $calls[] = [
                'id' => (int)$row['id'],
                'call_key' => (string)$callKey,
                'calldate' => $row['calldate'],
                'direction' => $dir,
                'party' => $party,
                'party_name' => $partyName,
                'duration' => $totalDur,
                'billsec' => $bill,
                'ring_sec' => $ringSec,
                'disposition' => $row['disposition'],
                'channel' => $row['channel'] ?? '',
                'dstchannel' => $row['dstchannel'] ?? '',
                'device_type' => $dev,
                'has_recording' => $hasRec,
                'recording_path' => $recPath,
            ];

            if (count($calls) >= $limit) {
                break;
            }
        }

        return $calls;
    }

    /** Time of the user's last "clear call history", or null. */
    public static function callHistoryClearedAt(int $userId): ?string
    {
        $st = static::db()->prepare('SELECT call_history_cleared_at FROM sys_users WHERE id = ?');
        $st->execute([$userId]);
        $v = $st->fetchColumn();
        return $v ? (string)$v : null;
    }

    /**
     * Remove calls from the user's own history (#10). Only the list changes:
     * the CDR, reports and recordings are not touched. Keys are the
     * call_key values of getRecentCalls().
     */
    public static function hideCalls(int $userId, array $callKeys): int
    {
        $keys = array_values(array_unique(array_filter(array_map(
            fn($k) => preg_replace('/[^A-Za-z0-9._-]/', '', (string)$k), $callKeys
        ), fn($k) => $k !== '' && strlen($k) <= 64)));
        if (!$keys) {
            return 0;
        }
        $st = static::db()->prepare('INSERT IGNORE INTO sys_call_history_hidden (user_id, call_key) VALUES (?, ?)');
        $n = 0;
        foreach (array_slice($keys, 0, 500) as $k) {
            $st->execute([$userId, $k]);
            $n += $st->rowCount();
        }
        return $n;
    }

    /** "Clear call history": everything up to now is left out of the user's list. */
    public static function clearCallHistory(int $userId): void
    {
        static::db()->prepare('UPDATE sys_users SET call_history_cleared_at = NOW() WHERE id = ?')->execute([$userId]);
        // Single hidden calls are older than the clear time now and no longer needed.
        static::db()->prepare('DELETE FROM sys_call_history_hidden WHERE user_id = ?')->execute([$userId]);
    }

    /**
     * Set DND alone, leaving forwarding and phone modes untouched. Callers
     * that already hold the user row lock may pass the current value.
     *
     * @return array{changed: bool, previous: ?bool}
     */
    public static function setDnd(int $userId, bool $on, ?bool $previous = null): array
    {
        if ($previous === null) {
            $stmt = static::db()->prepare('SELECT dnd_enabled FROM sys_users WHERE id = ?');
            $stmt->execute([$userId]);
            $value = $stmt->fetchColumn();
            if ($value === false) {
                return ['changed' => false, 'previous' => null];
            }
            $previous = (bool) $value;
        } elseif ($previous === $on) {
            return ['changed' => false, 'previous' => $previous];
        }

        $stmt = static::db()->prepare('UPDATE sys_users SET dnd_enabled = ? WHERE id = ? AND NOT (dnd_enabled <=> ?)');
        $stmt->execute([(int) $on, $userId, (int) $on]);
        return ['changed' => $stmt->rowCount() > 0, 'previous' => $previous];
    }

    /**
     * Check whether saving these phone settings would change the stored row.
     *
     * @param array<string, mixed> $current
     */
    public static function phoneSettingsChanged(
        array $current,
        ?int $dnd,
        string $forward,
        string $mode,
        string $forwardBusy = '',
        string $forwardNoAnswer = '',
        int $noAnswerTimeout = 20,
        ?int $callScreening = null
    ): bool {
        if ($dnd !== null && (int) ($current['dnd_enabled'] ?? 0) !== $dnd) {
            return true;
        }
        if ($callScreening !== null && (int) ($current['call_screening_enabled'] ?? 0) !== $callScreening) {
            return true;
        }
        $norm = static fn(string $v): ?string => $v !== '' ? $v : null;
        return ($current['call_forward_number'] ?? null) !== $norm($forward)
            || ($current['cf_busy_number'] ?? null) !== $norm($forwardBusy)
            || ($current['cf_noanswer_number'] ?? null) !== $norm($forwardNoAnswer)
            || (int) ($current['cf_noanswer_timeout'] ?? 20) !== max(5, min(120, $noAnswerTimeout))
            || (string) ($current['allowed_phone_mode'] ?? '') !== $mode;
    }

    /**
     * Check whether Follow Me columns differ from the stored extension row.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $cols ExtensionService::followMeColumns()
     */
    public static function followMeChanged(array $current, array $cols): bool
    {
        foreach ($cols as $col => $val) {
            $stored = $current[$col] ?? null;
            if (is_int($val)) {
                if ((int) ($stored ?? 0) !== $val) {
                    return true;
                }
            } elseif (($stored !== '' ? $stored : null) !== $val) {
                return true;
            }
        }
        return false;
    }

    /**
     * Update the user's call settings (DND, forwarding, phone modes).
     * A null DND value leaves it unchanged for partial mobile updates.
     * Voicemail has its own form and method: updateVoicemailSettings().
     */
    public static function updatePhoneSettings(
        int $userId,
        ?int $dnd,
        string $forward,
        string $mode,
        string $forwardBusy = '',
        string $forwardNoAnswer = '',
        int $noAnswerTimeout = 20,
        ?int $callScreening = null,
        ?string $autoAnswerMode = null,
        ?string $autoAnswerAllowed = null
    ): bool {
        $stmt = static::db()->prepare(
            "UPDATE sys_users
             SET dnd_enabled = COALESCE(?, dnd_enabled),
                 call_screening_enabled = COALESCE(?, call_screening_enabled),
                 auto_answer_mode = COALESCE(?, auto_answer_mode),
                 auto_answer_allowed = COALESCE(?, auto_answer_allowed),
                 call_forward_number = ?,
                 cf_busy_number = ?,
                 cf_noanswer_number = ?,
                 cf_noanswer_timeout = ?,
                 allowed_phone_mode = ?
             WHERE id = ?"
        );
        return $stmt->execute([
            $dnd,
            $callScreening,
            $autoAnswerMode,
            $autoAnswerAllowed,
            $forward !== '' ? $forward : null,
            $forwardBusy !== '' ? $forwardBusy : null,
            $forwardNoAnswer !== '' ? $forwardNoAnswer : null,
            max(5, min(120, $noAnswerTimeout)),
            $mode,
            $userId
        ]);
    }

    /**
     * Update the user's voicemail settings. Every switch must be given: the
     * form sends a box only when it is ticked, the controller turns a missing
     * one into 0. An empty PIN keeps the current PIN.
     */
    public static function updateVoicemailSettings(int $userId, array $vm): bool
    {
        $flag = fn(string $k): int => !empty($vm[$k]) ? 1 : 0;
        $pin = preg_replace('/[^0-9]/', '', (string)($vm['voicemail_pin'] ?? ''));
        $email = trim((string)($vm['voicemail_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException(t('my_phone.vm_email_invalid'));
        }
        // A new PIN (or enabling voicemail when previously disabled or without any stored PIN) must follow the rules.
        $enabled = $flag('voicemail_enabled');
        if ($pin !== '' || $enabled === 1) {
            require_once dirname(__DIR__) . '/core/VoicemailPinPolicy.php';
            $rowStmt = static::db()->prepare('SELECT extension, voicemail_pin, voicemail_enabled FROM sys_users WHERE id = ? LIMIT 1');
            $rowStmt->execute([$userId]);
            $uRow = $rowStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $ext = (string) ($uRow['extension'] ?? '');
            $existingPin = (string) ($uRow['voicemail_pin'] ?? '');
            $wasEnabled = !empty($uRow['voicemail_enabled']);
            $mustCheck = ($pin !== '') || ($existingPin === '') || !$wasEnabled;
            if ($mustCheck) {
                $effectivePin = $pin !== '' ? $pin : $existingPin;
                if (($pinError = VoicemailPinPolicy::pinError($effectivePin, $ext)) !== null) {
                    throw new \InvalidArgumentException($pinError);
                }
            }
        }

        $stmt = static::db()->prepare(
            "UPDATE sys_users
             SET voicemail_enabled = ?,
                 voicemail_pin = CASE WHEN ? != '' THEN ? ELSE voicemail_pin END,
                 voicemail_email = ?,
                 voicemail_email_notify = ?,
                 voicemail_attach_audio = ?,
                 vm_on_noanswer = ?,
                 vm_on_busy = ?,
                 vm_on_unavail = ?,
                 vm_always = ?
             WHERE id = ?"
        );
        return $stmt->execute([
            $flag('voicemail_enabled'),
            $pin,
            $pin,
            $email,
            $flag('voicemail_email_notify'),
            $flag('voicemail_attach_audio'),
            $flag('vm_on_noanswer'),
            $flag('vm_on_busy'),
            $flag('vm_on_unavail'),
            $flag('vm_always'),
            $userId
        ]);
    }

    /**
     * The company directory: active extensions people can call or chat with.
     * Fax extensions are left out; nobody talks to a fax machine.
     */
    public static function getInternalDirectory(): array
    {
        $stmt = static::db()->query(
            "SELECT extension, full_name, role
             FROM sys_users
             WHERE extension IS NOT NULL AND extension != '' AND is_active = 1
               AND (extension_type IS NULL OR extension_type != 'fax')
             ORDER BY extension ASC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Get active mobile devices registered for user (excluding expired >45d rows)
     */
    public static function getUserMobileDevices(int $userId): array
    {
        $stmt = static::db()->prepare(
            "SELECT id, device_id, device_name, platform, app_version, is_active, updated_at
             FROM sys_mobile_devices
             WHERE user_id = ? AND is_active = 1 AND updated_at >= (NOW() - INTERVAL 45 DAY)
             ORDER BY updated_at DESC"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Deactivate a single mobile device owned by the given user.
     */
    public static function deactivateMobileDevice(int $userId, int $deviceRowId): bool
    {
        if ($userId <= 0 || $deviceRowId <= 0) {
            return false;
        }
        $stmt = static::db()->prepare(
            "UPDATE sys_mobile_devices
             SET is_active = 0, voip_token = NULL, updated_at = NOW()
             WHERE id = ? AND user_id = ? AND is_active = 1"
        );
        $stmt->execute([$deviceRowId, $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Active SIP extensions with the current user's favorite flag, ordered
     * with favorites first for the live Contacts & Favorites board.
     *
     * @return list<array{id: int, extension: string, name: string, dnd_enabled: int, is_favorite: bool}>
     */
    public static function getDirectoryContacts(int $userId): array
    {
        $stmt = static::db()->prepare(
            "SELECT u.id, u.extension, u.full_name AS name, u.dnd_enabled,
                    CASE WHEN f.id IS NULL THEN 0 ELSE 1 END AS is_favorite
             FROM sys_users u
             LEFT JOIN sys_user_favorites f
                    ON f.target_user_id = u.id AND f.user_id = ?
             WHERE u.is_active = 1
               AND u.extension REGEXP '^[0-9]{2,8}$'
               AND COALESCE(u.extension_type, 'sip') = 'sip'
             ORDER BY is_favorite DESC, u.full_name ASC, u.extension ASC"
        );
        $stmt->execute([$userId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'extension' => (string) $row['extension'],
                'name' => (string) $row['name'],
                'dnd_enabled' => (int) $row['dnd_enabled'],
                'is_favorite' => (int) $row['is_favorite'] === 1,
            ];
        }
        return $out;
    }

    /**
     * Extensions that have at least one active push-reachable mobile app (iOS VoIP / Android FCM)
     * while push notifications are globally enabled and mobile mode is permitted.
     *
     * @return array<string, true>
     */
    public static function getPushReachableExtensions(): array
    {
        try {
            $pushEnabled = (string) getSystemSetting('push_enabled', '0') === '1';
            $pushChannelOn = (string) getSystemSetting('push_provider', 'none') !== 'none'
                || (string) getSystemSetting('push_apns_enabled', '0') === '1';
            if (!$pushEnabled || !$pushChannelOn) {
                return [];
            }
            $rows = static::db()->query(
                "SELECT DISTINCT d.extension, u.allowed_phone_mode
                   FROM sys_mobile_devices d
                   INNER JOIN sys_users u ON u.extension = d.extension AND u.is_active = 1
                  WHERE d.is_active = 1
                    AND d.push_type <> 'none'
                    AND d.updated_at >= (NOW() - INTERVAL 45 DAY)
                    AND ((d.fcm_token IS NOT NULL AND d.fcm_token <> '') OR (d.voip_token IS NOT NULL AND d.voip_token <> ''))"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $out = [];
            foreach ($rows as $r) {
                $ext = trim((string) ($r['extension'] ?? ''));
                if ($ext === '') {
                    continue;
                }
                $modes = function_exists('parsePhoneModes')
                    ? parsePhoneModes($r['allowed_phone_mode'] ?? null)
                    : ['web', 'mobil', 'sip', 'video'];
                if (in_array('mobil', $modes, true)) {
                    $out[$ext] = true;
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Directory contacts enriched with live PJSIP presence and summary counts.
     *
     * @return array{
     *   contacts: list<array{id: int, extension: string, name: string, presence: string, is_favorite: bool}>,
     *   counts: array{total: int, favorites: int, available: int, standby: int, busy: int, ringing: int, dnd: int, offline: int}
     * }
     */
    public static function getContactsSnapshot(int $userId): array
    {
        require_once dirname(__DIR__) . '/asterisk_helper.php';
        $rows = self::getDirectoryContacts($userId);
        $statuses = $rows === [] ? [] : AsteriskHelper::getPJSIPStatuses();
        $pushReachable = $rows === [] ? [] : self::getPushReachableExtensions();
        $contacts = [];
        $counts = [
            'total' => 0,
            'favorites' => 0,
            'available' => 0,
            'standby' => 0,
            'busy' => 0,
            'ringing' => 0,
            'dnd' => 0,
            'offline' => 0,
        ];
        foreach ($rows as $row) {
            $presence = AsteriskHelper::resolveUserPresence(
                $statuses,
                $row['extension'],
                (bool) $row['dnd_enabled'],
                isset($pushReachable[$row['extension']])
            );
            $contacts[] = [
                'id' => $row['id'],
                'extension' => $row['extension'],
                'name' => $row['name'],
                'presence' => $presence,
                'is_favorite' => $row['is_favorite'],
            ];
            $counts['total']++;
            if ($row['is_favorite']) {
                $counts['favorites']++;
            }
            if (isset($counts[$presence])) {
                $counts[$presence]++;
            } else {
                $counts['offline']++;
            }
        }
        return ['contacts' => $contacts, 'counts' => $counts];
    }

    /**
     * Toggle a favorite contact for the user. Returns true when added,
     * false when removed, or null when the target is not an active SIP user.
     */
    public static function toggleFavorite(int $userId, int $targetUserId): ?bool
    {
        if ($userId <= 0 || $targetUserId <= 0) {
            return null;
        }
        $db = static::db();
        $valid = $db->prepare(
            "SELECT 1 FROM sys_users
             WHERE id = ? AND is_active = 1
               AND extension REGEXP '^[0-9]{2,8}$'
               AND COALESCE(extension_type, 'sip') = 'sip'
             LIMIT 1"
        );
        $valid->execute([$targetUserId]);
        if ($valid->fetchColumn() === false) {
            return null;
        }

        $exists = $db->prepare('SELECT id FROM sys_user_favorites WHERE user_id = ? AND target_user_id = ? LIMIT 1');
        $exists->execute([$userId, $targetUserId]);
        if ($exists->fetchColumn() !== false) {
            $db->prepare('DELETE FROM sys_user_favorites WHERE user_id = ? AND target_user_id = ?')
                ->execute([$userId, $targetUserId]);
            return false;
        }

        $db->prepare('INSERT IGNORE INTO sys_user_favorites (user_id, target_user_id) VALUES (?, ?)')
            ->execute([$userId, $targetUserId]);
        return true;
    }

    /**
     * External favorite numbers (phonebook or ad-hoc speed dial) for one user.
     *
     * @return list<array{number: string, label: string}>
     */
    public static function getExternalFavorites(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            $st = static::db()->prepare(
                'SELECT number, label FROM sys_user_favorite_numbers WHERE user_id = ? ORDER BY COALESCE(NULLIF(label, ""), number) ASC'
            );
            $st->execute([$userId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'number' => (string) ($r['number'] ?? ''),
                    'label' => (string) ($r['label'] ?? ''),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Toggle an external phone number in sys_user_favorite_numbers.
     *
     * @return array{is_favorite: bool, number: string, label: string}|null
     */
    public static function toggleExternalFavorite(int $userId, string $number, string $label = ''): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $clean = preg_replace('/[^0-9+*#]/', '', trim($number)) ?? '';
        if (strlen($clean) < 2 || strlen($clean) > 32) {
            return null;
        }
        $cleanLabel = mb_substr(trim($label), 0, 120);
        $db = static::db();
        $exists = $db->prepare('SELECT id FROM sys_user_favorite_numbers WHERE user_id = ? AND number = ? LIMIT 1');
        $exists->execute([$userId, $clean]);
        if ($exists->fetchColumn() !== false) {
            $db->prepare('DELETE FROM sys_user_favorite_numbers WHERE user_id = ? AND number = ?')
                ->execute([$userId, $clean]);
            return ['is_favorite' => false, 'number' => $clean, 'label' => $cleanLabel];
        }
        $db->prepare('INSERT IGNORE INTO sys_user_favorite_numbers (user_id, number, label) VALUES (?, ?, ?)')
            ->execute([$userId, $clean, $cleanLabel]);
        return ['is_favorite' => true, 'number' => $clean, 'label' => $cleanLabel];
    }

    /** @param array<string, mixed> $cols ExtensionService::followMeColumns() */
    public static function updateFollowMe(int $userId, array $cols): void
    {
        $allowed = ['followme_numbers', 'followme_mode', 'followme_ring_time', 'followme_confirm'];
        $filtered = array_intersect_key($cols, array_flip($allowed));
        if ($filtered === []) {
            return;
        }
        $set = implode(', ', array_map(static fn(string $c): string => "{$c} = ?", array_keys($filtered)));
        static::db()->prepare("UPDATE sys_users SET {$set} WHERE id = ?")->execute([...array_values($filtered), $userId]);
    }

    /** Formats active PJSIP UDP/TCP/TLS port summary for the My Phone credentials card. */
    public static function getSipDisplayPort(): string
    {
        try {
            $pjRows = static::db()->query(
                "SELECT keyword, data FROM pjsipsettings WHERE keyword IN ('bindport','tcp_enabled','tcp_bindport','tls_enabled','tls_bindport')"
            )->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
            $udpPort = max(1, min(65535, (int) ($pjRows['bindport'] ?? 5060)));
            $tcpOn = !isset($pjRows['tcp_enabled']) || ($pjRows['tcp_enabled'] !== '0' && strtolower((string) $pjRows['tcp_enabled']) !== 'no');
            $tcpPort = max(1, min(65535, (int) ($pjRows['tcp_bindport'] ?? $udpPort)));
            $tlsOn = !empty($pjRows['tls_enabled']) && strtolower((string) $pjRows['tls_enabled']) !== 'no';
            $tlsPort = max(1, min(65535, (int) ($pjRows['tls_bindport'] ?? 5061)));
            $portParts = [];
            if ($tcpOn && $tcpPort === $udpPort) {
                $portParts[] = $udpPort . ' (UDP/TCP)';
            } else {
                $portParts[] = $udpPort . ' (UDP)';
                if ($tcpOn) {
                    $portParts[] = $tcpPort . ' (TCP)';
                }
            }
            if ($tlsOn) {
                $portParts[] = $tlsPort . ' (TLS)';
            }
            return implode(', ', $portParts);
        } catch (\Throwable $e) {
            return '5060 (UDP/TCP)';
        }
    }
}
