<?php
/**
 * Queue Logs tab inside templates/views/queue_reports/index.php.
 * Reuses the shared date range, queue filter, and top KPI tiles of Queue Reports
 * without duplicating the summary stat cards.
 */
$formatDuration = static function (int $seconds): string {
    $m = intdiv($seconds, 60);
    $s = $seconds % 60;
    return sprintf('%02d:%02d', $m, $s);
};
?>
<form method="GET" action="/queue-reports" autocomplete="off" class="u-d-flex u-gap-12 u-mb-16 u-wrap u-ai-center">
    <input type="hidden" name="tab" value="logs">
    <input type="hidden" name="date_range" value="<?php echo h($range); ?>">
    <?php if ($range === 'custom'): ?>
        <input type="hidden" name="start_date" value="<?php echo h($start_date); ?>">
        <input type="hidden" name="end_date" value="<?php echo h($end_date); ?>">
    <?php endif; ?>
    <?php if ($queue !== ''): ?>
        <input type="hidden" name="queue" value="<?php echo h($queue); ?>">
    <?php endif; ?>
    <input type="hidden" name="sl" value="<?php echo (int) $sl; ?>">
    <input type="hidden" name="size" value="<?php echo (int) $page_size; ?>">

    <select name="view_mode" class="form-control form-control-sm u-w-auto u-fw-700 u-primary" onchange="this.form.submit()">
        <option value="grouped" <?php echo $view_mode === 'grouped' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.mode_grouped')); ?></option>
        <option value="raw" <?php echo $view_mode === 'raw' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.mode_raw')); ?></option>
    </select>

    <select name="event" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
        <option value=""><?php echo h(t('queue_logs.all_events')); ?></option>
        <option value="ENTERQUEUE" <?php echo $event_filter === 'ENTERQUEUE' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_enterqueue')); ?></option>
        <option value="CONNECT" <?php echo $event_filter === 'CONNECT' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_connect')); ?></option>
        <option value="COMPLETECALLER" <?php echo $event_filter === 'COMPLETECALLER' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_completecaller')); ?></option>
        <option value="COMPLETEAGENT" <?php echo $event_filter === 'COMPLETEAGENT' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_completeagent')); ?></option>
        <option value="ABANDON" <?php echo $event_filter === 'ABANDON' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_abandon')); ?></option>
        <option value="RINGNOANSWER" <?php echo $event_filter === 'RINGNOANSWER' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_ringnoanswer')); ?></option>
        <option value="ADDMEMBER" <?php echo $event_filter === 'ADDMEMBER' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_addmember')); ?></option>
        <option value="REMOVEMEMBER" <?php echo $event_filter === 'REMOVEMEMBER' ? 'selected' : ''; ?>><?php echo h(t('queue_logs.event_removemember')); ?></option>
    </select>

    <select name="agent" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
        <option value=""><?php echo h(t('queue_logs.all_agents')); ?></option>
        <?php foreach ($agent_map as $ext => $name): ?>
            <option value="<?php echo h($ext); ?>" <?php echo $agent_filter === (string) $ext ? 'selected' : ''; ?>>
                <?php echo h(t('queue_logs.ext_prefix') . ' ' . $ext . ' - ' . $name); ?>
            </option>
        <?php endforeach; ?>
    </select>

    <div class="u-relative u-maxw-220">
        <i class="fas fa-search u-pos-absolute u-left-10 u-top-50pc u-transform-translatey-50pc u-muted u-fs-12 u-pointer-events-none"></i>
        <input type="text" name="search" class="form-control form-control-sm u-pl-28" placeholder="<?php echo h(t('queue_logs.search_placeholder')); ?>" value="<?php echo h($search_query); ?>">
    </div>

    <button type="submit" class="btn btn-icon btn-primary btn-sm" data-tip="<?php echo h(t('queue_logs.filter_tooltip')); ?>" aria-label="<?php echo h(t('queue_logs.filter_tooltip')); ?>"><i class="fas fa-filter" aria-hidden="true"></i></button>
    <?php if (!empty($event_filter) || !empty($agent_filter) || !empty($search_query) || $view_mode !== 'grouped'): ?>
        <a href="<?php echo h($url(['tab' => 'logs', 'event' => null, 'agent' => null, 'search' => null, 'view_mode' => null, 'page' => null])); ?>" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('common.reset')); ?>" aria-label="<?php echo h(t('common.reset')); ?>"><i class="fas fa-undo" aria-hidden="true"></i></a>
    <?php endif; ?>

    <div class="u-ml-auto u-d-inline-flex u-gap-8 u-ai-center">
        <button type="button" class="btn btn-icon btn-secondary btn-sm" id="btnToggleAllJourneys" onclick="toggleAllQueueJourneys()" data-tip="<?php echo h(t('queue_logs.btn_expand_all')); ?>" aria-label="<?php echo h(t('queue_logs.btn_expand_all')); ?>" style="<?php echo ($view_mode !== 'grouped' || empty($parsed_logs)) ? 'display: none;' : ''; ?>">
            <i class="fas fa-layer-group" aria-hidden="true"></i>
        </button>
        <a href="<?php echo h($url(['tab' => 'logs'])); ?>" data-spa-reload="current" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('queue_logs.refresh_tooltip')); ?>" aria-label="<?php echo h(t('queue_logs.refresh_tooltip')); ?>"><i class="fas fa-sync-alt" aria-hidden="true"></i></a>
    </div>
</form>

<div class="table-responsive">
    <?php
        $page_size = $page_size;
        require dirname(__DIR__, 2) . '/pagination_controls.php';
    ?>
    <?php if ($view_mode === 'grouped'): ?>
        <?php echo uiTableOpen([
            t('queue_logs.col_date'),
            t('queue_logs.col_caller'),
            t('queue_logs.col_queue'),
            t('queue_logs.col_status'),
            t('queue_logs.col_answering_agent'),
            t('queue_logs.col_hold_time'),
            t('queue_logs.col_talk_time'),
            t('queue_logs.col_journey'),
            ['label' => t('queue_logs.col_call_id'), 'class' => 'u-text-right'],
        ], ['search' => false]); ?>
            <?php if (empty($parsed_logs)): ?>
                <tr>
                    <td colspan="9" class="u-text-center u-muted u-p-30">
                        <i class="fas fa-search-minus u-fs-32 u-mb-8" style="display: block;"></i>
                        <?php echo t('queue_logs.empty'); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($parsed_logs as $idx => $c): ?>
                    <tr>
                        <td class="u-nowrap u-fw-600"><?php echo $c['datetime']; ?></td>
                        <td>
                            <strong class="u-primary">
                                <i class="fas fa-phone-alt u-fs-11 u-mr-4 u-opacity-0-7"></i>
                                <?php echo h($c['caller_num']); ?>
                            </strong>
                        </td>
                        <td><span class="badge badge-info"><?php echo h($c['queue_name']); ?></span></td>
                        <td>
                            <span class="badge <?php echo h($c['status_badge']); ?> u-fs-11">
                                <?php echo h($c['status_label']); ?>
                            </span>
                        </td>
                        <td>
                            <?php if (!empty($c['agent_ext'])): ?>
                                <strong><?php echo h($c['agent_ext']); ?></strong>
                                <?php if (!empty($c['agent_name'])): ?>
                                    <small class="u-muted u-fs-11" style="display: block;"><?php echo h($c['agent_name']); ?></small>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="u-muted u-fs-12">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="u-mono u-fs-12 u-fw-600 u-warning">
                                <i class="fas fa-hourglass-half u-fs-10 u-mr-3"></i>
                                <?php echo $formatDuration((int) $c['hold_sec']); ?>
                            </div>
                        </td>
                        <td>
                            <?php if ((int) $c['talk_sec'] > 0): ?>
                                <div class="u-mono u-fs-13 u-fw-700 u-success">
                                    <i class="fas fa-phone-volume u-fs-11 u-mr-4"></i>
                                    <?php echo $formatDuration((int) $c['talk_sec']); ?>
                                </div>
                            <?php else: ?>
                                <span class="u-muted u-fs-12 u-mono">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button type="button" class="btn btn-outline-primary btn-sm queue-journey-btn u-r-8 u-fw-700 keep-label" id="journey-btn-<?php echo (int) $idx; ?>" onclick="toggleQueueJourney('<?php echo (int) $idx; ?>')" data-tip="<?php echo h(t('queue_logs.journey_title')); ?>" aria-label="<?php echo h(t('queue_logs.journey_title')); ?>">
                                <i class="fas fa-route"></i> <?php echo sprintf(t('queue_logs.journey_steps'), $c['steps_count']); ?> <i class="fas fa-chevron-down queue-journey-icon u-fs-10 u-transition-transform-0-2s"></i>
                            </button>
                        </td>
                        <td class="u-text-right u-nowrap">
                            <?php if (!empty($c['has_recording']) && !empty($c['cdr_id'])): ?>
                                <?php if ($can_listen_all || (!empty($user_ext) && $c['agent_ext'] === $user_ext)): ?>
                                    <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="playCdrAudio(<?php echo (int) $c['cdr_id']; ?>, <?php echo jsArg((string) $c['caller_num']); ?>, <?php echo jsArg((string) $c['datetime']); ?>)" data-tip="<?php echo h(t('cdr_reports.listen_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.listen_tooltip')); ?>"><i class="fas fa-play" aria-hidden="true"></i></button>
                                    <a href="/api/cc_audio.php?id=<?php echo (int) $c['cdr_id']; ?>&amp;download=1" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('cdr_reports.download_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.download_tooltip')); ?>"><i class="fas fa-download" aria-hidden="true"></i></a>
                                <?php else: ?>
                                    <span class="badge badge-secondary u-fs-10" data-tip="<?php echo h(t('cdr_reports.locked_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.locked_tooltip')); ?>"><i class="fas fa-lock" aria-hidden="true"></i></span>
                                <?php endif; ?>
                            <?php endif; ?>
                            <code class="u-fs-11 u-muted u-bg-bg-input u-p-2-8 u-r-4" data-tip="<?php echo h('Call ID: ' . $c['call_id']); ?>">
                                <?php echo h(strlen($c['call_id']) > 16 ? substr($c['call_id'], 0, 16) . '…' : $c['call_id']); ?>
                            </code>
                        </td>
                    </tr>

                    <!-- Expandable call journey (timeline) row -->
                    <tr id="journey-row-<?php echo (int) $idx; ?>" class="queue-journey-row" style="display: none;">
                        <td class="u-p-16-20 u-bg-rgba-0-242-254-0-02 u-border-bottom-2-solid-border-color" colspan="9">
                            <div class="u-bg-bg-card u-bd-1-solid-border-color u-r-12 u-p-16-20 u-box-shadow-0-2-8-rgba-0-0-0-0-03">
                                <div class="u-d-flex u-jc-space-between u-ai-center u-mb-16 u-pb-8 u-border-bottom-1-solid-border-color u-wrap u-gap-8">
                                    <div class="u-fs-13 u-fw-700 u-text-main u-d-flex u-ai-center u-gap-8">
                                        <span class="u-w-24 u-h-24 u-r-8 u-bg-rgba-0-242-254-0-12 u-primary u-d-inline-flex u-ai-center u-jc-center u-fs-12">
                                            <i class="fas fa-route"></i>
                                        </span>
                                        <span><?php echo t('queue_logs.journey_title'); ?></span>
                                        <span class="badge badge-info u-fs-11"><?php echo sprintf(t('queue_logs.journey_steps'), $c['steps_count']); ?></span>
                                        <code class="u-fs-11 u-muted u-bg-bg-input u-p-2-8 u-r-4"><?php echo h($c['call_id']); ?></code>
                                    </div>
                                    <div class="u-fs-12 u-muted u-d-flex u-ai-center u-gap-10">
                                        <span><?php echo t('queue_logs.journey_wait'); ?>: <strong class="u-warning"><?php echo $formatDuration((int) $c['hold_sec']); ?></strong></span>
                                        <span>•</span>
                                        <span><?php echo t('queue_logs.journey_talk'); ?>: <strong class="u-success"><?php echo $formatDuration((int) $c['talk_sec']); ?></strong></span>
                                        <span>•</span>
                                        <span><?php echo t('queue_logs.journey_total'); ?>: <strong class="u-primary"><?php echo $formatDuration((int) $c['total_sec']); ?></strong></span>
                                    </div>
                                </div>

                                <div class="u-relative u-pl-24 u-ml-8 u-border-left-2-dashed-border-color">
                                    <?php foreach ($c['steps'] as $step): ?>
                                        <div class="u-relative u-mb-10">
                                            <div class="ql-timeline-dot" style="border-color: <?php echo $step['node_color']; ?>;">
                                                <div class="ql-timeline-dot-inner" style="background: <?php echo $step['node_color']; ?>;"></div>
                                            </div>
                                            <div class="u-d-flex u-jc-space-between u-ai-center u-gap-12 u-bg-bg-input u-p-8-12 u-r-8 u-bd-1-solid-border-color u-wrap">
                                                <div class="u-d-flex u-ai-center u-gap-10 u-wrap">
                                                    <span class="u-mono u-fs-11 u-fw-700 u-muted u-bg-bg-card u-p-2-8 u-r-4 u-bd-1-solid-border-color">
                                                        <?php echo $step['time']; ?>
                                                    </span>
                                                    <span class="u-fs-13 u-fw-700 u-text-main">
                                                        <i class="fas <?php echo h($step['icon']); ?> u-primary u-fs-11 u-mr-4"></i>
                                                        <?php echo $step['title']; ?>
                                                    </span>
                                                    <span class="badge <?php echo h($step['badge']); ?> u-fs-10 u-p-2-8">
                                                        <?php echo h($step['event']); ?>
                                                    </span>
                                                    <span class="u-muted u-fs-12">
                                                        <?php echo $step['detail']; ?>
                                                    </span>
                                                </div>
                                                <div class="u-fs-11 u-muted u-mono">
                                                    #<?php echo (int) $step['id']; ?>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php echo uiTableClose(); ?>
    <?php else: ?>
        <?php echo uiTableOpen([
            t('queue_logs.col_date'),
            t('queue_logs.col_event'),
            t('queue_logs.col_queue'),
            ['label' => t('queue_logs.col_agent'), 'class' => 'col-hide-mobile'],
            ['label' => t('queue_logs.col_call_id'), 'class' => 'col-hide-mobile'],
            t('queue_logs.col_detail'),
        ], ['search' => false]); ?>
            <?php if (empty($parsed_logs)): ?>
                <tr>
                    <td colspan="6" class="u-text-center u-muted u-p-30">
                        <i class="fas fa-search-minus u-fs-32 u-mb-8" style="display: block;"></i>
                        <?php echo t('queue_logs.empty'); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php
                    $queueLogBadgeMap = [
                        'CONNECT' => 'success', 'COMPLETECALLER' => 'success', 'COMPLETEAGENT' => 'success',
                        'ABANDON' => 'danger', 'EXITWITHTIMEOUT' => 'danger',
                        'RINGNOANSWER' => 'warning',
                    ];
                ?>
                <?php foreach ($parsed_logs as $log): ?>
                    <tr>
                        <td class="u-nowrap"><?php echo $log['datetime']; ?></td>
                        <td>
                            <?php echo uiStatusBadge($log['event'], $queueLogBadgeMap, 'info'); ?>
                        </td>
                        <td><span class="badge badge-info"><?php echo h($log['queue_name']); ?></span></td>
                        <td class="col-hide-mobile">
                            <?php if (!empty($log['agent_ext'])): ?>
                                <strong><?php echo h($log['agent_ext']); ?></strong> - <?php echo h($log['agent_name']); ?>
                            <?php else: ?>
                                <span class="u-muted"><?php echo h($log['agent']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="col-hide-mobile u-mono u-fs-12 u-muted"><?php echo h($log['call_id']); ?></td>
                        <td class="u-fs-13">
                            <?php
                            if ($log['event'] === 'CONNECT') {
                                echo t('queue_logs.detail_wait_time') . ': <strong>' . h($log['data1']) . ' ' . h(t('common.sec_short')) . '</strong> | ' . t('queue_logs.detail_ring') . ': ' . h($log['data3']) . ' ' . h(t('common.sec_short'));
                            } elseif ($log['event'] === 'COMPLETECALLER' || $log['event'] === 'COMPLETEAGENT') {
                                echo t('queue_logs.detail_wait') . ': ' . h($log['data1']) . ' ' . h(t('common.sec_short')) . ' | ' . t('queue_logs.detail_talk_time') . ': <strong>' . h($log['data2']) . ' ' . h(t('common.sec_short')) . '</strong> (' . t('queue_logs.detail_queue_pos') . ': ' . h($log['data3']) . ')';
                            } elseif ($log['event'] === 'ABANDON') {
                                echo t('queue_logs.detail_abandoned_pos') . ': ' . h($log['data1']) . ' | ' . t('queue_logs.detail_wait_time_short') . ': <strong>' . h($log['data3']) . ' ' . h(t('common.sec_short')) . '</strong>';
                            } elseif ($log['event'] === 'RINGNOANSWER') {
                                echo sprintf(t('queue_logs.detail_rang_no_answer'), h($log['data1']));
                            } elseif ($log['event'] === 'ENTERQUEUE') {
                                echo t('queue_logs.detail_caller_number') . ': <strong>' . h($log['data2']) . '</strong>';
                            } else {
                                echo h(t('queue_logs.detail_raw_data') . ": {$log['data1']} {$log['data2']} {$log['data3']}");
                            }
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php echo uiTableClose(); ?>
    <?php endif; ?>
</div>

<?php
    $page = $current_page;
    $page_size = $page_size;
    $total_pages = $total_pages;
    $total_rows = $total_records;
    require dirname(__DIR__, 2) . '/pagination.php';
?>

<?php require dirname(__DIR__, 2) . '/cdr_audio_player.php'; ?>

<script>
window.QUEUE_LOGS_I18N = {
    collapse_all: <?php echo jsValue(t('queue_logs.btn_collapse_all')); ?>,
    expand_all: <?php echo jsValue(t('queue_logs.btn_expand_all')); ?>
};
</script>
<script src="<?php echo asset('/assets/js/queue_logs.js'); ?>"></script>
