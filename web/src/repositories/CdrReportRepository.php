<?php
require_once __DIR__ . '/../services/CdrCallAnalyzer.php';

class CdrReportRepository extends BaseRepository
{
    protected static string $table = 'cdrs';

    /** Records per page. */
    public const PAGE_SIZE = 50;

    public static function hasCdrAiTable(): bool
    {
        try {
            return static::db()->query("SHOW TABLES LIKE 'cdr_ai'")->fetchColumn() !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function agentsForFilter(): array
    {
        return static::db()->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' ORDER BY extension ASC")->fetchAll();
    }

    protected static ?array $lookupMaps = null;
    protected static ?array $aiAppMap = null;

    public static function resetLookupMaps(): void
    {
        static::$lookupMaps = null;
        static::$aiAppMap = null;
    }

    public static function hasAiAppsTable(): bool
    {
        try {
            return static::db()->query("SHOW TABLES LIKE 'pbx_ai_apps'")->fetchColumn() !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array<string, array{title: string, number: string}> */
    protected static function aiAppMap(): array
    {
        if (static::$aiAppMap !== null) {
            return static::$aiAppMap;
        }
        $map = [];
        try {
            $rows = static::db()->query("SELECT id, title, internal_number FROM pbx_ai_apps")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $a) {
                $map[(string) $a['id']] = [
                    'title' => (string) $a['title'],
                    'number' => (string) ($a['internal_number'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            // table absent in minimal schemas
        }
        return static::$aiAppMap = $map;
    }

    /**
     * Loads the user and DID maps into memory (for fast O(1) lookups).
     */
    protected static function getLookupMaps(): array
    {
        if (static::$lookupMaps !== null) {
            return static::$lookupMaps;
        }

        $userMap = [];
        try {
            $users = static::db()->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != ''")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($users as $u) {
                $userMap[$u['extension']] = $u['full_name'];
            }
        } catch (\Throwable $e) {
            // fallback
        }

        $didMap = [];
        try {
            $dids = static::db()->query("SELECT did_number, title FROM pbx_dids WHERE did_number IS NOT NULL AND did_number != ''")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($dids as $d) {
                $didMap[$d['did_number']] = $d['title'];
            }
        } catch (\Throwable $e) {
            // fallback
        }
        try {
            $widgets = static::db()->query("SELECT number, name FROM pbx_web_widgets WHERE number IS NOT NULL AND number != ''")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($widgets as $w) {
                if (!isset($didMap[$w['number']])) {
                    $didMap[$w['number']] = $w['name'];
                }
            }
        } catch (\Throwable $e) {
            // web widgets table optional
        }

        return static::$lookupMaps = [$userMap, $didMap];
    }

    /**
     * Builds the filter conditions and parameters (for raw mode).
     */
    private static function conditions(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, string $deviceFilter = ''): array
    {
        $sql = " FROM cdrs c LEFT JOIN callcenter_notes n ON n.call_id = c.call_id WHERE 1=1";
        $params = [];

        if (!$canViewAll) {
            if (trim($userExt) === '') {
                $sql .= " AND 1=0";
            } else {
                $sql .= " AND (c.agent_extension = ? OR c.caller_num = ?)";
                $params[] = $userExt;
                $params[] = $userExt;
            }
        }
        if ($startTs && $endTs) {
            $sql .= " AND c.start_time >= ? AND c.start_time <= ?";
            $params[] = $startTs;
            $params[] = $endTs;
        }
        if (!empty($statusFilter)) {
            $sql .= " AND c.status = ?";
            $params[] = $statusFilter;
        }
        if (!empty($agentFilter)) {
            $sql .= " AND c.agent_extension = ?";
            $params[] = $agentFilter;
        }
        if (!empty($deviceFilter)) {
            $sql .= " AND c.device_type = ?";
            $params[] = $deviceFilter;
        }
        if (!empty($searchQuery)) {
            $likeSearch = '%' . addcslashes($searchQuery, '%_\\') . '%';
            $aiSql = '';
            $aiParams = [];
            if (static::hasCdrAiTable()) {
                $aiSql = " OR EXISTS (SELECT 1 FROM cdr_ai ca WHERE (ca.cdr_id = c.id OR (ca.call_id != '' AND ca.call_id = c.call_id)) AND (ca.transcript LIKE ? OR ca.summary LIKE ?))";
                $aiParams = [$likeSearch, $likeSearch];
            }
            $sql .= " AND (c.caller_num LIKE ? OR c.agent_extension LIKE ? OR c.agent_name LIKE ? OR c.call_id LIKE ? OR n.customer_name LIKE ? OR n.phone LIKE ? OR n.disposition LIKE ? OR n.notes LIKE ?{$aiSql})";
            for ($i = 0; $i < 8; $i++) {
                $params[] = $likeSearch;
            }
            array_push($params, ...$aiParams);
        }
        return [$sql, $params];
    }

    /**
     * Branches the search method by view mode.
     */
    public static function search(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, int $current_page = 1, int $boyut = self::PAGE_SIZE, string $deviceFilter = '', string $viewMode = 'grouped', string $directionFilter = '', string $trunkFilter = ''): array
    {
        if ($viewMode === 'raw') {
            return static::searchRaw($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $current_page, $boyut, $deviceFilter);
        }
        return static::searchGrouped($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $current_page, $boyut, $deviceFilter, $directionFilter, $trunkFilter);
    }

    /**
     * Raw (un-grouped) CDR list.
     */
    public static function searchRaw(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, int $current_page = 1, int $boyut = self::PAGE_SIZE, string $deviceFilter = ''): array
    {
        [$where, $params] = self::conditions($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $deviceFilter);

        $current_page = max(1, $current_page);
        $boyut = max(1, $boyut);
        $offset = ($current_page - 1) * $boyut;

        $sql = "SELECT c.id, c.call_id, c.caller_num, c.queue_name, c.agent_extension, c.agent_name, c.start_time, c.answer_time, c.end_time, c.duration, c.billsec, c.ring_sec, c.status, c.device_type, c.channel, c.dstchannel, c.recording_path,
                       n.customer_name AS note_customer_name, n.phone AS note_phone, n.disposition AS note_disposition, n.notes AS note_text"
             . $where
             . " ORDER BY c.start_time DESC LIMIT " . $boyut . " OFFSET " . $offset;

        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['total_legs'] = 1;
            $r['legs'] = [];
            // The call-center table has no channel data: only caller and agent are known.
            $r['flow'] = null;
        }
        return $rows;
    }

    /** Trunk names and titles (pbx_trunks + pbx_web_widgets) for the filter and for labelling channels. */
    public static function trunkTitles(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            try {
                foreach (static::db()->query("SELECT trunk_name, title FROM pbx_trunks ORDER BY title")->fetchAll(PDO::FETCH_ASSOC) as $t) {
                    $map[$t['trunk_name']] = $t['title'] !== '' ? $t['title'] : $t['trunk_name'];
                }
            } catch (\Throwable $e) {
                // no trunk table: channel names are shown as they are
            }
            try {
                foreach (static::db()->query("SELECT id, name FROM pbx_web_widgets ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $w) {
                    $key = 'widget-' . (int) $w['id'];
                    $map[$key] = trim((string) $w['name']) !== '' ? (string) $w['name'] : $key;
                }
            } catch (\Throwable $e) {
                // web widgets table optional
            }
        }
        return $map;
    }

    /** Queue names as configured (pbx_queues.title) for the route column. */
    protected static function queueTitles(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            try {
                foreach (static::db()->query("SELECT queue_name, title FROM pbx_queues")->fetchAll(PDO::FETCH_ASSOC) as $q) {
                    if ($q['title'] !== '') {
                        $map[$q['queue_name']] = $q['title'];
                    }
                }
            } catch (\Throwable $e) {
                // keep technical names
            }
        }
        return $map;
    }

    /**
     * Translates system CDR route / queue labels into the user's active language.
     * Handles both standardized keys and legacy SQL view strings.
     */
    public static function formatRouteLabel(?string $label): string
    {
        if ($label === null || $label === '') {
            return '';
        }
        return match ($label) {
            'fax_in', 'Gelen Faks' => t('cdr_reports.leg_fax_in'),
            'fax_out', 'Giden Faks' => t('cdr_reports.leg_fax_out'),
            'internal', 'Dahili Görüşme' => t('cdr_reports.dir_internal'),
            'queue_call', 'Kuyruk Çağrısı' => t('cdr_reports.queue'),
            default => str_starts_with($label, 'Gelen Rota: ')
                ? (t('sidebar.item_did_routes') . ': ' . substr($label, 12))
                : (str_starts_with($label, 'did:')
                    ? (t('sidebar.item_did_routes') . ': ' . substr($label, 4))
                    : $label),
        };
    }

    public static function analyzer(): CdrCallAnalyzer
    {
        [$userMap] = static::getLookupMaps();
        return new CdrCallAnalyzer(static::trunkTitles(), $userMap, static::aiAppMap());
    }

    /**
     * One row per call (legs grouped by linkedid), with what the direction
     * and trunk filters need. Used by both the list and the summary so they
     * always count the same calls.
     *
     * @return array{0: string, 1: array}
     */
    protected static function groupedCallsSql(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, string $deviceFilter, string $directionFilter, string $trunkFilter, bool $includeDetails = true): array
    {
        $where = " WHERE 1=1";
        $params = [];

        if (!$canViewAll) {
            if (trim($userExt) === '') {
                $where .= " AND 1=0";
            } else {
                $extLike = 'PJSIP/' . addcslashes($userExt, '%_\\') . '-%';
                $where .= " AND (c.src = ? OR c.dst = ? OR c.accountcode = ? OR c.dstchannel LIKE ? OR c.channel LIKE ?)";
                array_push($params, $userExt, $userExt, $userExt, $extLike, $extLike);
            }
        }
        if ($startTs && $endTs) {
            $where .= " AND c.calldate >= ? AND c.calldate <= ?";
            array_push($params, $startTs, $endTs);
        }
        if (!empty($agentFilter)) {
            $agEsc = addcslashes($agentFilter, '%_\\');
            $where .= " AND (c.dst = ? OR c.src = ? OR c.accountcode = ? OR c.dstchannel LIKE ? OR c.channel LIKE ? OR c.dstchannel LIKE ?)";
            array_push($params, $agentFilter, $agentFilter, $agentFilter, "PJSIP/{$agEsc}-%", "PJSIP/{$agEsc}-%", "Local/{$agEsc}@%");
        }
        if (!empty($deviceFilter)) {
            $devLike = '%-' . addcslashes($deviceFilter, '%_\\') . '%';
            $where .= " AND (c.dstchannel LIKE ? OR c.channel LIKE ?)";
            array_push($params, $devLike, $devLike);
        }
        if (!empty($searchQuery)) {
            $likeSearch = '%' . addcslashes($searchQuery, '%_\\') . '%';
            $aiSql = '';
            $aiParams = [];
            if (static::hasCdrAiTable()) {
                $aiSql .= " OR EXISTS (SELECT 1 FROM cdr_ai ca WHERE (ca.cdr_id = c.id OR (ca.call_id != '' AND (ca.call_id = c.uniqueid OR ca.call_id = c.linkedid))) AND (ca.transcript LIKE ? OR ca.summary LIKE ?))";
                array_push($aiParams, $likeSearch, $likeSearch);
            }
            if (static::hasAiAppsTable()) {
                $aiSql .= " OR EXISTS (SELECT 1 FROM pbx_ai_apps a WHERE c.dcontext = CONCAT('aipbx-ai-app-', a.id) AND (a.title LIKE ? OR a.internal_number LIKE ?))";
                array_push($aiParams, $likeSearch, $likeSearch);
            }
            $where .= " AND (c.src LIKE ? OR c.dst LIKE ? OR c.did LIKE ? OR c.clid LIKE ? OR c.uniqueid LIKE ? OR c.linkedid LIKE ? OR n.customer_name LIKE ? OR n.phone LIKE ? OR n.notes LIKE ?{$aiSql})";
            for ($i = 0; $i < 9; $i++) {
                $params[] = $likeSearch;
            }
            array_push($params, ...$aiParams);
        }

        // Extension vs trunk channels: see CdrCallAnalyzer::endpoint().
        $ext = "'" . CdrCallAnalyzer::SQL_EXT_CHANNEL . "'";
        $isTrunk = fn(string $col) => "({$col} LIKE 'PJSIP/%' AND {$col} NOT REGEXP {$ext})";
        $answered = CdrCallAnalyzer::SQL_ANSWERED_LEG;
        // A queue call: the agent's own leg is the talk time (the queue row also
        // counts the wait, the caller being answered on entering the queue).
        $answeredBilled = "COALESCE(
                CASE WHEN MAX(c.lastapp = 'Queue') = 1 THEN MAX(CASE WHEN c.disposition = 'ANSWERED' AND c.lastapp = 'Dial' AND c.channel LIKE 'Local/%' THEN c.billsec END) END,
                MAX(CASE WHEN {$answered} AND c.lastapp = 'Queue' THEN c.billsec END),
                MAX(CASE WHEN {$answered} THEN c.billsec END),
                0)";

        $detailColumns = !$includeDetails ? '' : "
            SUBSTRING_INDEX(GROUP_CONCAT(c.src ORDER BY (c.channel LIKE 'AudioSocket/%' OR c.channel LIKE 'UnicastRTP/%'), c.calldate, (c.channel LIKE 'Local/%'), c.id SEPARATOR '\n'), '\n', 1) AS caller_num,
            GROUP_CONCAT(c.dstchannel ORDER BY c.id SEPARATOR '\n') AS dst_channels,
            MAX(n.customer_name) AS note_customer_name,
            MAX(n.phone) AS note_phone,
            MAX(n.disposition) AS note_disposition,
            MAX(n.notes) AS note_text,";
        $notesJoin = $includeDetails || $searchQuery !== ''
            ? " LEFT JOIN callcenter_notes n ON (n.call_id = c.uniqueid OR n.call_id = c.linkedid)" : '';
        $firstChannel = "SUBSTRING_INDEX(GROUP_CONCAT(c.channel ORDER BY (c.channel LIKE 'AudioSocket/%' OR c.channel LIKE 'UnicastRTP/%'), c.calldate, (c.channel LIKE 'Local/%'), c.id SEPARATOR '\n'), '\n', 1)";
        if (!$includeDetails) {
            // Same order as the detailed report, encoded as a fixed-width 42-byte
            // key. MIN keeps one channel instead of concatenating every leg.
            $firstChannel = "CONVERT(SUBSTRING(MIN(BINARY CONCAT(
                IF(c.channel LIKE 'AudioSocket/%' OR c.channel LIKE 'UnicastRTP/%', '1', '0'),
                DATE_FORMAT(c.calldate, '%Y%m%d%H%i%s%f'), IF(c.channel LIKE 'Local/%', '1', '0'),
                LPAD(c.id, 20, '0'), c.channel)), 43) USING utf8mb4)";
        }
        $recCond = "(c.userfield LIKE '/%' OR c.userfield LIKE 's3:%' OR c.userfield LIKE 'sftp:%')";
        $inner = "SELECT
            coalesce(nullif(c.linkedid, ''), c.uniqueid) AS linkedid,
            MIN(c.calldate) AS start_time,
            GREATEST(0, TIMESTAMPDIFF(SECOND, MIN(c.calldate), MAX(c.calldate + INTERVAL greatest(c.duration, c.billsec) SECOND))) AS duration,
            COUNT(*) AS total_legs, {$detailColumns}
            COALESCE(
                MAX(CASE WHEN {$recCond} THEN c.id END),
                MAX(CASE WHEN c.disposition = 'ANSWERED' AND c.channel NOT LIKE 'AudioSocket/%' AND c.channel NOT LIKE 'UnicastRTP/%' THEN c.id END),
                MAX(CASE WHEN c.disposition = 'ANSWERED' THEN c.id END),
                MAX(c.id)
            ) AS id,
            {$firstChannel} AS first_channel,
            MAX(c.lastapp IN ('Dial', 'Queue') AND " . $isTrunk('c.dstchannel') . ") AS out_trunk,
            MAX(c.disposition = 'ANSWERED' AND c.lastapp IN ('Dial', 'Queue')
                AND (c.dstchannel REGEXP {$ext} OR c.dstchannel REGEXP '^Local/[0-9]+@')) AS ext_answered,
            MAX(CASE WHEN c.lastapp = 'Queue' THEN SUBSTRING_INDEX(c.lastdata, ',', 1) END) AS queue_name,
            MAX(CASE WHEN c.did IS NOT NULL AND c.did != '' THEN c.did END) AS did,
            COALESCE(
                MAX(CASE WHEN c.disposition = 'ANSWERED' AND c.dst REGEXP '^[0-9]{3,5}$' AND c.dst != c.src THEN c.dst END),
                MAX(CASE WHEN c.dstchannel LIKE 'Local/%' AND c.disposition = 'ANSWERED' THEN SUBSTRING_INDEX(SUBSTRING_INDEX(c.dstchannel, '/', -1), '@', 1) END),
                MAX(CASE WHEN c.dst REGEXP '^[0-9]{3,5}$' AND c.dst != c.src THEN c.dst END)
            ) AS agent_extension,
            CASE
                WHEN SUM({$answered}) > 0 THEN 'ANSWERED'
                WHEN SUM(c.disposition = 'BUSY') > 0 THEN 'BUSY'
                WHEN MAX(c.lastapp = 'Queue') = 1 THEN 'ABANDON'
                ELSE 'NO ANSWER'
            END AS status,
            {$answeredBilled} AS billsec,
            MAX(CASE WHEN {$recCond} THEN c.userfield END) AS recording_path
        FROM asteriskcdr c" . $notesJoin
        . $where
        . " GROUP BY coalesce(nullif(c.linkedid, ''), c.uniqueid)";

        $inTrunk = $isTrunk('g.first_channel');
        $direction = "CASE
                WHEN {$inTrunk} AND g.out_trunk AND NOT g.ext_answered THEN '" . CdrCallAnalyzer::TRANSIT . "'
                WHEN {$inTrunk} THEN '" . CdrCallAnalyzer::INBOUND . "'
                WHEN g.out_trunk THEN '" . CdrCallAnalyzer::OUTBOUND . "'
                ELSE '" . CdrCallAnalyzer::INTERNAL . "'
            END";

        $filters = [];
        $outerParams = [];
        $statusSql = [
            'ANSWERED' => "g.status = 'ANSWERED'",
            'NO ANSWER' => "g.status = 'NO ANSWER'",
            'BUSY' => "g.status = 'BUSY'",
            'ABANDON' => "g.status = 'ABANDON'",
            'FAILED' => "g.status NOT IN ('ANSWERED', 'NO ANSWER', 'BUSY', 'ABANDON')",
        ];
        if (isset($statusSql[$statusFilter])) {
            $filters[] = $statusSql[$statusFilter];
        }
        if (in_array($directionFilter, [CdrCallAnalyzer::INBOUND, CdrCallAnalyzer::OUTBOUND, CdrCallAnalyzer::INTERNAL, CdrCallAnalyzer::TRANSIT], true)) {
            $filters[] = "{$direction} = ?";
            $outerParams[] = $directionFilter;
        }
        if ($trunkFilter !== '' && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $trunkFilter)) {
            $like = 'PJSIP/' . addcslashes($trunkFilter, '%_\\') . '-%';
            $filters[] = "(g.first_channel LIKE ? OR g.dst_channels LIKE ?)";
            array_push($outerParams, $like, '%' . $like);
        }

        $sql = "SELECT g.*, {$direction} AS direction,
                GREATEST(0, g.duration - g.billsec) AS ring_sec
            FROM ({$inner}) g"
            . ($filters ? ' WHERE ' . implode(' AND ', $filters) : '');

        return [$sql, array_merge($params, $outerParams)];
    }

    /**
     * Grouped call list (by linkedid).
     * 1 customer call = 1 row.
     */
    public static function searchGrouped(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, int $current_page = 1, int $boyut = self::PAGE_SIZE, string $deviceFilter = '', string $directionFilter = '', string $trunkFilter = ''): array
    {
        [$userMap, $didMap] = static::getLookupMaps();
        [$sql, $params] = static::groupedCallsSql($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $deviceFilter, $directionFilter, $trunkFilter);

        $current_page = max(1, $current_page);
        $boyut = max(1, $boyut);
        $offset = ($current_page - 1) * $boyut;

        static::db()->exec('SET SESSION group_concat_max_len = 65535');
        $stmt = static::db()->prepare($sql . " ORDER BY g.start_time DESC LIMIT " . $boyut . " OFFSET " . $offset);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return [];
        }

        $linkedIds = array_unique(array_filter(array_column($rows, 'linkedid')));
        $legsByLinkedId = static::fetchLegsForLinkedIds($linkedIds, $canViewAll ? null : $userExt);
        $analyzer = static::analyzer();

        foreach ($rows as &$r) {
            $lid = $r['linkedid'];
            $r['call_id'] = $lid;
            $r['duration'] = max(0, (int)($r['duration'] ?? 0));
            $r['billsec'] = max(0, (int)($r['billsec'] ?? 0));
            $r['ring_sec'] = max(0, $r['duration'] - $r['billsec']);
            $r['answer_time'] = date('Y-m-d H:i:s', strtotime($r['start_time']) + $r['ring_sec']);

            $r['legs'] = $legsByLinkedId[$lid] ?? [];
            if ($r['legs'] !== []) {
                $r['total_legs'] = count($r['legs']);
            }

            $flow = $r['legs'] ? $analyzer->analyze($r['legs']) : null;
            $r['flow'] = $flow;
            if ($flow) {
                // Only an AiPBX extension; a number behind an outgoing trunk is not one.
                $r['agent_extension'] = $flow['answered_ext'];
            }
            $ext = $r['agent_extension'] ?? '';
            $r['agent_name'] = !empty($ext) && isset($userMap[$ext]) ? $userMap[$ext] : '';
            $r['device_type'] = $flow['answered_device'] ?? '';

            // Route: the queue, the DID's title, or the AI agent (when handed over) of what was dialed.
            $did = $flow['dialed_number'] ?? ($r['did'] ?? '');
            $q = $r['queue_name'] ?? '';
            if ($q !== '') {
                $r['route'] = static::queueTitles()[$q] ?? $q;
            } elseif ($did !== '' && isset($didMap[$did])) {
                $r['route'] = $didMap[$did];
            } elseif (!empty($flow['answered_ai']) && !empty($r['agent_extension'])) {
                $r['route'] = (string) $flow['answered_ai']['title'];
            } else {
                $r['route'] = '';
            }
            $r['queue_name'] = $r['route'];
        }
        unset($r);

        return $rows;
    }

    /** Grouped history without call parties, notes, transcripts or recording paths in the result. */
    public static function historySummaries(string $from, string $to, string $status, string $direction, bool $recordingsOnly, int $limit): array
    {
        [$sql, $params] = static::groupedCallsSql(true, '', $from, $to, $status, '', '', '', $direction, '', false);
        $limit = max(1, min(51, $limit));
        $where = $recordingsOnly ? " WHERE recording_path IS NOT NULL AND recording_path <> ''" : '';
        $stmt = static::db()->prepare(
            "SELECT id, start_time, status, direction, duration, billsec, (recording_path IS NOT NULL AND recording_path <> '') AS has_recording
             FROM ({$sql}) calls{$where} ORDER BY start_time DESC, id DESC LIMIT {$limit}"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetches sub-legs of the given linkedid list and enriches them with
     * human-friendly descriptions. When $scopedExt is provided (non-privileged
     * users without can_view_all_cdrs), only legs involving that extension are returned.
     */
    public static function fetchLegsForLinkedIds(array $linkedIds, ?string $scopedExt = null): array
    {
        if (empty($linkedIds)) {
            return [];
        }

        [$userMap, $didMap] = static::getLookupMaps();

        $in = implode(',', array_fill(0, count($linkedIds), '?'));
        $params = array_merge($linkedIds, $linkedIds);
        $scopeSql = '';
        if ($scopedExt !== null) {
            if (trim($scopedExt) === '') {
                return [];
            }
            $extLike = 'PJSIP/' . addcslashes($scopedExt, '%_\\') . '-%';
            $localLike = 'Local/' . addcslashes($scopedExt, '%_\\') . '@%';
            $scopeSql = " AND (c.src = ? OR c.dst = ? OR c.accountcode = ? OR c.channel LIKE ? OR c.dstchannel LIKE ? OR c.channel LIKE ? OR c.dstchannel LIKE ?)";
            array_push($params, $scopedExt, $scopedExt, $scopedExt, $extLike, $extLike, $localLike, $localLike);
        }
        $sql = "SELECT c.id, c.uniqueid, coalesce(nullif(c.linkedid, ''), c.uniqueid) AS linkedid,
                       c.calldate, c.clid, c.src, c.dst, c.did, c.dcontext, c.channel, c.dstchannel, c.accountcode,
                       c.lastapp, c.lastdata, c.duration, c.billsec, c.disposition, c.userfield,
                       CASE
                           WHEN c.dstchannel LIKE '%-mob-webrtc%' THEN 'mobil'
                           WHEN c.dstchannel LIKE '%-webrtc%' THEN 'webrtc'
                           WHEN c.dstchannel LIKE '%-sip%' THEN 'sip'
                           WHEN c.channel LIKE '%-mob-webrtc%' THEN 'mobil'
                           WHEN c.channel LIKE '%-webrtc%' THEN 'webrtc'
                           WHEN c.channel LIKE '%-sip%' THEN 'sip'
                           ELSE ''
                       END AS device_type
                FROM asteriskcdr c
                WHERE (c.linkedid IN ($in) OR c.uniqueid IN ($in)){$scopeSql}
                ORDER BY (c.channel LIKE 'AudioSocket/%' OR c.channel LIKE 'UnicastRTP/%') ASC, c.calldate ASC, (c.channel LIKE 'Local/%') ASC, c.id ASC";

        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        $allLegs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $analyzer = static::analyzer();
        $grouped = [];
        foreach ($allLegs as $leg) {
            $lid = $leg['linkedid'];
            $dst = $leg['dst'] ?? '';
            $leg['agent_name'] = !empty($dst) && isset($userMap[$dst]) ? $userMap[$dst] : '';
            $leg['leg_info'] = static::formatLegDescription($leg, $analyzer, $userMap);
            $grouped[$lid][] = $leg;
        }
        foreach ($grouped as $lid => $legs) {
            $real = array_values(array_filter(
                $legs,
                static fn(array $l): bool => !CdrCallAnalyzer::isInternalMediaChannel((string) ($l['channel'] ?? ''))
            ));
            if ($real !== []) {
                $grouped[$lid] = $real;
            }
        }

        return $grouped;
    }

    /**
     * One line describing a leg in the call journey: who was reached, over
     * which trunk, and how it ended.
     *
     * @param array<string, string> $userMap extension => name
     */
    public static function formatLegDescription(array $leg, ?CdrCallAnalyzer $analyzer = null, array $userMap = []): array
    {
        $analyzer ??= new CdrCallAnalyzer();
        $app = $leg['lastapp'] ?? '';
        $disp = $leg['disposition'] ?? '';
        $dur = (int)($leg['duration'] ?? 0);
        $bill = (int)($leg['billsec'] ?? 0);
        $lastdata = (string)($leg['lastdata'] ?? '');

        $badge = 'badge-secondary';
        $badgeText = $disp;
        if ($disp === 'ANSWERED') {
            $badge = 'badge-success';
            $badgeText = t('cdr_reports.status_answered_label');
        } elseif (in_array($disp, ['NO ANSWER', 'CANCEL', 'NOANSWER'], true)) {
            $badge = 'badge-warning';
            $badgeText = t('cdr_reports.status_no_answer_label');
        } elseif ($disp === 'BUSY') {
            $badge = 'badge-info';
            $badgeText = t('cdr_reports.status_busy_label');
        } elseif ($disp === 'ABANDON' || $disp === 'FAILED') {
            $badge = 'badge-danger';
            $badgeText = ($disp === 'ABANDON') ? t('cdr_reports.status_abandon_label') : t('cdr_reports.status_failed_label');
        }

        $target = $analyzer->endpoint($leg['dstchannel'] ?? '');
        if ($target['kind'] === 'trunk') {
            $number = preg_match('#^(?:PJSIP|SIP|IAX2)/([^@/,&]+)@#', $lastdata, $d) ? $d[1] : (string)($leg['dst'] ?? '');
            $targetLabel = $analyzer->trunkTitle($target['id']) . ' → ' . $number;
        } elseif ($target['kind'] === 'ext') {
            $name = $userMap[$target['id']] ?? '';
            $targetLabel = $target['id'] . ($name !== '' ? " ({$name})" : '') . ($target['device'] !== '' ? ' [' . strtoupper($target['device']) . ']' : '');
        } else {
            $targetLabel = (string)($target['id'] !== '' ? $target['id'] : ($leg['dst'] ?? ''));
        }

        $icon = 'fa-phone';
        if ($app === 'Queue') {
            $icon = 'fa-users';
            $qName = explode(',', $lastdata)[0] ?: t('cdr_reports.queue');
            if ($disp === 'ANSWERED') {
                $title = sprintf(t('cdr_reports.leg_queue_answered'), $qName, $targetLabel);
                $detail = sprintf(t('cdr_reports.leg_talk_detail'), $bill);
            } else {
                $title = sprintf(t('cdr_reports.leg_queue_wait'), $qName, $targetLabel);
                $detail = sprintf(t('cdr_reports.leg_wait_detail'), $dur);
            }
        } elseif ($app === 'Dial') {
            $icon = $target['kind'] === 'trunk' ? 'fa-arrow-right-from-bracket' : 'fa-phone-volume';
            if ($disp === 'ANSWERED') {
                $title = sprintf(t($target['kind'] === 'trunk' ? 'cdr_reports.leg_trunk_answered' : 'cdr_reports.leg_answered'), $targetLabel);
                $detail = $bill > 0 ? sprintf(t('cdr_reports.leg_talk_detail'), $bill) : t('cdr_reports.leg_connected');
            } elseif (in_array($disp, ['NO ANSWER', 'CANCEL', 'NOANSWER'], true)) {
                if ($dur > 0) {
                    $title = sprintf(t($target['kind'] === 'trunk' ? 'cdr_reports.leg_trunk_tried' : 'cdr_reports.leg_rang'), $targetLabel);
                    $detail = sprintf(t('cdr_reports.leg_rang_detail'), $dur);
                } else {
                    $title = sprintf(t('cdr_reports.leg_parallel'), $targetLabel);
                    $detail = t('cdr_reports.leg_parallel_detail');
                }
            } else {
                $title = sprintf(t('cdr_reports.leg_try'), $targetLabel);
                $detail = sprintf(t('cdr_reports.leg_result'), $disp);
            }
        } elseif ($app === 'ReceiveFAX' || $app === 'SendFAX') {
            $icon = 'fa-fax';
            $title = t($app === 'ReceiveFAX' ? 'cdr_reports.leg_fax_in' : 'cdr_reports.leg_fax_out');
            $detail = sprintf(t('cdr_reports.leg_result'), $disp);
        } elseif ($app === 'Hangup') {
            $icon = 'fa-phone-slash';
            $title = t('cdr_reports.leg_hangup');
            $detail = t('cdr_reports.leg_hangup_detail');
        } elseif (($aiId = CdrCallAnalyzer::aiAppIdFromLeg($leg)) !== '') {
            $icon = 'fa-robot';
            $title = sprintf(t('cdr_reports.leg_ai_agent'), $analyzer->aiTitle($aiId));
            $detail = $bill > 0 ? sprintf(t('cdr_reports.leg_talk_detail'), $bill) : sprintf(t('cdr_reports.leg_app_detail'), $dur, $bill);
        } else {
            $title = $app !== '' ? sprintf(t('cdr_reports.leg_app'), $app, (string)($leg['dst'] ?? '')) : t('cdr_reports.leg_step');
            $detail = sprintf(t('cdr_reports.leg_app_detail'), $dur, $bill);
        }

        // A leg started on someone else's behalf (blind/attended transfer):
        // accountcode carries the extension that transferred the call.
        $by = (string)($leg['accountcode'] ?? '');
        if ($by !== '' && $by !== ($leg['src'] ?? '') && isset($userMap[$by])) {
            $detail .= ' ' . sprintf(t('cdr_reports.leg_transferred_by'), "{$by} ({$userMap[$by]})");
        }

        return [
            'title' => $title,
            'detail' => $detail,
            'badge' => $badge,
            'badge_text' => $badgeText,
            'icon' => $icon,
        ];
    }

    /**
     * Total record count and summary statistics — over ALL matching records.
     */
    public static function summary(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, string $deviceFilter = '', string $viewMode = 'grouped', string $directionFilter = '', string $trunkFilter = ''): array
    {
        if ($viewMode === 'raw') {
            return static::summaryRaw($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $deviceFilter);
        }
        return static::summaryGrouped($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $deviceFilter, $directionFilter, $trunkFilter);
    }

    /**
     * Raw (ungrouped) summary statistics.
     */
    public static function summaryRaw(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, string $deviceFilter = ''): array
    {
        [$where, $params] = self::conditions($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $deviceFilter);

        $sql = "SELECT COUNT(*) AS total,
                       SUM(c.status = 'ANSWERED') AS answered,
                       SUM(c.status IN ('NO ANSWER','ABANDON')) AS missed,
                       SUM(c.status = 'BUSY') AS busy,
                       SUM(c.status NOT IN ('ANSWERED','NO ANSWER','ABANDON','BUSY')) AS failed,
                       COALESCE(SUM(c.billsec), 0) AS total_duration,
                       COALESCE(SUM(c.ring_sec), 0) AS total_ring,
                       COALESCE(ROUND(AVG(CASE WHEN c.status = 'ANSWERED' THEN c.billsec END)), 0) AS avg_talk,
                       COALESCE(ROUND(AVG(c.ring_sec)), 0) AS avg_ring,
                       SUM(c.recording_path LIKE '/%' OR c.recording_path LIKE 's3:%' OR c.recording_path LIKE 'sftp:%') AS recorded"
             . $where;

        $stmt = static::db()->prepare($sql);
        $stmt->execute($params);
        $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['total','answered','missed','busy','failed','total_duration','total_ring','avg_talk','avg_ring','recorded'] as $k) {
            $r[$k] = intval($r[$k] ?? 0);
        }
        return $r;
    }

    /**
     * Real call statistics, grouped by linkedid.
     */
    public static function summaryGrouped(bool $canViewAll, string $userExt, ?string $startTs, ?string $endTs, string $statusFilter, string $agentFilter, string $searchQuery, string $deviceFilter = '', string $directionFilter = '', string $trunkFilter = ''): array
    {
        $includeDetails = ($trunkFilter !== '');
        [$sql, $params] = static::groupedCallsSql($canViewAll, $userExt, $startTs, $endTs, $statusFilter, $agentFilter, $searchQuery, $deviceFilter, $directionFilter, $trunkFilter, $includeDetails);

        static::db()->exec('SET SESSION group_concat_max_len = 65535');
        $stmt = static::db()->prepare("SELECT
            COUNT(*) AS total,
            SUM(status = 'ANSWERED') AS answered,
            SUM(status IN ('NO ANSWER', 'ABANDON')) AS missed,
            SUM(status = 'BUSY') AS busy,
            SUM(status NOT IN ('ANSWERED', 'NO ANSWER', 'ABANDON', 'BUSY')) AS failed,
            COALESCE(SUM(billsec), 0) AS total_duration,
            COALESCE(SUM(ring_sec), 0) AS total_ring,
            COALESCE(ROUND(AVG(CASE WHEN status = 'ANSWERED' THEN billsec END)), 0) AS avg_talk,
            COALESCE(ROUND(AVG(ring_sec)), 0) AS avg_ring,
            SUM(recording_path IS NOT NULL) AS recorded,
            SUM(direction = '" . CdrCallAnalyzer::INBOUND . "') AS inbound,
            SUM(direction = '" . CdrCallAnalyzer::OUTBOUND . "') AS outbound,
            SUM(direction = '" . CdrCallAnalyzer::INTERNAL . "') AS internal,
            SUM(direction = '" . CdrCallAnalyzer::TRANSIT . "') AS transit
        FROM ({$sql}) calls");
        $stmt->execute($params);
        $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['total','answered','missed','busy','failed','total_duration','total_ring','avg_talk','avg_ring','recorded','inbound','outbound','internal','transit'] as $k) {
            $r[$k] = intval($r[$k] ?? 0);
        }
        return $r;
    }
}
