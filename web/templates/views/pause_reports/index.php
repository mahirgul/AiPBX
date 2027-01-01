<?php
$can_view_reasons = !empty($can_view_reasons) || !empty($can_manage_reasons);
$active_tab = ($active_tab ?? 'reports') === 'reasons' && $can_view_reasons ? 'reasons' : 'reports';
$pauseTabs = [
    'reports' => ['label' => t('pause_reports.tab_reports', 'Break Report'), 'icon' => 'fa-chart-column'],
    'reasons' => ['label' => t('pause_reports.tab_reasons', 'Break Reasons'), 'icon' => 'fa-mug-hot'],
];
?>
<div class="card page-header-card">
    <?php echo uiPageHeaderOpen('fa-mug-hot', t('pause_reports.header_title'), 'pauseReportHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>
<span id="prExportActions" class="u-d-inline-flex u-gap-8" style="<?php echo $active_tab === 'reasons' ? 'display: none;' : ''; ?>"><?php require dirname(__DIR__, 2) . '/export_buttons.php'; ?></span>
<?php echo uiPageHeaderClose(); ?>
<?php if ($can_view_reasons): ?>
    <?php echo uiTabs($pauseTabs, $active_tab); ?>
<?php endif; ?>

        <?php echo uiHelpBoxOpen('pauseReportHelpBox', t('pause_reports.help_title')); ?>
        <?php echo t('pause_reports.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>
</div>

<div data-tab-pane="reports"<?php echo $active_tab === 'reports' ? '' : ' hidden'; ?>>
<div class="card">
    <!-- Filter Form -->
    <form method="GET" action="/pause-reports" autocomplete="off" class="u-d-flex u-wrap u-gap-12 u-ai-flex-end">
        <?php $date_range = $date_range ?? 'custom'; ?>
        <div class="u-d-flex u-col u-gap-4">
            <label class="u-muted u-fw-600 u-fs-12"><?php echo t('pause_reports.field_period'); ?></label>
            <select name="date_range" class="form-control form-control-sm u-w-auto" onchange="document.getElementById('prCustom').style.display = this.value === 'custom' ? 'flex' : 'none'; if (this.value !== 'custom') this.form.submit();">
                <?php foreach (['today', 'yesterday', 'week', 'month', 'quarter', 'custom'] as $r): ?>
                    <option value="<?php echo $r; ?>" <?php echo $date_range === $r ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('cdr_reports.range_' . $r)); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div id="prCustom" class="u-gap-12 u-ai-flex-end" style="display: <?php echo $date_range === 'custom' ? 'flex' : 'none'; ?>;">
            <div class="u-d-flex u-col u-gap-4">
                <label class="u-muted u-fw-600 u-fs-12"><?php echo t('pause_reports.field_start_date'); ?></label>
                <input type="date" name="start_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($start_date); ?>">
            </div>
            <div class="u-d-flex u-col u-gap-4">
                <label class="u-muted u-fw-600 u-fs-12"><?php echo t('pause_reports.field_end_date'); ?></label>
                <input type="date" name="end_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($end_date); ?>">
            </div>
        </div>

        <?php if ($can_view_all): ?>
            <div class="u-d-flex u-col u-gap-4">
                <label class="u-muted u-fw-600 u-fs-12"><?php echo t('pause_reports.field_agent_filter'); ?></label>
                <select name="agent_filter" class="form-control form-control-sm u-minw-180">
                    <option value=""><?php echo t('pause_reports.all_agents'); ?></option>
                    <?php foreach ($agents as $a):
                        $sel = $agent_filter === $a['agent_extension'] ? 'selected' : '';
                    ?>
                        <option value="<?php echo htmlspecialchars($a['agent_extension']); ?>" <?php echo $sel; ?>>
                            <?php echo htmlspecialchars($a['agent_name'] ? "{$a['agent_name']} ({$a['agent_extension']})" : $a['agent_extension']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <div class="u-d-flex u-col u-gap-4">
            <label class="u-muted u-fw-600 u-fs-12"><?php echo t('pause_reports.field_reason_filter'); ?></label>
            <?php $reasonMetaMap = $reason_meta_map ?? (class_exists('PauseReasonRepository') ? PauseReasonRepository::mapByName() : []); ?>
            <select name="reason_filter" class="form-control form-control-sm u-minw-160">
                <option value=""><?php echo t('pause_reports.all_reasons'); ?></option>
                <?php foreach ($reasons_list as $r):
                    $sel = $reason_filter === $r ? 'selected' : '';
                    $rLabel = class_exists('PauseReasonRepository')
                        ? PauseReasonRepository::displayNameForRaw((string) $r, $reasonMetaMap)
                        : (string) $r;
                ?>
                    <option value="<?php echo htmlspecialchars($r); ?>" <?php echo $sel; ?>><?php echo htmlspecialchars($rLabel); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <button type="submit" class="btn btn-icon btn-primary btn-sm" data-tip="<?php echo h(t('pause_reports.filter_tooltip')); ?>" aria-label="<?php echo h(t('pause_reports.filter_tooltip')); ?>"><i class="fas fa-filter"></i></button>
        <a href="/pause-reports" data-spa-reload="true" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('pause_reports.reset_tooltip')); ?>" aria-label="<?php echo h(t('pause_reports.reset_tooltip')); ?>"><i class="fas fa-undo"></i></a>
    </form>
</div>

<!-- Statistics Overview Cards -->
<div class="u-d-grid u-gtc-repeat-4-1fr u-gap-20 u-mb-20">
    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('pause_reports.stat_total_breaks'); ?></div>
        <div class="u-fs-28 u-fw-800 u-mt-6 u-primary">
            <?php echo $total_breaks; ?>
        </div>
        <?php if ($active_breaks > 0): ?>
            <div class="u-fs-12 u-warning u-mt-4 u-fw-600">
                <i class="fas fa-running"></i> <?php echo sprintf(t('pause_reports.stat_active_now'), $active_breaks); ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('pause_reports.stat_total_duration'); ?></div>
        <div class="u-fs-28 u-fw-800 u-mt-6 u-warning">
            <?php echo PauseReportRepository::formatSeconds($total_sec); ?>
        </div>
        <?php $workSec = (int) (($summary ?? [])['shift_seconds'] ?? 0); ?>
        <?php if ($workSec > 0): ?>
            <div class="u-fs-12 u-muted u-mt-4 u-fw-600">
                <?php echo htmlspecialchars(sprintf(t('pause_reports.of_work_time'), PauseReportRepository::formatSeconds($workSec), number_format($total_sec * 100 / $workSec, 1))); ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('pause_reports.stat_avg_duration'); ?></div>
        <div class="u-fs-28 u-fw-700 u-mt-8 u-c-info">
            <?php echo PauseReportRepository::formatSeconds($avg_sec); ?>
        </div>
    </div>

    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('pause_reports.stat_top_reason'); ?></div>
        <div class="u-fs-24 u-fw-700 u-mt-8 u-success u-nowrap u-of-hidden u-text-overflow-ellipsis">
            <?php echo htmlspecialchars($top_reason); ?>
        </div>
    </div>
</div>

<?php
// Time per reason and per agent over the whole period (PauseReportRepository::summary()).
$summary = $summary ?? ['by_reason' => [], 'by_agent' => [], 'seconds' => 0, 'shift_seconds' => 0];
$workTotal = (int) ($summary['shift_seconds'] ?? 0);
$pct = static fn(int $part, int $whole): string => $whole > 0 ? number_format($part * 100 / $whole, 1) . '%' : '–';
$sumMeta = $reason_meta_map ?? (class_exists('PauseReasonRepository') ? PauseReasonRepository::mapByName() : []);
$sumLabel = static function (string $raw) use ($sumMeta): string {
    if ($raw === '') {
        return (string) t('pause_reports.other');
    }
    $label = class_exists('PauseReasonRepository') ? PauseReasonRepository::displayNameForRaw($raw, $sumMeta) : $raw;
    $icon = !empty($sumMeta[$raw]['icon']) ? (string) $sumMeta[$raw]['icon'] . ' ' : '';
    return $icon . $label;
};
$sumReasons = array_keys($summary['by_reason']);
?>
<?php if ($summary['by_reason'] !== [] || $summary['by_agent'] !== []): ?>
<div class="card">
    <?php if ($summary['by_reason'] !== []): ?>
    <h3 class="u-fs-16 u-fw-700 u-mb-12"><i class="fas fa-chart-pie"></i> <?php echo htmlspecialchars(t('pause_reports.summary_by_reason')); ?><?php echo uiHint(t('pause_reports.summary_note')); ?></h3>
    <?php echo uiTableOpen([
        t('pause_reports.col_reason'),
        t('export.col_count'),
        t('pause_reports.col_total_duration'),
        t('pause_reports.col_avg'),
        t('pause_reports.col_share'),
        $workTotal > 0 ? t('pause_reports.col_share_work') : null,
    ], ['search' => false]); ?>
        <?php foreach ($summary['by_reason'] as $raw => $v):
            $share = $summary['seconds'] > 0 ? round($v['seconds'] * 100 / $summary['seconds'], 1) : 0.0;
        ?>
            <tr>
                <td class="u-fw-700"><?php echo htmlspecialchars($sumLabel((string) $raw)); ?></td>
                <td><?php echo (int) $v['count']; ?></td>
                <td class="u-fw-700"><?php echo htmlspecialchars(PauseReportRepository::formatSeconds((int) $v['seconds'])); ?></td>
                <td><?php echo htmlspecialchars(PauseReportRepository::formatSeconds($v['count'] > 0 ? intdiv((int) $v['seconds'], (int) $v['count']) : 0)); ?></td>
                <td data-order="<?php echo htmlspecialchars((string) $share); ?>">
                    <progress max="100" value="<?php echo htmlspecialchars((string) $share); ?>"></progress>
                    <?php echo htmlspecialchars(number_format($share, 1)); ?>%
                </td>
                <?php if ($workTotal > 0): ?>
                    <td><?php echo htmlspecialchars($pct((int) $v['seconds'], $workTotal)); ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
    <?php endif; ?>

    <h3 class="u-fs-16 u-fw-700 <?php echo $summary['by_reason'] !== [] ? 'u-mt-20 ' : ''; ?>u-mb-12"><i class="fas fa-user-clock"></i> <?php echo htmlspecialchars(t('pause_reports.summary_by_agent')); ?><?php if ($summary['by_reason'] === []): ?><?php echo uiHint(t('pause_reports.summary_note')); ?><?php endif; ?></h3>
    <?php
    $agentCols = [t('pause_reports.col_agent'), t('pause_reports.col_extension'), t('pause_reports.col_shift')];
    foreach ($sumReasons as $raw) {
        $agentCols[] = htmlspecialchars($sumLabel((string) $raw));   // uiTableOpen() writes labels as HTML
    }
    $agentCols[] = t('pause_reports.col_break_total');
    $agentCols[] = t('pause_reports.col_break_pct');
    $agentCols[] = t('pause_reports.col_available');
    echo uiTableOpen($agentCols);
    ?>
        <?php foreach ($summary['by_agent'] as $ext => $a): ?>
            <tr>
                <td class="u-fw-700"><?php echo htmlspecialchars($a['name'] !== '' ? $a['name'] : '-'); ?></td>
                <td><span class="badge badge-info"><i class="fas fa-phone"></i> <?php echo htmlspecialchars((string) $ext); ?></span></td>
                <?php $work = (int) $a['shift_seconds']; ?>
                <td class="u-fw-700" data-order="<?php echo $work; ?>"><?php echo $work > 0 ? htmlspecialchars(PauseReportRepository::formatSeconds($work)) : '<span class="u-muted">–</span>'; ?></td>
                <?php foreach ($sumReasons as $raw):
                    $sec = (int) ($a['reasons'][$raw] ?? 0);
                ?>
                    <td data-order="<?php echo $sec; ?>">
                        <?php if ($sec > 0): ?>
                            <?php echo htmlspecialchars(PauseReportRepository::formatSeconds($sec)); ?>
                            <?php if ($work > 0): ?><span class="u-muted u-fs-12">(<?php echo htmlspecialchars($pct($sec, $work)); ?>)</span><?php endif; ?>
                        <?php else: ?>
                            <span class="u-muted">–</span>
                        <?php endif; ?>
                    </td>
                <?php endforeach; ?>
                <td class="u-fw-700" data-order="<?php echo (int) $a['seconds']; ?>"><?php echo htmlspecialchars(PauseReportRepository::formatSeconds((int) $a['seconds'])); ?></td>
                <td data-order="<?php echo $work > 0 ? round($a['seconds'] * 1000 / $work) : -1; ?>"><?php echo htmlspecialchars($pct((int) $a['seconds'], $work)); ?></td>
                <td data-order="<?php echo max(0, $work - (int) $a['seconds']); ?>"><?php echo $work > 0 ? htmlspecialchars(PauseReportRepository::formatSeconds(max(0, $work - (int) $a['seconds']))) : '<span class="u-muted">–</span>'; ?></td>
            </tr>
        <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
</div>
<?php endif; ?>

<?php if (!empty($shifts)): ?>
<div class="card">
    <h3 class="u-fs-16 u-fw-700 u-mb-12"><i class="fas fa-business-time"></i> <?php echo htmlspecialchars(t('pause_reports.shifts_title')); ?><?php echo uiHint(t('pause_reports.shifts_note')); ?></h3>
    <?php echo uiTableOpen([
        t('pause_reports.col_agent'),
        t('pause_reports.col_extension'),
        t('pause_reports.col_shift_start'),
        t('pause_reports.col_shift_end'),
        t('pause_reports.col_shift'),
        t('pause_reports.col_shift_end_reason'),
    ]); ?>
        <?php foreach ($shifts as $sh):
            $open = ($sh['status'] ?? '') === 'OPEN';
        ?>
            <tr>
                <td class="u-fw-700"><?php echo htmlspecialchars((string) ($sh['agent_name'] ?: '-')); ?></td>
                <td><span class="badge badge-info"><i class="fas fa-phone"></i> <?php echo htmlspecialchars((string) $sh['agent_extension']); ?></span></td>
                <td data-order="<?php echo (int) strtotime((string) $sh['start_time']); ?>"><?php echo htmlspecialchars(formatDateTime((string) $sh['start_time'], true)); ?></td>
                <td data-order="<?php echo $sh['end_time'] ? (int) strtotime((string) $sh['end_time']) : PHP_INT_MAX; ?>"><?php echo $sh['end_time'] ? htmlspecialchars(formatDateTime((string) $sh['end_time'], true)) : '<span class="u-warning u-fw-700">' . htmlspecialchars(t('pause_reports.ongoing')) . '</span>'; ?></td>
                <td class="u-fw-700" data-order="<?php echo (int) $sh['duration_sec']; ?>"><?php echo htmlspecialchars(PauseReportRepository::formatSeconds((int) $sh['duration_sec'])); ?></td>
                <td>
                    <span class="badge <?php echo $open ? 'badge-success' : (($sh['end_reason'] ?? '') === 'idle' ? 'badge-warning' : 'badge-info'); ?>">
                        <?php echo htmlspecialchars(PauseReportController::shiftEndLabel($sh)); ?>
                    </span>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
</div>
<?php endif; ?>

<div class="card">


    <!-- Detailed Logs Table -->
    <?php echo uiTableOpen([
        t('pause_reports.col_agent'),
        t('pause_reports.col_extension'),
        t('pause_reports.col_reason'),
        t('pause_reports.col_start'),
        t('pause_reports.col_end'),
        t('pause_reports.col_total_duration'),
        t('pause_reports.col_status'),
    ]); ?>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="7" class="u-text-center u-p-30 u-muted">
                            <i class="fas fa-coffee u-fs-32 u-mb-12" style="display: block;"></i>
                            <?php echo t('pause_reports.empty'); ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php
                    foreach ($logs as $l):
                        $is_active = ($l['status'] === 'PAUSED');
                        $rawReason = (string) ($l['pause_reason'] ?? '');
                        $rMeta = $reasonMetaMap[$rawReason] ?? null;
                        $maxSec = ($rMeta && !empty($rMeta['max_minutes'])) ? ((int) $rMeta['max_minutes'] * 60) : 0;
                        $isExceeded = ($maxSec > 0 && (int) $l['duration_sec'] > $maxSec && !empty($rMeta['warn_on_exceed']));
                        $rIcon = ($rMeta && !empty($rMeta['icon'])) ? (string) $rMeta['icon'] : '☕';
                        $rDisplay = class_exists('PauseReasonRepository')
                            ? PauseReasonRepository::displayNameForRaw($rawReason, $reasonMetaMap)
                            : $rawReason;
                    ?>
                        <tr>
                            <td class="u-fw-700"><?php echo htmlspecialchars($l['agent_name'] ?: '-'); ?></td>
                            <td>
                                <span class="badge badge-info"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($l['agent_extension']); ?></span>
                            </td>
                            <td>
                                <span class="badge badge-warning u-fs-13">
                                    <?php echo htmlspecialchars($rIcon . ' ' . $rDisplay); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars(formatDateTime($l['start_time'], true)); ?></td>
                            <td>
                                <?php echo $endTimeFormatted = $l['end_time'] ? htmlspecialchars(formatDateTime($l['end_time'], true)) : '<span class="u-warning u-fw-700">' . t('pause_reports.ongoing') . '</span>'; ?>
                            </td>
                            <td class="u-fw-700">
                                <?php echo PauseReportRepository::formatSeconds($l['duration_sec']); ?>
                                <?php if ($isExceeded): ?>
                                    <span class="badge badge-danger u-fs-11 u-ml-6" title="<?php echo (int) $rMeta['max_minutes']; ?> <?php echo htmlspecialchars(t('common.min_short')); ?>"><i class="fas fa-exclamation-triangle"></i> +<?php echo (int) ceil(((int) $l['duration_sec'] - $maxSec) / 60); ?> <?php echo htmlspecialchars(t('common.min_short')); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($is_active): ?>
                                    <span class="badge badge-warning u-animation-pulse-1-5s-infinite"><i class="fas fa-spinner fa-spin"></i> <?php echo t('pause_reports.status_active'); ?></span>
                                <?php else: ?>
                                    <span class="badge badge-success"><i class="fas fa-check"></i> <?php echo t('pause_reports.status_completed'); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>
</div>

<?php if ($can_view_reasons): ?>
<div data-tab-pane="reasons"<?php echo $active_tab === 'reasons' ? '' : ' hidden'; ?>>
    <?php require __DIR__ . '/_reasons_tab.php'; ?>
</div>
<script>
(function () {
    const exp = document.getElementById('prExportActions');
    const bar = document.querySelector('.page-header-card .ui-tabs');
    if (!bar) return;
    bar.addEventListener('tabchange', function (ev) {
        const tab = ev.detail || 'reports';
        if (exp) exp.style.display = tab === 'reasons' ? 'none' : '';
        try {
            const url = new URL(window.location.href);
            url.pathname = '/pause-reports';
            if (tab === 'reasons') url.searchParams.set('tab', 'reasons');
            else url.searchParams.delete('tab');
            window.history.replaceState({}, '', url.pathname + url.search);
        } catch (_) {}
    });
})();
</script>
<?php endif; ?>
