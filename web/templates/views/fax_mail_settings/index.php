<?php
/**
 * Unified Fax Settings page: Fax Units, Fax Cover Page, E-Mail, and Device tabs.
 */
$canFullFaxSettings = $can_full_fax_settings ?? true;
$canEditFull = $can_edit_full ?? hasNonReadOnlyModulePermission('fax_mail_settings', 'edit');
$canDeleteFull = $can_delete_full ?? hasNonReadOnlyModulePermission('fax_mail_settings', 'delete');
$canEditUnits = $can_edit_units ?? (hasNonReadOnlyModulePermission('fax_settings', 'edit') || $canEditFull);
$canDeleteUnits = $can_delete_units ?? (hasNonReadOnlyModulePermission('fax_settings', 'delete') || $canDeleteFull);
$active_tab = in_array($active_tab ?? 'units', ['units', 'cover', 'email', 'device'], true) ? $active_tab : 'units';
if (!$canFullFaxSettings) {
    $active_tab = 'units';
}
$faxSettingsTabs = [
    'units' => ['label' => t('fax_settings.title'), 'icon' => 'fa-building'],
];
if ($canFullFaxSettings) {
    $faxSettingsTabs['cover']  = ['label' => t('fax_cover.title'), 'icon' => 'fa-file-alt'];
    $faxSettingsTabs['email']  = ['label' => t('fax_mail_settings.tab_email'), 'icon' => 'fa-envelope'];
    $faxSettingsTabs['device'] = ['label' => t('fax_mail_settings.tab_device'), 'icon' => 'fa-fax'];
}
?>
<div class="card page-header-card">
    <?php echo uiPageHeader('fa-sliders', t('fax_mail_settings.title'), 'faxMailHelpBox'); ?>
    <?php echo uiTabs($faxSettingsTabs, $active_tab); ?>

    <?php echo uiHelpBoxOpen('faxMailHelpBox', t('fax_mail_settings.help_title')); ?>
        <p class="u-mt-0 u-mb-8"><strong><?php echo h(t('fax_settings.title')); ?>:</strong> <?php echo t('fax_settings.help_body'); ?> <?php echo t('fax_settings.help_body2'); ?></p>
        <p class="u-mt-0 u-mb-8"><strong><?php echo h(t('fax_cover.title')); ?>:</strong> <?php echo t('fax_cover.limit_colour'); ?></p>
        <p class="u-m-0"><?php echo t('fax_mail_settings.help_body'); ?></p>
    <?php echo uiHelpBoxClose(); ?>
</div>

<!-- TAB 1: Fax Units -->
<div data-tab-pane="units"<?php echo $active_tab === 'units' ? '' : ' hidden'; ?>>
    <?php require __DIR__ . '/_units_tab.php'; ?>
</div>

<?php if ($canFullFaxSettings): ?>
<!-- TAB 2: Fax Cover Page -->
<div data-tab-pane="cover"<?php echo $active_tab === 'cover' ? '' : ' hidden'; ?>>
    <?php require __DIR__ . '/_cover_tab.php'; ?>
</div>

<!-- TAB 3: E-mail & retention -->
<div data-tab-pane="email"<?php echo $active_tab === 'email' ? '' : ' hidden'; ?>>
    <div class="card">
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
            <input type="hidden" name="save_fax_email_settings" value="1">
            <input type="hidden" name="_section" value="email">
            <input type="hidden" name="_tab" value="email">

            <div class="u-grid-2">
                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_from_address'); ?> <?php echo uiHint(t('fax_mail_settings.from_address_help')); ?></label>
                    <input type="email" name="fax_email_from_address" class="form-control" value="<?php echo h($fax_from_addr); ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_from_name'); ?> <?php echo uiHint(t('fax_mail_settings.from_name_help')); ?></label>
                    <input type="text" name="fax_email_from_name" class="form-control" value="<?php echo h($fax_from_name); ?>" required>
                </div>
            </div>

            <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_rx_enabled'); ?></label>
                    <select name="fax_email_rx_enabled" class="form-control">
                        <option value="yes" <?php echo $fax_rx_enabled === 'yes' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.rx_enabled_yes'); ?></option>
                        <option value="no" <?php echo $fax_rx_enabled === 'no' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.rx_enabled_no'); ?></option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_rx_attach'); ?></label>
                    <select name="fax_email_rx_attach_pdf" class="form-control">
                        <option value="yes" <?php echo $fax_rx_attach === 'yes' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.rx_attach_yes'); ?></option>
                        <option value="no" <?php echo $fax_rx_attach === 'no' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.rx_attach_no'); ?></option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_tx_enabled'); ?></label>
                    <select name="fax_email_tx_enabled" class="form-control">
                        <option value="yes" <?php echo $fax_tx_enabled === 'yes' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.tx_enabled_yes'); ?></option>
                        <option value="no" <?php echo $fax_tx_enabled === 'no' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.tx_enabled_no'); ?></option>
                    </select>
                </div>
            </div>

            <div class="u-d-grid u-gtc-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_retention'); ?></label>
                    <select name="fax_retention_days" class="form-control">
                        <option value="30" <?php echo $fax_retention === '30' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.retention_30'); ?></option>
                        <option value="60" <?php echo $fax_retention === '60' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.retention_60'); ?></option>
                        <option value="90" <?php echo $fax_retention === '90' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.retention_90'); ?></option>
                        <option value="365" <?php echo $fax_retention === '365' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.retention_365'); ?></option>
                        <option value="0" <?php echo $fax_retention === '0' ? 'selected' : ''; ?>><?php echo t('fax_mail_settings.retention_unlimited'); ?></option>
                    </select>
                </div>
            </div>

            <?php if ($canEditFull): ?>
                <div class="form-actions"><button type="submit" class="btn btn-primary" data-tip="<?php echo h(t('fax_mail_settings.save_tooltip')); ?>" aria-label="<?php echo h(t('fax_mail_settings.save_tooltip')); ?>">
                    <i class="fas fa-save" aria-hidden="true"></i> <?php echo t('common.save'); ?>
                </button></div>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- TAB 4: Device & transmission -->
<div data-tab-pane="device"<?php echo $active_tab === 'device' ? '' : ' hidden'; ?>>
    <div class="card">
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
            <input type="hidden" name="save_fax_email_settings" value="1">
            <input type="hidden" name="_section" value="device">
            <input type="hidden" name="_tab" value="device">

            <div class="u-grid-2">
                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_header_info'); ?> <?php echo uiHint(t('fax_mail_settings.header_info_help')); ?></label>
                    <input type="text" name="fax_header_info" class="form-control" value="<?php echo h($fax_header_info); ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_station_id'); ?> <?php echo uiHint(t('fax_mail_settings.station_id_help')); ?></label>
                    <input type="text" name="fax_local_station_id" class="form-control" value="<?php echo h($fax_station_id); ?>" required maxlength="20">
                </div>
            </div>

            <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_max_retries'); ?></label>
                    <input type="number" name="fax_max_retries" class="form-control" value="<?php echo h($fax_max_retries); ?>" min="1" max="10" required>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_retry_time'); ?> <?php echo uiHint(t('fax_mail_settings.retry_time_help')); ?></label>
                    <input type="number" name="fax_retry_time" class="form-control" value="<?php echo h($fax_retry_time); ?>" min="10" max="300" required>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_mail_settings.field_wait_time'); ?> <?php echo uiHint(t('fax_mail_settings.wait_time_help')); ?></label>
                    <input type="number" name="fax_wait_time" class="form-control" value="<?php echo h($fax_wait_time); ?>" min="5" max="120" required>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('fax_mail_settings.field_send_limit'); ?> <?php echo uiHint(t('fax_mail_settings.send_limit_help')); ?></label>
                <input type="number" name="fax_send_limit_per_hour" class="form-control" value="<?php echo h($fax_send_limit_per_hour); ?>" min="0" max="10000" required>
            </div>

            <?php if ($canEditFull): ?>
                <div class="form-actions"><button type="submit" class="btn btn-primary" data-tip="<?php echo h(t('fax_mail_settings.save_tooltip')); ?>" aria-label="<?php echo h(t('fax_mail_settings.save_tooltip')); ?>">
                    <i class="fas fa-save" aria-hidden="true"></i> <?php echo t('common.save'); ?>
                </button></div>
            <?php endif; ?>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const bar = document.querySelector('.page-header-card .ui-tabs');
    if (!bar) return;
    bar.addEventListener('tabchange', function (ev) {
        const tab = ev.detail || 'units';
        try {
            const url = new URL(window.location.href);
            url.pathname = '/fax-mail-settings';
            if (tab === 'units') url.searchParams.delete('tab');
            else url.searchParams.set('tab', tab);
            window.history.replaceState({}, '', url.pathname + url.search);
        } catch (_) {}
    });
})();
</script>
