<!-- System Status Summary Banner -->
<div class="card page-header-card">
    <?php echo uiPageHeaderOpen('fa-server', t('dashboard.system_status'), 'dashHelpBox'); ?>
<?php
$pbxStatusLabel = $is_asterisk_running ? t('dashboard.status_active') : t('dashboard.status_down');
$pbxStatusIcon = $is_asterisk_running ? 'fa-check-circle' : 'fa-exclamation-triangle';
$pbxStatusClass = $is_asterisk_running ? 'status-success' : 'status-danger';
?>
<button type="button" class="ui-status-icon-pill <?php echo $pbxStatusClass; ?>" data-tip="<?php echo htmlspecialchars($pbxStatusLabel, ENT_QUOTES); ?>" data-tip-tap="1" aria-label="<?php echo htmlspecialchars($pbxStatusLabel, ENT_QUOTES); ?>">
    <i class="fas <?php echo $pbxStatusIcon; ?>" aria-hidden="true"></i>
</button>
<?php echo uiPageHeaderActions(); ?>
<form method="POST" autocomplete="off" class="u-m-0 u-inline">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="system_action" value="reload_asterisk">
                <button type="submit" class="btn btn-outline-primary btn-icon btn-sm" data-tip="<?php echo htmlspecialchars(t('dashboard.reload_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('dashboard.reload_button'), ENT_QUOTES); ?>">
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

<!-- Live call status (refreshed from /api/dashboard_live.php) -->
<div class="u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16 u-mb-16" id="dashLive" style="display: grid;">
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.live_active_calls'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-16-185-129-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-success u-fs-14">
                <i class="fas fa-phone-volume"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-success" data-live="active_calls"><?php echo (int)$live['active_calls']; ?></div>
    </div>
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.live_active_channels'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-0-242-254-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-primary u-fs-14">
                <i class="fas fa-stream"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-primary" data-live="active_channels"><?php echo (int)$live['active_channels']; ?></div>
        <div class="u-fs-12 u-muted u-mt-2" data-tip="<?php echo htmlspecialchars(t('dashboard.live_processed'), ENT_QUOTES); ?>" data-tip-tap="1"><?php echo t('queue_reports.col_total'); ?>: <strong data-live="calls_processed"><?php echo (int)$live['calls_processed']; ?></strong></div>
    </div>
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.live_queue_waiting'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-245-158-11-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-warning u-fs-14">
                <i class="fas fa-user-clock"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-warning" data-live="queue_waiting"><?php echo (int)$live['queue_waiting']; ?></div>
    </div>
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.live_today'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-59-130-246-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-text-main u-fs-14">
                <i class="fas fa-calendar-day"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-text-main" data-live="today_total"><?php echo (int)$live['today_total']; ?></div>
        <div class="u-fs-12 u-muted u-mt-2">
            <span class="u-success"><?php echo t('dashboard.live_answered'); ?>: <strong data-live="today_answered"><?php echo (int)$live['today_answered']; ?></strong></span> ·
            <span class="u-danger"><?php echo t('dashboard.live_missed'); ?>: <strong data-live="today_missed"><?php echo (int)$live['today_missed']; ?></strong></span>
        </div>
    </div>
</div>

<div class="card u-mb-24 u-p-16-20">
    <div class="u-muted u-fs-12 u-fw-700 u-uppercase u-mb-10"><i class="fas fa-network-wired"></i> <?php echo t('dashboard.live_trunk_usage'); ?></div>
    <div id="dashTrunkUsage" class="dash-trunk-usage"></div>
</div>
<script>
window.DASHBOARD_PAGE = {
    labels: { free: <?php echo json_encode(t('dashboard.live_trunk_idle')); ?>, none: <?php echo json_encode(t('dashboard.live_no_trunks')); ?> },
    live: <?php echo json_encode($live, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>
};
</script>
<script src="<?php echo asset('/assets/js/dashboard.js'); ?>"></script>

<!-- 1. Total count summary cards -->
<div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16 u-mb-24">
    <!-- Users -->
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.card_users'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-59-130-246-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-c-secondary u-fs-14">
                <i class="fas fa-users-cog"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-text-main"><?php echo $user_count; ?></div>
    </div>

    <!-- Extensions -->
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.card_extensions'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-0-242-254-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-primary u-fs-14">
                <i class="fas fa-phone-square-alt"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-primary"><?php echo $online_pjsip_count; ?> <span class="u-fs-13 u-fw-600 u-muted">/ <?php echo $ext_count; ?></span></div>
    </div>

    <!-- Trunks -->
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.card_trunks'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-16-185-129-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-success u-fs-14">
                <i class="fas fa-network-wired"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-success"><?php echo $online_trunk_count; ?> <span class="u-fs-13 u-fw-600 u-muted">/ <?php echo $trunk_count; ?></span></div>
    </div>

    <!-- Incoming faxes -->
    <div class="card u-mb-0 u-p-16-20">
        <div class="u-flex-between">
            <div class="u-muted u-fs-12 u-fw-700 u-uppercase"><?php echo t('dashboard.card_fax_in'); ?></div>
            <div class="u-w-32 u-h-32 u-bg-rgba-245-158-11-0-1 u-r-8 u-d-flex u-ai-center u-jc-center u-warning u-fs-14">
                <i class="fas fa-inbox"></i>
            </div>
        </div>
        <div class="u-fs-26 u-fw-800 u-mt-6 u-warning"><?php echo $fax_rx_count; ?></div>
    </div>
</div>

<!-- 3. Server info and service management grid -->
<div class="u-d-grid u-gtc-repeat-auto-fit-minmax-300-1fr u-gap-20 u-mb-24">
    <!-- Server metrics -->
    <div class="card u-mb-0 u-grid-column-1-1">
        <div class="card-header u-pb-12">
            <div class="card-title">
                <i class="fas fa-microchip u-primary"></i> <?php echo t('dashboard.server_metrics'); ?>
            </div>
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
                <div class="u-fs-14 u-fw-700 u-primary u-mt-2" data-tip="<?php echo htmlspecialchars($astVerFull, ENT_QUOTES); ?>" data-tip-tap="1"><?php echo htmlspecialchars($astVerShort); ?></div>
            </div>
            <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-12-16 u-r-12">
                <div class="u-muted u-fw-600 u-fs-11"><?php echo t('dashboard.metric_ram'); ?></div>
                <div class="u-fs-14 u-fw-700 u-success u-mt-2"><?php echo htmlspecialchars($ram_info); ?></div>
            </div>
            <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-12-16 u-r-12">
                <div class="u-muted u-fw-600 u-fs-11"><?php echo t('dashboard.metric_disk'); ?></div>
                <div class="u-fs-14 u-fw-700 u-warning u-mt-2"><?php echo htmlspecialchars($disk_info); ?></div>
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
                <div class="u-fs-14 u-fw-700 u-text-main u-mt-2" data-tip="<?php echo htmlspecialchars($uptimeRaw, ENT_QUOTES); ?>" data-tip-tap="1"><?php echo htmlspecialchars($uptimeShort); ?></div>
            </div>
        </div>
    </div>

    <!-- All services, each with its state and a restart button -->
    <div class="card u-mb-0 u-grid-column-1-1">
        <div class="card-header u-pb-12">
            <div class="card-title">
                <i class="fas fa-cogs u-primary"></i> <?php echo t('dashboard.service_control'); ?>
            </div>
        </div>
        <div class="u-d-grid u-gtc-repeat-auto-fill-minmax-260-1fr u-gap-8-16">
            <?php foreach ($services as $svc): $color = ['on' => 'var(--success)', 'failed' => 'var(--danger)'][$svc['state']] ?? 'var(--text-muted)'; $restartLabel = sprintf(t('dashboard.restart_service'), $svc['label']); ?>
                <div class="u-d-flex u-ai-center u-gap-8 u-minw-0">
                    <i class="fas fa-circle" aria-hidden="true" style="font-size: 9px; color: <?php echo $color; ?>;" title="<?php echo htmlspecialchars(t('dashboard.svc_state_' . $svc['state'])); ?>"></i>
                    <div class="u-flex-1 u-minw-0">
                        <div class="u-fs-12 u-fw-700"><?php echo htmlspecialchars($svc['label']); ?></div>
                        <div class="u-muted u-fs-11"><?php echo htmlspecialchars($svc['unit']); ?> · <?php echo t('dashboard.svc_state_' . $svc['state']); ?></div>
                    </div>
                    <form method="POST" autocomplete="off" class="u-inline" onsubmit="return confirm(<?php echo jsArg($svc['unit'] === 'asterisk' ? t('dashboard.confirm_restart_asterisk') : sprintf(t('dashboard.confirm_restart'), $svc['label'])); ?>);">
                        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                        <input type="hidden" name="system_action" value="restart_service">
                        <input type="hidden" name="service_name" value="<?php echo htmlspecialchars($svc['unit']); ?>">
                        <button type="submit" class="btn btn-icon btn-secondary btn-sm" title="<?php echo htmlspecialchars($restartLabel, ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars($restartLabel, ENT_QUOTES); ?>"><i class="fas fa-rotate" aria-hidden="true"></i></button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
