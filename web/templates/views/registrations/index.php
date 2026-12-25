<?php
/** @var array $reg */
$kinds = ['desk' => ['fa-phone', t('registrations.kind_desk')], 'web' => ['fa-globe', t('registrations.kind_web')], 'mobile' => ['fa-mobile-alt', t('registrations.kind_mobile')]];
$stateBadge = static function (string $status): string {
    $s = strtolower($status);
    $cls = match (true) {
        $s === 'avail' || str_starts_with($s, 'registered') => 'badge-success',
        $s === 'nonqual' || $s === '' => 'badge-info',
        default => 'badge-danger',
    };
    // Asterisk's words, said plainly; the raw one stays in the tooltip.
    $label = match (true) {
        $s === 'avail' => t('registrations.state_avail'),
        $s === 'nonqual' => t('registrations.state_nonqual'),
        $s === 'unavail', $s === 'unreachable', $s === 'unavailable' => t('registrations.state_unavail'),
        default => $status,
    };
    $tip = htmlspecialchars($status, ENT_QUOTES);
    return '<span class="badge ' . $cls . '" data-tip="' . $tip . '" data-tip-tap="1">' . htmlspecialchars($label !== '' ? $label : '—') . '</span>';
};
$ago = fn(?int $s) => $s === null ? '—' : formatDuration($s);
$c = $reg['counts'];
$allowedTabs = ['extensions', 'trunks'];
$requestedTab = (string) ($_POST['active_tab'] ?? $_GET['tab'] ?? 'extensions');
$activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'extensions';
$refreshHref = $activeTab === 'extensions' ? '/registrations' : '/registrations?tab=' . rawurlencode($activeTab);
?>
<div class="card tabbed-page" id="registrationsPage">
    <?php echo uiPageHeaderOpen('fa-plug', t('registrations.title'), 'regHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>
        <a href="<?php echo h($refreshHref); ?>" id="regRefreshBtn" data-spa-reload="true" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('registrations.refresh'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('registrations.refresh'), ENT_QUOTES); ?>"><i class="fas fa-sync-alt" aria-hidden="true"></i></a>
<?php echo uiPageHeaderClose(); ?>
    <?php echo uiHelpBoxOpen('regHelpBox', t('registrations.help_title')); ?>
        <p><?php echo t('registrations.help'); ?></p>
    <?php echo uiHelpBoxClose(); ?>

    <?php echo uiTabs([
        'extensions' => ['label' => t('sidebar.item_extensions'), 'icon' => 'fa-phone', 'badge' => (string) count($reg['extensions'])],
        'trunks'     => ['label' => t('registrations.trunks_title'), 'icon' => 'fa-network-wired', 'badge' => (string) count($reg['trunks'])],
    ], $activeTab); ?>

    <div data-tab-pane="extensions"<?php echo $activeTab !== 'extensions' ? ' hidden' : ''; ?>>
        <div class="u-d-flex u-gap-6 u-wrap u-mb-12 u-fs-13">
            <span class="badge badge-success" data-tip="<?php echo htmlspecialchars($kinds['desk'][1], ENT_QUOTES); ?>" data-tip-tap="1"><i class="fas fa-phone" aria-hidden="true"></i> <?php echo (int) $c['desk']; ?></span>
            <span class="badge badge-success" data-tip="<?php echo htmlspecialchars($kinds['web'][1], ENT_QUOTES); ?>" data-tip-tap="1"><i class="fas fa-globe" aria-hidden="true"></i> <?php echo (int) $c['web']; ?></span>
            <span class="badge badge-success" data-tip="<?php echo htmlspecialchars($kinds['mobile'][1], ENT_QUOTES); ?>" data-tip-tap="1"><i class="fas fa-mobile-alt" aria-hidden="true"></i> <?php echo (int) $c['mobile']; ?></span>
            <span class="badge badge-secondary"><?php echo h(sprintf(t('registrations.none_count'), (int) $c['none'])); ?></span>
        </div>
        <?php echo uiTableOpen([t('registrations.col_extension'), t('registrations.col_device'), t('registrations.col_state'),
            ['label' => t('registrations.col_address'), 'class' => 'col-hide-mobile'], ['label' => t('registrations.col_agent'), 'class' => 'col-hide-mobile'],
            ['label' => t('registrations.col_rtt'), 'class' => 'col-hide-mobile'], ['label' => t('registrations.col_expires'), 'class' => 'col-hide-mobile']], ['id' => 'regTable']); ?>
            <?php foreach ($reg['extensions'] as $e): ?>
                <?php $rows = [];
                // Only the devices that are registered; an extension with none is one row.
                foreach ($e['devices'] as $kind => $list) {
                    foreach ($list as $dev) {
                        $rows[] = [$kind, $dev];
                    }
                }
                if (!$rows) {
                    $rows[] = [null, null];
                } ?>
                <?php foreach ($rows as [$kind, $dev]): ?>
                    <tr>
                        <td><strong><?php echo h($e['extension']); ?></strong> <span class="u-muted u-fs-12"><?php echo h($e['name']); ?></span></td>
                        <td><?php echo $kind ? '<i class="fas ' . $kinds[$kind][0] . '"></i> ' . h($kinds[$kind][1]) : '<span class="u-muted">—</span>'; ?></td>
                        <td><?php echo $dev ? $stateBadge((string) $dev['status']) : '<span class="badge badge-secondary">' . h(t('registrations.not_registered')) . '</span>'; ?></td>
                        <td class="col-hide-mobile u-mono u-fs-12"><?php echo h($dev['address'] ?? ''); ?></td>
                        <td class="col-hide-mobile u-fs-12"><?php echo h($dev['user_agent'] ?? ''); ?></td>
                        <td class="col-hide-mobile u-fs-12"><?php echo isset($dev['rtt']) && $dev['rtt'] !== null ? h($dev['rtt'] . ' ms') : '—'; ?></td>
                        <td class="col-hide-mobile u-fs-12"><?php echo h($dev ? $ago($dev['expires_in']) : '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    </div>

    <div data-tab-pane="trunks"<?php echo $activeTab !== 'trunks' ? ' hidden' : ''; ?>>
        <?php echo uiTableOpen([t('registrations.col_trunk'), ['label' => t('registrations.col_host'), 'class' => 'col-hide-mobile'],
            t('registrations.col_registration'), t('registrations.col_reach'), ['label' => t('registrations.col_rtt'), 'class' => 'col-hide-mobile']], ['search' => false]); ?>
            <?php if (empty($reg['trunks'])): ?>
                <?php echo uiTableEmptyRow(5, t('registrations.no_trunks'), 'fa-network-wired'); ?>
            <?php endif; ?>
            <?php foreach ($reg['trunks'] as $t): ?>
                <tr>
                    <td><strong><?php echo h($t['title'] !== '' ? $t['title'] : $t['name']); ?></strong> <code class="u-fs-11"><?php echo h($t['name']); ?></code>
                        <?php if (!$t['active']): ?><span class="ui-status-icon is-inactive u-ml-6" data-tip="<?php echo h(t('common.passive')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('common.passive')); ?>"><i class="fas fa-times-circle" aria-hidden="true"></i></span><?php endif; ?></td>
                    <td class="col-hide-mobile u-mono u-fs-12"><?php echo h($t['host']); ?></td>
                    <td><?php echo !$t['registers'] ? '<span class="u-muted u-fs-12">' . h(t('registrations.ip_trunk')) . '</span>'
                        : ($t['registration'] ? $stateBadge((string) $t['registration']['status']) : $stateBadge(t('registrations.no_registration'))); ?></td>
                    <td><?php echo $t['reach'] ? $stateBadge((string) $t['reach']['status']) : $stateBadge((string) $t['state']); ?></td>
                    <td class="col-hide-mobile u-fs-12"><?php echo isset($t['reach']['rtt']) && $t['reach']['rtt'] !== null ? h($t['reach']['rtt'] . ' ms') : '—'; ?></td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    </div>
</div>
<script>
(function () {
    const root = document.getElementById('registrationsPage');
    const refreshBtn = document.getElementById('regRefreshBtn');
    if (!root) return;
    root.addEventListener('tabchange', function (e) {
        const key = String(e.detail || 'extensions');
        const nextUrl = key === 'extensions' ? '/registrations' : ('/registrations?tab=' + encodeURIComponent(key));
        if (refreshBtn) {
            refreshBtn.setAttribute('href', nextUrl);
        }
        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            window.history.replaceState({ url: url.pathname + url.search }, '', url.pathname + url.search);
        }
    });
})();
</script>
