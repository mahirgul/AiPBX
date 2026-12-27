<?php if (!empty($pageTestFailedAt)): ?>
<div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars(sprintf(t('system_update.page_test_failed'), $pageTestFailedAt)); ?></div>
<?php endif; ?>
<?php
$latest = $check['latest'] ?? '';
$available = !empty($check['available']);
$activeChannel = ($channel ?? SystemUpdateService::channel()) === 'next' ? 'next' : 'stable';
$currentCommit = (string) ($check['current_commit'] ?? '');
// Older updaters did not say; then the update restarts Asterisk.
$restart = !array_key_exists('restart', $check ?? []) || !empty($check['restart']);
$state = $status['state'] ?? '';
$aptState = $apt_status['state'] ?? '';
$autoState = $auto_status['state'] ?? '';
$policyData = $policy ?? SystemUpdateService::defaultPolicy();
$rebootRequired = !empty($reboot_required);
$rebootPackages = is_array($reboot_packages ?? null) ? $reboot_packages : [];
$rebootPolicyData = $reboot_policy ?? SystemUpdateService::defaultRebootPolicy();
$rebootStatusData = is_array($reboot_status ?? null) ? $reboot_status : null;
$rebootState = (string) ($rebootStatusData['state'] ?? '');
$rebootActive = ($rebootState === 'rebooting' || $rebootState === 'waiting');
$anyRunning = ($state === 'running' || $aptState === 'running' || $autoState === 'running' || $rebootActive);
$state_labels = [
    'running' => t('system_update.state_running'),
    'done' => t('system_update.state_done'),
    'failed' => t('system_update.state_failed'),
    'rolled_back' => t('system_update.state_rolled_back'),
    'deferred' => t('system_update.auto_state_deferred'),
    'waiting' => t('system_update.reboot_state_waiting'),
    'rebooting' => t('system_update.reboot_state_rebooting'),
];
$dayKeys = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
$rebootSchedLabel = '';
if (($rebootPolicyData['mode'] ?? 'disabled') !== 'disabled') {
    $rbTime = sprintf('%02d:%02d', (int) $rebootPolicyData['hour'], (int) $rebootPolicyData['minute']);
    if ($rebootPolicyData['mode'] === 'once') {
        $rebootSchedLabel = t('system_update.reboot_mode_once') . ' · ' . $rbTime;
    } elseif ($rebootPolicyData['mode'] === 'weekly') {
        $dayKey = $dayKeys[(int) $rebootPolicyData['weekday']] ?? 'sun';
        $rebootSchedLabel = t('backup.frequency_weekly') . ' · ' . t('backup.day_' . $dayKey) . ' ' . $rbTime;
    } else {
        $rebootSchedLabel = t('backup.frequency_daily') . ' · ' . $rbTime;
    }
}
$state_colors = ['running' => 'var(--info, #0ea5e9)', 'done' => 'var(--success)', 'failed' => 'var(--danger)', 'rolled_back' => 'var(--warning)'];
$suTabs = [
    'update' => ['label' => t('system_update.page_title'), 'icon' => 'fa-cloud-arrow-down'],
    'os'     => ['label' => t('system_update.btn_apt_upgrade'), 'icon' => 'fa-boxes-stacked'],
    'auto'   => ['label' => t('system_update.auto_title'), 'icon' => 'fa-clock'],
];
$defaultSuTab = $aptState === 'running' ? 'os' : ($autoState === 'running' ? 'auto' : 'update');
$activeSuTab = (string) ($_GET['tab'] ?? $defaultSuTab);
if (!isset($suTabs[$activeSuTab])) {
    $activeSuTab = 'update';
}
?>
<div class="card">
    <?php echo uiPageHeader('fa-cloud-arrow-down', t('system_update.page_title'), 'systemUpdateHelpBox'); ?>
    <?php echo uiTabs($suTabs, $activeSuTab); ?>

    <?php echo uiHelpBoxOpen('systemUpdateHelpBox', t('system_update.help_title')); ?>
        <?php echo t('system_update.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

    <div id="su-reboot-alert" class="alert alert-warning u-mb-16 u-flex-between u-wrap u-gap-12"<?php echo ($rebootRequired || $rebootActive) ? '' : ' hidden'; ?>>
        <div class="u-flex-gap u-wrap u-ai-center">
            <i class="fas fa-rotate-right" aria-hidden="true"></i>
            <span id="su-reboot-alert-text"><?php echo htmlspecialchars($rebootState === 'rebooting' ? t('system_update.reboot_state_rebooting') : t('system_update.auto_reboot_required')); ?></span>
            <span id="su-reboot-pkgs" class="u-muted u-fs-12"<?php echo !empty($rebootPackages) ? '' : ' hidden'; ?>><?php if (!empty($rebootPackages)): ?>(<?php echo htmlspecialchars(implode(', ', $rebootPackages)); ?>)<?php endif; ?></span>
            <span id="su-reboot-sched-badge" class="badge badge-info"<?php echo $rebootSchedLabel !== '' ? '' : ' hidden'; ?>><?php if ($rebootSchedLabel !== ''): ?><?php echo htmlspecialchars(sprintf(t('system_update.reboot_badge'), $rebootSchedLabel)); ?><?php endif; ?></span>
        </div>
        <button type="button" class="btn btn-danger btn-sm keep-label" id="su-reboot-now-btn" data-keep-label="1" onclick="suRebootNow()"<?php echo ($anyRunning || !$rebootRequired) ? ' disabled' : ''; ?>>
            <i class="fas fa-power-off" aria-hidden="true"></i> <?php echo htmlspecialchars(t('system_update.reboot_now')); ?>
        </button>
    </div>

    <div data-tab-pane="update"<?php echo $activeSuTab === 'update' ? '' : ' hidden'; ?>>
        <div class="u-grid-2 u-mb-20">
            <div class="card u-p-16">
                <div class="u-muted u-fs-12 u-flex-gap u-ai-center">
                    <span><?php echo t('system_update.current'); ?></span>
                    <span class="badge badge-warning" id="su-channel-badge"<?php echo $activeChannel === 'next' ? '' : ' hidden'; ?>><?php echo htmlspecialchars(t('system_update.channel_badge_next')); ?></span>
                </div>
                <div class="u-fs-24 u-fw-800" id="su-current">v<?php echo htmlspecialchars($current); ?></div>
                <div class="u-muted u-fs-11" id="su-current-commit"<?php echo ($activeChannel === 'next' && $currentCommit !== '') ? '' : ' hidden'; ?>>
                    <?php if ($activeChannel === 'next' && $currentCommit !== ''): ?>next@<?php echo htmlspecialchars($currentCommit); ?><?php endif; ?>
                </div>
            </div>
            <div class="card u-p-16">
                <div class="u-muted u-fs-12"><?php echo t('system_update.latest'); ?></div>
                <div class="u-fs-24 u-fw-800" id="su-latest"><?php echo htmlspecialchars($latest ?: '—'); ?></div>
                <div class="u-muted u-fs-11" id="su-checked">
                    <?php if (!empty($check['checked_at'])): ?>
                        <?php echo t('system_update.checked_at'); ?>: <?php echo htmlspecialchars(formatDateTime($check['checked_at'])); ?>
                    <?php else: ?>
                        <?php echo t('system_update.never_checked'); ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="u-flex-gap u-wrap u-ai-flex-end u-mb-16">
            <div class="form-group u-m-0">
                <label class="form-label" for="su-channel"><?php echo htmlspecialchars(t('system_update.channel')); ?> <?php echo uiHint(t('system_update.channel_help')); ?></label>
                <select class="form-control" id="su-channel" name="channel" <?php echo $anyRunning ? 'disabled' : ''; ?>>
                    <option value="stable" <?php echo $activeChannel === 'stable' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.channel_stable')); ?></option>
                    <option value="next" <?php echo $activeChannel === 'next' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.channel_next')); ?></option>
                </select>
            </div>
            <button type="button" class="btn btn-secondary" id="su-check-btn" onclick="suCheck()">
                <i class="fas fa-rotate"></i> <?php echo t('system_update.btn_check'); ?>
            </button>
            <button type="button" class="btn btn-primary" id="su-start-btn" onclick="suStart()" <?php echo ($available && !$anyRunning) ? '' : 'disabled'; ?>>
                <i class="fas fa-download"></i> <?php echo t('system_update.btn_update'); ?>
            </button>
        </div>

        <div id="su-calls-choice" class="u-fs-12" style="margin-bottom: 12px; <?php echo $restart ? '' : 'display: none;'; ?>">
            <div class="u-fw-600 u-mb-4"><?php echo t('system_update.calls_choice'); ?></div>
            <label class="u-check-label u-mb-4" style="display: block;"><input type="radio" name="su-calls" value="wait" class="u-accent" checked> <?php echo t('system_update.calls_wait'); ?></label>
            <label class="u-check-label" style="display: block;"><input type="radio" name="su-calls" value="end" class="u-accent"> <?php echo t('system_update.calls_end'); ?></label>
        </div>
        <div id="su-waiting" class="u-fs-12 u-mb-12" style="display: none;">
            <button type="button" class="btn btn-danger btn-sm" onclick="suWhileWaiting('end_calls')"><i class="fas fa-phone-slash" aria-hidden="true"></i> <?php echo t('system_update.end_calls_now'); ?></button>
            <button type="button" class="btn btn-secondary btn-sm" onclick="suWhileWaiting('cancel')"><i class="fas fa-times" aria-hidden="true"></i> <?php echo t('system_update.cancel_update'); ?></button>
        </div>
        <div id="su-restart" class="u-fs-12" style="margin-bottom: 12px; <?php echo $available ? '' : 'display: none;'; ?> color: <?php echo $restart ? 'var(--warning)' : 'var(--success)'; ?>;">
            <?php if ($restart): ?>
                <i class="fas fa-triangle-exclamation"></i> <?php echo htmlspecialchars(sprintf(t('system_update.restart_yes'), (string)($check['restart_reason'] ?? ''))); ?>
            <?php else: ?>
                <i class="fas fa-circle-check"></i> <?php echo htmlspecialchars(t('system_update.restart_no')); ?>
            <?php endif; ?>
        </div>

        <div id="su-state" class="u-fw-600" style="margin-bottom: 10px; color: <?php echo $state_colors[$state] ?? 'inherit'; ?>;">
            <?php if ($state !== ''): ?>
                <?php echo htmlspecialchars(($state_labels[$state] ?? $state) . (!empty($status['step']) ? ' — ' . $status['step'] : '') . (!empty($status['updated_at']) ? ' (' . formatDateTime($status['updated_at']) . ')' : '')); ?>
            <?php endif; ?>
        </div>

        <div id="su-notes-box" style="<?php echo $available ? '' : 'display: none;'; ?> margin-bottom: 16px;">
            <div class="u-strong u-mb-6"><?php echo t('system_update.notes'); ?></div>
            <pre class="u-white-space-pre-wrap u-bg-bg-main u-bd-1-solid-border-color u-r-8 u-p-12 u-fs-12 u-maxh-260 u-of-auto" id="su-notes"><?php echo htmlspecialchars($check['notes'] ?? ''); ?></pre>
        </div>

        <div>
            <div class="u-strong u-mb-6"><?php echo t('system_update.log'); ?></div>
            <pre class="u-white-space-pre-wrap u-bg-0f172a u-c-e2e8f0 u-r-8 u-p-12 u-fs-11 u-maxh-360 u-of-auto" id="su-log"><?php echo htmlspecialchars($log_tail ?: '—'); ?></pre>
        </div>
    </div>

    <div data-tab-pane="os"<?php echo $activeSuTab === 'os' ? '' : ' hidden'; ?>>
        <div class="u-flex-gap u-wrap u-ai-center u-mb-16">
            <button type="button" class="btn btn-primary" id="su-apt-btn" onclick="suAptUpgrade()" <?php echo $anyRunning ? 'disabled' : ''; ?>>
                <i class="fas fa-boxes-stacked"></i> <?php echo t('system_update.btn_apt_upgrade'); ?>
            </button>
        </div>

        <div id="su-apt-box">
            <div class="u-strong u-mb-6"><?php echo t('system_update.apt_log'); ?></div>
            <div id="su-apt-state" class="u-fw-600 u-mb-8">
                <?php if ($aptState !== ''): ?>
                    <?php echo htmlspecialchars(($state_labels[$aptState] ?? $aptState) . (!empty($apt_status['step']) ? ' — ' . $apt_status['step'] : '') . (!empty($apt_status['updated_at']) ? ' (' . formatDateTime($apt_status['updated_at']) . ')' : '')); ?>
                <?php endif; ?>
            </div>
            <pre class="u-white-space-pre-wrap u-bg-0f172a u-c-e2e8f0 u-r-8 u-p-12 u-fs-11 u-maxh-360 u-of-auto" id="su-apt-log"><?php echo htmlspecialchars(($apt_log_tail ?? '') ?: '—'); ?></pre>
        </div>
    </div>

    <div data-tab-pane="auto"<?php echo $activeSuTab === 'auto' ? '' : ' hidden'; ?>>
        <form id="su-policy-form" class="u-mb-16">
            <div class="u-flex-gap u-wrap u-ai-flex-end u-mb-12">
                <div class="form-group u-m-0">
                    <label class="form-label" for="su-frequency"><?php echo htmlspecialchars(t('system_update.auto_frequency')); ?> <?php echo uiHint(t('system_update.auto_help')); ?></label>
                    <select class="form-control" id="su-frequency" name="frequency">
                        <?php foreach (['disabled', 'daily', 'weekly', 'monthly'] as $freq): ?>
                            <option value="<?php echo $freq; ?>" <?php echo $policyData['frequency'] === $freq ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('backup.frequency_' . $freq)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group u-m-0">
                    <label class="form-label" for="su-time"><?php echo htmlspecialchars(t('backup.schedule_time')); ?></label>
                    <input type="time" id="su-time" class="form-control" required value="<?php echo sprintf('%02d:%02d', (int) $policyData['hour'], (int) $policyData['minute']); ?>">
                </div>
                <div class="form-group u-m-0" id="su-weekday-group"<?php echo $policyData['frequency'] !== 'weekly' ? ' hidden' : ''; ?>>
                    <label class="form-label" for="su-weekday"><?php echo htmlspecialchars(t('backup.weekday')); ?></label>
                    <select class="form-control" id="su-weekday" name="weekday">
                        <?php foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $number => $day): ?>
                            <option value="<?php echo $number; ?>" <?php echo (int) $policyData['weekday'] === $number ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('backup.day_' . $day)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group u-m-0" id="su-monthday-group"<?php echo $policyData['frequency'] !== 'monthly' ? ' hidden' : ''; ?>>
                    <label class="form-label" for="su-monthday"><?php echo htmlspecialchars(t('backup.monthday')); ?></label>
                    <input type="number" id="su-monthday" name="monthday" class="form-control u-w-100-2" min="1" max="28" value="<?php echo (int) $policyData['monthday']; ?>" required>
                </div>
                <div class="form-group u-m-0">
                    <label class="form-label" for="su-calls-policy"><?php echo htmlspecialchars(t('system_update.auto_calls_policy')); ?></label>
                    <select class="form-control" id="su-calls-policy" name="calls_policy">
                        <option value="skip" <?php echo $policyData['calls_policy'] === 'skip' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.auto_calls_skip')); ?></option>
                        <option value="wait" <?php echo $policyData['calls_policy'] === 'wait' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.auto_calls_wait')); ?></option>
                    </select>
                </div>
                <div class="form-group u-m-0">
                    <label class="form-label" for="su-auto-channel"><?php echo htmlspecialchars(t('system_update.channel')); ?> <?php echo uiHint(t('system_update.channel_help')); ?></label>
                    <select class="form-control" id="su-auto-channel" <?php echo $anyRunning ? 'disabled' : ''; ?>>
                        <option value="stable" <?php echo $activeChannel === 'stable' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.channel_stable')); ?></option>
                        <option value="next" <?php echo $activeChannel === 'next' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.channel_next')); ?></option>
                    </select>
                </div>
            </div>
            <div class="u-flex-gap u-wrap u-mb-12">
                <label class="u-check-label">
                    <input type="checkbox" class="u-accent" id="su-update-os" name="update_os" value="1" <?php echo !empty($policyData['update_os']) ? 'checked' : ''; ?>>
                    <?php echo htmlspecialchars(t('system_update.auto_update_os')); ?>
                </label>
                <label class="u-check-label">
                    <input type="checkbox" class="u-accent" id="su-update-aipbx" name="update_aipbx" value="1" <?php echo !empty($policyData['update_aipbx']) ? 'checked' : ''; ?>>
                    <?php echo htmlspecialchars(t('system_update.auto_update_aipbx')); ?>
                </label>
                <label class="u-check-label">
                    <input type="checkbox" class="u-accent" id="su-update-plugins" name="update_plugins" value="1" <?php echo !empty($policyData['update_plugins']) ? 'checked' : ''; ?>>
                    <?php echo htmlspecialchars(t('system_update.auto_update_plugins')); ?>
                </label>
                <label class="u-check-label">
                    <input type="checkbox" class="u-accent" id="su-auto-reload" name="auto_reload" value="1" <?php echo !empty($policyData['auto_reload']) ? 'checked' : ''; ?>>
                    <?php echo htmlspecialchars(t('system_update.auto_reload')); ?>
                </label>
            </div>
            <?php if (empty($catalog_enabled)): ?>
                <div class="u-muted u-fs-12 u-mb-12"><?php echo htmlspecialchars(t('system_update.auto_catalog_off')); ?></div>
            <?php endif; ?>
            <div class="u-flex-gap u-wrap">
                <?php echo uiSaveButton(); ?>
                <button type="button" class="btn btn-secondary btn-sm" id="su-auto-run-btn"<?php echo $anyRunning ? ' disabled' : ''; ?>>
                    <i class="fas fa-play"></i> <?php echo htmlspecialchars(t('system_update.auto_run_now')); ?>
                </button>
            </div>
        </form>

        <div class="card u-p-16 u-mb-16">
            <form id="su-reboot-policy-form">
                <div class="u-flex-gap u-wrap u-ai-flex-end u-mb-12">
                    <div class="form-group u-m-0">
                        <label class="form-label" for="su-reboot-mode"><?php echo htmlspecialchars(t('system_update.reboot_auto_title')); ?> <?php echo uiHint(t('system_update.reboot_auto_help')); ?></label>
                        <select class="form-control" id="su-reboot-mode" name="mode">
                            <option value="disabled" <?php echo $rebootPolicyData['mode'] === 'disabled' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('backup.frequency_disabled')); ?></option>
                            <option value="once" <?php echo $rebootPolicyData['mode'] === 'once' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.reboot_mode_once')); ?></option>
                            <option value="daily" <?php echo $rebootPolicyData['mode'] === 'daily' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('backup.frequency_daily')); ?></option>
                            <option value="weekly" <?php echo $rebootPolicyData['mode'] === 'weekly' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('backup.frequency_weekly')); ?></option>
                        </select>
                    </div>
                    <div class="form-group u-m-0" id="su-reboot-time-group"<?php echo $rebootPolicyData['mode'] === 'disabled' ? ' hidden' : ''; ?>>
                        <label class="form-label" for="su-reboot-time"><?php echo htmlspecialchars(t('backup.schedule_time')); ?></label>
                        <input type="time" id="su-reboot-time" class="form-control" required value="<?php echo sprintf('%02d:%02d', (int) $rebootPolicyData['hour'], (int) $rebootPolicyData['minute']); ?>">
                    </div>
                    <div class="form-group u-m-0" id="su-reboot-weekday-group"<?php echo $rebootPolicyData['mode'] !== 'weekly' ? ' hidden' : ''; ?>>
                        <label class="form-label" for="su-reboot-weekday"><?php echo htmlspecialchars(t('backup.weekday')); ?></label>
                        <select class="form-control" id="su-reboot-weekday" name="weekday">
                            <?php foreach ($dayKeys as $number => $day): ?>
                                <option value="<?php echo $number; ?>" <?php echo (int) $rebootPolicyData['weekday'] === $number ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('backup.day_' . $day)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group u-m-0" id="su-reboot-calls-group"<?php echo $rebootPolicyData['mode'] === 'disabled' ? ' hidden' : ''; ?>>
                        <label class="form-label" for="su-reboot-calls-policy"><?php echo htmlspecialchars(t('system_update.auto_calls_policy')); ?></label>
                        <select class="form-control" id="su-reboot-calls-policy" name="calls_policy">
                            <option value="skip" <?php echo $rebootPolicyData['calls_policy'] === 'skip' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.auto_calls_skip')); ?></option>
                            <option value="wait" <?php echo $rebootPolicyData['calls_policy'] === 'wait' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('system_update.auto_calls_wait')); ?></option>
                        </select>
                    </div>
                    <div class="form-group u-m-0">
                        <?php echo uiSaveButton(); ?>
                    </div>
                </div>
                <div id="su-reboot-state" class="u-fw-600 u-fs-12"<?php echo $rebootState !== '' ? '' : ' hidden'; ?>>
                    <?php if ($rebootState !== ''): ?>
                        <?php echo htmlspecialchars(($state_labels[$rebootState] ?? $rebootState) . (!empty($rebootStatusData['step']) ? ' — ' . $rebootStatusData['step'] : '') . (!empty($rebootStatusData['updated_at']) ? ' (' . formatDateTime($rebootStatusData['updated_at']) . ')' : '')); ?>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div id="su-auto-state" class="u-fw-600 u-mb-8">
            <?php if ($autoState !== ''): ?>
                <?php echo htmlspecialchars(($state_labels[$autoState] ?? $autoState) . (!empty($auto_status['step']) ? ' — ' . $auto_status['step'] : '') . (!empty($auto_status['updated_at']) ? ' (' . formatDateTime($auto_status['updated_at']) . ')' : '')); ?>
            <?php endif; ?>
        </div>

        <div id="su-auto-log-box"<?php echo ($autoState !== '' || ($auto_log_tail ?? '') !== '') ? '' : ' hidden'; ?>>
            <div class="u-strong u-mb-6"><?php echo htmlspecialchars(t('system_update.auto_log')); ?></div>
            <pre class="u-white-space-pre-wrap u-bg-0f172a u-c-e2e8f0 u-r-8 u-p-12 u-fs-11 u-maxh-360 u-of-auto" id="su-auto-log"><?php echo htmlspecialchars(($auto_log_tail ?? '') ?: '—'); ?></pre>
        </div>
    </div>
</div>

<script>
window.SYSTEM_UPDATE_PAGE = {
    running: <?php echo jsValue($state === 'running'); ?>,
    apt_running: <?php echo jsValue($aptState === 'running'); ?>,
    auto_running: <?php echo jsValue($autoState === 'running'); ?>,
    rebooting: <?php echo jsValue($rebootActive); ?>,
    restart: <?php echo jsValue($restart); ?>,
    channel: <?php echo jsValue($activeChannel); ?>,
    days: <?php echo jsValue(array_map(static fn(string $d): string => t('backup.day_' . $d), $dayKeys)); ?>,
    text: {
    running: <?php echo jsValue(t('system_update.state_running')); ?>,
    done: <?php echo jsValue(t('system_update.state_done')); ?>,
    failed: <?php echo jsValue(t('system_update.state_failed')); ?>,
    rolled_back: <?php echo jsValue(t('system_update.state_rolled_back')); ?>,
    deferred: <?php echo jsValue(t('system_update.auto_state_deferred')); ?>,
    waiting: <?php echo jsValue(t('system_update.reboot_state_waiting')); ?>,
    rebooting: <?php echo jsValue(t('system_update.reboot_state_rebooting')); ?>,
    confirm: <?php echo jsValue(t('system_update.confirm')); ?>,
    confirm_no_restart: <?php echo jsValue(t('system_update.confirm_no_restart')); ?>,
    confirm_end_calls: <?php echo jsValue(t('system_update.confirm_end_calls')); ?>,
    confirm_apt: <?php echo jsValue(t('system_update.confirm_apt')); ?>,
    apt_started: <?php echo jsValue(t('system_update.apt_started')); ?>,
    confirm_auto_run: <?php echo jsValue(t('system_update.auto_confirm_run')); ?>,
    auto_started: <?php echo jsValue(t('system_update.auto_started')); ?>,
    policy_saved: <?php echo jsValue(t('system_update.auto_policy_saved')); ?>,
    policy_invalid: <?php echo jsValue(t('system_update.auto_policy_invalid')); ?>,
    channel_saved: <?php echo jsValue(t('system_update.channel_saved')); ?>,
    channel_invalid: <?php echo jsValue(t('system_update.channel_invalid')); ?>,
    channel_confirm_next: <?php echo jsValue(t('system_update.channel_confirm_next')); ?>,
    reboot_required: <?php echo jsValue(t('system_update.auto_reboot_required')); ?>,
    reboot_confirm: <?php echo jsValue(t('system_update.reboot_confirm')); ?>,
    reboot_started: <?php echo jsValue(t('system_update.reboot_started')); ?>,
    reboot_failed: <?php echo jsValue(t('system_update.reboot_failed')); ?>,
    reboot_complete: <?php echo jsValue(t('system_update.reboot_complete')); ?>,
    reboot_policy_saved: <?php echo jsValue(t('system_update.reboot_policy_saved')); ?>,
    reboot_policy_invalid: <?php echo jsValue(t('system_update.reboot_policy_invalid')); ?>,
    reboot_badge: <?php echo jsValue(t('system_update.reboot_badge')); ?>,
    reboot_mode_once: <?php echo jsValue(t('system_update.reboot_mode_once')); ?>,
    freq_daily: <?php echo jsValue(t('backup.frequency_daily')); ?>,
    freq_weekly: <?php echo jsValue(t('backup.frequency_weekly')); ?>,
    restart_yes: <?php echo jsValue(t('system_update.restart_yes')); ?>,
    restart_no: <?php echo jsValue(t('system_update.restart_no')); ?>,
    up_to_date: <?php echo jsValue(t('system_update.up_to_date')); ?>,
    unreachable: <?php echo jsValue(t('system_update.unreachable')); ?>
    }
};
</script>
<script src="<?php echo asset('/assets/js/system_update.js'); ?>"></script>
