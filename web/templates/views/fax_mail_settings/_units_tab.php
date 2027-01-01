<?php
/**
 * Fax Units tab pane inside templates/views/fax_mail_settings/index.php.
 *
 * @var list<array<string, mixed>> $accounts
 * @var list<array<string, mixed>> $permissionGroups
 * @var list<array<string, mixed>> $faxRoles
 * @var list<array<string, mixed>> $linkableUsers
 * @var list<array<string, mixed>> $sharedCoverTemplates
 */
$sharedTplById = [];
foreach ($sharedCoverTemplates as $st) {
    $sharedTplById[(int) $st['id']] = (string) $st['name'];
}
$canEditUnits = $canEditUnits ?? (hasNonReadOnlyModulePermission('fax_settings', 'edit') || hasNonReadOnlyModulePermission('fax_mail_settings', 'edit'));
$canDeleteUnits = $canDeleteUnits ?? (hasNonReadOnlyModulePermission('fax_settings', 'delete') || hasNonReadOnlyModulePermission('fax_mail_settings', 'delete'));
?>
<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-building"></i> <?php echo h(t('fax_settings.title')); ?></div>
        <div class="page-actions">
            <?php if ($canEditUnits): ?>
                <button type="button" class="btn btn-icon btn-primary btn-sm" onclick="openCreateFaxDidModal()" data-tip="<?php echo h(t('fax_settings.new_tooltip')); ?>" aria-label="<?php echo h(t('fax_settings.new_tooltip')); ?>">
                    <i class="fas fa-plus" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php echo uiTableOpen([
        t('fax_settings.col_dept'),
        t('fax_settings.col_numbers'),
        ['label' => t('fax_settings.col_cover'), 'class' => 'col-hide-mobile'],
        ['label' => t('fax_settings.col_login'), 'class' => 'col-hide-mobile'],
        t('fax_settings.col_email'),
        ['label' => t('common.actions'), 'class' => 'text-right'],
    ]); ?>
        <?php if (empty($accounts)): ?>
            <?php echo uiTableEmptyRow(6, t('fax_settings.empty'), 'fa-building'); ?>
        <?php else: ?>
            <?php foreach ($accounts as $m):
                $cMode = (string) ($m['fax_cover_mode'] ?? 'inherit');
                $cTplId = (int) ($m['fax_cover_template_id'] ?? 0);
            ?>
                <tr>
                    <td class="u-strong"><i class="fas fa-building u-primary u-mr-6"></i> <?php echo h($m['department_name']); ?></td>
                    <td><?php foreach ($m['numbers'] as $number): ?><span class="badge badge-info"<?php echo in_array($number, $m['shared'], true) ? ' data-tip="' . h(t('fax_settings.shared')) . '"' : ''; ?>><?php echo in_array($number, $m['shared'], true) ? '<i class="fas fa-users"></i> ' : ''; ?><?php echo h($number); ?></span> <?php endforeach; ?></td>
                    <td class="col-hide-mobile">
                        <?php if ($cTplId > 0 && isset($sharedTplById[$cTplId])): ?>
                            <span class="badge badge-info"><i class="fas fa-file-alt"></i> <?php echo h($sharedTplById[$cTplId]); ?></span>
                        <?php elseif ($cMode === 'off'): ?>
                            <span class="badge badge-secondary"><?php echo h(t('fax_settings.cover_off_short')); ?></span>
                        <?php elseif ($cMode === 'required'): ?>
                            <span class="badge badge-success"><?php echo h(t('fax_cover.mode_required')); ?></span>
                        <?php elseif ($cMode === 'optional'): ?>
                            <span class="badge badge-info"><?php echo h(t('fax_cover.mode_optional')); ?></span>
                        <?php else: ?>
                            <span class="u-muted u-fs-12"><?php echo h(t('fax_settings.cover_inherit')); ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="col-hide-mobile"><?php if ($m['linked'] !== []): ?><span class="text-muted u-fs-11" data-tip="<?php echo h(t('fax_settings.field_linked')); ?>"><i class="fas fa-users"></i> <?php echo count($m['linked']); ?></span> <?php endif; ?><?php echo $m['username'] !== '' ? h($m['username']) . ($m['has_password'] ? '' : ' <span class="text-muted u-fs-11">' . t('fax_settings.no_password') . '</span>') : '-'; ?></td>
                    <td><?php echo h($m['notification_email'] ?: '-'); ?></td>
                    <td class="text-right">
                        <div class="table-actions-cell">
                            <?php echo uiStatusToggleForm($m['id'], $m['is_active'] ?? 1, 'did_id', 'toggle_status', '1', $canEditUnits); ?>
                            <button type="button" class="btn btn-secondary btn-sm" onclick='openEditFaxDidModal(<?php echo jsArg($m); ?>)' data-tip="<?php echo h($canEditUnits ? t('common.edit') : t('common.view')); ?>" aria-label="<?php echo h($canEditUnits ? t('common.edit') : t('common.view')); ?>"><i class="fas <?php echo $canEditUnits ? 'fa-edit' : 'fa-eye'; ?>" aria-hidden="true"></i></button>
                            <?php if ($canDeleteUnits): ?>
                                <?php echo uiDeleteForm($m['id'], 'did_id', 'delete_did', sprintf(t('fax_settings.delete_confirm_account'), $m['department_name']), null, 'fa-trash-alt', ['_tab' => 'units'], '', true); ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</div>

<!-- Department Create / Edit Modal -->
<div class="modal-overlay" id="didModal">
    <div class="modal-card u-maxw-500">
        <div class="modal-header">
            <h3 class="u-title" id="didModalTitle"><i class="fas fa-fax u-primary"></i> <?php echo t('fax_settings.modal_new_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeFaxDidModal()" data-tip="<?php echo h(t('common.close')); ?>" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_did" value="1">
                <input type="hidden" name="_tab" value="units">
                <input type="hidden" name="did_id" id="modal_did_id" value="0">

                <div class="form-group">
                    <label class="form-label" for="modal_department_name"><?php echo t('fax_settings.field_dept'); ?></label>
                    <input type="text" name="department_name" id="modal_department_name" class="form-control" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_did_extension"><?php echo t('fax_settings.field_numbers'); ?> <?php echo uiHint(t('fax_settings.field_numbers_help')); ?></label>
                    <input type="text" name="did_extension" id="modal_did_extension" class="form-control" required placeholder="9391, 9392">
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_notification_email"><?php echo t('fax_settings.field_email'); ?></label>
                    <input type="email" name="notification_email" id="modal_notification_email" class="form-control">
                </div>
                <div class="form-group">
                    <label class="form-label" for="modal_fax_cover_choice"><?php echo h(t('fax_settings.field_cover')); ?> <?php echo uiHint(t('fax_settings.field_cover_help')); ?></label>
                    <select name="fax_cover_choice" id="modal_fax_cover_choice" class="form-control">
                        <option value="inherit"><?php echo h(t('fax_settings.cover_inherit')); ?></option>
                        <option value="off"><?php echo h(t('fax_settings.cover_off')); ?></option>
                        <option value="optional"><?php echo h(t('fax_settings.cover_optional')); ?></option>
                        <option value="required"><?php echo h(t('fax_settings.cover_required')); ?></option>
                        <?php if (!empty($sharedCoverTemplates)): ?>
                            <optgroup label="<?php echo h(t('fax_cover.shared_templates')); ?>">
                                <?php foreach ($sharedCoverTemplates as $st): ?>
                                    <option value="tpl:<?php echo (int) $st['id']; ?>"><?php echo h((string) $st['name']); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('fax_settings.field_linked'); ?> <?php echo uiHint(t('fax_settings.field_linked_help')); ?></label>
                    <?php
                    $faxUserItems = [];
                    foreach ($linkableUsers as $lu) {
                        $full = trim((string) ($lu['full_name'] ?? ''));
                        $uname = trim((string) ($lu['username'] ?? ''));
                        $faxUserItems[] = [
                            'value' => (string) ((int) $lu['id']),
                            'label' => $full !== '' ? $full : $uname,
                            'sub' => $uname,
                        ];
                    }
                    echo uiCheckPicker([
                        'name' => 'linked_users[]',
                        'id' => 'modal_linked_users',
                        'items' => $faxUserItems,
                        'max_height' => 180,
                    ]);
                    ?>
                    <label class="u-check-label u-mt-8" style="display: block;"><input type="checkbox" name="linked_mail" id="modal_linked_mail" value="1" checked class="u-accent"> <?php echo t('fax_settings.field_linked_mail'); ?></label>
                </div>
                <label class="u-check-label u-mb-12" id="modal_create_login_group" style="display: block;"><input type="checkbox" name="create_login" id="modal_create_login" value="1" class="u-accent" onchange="faxLoginChanged()"> <?php echo t('fax_settings.field_create_login'); ?></label>
                <div id="fax_login_fields">
                    <div class="u-grid-2">
                        <div class="form-group">
                            <label class="form-label" for="modal_username"><?php echo t('fax_settings.field_username'); ?></label>
                            <input type="text" name="username" id="modal_username" class="form-control" maxlength="64" autocomplete="off" placeholder="fax9391">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="modal_password"><?php echo t('fax_settings.field_password'); ?> <?php echo uiHint(t('fax_settings.field_password_help')); ?></label>
                            <input type="password" name="password" id="modal_password" class="form-control" autocomplete="new-password">
                        </div>
                        <?php
                        $canAssignOutboundGroup = (bool) ($can_assign_outbound_group ?? DialPermissionService::canAssignOutboundGroup());
                        $canAssignFaxRole = (bool) ($can_assign_fax_role ?? FaxSettingsService::canAssignCustomRole());
                        ?>
                        <div class="form-group">
                            <label class="form-label" for="modal_outbound_group">
                                <?php echo t('extensions.field_outbound_group'); ?>
                                <?php if (!$canAssignOutboundGroup): ?>
                                    <?php echo uiHint(t('extensions.outbound_group_locked_hint')); ?>
                                <?php endif; ?>
                            </label>
                            <input type="number" name="outbound_group" id="modal_outbound_group" class="form-control" min="1" max="99" value="1" <?php echo $canAssignOutboundGroup ? '' : 'disabled'; ?>>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="modal_cid_external"><?php echo t('fax_settings.field_cid'); ?></label>
                            <input type="text" name="cid_external" id="modal_cid_external" class="form-control" maxlength="32">
                        </div>
                    </div>
                    <label class="u-check-label u-mb-12" style="display: block;"><input type="checkbox" name="fax_mail" id="modal_fax_mail" value="1" checked class="u-accent"> <?php echo t('fax_settings.field_fax_mail'); ?></label>
                    <div class="form-group">
                        <label class="form-label" for="modal_role">
                            <?php echo t('fax_settings.field_role'); ?>
                            <?php echo uiHint(t($canAssignFaxRole ? 'fax_settings.field_role_help' : 'fax_settings.role_locked_hint')); ?>
                        </label>
                        <select name="role" id="modal_role" class="form-control" <?php echo $canAssignFaxRole ? '' : 'disabled'; ?>>
                            <?php foreach ($faxRoles as $r): ?><option value="<?php echo h((string) $r['role_key']); ?>"><?php echo h((string) $r['role_name']); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <?php
                    $canAssignPermGroup = (bool) ($can_assign_permission_group ?? DialPermissionService::canAssignPermissionGroup());
                    $defaultPermGroupId = (int) ($default_permission_group_id ?? DialPermissionService::defaultGroupId());
                    $faxDefaultPermVal = $defaultPermGroupId > 1 ? $defaultPermGroupId : 0;
                    ?>
                    <div class="form-group">
                        <label class="form-label" for="modal_permission_group_id">
                            <?php echo t('fax_settings.field_permission'); ?>
                            <?php if (!$canAssignPermGroup): ?>
                                <?php echo uiHint(t('extensions.permission_group_locked_hint')); ?>
                            <?php endif; ?>
                        </label>
                        <select name="permission_group_id" id="modal_permission_group_id" class="form-control" data-default-group="<?php echo $faxDefaultPermVal; ?>" <?php echo $canAssignPermGroup ? '' : 'disabled'; ?>>
                            <option value="0"><?php echo t('fax_settings.not_selected'); ?></option>
                            <?php foreach ($permissionGroups as $g): ?><option value="<?php echo (int) $g['id']; ?>"><?php echo h((string) $g['group_name']); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label u-check-label"><input type="checkbox" name="is_active" id="modal_is_active" value="1" checked class="u-accent"> <?php echo t('fax_settings.field_active'); ?></label>
                </div>
                <?php echo uiModalFooter('closeFaxDidModal()', null, '', 'fa-save', null, $canEditUnits); ?>
            </form>
        </div>
    </div>
</div>

<script src="<?php echo asset('/assets/js/fax_settings.js'); ?>"></script>
