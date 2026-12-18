<?php
/** @var string $csrf @var array $checks @var array $settings @var array $recipientIds @var array $users @var bool $runQueued @var array $monitoredDeskPhones */
$badge = ['ok' => 'badge-success', 'warn' => 'badge-warning', 'fail' => 'badge-danger', 'info' => 'badge-info', 'off' => 'badge-primary', 'unknown' => 'badge-primary'];
$intervalLabel = fn(int $m) => $m === 0 ? t('health.interval_off') : ($m < 60 ? sprintf(t('health.interval_min'), $m) : ($m < 1440 ? sprintf(t('health.interval_hours'), $m / 60) : t('health.interval_daily')));
$problems = count(array_filter($checks, fn($c) => $c['interval'] > 0 && in_array($c['status'], ['warn', 'fail'], true)));
$allowedTabs = ['checks', 'alarms', 'summary'];
$requestedTab = (string) ($_POST['active_tab'] ?? $_GET['tab'] ?? 'checks');
$activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'checks';
?>
<form method="POST" autocomplete="off" id="healthForm">
<input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
<input type="hidden" name="active_tab" id="healthActiveTab" value="<?php echo h($activeTab); ?>">

<div class="card tabbed-page">
    <?php echo uiPageHeaderOpen('fa-heart-pulse', t('health.header_title'), 'healthHelpBox'); ?>
<?php echo uiBoolBadge(!$problems, t('health.sum_state_ok'), h(sprintf(t('health.sum_state_problems'), $problems)), 'u-ml-8 u-fs-11', 'danger'); ?>
<?php echo uiPageHeaderActions(); ?>

<?php echo uiPageHeaderClose(); ?>
    <?php echo uiHelpBoxOpen('healthHelpBox', t('health.help_title')); ?>
        <?php echo t('health.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

    <?php echo uiTabs([
        'checks' => ['label' => t('health.header_title'), 'icon' => 'fa-heart-pulse'],
        'alarms' => ['label' => t('health.alarms_title'), 'icon' => 'fa-envelope'],
        'summary' => ['label' => t('health.summary_title'), 'icon' => 'fa-chart-column'],
    ], $activeTab); ?>

    <div data-tab-pane="checks"<?php echo $activeTab !== 'checks' ? ' hidden' : ''; ?>>
        <?php echo uiTableOpen([
            t('health.col_check'),
            t('health.col_status'),
            t('health.col_result'),
            t('health.col_checked'),
            t('health.col_interval'),
        ]); ?>
                    <?php foreach ($checks as $key => $c): ?>
                        <tr>
                            <td><strong><?php echo h(t('health.check_' . $key)); ?></strong><br><span class="u-muted u-fs-11"><?php echo h(t('health.desc_' . $key)); ?></span></td>
                            <td>
                                <?php if ($c['interval'] === 0): ?>
                                    <span class="badge badge-primary"><?php echo t('health.interval_off'); ?></span>
                                <?php else: ?>
                                    <span class="badge <?php echo $badge[$c['status']] ?? 'badge-primary'; ?>"><?php echo h(t('health.status_' . $c['status'])); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="u-fs-12"><?php echo h($c['message']); ?></td>
                            <td class="u-fs-12 u-muted u-nowrap"><?php echo $c['checked_at'] ? h(formatShortDateTime($c['checked_at'])) : '—'; ?></td>
                            <td>
                                <select name="interval[<?php echo h($key); ?>]" class="form-control u-minw-120">
                                    <?php foreach (HealthChecks::INTERVALS as $m): ?>
                                        <option value="<?php echo $m; ?>" <?php echo $c['interval'] === $m ? 'selected' : ''; ?>><?php echo h($intervalLabel($m)); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php echo uiTableClose(); ?>
        <div class="u-card-pad">
            <div class="form-group">
                <label for="healthDeskPhones" class="form-label"><?php echo t('health.desk_phones'); ?> <?php echo uiHint(t('health.desk_phones_help')); ?></label>
                <input id="healthDeskPhones" name="health_desk_phones" class="form-control" type="text"
                       value="<?php echo h(implode(', ', $monitoredDeskPhones)); ?>">
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-ai-center u-mt-12">
                <button type="submit" name="save_health" value="1" class="btn btn-primary"><i class="fas fa-check"></i> <?php echo t('health.save'); ?></button>
                <button type="submit" name="run_all" value="1" class="btn btn-secondary"><i class="fas fa-rotate"></i> <?php echo t('health.run_now'); ?></button>
                <?php if ($runQueued): ?><span class="u-muted u-fs-12"><i class="fas fa-hourglass-half"></i> <?php echo t('health.run_queued'); ?></span><?php endif; ?>
            </div>
        </div>
    </div>

    <div data-tab-pane="alarms"<?php echo $activeTab !== 'alarms' ? ' hidden' : ''; ?>>
        <div class="u-card-pad">
            <div class="form-group">
                <label class="form-label"><?php echo t('health.recipients'); ?> <?php echo uiHint(t('health.alarms_help')); ?></label>
                <?php if ($users === []): ?>
                    <p class="u-muted u-fs-12"><?php echo t('health.no_users_with_email'); ?></p>
                <?php endif; ?>
                <?php foreach ($users as $u): ?>
                    <label class="u-check-label-6 u-d-block">
                        <input type="checkbox" name="health_recipients[]" value="<?php echo (int) $u['id']; ?>" class="u-accent" <?php echo in_array((int) $u['id'], $recipientIds, true) ? 'checked' : ''; ?>>
                        <?php echo h($u['full_name'] ?: $u['username']); ?> <span class="u-muted u-fs-12">· <?php echo h($u['email']); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="u-grid-2">
                <div class="form-group">
                    <label class="form-label"><?php echo t('health.extra_emails'); ?></label>
                    <textarea name="health_extra_emails" class="form-control" rows="2" placeholder="it@example.com"><?php echo h($settings['health_extra_emails']); ?></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('health.repeat'); ?> <?php echo uiHint(t('health.repeat_help')); ?></label>
                    <select name="health_repeat_hours" class="form-control">
                        <?php foreach (HealthService::REPEAT_HOURS as $hrs): ?>
                            <option value="<?php echo $hrs; ?>" <?php echo (int) $settings['health_repeat_hours'] === $hrs ? 'selected' : ''; ?>><?php echo h(sprintf(t('health.repeat_hours'), $hrs)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('health.quiet'); ?> <?php echo uiHint(t('health.quiet_help')); ?></label>
                    <input type="text" name="health_quiet_hours" class="form-control"
                           placeholder="22:00-07:00" value="<?php echo h($settings['health_quiet_hours']); ?>">
                </div>
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-mt-12">
                <button type="submit" name="save_health" value="1" class="btn btn-primary"><i class="fas fa-check"></i> <?php echo t('health.save'); ?></button>
            </div>
        </div>
    </div>

    <div data-tab-pane="summary"<?php echo $activeTab !== 'summary' ? ' hidden' : ''; ?>>
        <div class="u-card-pad">
            <label class="u-check-label-6 u-mb-12 u-d-block">
                <input type="checkbox" name="health_summary_enabled" value="1" class="u-accent" <?php echo $settings['health_summary_enabled'] === '1' ? 'checked' : ''; ?>>
                <?php echo t('health.summary_enabled'); ?> <?php echo uiHint(t('health.summary_help')); ?>
            </label>
            <div class="form-group u-maxw-200">
                <label class="form-label"><?php echo t('health.summary_time'); ?> <?php echo uiHint(t('health.templates_hint')); ?></label>
                <input type="time" name="health_summary_time" class="form-control" value="<?php echo h($settings['health_summary_time']); ?>">
            </div>
            <div class="u-d-flex u-gap-8 u-wrap u-mt-12">
                <button type="submit" name="save_health" value="1" class="btn btn-primary"><i class="fas fa-check"></i> <?php echo t('health.save'); ?></button>
                <button type="submit" name="send_summary" value="1" class="btn btn-secondary"><i class="fas fa-paper-plane"></i> <?php echo t('health.send_summary'); ?></button>
            </div>
        </div>
    </div>
</div>
</form>
<script>
(function () {
    const form = document.getElementById('healthForm');
    const tabInput = document.getElementById('healthActiveTab');
    if (!form || !tabInput) return;
    form.addEventListener('tabchange', function (e) {
        const key = String(e.detail || 'checks');
        tabInput.value = key;
        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            window.history.replaceState({ url: url.pathname + url.search }, '', url.pathname + url.search);
        }
    });
})();
</script>
