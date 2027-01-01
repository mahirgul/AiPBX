<?php
$regionTabs = [
    'regions'  => ['label' => t('phones.region_title'), 'icon' => 'fa-map-marker-alt', 'badge' => (string) count($regions)],
    'defaults' => ['label' => t('phones.region_defaults_title'), 'icon' => 'fa-phone'],
];
$activeRegionTab = (string) ($_GET['tab'] ?? 'regions');
if (!isset($regionTabs[$activeRegionTab])) {
    $activeRegionTab = 'regions';
}
?>

<div class="card">
    <?php echo uiPageHeaderOpen('fa-map-marker-alt', t('phones.region_title'), 'regionsHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>
<a href="/phones" class="btn btn-secondary btn-sm" title="<?php echo t('phones.title'); ?>"><i class="fas fa-phone"></i> <?php echo t('phones.title'); ?></a>
            <button type="button" class="btn btn-primary btn-sm" onclick="phonesEditRegion(0)"><i class="fas fa-plus"></i> <?php echo t('phones.region_add'); ?></button>
<?php echo uiPageHeaderClose(); ?>
<?php echo uiTabs($regionTabs, $activeRegionTab); ?>
<?php echo uiHelpBoxOpen('regionsHelpBox', t('common.module_guide')); ?><?php echo t('phones.region_help'); ?><?php echo uiHelpBoxClose(); ?>

    <div data-tab-pane="regions"<?php echo $activeRegionTab === 'regions' ? '' : ' hidden'; ?>>
    <?php echo uiTableOpen([
        t('phones.region_name'),
        t('phones.region_sip_server'),
        t('phones.region_transport'),
        t('phones.region_col_phones'),
        '',
    ]); ?>
        <?php foreach ($regions as $r): ?>
            <tr>
                <td><?php echo h($r['name']); ?><?php if (!empty($r['is_default'])): ?> <span class="badge badge-secondary"><?php echo t('phones.region_default'); ?></span><?php endif; ?></td>
                <td><?php echo $r['sip_server'] !== '' ? h($r['sip_server']) : '<span class="u-muted">' . t('phones.region_general') . '</span>'; ?></td>
                <td>
                    <?php if ($r['transport'] !== ''): ?>
                        <?php
                        $rTrLabel = TransportService::formatSipChoice((string) $r['transport']);
                        $rPort = trim((string) ($r['sip_port'] ?? ''));
                        if ($rPort !== '' && !str_contains($rTrLabel, ':' . $rPort . ')')) {
                            $rTrLabel .= ' → :' . $rPort;
                        }
                        echo h($rTrLabel);
                        ?>
                    <?php else: ?>
                        <span class="u-muted"><?php echo h(t('phones.region_general') . ' (' . $defaultTransportLabel . ')'); ?></span>
                    <?php endif; ?>
                </td>
                <td><?php echo (int) ($phoneCounts[(int) $r['id']] ?? 0); ?></td>
                <td class="text-right u-nowrap">
                    <button type="button" class="btn btn-icon btn-xs btn-secondary" onclick="phonesEditRegion(<?php echo (int) $r['id']; ?>)"><i class="fas fa-edit"></i></button>
                    <?php if (empty($r['is_default'])): ?>
                    <form method="POST" class="u-inline" onsubmit="return confirm(<?php echo h(json_encode(t('phones.region_delete_confirm'))); ?>);">
                        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                        <input type="hidden" name="delete_region" value="1">
                        <input type="hidden" name="region_id" value="<?php echo (int) $r['id']; ?>">
                        <button type="submit" class="btn btn-icon btn-xs btn-danger"><i class="fas fa-trash"></i></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    </div>

<datalist id="regionLocalIps">
    <?php foreach ($localIps as $ip): ?><option value="<?php echo h($ip); ?>"><?php endforeach; ?>
</datalist>

<div data-tab-pane="defaults"<?php echo $activeRegionTab === 'defaults' ? '' : ' hidden'; ?>>
    <div class="u-muted u-fs-12 u-mb-12"><?php echo t('phones.region_defaults_help'); ?> <?php echo t('phones.addresses_help'); ?></div>
    <form method="POST" action="/phone-regions?tab=defaults" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
        <input type="hidden" name="save_phones" value="1">
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.sip_server'); ?></label>
                <input type="text" name="provision_sip_server" class="form-control" maxlength="255" list="regionLocalIps" value="<?php echo h($settings['provision_sip_server']); ?>" placeholder="<?php echo h(PhoneProvisionService::sipServer() === $settings['provision_sip_server'] ? '' : PhoneProvisionService::sipServer()); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.sip_proxy'); ?></label>
                <input type="text" name="provision_sip_proxy" class="form-control" maxlength="255" value="<?php echo h($settings['provision_sip_proxy']); ?>" placeholder="<?php echo h(t('phones.sip_proxy_none')); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.transport'); ?></label>
                <select name="provision_transport" class="form-control">
                    <?php foreach ($sipTransports as $tr): ?>
                        <option value="<?php echo h($tr['value']); ?>" <?php echo $settings['provision_transport'] === $tr['value'] ? 'selected' : ''; ?>><?php echo h($tr['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.base_url'); ?></label>
                <input type="text" name="provision_base_url" class="form-control" maxlength="300" value="<?php echo h($settings['provision_base_url']); ?>" placeholder="<?php echo h(ForgotPasswordService::portalUrl()); ?>">
                <div class="text-muted u-fs-11"><?php echo t('phones.provision_base_url_https_help'); ?></div>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.syslog'); ?></label>
                <input type="text" name="provision_syslog" class="form-control" maxlength="15" list="regionLocalIps" value="<?php echo h($settings['provision_syslog']); ?>" placeholder="<?php echo h(t('phones.sip_proxy_none')); ?>">
                <div class="text-muted u-fs-11"><?php echo t('phones.syslog_help'); ?></div>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.ntp'); ?></label>
                <input type="text" name="provision_ntp" class="form-control" value="<?php echo h($settings['provision_ntp']); ?>" required>
                <div class="text-muted u-fs-11"><?php echo t('phones.ntp_help'); ?></div>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('phones.allowed_networks'); ?></label>
                <textarea name="provision_allowed_networks" class="form-control" rows="3" placeholder="192.168.1.0/24&#10;10.0.0.0/8"><?php echo h($settings['provision_allowed_networks']); ?></textarea>
                <div class="text-muted u-fs-11"><?php echo t('phones.provision_networks_required'); ?></div>
            </div>
            <div class="form-group">
                <input type="hidden" name="provision_allow_http" value="0">
                <label class="form-label">
                    <input type="checkbox" name="provision_allow_http" value="1" <?php echo $settings['provision_allow_http'] === '1' ? 'checked' : ''; ?>>
                    <?php echo t('phones.allow_legacy_http'); ?>
                </label>
                <div class="text-muted u-fs-11"><?php echo t('phones.allow_legacy_http_help'); ?></div>
            </div>
            <div class="form-group">
                <input type="hidden" name="provision_require_token" value="0">
                <label class="form-label">
                    <input type="checkbox" name="provision_require_token" value="1" <?php echo ($settings['provision_require_token'] ?? '0') === '1' ? 'checked' : ''; ?>>
                    <?php echo t('phones.require_token'); ?>
                </label>
                <div class="text-muted u-fs-11"><?php echo t('phones.require_token_help'); ?></div>
            </div>
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button></div>
    </form>
</div>
</div>

<div class="modal-overlay" id="phoneRegionModal">
    <div class="modal-card u-maxw-720">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-map-marker-alt u-primary"></i> <?php echo t('phones.region_title'); ?></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('phoneRegionModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off" id="phoneRegionForm">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="save_region" value="1">
                <input type="hidden" name="region_id" id="region_id" value="0">
                <div class="form-group">
                    <label class="form-label"><?php echo t('phones.region_name'); ?></label>
                    <input type="text" name="name" id="region_name" class="form-control" maxlength="50" required>
                </div>
                <div class="u-grid-2">
                    <?php foreach (['sip_server' => ['phones.region_sip_server', 'provision_sip_server'], 'sip_proxy' => ['phones.region_sip_proxy', 'provision_sip_proxy'], 'base_url' => ['phones.region_base_url', 'provision_base_url'], 'ntp' => ['phones.region_ntp', 'provision_ntp'], 'syslog' => ['phones.region_syslog', 'provision_syslog']] as $field => [$label, $key]): ?>
                    <div class="form-group">
                        <label class="form-label"><?php echo t($label); ?></label>
                        <input type="text" name="<?php echo $field; ?>" id="region_<?php echo $field; ?>" class="form-control" maxlength="255" placeholder="<?php echo htmlspecialchars((string) ($settings[$key] !== '' ? $settings[$key] : t('phones.region_general'))); ?>">
                    </div>
                    <?php endforeach; ?>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('phones.region_transport'); ?></label>
                        <select name="transport" id="region_transport" class="form-control">
                            <option value=""><?php echo h(t('phones.region_general') . ' (' . $defaultTransportLabel . ')'); ?></option>
                            <?php foreach ($sipTransports as $tr): ?>
                                <option value="<?php echo h($tr['value']); ?>"><?php echo h($tr['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('phones.region_sip_port'); ?></label>
                        <input type="number" name="sip_port" id="region_sip_port" class="form-control" min="1" max="65535" placeholder="<?php echo t('phones.region_general'); ?>">
                        <small class="u-hint"><?php echo t('phones.region_sip_port_help'); ?></small>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('phones.region_srtp'); ?></label>
                        <select name="srtp" id="region_srtp" class="form-control">
                            <option value=""><?php echo t('phones.region_general'); ?></option>
                            <option value="0"><?php echo t('phones.region_srtp_off'); ?></option>
                            <option value="1"><?php echo t('phones.region_srtp_optional'); ?></option>
                            <option value="2"><?php echo t('phones.region_srtp_required'); ?></option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('phones.region_timezone'); ?></label>
                        <input type="text" name="timezone" id="region_timezone" class="form-control" list="regionTimezones" placeholder="<?php echo htmlspecialchars((string) $settings['provision_timezone']); ?>">
                        <datalist id="regionTimezones"><?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option value="<?php echo htmlspecialchars($tz); ?>"></option><?php endforeach; ?></datalist>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('phones.region_language'); ?></label>
                        <select name="language" id="region_language" class="form-control">
                            <option value=""><?php echo t('phones.region_general'); ?></option>
                            <?php foreach (UI_LANGUAGES as $code => $label): ?><option value="<?php echo htmlspecialchars((string) $code); ?>"><?php echo htmlspecialchars((string) (is_array($label) ? ($label['name'] ?? $code) : $label)); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="u-fs-12"><input type="checkbox" name="sip443" id="region_sip443" value="1"> <?php echo t('phones.region_sip443'); ?></label>
                    <small class="u-hint"><?php echo t('phones.region_sip443_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('phones.region_sip443_sources'); ?></label>
                    <input type="text" name="sip443_sources" id="region_sip443_sources" class="form-control" maxlength="1000" placeholder="203.0.113.7, 198.51.100.0/24" data-portal="<?php echo h(strtolower(CertificateService::domain())); ?>">
                    <small class="u-hint"><?php echo t('phones.region_sip443_sources_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('phones.region_codecs'); ?> <?php echo uiHint(t('phones.codecs_order_hint')); ?></label>
                    <div class="u-flex-gap">
                        <?php foreach ($codecs as $idx => $codec): ?><label class="u-fs-12"><input type="checkbox" name="codecs[]" class="region-codec" value="<?php echo htmlspecialchars((string) $codec); ?>"> <span class="codec-priority-badge">#<?php echo $idx + 1; ?></span> <?php echo htmlspecialchars(strtoupper((string) $codec)); ?></label><?php endforeach; ?>
                    </div>
                    <small class="u-hint"><?php echo t('phones.region_codecs_help'); ?></small>
                </div>
                <small class="u-hint"><?php echo t('phones.region_none_help'); ?></small>
                <?php echo uiModalFooter("UIHelper.closeOverlayModal('phoneRegionModal')", t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>
<script>window.PHONE_REGIONS = <?php echo json_encode($regions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script src="<?php echo asset('/assets/js/phone_regions.js'); ?>"></script>
