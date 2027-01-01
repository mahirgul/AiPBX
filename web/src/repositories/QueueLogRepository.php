<?php

require_once __DIR__ . '/../core/StoragePath.php';

class QueueLogRepository extends BaseRepository
{
    protected static string $table = 'cc_queue_logs';

    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    public static function agentMap(): array
    {
        return static::db()->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != ''")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function syncLatest(): void
    {
        try {
            static::syncFromAsterisk(static::db());
        } catch (\Throwable $e) {
            error_log('[sync_queue_logs] ' . $e->getMessage());
        }
    }

    /**
     * Copy new rows from Asterisk's live `asteriskqueue` table into `cc_queue_logs`.
     * Uses a MySQL named lock to prevent cron/HTTP races, an index-friendly range scan
     * on `asteriskqueue.time`, and includes `queue_name` in deduplication so multi-queue
     * events in the same second are never dropped.
     *
     * @param ?callable(array<string, mixed>): void $onAbandon optional service-layer callback invoked for each inserted ABANDON event
     */
    public static function syncFromAsterisk(?PDO $db = null, ?callable $onAbandon = null): int
    {
        $db ??= static::db();
        $lockStmt = $db->query("SELECT GET_LOCK('aipbx_sync_queue_logs', 0)");
        $gotLock = $lockStmt ? (int) $lockStmt->fetchColumn() : 0;
        if ($gotLock !== 1) {
            return 0;
        }
        try {
            $maxStmt = $db->query('SELECT IFNULL(MAX(time_id), 0) FROM cc_queue_logs');
            $maxTime = $maxStmt ? (int) $maxStmt->fetchColumn() : 0;
            $sinceStr = $maxTime > 0 ? date('Y-m-d H:i:s', max(0, $maxTime - 60)) : null;

            $chk = $db->prepare(
                'SELECT id FROM cc_queue_logs WHERE time_id = ? AND call_id = ? AND queue_name = ? AND event = ? AND agent = ? LIMIT 1'
            );
            $stmt = $db->prepare(
                'INSERT INTO cc_queue_logs
                (time_id, created_at, call_id, queue_name, agent, event, data1, data2, data3, data4, data5)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $batchSize = 5000;
            $stmtBatch = $sinceStr !== null
                ? $db->prepare(
                    "SELECT id, time, callid, queuename, agent, event, data1, data2, data3, data4, data5
                     FROM asteriskqueue
                     WHERE time >= ? AND id > ?
                     ORDER BY id ASC
                     LIMIT {$batchSize}"
                )
                : $db->prepare(
                    "SELECT id, time, callid, queuename, agent, event, data1, data2, data3, data4, data5
                     FROM asteriskqueue
                     WHERE id > ?
                     ORDER BY id ASC
                     LIMIT {$batchSize}"
                );

            $inserted = 0;
            $lastId = 0;
            do {
                if ($sinceStr !== null) {
                    $stmtBatch->execute([$sinceStr, $lastId]);
                } else {
                    $stmtBatch->execute([$lastId]);
                }
                $rows = $stmtBatch->fetchAll(PDO::FETCH_ASSOC);
                if (empty($rows)) {
                    break;
                }

                foreach ($rows as $r) {
                    $lastId = max($lastId, (int) ($r['id'] ?? 0));
                    $ts = (int) strtotime(substr((string) ($r['time'] ?? ''), 0, 19));
                    if ($ts <= 0) {
                        continue;
                    }
                    $callId = trim((string) ($r['callid'] ?? ''));
                    $queueName = trim((string) ($r['queuename'] ?? ''));
                    $agent = trim((string) ($r['agent'] ?? ''));
                    $event = trim((string) ($r['event'] ?? ''));

                    $chk->execute([$ts, $callId, $queueName, $event, $agent]);
                    if ($chk->fetchColumn()) {
                        continue;
                    }

                    $stmt->execute([
                        $ts,
                        date('Y-m-d H:i:s', $ts),
                        $callId,
                        $queueName,
                        $agent,
                        $event,
                        trim((string) ($r['data1'] ?? '')),
                        trim((string) ($r['data2'] ?? '')),
                        trim((string) ($r['data3'] ?? '')),
                        trim((string) ($r['data4'] ?? '')),
                        trim((string) ($r['data5'] ?? '')),
                    ]);

                    if ($event === 'ABANDON' && $onAbandon !== null) {
                        try {
                            $onAbandon([
                                'queue_name'   => $queueName,
                                'call_id'      => $callId,
                                'position'     => (int) trim((string) ($r['data1'] ?? '0')),
                                'orig_pos'     => (int) trim((string) ($r['data2'] ?? '0')),
                                'wait_seconds' => (int) trim((string) ($r['data3'] ?? '0')),
                            ]);
                        } catch (\Throwable $e) {
                        }
                    }
                    $inserted++;
                }
            } while (count($rows) === $batchSize);

            return $inserted;
        } finally {
            $db->query("SELECT RELEASE_LOCK('aipbx_sync_queue_logs')");
        }
    }

    /**
     * Branches the search method by view mode:
     * - 'grouped': joins the call legs by call_id into a call journey.
     * - 'raw': lists the raw Asterisk event logs line by line.
     */
    public static function searchAndParse(int $startTs, int $endTs, string $eventFilter, string $agentFilter, string $searchQuery, array $agentMap, string $viewMode = 'grouped', int $current_page = 1, int $boyut = 50, string $queueFilter = ''): array
    {
        if ($viewMode === 'raw') {
            return static::searchRaw($startTs, $endTs, $eventFilter, $agentFilter, $searchQuery, $agentMap, $current_page, $boyut, $queueFilter);
        }
        return static::searchGrouped($startTs, $endTs, $eventFilter, $agentFilter, $searchQuery, $agentMap, $current_page, $boyut, $queueFilter);
    }

    /**
     * Grouped call list (by call_id).
     * 1 queue call = 1 row (with an expandable call journey / timeline).
     */
    public static function searchGrouped(int $startTs, int $endTs, string $eventFilter, string $agentFilter, string $searchQuery, array $agentMap, int $current_page = 1, int $boyut = 50, string $queueFilter = ''): array
    {
        $db = static::db();

        $where = " WHERE call_id != 'NONE' AND call_id != ''";
        $params = [];

        if ($startTs > 0) {
            $where .= " AND time_id >= ?";
            $params[] = $startTs;
        }
        if ($endTs > 0) {
            $where .= " AND time_id <= ?";
            $params[] = $endTs;
        }
        if ($queueFilter !== '') {
            $where .= " AND queue_name = ?";
            $params[] = $queueFilter;
        }
        if (!empty($eventFilter)) {
            $where .= " AND event = ?";
            $params[] = $eventFilter;
        }
        if (!empty($agentFilter)) {
            $where .= " AND (agent = ? OR agent LIKE ?)";
            $params[] = $agentFilter;
            $params[] = '%' . self::escapeLike($agentFilter) . '%';
        }
        if (!empty($searchQuery)) {
            $where .= " AND (call_id LIKE ? OR queue_name LIKE ? OR agent LIKE ? OR data1 LIKE ? OR data2 LIKE ?)";
            $escapedSearch = '%' . self::escapeLike($searchQuery) . '%';
            for ($i = 0; $i < 5; $i++) {
                $params[] = $escapedSearch;
            }
        }

        // Count the unique calls (call_id)
        $countSql = "SELECT COUNT(DISTINCT call_id) FROM cc_queue_logs" . $where;
        $countStmt = $db->prepare($countSql);
        $countStmt->execute($params);
        $totalCalls = (int)$countStmt->fetchColumn();

        // Statistics (over all rows in the filtered range)
        $stats = self::calculateStats($startTs, $endTs, $eventFilter, $agentFilter, $searchQuery, $queueFilter);

        if ($totalCalls === 0) {
            return array_merge(['view_mode' => 'grouped', 'logs' => [], 'total' => 0], $stats);
        }

        // Pick the most recent calls (call_id) matching the filters (paged)
        $offset = max(0, ($current_page - 1) * $boyut);
        $sqlCalls = "SELECT call_id, MIN(time_id) AS first_ts, MAX(time_id) AS last_ts, MAX(queue_name) AS q_name 
                     FROM cc_queue_logs"
                  . $where
                  . " GROUP BY call_id ORDER BY first_ts DESC LIMIT " . (int)$boyut . " OFFSET " . (int)$offset;

        $stmtCalls = $db->prepare($sqlCalls);
        $stmtCalls->execute($params);
        $callRows = $stmtCalls->fetchAll(PDO::FETCH_ASSOC);

        if (empty($callRows)) {
            return array_merge(['view_mode' => 'grouped', 'logs' => [], 'total' => $totalCalls], $stats);
        }

        $callIds = array_values(array_unique(array_map('strval', array_column($callRows, 'call_id'))));

        // Fetch ALL events of the selected calls in safe chunks (avoids >65,535 placeholders on large exports)
        $eventsByCall = [];
        foreach (array_chunk($callIds, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $sqlEvents = "SELECT id, time_id, created_at, call_id, queue_name, agent, event, data1, data2, data3, data4, data5 
                          FROM cc_queue_logs 
                          WHERE call_id IN ($placeholders) 
                          ORDER BY time_id ASC, id ASC";
            $stmtEvents = $db->prepare($sqlEvents);
            $stmtEvents->execute($chunk);
            foreach ($stmtEvents->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                $eventsByCall[$ev['call_id']][] = $ev;
            }
        }

        // Match recordings (userfield) from the Asterisk CDR table in chunks
        $recordingsMap = [];
        try {
            foreach (array_chunk($callIds, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $sqlCdr = "SELECT uniqueid, linkedid, userfield, id FROM asteriskcdr 
                           WHERE (uniqueid IN ($placeholders) OR linkedid IN ($placeholders)) 
                             AND userfield IS NOT NULL AND userfield != ''";
                $stmtCdr = $db->prepare($sqlCdr);
                $stmtCdr->execute(array_merge($chunk, $chunk));
                foreach ($stmtCdr->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                    if (!empty($cr['uniqueid'])) $recordingsMap[$cr['uniqueid']] = $cr;
                    if (!empty($cr['linkedid'])) $recordingsMap[$cr['linkedid']] = $cr;
                }
            }
        } catch (\Throwable $e) {
            // fallback
        }

        $groupedCalls = [];
        foreach ($callRows as $cRow) {
            $cid = $cRow['call_id'];
            $evList = $eventsByCall[$cid] ?? [];
            if (empty($evList)) continue;

            $queueName = $cRow['q_name'] ?? '';
            $callerNum = '';
            $status = 'INQUEUE';
            $answeringAgent = '';
            $answeringAgentExt = '';
            $answeringAgentName = '';
            $holdTime = 0;
            $talkTime = 0;
            $ringNoAnswerCount = 0;

            $journeySteps = [];
            foreach ($evList as $ev) {
                $evName = $ev['event'];
                $evTs = (int)$ev['time_id'];
                $evAgent = $ev['agent'] ?? '';
                if ((empty($queueName) || $queueName === 'NONE') && !empty($ev['queue_name']) && $ev['queue_name'] !== 'NONE') {
                    $queueName = $ev['queue_name'];
                }

                // Extract the agent's extension (Local/1001@..., PJSIP/1001, or Agent 1001)
                $agentExt = '';
                if (preg_match('/(?:Local|PJSIP)\/([0-9]+)/i', $evAgent, $m)) {
                    $agentExt = $m[1];
                } else {
                    $agentExt = preg_replace('/[^0-9]/', '', $evAgent);
                }
                $agentName = $agentMap[$agentExt] ?? ($evAgent !== 'NONE' ? $evAgent : '');

                // Find the caller's number
                if ($evName === 'ENTERQUEUE') {
                    if (!empty($ev['data2'])) $callerNum = $ev['data2'];
                }

                if ($evName === 'RINGNOANSWER') {
                    $ringNoAnswerCount++;
                }

                if ($evName === 'CONNECT') {
                    $status = 'CONNECTED';
                    $holdTime = (int)($ev['data1'] ?? 0);
                    $answeringAgent = $evAgent;
                    $answeringAgentExt = $agentExt;
                    $answeringAgentName = $agentName;
                }

                if ($evName === 'COMPLETECALLER' || $evName === 'COMPLETEAGENT') {
                    $status = 'CONNECTED';
                    $talkTime = (int)($ev['data2'] ?? 0);
                    if ($holdTime <= 0 && !empty($ev['data1'])) {
                        $holdTime = (int)$ev['data1'];
                    }
                    if (empty($answeringAgent)) {
                        $answeringAgent = $evAgent;
                        $answeringAgentExt = $agentExt;
                        $answeringAgentName = $agentName;
                    }
                }

                if ($evName === 'ABANDON') {
                    if ($status !== 'CONNECTED') {
                        $status = 'ABANDON';
                        $holdTime = (int)($ev['data3'] ?? 0);
                    }
                }

                if ($evName === 'EXITWITHTIMEOUT') {
                    if ($status !== 'CONNECTED') {
                        $status = 'TIMEOUT';
                        $holdTime = (int)($ev['data3'] ?? 0);
                    }
                }

                if ($evName === 'EXITEMPTY') {
                    if ($status !== 'CONNECTED') $status = 'EXITEMPTY';
                }

                if ($evName === 'EXITWITHKEY') {
                    if ($status !== 'CONNECTED') $status = 'KEY';
                }

                // Format the step detail
                $stepInfo = static::formatStepInfo($ev, $agentExt, $agentName);
                $journeySteps[] = [
                    'id' => $ev['id'],
                    'timestamp' => $evTs,
                    'time' => formatTime($evTs, true),
                    'datetime' => formatDateTime($evTs, true),
                    'event' => $evName,
                    'agent' => $evAgent,
                    'agent_ext' => $agentExt,
                    'agent_name' => $agentName,
                    'icon' => $stepInfo['icon'],
                    'badge' => $stepInfo['badge'],
                    'node_color' => $stepInfo['node_color'],
                    'title' => $stepInfo['title'],
                    'detail' => $stepInfo['detail'],
                    'data1' => $ev['data1'],
                    'data2' => $ev['data2'],
                    'data3' => $ev['data3'],
                    'data4' => $ev['data4'],
                ];
            }

            // Status label and badge
            $statusBadge = static::getStatusBadge($status);

            // Recording check
            $rec = $recordingsMap[$cid] ?? null;
            $recordingPath = '';
            $cdrId = 0;
            if ($rec && !empty($rec['userfield'])) {
                $recordingPath = $rec['userfield'];
                $cdrId = (int)$rec['id'];
            }

            $groupedCalls[] = [
                'call_id' => $cid,
                'start_ts' => (int)$cRow['first_ts'],
                'datetime' => formatDateTime((int)$cRow['first_ts'], true),
                'queue_name' => $queueName ?: '-',
                'caller_num' => $callerNum ?: '-',
                'status' => $status,
                'status_label' => $statusBadge['label'],
                'status_badge' => $statusBadge['class'],
                'agent_ext' => $answeringAgentExt,
                'agent_name' => $answeringAgentName,
                'agent' => $answeringAgent,
                'hold_sec' => $holdTime,
                'talk_sec' => $talkTime,
                'total_sec' => $holdTime + $talkTime,
                'ring_no_answer_count' => $ringNoAnswerCount,
                'steps_count' => count($journeySteps),
                'steps' => $journeySteps,
                'recording_path' => $recordingPath,
                'has_recording' => ($recordingPath !== '' && (StoragePath::isRemote($recordingPath) || file_exists($recordingPath))),
                'cdr_id' => $cdrId,
            ];
        }

        return array_merge([
            'view_mode' => 'grouped',
            'logs' => $groupedCalls,
            'total' => $totalCalls,
        ], $stats);
    }

    /**
     * Raw (un-grouped) Asterisk queue log list.
     */
    public static function searchRaw(int $startTs, int $endTs, string $eventFilter, string $agentFilter, string $searchQuery, array $agentMap, int $current_page = 1, int $boyut = 50, string $queueFilter = ''): array
    {
        $sqlWhere = " WHERE 1=1";
        $params = [];

        if ($startTs > 0) {
            $sqlWhere .= " AND time_id >= ?";
            $params[] = $startTs;
        }
        if ($endTs > 0) {
            $sqlWhere .= " AND time_id <= ?";
            $params[] = $endTs;
        }
        if ($queueFilter !== '') {
            $sqlWhere .= " AND queue_name = ?";
            $params[] = $queueFilter;
        }
        if (!empty($eventFilter)) {
            $sqlWhere .= " AND event = ?";
            $params[] = $eventFilter;
        }
        if (!empty($agentFilter)) {
            $sqlWhere .= " AND (agent = ? OR agent LIKE ?)";
            $params[] = $agentFilter;
            $params[] = '%' . self::escapeLike($agentFilter) . '%';
        }
        if (!empty($searchQuery)) {
            $sqlWhere .= " AND (call_id LIKE ? OR queue_name LIKE ? OR agent LIKE ? OR data1 LIKE ? OR data2 LIKE ?)";
            $escapedSearch = '%' . self::escapeLike($searchQuery) . '%';
            for ($i = 0; $i < 5; $i++) {
                $params[] = $escapedSearch;
            }
        }

        // Count the total raw records
        $countSql = "SELECT COUNT(*) FROM cc_queue_logs" . $sqlWhere;
        $countStmt = static::db()->prepare($countSql);
        $countStmt->execute($params);
        $totalRaw = (int)$countStmt->fetchColumn();

        $stats = self::calculateStats($startTs, $endTs, $eventFilter, $agentFilter, $searchQuery, $queueFilter);

        if ($totalRaw === 0) {
            return array_merge(['view_mode' => 'raw', 'logs' => [], 'total' => 0], $stats);
        }

        $offset = max(0, ($current_page - 1) * $boyut);
        $sql = "SELECT id, time_id, created_at, call_id, queue_name, agent, event, data1, data2, data3, data4 FROM cc_queue_logs"
             . $sqlWhere
             . " ORDER BY time_id DESC, id DESC LIMIT " . (int)$boyut . " OFFSET " . (int)$offset;

        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $parsed_logs = [];
        foreach ($rows as $row) {
            $ts = intval($row['time_id']);
            $agent = $row['agent'] ?? '';

            $agent_ext = '';
            if (preg_match('/PJSIP\/([0-9]+)/i', $agent, $m)) {
                $agent_ext = $m[1];
            } else {
                $agent_ext = preg_replace('/[^0-9]/', '', $agent);
            }

            $parsed_logs[] = [
                'id' => $row['id'],
                'timestamp' => $ts,
                'datetime' => formatDateTime($ts, true),
                'call_id' => $row['call_id'] ?? '',
                'queue_name' => $row['queue_name'] ?? '',
                'agent' => $agent,
                'agent_ext' => $agent_ext,
                'agent_name' => $agentMap[$agent_ext] ?? ($agent !== 'NONE' ? $agent : '-'),
                'event' => $row['event'] ?? '',
                'data1' => $row['data1'] ?? '',
                'data2' => $row['data2'] ?? '',
                'data3' => $row['data3'] ?? '',
                'data4' => $row['data4'] ?? '',
            ];
        }

        return array_merge([
            'view_mode' => 'raw',
            'logs' => $parsed_logs,
            'total' => $totalRaw,
        ], $stats);
    }

    /**
     * Computes the statistics counters with one fast SQL query.
     */
    private static function calculateStats(int $startTs, int $endTs, string $eventFilter, string $agentFilter, string $searchQuery, string $queueFilter = ''): array
    {
        $sql = "SELECT 
            SUM(event = 'ENTERQUEUE') AS total_enter,
            SUM(event = 'CONNECT') AS connected,
            SUM(event = 'ABANDON') AS abandon,
            SUM(event = 'RINGNOANSWER') AS ring_no_answer,
            SUM(CASE WHEN event = 'CONNECT' THEN CAST(data1 AS UNSIGNED) ELSE 0 END) AS total_holdtime,
            SUM(CASE WHEN event IN ('COMPLETECALLER', 'COMPLETEAGENT') THEN CAST(data2 AS UNSIGNED) ELSE 0 END) AS total_talktime
            FROM cc_queue_logs WHERE 1=1";

        $params = [];
        if ($startTs > 0) {
            $sql .= " AND time_id >= ?";
            $params[] = $startTs;
        }
        if ($endTs > 0) {
            $sql .= " AND time_id <= ?";
            $params[] = $endTs;
        }
        if ($queueFilter !== '') {
            $sql .= " AND queue_name = ?";
            $params[] = $queueFilter;
        }
        if (!empty($eventFilter)) {
            $sql .= " AND event = ?";
            $params[] = $eventFilter;
        }
        if (!empty($agentFilter)) {
            $sql .= " AND (agent = ? OR agent LIKE ?)";
            $params[] = $agentFilter;
            $params[] = '%' . self::escapeLike($agentFilter) . '%';
        }
        if (!empty($searchQuery)) {
            $sql .= " AND (call_id LIKE ? OR queue_name LIKE ? OR agent LIKE ? OR data1 LIKE ? OR data2 LIKE ?)";
            $escapedSearch = '%' . self::escapeLike($searchQuery) . '%';
            for ($i = 0; $i < 5; $i++) {
                $params[] = $escapedSearch;
            }
        }

        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalEnter = (int)($row['total_enter'] ?? 0);
        $connected = (int)($row['connected'] ?? 0);
        $abandon = (int)($row['abandon'] ?? 0);
        $ringNoAnswer = (int)($row['ring_no_answer'] ?? 0);
        $totalHold = (int)($row['total_holdtime'] ?? 0);
        $totalTalk = (int)($row['total_talktime'] ?? 0);

        $avgHold = $connected > 0 ? round($totalHold / $connected, 1) : 0;
        $avgTalk = $connected > 0 ? round($totalTalk / $connected, 1) : 0;

        return [
            'stat_total_enter' => $totalEnter,
            'stat_connected' => $connected,
            'stat_abandon' => $abandon,
            'stat_ring_no_answer' => $ringNoAnswer,
            'avg_holdtime' => $avgHold,
            'avg_talktime' => $avgTalk,
        ];
    }

    /**
     * Formats every step of the call journey with descriptive visual elements.
     */
    public static function formatStepInfo(array $ev, string $agentExt, string $agentName): array
    {
        $event = $ev['event'] ?? '';
        $d1 = htmlspecialchars($ev['data1'] ?? '');
        $d2 = htmlspecialchars($ev['data2'] ?? '');
        $d3 = htmlspecialchars($ev['data3'] ?? '');
        $d4 = htmlspecialchars($ev['data4'] ?? '');

        $agentDisplay = !empty($agentExt) 
            ? htmlspecialchars(!empty($agentName) ? "{$agentExt} ({$agentName})" : $agentExt)
            : (($ev['agent'] ?? '') !== 'NONE' ? htmlspecialchars($ev['agent'] ?? '') : '');

        switch ($event) {
            case 'ENTERQUEUE':
                return [
                    'icon' => 'fa-sign-in-alt',
                    'badge' => 'badge-info',
                    'node_color' => 'var(--primary)',
                    'title' => t('queue_logs.step_enterqueue'),
                    'detail' => (!empty($d2) ? t('queue_logs.detail_caller_number') . ": <strong>{$d2}</strong>" : '')
                             . (!empty($d3) ? " • " . t('queue_logs.detail_queue_pos') . ": <strong>#{$d3}</strong>" : ''),
                ];
            case 'RINGNOANSWER':
                $ringSec = round((float)$d1 / 1000, 1);
                if ($ringSec < 1 && (int)$d1 > 0) $ringSec = (int)$d1;
                return [
                    'icon' => 'fa-bell-slash',
                    'badge' => 'badge-warning',
                    'node_color' => 'var(--warning)',
                    'title' => t('queue_logs.step_ringnoanswer'),
                    'detail' => (!empty($agentDisplay) ? t('queue_logs.col_agent') . ": <strong>{$agentDisplay}</strong>" : '')
                             . ($ringSec > 0 ? " • " . sprintf(t('queue_logs.detail_ring_sec'), $ringSec) : ''),
                ];
            case 'CONNECT':
                return [
                    'icon' => 'fa-headset',
                    'badge' => 'badge-success',
                    'node_color' => 'var(--success)',
                    'title' => t('queue_logs.step_connect'),
                    'detail' => (!empty($agentDisplay) ? t('queue_logs.col_agent') . ": <strong>{$agentDisplay}</strong>" : '')
                             . (!empty($d1) ? " • " . t('queue_logs.detail_wait_time') . ": <strong>{$d1} " . t('common.sec_short') . "</strong>" : '')
                             . (!empty($d3) ? " • " . t('queue_logs.detail_ring') . ": {$d3} " . t('common.sec_short') . "" : ''),
                ];
            case 'COMPLETECALLER':
                return [
                    'icon' => 'fa-phone-slash',
                    'badge' => 'badge-success',
                    'node_color' => 'var(--success)',
                    'title' => t('queue_logs.step_completecaller'),
                    'detail' => (!empty($d2) ? t('queue_logs.detail_talk_time') . ": <strong>{$d2} " . t('common.sec_short') . "</strong>" : '')
                             . (!empty($d1) ? " • " . t('queue_logs.detail_wait') . ": {$d1} " . t('common.sec_short') . "" : '')
                             . (!empty($agentDisplay) ? " • " . t('queue_logs.col_agent') . ": {$agentDisplay}" : ''),
                ];
            case 'COMPLETEAGENT':
                return [
                    'icon' => 'fa-user-check',
                    'badge' => 'badge-success',
                    'node_color' => 'var(--success)',
                    'title' => t('queue_logs.step_completeagent'),
                    'detail' => (!empty($d2) ? t('queue_logs.detail_talk_time') . ": <strong>{$d2} " . t('common.sec_short') . "</strong>" : '')
                             . (!empty($d1) ? " • " . t('queue_logs.detail_wait') . ": {$d1} " . t('common.sec_short') . "" : '')
                             . (!empty($agentDisplay) ? " • " . t('queue_logs.col_agent') . ": {$agentDisplay}" : ''),
                ];
            case 'ABANDON':
                return [
                    'icon' => 'fa-phone-slash',
                    'badge' => 'badge-danger',
                    'node_color' => 'var(--danger)',
                    'title' => t('queue_logs.step_abandon'),
                    'detail' => (!empty($d3) ? t('queue_logs.detail_wait_time') . ": <strong>{$d3} " . t('common.sec_short') . "</strong>" : '')
                             . (!empty($d1) ? " • " . t('queue_logs.detail_abandoned_pos') . ": #{$d1}" : ''),
                ];
            case 'EXITWITHTIMEOUT':
                return [
                    'icon' => 'fa-hourglass-end',
                    'badge' => 'badge-warning',
                    'node_color' => 'var(--warning)',
                    'title' => t('queue_logs.step_timeout'),
                    'detail' => (!empty($d3) ? t('queue_logs.detail_wait_time') . ": <strong>{$d3} " . t('common.sec_short') . "</strong>" : '')
                             . (!empty($d1) ? " • " . t('queue_logs.detail_queue_pos') . ": #{$d1}" : ''),
                ];
            case 'EXITEMPTY':
                return [
                    'icon' => 'fa-users-slash',
                    'badge' => 'badge-secondary',
                    'node_color' => 'var(--text-muted)',
                    'title' => t('queue_logs.step_empty'),
                    'detail' => t('queue_logs.detail_empty_desc'),
                ];
            case 'EXITWITHKEY':
                return [
                    'icon' => 'fa-keyboard',
                    'badge' => 'badge-info',
                    'node_color' => 'var(--info)',
                    'title' => t('queue_logs.step_key'),
                    'detail' => t('queue_logs.detail_pressed_key') . ": <strong>{$d1}</strong> • " . t('queue_logs.detail_queue_pos') . ": #{$d2}",
                ];
            case 'BLINDTRANSFER':
            case 'ATTENDEDTRANSFER':
                return [
                    'icon' => 'fa-random',
                    'badge' => 'badge-info',
                    'node_color' => 'var(--info)',
                    'title' => t('queue_logs.step_transfer'),
                    'detail' => "{$d1} → {$d2}",
                ];
            default:
                return [
                    'icon' => 'fa-info-circle',
                    'badge' => 'badge-secondary',
                    'node_color' => 'var(--text-muted)',
                    'title' => htmlspecialchars($event),
                    'detail' => trim("{$d1} {$d2} {$d3} {$d4}"),
                ];
        }
    }

    /**
     * Decides the call status badge.
     */
    public static function getStatusBadge(string $status): array
    {
        switch ($status) {
            case 'CONNECTED':
                return ['label' => t('queue_logs.status_connected'), 'class' => 'badge-success'];
            case 'ABANDON':
                return ['label' => t('queue_logs.status_abandon'), 'class' => 'badge-danger'];
            case 'TIMEOUT':
                return ['label' => t('queue_logs.status_timeout'), 'class' => 'badge-warning'];
            case 'EXITEMPTY':
                return ['label' => t('queue_logs.status_empty'), 'class' => 'badge-secondary'];
            case 'KEY':
                return ['label' => t('queue_logs.status_key'), 'class' => 'badge-info'];
            default:
                return ['label' => t('queue_logs.status_inqueue'), 'class' => 'badge-warning'];
        }
    }
}
