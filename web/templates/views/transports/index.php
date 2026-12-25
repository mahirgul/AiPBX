<?php
?>
<?php if ($restartNeeded): ?>
<div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> <?php echo t('transports.restart_needed'); ?> <a href="/"><?php echo t('transports.restart_link'); ?></a></div>
<?php endif; ?>

<div class="card">
    <?php echo uiPageHeaderOpen('fa-route', t('transports.title'), 'transportsHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>
<button type="button" class="btn btn-primary btn-sm" onclick="transportEditCustom(0)"><i class="fas fa-plus"></i> <?php echo t('transports.add'); ?></button>
<?php echo uiPageHeaderClose(); ?>
<?php echo uiHelpBoxOpen('transportsHelpBox', t('common.module_guide')); ?><?php echo t('transports.intro'); ?><?php echo uiHelpBoxClose(); ?>
    
    <?php echo uiTableOpen([
        t('transports.col_name'),
        t('transports.col_protocol'),
        t('transports.col_address'),
        t('transports.col_port'),
        t('transports.col_state'),
        ['label' => t('common.actions'), 'class' => 'text-right'],
    ]); ?>
        <?php foreach ($builtin as $b): ?>
            <tr>
                <td><?php echo h($b['name']); ?><?php if ($b['editable'] && $defaultPhoneTransport === $b['key']): ?> <span class="badge badge-info u-ml-8"><?php echo t('phones.region_default'); ?></span><?php endif; ?></td>
                <td><?php echo h(strtoupper($b['protocol'])); ?></td>
                <td><?php echo h($b['bind_addr']); ?></td>
                <td><?php echo (int) $b['port']; ?></td>
                <td><?php echo uiBoolBadge($b['enabled'], t('transports.state_on'), t('transports.state_off')); ?></td>
                <td class="text-right">
                    <div class="table-actions-cell">
                        <?php if ($b['editable']): ?>
                            <button type="button" class="btn btn-icon btn-compact-icon btn-xs btn-secondary" onclick="transportEditBuiltin(<?php echo jsArg($b); ?>)" data-tip="<?php echo h(t('common.edit')); ?>" aria-label="<?php echo h(t('common.edit')); ?>"><i class="fas fa-edit" aria-hidden="true"></i></button>
                        <?php else: ?>
                            <span class="ui-status-icon is-muted" data-tip="<?php echo h(t('transports.web_note')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('transports.web_note')); ?>"><i class="fas fa-lock" aria-hidden="true"></i></span>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php foreach ($custom as $c): ?>
            <tr>
                <td><?php echo h($c['name']); ?><?php if ($defaultPhoneTransport === TransportService::CUSTOM_PREFIX . (string) $c['name']): ?> <span class="badge badge-info u-ml-8"><?php echo t('phones.region_default'); ?></span><?php endif; ?><?php if ($c['external_address'] !== ''): ?><div class="u-muted u-fs-11"><?php echo h($c['external_address']); ?></div><?php endif; ?></td>
                <td><?php echo h(strtoupper((string) $c['protocol'])); ?><?php if (($c['protocol'] ?? '') === 'tls' && !empty($c['tls_method'])): $cTlsMethod = ((string) $c['tls_method'] === 'tlsv1_2,tlsv1_3') ? 'default' : (string) $c['tls_method']; ?> <span class="badge badge-info u-ml-8"><?php echo h($cTlsMethod === 'default' ? 'TLSv1.2 + TLSv1.3' : $cTlsMethod); ?></span><?php endif; ?></td>
                <td><?php echo h($c['bind_addr']); ?></td>
                <td><?php echo (int) $c['port']; ?></td>
                <td><?php echo uiBoolBadge(!empty($c['is_active']), t('transports.state_on'), t('transports.state_off')); ?></td>
                <td class="text-right u-nowrap">
                    <div class="table-actions-cell">
                        <button type="button" class="btn btn-icon btn-compact-icon btn-xs btn-secondary" onclick="transportEditCustom(<?php echo (int) $c['id']; ?>)" data-tip="<?php echo h(t('common.edit')); ?>" aria-label="<?php echo h(t('common.edit')); ?>"><i class="fas fa-edit" aria-hidden="true"></i></button>
                        <form method="POST" class="u-inline" onsubmit="return confirm(<?php echo jsArg(t('transports.delete_confirm')); ?>);">
                            <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                            <input type="hidden" name="delete_custom" value="1">
                            <input type="hidden" name="id" value="<?php echo (int) $c['id']; ?>">
                            <button type="submit" class="btn btn-icon btn-compact-icon btn-xs btn-danger" data-tip="<?php echo h(t('common.delete')); ?>" aria-label="<?php echo h(t('common.delete')); ?>"><i class="fas fa-trash-alt" aria-hidden="true"></i></button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
    <ul class="u-muted u-fs-12 u-m-12-20-16-40">
        <li><?php echo t('transports.note_restart'); ?></li>
        <li><?php echo t('transports.note_firewall'); ?></li>
        <li><?php echo t('transports.note_phones'); ?></li>
        <li><?php echo t('transports.web_note'); ?></li>
    </ul>
</div>

<div class="modal-overlay" id="transportBuiltinModal">
    <div class="modal-card u-maxw-520">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-route u-primary"></i> <span id="builtinTitle"></span></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('transportBuiltinModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                <input type="hidden" name="save_builtin" value="1">
                <input type="hidden" name="key" id="builtin_key">
                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.col_address'); ?></label>
                        <input type="text" name="bind_addr" id="builtin_addr" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.col_port'); ?></label>
                        <input type="number" name="port" id="builtin_port" class="form-control" min="1" max="65535" required>
                    </div>
                </div>
                <label class="u-check-label u-mb-12" id="builtin_enabled_label">
                    <input type="checkbox" name="enabled" id="builtin_enabled" value="1" class="u-accent"> <?php echo t('transports.state_on'); ?>
                </label>
                <label class="u-check-label u-mb-12">
                    <input type="checkbox" name="set_default_phone" id="builtin_default_phone" value="1" class="u-accent"> <?php echo t('transports.set_default_phone'); ?>
                </label>
                <?php echo uiModalFooter("UIHelper.closeOverlayModal('transportBuiltinModal')", t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>

<div class="modal-overlay" id="transportCustomModal">
    <div class="modal-card u-maxw-560">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-route u-primary"></i> <?php echo t('transports.add'); ?></h3>
            <button class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('transportCustomModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                <input type="hidden" name="save_custom" value="1">
                <input type="hidden" name="id" id="custom_id" value="0">
                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.col_name'); ?></label>
                        <input type="text" name="name" id="custom_name" class="form-control" maxlength="32" required placeholder="transport-outside">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.col_protocol'); ?></label>
                        <select name="protocol" id="custom_protocol" class="form-control">
                            <?php foreach ($protocols as $p): ?><option value="<?php echo h($p); ?>"><?php echo h(strtoupper($p)); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.col_address'); ?></label>
                        <input type="text" name="bind_addr" id="custom_addr" class="form-control" value="0.0.0.0" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.col_port'); ?></label>
                        <input type="number" name="port" id="custom_port" class="form-control" min="1" max="65535" required>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('transports.field_external'); ?></label>
                    <input type="text" name="external_address" id="custom_external" class="form-control" maxlength="255">
                    <small class="u-hint"><?php echo t('transports.field_external_help'); ?></small>
                </div>
                <div id="custom_verify_group" style="display:none;">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('transports.field_tls_method'); ?></label>
                        <select name="tls_method" id="custom_tls_method" class="form-control">
                            <option value=""><?php echo t('transports.tls_method_inherit'); ?></option>
                            <option value="tlsv1_2">TLSv1.2</option>
                            <option value="default">TLSv1.2 + TLSv1.3</option>
                            <option value="tlsv1_3">TLSv1.3 (PQC-capable)</option>
                        </select>
                        <small class="u-hint"><?php echo t('transports.field_tls_method_help'); ?></small>
                    </div>
                    <div class="form-group">
                        <label class="u-check-label u-mb-12">
                            <input type="checkbox" name="verify_server" id="custom_verify_server" value="1" class="u-accent"> <?php echo t('transports.field_verify_server', 'Verify Server Certificate (TLS)'); ?>
                        </label>
                    </div>
                </div>
                <label class="u-check-label u-mb-12">
                    <input type="checkbox" name="is_active" id="custom_active" value="1" class="u-accent" checked> <?php echo t('transports.state_on'); ?>
                </label>
                <label class="u-check-label u-mb-12">
                    <input type="checkbox" name="set_default_phone" id="custom_default_phone" value="1" class="u-accent"> <?php echo t('transports.set_default_phone'); ?>
                </label>
                <?php echo uiModalFooter("UIHelper.closeOverlayModal('transportCustomModal')", t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>
<?php $customForJs = array_map(static function (array $row): array {
    if (($row['tls_method'] ?? '') === 'tlsv1_2,tlsv1_3') {
        $row['tls_method'] = 'default';
    }
    return $row;
}, $custom); ?>
<script>window.TRANSPORTS_CUSTOM = <?php echo json_encode($customForJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>; window.TRANSPORTS_DEFAULT_PHONE = <?php echo json_encode($defaultPhoneTransport, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script src="<?php echo asset('/assets/js/transports.js'); ?>"></script>
