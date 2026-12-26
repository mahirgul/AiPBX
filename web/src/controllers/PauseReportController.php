<?php
require_once __DIR__ . '/../services/ReportExport.php';

/**
 * Break Report page (/pause-reports).
 * Renders templates/views/pause_reports/index.php.
 * Logic: PauseReportRepository.
 * Access by role module (getModuleKeyForPage() in auth.php, Admin → Roles).
 */
class PauseReportController extends BaseController
{
    public static function index(): void
    {
        static::requireRole(['admin', 'cc_manager', 'cc_agent']);

        $user = getCurrentUser();
        $role = userEffectiveRole();
        $user_ext = $user['extension'] ?? '';
        $can_view_all = ($role === 'admin' || !empty($user['can_view_all_cdrs']));

        $start_date = trim($_GET['start_date'] ?? date('Y-m-d'));
        $end_date = trim($_GET['end_date'] ?? date('Y-m-d'));
        $agent_filter = trim($_GET['agent_filter'] ?? '');
        $reason_filter = trim($_GET['reason_filter'] ?? '');

        $format = ReportExport::requestedFormat($_GET['export'] ?? null);
        $exporting = $format !== null;
        // The page lists the latest 500; an export respects each format's row limit.
        $logs = PauseReportRepository::search($start_date, $end_date, $can_view_all, $user_ext, $agent_filter, $reason_filter, $format !== null ? ReportExport::rowLimit($format) : 500);

        // Statistics: from the whole period (summary()), not from the listed rows, which stop at 500.
        $summary = PauseReportRepository::summary($start_date, $end_date, $can_view_all, $user_ext, $agent_filter, $reason_filter);
        $total_breaks = $summary['count'];
        $total_sec = $summary['seconds'];
        $active_breaks = $summary['active_agents'];
        $reasons_count = array_map(static fn(array $r): int => $r['count'], $summary['by_reason']);

        $avg_sec = $total_breaks > 0 ? round($total_sec / $total_breaks) : 0;
        arsort($reasons_count);
        $top_reason_raw = !empty($reasons_count) ? (string) array_key_first($reasons_count) : '-';
        $top_reason_raw = $top_reason_raw === '' ? t('pause_reports.other') : $top_reason_raw;
        $reason_meta_map = class_exists('PauseReasonRepository') ? PauseReasonRepository::mapByName() : [];
        $top_reason = ($top_reason_raw !== '-' && class_exists('PauseReasonRepository'))
            ? PauseReasonRepository::displayNameForRaw($top_reason_raw, $reason_meta_map)
            : $top_reason_raw;

        if ($format !== null) {
            $filter_reason_label = ($reason_filter !== '' && class_exists('PauseReasonRepository'))
                ? PauseReasonRepository::displayNameForRaw($reason_filter, $reason_meta_map)
                : $reason_filter;
            ReportExport::send(static::exportDoc($logs, $start_date, $end_date, array_filter([
                t('pause_reports.field_agent_filter') => $agent_filter,
                t('pause_reports.field_reason_filter') => $filter_reason_label,
            ]), compact('total_breaks', 'total_sec', 'avg_sec', 'active_breaks', 'top_reason'), $reason_meta_map, $summary), $format, 'pause-report');
        }

        $agents = $can_view_all ? PauseReportRepository::distinctAgents() : [];
        $reasons_list = PauseReportRepository::distinctReasons();

        $page_title = t('pause_reports.title');
        static::renderPage('pause_reports/index', [
            'start_date' => $start_date,
            'end_date' => $end_date,
            'agent_filter' => $agent_filter,
            'reason_filter' => $reason_filter,
            'can_view_all' => $can_view_all,
            'total_breaks' => $total_breaks,
            'total_sec' => $total_sec,
            'active_breaks' => $active_breaks,
            'avg_sec' => $avg_sec,
            'top_reason' => $top_reason,
            'agents' => $agents,
            'reasons_list' => $reasons_list,
            'reason_meta_map' => $reason_meta_map,
            'logs' => $logs,
            'summary' => $summary,
        ], ['title' => $page_title]);
    }

    /**
     * @param array<string, array<string, mixed>> $reasonMetaMap
     */
    protected static function exportDoc(array $logs, string $startDate, string $endDate, array $filters, array $st, array $reasonMetaMap = [], ?array $summary = null): array
    {
        $other = t('pause_reports.other');
        $labelFor = static function (string $raw) use ($other, $reasonMetaMap): string {
            if ($raw === '') {
                return $other;
            }
            return class_exists('PauseReasonRepository')
                ? PauseReasonRepository::displayNameForRaw($raw, $reasonMetaMap)
                : $raw;
        };
        $byReason = [];
        $byAgent = [];
        // The whole period (summary rows); without one, the listed rows as before.
        $rows = $summary !== null ? $summary['rows'] : array_map(static fn(array $l): array => [
            'ext' => (string) $l['agent_extension'], 'name' => (string) ($l['agent_name'] ?? ''),
            'reason' => (string) ($l['pause_reason'] ?? ''), 'count' => 1, 'seconds' => (int) $l['duration_sec'],
        ], $logs);
        foreach ($rows as $row) {
            $r = $labelFor($row['reason']);
            $byReason[$r] = ['count' => ($byReason[$r]['count'] ?? 0) + $row['count'], 'sec' => ($byReason[$r]['sec'] ?? 0) + $row['seconds']];
            $a = $row['ext'];
            $byAgent[$a] = ['name' => ($byAgent[$a]['name'] ?? '') !== '' ? $byAgent[$a]['name'] : $row['name'],
                'count' => ($byAgent[$a]['count'] ?? 0) + $row['count'], 'sec' => ($byAgent[$a]['sec'] ?? 0) + $row['seconds']];
        }
        uasort($byReason, fn($x, $y) => $y['sec'] <=> $x['sec']);
        uasort($byAgent, fn($x, $y) => $y['sec'] <=> $x['sec']);
        $a = formatDate(strtotime($startDate) ?: time());
        $b = formatDate(strtotime($endDate) ?: time());
        return [
            'title' => t('pause_reports.title'),
            'period' => $a === $b ? $a : "{$a} – {$b}",
            'filters' => $filters,
            'kpis' => [
                [t('pause_reports.stat_total_breaks'), (string) $st['total_breaks'], ''],
                [t('pause_reports.stat_total_duration'), ReportExport::format($st['total_sec'], 'dur'), ''],
                [t('pause_reports.stat_avg_duration'), ReportExport::format($st['avg_sec'], 'dur'), ''],
                [t('pause_reports.stat_active_now'), (string) $st['active_breaks'], ''],
                [t('pause_reports.stat_top_reason'), (string) $st['top_reason'], ''],
            ],
            'sections' => [
                [
                    'title' => t('export.by_agent'),
                    'columns' => [[t('pause_reports.col_extension'), 'text'], [t('pause_reports.col_agent'), 'text'], [t('export.col_count'), 'int'], [t('pause_reports.col_total_duration'), 'dur']],
                    'rows' => array_map(fn($ext, $v) => [(string) $ext, $v['name'], $v['count'], $v['sec']], array_keys($byAgent), array_values($byAgent)),
                ],
                [
                    'title' => t('export.by_reason'),
                    'columns' => [[t('pause_reports.col_reason'), 'text'], [t('export.col_count'), 'int'], [t('pause_reports.col_total_duration'), 'dur']],
                    'rows' => array_map(fn($r, $v) => [$r, $v['count'], $v['sec']], array_keys($byReason), array_values($byReason)),
                ],
                [
                    'title' => t('pause_reports.summary_by_agent'),
                    'columns' => [[t('pause_reports.col_extension'), 'text'], [t('pause_reports.col_agent'), 'text'], [t('pause_reports.col_reason'), 'text'],
                        [t('export.col_count'), 'int'], [t('pause_reports.col_total_duration'), 'dur']],
                    'rows' => array_map(fn(array $row) => [$row['ext'], $row['name'], $labelFor($row['reason']), $row['count'], $row['seconds']], $rows),
                ],
                [
                    'title' => t('pause_reports.title'),
                    'columns' => [[t('pause_reports.col_extension'), 'text'], [t('pause_reports.col_agent'), 'text'], [t('pause_reports.col_reason'), 'text'],
                        [t('pause_reports.col_start'), 'datetime'], [t('pause_reports.col_end'), 'datetime'], [t('pause_reports.col_total_duration'), 'dur'], [t('pause_reports.col_status'), 'text']],
                    'rows' => array_map(fn($l) => [(string) $l['agent_extension'], $l['agent_name'], $labelFor((string) ($l['pause_reason'] ?? '')), strtotime((string) $l['start_time']),
                        $l['end_time'] ? strtotime((string) $l['end_time']) : '', (int) $l['duration_sec'],
                        $l['status'] === 'PAUSED' ? t('pause_reports.status_active') : t('pause_reports.status_completed')], $logs),
                ],
            ],
        ];
    }
}
