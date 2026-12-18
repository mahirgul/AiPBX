<?php
/** @var string $csrf @var array $settings @var array $status @var array $summary @var array $bad */
$pct = fn($v) => CallQualityService::pct($v);
$badge = fn(string $level) => ['poor' => 'badge-danger', 'fair' => 'badge-warning'][$level] ?? 'badge-success';
$allowedTabs = ['summary', 'bad', 'settings'];
$defaultTab = isset($_POST['save_call_quality']) ? 'settings' : 'summary';
$requestedTab = (string) ($_POST['active_tab'] ?? $_GET['tab'] ?? $defaultTab);
$activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'summary';
?>
<div class="card tabbed-page" id="callQualityPage">
    <?php echo uiPageHeader('fa-chart-line', t('call_quality.header_title'), 'cqHelpBox'); ?>
    <?php echo uiHelpBoxOpen('cqHelpBox', t('call_quality.help_title')); ?>
        <?php echo sprintf(t('call_quality.help_body'), h(CallQualityService::FAIR_PCT)); ?>
    <?php echo uiHelpBoxClose(); ?>

    <div class="u-p-0-4-8 u-fs-13">
        <?php if (!$status['capture']): ?>
            <div class="alert alert-warning u-mb-0"><i class="fas fa-exclamation-triangle"></i> <span><strong><?php echo t('call_quality.capture_off'); ?></strong>
                <a href="/sip-capture-settings"><?php echo t('call_quality.capture_off_link'); ?> →</a></span></div>
        <?php elseif ($status['last_rtcp'] === null): ?>
            <div class="alert alert-warning u-mb-0"><i class="fas fa-exclamation-triangle"></i> <span><?php echo t('call_quality.no_reports'); ?></span></div>
        <?php else: ?>
            <span><?php echo h(sprintf(t('call_quality.last_report'), $status['last_rtcp'])); ?></span>
            <?php if ($status['pass_ago'] !== null): ?>
                <span class="u-muted u-fs-12 u-ml-8">· <?php echo h(sprintf(t('call_quality.last_pass'), $status['pass_ago'])); ?></span>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ((!$status['capture'] || $status['last_rtcp'] === null) && $status['pass_ago'] !== null): ?>
            <span class="u-muted u-fs-12 u-mt-6 u-d-block"><?php echo h(sprintf(t('call_quality.last_pass'), $status['pass_ago'])); ?></span>
        <?php endif; ?>
    </div>

    <?php echo uiTabs([
        'summary'  => ['label' => t('call_quality.summary_title'), 'icon' => 'fa-table'],
        'bad'      => ['label' => t('call_quality.bad_title'), 'icon' => 'fa-triangle-exclamation', 'badge' => count($bad) > 0 ? (string) count($bad) : '', 'badge_class' => 'badge-danger'],
        'settings' => ['label' => t('call_quality.settings_title'), 'icon' => 'fa-sliders-h'],
    ], $activeTab); ?>

    <div data-tab-pane="summary"<?php echo $activeTab !== 'summary' ? ' hidden' : ''; ?>>
        <?php echo uiTableOpen([
            t('call_quality.col_leg'),
            t('call_quality.col_calls'),
            t('call_quality.col_poor'),
            t('call_quality.col_fair'),
            t('call_quality.col_loss_in'),
            t('call_quality.col_loss_out'),
            t('call_quality.col_jitter'),
        ]); ?>
            <?php if (!$summary): ?>
                <?php echo uiTableEmptyRow(7, t('call_quality.empty_summary'), 'fa-chart-line'); ?>
            <?php endif; ?>
            <?php foreach ($summary as $r): ?>
                <tr>
                    <td><strong><?php echo h(CallQualityService::legLabel($r)); ?></strong></td>
                    <td><?php echo (int) $r['legs']; ?></td>
                    <td><?php echo (int) $r['poor'] ? '<span class="badge badge-danger">' . (int) $r['poor'] . '</span>' : '0'; ?></td>
                    <td><?php echo (int) $r['fair']; ?></td>
                    <td><?php echo h($pct($r['avg_in'])) . ' / ' . h($pct($r['max_in'])); ?></td>
                    <td><?php echo h($pct($r['avg_out'])) . ' / ' . h($pct($r['max_out'])); ?></td>
                    <td><?php echo (int) $r['jit_in'] . ' / ' . (int) $r['jit_out']; ?></td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    </div>

    <div data-tab-pane="bad"<?php echo $activeTab !== 'bad' ? ' hidden' : ''; ?>>
        <?php echo uiTableOpen([
            t('call_quality.col_time'),
            t('call_quality.col_level'),
            t('call_quality.col_leg'),
            t('call_quality.col_media_from'),
            t('call_quality.col_loss_in_max'),
            t('call_quality.col_loss_out_max'),
            t('call_quality.col_reports'),
            'Call-ID',
        ]); ?>
            <?php if (!$bad): ?>
                <?php echo uiTableEmptyRow(8, t('call_quality.empty_bad'), 'fa-circle-check'); ?>
            <?php endif; ?>
            <?php foreach ($bad as $r): ?>
                <tr>
                    <td class="u-fs-12"><?php echo h($r['first_ts']); ?></td>
                    <td><span class="badge <?php echo $badge($r['level']); ?>"><?php echo h(t('call_quality.level_' . $r['level'])); ?></span></td>
                    <td><?php echo h(CallQualityService::legLabel($r)); ?></td>
                    <td class="u-fs-12"><?php echo h($r['peer']); ?></td>
                    <td><?php echo h($pct($r['loss_in_max'])); ?></td>
                    <td><?php echo h($pct($r['loss_out_max'])); ?></td>
                    <td><?php echo (int) $r['reports_in'] . ' / ' . (int) $r['reports_out']; ?></td>
                    <td class="u-fs-11"><code><?php echo h(mb_substr($r['call_id'], 0, 24)); ?></code></td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    </div>

    <div data-tab-pane="settings"<?php echo $activeTab !== 'settings' ? ' hidden' : ''; ?>>
        <form method="POST" autocomplete="off" class="u-card-pad">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="save_call_quality" value="1">
            <input type="hidden" name="active_tab" value="settings">
            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('call_quality.field_poor_pct'); ?> <?php echo uiHint(t('call_quality.field_poor_pct_help')); ?></label>
                    <input type="number" name="poor_pct" class="form-control" min="1" max="50" value="<?php echo h((int) $settings['poor_pct']); ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('call_quality.field_alert_legs'); ?> <?php echo uiHint(t('call_quality.field_alert_legs_help')); ?></label>
                    <input type="number" name="alert_legs" class="form-control" min="1" max="50" value="<?php echo h($settings['alert_legs']); ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('call_quality.field_keep_days'); ?> <?php echo uiHint('7–3650'); ?></label>
                    <input type="number" name="keep_days" class="form-control" min="7" max="3650" value="<?php echo h($settings['keep_days']); ?>" required>
                </div>
            </div>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button></div>
        </form>
    </div>
</div>
<script>
(function () {
    const root = document.getElementById('callQualityPage');
    if (!root) return;
    root.addEventListener('tabchange', function (e) {
        const key = String(e.detail || 'summary');
        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            window.history.replaceState({ url: url.pathname + url.search }, '', url.pathname + url.search);
        }
    });
})();
</script>
