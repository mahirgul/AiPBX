<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/operator_panel.css'); ?>">
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/dashboard.css'); ?>">
<div class="u-d-flex u-col u-gap-14" id="dash-root">
    <!-- System Status Summary Banner -->
    <div class="card page-header-card u-mb-0">
        <?php echo uiPageHeaderOpen('fa-server', t('dashboard.system_status'), 'dashHelpBox'); ?>
        <?php
        $pbxStatusLabel = $is_asterisk_running ? t('dashboard.status_active') : t('dashboard.status_down');
        $pbxStatusIcon = $is_asterisk_running ? 'fa-check-circle' : 'fa-exclamation-triangle';
        $pbxStatusClass = $is_asterisk_running ? 'status-success' : 'status-danger';
        ?>
        <button type="button" class="ui-status-icon-pill <?php echo $pbxStatusClass; ?>" data-tip="<?php echo h($pbxStatusLabel); ?>" data-tip-tap="1" aria-label="<?php echo h($pbxStatusLabel); ?>">
            <i class="fas <?php echo $pbxStatusIcon; ?>" aria-hidden="true"></i>
        </button>
        <?php echo uiPageHeaderActions(); ?>
            <button type="button" class="btn btn-icon btn-secondary btn-sm" id="dash-layout-btn" onclick="openDashLayoutModal()" data-tip="<?php echo h(t('cc_agent.layout_btn')); ?>" aria-label="<?php echo h(t('cc_agent.layout_btn')); ?>">
                <i class="fas fa-th-large"></i>
            </button>
            <form method="POST" autocomplete="off" class="u-m-0 u-inline">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="system_action" value="reload_asterisk">
                <button type="submit" class="btn btn-outline-primary btn-icon btn-sm" data-tip="<?php echo h(t('dashboard.reload_tooltip')); ?>" aria-label="<?php echo h(t('dashboard.reload_button')); ?>">
                    <i class="fas fa-sync-alt" aria-hidden="true"></i>
                </button>
            </form>
        <?php echo uiPageHeaderClose(); ?>

        <?php echo uiHelpBoxOpen('dashHelpBox', t('dashboard.help_title')); ?>
        <p class="u-m-0-0-8-0 u-fs-13"><?php echo t('dashboard.help_intro'); ?></p>
        <ul class="u-m-0 u-pl-20 u-fs-12 u-lh-1-6">
            <li><strong><?php echo t('dashboard.live_title'); ?></strong>: <?php echo t('dashboard.live_auto_refresh'); ?></li>
            <li><strong><?php echo t('dashboard.help_reload'); ?></strong>: <?php echo t('dashboard.help_reload_desc'); ?></li>
            <li><strong><?php echo t('dashboard.help_services'); ?></strong>: <?php echo t('dashboard.help_services_desc'); ?></li>
        </ul>
        <?php echo uiHelpBoxClose(); ?>
    </div>

    <div id="dash-cards" class="cc-agent-grid cc-cols-4">
        <!-- 1. Individual KPI cards (icon + tooltip header, live values from /api/dashboard_live.php) -->
        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_active_calls" data-card-label="<?php echo h(t('dashboard.live_active_calls')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('dashboard.live_active_calls')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.live_active_calls')); ?>"><i class="fas fa-phone-volume" aria-hidden="true"></i></span>
                <div class="u-fs-26 u-fw-800 u-success" data-live="active_calls"><?php echo (int) $live['active_calls']; ?></div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_active_channels" data-card-label="<?php echo h(t('dashboard.live_active_channels')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico" data-tip="<?php echo h(t('dashboard.live_active_channels')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.live_active_channels')); ?>"><i class="fas fa-stream" aria-hidden="true"></i></span>
                <div class="u-ta-right">
                    <div class="u-fs-26 u-fw-800 u-primary" data-live="active_channels"><?php echo (int) $live['active_channels']; ?></div>
                    <div class="u-fs-11 u-muted" data-tip="<?php echo h(t('dashboard.live_processed')); ?>" data-tip-tap="1"><?php echo t('queue_reports.col_total'); ?>: <strong data-live="calls_processed"><?php echo (int) $live['calls_processed']; ?></strong></div>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_queue_waiting" data-card-label="<?php echo h(t('dashboard.live_queue_waiting')); ?>" data-card-title="<?php echo h(t('queues.col_queue')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('dashboard.live_queue_waiting')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.live_queue_waiting')); ?>"><i class="fas fa-user-clock" aria-hidden="true"></i></span>
                <div class="u-fs-26 u-fw-800 u-warning" data-live="queue_waiting"><?php echo (int) $live['queue_waiting']; ?></div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_today_calls" data-card-label="<?php echo h(t('dashboard.live_today')); ?>" data-card-title="<?php echo h(t('cc_board.today')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico" data-tip="<?php echo h(t('dashboard.live_today')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.live_today')); ?>"><i class="fas fa-calendar-day" aria-hidden="true"></i></span>
                <div class="u-ta-right">
                    <div class="u-fs-26 u-fw-800 u-text-main" data-live="today_total"><?php echo (int) $live['today_total']; ?></div>
                    <div class="u-fs-11 u-muted">
                        <span class="u-success" data-tip="<?php echo h(t('dashboard.live_answered')); ?>" data-tip-tap="1"><strong data-live="today_answered"><?php echo (int) $live['today_answered']; ?></strong></span> ·
                        <span class="u-danger" data-tip="<?php echo h(t('dashboard.live_missed')); ?>" data-tip-tap="1"><strong data-live="today_missed"><?php echo (int) $live['today_missed']; ?></strong></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_users" data-card-label="<?php echo h(t('dashboard.card_users')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico" data-tip="<?php echo h(t('dashboard.card_users')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.card_users')); ?>"><i class="fas fa-users-cog" aria-hidden="true"></i></span>
                <div class="u-fs-26 u-fw-800 u-text-main"><?php echo $user_count; ?></div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_extensions" data-card-label="<?php echo h(t('dashboard.card_extensions')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico" data-tip="<?php echo h(t('dashboard.card_extensions')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.card_extensions')); ?>"><i class="fas fa-phone-square-alt" aria-hidden="true"></i></span>
                <div class="u-fs-26 u-fw-800 u-primary"><?php echo $online_pjsip_count; ?> <span class="u-fs-13 u-fw-600 u-muted">/ <?php echo $ext_count; ?></span></div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_trunks" data-card-label="<?php echo h(t('dashboard.card_trunks')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('dashboard.card_trunks')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.card_trunks')); ?>"><i class="fas fa-network-wired" aria-hidden="true"></i></span>
                <div class="u-fs-26 u-fw-800 u-success"><?php echo $online_trunk_count; ?> <span class="u-fs-13 u-fw-600 u-muted">/ <?php echo $trunk_count; ?></span></div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_fax_in" data-card-label="<?php echo h(t('dashboard.card_fax_in')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('dashboard.card_fax_in')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('dashboard.card_fax_in')); ?>"><i class="fas fa-inbox" aria-hidden="true"></i></span>
                <div class="u-fs-26 u-fw-800 u-warning"><?php echo $fax_rx_count; ?></div>
            </div>
        </div>

        <!-- 3. Trunk usage -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="trunk_usage" data-card-label="<?php echo h(t('dashboard.live_trunk_usage')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('dashboard.live_trunk_usage')); ?>" aria-label="<?php echo h(t('dashboard.live_trunk_usage')); ?>"><i class="fas fa-network-wired"></i></span>
            </div>
            <div id="dashTrunkUsage" class="dash-trunk-usage"></div>
        </div>

        <!-- 4. Server metrics -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="server_metrics" data-card-label="<?php echo h(t('dashboard.server_metrics')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('dashboard.server_metrics')); ?>" aria-label="<?php echo h(t('dashboard.server_metrics')); ?>"><i class="fas fa-microchip"></i></span>
            </div>
            <div class="u-d-grid u-gtc-1fr-1fr u-gap-12">
                <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-12-16 u-r-12">
                    <div class="u-muted u-fw-600 u-fs-11"><?php echo t('dashboard.metric_version'); ?></div>
                    <?php
                    $astVerFull = trim((string) preg_replace('/\x1b\[[0-9;]*m/', '', (string) ($asterisk_version_full ?? $asterisk_version ?? 'Asterisk')));
                    $astVerShort = preg_match('/Asterisk\s+([0-9]+(?:\.[0-9]+){1,3})/i', $astVerFull, $astVm)
                        ? 'Asterisk ' . $astVm[1]
                        : trim((string) preg_replace('/(?:[~+].*|\s+built\s+by\s+.*)$/i', '', (string) ($asterisk_version ?? 'Asterisk')));
                    if ($astVerShort === '') {
                        $astVerShort = 'Asterisk';
                    }
                    ?>
                    <div class="u-fs-14 u-fw-700 u-primary u-mt-2" data-tip="<?php echo h($astVerFull); ?>" data-tip-tap="1"><?php echo h($astVerShort); ?></div>
                </div>
                <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-12-16 u-r-12">
                    <div class="u-muted u-fw-600 u-fs-11"><?php echo t('dashboard.metric_ram'); ?></div>
                    <div class="u-fs-14 u-fw-700 u-success u-mt-2"><?php echo h($ram_info); ?></div>
                </div>
                <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-12-16 u-r-12">
                    <div class="u-muted u-fw-600 u-fs-11"><?php echo t('dashboard.metric_disk'); ?></div>
                    <div class="u-fs-14 u-fw-700 u-warning u-mt-2"><?php echo h($disk_info); ?></div>
                </div>
                <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-12-16 u-r-12">
                    <div class="u-muted u-fw-600 u-fs-11"><?php echo t('dashboard.metric_uptime'); ?></div>
                    <?php
                    $uptimeRaw = trim((string) ($uptime_info ?? 'N/A'));
                    $uptimeShort = $uptimeRaw;
                    if (preg_match_all('/(\d+)\s+(year|week|day|hour|minute)s?/i', $uptimeRaw, $um, PREG_SET_ORDER)) {
                        $uMap = ['year' => 0, 'week' => 0, 'day' => 0, 'hour' => 0, 'minute' => 0];
                        foreach ($um as $m) {
                            $uMap[strtolower($m[2])] += (int) $m[1];
                        }
                        $uLang = function_exists('getCurrentLang') ? getCurrentLang() : 'en';
                        $uUnits = match ($uLang) {
                            'tr' => ['d' => 'g', 'h' => 's', 'm' => 'dk'],
                            'de' => ['d' => 'T', 'h' => 'Std', 'm' => 'm'],
                            default => ['d' => 'd', 'h' => 'h', 'm' => 'm'],
                        };
                        $uDays = $uMap['year'] * 365 + $uMap['week'] * 7 + $uMap['day'];
                        $uParts = [];
                        if ($uDays > 0) {
                            $uParts[] = $uDays . $uUnits['d'];
                        }
                        if ($uMap['hour'] > 0) {
                            $uParts[] = $uMap['hour'] . $uUnits['h'];
                        }
                        if ($uMap['minute'] > 0 || $uParts === []) {
                            $uParts[] = $uMap['minute'] . $uUnits['m'];
                        }
                        $uptimeShort = implode(' ', $uParts);
                    }
                    ?>
                    <div class="u-fs-14 u-fw-700 u-text-main u-mt-2" data-tip="<?php echo h($uptimeRaw); ?>" data-tip-tap="1"><?php echo h($uptimeShort); ?></div>
                </div>
            </div>
        </div>

        <!-- 5. All services, each with its state and a restart button -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="services" data-card-label="<?php echo h(t('dashboard.service_control')); ?>" data-card-title="<?php echo h(t('netsvc.services')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('dashboard.service_control')); ?>" aria-label="<?php echo h(t('dashboard.service_control')); ?>"><i class="fas fa-cogs"></i></span>
            </div>
            <div class="u-d-grid u-gtc-repeat-auto-fill-minmax-260-1fr u-gap-8-16">
                <?php foreach ($services as $svc):
                    $dotClass = $svc['state'] === 'on' ? 'is-on' : ($svc['state'] === 'failed' ? 'is-failed' : '');
                    $restartLabel = sprintf(t('dashboard.restart_service'), $svc['label']);
                ?>
                    <div class="dash-svc-item">
                        <span class="dash-svc-dot <?php echo $dotClass; ?>" data-tip="<?php echo h(t('dashboard.svc_state_' . $svc['state'])); ?>" aria-hidden="true"></span>
                        <div class="u-flex-1 u-minw-0">
                            <div class="u-fs-12 u-fw-700"><?php echo h($svc['label']); ?></div>
                            <div class="u-muted u-fs-11"><?php echo h($svc['unit']); ?> · <?php echo t('dashboard.svc_state_' . $svc['state']); ?></div>
                        </div>
                        <form method="POST" autocomplete="off" class="u-inline" onsubmit="return confirm(<?php echo jsArg($svc['unit'] === 'asterisk' ? t('dashboard.confirm_restart_asterisk') : sprintf(t('dashboard.confirm_restart'), $svc['label'])); ?>);">
                            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                            <input type="hidden" name="system_action" value="restart_service">
                            <input type="hidden" name="service_name" value="<?php echo h($svc['unit']); ?>">
                            <button type="submit" class="btn btn-icon btn-secondary btn-xs" data-tip="<?php echo h($restartLabel); ?>" aria-label="<?php echo h($restartLabel); ?>"><i class="fas fa-rotate" aria-hidden="true"></i></button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- Dashboard Layout Modal -->
<div class="modal-overlay" id="dashLayoutModal">
    <div class="modal-card cc-layout-modal-card">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-th-large u-primary"></i> <?php echo t('cc_agent.layout_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeDashLayoutModal()" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.layout_columns'); ?></label>
                <div class="cc-layout-cols" id="dash-layout-cols">
                    <button type="button" class="cc-col-opt" data-cols="1">1</button>
                    <button type="button" class="cc-col-opt" data-cols="2">2</button>
                    <button type="button" class="cc-col-opt" data-cols="3">3</button>
                    <button type="button" class="cc-col-opt" data-cols="4">4</button>
                </div>
                <label class="cc-layout-toggle-row">
                    <input type="checkbox" data-layout-show-titles>
                    <span><?php echo t('cc_agent.layout_show_titles'); ?></span>
                </label>
            </div>
            <div class="form-group u-mb-0">
                <div class="cc-order-head">
                    <span class="cc-order-head-center"><?php echo t('cc_agent.col_enable'); ?></span>
                    <span><?php echo t('cc_agent.col_card_name'); ?></span>
                    <span class="cc-order-head-center"><?php echo t('cc_agent.col_card_size'); ?></span>
                    <span class="cc-order-head-right"><?php echo t('cc_agent.col_order'); ?></span>
                </div>
                <div class="cc-order-list" id="dash-order-list"></div>
            </div>
        </div>
        <?php echo uiModalFooter(
            'closeDashLayoutModal()',
            false,
            '',
            'fa-save',
            '<button type="button" class="btn btn-secondary" onclick="resetDashLayoutModal()"><i class="fas fa-undo"></i><span class="btn-label">' . h(t('common.reset')) . '</span></button>'
            . '<button type="button" class="btn btn-primary" onclick="saveDashLayoutModal()"><i class="fas fa-save"></i><span class="btn-label">' . h(t('cc_agent.save')) . '</span></button>'
        ); ?>
    </div>
</div>

<script>
window.DASHBOARD_PAGE = {
    labels: { free: <?php echo json_encode(t('dashboard.live_trunk_idle')); ?>, none: <?php echo json_encode(t('dashboard.live_no_trunks')); ?> },
    live: <?php echo json_encode($live, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>
};
</script>
<script src="<?php echo asset('/assets/js/card_grid_layout.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/dashboard.js'); ?>"></script>
