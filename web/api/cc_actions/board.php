<?php
// Call-center board (wallboard) statistics action: get_board_stats
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }

/**
 * Deduplicated live board counts across selected active queues.
 * An agent assigned to multiple queues is counted once per extension instead of once per queue.
 *
 * @param list<array<string, mixed>> $dbQueues
 * @param array<string, array<string, mixed>> $parsedQueues
 * @param list<string>|null $selectedQueues null = all queues in $dbQueues
 * @return array{waiting_calls: int, agents_logged_in: int, agents_total: int, agents_available: int, active_calls: int}
 */
function ccBoardLiveStats(array $dbQueues, array $parsedQueues, ?array $selectedQueues = null): array
{
    $totalExts = [];
    $loggedInExts = [];
    $busyExts = [];
    $ringingExts = [];
    $unpausedReadyExts = [];
    $waitingNow = 0;

    foreach ($dbQueues as $q) {
        $qName = (string) ($q['queue_name'] ?? '');
        if ($selectedQueues !== null && !in_array($qName, $selectedQueues, true)) {
            continue;
        }
        $members = json_decode((string) ($q['members_json'] ?? '[]'), true) ?: [];
        foreach ($members as $ext) {
            $extStr = (string) $ext;
            if ($extStr !== '') {
                $totalExts[$extStr] = true;
            }
        }
        $qParsed = $parsedQueues[$qName] ?? null;
        if (is_array($qParsed)) {
            $waitingNow += (int) ($qParsed['waiting_count'] ?? 0);
            foreach ($qParsed['members'] ?? [] as $ext => $m) {
                $extStr = (string) $ext;
                // Exclude offline/unavailable devices from logged-in/available counts.
                if (!empty($m['in_queue']) && empty($m['is_unavailable'])) {
                    $loggedInExts[$extStr] = true;
                    if (!empty($m['is_busy'])) {
                        $busyExts[$extStr] = true;
                    }
                    if (!empty($m['is_ringing'])) {
                        $ringingExts[$extStr] = true;
                    }
                    if (empty($m['is_paused']) && empty($m['is_busy']) && empty($m['is_ringing'])) {
                        $unpausedReadyExts[$extStr] = true;
                    }
                }
            }
        }
    }

    // Available = logged in & unpaused in at least one queue, and not currently busy/ringing in ANY selected queue.
    $availableExts = array_diff_key($unpausedReadyExts, $busyExts, $ringingExts);

    return [
        'waiting_calls' => $waitingNow,
        'agents_logged_in' => count($loggedInExts),
        'agents_total' => count($totalExts),
        'agents_available' => count($availableExts),
        'active_calls' => count($busyExts),
    ];
}

/** @param array<string, mixed> $user */
function ccHandleBoardAction(string $action, PDO $db, array $user, string $user_ext): never
{
    if ($action === 'set_sla_threshold') {
        require_once dirname(__DIR__, 2) . '/src/services/QueueStats.php';
        if (!userHasRole('admin')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
            exit;
        }
        $raw = $_POST['sla_threshold'] ?? $_POST['cc_sla_threshold_seconds'] ?? null;
        $val = filter_var($raw, FILTER_VALIDATE_INT);
        if ($val === false) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => sprintf(t('cc_board.err_sla_range'), QueueStats::SLA_MIN_SECONDS, QueueStats::SLA_MAX_SECONDS),
            ]);
            exit;
        }
        try {
            $saved = QueueStats::saveSlaThreshold((int) $val);
        } catch (\InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            exit;
        }
        echo json_encode([
            'success' => true,
            'sla_threshold' => $saved,
            'message' => sprintf(t('cc_board.sla_saved'), $saved),
        ]);
        exit;
    }

    if ($action !== 'get_board_stats') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
        exit;
    }

    $visible_queues = CcBoardRepository::boardVisibleQueues($user, $user_ext);
    if ($visible_queues !== null && $visible_queues === []) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }

    $queue_filter = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($_GET['queue'] ?? 'ALL'));
    if ($queue_filter !== '' && $queue_filter !== 'ALL' && $visible_queues !== null && !in_array($queue_filter, $visible_queues, true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }

    $selected_queues = ($queue_filter !== '' && $queue_filter !== 'ALL') ? [$queue_filter] : $visible_queues;

    // --- Live state (current queue/agent state, independent of the date range) ---
    $raw_q_output = CcAsteriskSnapshot::lines('queue show');
    $parsed = parseAsteriskQueuesOutput($raw_q_output);

    $db_queues_stmt = $db->query("SELECT queue_name, members_json FROM pbx_queues WHERE is_active = 1");
    $db_queues = $db_queues_stmt->fetchAll(PDO::FETCH_ASSOC);

    $live = ['success' => true] + ccBoardLiveStats($db_queues, $parsed, $selected_queues);
    $history = ($_GET['live_only'] ?? '') === '1' ? [] : ccBoardHistory($db, $selected_queues, (string) ($_GET['range'] ?? 'today'));
    echo json_encode($live + $history);
    exit;
}

/** @param list<string>|null $selected_queues null = all queues */
function ccBoardHistory(PDO $db, ?array $selected_queues, string $range): array
{
    require_once dirname(__DIR__, 2) . '/src/services/CdrAiService.php';
    require_once dirname(__DIR__, 2) . '/src/repositories/QueueReportRepository.php';
    require_once dirname(__DIR__, 2) . '/src/services/QueueStats.php';

    switch ($range) {
        case 'week':
            $since = date('Y-m-d 00:00:00', strtotime('monday this week'));
            break;
        case 'month':
            $since = date('Y-m-01 00:00:00');
            break;
        default:
            $range = 'today';
            $since = date('Y-m-d 00:00:00');
    }

    // SLA threshold (seconds) — stored in sys_settings.cc_sla_threshold_seconds (5–300 s, default 20 s)
    $sla_threshold = QueueStats::slaThreshold();

    $sinceTs = (int) strtotime($since);
    $nowTs = time();
    $queueList = $selected_queues ?? [];

    // Use the same grouped (call_id, queue_name) call model and short-abandon SLA formula
    // as Queue Report Centre so wallboard and reports stay consistent (and never exceed 100%).
    $calls = QueueReportRepository::calls($sinceTs, $nowTs, $queueList);
    $kpi = QueueStats::kpis($calls, $sla_threshold);

    $total_calls = (int) $kpi['offered'];
    $answered_calls = (int) $kpi['answered'];
    $abandoned_calls = count(array_filter($calls, static fn(array $c): bool => ($c['lost'] ?? '') === 'abandon'));
    $avg_wait = (int) $kpi['asa'];
    $avg_talk = (int) $kpi['aht'];
    $max_wait = (int) $kpi['max_wait'];
    $sla_pct = ($total_calls - (int) $kpi['short_abandons']) > 0 ? (float) $kpi['service_level'] : 100.0;
    $answered_rate = (int) round((float) $kpi['answer_rate']);
    $abandon_rate = $total_calls > 0 ? (int) round(($abandoned_calls / $total_calls) * 100) : 0;

    // Missed (the agent's phone rang but was not picked up): RINGNOANSWER — distinct per call_id.
    $missSql = "SELECT COUNT(DISTINCT call_id) FROM cc_queue_logs WHERE event = 'RINGNOANSWER' AND time_id >= ? AND time_id <= ?";
    $missParams = [$sinceTs, $nowTs];
    if ($queueList !== []) {
        $missSql .= ' AND queue_name IN (' . implode(',', array_fill(0, count($queueList), '?')) . ')';
        $missParams = array_merge($missParams, $queueList);
    }
    $stmt = $db->prepare($missSql);
    $stmt->execute($missParams);
    $missed_calls = (int) $stmt->fetchColumn();
    $missed_rate = $total_calls > 0 ? (int) round(($missed_calls / $total_calls) * 100) : 0;

    $qaQueue = ($selected_queues !== null && count($selected_queues) === 1) ? $selected_queues[0] : '';
    $qaAgents = CdrAiService::qaByAgent($since, $qaQueue);
    if ($selected_queues !== null && count($selected_queues) > 1) {
        $allowedMembers = array_flip(CcBoardRepository::membersOfQueues($selected_queues));
        $qaAgents = array_values(array_filter($qaAgents, static fn(array $row): bool => isset($allowedMembers[(string) $row['extension']])));
    }

    return [
        'range' => $range,
        'sla_threshold' => $sla_threshold,
        'avg_wait' => $avg_wait,
        'avg_talk' => $avg_talk,
        'max_wait' => $max_wait,
        'missed_calls' => $missed_calls,
        'abandoned_calls' => $abandoned_calls,
        'answered_calls' => $answered_calls,
        'total_calls' => $total_calls,
        'sla_pct' => $sla_pct,
        'answered_rate' => $answered_rate,
        'missed_rate' => $missed_rate,
        'abandon_rate' => $abandon_rate,
        // Call quality review per agent, same queue and range.
        'qa_agents' => $qaAgents,
    ];
}
