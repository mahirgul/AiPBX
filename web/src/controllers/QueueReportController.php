<?php
require_once __DIR__ . '/../repositories/QueueReportRepository.php';
require_once __DIR__ . '/../repositories/QueueLogRepository.php';
require_once __DIR__ . '/../services/QueueStats.php';
require_once __DIR__ . '/../services/QueueLogSyncService.php';
require_once __DIR__ . '/../services/ReportExport.php';

/**
 * /queue-reports (and /queue-logs) — Queue Report Centre: service level,
 * queues, agents, lost calls and call-backs, repeat callers, call notes,
 * and per-call / raw event queue logs.
 */
class QueueReportController extends BaseController
{
    public const REPORT_TABS = ['overview', 'queues', 'agents', 'lost', 'repeat', 'notes'];
    public const TABS = ['overview', 'queues', 'agents', 'lost', 'repeat', 'notes', 'logs'];

    public static function index(): void
    {
        static::indexForDefaultTab('overview');
    }

    protected static function indexForDefaultTab(string $defaultTab = 'overview'): void
    {
        requireLogin();
        $canReports = hasModulePermission('queue_reports', 'view');
        $canLogs = hasModulePermission('queue_logs', 'view');
        if (!$canReports && !$canLogs) {
            static::requireModule($defaultTab === 'logs' ? 'queue_logs' : 'queue_reports', 'view');
        }

        $allowedTabs = array_merge($canReports ? self::REPORT_TABS : [], $canLogs ? ['logs'] : []);
        $requestedTab = trim((string) ($_GET['tab'] ?? $defaultTab));
        $tab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : $allowedTabs[0];

        if ($tab === 'logs') {
            QueueLogSyncService::syncLatest();
        }

        [$from, $to, $range, $startDate, $endDate] = static::period();
        $queues = QueueReportRepository::queues();
        $queue = trim((string) ($_GET['queue'] ?? ''));
        if (!isset($queues[$queue])) {
            $queue = '';
        }
        $sl = (isset($_GET['sl']) && trim((string) $_GET['sl']) !== '')
            ? QueueStats::clampSlaThreshold((int) $_GET['sl'])
            : QueueStats::slaThreshold();

        $calls = $canReports ? QueueReportRepository::calls($from, $to, $queue !== '' ? [$queue] : []) : [];
        $agentNames = QueueReportRepository::agentNames();

        $data = [
            'tab' => $tab, 'range' => $range, 'start_date' => $startDate, 'end_date' => $endDate,
            'from' => $from, 'to' => $to, 'queue' => $queue, 'queues' => $queues, 'sl' => $sl,
            'can_reports' => $canReports, 'can_logs' => $canLogs,
            'agent_names' => $agentNames,
            'kpis' => $canReports ? QueueStats::kpis($calls, $sl) : null,
        ];

        $lost = [];
        if ($canReports) {
            // Every report tab shows the "not called back" tile; skip for queue_logs-only roles.
            $lostCallers = array_column(array_filter($calls, fn($c) => !$c['answered'] && $c['lost'] !== ''), 'caller');
            $lost = QueueStats::lostCalls($calls, QueueReportRepository::outgoingTo($lostCallers, $from, $to));
            $data['unresolved'] = count(array_filter($lost, fn($l) => $l['resolved_at'] === null));
        }

        $format = ReportExport::requestedFormat($_GET['export'] ?? null);

        if ($tab === 'logs') {
            $agent_map = QueueLogRepository::agentMap();
            $event_filter = trim((string) ($_GET['event'] ?? ''));
            $agent_filter = trim((string) ($_GET['agent'] ?? ''));
            $search_query = trim((string) ($_GET['search'] ?? ''));
            $view_mode = trim((string) ($_GET['view_mode'] ?? 'grouped'));
            if ($view_mode !== 'raw') {
                $view_mode = 'grouped';
            }

            if ($format !== null) {
                $limit = ReportExport::rowLimit($format);
                $all = QueueLogRepository::searchAndParse($from, $to, $event_filter, $agent_filter, $search_query, $agent_map, $view_mode, 1, $limit, $queue);
                ReportExport::send(static::exportLogsDoc($all, $view_mode, $from, $to, array_filter([
                    t('queue_reports.col_queue') => $queue !== '' ? ($queues[$queue] ?? $queue) : '',
                    t('queue_logs.col_event') => $event_filter,
                    t('queue_logs.col_agent') => $agent_filter,
                    t('export.f_search') => $search_query,
                ])), $format, 'queue-log');
            }

            $current_page = max(1, (int) ($_GET['page'] ?? 1));
            $page_size = View::pageSize(50);
            $result = QueueLogRepository::searchAndParse($from, $to, $event_filter, $agent_filter, $search_query, $agent_map, $view_mode, $current_page, $page_size, $queue);
            $total_records = (int) ($result['total'] ?? count($result['logs']));
            $total_pages = max(1, (int) ceil($total_records / $page_size));
            if ($current_page > $total_pages) {
                $current_page = $total_pages;
            }
            $user = getCurrentUser();
            $can_listen_all = userHasRole('admin') || !empty($user['can_listen_recordings']);

            $data += [
                'can_listen_all' => $can_listen_all,
                'user_ext' => (string) ($user['extension'] ?? ''),
                'agent_map' => $agent_map,
                'event_filter' => $event_filter,
                'agent_filter' => $agent_filter,
                'search_query' => $search_query,
                'view_mode' => $view_mode,
                'current_page' => $current_page,
                'total_pages' => $total_pages,
                'page_size' => $page_size,
                'total_records' => $total_records,
                'parsed_logs' => $result['logs'],
            ];
        } else {
            switch ($tab) {
                case 'overview':
                    $data['dist'] = QueueStats::distribution($calls);
                    $data['buckets'] = QueueStats::waitBuckets($calls);
                    break;
                case 'queues':
                    $data['by_queue'] = QueueStats::byQueue($calls, $sl);
                    break;
                case 'agents':
                    $notes = QueueReportRepository::notes($from, $to);
                    $data['by_agent'] = QueueStats::byAgent($calls, QueueReportRepository::ringMisses($from, $to, $queue !== '' ? [$queue] : []),
                        QueueReportRepository::pauses($from, $to), $notes['per_agent']);
                    break;
                case 'lost':
                    $data['lost'] = $lost;
                    break;
                case 'repeat':
                    $data['repeat'] = QueueStats::repeatCallers($calls);
                    break;
                case 'notes':
                    $data['notes'] = QueueReportRepository::notes($from, $to);
                    break;
            }

            if ($format !== null) {
                // The export is the whole report, whatever report tab is open.
                $notes = QueueReportRepository::notes($from, $to);
                $data['dist'] = QueueStats::distribution($calls);
                $data['buckets'] = QueueStats::waitBuckets($calls);
                $data['by_queue'] = QueueStats::byQueue($calls, $sl);
                $data['by_agent'] = QueueStats::byAgent($calls, QueueReportRepository::ringMisses($from, $to, $queue !== '' ? [$queue] : []),
                    QueueReportRepository::pauses($from, $to), $notes['per_agent']);
                $data['lost'] = $lost;
                $data['repeat'] = QueueStats::repeatCallers($calls);
                $data['notes'] = $notes;
                ReportExport::send(static::exportDoc($data), $format, 'queue-report');
            }
        }

        static::renderPage('queue_reports/index', $data, ['title' => t('queue_reports.title')]);
    }

    /** @return array{0: int, 1: int, 2: string, 3: string, 4: string} */
    protected static function period(): array
    {
        $range = trim($_GET['date_range'] ?? 'today');
        $startDate = trim($_GET['start_date'] ?? '');
        $endDate = trim($_GET['end_date'] ?? '');
        $today = strtotime('today');
        switch ($range) {
            case 'yesterday':
                return [$today - 86400, $today - 1, $range, $startDate, $endDate];
            case 'week':
                return [$today - 6 * 86400, $today + 86399, $range, $startDate, $endDate];
            case 'month':
                return [$today - 29 * 86400, $today + 86399, $range, $startDate, $endDate];
            case 'quarter':
                return [$today - 89 * 86400, $today + 86399, $range, $startDate, $endDate];
            case 'custom':
                $s = strtotime($startDate);
                $e = strtotime($endDate);
                if ($s && $e && $e >= $s) {
                    // At most a year: the report is computed per call in memory.
                    $s = max($s, $e - 365 * 86400);
                    return [$s, $e + 86399, $range, date('Y-m-d', $s), $endDate];
                }
                // fall through to today
            default:
                return [$today, $today + 86399, 'today', $startDate, $endDate];
        }
    }

    protected static function exportDoc(array $d): array
    {
        $k = $d['kpis'];
        $names = $d['agent_names'];
        $qt = fn($q) => $d['queues'][$q] ?? $q;
        $series = fn(array $rows) => [
            [t('queue_reports.answered'), 'primary', array_column($rows, 'answered')],
            [t('queue_reports.lost'), 'danger', array_column($rows, 'lost')],
        ];

        $hours = $d['dist']['hours'];
        $active = array_keys(array_filter($hours, fn($v) => $v['offered'] > 0));
        $hourRows = [];
        if ($active) {
            for ($i = min($active); $i <= max($active); $i++) {
                $hourRows[sprintf('%02d:00', $i)] = $hours[$i];
            }
        }
        $bucketLabel = fn($b) => $b['to'] === null ? $b['from'] . '+ ' . t('queue_reports.seconds_short') : $b['from'] . '-' . $b['to'] . ' ' . t('queue_reports.seconds_short');

        $sections = [];
        $sections[] = [
            'title' => t('queue_reports.chart_hourly'),
            'chart' => ['labels' => array_keys($hourRows), 'series' => $series(array_values($hourRows))],
            'columns' => [[t('queue_reports.col_hour'), 'text'], [t('queue_reports.col_offered'), 'int'], [t('queue_reports.answered'), 'int'], [t('queue_reports.lost'), 'int']],
            'rows' => array_map(fn($h, $v) => [$h, $v['offered'], $v['answered'], $v['lost']], array_keys($hourRows), array_values($hourRows)),
        ];
        if (count($d['dist']['days']) > 1) {
            $days = $d['dist']['days'];
            $sections[] = [
                'title' => t('queue_reports.chart_daily'),
                'chart' => ['labels' => array_map(fn($x) => formatShortDate($x), array_keys($days)), 'series' => $series(array_values($days))],
                'columns' => [[t('export.col_date'), 'text'], [t('queue_reports.col_offered'), 'int'], [t('queue_reports.answered'), 'int'], [t('queue_reports.lost'), 'int']],
                'rows' => array_map(fn($x, $v) => [formatDate($x), $v['offered'], $v['answered'], $v['lost']], array_keys($days), array_values($days)),
            ];
        }
        $sections[] = [
            'title' => t('queue_reports.chart_wait'),
            'chart' => ['labels' => array_map($bucketLabel, $d['buckets']), 'series' => $series($d['buckets'])],
            'columns' => [[t('queue_reports.col_wait'), 'text'], [t('queue_reports.answered'), 'int'], [t('queue_reports.lost'), 'int']],
            'rows' => array_map(fn($b) => [$bucketLabel($b), $b['answered'], $b['lost']], $d['buckets']),
        ];
        $sections[] = [
            'title' => t('queue_reports.tab_queues'),
            'columns' => [[t('queue_reports.col_queue'), 'text'], [t('queue_reports.col_offered'), 'int'], [t('queue_reports.answered'), 'int'], [t('queue_reports.lost'), 'int'],
                [t('export.col_answer_rate'), 'pct'], [sprintf(t('queue_reports.col_sl'), $d['sl']), 'pct'], ['ASA', 'dur'], ['AHT', 'dur'],
                [t('queue_reports.col_max_wait'), 'dur'], [t('queue_reports.col_lost_wait'), 'dur']],
            'rows' => array_map(fn($q, $v) => [$qt($q), $v['offered'], $v['answered'], $v['lost'], $v['answer_rate'], $v['service_level'], $v['asa'], $v['aht'], $v['max_wait'], $v['avg_lost_wait']],
                array_keys($d['by_queue']), array_values($d['by_queue'])),
        ];
        $sections[] = [
            'title' => t('queue_reports.tab_agents'),
            'columns' => [[t('queue_reports.col_agent'), 'text'], [t('export.col_name'), 'text'], [t('queue_reports.answered'), 'int'], [t('export.col_share'), 'pct'],
                [t('queue_reports.col_talk_total'), 'dur'], ['AHT', 'dur'], [t('queue_reports.col_talk_max'), 'dur'], [t('queue_reports.col_avg_ring'), 'dur'],
                [t('queue_reports.col_missed'), 'int'], [t('queue_reports.col_pickup'), 'pct'], [t('queue_reports.col_agent_hangup'), 'int'],
                [t('export.col_pause_count'), 'int'], [t('export.col_pause_time'), 'dur'], [t('queue_reports.col_notes'), 'int']],
            'rows' => array_map(fn($ext, $a) => [(string) $ext, $names[$ext] ?? '', $a['answered'], $a['share'], $a['talk_total'], $a['aht'], $a['talk_max'], $a['avg_ring'],
                $a['missed_rings'], $a['pickup_rate'], $a['agent_hangups'], $a['pause_count'], $a['pause_seconds'], $a['notes']], array_keys($d['by_agent']), array_values($d['by_agent'])),
        ];
        $sections[] = [
            'title' => t('queue_reports.tab_lost'),
            'note' => t('queue_reports.lost_hint'),
            'columns' => [[t('queue_reports.col_time'), 'datetime'], [t('queue_reports.col_caller'), 'text'], [t('queue_reports.col_queue'), 'text'],
                [t('queue_reports.col_wait'), 'dur'], [t('queue_reports.col_reason'), 'text'], [t('queue_reports.col_callback'), 'text'], [t('export.col_callback_time'), 'datetime']],
            'rows' => array_map(fn($l) => [$l['enter_ts'], $l['caller'], $qt($l['queue_name']), $l['wait'],
                t($l['lost'] === 'abandon' ? 'queue_reports.reason_abandon' : 'queue_reports.reason_timeout'),
                $l['resolved_at'] !== null ? t('queue_reports.resolved_' . $l['resolved_how']) : t('queue_reports.unresolved'), $l['resolved_at']], $d['lost']),
        ];
        $sections[] = [
            'title' => t('queue_reports.tab_repeat'),
            'note' => t('queue_reports.repeat_hint'),
            'columns' => [[t('queue_reports.col_caller'), 'text'], [t('queue_reports.col_calls'), 'int'], [t('queue_reports.answered'), 'int'], [t('queue_reports.lost'), 'int'],
                [t('queue_reports.col_first'), 'datetime'], [t('queue_reports.col_last'), 'datetime']],
            'rows' => array_map(fn($r) => [$r['caller'], $r['calls'], $r['answered'], $r['lost'], $r['first'], $r['last']], $d['repeat']),
        ];
        $noteRows = [];
        foreach ($d['notes']['per_disposition'] as $disp => $per) {
            foreach ($per as $ext => $n) {
                $noteRows[] = [$disp === '-' ? t('queue_reports.no_disposition') : $disp, (string) $ext, $names[$ext] ?? '', $n];
            }
        }
        $sections[] = [
            'title' => t('queue_reports.tab_notes'),
            'columns' => [[t('queue_reports.col_disposition'), 'text'], [t('queue_reports.col_agent'), 'text'], [t('export.col_name'), 'text'], [t('export.col_count'), 'int']],
            'rows' => $noteRows,
        ];

        return [
            'title' => t('queue_reports.title'),
            'period' => formatDate($d['from']) . (date('Ymd', $d['from']) !== date('Ymd', $d['to']) ? ' – ' . formatDate($d['to']) : ''),
            'filters' => array_filter([
                t('queue_reports.col_queue') => $d['queue'] !== '' ? $qt($d['queue']) : '',
                t('queue_reports.sl_target') => $d['sl'] . ' ' . t('queue_reports.seconds_short'),
            ]),
            'kpis' => [
                [t('queue_reports.kpi_offered'), (string) $k['offered'], ''],
                [t('queue_reports.kpi_answered'), (string) $k['answered'], ReportExport::format($k['answer_rate'], 'pct')],
                [t('queue_reports.kpi_lost'), (string) $k['lost'], ReportExport::format($k['lost_rate'], 'pct')],
                [t('queue_reports.kpi_sl'), ReportExport::format($k['service_level'], 'pct'), sprintf(t('queue_reports.kpi_sl_sub'), $d['sl'])],
                [t('queue_reports.kpi_asa'), ReportExport::format($k['asa'], 'dur'), sprintf(t('queue_reports.kpi_max_wait'), ReportExport::format($k['max_wait'], 'dur'))],
                [t('queue_reports.kpi_aht'), ReportExport::format($k['aht'], 'dur'), sprintf(t('queue_reports.kpi_talk_total'), ReportExport::format($k['talk_total'], 'dur'))],
                [t('queue_reports.kpi_unresolved'), (string) ($d['unresolved'] ?? 0), t('queue_reports.kpi_unresolved_sub')],
            ],
            'sections' => $sections,
        ];
    }

    protected static function exportLogsDoc(array $r, string $mode, int $from, int $to, array $filters): array
    {
        if ($mode === 'raw') {
            $columns = [[t('queue_logs.col_date'), 'datetime'], [t('queue_logs.col_event'), 'text'], [t('queue_logs.col_queue'), 'text'],
                [t('queue_logs.col_agent'), 'text'], [t('export.col_name'), 'text'], ['data1', 'text'], ['data2', 'text'], ['data3', 'text'], ['data4', 'text'], ['Call ID', 'text']];
            $rows = array_map(fn($l) => [$l['timestamp'], $l['event'], $l['queue_name'], $l['agent_ext'], $l['agent_name'], $l['data1'], $l['data2'], $l['data3'], $l['data4'], $l['call_id']], $r['logs']);
        } else {
            $columns = [[t('queue_logs.col_date'), 'datetime'], [t('queue_logs.col_caller'), 'text'], [t('queue_logs.col_queue'), 'text'], [t('queue_logs.col_status'), 'text'],
                [t('queue_logs.col_agent'), 'text'], [t('export.col_name'), 'text'], [t('queue_logs.col_hold_time'), 'dur'], [t('queue_logs.col_talk_time'), 'dur'],
                [t('export.col_missed_rings'), 'int'], [t('export.col_recording'), 'text'], ['Call ID', 'text']];
            $rows = array_map(fn($l) => [$l['start_ts'], $l['caller_num'], $l['queue_name'], $l['status_label'], $l['agent_ext'], $l['agent_name'], $l['hold_sec'], $l['talk_sec'],
                $l['ring_no_answer_count'], !empty($l['has_recording']) ? t('common.yes') : '', $l['call_id']], $r['logs']);
        }
        return [
            'title' => t('queue_logs.title'),
            'period' => formatDate($from) . (date('Ymd', $from) !== date('Ymd', $to) ? ' – ' . formatDate($to) : ''),
            'filters' => $filters,
            'kpis' => [
                [t('queue_logs.stat_entered'), (string) ($r['stat_total_enter'] ?? 0), ''],
                [t('queue_logs.stat_connected'), (string) ($r['stat_connected'] ?? 0), ''],
                [t('queue_logs.stat_abandoned'), (string) ($r['stat_abandon'] ?? 0), ''],
                [t('queue_logs.stat_ring_no_answer'), (string) ($r['stat_ring_no_answer'] ?? 0), ''],
                [t('queue_logs.stat_avg_wait'), ReportExport::format($r['avg_holdtime'] ?? 0, 'dur'), ''],
                [t('export.avg_talk'), ReportExport::format($r['avg_talktime'] ?? 0, 'dur'), ''],
            ],
            'sections' => [[
                'title' => t('queue_logs.title'),
                'total' => (int) ($r['total'] ?? count($rows)),
                'columns' => $columns,
                'rows' => $rows,
            ]],
        ];
    }
}
