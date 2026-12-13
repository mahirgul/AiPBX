<?php
/**
 * @var array<string, mixed> $status
 * @var array{status:string, message:string} $health
 * @var string $log_tail
 * @var bool $sso_only
 * @var list<string> $interfaces
 * @var list<string> $local_ips
 */
$role = (string) ($status['role'] ?? 'standalone');
$roleStatusMap = [
    'primary' => ['status-info', 'fa-crown'],
    'standby' => ['status-warning', 'fa-shield-halved'],
    'standalone' => ['status-muted', 'fa-server'],
];
$healthStatusMap = [
    'ok' => ['status-success', 'fa-check-circle'],
    'warn' => ['status-warning', 'fa-exclamation-circle'],
    'fail' => ['status-danger', 'fa-exclamation-triangle'],
    'off' => ['status-muted', 'fa-power-off'],
];
$healthStatus = (string) ($health['status'] ?? 'off');
[$roleStatusClass, $roleIcon] = $roleStatusMap[$role] ?? $roleStatusMap['standalone'];
[$healthStatusClass, $healthIcon] = $healthStatusMap[$healthStatus] ?? $healthStatusMap['off'];
$healthMessage = (string) ($health['message'] ?? '');
$vip = is_array($status['vip'] ?? null) ? $status['vip'] : [];
$wd = is_array($status['watchdog'] ?? null) ? $status['watchdog'] : [];
$wdState = is_array($status['watchdog_state'] ?? null) ? $status['watchdog_state'] : [];
$wdEnabled = !empty($wd['enabled']);
$wdPhase = (string) ($wdState['phase'] ?? ($wdEnabled ? 'watching' : 'disabled'));
$wdPhaseText = t('ha.wd_phase_' . $wdPhase);
$wdSummary = $wdEnabled
    ? (sprintf(t('ha.wd_summary_failover'), (int) ($wd['failover_timeout_sec'] ?? 20))
        . ' · '
        . (!empty($wd['auto_failback'])
            ? sprintf(t('ha.wd_summary_failback_on'), (int) ($wd['failback_stable_sec'] ?? 60))
            : t('ha.wd_summary_failback_off'))
        . ' · '
        . $wdPhaseText)
    : t('ha.wd_summary_off');
$wdTimersText = t('ha.wd_outage_label') . ': '
    . sprintf(t('ha.seconds_short'), (int) ($wdState['peer_down_sec'] ?? 0)) . ' / '
    . sprintf(t('ha.seconds_short'), (int) ($wd['failover_timeout_sec'] ?? 20))
    . ' · ' . t('ha.wd_recovery_label') . ': '
    . sprintf(t('ha.seconds_short'), (int) ($wdState['peer_stable_sec'] ?? 0)) . ' / '
    . sprintf(t('ha.seconds_short'), (int) ($wd['failback_stable_sec'] ?? 60));
$wdPrereqMet = $role !== 'standalone' && !empty($status['has_known_hosts']);
$job = is_array($status['job'] ?? null) ? $status['job'] : [];
$jobState = (string) ($job['state'] ?? 'idle');
$lastSyncAt = (int) ($status['last_sync_at'] ?? 0);
$fencedActive = (array) ($status['fenced_units_active'] ?? []);

$jsText = [];
foreach ([
    'role_standalone', 'role_primary', 'role_standby',
    'health_label_ok', 'health_label_warn', 'health_label_fail', 'health_label_off',
    'job_idle', 'job_running', 'job_done', 'job_failed',
    'sync_ok', 'sync_failed', 'sync_none',
    'fenced_yes', 'fenced_no', 'vip_enabled', 'vip_disabled',
    'confirm_phrase_promote', 'confirm_phrase_demote', 'confirm_phrase_disable',
    'confirm_warn_promote', 'confirm_warn_demote', 'confirm_warn_disable',
    'btn_promote_go', 'btn_demote_go', 'btn_disable_go',
    'copied', 'request_failed', 'audit_ok', 'audit_warn', 'audit_fail',
    'no_issues', 'none', 'seconds_ago', 'minutes_ago',
    'pubkey_not_generated', 'label_fingerprint', 'err_scan_host_need_ip', 'seconds_short',
    'wd_enabled_badge', 'wd_disabled_badge',
    'wd_summary_off', 'wd_summary_failover', 'wd_summary_failback_on', 'wd_summary_failback_off',
    'wd_outage_label', 'wd_recovery_label',
    'wd_phase_disabled', 'wd_phase_watching', 'wd_phase_peer_down', 'wd_phase_quorum_blocked',
    'wd_phase_promoting', 'wd_phase_failback_counting', 'wd_phase_waiting_idle', 'wd_phase_failing_back',
    'wd_phase_peer_unreachable', 'wd_phase_peer_and_quorum_down', 'wd_phase_self_fencing',
    'wd_phase_cooldown', 'wd_phase_paused_ha_op',
] as $k) {
    $jsText[$k] = t('ha.' . $k);
}

$pagePayload = json_encode([
    'running' => $jobState === 'running',
    'ssoOnly' => (bool) $sso_only,
    'status' => $status,
    'health' => $health,
    'text' => $jsText,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<div class="card tabbed-page" id="ha-root" data-ha-page="<?php echo h((string) $pagePayload); ?>">
    <?php echo uiPageHeaderOpen('fa-server', t('ha.page_title'), 'haHelpBox'); ?>
        <button type="button" id="ha-role-badge" class="ui-status-icon-pill <?php echo $roleStatusClass; ?>" data-tip="<?php echo h(t('ha.role_' . $role)); ?>" data-tip-tap="1" aria-label="<?php echo h(t('ha.role_' . $role)); ?>">
            <i class="fas <?php echo $roleIcon; ?>" aria-hidden="true"></i>
        </button>
        <button type="button" id="ha-health-badge" class="ui-status-icon-pill <?php echo $healthStatusClass; ?>" data-tip="<?php echo h(t('ha.health_label_' . $healthStatus)); ?>" data-tip-tap="1" aria-label="<?php echo h(t('ha.health_label_' . $healthStatus)); ?>">
            <i class="fas <?php echo $healthIcon; ?>" aria-hidden="true"></i>
        </button>
    <?php echo uiPageHeaderActions(); ?>
        <button type="button" class="btn btn-secondary btn-icon" id="ha-refresh-btn" title="<?php echo h(t('ha.btn_refresh')); ?>" aria-label="<?php echo h(t('ha.btn_refresh')); ?>">
            <i class="fas fa-rotate" aria-hidden="true"></i>
        </button>
    <?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('haHelpBox', t('ha.help_title')); ?>
        <?php echo t('ha.help_body'); ?>
    <?php echo uiHelpBoxClose(); ?>

    <div id="ha-health-alert" class="alert <?php echo $healthStatus === 'fail' ? 'alert-danger' : ($healthStatus === 'warn' ? 'alert-warning' : ($healthStatus === 'ok' ? 'alert-success' : 'alert-info')); ?> u-mb-16">
            <i class="fas <?php echo $healthStatus === 'fail' ? 'fa-circle-xmark' : ($healthStatus === 'warn' ? 'fa-triangle-exclamation' : ($healthStatus === 'ok' ? 'fa-circle-check' : 'fa-circle-info')); ?>"></i>
            <span id="ha-health-message"><?php echo h($healthMessage); ?></span>
        </div>

        <?php echo uiTabs([
            'overview' => ['label' => t('ha.tab_overview'), 'icon' => 'fa-gauge-high'],
            'replication' => ['label' => t('ha.tab_replication'), 'icon' => 'fa-arrows-rotate'],
            'watchdog' => ['label' => t('ha.tab_watchdog'), 'icon' => 'fa-heart-pulse'],
            'vip' => ['label' => t('ha.tab_vip'), 'icon' => 'fa-network-wired'],
        ], 'overview'); ?>

        <div data-tab-pane="overview" class="u-mt-16">
            <div class="u-grid-3 u-mb-16">
                <div class="card u-p-16">
                    <div class="u-muted u-fs-12 u-mb-4"><?php echo t('ha.card_node_role'); ?></div>
                    <div class="u-fs-24 u-fw-800" id="ha-kpi-role"><?php echo h(t('ha.role_' . $role)); ?></div>
                    <div class="u-muted u-fs-12 u-mt-4" id="ha-kpi-version">
                        <?php echo t('ha.label_version'); ?>: <?php echo h((string) ($status['version'] ?: '—')); ?>
                    </div>
                </div>
                <div class="card u-p-16">
                    <div class="u-muted u-fs-12 u-mb-4"><?php echo t('ha.card_replication'); ?></div>
                    <div class="u-fs-24 u-fw-800" id="ha-kpi-sync">
                        <?php echo h($lastSyncAt > 0 ? formatDateTime($lastSyncAt) : t('ha.sync_none')); ?>
                    </div>
                    <div class="u-muted u-fs-12 u-mt-4" id="ha-kpi-peer">
                        <?php echo t('ha.label_peer'); ?>: <?php echo h((string) ($status['peer_host'] ?: '—')); ?>
                    </div>
                </div>
                <div class="card u-p-16">
                    <div class="u-muted u-fs-12 u-mb-4"><?php echo t('ha.card_fence'); ?></div>
                    <div class="u-fs-24 u-fw-800" id="ha-kpi-fence">
                        <?php echo h(!empty($status['standby_fenced']) ? t('ha.fenced_yes') : t('ha.fenced_no')); ?>
                    </div>
                    <div class="u-muted u-fs-12 u-mt-4" id="ha-kpi-vip">
                        <?php echo t('ha.label_vip'); ?>: <?php echo h(!empty($vip['enabled']) ? (string) ($vip['vip_cidr'] ?? '') : t('ha.vip_disabled')); ?>
                    </div>
                </div>
            </div>

            <?php echo uiTableOpen([
                t('ha.col_metric'),
                t('ha.col_value'),
            ], ['id' => 'ha-summary-table', 'body_id' => 'ha-summary-rows', 'search' => false, 'frame' => 'u-mb-16']); ?>
                <tr><td class="u-muted"><?php echo t('ha.metric_local_ips'); ?></td><td class="u-mono u-fs-12" id="ha-row-local-ips"><?php echo h(implode(', ', $local_ips) ?: '—'); ?></td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_peer_version'); ?></td><td id="ha-row-peer-version"><?php echo h((string) ($status['peer_version'] ?: '—')); ?></td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_sync_interval'); ?></td><td id="ha-row-interval"><?php echo h((string) (int) ($status['sync_interval_min'] ?? 5)); ?> min</td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_last_sync_status'); ?></td><td id="ha-row-sync-status"><?php echo h((string) ($status['last_sync_status'] ?: t('ha.sync_none'))); ?></td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_last_sync_error'); ?></td><td id="ha-row-sync-error"><?php echo h((string) ($status['last_sync_error'] ?: '—')); ?></td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_fenced_units'); ?></td><td class="u-mono u-fs-12" id="ha-row-fenced-units"><?php echo h($fencedActive ? implode(', ', $fencedActive) : t('ha.none')); ?></td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_watchdog'); ?></td><td id="ha-row-watchdog"><?php echo h($wdSummary); ?></td></tr>
                <tr><td class="u-muted"><?php echo t('ha.metric_vrrp_state'); ?></td><td id="ha-row-vrrp"><?php echo h(!empty($vip['enabled']) ? (($vip['vrrp_state'] ?: 'ACTIVE') . ' · ' . ($vip['vip_cidr'] ?? '')) : t('ha.vip_disabled')); ?></td></tr>
            <?php echo uiTableClose(); ?>

            <div class="u-flex-gap u-wrap u-ai-center u-mb-16">
                <button type="button" class="btn btn-primary" id="ha-sync-btn" <?php echo $role !== 'primary' ? 'disabled' : ''; ?>>
                    <i class="fas fa-arrows-rotate"></i> <?php echo t('ha.btn_sync_now'); ?>
                </button>
                <button type="button" class="btn btn-secondary" id="ha-check-btn">
                    <i class="fas fa-stethoscope"></i> <?php echo t('ha.btn_run_check'); ?>
                </button>
                <button type="button" class="btn btn-warning" id="ha-promote-open-btn" <?php echo $role === 'standalone' ? 'disabled' : ''; ?>>
                    <i class="fas fa-arrow-up"></i> <?php echo t('ha.btn_promote'); ?>
                </button>
                <button type="button" class="btn btn-secondary" id="ha-demote-open-btn" <?php echo $role === 'standalone' ? 'disabled' : ''; ?>>
                    <i class="fas fa-arrow-down"></i> <?php echo t('ha.btn_demote'); ?>
                </button>
                <button type="button" class="btn btn-danger" id="ha-disable-open-btn" <?php echo $role === 'standalone' ? 'disabled' : ''; ?>>
                    <i class="fas fa-power-off"></i> <?php echo t('ha.btn_disable'); ?>
                </button>
            </div>

            <div id="ha-check-result" class="alert alert-info u-mb-16" hidden>
                <i class="fas fa-clipboard-check"></i>
                <div class="u-flex-1" id="ha-check-body"></div>
            </div>

            <div id="ha-confirm-panel" class="card u-p-16 u-mb-16 u-bd-1-solid-danger" hidden>
                <h4 class="u-fw-700 u-m-0-0-8" id="ha-confirm-title"></h4>
                <p class="u-fs-13 u-danger u-m-0-0-12" id="ha-confirm-warning"></p>
                <div id="ha-promote-opts" class="u-mb-12" hidden>
                    <label class="u-check-label u-fs-13 u-mb-8">
                        <input type="checkbox" id="ha-promote-switchover" class="u-accent">
                        <?php echo t('ha.opt_switchover'); ?>
                    </label>
                    <label class="u-check-label u-fs-13 u-mb-12">
                        <input type="checkbox" id="ha-promote-force" class="u-accent">
                        <?php echo t('ha.opt_force_promote'); ?>
                    </label>
                    <div class="u-grid-2">
                        <div class="form-group u-m-0">
                            <label class="form-label u-fs-12" for="ha-readdress-old"><?php echo t('ha.field_readdress_old'); ?></label>
                            <input type="text" id="ha-readdress-old" class="form-control" placeholder="192.168.1.10" autocomplete="off">
                        </div>
                        <div class="form-group u-m-0">
                            <label class="form-label u-fs-12" for="ha-readdress-new"><?php echo t('ha.field_readdress_new'); ?></label>
                            <input type="text" id="ha-readdress-new" class="form-control" placeholder="192.168.1.11" autocomplete="off">
                        </div>
                    </div>
                </div>
                <div class="u-grid-2 u-mb-12">
                    <div class="form-group u-m-0">
                        <label class="form-label u-fs-12" for="ha-confirm-phrase">
                            <?php echo t('ha.field_confirm_phrase'); ?>: <code id="ha-confirm-expected">PROMOTE</code>
                        </label>
                        <input type="text" id="ha-confirm-phrase" class="form-control" autocomplete="off" spellcheck="false">
                    </div>
                    <?php if (!$sso_only): ?>
                    <div class="form-group u-m-0">
                        <label class="form-label u-fs-12" for="ha-confirm-password"><?php echo t('ha.field_admin_password'); ?></label>
                        <input type="password" id="ha-confirm-password" class="form-control" autocomplete="current-password">
                    </div>
                    <?php endif; ?>
                </div>
                <div class="u-flex-gap">
                    <button type="button" class="btn btn-danger" id="ha-confirm-submit"></button>
                    <button type="button" class="btn btn-secondary" id="ha-confirm-cancel"><?php echo t('common.cancel'); ?></button>
                </div>
            </div>

            <div class="u-mb-8 u-fs-13">
                <strong><?php echo t('ha.job_title'); ?>:</strong>
                <span id="ha-job-status">
                    <?php echo h(t('ha.job_' . ($jobState !== '' ? $jobState : 'idle')) . (!empty($job['step']) ? ' — ' . $job['step'] : '')); ?>
                </span>
            </div>
            <div>
                <div class="u-strong u-mb-6"><?php echo t('ha.log_title'); ?></div>
                <pre class="u-white-space-pre-wrap u-bg-0f172a u-c-e2e8f0 u-r-8 u-p-12 u-fs-11 u-maxh-320 u-of-auto" id="ha-log"><?php echo h($log_tail !== '' ? $log_tail : '—'); ?></pre>
            </div>
        </div>

        <div data-tab-pane="replication" class="u-mt-16" hidden>
            <div class="card u-p-16 u-mb-16 u-bd-1-solid-border-color">
                <div class="u-flex-gap u-jc-space-between u-ai-center u-wrap u-mb-8">
                    <strong class="u-fs-14"><?php echo t('ha.local_pubkey_title'); ?></strong>
                    <div class="u-flex-gap u-wrap">
                        <button type="button" class="btn btn-primary btn-sm" id="ha-gen-key-btn"<?php echo !empty($status['pubkey']) ? ' hidden' : ''; ?>>
                            <i class="fas fa-key"></i> <?php echo t('ha.btn_gen_key'); ?>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" id="ha-copy-pubkey-btn">
                            <i class="fas fa-copy"></i> <?php echo t('ha.btn_copy_pubkey'); ?>
                        </button>
                    </div>
                </div>
                <code class="u-fs-12 u-user-select-all u-word-break-break-all" id="ha-local-pubkey"><?php echo h((string) ($status['pubkey'] ?: t('ha.pubkey_not_generated'))); ?></code>
                <div class="u-muted u-fs-11 u-mt-4" id="ha-local-fingerprint">
                    <?php echo !empty($status['pubkey_fingerprint']) ? h($status['pubkey_fingerprint']) : ''; ?>
                </div>
            </div>

            <div class="u-grid-2">
                <div class="card u-p-16">
                    <h4 class="u-fw-700 u-m-0-0-8"><i class="fas fa-server u-primary"></i> <?php echo t('ha.init_primary_title'); ?></h4>
                    <p class="u-muted u-fs-12 u-m-0-0-12"><?php echo t('ha.init_primary_help'); ?></p>
                    <form id="ha-init-primary-form" autocomplete="off">
                        <div class="form-group">
                            <label class="form-label" for="ha-pri-peer"><?php echo t('ha.field_standby_host'); ?></label>
                            <input type="text" id="ha-pri-peer" name="peer_host" class="form-control" required value="<?php echo h($role === 'primary' ? (string) ($status['peer_host'] ?? '') : ''); ?>" placeholder="10.0.0.12">
                        </div>
                        <div class="u-grid-2">
                            <div class="form-group">
                                <label class="form-label" for="ha-pri-port"><?php echo t('ha.field_ssh_port'); ?></label>
                                <input type="number" id="ha-pri-port" name="ssh_port" class="form-control" min="1" max="65535" required value="<?php echo (int) ($status['ssh_port'] ?? 22); ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="ha-pri-interval"><?php echo t('ha.field_sync_interval'); ?></label>
                                <select id="ha-pri-interval" name="sync_interval_min" class="form-control">
                                    <?php foreach (HighAvailabilityService::SYNC_INTERVALS as $mins): ?>
                                        <option value="<?php echo $mins; ?>" <?php echo (int) ($status['sync_interval_min'] ?? 5) === $mins ? 'selected' : ''; ?>>
                                            <?php echo h(sprintf(t('ha.interval_minutes'), $mins)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <div class="u-flex-gap u-jc-space-between u-ai-center u-wrap u-mb-4">
                                <label class="form-label u-m-0" for="ha-pri-known-hosts"><?php echo t('ha.field_known_hosts'); ?></label>
                                <button type="button" class="btn btn-secondary btn-sm" id="ha-pri-scan-btn">
                                    <i class="fas fa-magnifying-glass"></i> <?php echo t('ha.btn_scan_host'); ?>
                                </button>
                            </div>
                            <textarea id="ha-pri-known-hosts" name="known_hosts" class="form-control u-mono u-fs-12" rows="3" required placeholder="10.0.0.12 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI..."></textarea>
                            <small class="u-hint" id="ha-pri-scan-fp"><?php echo t('ha.hint_known_hosts'); ?></small>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-pri-pubkey"><?php echo t('ha.field_standby_pubkey'); ?></label>
                            <textarea id="ha-pri-pubkey" name="peer_pubkey" class="form-control u-mono u-fs-12" rows="2" placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI... aipbx-ha"></textarea>
                            <small class="u-hint"><?php echo t('ha.hint_standby_pubkey'); ?></small>
                        </div>
                        <label class="u-check-label u-mb-12">
                            <input type="checkbox" name="sync_media" value="1" class="u-accent" <?php echo !empty($status['sync_media']) ? 'checked' : ''; ?>>
                            <?php echo t('ha.field_sync_media'); ?>
                        </label>
                        <div>
                            <?php echo uiSaveButton(t('ha.btn_init_primary')); ?>
                        </div>
                    </form>
                </div>

                <div class="card u-p-16">
                    <h4 class="u-fw-700 u-m-0-0-8"><i class="fas fa-shield-halved u-info"></i> <?php echo t('ha.init_standby_title'); ?></h4>
                    <p class="u-muted u-fs-12 u-m-0-0-12"><?php echo t('ha.init_standby_help'); ?></p>
                    <form id="ha-init-standby-form" autocomplete="off">
                        <div class="u-grid-2">
                            <div class="form-group">
                                <label class="form-label" for="ha-stb-peer"><?php echo t('ha.field_primary_host'); ?></label>
                                <input type="text" id="ha-stb-peer" name="peer_host" class="form-control" required value="<?php echo h($role === 'standby' ? (string) ($status['peer_host'] ?? '') : ''); ?>" placeholder="10.0.0.11">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="ha-stb-port"><?php echo t('ha.field_ssh_port'); ?></label>
                                <input type="number" id="ha-stb-port" name="ssh_port" class="form-control" min="1" max="65535" required value="<?php echo (int) ($status['ssh_port'] ?? 22); ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-stb-pubkey"><?php echo t('ha.field_peer_pubkey'); ?></label>
                            <textarea id="ha-stb-pubkey" name="peer_pubkey" class="form-control u-mono u-fs-12" rows="2" required placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI... aipbx-ha"></textarea>
                            <small class="u-hint"><?php echo t('ha.hint_peer_pubkey'); ?></small>
                        </div>
                        <div class="form-group">
                            <div class="u-flex-gap u-jc-space-between u-ai-center u-wrap u-mb-4">
                                <label class="form-label u-m-0" for="ha-stb-known-hosts"><?php echo t('ha.field_known_hosts_optional'); ?></label>
                                <button type="button" class="btn btn-secondary btn-sm" id="ha-stb-scan-btn">
                                    <i class="fas fa-magnifying-glass"></i> <?php echo t('ha.btn_scan_host'); ?>
                                </button>
                            </div>
                            <textarea id="ha-stb-known-hosts" name="known_hosts" class="form-control u-mono u-fs-12" rows="2" placeholder="10.0.0.11 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI..."></textarea>
                            <small class="u-hint" id="ha-stb-scan-fp"><?php echo t('ha.hint_known_hosts'); ?></small>
                        </div>
                        <label class="u-check-label u-mb-12">
                            <input type="checkbox" name="sync_media" value="1" class="u-accent" <?php echo !empty($status['sync_media']) ? 'checked' : ''; ?>>
                            <?php echo t('ha.field_sync_media'); ?>
                        </label>
                        <div>
                            <?php echo uiSaveButton(t('ha.btn_init_standby')); ?>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div data-tab-pane="watchdog" class="u-mt-16" hidden>
            <div class="card u-p-16 u-mb-16 u-bd-1-solid-border-color">
                <div class="u-flex-gap u-jc-space-between u-ai-center u-wrap u-mb-8">
                    <strong class="u-fs-14"><?php echo t('ha.wd_status_title'); ?></strong>
                    <span id="ha-wd-badge" class="badge <?php echo $wdEnabled ? 'badge-success' : 'badge-secondary'; ?> u-fs-11">
                        <?php echo h($wdEnabled ? t('ha.wd_enabled_badge') : t('ha.wd_disabled_badge')); ?>
                    </span>
                </div>
                <div class="u-fs-13 u-mb-4">
                    <strong class="u-muted"><?php echo t('ha.wd_label_phase'); ?>:</strong>
                    <span id="ha-wd-phase"><?php echo h($wdPhaseText); ?></span>
                </div>
                <div class="u-fs-12 u-mono u-mb-4" id="ha-wd-timers"><?php echo h($wdTimersText); ?></div>
                <div class="u-muted u-fs-12">
                    <strong><?php echo t('ha.wd_label_last_event'); ?>:</strong>
                    <span id="ha-wd-last-event"><?php echo h((string) (($wdState['last_event'] ?? '') !== '' ? $wdState['last_event'] : t('ha.none'))); ?></span>
                </div>
            </div>

            <div id="ha-wd-prereq-alert" class="alert alert-warning u-mb-16"<?php echo $wdPrereqMet ? ' hidden' : ''; ?>>
                <i class="fas fa-triangle-exclamation"></i>
                <span><?php echo t('ha.wd_prereq_missing'); ?></span>
            </div>

            <div class="card u-p-16">
                <h4 class="u-fw-700 u-m-0-0-8"><?php echo t('ha.wd_form_title'); ?></h4>
                <p class="u-muted u-fs-12 u-m-0-0-12"><?php echo t('ha.wd_form_help'); ?></p>
                <form id="ha-watchdog-form" autocomplete="off">
                    <label class="u-check-label u-mb-12">
                        <input type="checkbox" id="ha-wd-enabled" name="enabled" value="1" class="u-accent" <?php echo $wdEnabled ? 'checked' : ''; ?>>
                        <?php echo t('ha.field_wd_enabled'); ?>
                    </label>
                    <div class="form-group">
                        <label class="form-label" for="ha-wd-preferred-role"><?php echo t('ha.field_wd_preferred_role'); ?></label>
                        <select id="ha-wd-preferred-role" name="preferred_role" class="form-control">
                            <option value="primary" <?php echo ($wd['preferred_role'] ?? 'primary') === 'primary' ? 'selected' : ''; ?>><?php echo t('ha.wd_pref_primary'); ?></option>
                            <option value="standby" <?php echo ($wd['preferred_role'] ?? 'primary') === 'standby' ? 'selected' : ''; ?>><?php echo t('ha.wd_pref_standby'); ?></option>
                        </select>
                    </div>
                    <div class="u-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="ha-wd-interval"><?php echo t('ha.field_wd_interval'); ?></label>
                            <input type="number" id="ha-wd-interval" name="check_interval_sec" class="form-control" min="2" max="30" required value="<?php echo (int) ($wd['check_interval_sec'] ?? 5); ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-wd-failover"><?php echo t('ha.field_wd_failover_timeout'); ?></label>
                            <input type="number" id="ha-wd-failover" name="failover_timeout_sec" class="form-control" min="10" max="600" required value="<?php echo (int) ($wd['failover_timeout_sec'] ?? 20); ?>">
                        </div>
                    </div>
                    <label class="u-check-label u-mb-12">
                        <input type="checkbox" id="ha-wd-auto-failback" name="auto_failback" value="1" class="u-accent" <?php echo !empty($wd['auto_failback']) ? 'checked' : ''; ?>>
                        <?php echo t('ha.field_wd_auto_failback'); ?>
                    </label>
                    <div class="u-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="ha-wd-failback"><?php echo t('ha.field_wd_failback_stable'); ?></label>
                            <input type="number" id="ha-wd-failback" name="failback_stable_sec" class="form-control" min="10" max="3600" required value="<?php echo (int) ($wd['failback_stable_sec'] ?? 60); ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-wd-quorum"><?php echo t('ha.field_wd_quorum_host'); ?></label>
                            <input type="text" id="ha-wd-quorum" name="quorum_host" class="form-control" value="<?php echo h((string) ($wd['quorum_host'] ?? '')); ?>" placeholder="10.0.0.1">
                            <small class="u-hint"><?php echo t('ha.hint_wd_quorum_host'); ?></small>
                        </div>
                    </div>
                    <label class="u-check-label u-mb-8">
                        <input type="checkbox" id="ha-wd-wait-idle" name="failback_wait_idle" value="1" class="u-accent" <?php echo !empty($wd['failback_wait_idle']) ? 'checked' : ''; ?>>
                        <?php echo t('ha.field_wd_wait_idle'); ?>
                    </label>
                    <label class="u-check-label u-mb-12">
                        <input type="checkbox" id="ha-wd-readdress" name="readdress_on_failover" value="1" class="u-accent" <?php echo !empty($wd['readdress_on_failover']) ? 'checked' : ''; ?>>
                        <?php echo t('ha.field_wd_readdress'); ?>
                    </label>
                    <div id="ha-wd-readdress-fields" class="u-grid-2 u-mb-12"<?php echo empty($wd['readdress_on_failover']) ? ' hidden' : ''; ?>>
                        <div class="form-group u-m-0">
                            <label class="form-label u-fs-12" for="ha-wd-old-ip"><?php echo t('ha.field_readdress_old'); ?></label>
                            <input type="text" id="ha-wd-old-ip" name="failover_old_ip" class="form-control" value="<?php echo h((string) ($wd['failover_old_ip'] ?? '')); ?>" placeholder="192.168.1.10" autocomplete="off">
                        </div>
                        <div class="form-group u-m-0">
                            <label class="form-label u-fs-12" for="ha-wd-new-ip"><?php echo t('ha.field_readdress_new'); ?></label>
                            <input type="text" id="ha-wd-new-ip" name="failover_new_ip" class="form-control" value="<?php echo h((string) ($wd['failover_new_ip'] ?? '')); ?>" placeholder="192.168.1.11" autocomplete="off">
                        </div>
                    </div>
                    <div class="u-flex-gap u-wrap">
                        <?php echo uiSaveButton(t('ha.btn_wd_save')); ?>
                        <button type="button" class="btn btn-secondary" id="ha-wd-disable-btn" <?php echo !$wdEnabled ? 'disabled' : ''; ?>>
                            <i class="fas fa-ban"></i> <?php echo t('ha.btn_wd_disable'); ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div data-tab-pane="vip" class="u-mt-16" hidden>
            <div id="ha-keepalived-missing" class="alert alert-warning u-mb-16"<?php echo !empty($status['keepalived_installed']) ? ' hidden' : ''; ?>>
                <i class="fas fa-triangle-exclamation"></i>
                <div class="u-flex-gap u-ai-center u-jc-space-between u-wrap u-flex-1">
                    <span><?php echo t('ha.keepalived_missing'); ?></span>
                    <button type="button" class="btn btn-warning btn-sm" id="ha-install-keepalived-btn">
                        <i class="fas fa-download"></i> <?php echo t('ha.btn_install_keepalived'); ?>
                    </button>
                </div>
            </div>

            <div class="card u-p-16">
                <h4 class="u-fw-700 u-m-0-0-8"><?php echo t('ha.vip_title'); ?></h4>
                <p class="u-muted u-fs-12 u-m-0-0-12"><?php echo t('ha.vip_help'); ?></p>
                <form id="ha-vip-form" autocomplete="off">
                    <div class="u-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="ha-vip-iface"><?php echo t('ha.field_vip_interface'); ?></label>
                            <input type="text" id="ha-vip-iface" name="interface" list="ha-iface-list" class="form-control" required value="<?php echo h((string) ($vip['interface'] ?: ($interfaces[0] ?? 'eth0'))); ?>">
                            <datalist id="ha-iface-list">
                                <?php foreach ($interfaces as $iface): ?>
                                    <option value="<?php echo h($iface); ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-vip-cidr"><?php echo t('ha.field_vip_cidr'); ?></label>
                            <input type="text" id="ha-vip-cidr" name="vip_cidr" class="form-control" required value="<?php echo h((string) ($vip['vip_cidr'] ?? '')); ?>" placeholder="10.0.0.100/24">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-vip-vrid"><?php echo t('ha.field_vrid'); ?></label>
                            <input type="number" id="ha-vip-vrid" name="virtual_router_id" class="form-control" min="1" max="255" required value="<?php echo (int) ($vip['virtual_router_id'] ?? 51); ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-vip-priority"><?php echo t('ha.field_priority'); ?></label>
                            <input type="number" id="ha-vip-priority" name="priority" class="form-control" min="1" max="254" required value="<?php echo (int) ($vip['priority'] ?? ($role === 'primary' ? 150 : 100)); ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-vip-unicast"><?php echo t('ha.field_unicast_peer'); ?></label>
                            <input type="text" id="ha-vip-unicast" name="unicast_peer" class="form-control" value="<?php echo h((string) ($vip['unicast_peer'] ?? '')); ?>" placeholder="10.0.0.12">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="ha-vip-auth"><?php echo t('ha.field_auth_pass'); ?></label>
                            <input type="password" id="ha-vip-auth" name="auth_pass" class="form-control" maxlength="8" autocomplete="new-password" placeholder="<?php echo h(t('ha.hint_auth_pass')); ?>">
                        </div>
                    </div>
                    <div class="u-flex-gap u-wrap">
                        <?php echo uiSaveButton(t('ha.btn_vip_save')); ?>
                        <button type="button" class="btn btn-secondary" id="ha-vip-disable-btn" <?php echo empty($vip['enabled']) ? 'disabled' : ''; ?>>
                            <i class="fas fa-ban"></i> <?php echo t('ha.btn_vip_disable'); ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
</div>

<script src="<?php echo asset('/assets/js/high_availability.js'); ?>"></script>
