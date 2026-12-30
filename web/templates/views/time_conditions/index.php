<?php use PBX\Destinations\DestinationRegistry;
?>

<!-- Tabs Header -->
<div class="card tabbed-page time-conditions-page">
    <?php echo uiPageHeader('fa-clock', t('sidebar.item_time_conditions')); ?>
    <?php echo uiTabs([
        'tcs' => ['label' => t('tc.tab_conditions'), 'icon' => 'fa-clock'],
        'tgs' => ['label' => t('tc.tab_groups') . ' (' . count($time_groups) . ')', 'icon' => 'fa-calendar-alt'],
        'hcs' => ['label' => t('holidays.tab') . ' (' . count($holiday_calendars) . ')', 'icon' => 'fa-umbrella-beach'],
    ], 'tcs'); ?>

<!-- TAB 1: time condition list -->
<div role="tabpanel" data-tab-pane="tcs">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-clock u-warning"></i> <?php echo t('tc.header'); ?>
            </div>
            <div class="u-flex-gap">
                <?php echo uiHelpButton('tcHelpBox'); ?>
                <?php if (hasModulePermission('time_conditions', 'edit')): ?>
                    <button class="btn btn-icon btn-primary btn-sm" onclick="openCreateTcModal()" title="<?php echo t('common.add_new'); ?>">
                        <i class="fas fa-plus-circle"></i>
                    </button>
                <?php endif; ?>
            </div>
        </div>

                <?php echo uiHelpBoxOpen('tcHelpBox', t('tc.help_title')); ?>
            <?php echo t('tc.help_body'); ?><br>
            - <strong><?php echo t('tc.help_rules'); ?></strong><br>
            - <strong><?php echo t('tc.help_default'); ?></strong>
<?php echo uiHelpBoxClose(); ?>

        <?php echo uiTableOpen([
            t('tc.col_condition'),
            ['label' => t('internal_number.col'), 'class' => 'col-hide-mobile'],
            t('tc.col_rules'),
            ['label' => t('tc.col_default_target'), 'class' => 'col-hide-mobile'],
            t('tc.col_override'),
            ['label' => t('common.actions'), 'class' => 'text-right'],
        ]); ?>
                    <?php if (empty($tcs)): ?>
                        <?php echo uiTableEmptyRow(6, t('tc.empty'), 'fa-clock'); ?>
                    <?php else: ?>
                        <?php $tcDestCache = []; ?>
                        <?php foreach ($tcs as $tc):
                            $nmMod = DestinationRegistry::getModule($tc['nomatch_dest_type']);
                            $nmName = $nmMod ? $nmMod->getName() : $tc['nomatch_dest_type'];
                            $nmLabel = DestinationRegistry::resolveLabel($tc['nomatch_dest_type'], $tc['nomatch_dest_id'], $tcDestCache);
                            $rules = !empty($tc['rules_json']) ? json_decode($tc['rules_json'], true) : [];
                            if (empty($rules) || !is_array($rules)) {
                                $rules = [[
                                    'time_group_id' => $tc['time_group_id'],
                                    'match_dest_type' => $tc['match_dest_type'],
                                    'match_dest_id' => $tc['match_dest_id'],
                                    'nomatch_dest_type' => '',
                                    'nomatch_dest_id' => ''
                                ]];
                            }
                        ?>
                            <tr>
                                <td class="u-strong">
                                    <?php echo htmlspecialchars($tc['title']); ?>
                                    <?php if (!empty($tc['timezone'])): ?>
                                        <div><span class="badge badge-secondary u-fs-10"><i class="fas fa-globe"></i> <?php echo htmlspecialchars((string)$tc['timezone']); ?></span></div>
                                    <?php endif; ?>
                                </td>
                                <td class="col-hide-mobile">
                                    <?php echo !empty($tc['internal_number'])
                                        ? '<span class="badge badge-info">' . htmlspecialchars($tc['internal_number']) . '</span>'
                                        : t('internal_number.none'); ?>
                                </td>
                                <td>
                                    <div class="u-d-flex u-col u-gap-6">
                                        <?php foreach ($rules as $idx => $r):
                                            $tgInfo = $tg_map[$r['time_group_id']] ?? null;
                                            $tgTitle = $tgInfo ? $tgInfo['title'] : t('tc.group_prefix') . " #{$r['time_group_id']}";
                                            $mMod = DestinationRegistry::getModule($r['match_dest_type']);
                                            $mName = $mMod ? $mMod->getName() : $r['match_dest_type'];
                                            $mLabel = DestinationRegistry::resolveLabel($r['match_dest_type'], $r['match_dest_id'], $tcDestCache);
                                        ?>
                                            <div class="u-fs-12 u-bg-rgba-0-0-0-0-02 u-p-4-8 u-r-4 u-bd-1-solid-border-color u-d-flex u-ai-center u-gap-8 u-nowrap">
                                                <strong>#<?php echo ($idx + 1); ?>:</strong>
                                                <span class="badge badge-info u-fs-10"><i class="fas fa-calendar-check"></i> <?php echo htmlspecialchars($tgTitle); ?></span>
                                                <span>➔</span>
                                                <span class="badge badge-success u-fs-10"><i class="fas fa-check"></i> <?php echo htmlspecialchars($mName); ?>: <?php echo $mLabel !== null ? htmlspecialchars($mLabel) : '<span title="' . htmlspecialchars(sprintf(t('tc.not_found_tooltip'), $r['match_dest_id'])) . '"><i class="fas fa-exclamation-triangle"></i> ' . htmlspecialchars(t('tc.not_found')) . '</span>'; ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td class="col-hide-mobile">
                                    <span class="badge badge-danger"><i class="fas fa-moon"></i> <?php echo htmlspecialchars($nmName); ?>: <?php echo $nmLabel !== null ? htmlspecialchars($nmLabel) : '<span title="' . htmlspecialchars(sprintf(t('tc.not_found_tooltip'), $tc['nomatch_dest_id'])) . '"><i class="fas fa-exclamation-triangle"></i> ' . htmlspecialchars(t('tc.not_found')) . '</span>'; ?></span>
                                </td>
                                <td>
                                    <?php
                                    $ovMode = (string) ($tc['override_mode'] ?? 'auto');
                                    $ovBadgeClass = $ovMode === 'force_open' ? 'badge-success' : ($ovMode === 'force_closed' ? 'badge-danger' : 'badge-secondary');
                                    $ovLabel = $ovMode === 'force_open' ? t('tc.override_open') : ($ovMode === 'force_closed' ? t('tc.override_closed') : t('tc.override_auto'));
                                    $ovCodeDisplay = !empty($tc['override_code']) ? (string) $tc['override_code'] : ('*28' . (int) $tc['id']);
                                    ?>
                                    <div class="u-d-flex u-col u-gap-4">
                                        <div class="u-d-flex u-gap-4 u-wrap u-ai-center">
                                            <span class="badge <?php echo $ovBadgeClass; ?>"><?php echo htmlspecialchars($ovLabel); ?></span>
                                            <span class="badge badge-info u-fs-10" title="<?php echo htmlspecialchars(t('tc.blf_hint_title')); ?>">BLF: TC<?php echo (int) $tc['id']; ?> (<?php echo htmlspecialchars($ovCodeDisplay); ?>)</span>
                                        </div>
                                        <?php if (hasModulePermission('time_conditions', 'edit')): ?>
                                            <div class="u-d-flex u-gap-4 u-wrap">
                                                <?php foreach ([
                                                    'force_open' => ['label' => t('tc.btn_force_day'), 'cls' => 'btn-success'],
                                                    'force_closed' => ['label' => t('tc.btn_force_night'), 'cls' => 'btn-danger'],
                                                    'auto' => ['label' => t('tc.btn_auto'), 'cls' => 'btn-secondary'],
                                                ] as $modeKey => $btnMeta): ?>
                                                    <form method="POST" autocomplete="off" class="u-inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                                        <input type="hidden" name="set_tc_override" value="1">
                                                        <input type="hidden" name="tc_id" value="<?php echo (int) $tc['id']; ?>">
                                                        <input type="hidden" name="override_mode" value="<?php echo $modeKey; ?>">
                                                        <button type="submit" class="btn btn-sm <?php echo $btnMeta['cls']; ?>" <?php echo $ovMode === $modeKey ? 'disabled' : ''; ?>>
                                                            <?php echo htmlspecialchars($btnMeta['label']); ?>
                                                        </button>
                                                    </form>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="text-right">
                                    <?php echo uiRowActions($tc, 'openEditTcModal', 'tc_id', 'delete_time_condition', t('tc.confirm_delete'), prefixHtml: uiStatusToggleForm($tc['id'], $tc['is_active'], 'tc_id')); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php echo uiTableClose(); ?>
    </div>
</div>

<!-- TAB 2: time groups / office-hours templates -->
<div role="tabpanel" data-tab-pane="tgs" hidden>
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-calendar-alt u-primary"></i> <?php echo t('tc.groups_title'); ?>
            </div>
            <div class="u-flex-gap">
                <?php echo uiHelpButton('tcHelpBox'); ?>
                <?php if (hasModulePermission('time_conditions', 'edit')): ?>
                    <button class="btn btn-icon btn-primary btn-sm" onclick="openCreateTgModal()" title="<?php echo t('common.add_new'); ?>">
                        <i class="fas fa-plus-circle"></i>
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php echo uiTableOpen([
            t('tc.col_group'),
            t('tc.col_hours'),
            ['label' => t('tc.col_days'), 'class' => 'col-hide-mobile'],
            ['label' => t('tc.col_holidays'), 'class' => 'col-hide-mobile'],
            ['label' => t('common.actions'), 'class' => 'text-right'],
        ]); ?>
                    <?php if (empty($time_groups)): ?>
                        <?php echo uiTableEmptyRow(5, t('tc.groups_empty'), 'fa-calendar-alt'); ?>
                    <?php else: ?>
                        <?php foreach ($time_groups as $tg):
                            $d_arr = explode(',', $tg['days_of_week'] ?? '');
                            $d_labels = [];
                            foreach ($d_arr as $d) {
                                if (isset($day_names[$d])) $d_labels[] = $day_names[$d];
                            }
                            $h_arr = !empty($tg['holidays_json']) ? json_decode($tg['holidays_json'], true) : [];
                        ?>
                            <tr>
                                <td class="u-strong"><?php echo htmlspecialchars($tg['title']); ?></td>
                                <td>
                                    <span class="badge badge-info">
                                        <i class="fas fa-clock"></i> <?php echo htmlspecialchars(substr($tg['time_start'], 0, 5)); ?> - <?php echo htmlspecialchars(substr($tg['time_end'], 0, 5)); ?>
                                    </span>
                                </td>
                                <td class="col-hide-mobile">
                                    <span class="badge badge-secondary"><?php echo implode(', ', $d_labels); ?></span>
                                    <?php $dates_label = TimeGroupDates::label((string) ($tg['days_of_month'] ?? ''), (string) ($tg['months'] ?? ''), $month_names); ?>
                                    <?php if ($dates_label !== ''): ?>
                                        <span class="badge badge-info"><i class="fas fa-calendar-day"></i> <?php echo h($dates_label); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="col-hide-mobile">
                                    <?php if (!empty($h_arr)): ?>
                                        <small class="u-muted"><?php echo sprintf(t('tc.holidays_count'), count($h_arr)); ?></small>
                                    <?php else: ?>
                                        <small class="u-muted">-</small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <?php echo uiRowActions($tg, 'openEditTgModal', 'tg_id', 'delete_time_group', sprintf(t('tc.confirm_delete_group'), $tg['title']), prefixHtml: uiStatusToggleForm($tg['id'], $tg['is_active'] ?? 1, 'tg_id', 'toggle_tg_status')); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php echo uiTableClose(); ?>
    </div>
</div>
<!-- TAB 3: holiday calendars -->
<div role="tabpanel" data-tab-pane="hcs" hidden>
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-umbrella-beach u-primary"></i> <?php echo h(t('holidays.title')); ?>
            </div>
            <div class="u-flex-gap">
                <?php if (hasModulePermission('time_conditions', 'edit')): ?>
                    <button class="btn btn-icon btn-primary btn-sm" onclick="openHcModal(null)" title="<?php echo h(t('common.add_new')); ?>">
                        <i class="fas fa-plus-circle"></i>
                    </button>
                <?php endif; ?>
            </div>
        </div>
        <p class="u-hint"><?php echo h(t('holidays.help')); ?></p>

        <?php echo uiTableOpen([
            t('holidays.col_name'),
            t('holidays.col_days'),
            ['label' => t('holidays.col_next'), 'class' => 'col-hide-mobile'],
            ['label' => t('holidays.col_source'), 'class' => 'col-hide-mobile'],
            ['label' => t('common.actions'), 'class' => 'text-right'],
        ]); ?>
            <?php if (empty($holiday_calendars)): ?>
                <?php echo uiTableEmptyRow(5, t('holidays.empty'), 'fa-umbrella-beach'); ?>
            <?php else: ?>
                <?php foreach ($holiday_calendars as $hc): ?>
                    <tr>
                        <td class="u-strong"><?php echo h($hc['name']); ?></td>
                        <td>
                            <div class="badge-stack">
                                <span class="badge badge-info"><?php echo h(sprintf(t('holidays.badge_closed'), count($hc['dates']))); ?></span>
                                <?php if (!empty($hc['work_days'])): ?>
                                    <span class="badge badge-success"><?php echo h(sprintf(t('holidays.badge_open'), count($hc['work_days']))); ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="col-hide-mobile">
                            <?php echo h($hc['next'] !== '' ? $hc['next'] : '-'); ?>
                            <?php if (!empty($hc['next_open'])): ?>
                                <div class="u-fs-11 u-success"><i class="fas fa-briefcase" aria-hidden="true"></i> <?php echo h($hc['next_open']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="col-hide-mobile">
                            <?php if (!empty($hc['ics_url'])): ?>
                                <span class="badge badge-secondary"><i class="fas fa-link"></i> <?php echo h(t('holidays.source_url')); ?></span>
                                <small class="u-muted"><?php echo h((string) ($hc['fetched_at'] ?? '')); ?></small>
                                <?php if (!empty($hc['fetch_error'])): ?>
                                    <br><small class="u-danger"><?php echo h($hc['fetch_error']); ?></small>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="badge badge-secondary"><?php echo h(t('holidays.source_manual')); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">
                            <?php echo uiRowActions(['id' => $hc['id'], 'name' => $hc['name'], 'ics_url' => (string) ($hc['ics_url'] ?? ''), 'ics_parse_mode' => (string) ($hc['ics_parse_mode'] ?? 'auto'), 'dates_text' => $hc['dates_text'], 'work_days_text' => (string) ($hc['work_days_text'] ?? '')], 'openHcModal', 'hc_id', 'delete_holiday_calendar', sprintf(t('holidays.confirm_delete'), $hc['name'])); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php echo uiTableClose(); ?>
    </div>
</div>
</div>

<!-- Modal 1: Create / Edit Time Condition -->
<div class="modal-overlay" id="tcModal">
    <div class="modal-card u-maxw-680 u-maxh-90vh u-overflow-y-auto">
        <div class="modal-header">
            <h3 class="u-title" id="tcModalTitle"><i class="fas fa-plus-circle u-primary"></i> <?php echo t('tc.new_condition'); ?></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="closeTcModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_time_condition" value="1">
                <input type="hidden" name="tc_id" id="modal_tc_id" value="0">

                <div class="form-group">
                    <label class="form-label"><?php echo t('tc.field_title'); ?></label>
                    <input type="text" name="title" id="modal_title" class="form-control" required placeholder="<?php echo t('time_conditions.title_ph'); ?>">
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('internal_number.field'); ?></label>
                    <input type="text" name="internal_number" id="modal_internal_number"
                           class="form-control" inputmode="numeric" pattern="[0-9]{2,6}" maxlength="6"
                           placeholder="<?php echo t('common.eg'); ?> 1010">
                    <small class="u-hint"><?php echo t('internal_number.help'); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('tc.field_timezone'); ?></label>
                    <select name="timezone" id="modal_timezone" class="form-control">
                        <option value=""><?php echo t('tc.timezone_server'); ?> (<?php echo htmlspecialchars(date_default_timezone_get()); ?>)</option>
                        <?php foreach (\DateTimeZone::listIdentifiers() as $tzId): ?>
                            <option value="<?php echo htmlspecialchars($tzId); ?>"><?php echo htmlspecialchars($tzId); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="u-hint"><?php echo t('tc.timezone_help'); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('tc.field_override_code'); ?></label>
                    <input type="text" name="override_code" id="modal_override_code"
                           class="form-control" pattern="[0-9*#]{2,20}" maxlength="20"
                           placeholder="<?php echo t('common.eg'); ?> *281">
                    <small class="u-hint"><?php echo h(t('tc.override_code_help')); ?></small>
                </div>

                <div class="form-group u-mt-10 u-mb-15">
                    <label class="form-label u-check-label">
                        <input type="checkbox" name="is_active" id="modal_is_active" value="1" checked class="u-check">
                        <span class="u-fw-600"><?php echo t('tc.field_active'); ?></span>
                    </label>
                </div>

                <!-- Dynamic Rules Container -->
                <div class="u-mb-20">
                    <div class="u-flex-between u-mb-10">
                        <label class="form-label u-mb-0"><i class="fas fa-list-ol"></i> <?php echo t('tc.rules_label'); ?></label>
                        <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="addTcRuleRow()" title="<?php echo t('time_conditions.add_rule'); ?>">
                            <i class="fas fa-plus-circle"></i>
                        </button>
                    </div>

                    <div id="tc_rules_container" class="u-d-flex u-col u-gap-8">
                        <!-- Dynamic Rule Rows Injected via JS -->
                    </div>
                </div>

                <!-- Fallback General NoMatch Destination -->
                <div class="u-bg-rgba-239-68-68-0-05 u-p-16 u-r-8 u-bd-1-solid-rgba-239-68-68-0-2 u-mt-16">
                    <div class="u-fw-700 u-danger u-fs-13 u-mb-8">
                        <i class="fas fa-moon"></i> <?php echo t('tc.default_target_box'); ?>
                    </div>
                    <div class="u-d-grid u-gtc-1fr-1fr u-gap-12">
                        <div class="form-group u-mb-0">
                            <label class="form-label"><?php echo t('tc.field_dest_type'); ?></label>
                            <select name="nomatch_dest_type" id="modal_nomatch_dest_type" class="form-control">
                                <?php foreach ($modules as $m): ?>
                                    <option value="<?php echo htmlspecialchars($m['key']); ?>"><?php echo htmlspecialchars($m['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group u-mb-0">
                            <label class="form-label"><?php echo t('tc.field_dest_id'); ?></label>
                            <select name="nomatch_dest_id" id="modal_nomatch_dest_id" class="form-control">
                                <option value=""><?php echo t('tc.loading'); ?></option>
                            </select>
                        </div>
                    </div>
                </div>

                <?php echo uiModalFooter('closeTcModal()'); ?>
            </form>
        </div>
    </div>
</div>

<!-- Modal 2: Create / Edit Time Group -->
<div class="modal-overlay" id="tgModal">
    <div class="modal-card u-maxw-540 u-maxh-90vh u-overflow-y-auto">
        <div class="modal-header">
            <h3 class="u-title" id="tgModalTitle"><i class="fas fa-plus-circle u-primary"></i> <?php echo t('tc.new_group'); ?></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="closeTgModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_time_group" value="1">
                <input type="hidden" name="tg_id" id="modal_tg_id" value="0">

                <div class="form-group">
                    <label class="form-label"><?php echo t('tc.field_group_title'); ?></label>
                    <input type="text" name="title" id="modal_tg_title" class="form-control" required placeholder="<?php echo t('time_conditions.group_title_ph'); ?>">
                </div>

                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('tc.field_time_start'); ?></label>
                        <input type="time" name="time_start" id="modal_tg_time_start" class="form-control" required value="08:30">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('tc.field_time_end'); ?></label>
                        <input type="time" name="time_end" id="modal_tg_time_end" class="form-control" required value="17:30">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('tc.field_days'); ?></label>
                    <div class="tc-days-grid">
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="1" id="day_chk_1" checked> <?php echo t('tc.day_mon'); ?></label>
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="2" id="day_chk_2" checked> <?php echo t('tc.day_tue'); ?></label>
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="3" id="day_chk_3" checked> <?php echo t('tc.day_wed'); ?></label>
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="4" id="day_chk_4" checked> <?php echo t('tc.day_thu'); ?></label>
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="5" id="day_chk_5" checked> <?php echo t('tc.day_fri'); ?></label>
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="6" id="day_chk_6"> <?php echo t('tc.day_sat'); ?></label>
                        <label class="tc-day-checkbox"><input type="checkbox" name="days[]" value="7" id="day_chk_7"> <?php echo t('tc.day_sun'); ?></label>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="modal_tg_days_of_month"><?php echo h(t('tc.field_days_of_month')); ?></label>
                    <input type="text" name="days_of_month" id="modal_tg_days_of_month" class="form-control" maxlength="100" placeholder="<?php echo h(t('common.eg')); ?> 24,31 / 1-7">
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo h(t('tc.field_months')); ?></label>
                    <div class="tc-months-grid">
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                            <label class="tc-day-checkbox"><input type="checkbox" name="months[]" value="<?php echo $m; ?>" id="month_chk_<?php echo $m; ?>"> <?php echo h($month_names[$m]); ?></label>
                        <?php endfor; ?>
                    </div>
                    <small class="u-hint"><?php echo h(t('tc.dates_help')); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('tc.field_holidays'); ?></label>
                    <input type="text" name="holidays" id="modal_tg_holidays" class="form-control" placeholder="<?php echo t('common.eg'); ?> 2026-01-01, 2026-04-23, 2026-05-19, 2026-07-15, 2026-08-30, 2026-10-29">
                    <small class="u-hint"><?php echo t('tc.holidays_help'); ?></small>
                </div>

                <?php if (!empty($holiday_calendars)): ?>
                <div class="form-group">
                    <label class="form-label"><?php echo h(t('holidays.field_calendars')); ?></label>
                    <?php foreach ($holiday_calendars as $hc): ?>
                        <label class="u-check-label">
                            <input type="checkbox" name="holiday_calendars[]" value="<?php echo (int) $hc['id']; ?>" class="u-check tg-holiday-cal">
                            <span><?php echo h($hc['name']); ?> <small class="u-muted">(<?php echo count($hc['dates']); ?><?php echo !empty($hc['work_days']) ? ' / +' . count($hc['work_days']) : ''; ?>)</small></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="form-group u-mt-10">
                    <label class="form-label u-check-label">
                        <input type="checkbox" name="is_active" id="modal_tg_is_active" value="1" checked class="u-check">
                        <span class="u-fw-600"><?php echo t('tc.field_group_active'); ?></span>
                    </label>
                </div>

                <?php echo uiModalFooter('closeTgModal()'); ?>
            </form>
        </div>
    </div>
</div>

<div class="modal-overlay" id="hcModal">
    <div class="modal-card u-maxw-540 u-maxh-90vh u-overflow-y-auto">
        <div class="modal-header">
            <h3 class="u-title" id="hcModalTitle"><i class="fas fa-umbrella-beach u-primary"></i> <?php echo h(t('holidays.title')); ?></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="closeHcModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_holiday_calendar" value="1">
                <input type="hidden" name="hc_id" id="modal_hc_id" value="0">
                <div class="form-group">
                    <label class="form-label" for="modal_hc_name"><?php echo h(t('holidays.field_name')); ?></label>
                    <input type="text" name="name" id="modal_hc_name" class="form-control" required maxlength="100" placeholder="<?php echo h(t('holidays.name_ph')); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_hc_url"><?php echo h(t('holidays.field_url')); ?> <?php echo uiHint(t('holidays.url_help')); ?></label>
                    <input type="url" name="ics_url" id="modal_hc_url" class="form-control" maxlength="500" placeholder="https://example.com/holidays.ics">
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_hc_parse_mode"><?php echo h(t('holidays.field_parse_mode')); ?> <?php echo uiHint(t('holidays.parse_mode_help')); ?></label>
                    <select name="ics_parse_mode" id="modal_hc_parse_mode" class="form-control">
                        <option value="auto"><?php echo h(t('holidays.parse_mode_auto')); ?></option>
                        <option value="all_closed"><?php echo h(t('holidays.parse_mode_all_closed')); ?></option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_hc_dates"><?php echo h(t('holidays.field_dates')); ?> <?php echo uiHint(t('holidays.dates_help')); ?></label>
                    <textarea name="dates" id="modal_hc_dates" class="form-control u-mono" rows="6" placeholder="2026-01-01 New Year&#10;2026-12-24..2026-12-26 Christmas"></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_hc_work_days"><?php echo h(t('holidays.field_work_days')); ?> <?php echo uiHint(t('holidays.work_days_help')); ?></label>
                    <textarea name="work_days" id="modal_hc_work_days" class="form-control u-mono" rows="4" placeholder="2026-01-03 Make-up workday"></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_hc_file"><?php echo h(t('holidays.field_file')); ?></label>
                    <input type="file" name="ics_file" id="modal_hc_file" class="form-control" accept=".ics,text/calendar">
                </div>
                <?php echo uiModalFooter('closeHcModal()'); ?>
            </form>
        </div>
    </div>
</div>

<!-- Pass Time Groups and Destination Modules to JS -->
<script>
window.TIME_GROUPS_LIST = <?php echo jsValue($time_groups); ?>;
window.DEST_MODULES_LIST = <?php echo jsValue($modules); ?>;
</script>

<script src="<?php echo asset('/assets/js/destinations_helper.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/time_conditions.js'); ?>"></script>
