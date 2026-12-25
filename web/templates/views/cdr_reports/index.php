<?php
// Call direction: icon, colour and label (see CdrCallAnalyzer).
$dir_meta = [
    CdrCallAnalyzer::INBOUND => ['fa-right-to-bracket', 'var(--success)', t('cdr_reports.dir_inbound')],
    CdrCallAnalyzer::OUTBOUND => ['fa-right-from-bracket', 'var(--primary)', t('cdr_reports.dir_outbound')],
    CdrCallAnalyzer::INTERNAL => ['fa-building', 'var(--text-muted)', t('cdr_reports.dir_internal')],
    CdrCallAnalyzer::TRANSIT => ['fa-shuffle', 'var(--purple)', t('cdr_reports.dir_transit')],
];
$grouped_mode = ($view_mode ?? 'grouped') === 'grouped';
$phonebook_names = $phonebook_names ?? [];
// "Save to address book" next to the outside party of a call that is not in it yet.
$contactButton = function (string $number, string $name, string $direction, string $side) use ($can_add_contact): string {
    $outside = ($side === 'in' && $direction === CdrCallAnalyzer::INBOUND) || ($side === 'out' && $direction === CdrCallAnalyzer::OUTBOUND);
    if (empty($can_add_contact) || $name !== '' || !$outside || strlen(preg_replace('/\D/', '', $number) ?? '') < 5) {
        return '';
    }
    return ' <a href="/phonebook?add=' . rawurlencode($number) . '" class="u-fs-11 u-muted" title="' . htmlspecialchars(t('phonebook.save_from_call')) . '"><i class="fas fa-user-plus"></i></a>';
};
$filter_url = function (array $override) {
    $q = array_merge($_GET, $override);
    unset($q['page']);
    return '/cdr-reports?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null));
};
?>
<div class="card page-header-card">
    <?php echo uiPageHeaderOpen('fa-file-audio', t('cdr_reports.title'), 'cdrHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

<?php require dirname(__DIR__, 2) . '/export_buttons.php'; ?>
            <a href="/cdr-reports" data-spa-reload="current" class="btn btn-icon btn-secondary btn-sm" title="<?php echo t('cdr_reports.refresh_tooltip'); ?>"><i class="fas fa-sync-alt"></i></a>
<?php echo uiPageHeaderClose(); ?>

        <?php echo uiHelpBoxOpen('cdrHelpBox', t('cdr_reports.help_title')); ?>
        <?php echo t('cdr_reports.help_body'); ?><br>
        <?php echo t('cdr_reports.help_body2'); ?>
<?php echo uiHelpBoxClose(); ?>

</div>

<!-- Statistics Overview -->
<div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-20 u-mb-20">
    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('cdr_reports.stat_total'); ?></div>
        <div class="u-fs-28 u-fw-800 u-mt-6 u-text-main"><?php echo $stat_total; ?></div>
        <div class="u-muted u-fs-12 u-mt-4"><?php echo t('cdr_reports.stat_total_desc'); ?></div>
    </div>

    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('cdr_reports.stat_answered'); ?></div>
        <div class="u-fs-28 u-fw-800 u-mt-6 u-success"><?php echo $stat_answered; ?> <span class="u-fs-14 u-muted u-fw-600">(<?php echo formatPct($answer_rate); ?>)</span></div>
        <div class="u-muted u-fs-12 u-mt-4"><?php echo t('cdr_reports.stat_answered_desc'); ?></div>
    </div>

    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('cdr_reports.stat_talk_time'); ?></div>
        <div class="u-fs-28 u-fw-800 u-mt-6 u-primary"><?php echo round($stat_total_billsec / 60, 1); ?> <span class="u-fs-14 u-muted u-fw-600"><?php echo t('common.min_short'); ?></span></div>
        <div class="u-muted u-fs-12 u-mt-4"><?php echo t('cdr_reports.stat_talk_time_desc'); ?></div>
    </div>

    <div class="card u-mb-0">
        <div class="u-muted u-fs-13 u-fw-600"><?php echo t('cdr_reports.stat_recordings'); ?></div>
        <div class="u-fs-28 u-fw-800 u-mt-6 u-warning"><?php echo $stat_recordings_count; ?></div>
        <div class="u-muted u-fs-12 u-mt-4"><?php echo t('cdr_reports.stat_recordings_desc'); ?></div>
    </div>
</div>

<?php if ($grouped_mode && $stat_total > 0): ?>
<div class="u-flex-gap u-wrap u-mb-20">
    <?php foreach ($dir_meta as $dk => [$dicon, $dcolor, $dlabel]): ?>
        <a href="<?php echo htmlspecialchars($filter_url(['direction' => $direction_filter === $dk ? '' : $dk])); ?>"
           class="card u-mb-0" style="flex: 1; min-width: 160px; padding: 12px 16px; display: flex; align-items: center; gap: 12px; text-decoration: none; <?php echo $direction_filter === $dk ? 'outline: 2px solid ' . $dcolor . ';' : ''; ?>"
           title="<?php echo htmlspecialchars(t('cdr_reports.dir_filter_tooltip')); ?>">
            <i class="fas <?php echo $dicon; ?>" style="font-size: 20px; color: <?php echo $dcolor; ?>;"></i>
            <div>
                <div class="u-fs-20 u-fw-800 u-text-main"><?php echo (int) $stat_directions[$dk]; ?></div>
                <div class="u-muted u-fs-12"><?php echo $dlabel; ?></div>
            </div>
        </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
    <!-- Filter Form Bar -->
    <form class="u-d-flex u-gap-12 u-mb-20 u-wrap u-ai-center u-bg-bg-input u-p-16 u-r-12 u-bd-1-solid-border-color" method="GET" autocomplete="off">
        <select name="date_range" id="date_range_select" class="form-control form-control-sm u-w-auto" onchange="toggleCustomDates(); if (this.value !== 'custom') this.form.submit();">
            <option value="today" <?php echo $date_filter === 'today' ? 'selected' : ''; ?>><?php echo t('cdr_reports.range_today'); ?></option>
            <option value="yesterday" <?php echo $date_filter === 'yesterday' ? 'selected' : ''; ?>><?php echo t('cdr_reports.range_yesterday'); ?></option>
            <option value="week" <?php echo $date_filter === 'week' ? 'selected' : ''; ?>><?php echo t('cdr_reports.range_week'); ?></option>
            <option value="month" <?php echo $date_filter === 'month' ? 'selected' : ''; ?>><?php echo t('cdr_reports.range_month'); ?></option>
            <option value="custom" <?php echo $date_filter === 'custom' ? 'selected' : ''; ?>><?php echo t('cdr_reports.range_custom'); ?></option>
        </select>

        <div id="custom_date_inputs" style="display: <?php echo $date_filter === 'custom' ? 'flex' : 'none'; ?>; gap: 8px; align-items: center;">
            <input type="date" name="start_date" class="form-control form-control-sm u-w-auto" value="<?php echo htmlspecialchars($start_date); ?>">
            <span class="u-muted u-fs-12">-</span>
            <input type="date" name="end_date" class="form-control form-control-sm u-w-auto" value="<?php echo htmlspecialchars($end_date); ?>">
        </div>

        <select name="status" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
            <option value=""><?php echo t('cdr_reports.all_statuses'); ?></option>
            <option value="ANSWERED" <?php echo $status_filter === 'ANSWERED' ? 'selected' : ''; ?>><?php echo t('cdr_reports.status_answered'); ?></option>
            <option value="NO ANSWER" <?php echo $status_filter === 'NO ANSWER' ? 'selected' : ''; ?>><?php echo t('cdr_reports.status_no_answer'); ?></option>
            <option value="BUSY" <?php echo $status_filter === 'BUSY' ? 'selected' : ''; ?>><?php echo t('cdr_reports.status_busy'); ?></option>
            <option value="FAILED" <?php echo $status_filter === 'FAILED' ? 'selected' : ''; ?>><?php echo t('cdr_reports.status_failed'); ?></option>
            <option value="ABANDON" <?php echo $status_filter === 'ABANDON' ? 'selected' : ''; ?>><?php echo t('cdr_reports.status_abandon'); ?></option>
        </select>

        <?php if ($can_view_all): ?>
        <select name="agent" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
            <option value=""><?php echo t('cdr_reports.all_agents'); ?></option>
            <?php foreach ($agents as $ag): ?>
                <option value="<?php echo htmlspecialchars($ag['extension']); ?>" <?php echo $agent_filter === $ag['extension'] ? 'selected' : ''; ?>>
                    <?php echo t('cdr_reports.ext_prefix'); ?> <?php echo htmlspecialchars($ag['extension']); ?> - <?php echo htmlspecialchars($ag['full_name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>

        <select name="device" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
            <option value=""><?php echo t('cdr_reports.all_devices'); ?></option>
            <option value="mobil" <?php echo ($device_filter ?? '') === 'mobil' ? 'selected' : ''; ?>><?php echo t('cdr_reports.device_mobile'); ?></option>
            <option value="webrtc" <?php echo ($device_filter ?? '') === 'webrtc' ? 'selected' : ''; ?>><?php echo t('cdr_reports.device_webrtc'); ?></option>
            <option value="sip" <?php echo ($device_filter ?? '') === 'sip' ? 'selected' : ''; ?>><?php echo t('cdr_reports.device_sip'); ?></option>
        </select>

        <?php if ($grouped_mode): ?>
        <select name="direction" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
            <option value=""><?php echo t('cdr_reports.all_directions'); ?></option>
            <?php foreach ($dir_meta as $dk => [, , $dlabel]): ?>
                <option value="<?php echo $dk; ?>" <?php echo $direction_filter === $dk ? 'selected' : ''; ?>><?php echo $dlabel; ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (!empty($trunks)): ?>
        <select name="trunk" class="form-control form-control-sm u-w-auto" onchange="this.form.submit()">
            <option value=""><?php echo t('cdr_reports.all_trunks'); ?></option>
            <?php foreach ($trunks as $tn => $tt): ?>
                <option value="<?php echo htmlspecialchars($tn); ?>" <?php echo $trunk_filter === $tn ? 'selected' : ''; ?>><?php echo htmlspecialchars($tt); ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php endif; ?>

        <select name="view_mode" class="form-control form-control-sm u-fw-600 u-w-auto" onchange="this.form.submit()">
            <option value="grouped" <?php echo ($view_mode ?? 'grouped') === 'grouped' ? 'selected' : ''; ?>><?php echo t('cdr_reports.mode_grouped'); ?></option>
            <option value="raw" <?php echo ($view_mode ?? 'grouped') === 'raw' ? 'selected' : ''; ?>><?php echo t('cdr_reports.mode_raw'); ?></option>
        </select>

        <div class="u-relative u-maxw-220">
            <i class="fas fa-search u-pos-absolute u-left-10 u-top-50pc u-transform-translatey-50pc u-muted u-fs-12 u-pointer-events-none"></i>
            <input type="text" name="search" class="form-control form-control-sm u-pl-28" placeholder="<?php echo t('cdr_reports.search_placeholder'); ?>" value="<?php echo htmlspecialchars($search_query); ?>">
        </div>
        <input type="hidden" name="size" value="<?php echo (int)$page_size; ?>">

        <button type="submit" class="btn btn-icon btn-primary btn-sm" title="<?php echo t('cdr_reports.filter_tooltip'); ?>"><i class="fas fa-filter"></i></button>
        <?php if (!empty($search_query) || !empty($status_filter) || !empty($agent_filter) || !empty($device_filter) || !empty($direction_filter) || !empty($trunk_filter) || ($view_mode ?? 'grouped') !== 'grouped' || $date_filter !== 'today'): ?>
            <a href="/cdr-reports" class="btn btn-icon btn-secondary btn-sm" title="<?php echo t('cdr_reports.reset_tooltip'); ?>"><i class="fas fa-undo"></i></a>
        <?php endif; ?>
    </form>

    <!-- CDR Records Data Table -->
    <?php
        // The "Show: N records" selector sits ABOVE the table, on the right —
        // in the same place as the other tables in the system (dt-controls-bar).
        $page_size = $page_size;
        require dirname(__DIR__, 2) . '/pagination_controls.php';
    ?>
    <?php echo uiTableOpen([
            ['label' => t('cdr_reports.col_id'), 'class' => 'col-hide-mobile'],
            t('cdr_reports.col_datetime'),
            t('cdr_reports.col_direction'),
            t('cdr_reports.col_caller'),
            t('cdr_reports.col_callee'),
            t('cdr_reports.col_answered_by'),
            t('cdr_reports.col_duration'),
            t('cdr_reports.col_status'),
            t('cdr_reports.col_note'),
            ['label' => t('cdr_reports.col_actions'), 'class' => 'text-right'],
        ], ['search' => false]); ?>
                <?php if (empty($cdrs)): ?>
                    <tr>
                        <td colspan="10" class="u-muted u-text-center u-p-24">
                            <?php echo t('cdr_reports.empty'); ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php require_once dirname(__DIR__, 3) . '/src/services/RecordingStorage.php';
                    foreach ($cdrs as $c):
                        $has_rec = (!empty($c['recording_path']) && (RecordingStorage::isRemote($c['recording_path']) || file_exists($c['recording_path'])));
                        $is_own = (!empty($user_ext) && ($c['agent_extension'] === $user_ext || $c['caller_num'] === $user_ext));
                        $can_listen_row = ($can_listen_all || $is_own);

                        // Status Badge Color Mapping
                        $badge_class = 'badge-secondary';
                        $status_label = $c['status'];

                        if ($c['status'] === 'ANSWERED') {
                            $badge_class = 'badge-success';
                            $status_label = t('cdr_reports.status_answered_label');
                        } elseif (in_array($c['status'], ['NO ANSWER', 'NOANSWER', 'CANCEL'])) {
                            $badge_class = 'badge-warning';
                            $status_label = t('cdr_reports.status_no_answer_label');
                        } elseif ($c['status'] === 'UNAVAILABLE') {
                            $badge_class = 'badge-secondary';
                            $status_label = t('cdr_reports.status_unavailable_label');
                        } elseif ($c['status'] === 'BUSY') {
                            $badge_class = 'badge-info';
                            $status_label = t('cdr_reports.status_busy_label');
                        } elseif ($c['status'] === 'FAILED' || $c['status'] === 'ABANDON') {
                            $badge_class = 'badge-danger';
                            $status_label = ($c['status'] === 'ABANDON') ? t('cdr_reports.status_abandon_label') : t('cdr_reports.status_failed_label');
                        }
                    ?>
                        <tr>
                            <td class="col-hide-mobile u-muted u-fs-12 u-nowrap">
                                <?php $show_journey = (!empty($c['legs']) && count($c['legs']) > 1) || count($c['flow']['path'] ?? []) > 2; ?>
                                <?php if ($show_journey): ?>
                                    <button type="button" class="btn btn-outline-primary btn-sm u-mr-4 u-r-8 u-fw-700" id="journey-btn-<?php echo $c['id']; ?>" onclick="toggleCallJourney('<?php echo $c['id']; ?>')" title="<?php echo t('cdr_reports.journey_title'); ?>">
                                        <i class="fas fa-route"></i> <?php echo count($c['legs']); ?> <i class="fas fa-chevron-down journey-icon u-fs-10 u-transition-transform-0-2s"></i>
                                    </button>
                                <?php endif; ?>
                                #<?php echo $c['id']; ?>
                            </td>
                            <td class="u-fw-600 u-nowrap">
                                <?php echo htmlspecialchars(formatDateTime($c['start_time'], true)); ?>
                            </td>
                            <?php
                                $f = $c['flow'] ?? null;
                                $dev_icons = ['mobil' => 'fa-mobile-alt', 'webrtc' => 'fa-desktop', 'sip' => 'fa-phone-alt'];
                                $dev_labels = ['mobil' => t('cdr_reports.device_mobile'), 'webrtc' => t('cdr_reports.device_webrtc'), 'sip' => t('cdr_reports.device_sip')];
                                $chip = function (string $icon, string $text, string $title) {
                                    return '<span class="badge" title="' . htmlspecialchars($title) . '" style="background: rgba(100,116,139,0.12); color: var(--text-main); border: 1px solid var(--border-color); font-size: 10px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 2px 6px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px; margin-top: 3px;"><i class="fas ' . $icon . '"></i> ' . htmlspecialchars($text) . '</span>';
                                };
                            ?>
                            <td class="u-nowrap">
                                <?php if ($f): [$dicon, $dcolor, $dlabel] = $dir_meta[$f['direction']]; ?>
                                    <span style="color: <?php echo $dcolor; ?>; font-weight: 700; font-size: 12px;"><i class="fas <?php echo $dicon; ?>"></i> <?php echo $dlabel; ?></span>
                                    <?php if ($f['transferred']): ?>
                                        <div><span class="badge badge-purple u-fs-10 u-mt-3"><i class="fas fa-share"></i> <?php echo t('cdr_reports.transferred'); ?></span></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="u-muted u-fs-12">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $callerNum = (string) ($f['caller_number'] ?? $c['caller_num']); $bookName = $phonebook_names[$callerNum] ?? ''; ?>
                                <div class="u-fw-700 u-primary"><?php echo htmlspecialchars($callerNum); ?><?php echo $contactButton($callerNum, $bookName, $f['direction'] ?? '', 'in'); ?></div>
                                <?php if ($bookName !== ''): ?>
                                    <small class="u-fs-11" style="display: block;"><i class="fas fa-address-book u-muted"></i> <?php echo htmlspecialchars($bookName); ?></small>
                                <?php elseif (!empty($f['caller_name'])): ?>
                                    <small class="u-muted u-fs-11" style="display: block;"><?php echo htmlspecialchars($f['caller_name']); ?></small>
                                <?php endif; ?>
                                <?php if (!empty($f['in_trunk'])): ?>
                                    <?php echo $chip('fa-right-to-bracket', $f['in_trunk_title'], t('cdr_reports.in_trunk')); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $dialed = $f['dialed_number'] ?? ''; ?>
                                <?php if ($dialed !== ''): ?>
                                    <div class="u-fw-700"><?php echo htmlspecialchars($dialed); ?><?php echo $contactButton($dialed, $phonebook_names[$dialed] ?? '', $f['direction'] ?? '', 'out'); ?></div>
                                    <?php if (!empty($phonebook_names[$dialed])): ?>
                                        <small class="u-fs-11" style="display: block;"><i class="fas fa-address-book u-muted"></i> <?php echo htmlspecialchars($phonebook_names[$dialed]); ?></small>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php $routeLabel = CdrReportRepository::formatRouteLabel($c['route'] ?? $c['queue_name'] ?? ''); ?>
                                <?php if ($routeLabel !== ''): ?>
                                    <small class="u-muted u-fs-11" style="display: block;"><i class="fas fa-signs-post"></i> <?php echo htmlspecialchars($routeLabel); ?></small>
                                <?php endif; ?>
                                <?php if (!empty($f['out_trunk'])): ?>
                                    <?php echo $chip('fa-right-from-bracket', $f['out_trunk_title'] . ($f['out_number'] !== '' && $f['out_number'] !== $dialed ? ' → ' . $f['out_number'] : ''), t('cdr_reports.out_trunk')); ?>
                                <?php endif; ?>
                                <?php if ($dialed === '' && empty($f['out_trunk']) && $routeLabel === ''): ?>
                                    <span class="u-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($c['agent_extension'])): ?>
                                    <strong><?php echo htmlspecialchars($c['agent_extension']); ?></strong>
                                    <?php $dev = $c['device_type'] ?? ''; if (isset($dev_icons[$dev])): ?>
                                        <i class="fas <?php echo $dev_icons[$dev]; ?> u-muted u-fs-11 u-ml-4" title="<?php echo htmlspecialchars($dev_labels[$dev]); ?>"></i>
                                    <?php endif; ?>
                                    <?php if (!empty($c['agent_name'])): ?>
                                        <small class="u-muted u-fs-11" style="display: block;"><?php echo htmlspecialchars($c['agent_name']); ?></small>
                                    <?php endif; ?>
                                <?php elseif (!empty($f['answered_ai'])): ?>
                                    <span class="u-fs-12 u-fw-600"><i class="fas fa-robot u-primary u-mr-4"></i><?php echo htmlspecialchars($f['answered_ai']['title']); ?></span>
                                <?php elseif ($f && $f['direction'] === CdrCallAnalyzer::TRANSIT && $c['status'] === 'ANSWERED'): ?>
                                    <span class="u-fs-12"><i class="fas fa-right-from-bracket u-muted"></i> <?php echo htmlspecialchars(t('cdr_reports.answered_external')); ?></span>
                                <?php else: ?>
                                    <span class="u-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <?php
                                // Ring = total - talk. The view provides it as ring_sec;
                                // for old records without the field it is computed here.
                                $ring = isset($c['ring_sec'])
                                    ? intval($c['ring_sec'])
                                    : max(0, intval($c['duration']) - intval($c['billsec']));
                                $bill = intval($c['billsec'] ?? 0);
                                $dur  = max(intval($c['duration'] ?? 0), $bill);
                                $format_duration = fn(int $sn) => sprintf('%02d:%02d', intdiv($sn, 60), $sn % 60);
                            ?>
                            <td>
                                <?php if ($c['status'] === 'ANSWERED'): ?>
                                    <div class="u-mono u-fs-13 u-fw-700 u-success">
                                        <i class="fas fa-phone-volume u-fs-11 u-mr-4"></i><?php echo $format_duration($bill); ?>
                                    </div>
                                    <div class="u-fs-11 u-muted u-mt-2 u-nowrap">
                                        <?php echo t('cdr_reports.col_ring'); ?>: <?php echo $format_duration($ring); ?> • <?php echo t('cdr_reports.stat_total'); ?>: <?php echo $format_duration($dur); ?>
                                    </div>
                                <?php elseif (in_array($c['status'], ['NO ANSWER', 'NOANSWER', 'CANCEL', 'ABANDON'])): ?>
                                    <div class="u-mono u-fs-12 u-warning u-fw-600">
                                        <i class="fas fa-bell u-fs-10 u-mr-3"></i><?php echo t('cdr_reports.col_ring'); ?>: <?php echo $format_duration($ring); ?>
                                    </div>
                                <?php else: ?>
                                    <span class="u-muted u-fs-12 u-mono">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?php echo $badge_class; ?> u-fs-11">
                                    <?php echo htmlspecialchars($status_label); ?>
                                </span>
                            </td>
                            <td class="u-maxw-220">
                                <?php $ai_row = $cdr_ai[(int) ($c['id'] ?? 0)] ?? null;
                                if ($ai_row !== null && ($ai_row['transcript'] ?? '') === '') {
                                    $ai_row = null;    // an automatic review that found nothing to transcribe
                                } ?>
                                <?php if (!empty($c['note_disposition']) || !empty($c['note_text']) || !empty($c['note_customer_name']) || !empty($ai_row)): ?>
                                    <?php if (!empty($c['note_disposition'])): ?>
                                        <span class="badge badge-info u-fs-10"><?php echo htmlspecialchars($c['note_disposition']); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($c['note_customer_name'])): ?>
                                        <div class="u-fs-12 u-fw-600 u-text-main u-mt-2"><?php echo htmlspecialchars($c['note_customer_name']); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($c['note_text'])): ?>
                                        <div class="u-fs-11 u-muted u-mt-2 u-white-space-normal u-overflow-wrap-anywhere" title="<?php echo htmlspecialchars($c['note_text']); ?>">
                                            <?php echo htmlspecialchars(mb_strlen($c['note_text']) > 60 ? mb_substr($c['note_text'], 0, 60) . '…' : $c['note_text']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($ai_row)):
                                        $ai_preview = trim((string) (($ai_row['summary'] ?? '') !== '' ? $ai_row['summary'] : ($ai_row['transcript'] ?? ''))); ?>
                                        <?php if ($ai_preview !== ''): ?>
                                            <div class="u-fs-11 u-muted u-mt-4 u-white-space-normal u-overflow-wrap-anywhere" title="<?php echo htmlspecialchars((string) ($ai_row['transcript'] ?? $ai_preview)); ?>">
                                                <span class="badge badge-info u-fs-10 u-mr-4">AI</span><?php if (isset($ai_row['qa_score'])): $qs = (int) $ai_row['qa_score']; ?><span class="badge <?php echo $qs >= 80 ? 'badge-success' : ($qs >= 60 ? 'badge-warning' : 'badge-danger'); ?> u-fs-10 u-mr-4" title="<?php echo htmlspecialchars((string) ($ai_row['qa_notes'] ?? '')); ?>"><?php echo htmlspecialchars(t('cdr_reports.qa_score')) . ' ' . $qs; ?></span><?php endif; ?><?php echo htmlspecialchars(mb_strlen($ai_preview) > 70 ? mb_substr($ai_preview, 0, 70) . '…' : $ai_preview); ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="u-muted u-fs-12">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="u-text-right u-nowrap">
                                <?php if ($has_rec && $can_listen_row): ?>
                                    <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="playCdrAudio(<?php echo (int) $c['id']; ?>, <?php echo jsArg((string) $c['caller_num']); ?>, <?php echo jsArg(formatDateTime($c['start_time'])); ?>)" data-tip="<?php echo h(t('cdr_reports.listen_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.listen_tooltip')); ?>">
                                        <i class="fas fa-play"></i>
                                    </button>
                                    <a href="/api/cc_audio.php?id=<?php echo (int) $c['id']; ?>&amp;download=1" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('cdr_reports.download_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.download_tooltip')); ?>">
                                        <i class="fas fa-download"></i>
                                    </a>
                                <?php elseif ($has_rec): ?>
                                    <span class="badge badge-secondary u-fs-10" data-tip="<?php echo h(t('cdr_reports.locked_tooltip')); ?>"><i class="fas fa-lock"></i> <?php echo t('cdr_reports.locked'); ?></span>
                                <?php else: ?>
                                    <span class="u-muted u-fs-12">-</span>
                                <?php endif; ?>

                                <?php if ($can_delete_cdr): ?>
                                    <form method="POST" autocomplete="off" class="u-d-inline-block u-ml-4" onsubmit="return confirm(<?php echo jsArg(t('cdr_reports.delete_confirm')); ?>);">
                                        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                        <input type="hidden" name="delete_cdr_id" value="<?php echo (int) $c['id']; ?>">
                                        <button type="submit" class="btn btn-icon btn-danger btn-sm" data-tip="<?php echo h(t('cdr_reports.delete_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.delete_tooltip')); ?>">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php if ($show_journey): ?>
                            <tr id="journey-row-<?php echo (int) $c['id']; ?>" style="display: none;">
                                <td class="u-p-16-20 u-bg-rgba-0-242-254-0-02 u-border-bottom-2-solid-border-color" colspan="10">
                                    <div class="u-bg-bg-card u-bd-1-solid-border-color u-r-12 u-p-16-20 u-box-shadow-0-2-8-rgba-0-0-0-0-03">
                                        <div class="u-d-flex u-jc-space-between u-ai-center u-mb-12 u-pb-8 u-border-bottom-1-solid-border-color u-wrap u-gap-8">
                                            <div class="u-fs-13 u-fw-700 u-text-main u-d-flex u-ai-center u-gap-8">
                                                <span class="u-w-24 u-h-24 u-r-8 u-bg-rgba-0-242-254-0-12 u-primary u-d-inline-flex u-ai-center u-jc-center u-fs-12">
                                                    <i class="fas fa-route"></i>
                                                </span>
                                                <span><?php echo t('cdr_reports.journey_title'); ?></span>
                                                <span class="badge badge-info u-fs-11"><?php echo count($c['legs']); ?> <?php echo t('cdr_reports.legs_count'); ?></span>
                                                <code class="u-fs-11 u-muted u-bg-bg-input u-p-2-8 u-r-4"><?php echo htmlspecialchars($c['linkedid'] ?? $c['call_id']); ?></code>
                                            </div>
                                            <div class="u-fs-12 u-muted u-d-flex u-ai-center u-gap-10">
                                                <span><?php echo t('cdr_reports.journey_wait'); ?>: <strong class="u-text-main"><?php echo sprintf('%02d:%02d', intdiv($ring, 60), $ring % 60); ?></strong></span>
                                                <span>•</span>
                                                <span><?php echo t('cdr_reports.journey_talk'); ?>: <strong class="u-success"><?php echo sprintf('%02d:%02d', intdiv($bill, 60), $bill % 60); ?></strong></span>
                                                <span>•</span>
                                                <span><?php echo t('cdr_reports.journey_total'); ?>: <strong class="u-primary"><?php echo sprintf('%02d:%02d', intdiv($dur, 60), $dur % 60); ?></strong></span>
                                            </div>
                                        </div>

                                        <?php if (!empty($c['flow']['path'])): ?>
                                        <!-- Call path: origin, then everyone who answered -->
                                        <div class="u-d-flex u-ai-center u-gap-6 u-wrap u-mb-12">
                                            <?php foreach ($c['flow']['path'] as $pi => $node):
                                                $nicon = match ($node['kind']) {
                                                    'trunk' => 'fa-tower-broadcast',
                                                    'ext' => 'fa-user',
                                                    'ai' => 'fa-robot',
                                                    default => 'fa-hashtag',
                                                };
                                                $ntext = match ($node['kind']) {
                                                    'trunk' => $node['label'] . ($node['number'] !== '' ? ': ' . $node['number'] : ''),
                                                    'ai' => $node['label'],
                                                    default => $node['id'] . ($node['label'] !== '' ? ' ' . $node['label'] : ''),
                                                };
                                            ?>
                                                <?php if ($pi > 0): ?><i class="fas fa-arrow-right-long u-muted u-fs-11"></i><?php endif; ?>
                                                <span style="display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 999px; border: 1px solid var(--border-color); background: var(--bg-input); <?php echo $node['answered'] ? '' : 'opacity: 0.6; border-style: dashed;'; ?>">
                                                    <i class="fas <?php echo $nicon; ?> u-primary u-fs-11"></i> <?php echo htmlspecialchars($ntext); ?>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>

                                        <!-- Vertical Timeline Steps -->
                                        <div class="u-relative u-pl-24 u-ml-8 u-border-left-2-dashed-border-color">
                                            <?php foreach ($c['legs'] as $leg):
                                                $info = $leg['leg_info'];
                                                $legHasRec = (!empty($leg['userfield']) && (RecordingStorage::isRemote($leg['userfield']) || file_exists($leg['userfield'])));
                                                $legTime = formatTime($leg['calldate'], true);
                                                $isAnsweredLeg = ($leg['disposition'] === 'ANSWERED');
                                                $nodeColor = $isAnsweredLeg ? 'var(--success)' : ($leg['disposition'] === 'BUSY' ? 'var(--info)' : 'var(--warning)');
                                                if ($leg['disposition'] === 'FAILED' || $leg['disposition'] === 'ABANDON') {
                                                    $nodeColor = 'var(--danger)';
                                                }
                                            ?>
                                                <div class="u-relative u-mb-10">
                                                    <!-- Node Dot -->
                                                    <div style="position: absolute; left: -31px; top: 5px; width: 14px; height: 14px; border-radius: 50%; background: var(--bg-card); border: 2px solid <?php echo $nodeColor; ?>; display: flex; align-items: center; justify-content: center;">
                                                        <div style="width: 6px; height: 6px; border-radius: 50%; background: <?php echo $nodeColor; ?>;"></div>
                                                    </div>

                                                    <!-- Step Box -->
                                                    <div class="u-d-flex u-jc-space-between u-ai-center u-gap-12 u-bg-bg-input u-p-8-12 u-r-8 u-bd-1-solid-border-color">
                                                        <div class="u-d-flex u-ai-center u-gap-10 u-wrap">
                                                            <span class="u-mono u-fs-11 u-fw-700 u-muted u-bg-bg-card u-p-2-8 u-r-4 u-bd-1-solid-border-color">
                                                                <?php echo $legTime; ?>
                                                            </span>
                                                            <span class="u-strong u-fs-12">
                                                                <i class="fas <?php echo $info['icon']; ?> u-primary u-fs-11 u-mr-4"></i>
                                                                <?php echo htmlspecialchars($info['title']); ?>
                                                            </span>
                                                            <span class="badge <?php echo $info['badge']; ?> u-fs-10 u-p-2-8">
                                                                <?php echo htmlspecialchars($info['badge_text']); ?>
                                                            </span>
                                                            <span class="u-muted u-fs-11">
                                                                <?php echo htmlspecialchars($info['detail']); ?>
                                                            </span>
                                                        </div>

                                                        <div class="u-d-flex u-ai-center u-gap-6 u-nowrap">
                                                            <?php if ($legHasRec && $can_listen_row): ?>
                                                                <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="playCdrAudio(<?php echo (int) $leg['id']; ?>, <?php echo jsArg((string) $leg['src']); ?>, <?php echo jsArg(formatDateTime($leg['calldate'])); ?>)" data-tip="<?php echo h(t('cdr_reports.listen_tooltip')); ?>" aria-label="<?php echo h(t('cdr_reports.listen_tooltip')); ?>">
                                                                    <i class="fas fa-play"></i>
                                                                </button>
                                                            <?php endif; ?>
                                                            <span class="u-fs-11 u-muted u-mono">#<?php echo (int) $leg['id']; ?></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>

    <?php
        // Sistem genelinde tek sayfalama gorunumu (templates/pagination.php).
        $page = $current_page;
        $page_size = $page_size;
        $total_pages = $total_pages;
        $total_rows = $stat_total;
        require dirname(__DIR__, 2) . '/pagination.php';
    ?>
</div>

<?php require dirname(__DIR__, 2) . '/cdr_audio_player.php'; ?>
