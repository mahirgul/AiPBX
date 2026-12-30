<?php
$group_slugs = RoleRepository::groupSlugs();
?>
<div class="card">
    <?php echo uiPageHeaderOpen('fa-user-shield', t('roles.header_title'), 'roleHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

            <button type="button" class="btn btn-icon btn-primary btn-sm" onclick="openCreateRoleModal()" data-tip="<?php echo h(t('roles.new_tooltip')); ?>" aria-label="<?php echo h(t('roles.new_tooltip')); ?>">
                <i class="fas fa-plus" aria-hidden="true"></i>
            </button>
<?php echo uiPageHeaderClose(); ?>

        <?php echo uiHelpBoxOpen('roleHelpBox', t('roles.help_title')); ?>
        <?php echo t('roles.help_body'); ?><br>
        - <strong><?php echo t('roles.help_system'); ?></strong><br>
        - <strong><?php echo t('roles.help_custom'); ?></strong>
<?php echo uiHelpBoxClose(); ?>

    <?php echo uiTableOpen([
        ['label' => t('roles.col_role_id'), 'class' => 'col-hide-mobile'],
        t('roles.col_role'),
        ['label' => t('roles.col_description'), 'class' => 'col-hide-mobile'],
        t('roles.col_users'),
        ['label' => t('roles.col_type'), 'class' => 'col-hide-mobile'],
        ['label' => t('common.actions'), 'class' => 'text-right'],
    ]); ?>
                <?php if (empty($roles)): ?>
                    <?php echo uiTableEmptyRow(6, t('roles.empty'), 'fa-user-shield'); ?>
                <?php else: ?>
                    <?php foreach ($roles as $r): ?>
                        <tr>
                            <td class="col-hide-mobile"><code><?php echo htmlspecialchars($r['role_key']); ?></code></td>
                            <td>
                                <strong class="u-text-main u-fs-14">
                                    <?php echo htmlspecialchars($r['role_name']); ?>
                                </strong>
                            </td>
                            <td class="col-hide-mobile"><span class="cell-truncate u-maxw-260 u-muted u-fs-13" data-tip="<?php echo h($r['description']); ?>"><?php echo htmlspecialchars($r['description']); ?></span></td>
                            <td>
                                <span class="badge badge-info"><i class="fas fa-users"></i> <?php echo $r['user_count']; ?> <?php echo t('roles.user_count_suffix'); ?></span>
                            </td>
                            <td class="col-hide-mobile">
                                <?php if ($r['is_system']): ?>
                                    <span class="badge badge-success u-nowrap"><i class="fas fa-shield-alt"></i> <?php echo t('roles.system_protected'); ?></span>
                                <?php else: ?>
                                    <span class="badge badge-secondary"><?php echo t('roles.custom_role'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <?php echo uiRowActions($r, 'openEditRoleModal', 'role_id', 'delete_role', sprintf(t('roles.delete_confirm'), $r['role_name']), t('roles.delete'), 'fa-trash-alt', t('roles.edit_permissions'), 'fa-edit', ['role_key' => $r['role_key']], !$r['is_system'], 'btn-secondary'); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>

<!-- Modal: Create / Edit Role Permissions Matrix -->
<div class="modal-overlay" id="roleModal" style="display: none;">
    <div class="modal-card u-maxw-920 u-w-95pc">
        <div class="modal-header">
            <h3 class="u-title" id="roleModalTitle">
                <i class="fas fa-user-shield u-warning"></i> <?php echo t('roles.modal_title'); ?>
            </h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeRoleModal()" aria-label="<?php echo h(t('common.close', 'Close')); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body u-maxh-80vh u-overflow-y-auto">
            <form method="POST" autocomplete="off" id="roleForm">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_role" value="1">
                <input type="hidden" name="perms_matrix_submitted" value="1">
                <input type="hidden" name="role_id" id="modal_role_id" value="">

                <div id="modal_system_role_hint" class="ui-callout-info u-mb-16" style="display: none;">
                    <i class="fas fa-circle-info u-primary"></i>
                    <?php echo t('roles.system_role_hint'); ?>
                </div>

                <div class="u-grid-2 u-mb-20">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('roles.field_role_key'); ?></label>
                        <input type="text" name="role_key" id="modal_role_key" class="form-control" placeholder="supervisor" required>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?php echo t('roles.field_role_name'); ?></label>
                        <input type="text" name="role_name" id="modal_role_name" class="form-control" placeholder="<?php echo t('roles.field_role_name_placeholder'); ?>" required>
                    </div>
                </div>

                <div class="form-group u-mb-24">
                    <label class="form-label"><?php echo t('roles.field_description'); ?></label>
                    <input type="text" name="description" id="modal_description" class="form-control" placeholder="<?php echo t('roles.description_placeholder'); ?>">
                </div>

                <div class="u-d-flex u-jc-space-between u-ai-center u-bg-bg-body u-p-12-16 u-r-12 u-mb-16 u-bd-1-solid-border-color">
                    <h4 class="u-m-0 u-fs-14 u-fw-700 u-text-main">
                        <i class="fas fa-list-check u-primary"></i> <?php echo t('roles.matrix_title'); ?>
                    </h4>
                    <div class="u-flex-gap">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAllPerms(true)">
                            <i class="fas fa-check-double"></i> <?php echo t('roles.select_all'); ?>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAllPerms(false)">
                            <i class="fas fa-ban"></i> <?php echo t('roles.clear_all'); ?>
                        </button>
                    </div>
                </div>

                <!-- Module Permission Table -->
                <?php echo uiTableOpen([
                    t('roles.col_module'),
                    ['label' => t('roles.col_perm_view'), 'class' => 'u-text-center'],
                    ['label' => t('roles.col_perm_access'), 'class' => 'u-text-center'],
                    ['label' => t('roles.col_perm_edit'), 'class' => 'u-text-center'],
                    ['label' => t('roles.col_perm_delete'), 'class' => 'u-text-center'],
                ], ['search' => false, 'class' => 'perm-matrix-table']); ?>
                            <?php 
                            $last_group = null;
                            $group_icons = [
                                'General' => 'fas fa-layer-group',
                                'Outbound Line Management' => 'fas fa-network-wired',
                                'PBX Management' => 'fas fa-server',
                                'Network & Devices' => 'fas fa-ethernet',
                                'Administration' => 'fas fa-cog',
                                'Security' => 'fas fa-shield-alt',
                                'Integrations' => 'fas fa-puzzle-piece',
                                'AI' => 'fas fa-wand-magic-sparkles',
                                'Fax System' => 'fas fa-fax',
                                'Call Center' => 'fas fa-headset',
                                'Troubleshooting' => 'fas fa-stethoscope',
                            ];
                            $group_colors = [
                                'General' => 'var(--primary)',
                                'Outbound Line Management' => 'var(--secondary)',
                                'PBX Management' => '#8b5cf6',
                                'Network & Devices' => 'var(--primary)',
                                'Administration' => 'var(--warning)',
                                'Security' => 'var(--danger)',
                                'Integrations' => 'var(--purple)',
                                'AI' => 'var(--purple)',
                                'Fax System' => 'var(--teal)',
                                'Call Center' => 'var(--success)',
                                'Troubleshooting' => 'var(--warning)',
                            ];

                            foreach ($modules_definition as $m_key => $m_info):
                                $group_name = $m_info['group'];
                                $group_slug = $group_slugs[$group_name] ?? 'general';
                                $is_new_group = ($last_group !== null && $last_group !== $group_name);
                                if ($last_group === null || $is_new_group):
                                    $last_group = $group_name;
                                    $icon = $group_icons[$group_name] ?? 'fas fa-folder';
                                    $color = $group_colors[$group_name] ?? 'var(--primary)';
                            ?>
                                <tr<?php echo $is_new_group ? ' class="roles-group-row-sep"' : ''; ?>>
                                    <td colspan="5" class="roles-group-cell<?php echo $is_new_group ? ' roles-group-cell-top' : ''; ?>">
                                        <div class="u-flex-between">
                                            <span class="u-fs-13 u-fw-700 u-text-main u-d-inline-flex u-ai-center u-gap-8 u-uppercase u-letter-spacing-0-5">
                                                <i class="<?php echo $icon; ?>" style="color: <?php echo $color; ?>; font-size: 13px;"></i>
                                                <span><?php echo htmlspecialchars(t('roles.group_' . $group_slug, $group_name)); ?></span>
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                                <tr>
                                    <td class="u-pl-24">
                                        <strong class="u-text-main"><?php echo htmlspecialchars(t('roles.module_' . $m_key, $m_info['title'])); ?></strong>
                                        <?php if (!empty($m_info['plugin'])): ?>
                                            <?php
                                            require_once dirname(__DIR__, 3) . '/src/core/PluginManager.php';
                                            $isPluginEnabled = PluginManager::isEnabled((string)$m_info['plugin']);
                                            ?>
                                            <span class="badge <?php echo $isPluginEnabled ? 'badge-info' : 'badge-secondary'; ?> u-fs-11 u-ml-4" data-tip="Plugin: <?php echo h((string)$m_info['plugin']); ?>">
                                                <i class="fas fa-plug"></i> <?php echo htmlspecialchars((string)$m_info['plugin']); ?>
                                            </span>
                                        <?php endif; ?>
                                        <div class="u-fs-11 u-muted u-mono"><?php echo $m_key; ?></div>
                                    </td>
                                    <?php if (!empty($m_info['admin_only'])): ?>
                                        <td colspan="4" class="u-text-center u-muted u-fs-12" data-tip="<?php echo h(t('roles.admin_only_hint')); ?>">
                                            <i class="fas fa-lock"></i> <?php echo t('roles.admin_only'); ?>
                                        </td>
                                    <?php else: foreach (RoleRepository::ALL_ACTIONS as $action): ?>
                                        <td class="u-text-center">
                                            <?php if (in_array($action, $m_info['actions'], true)): ?>
                                                <input type="checkbox" name="perms[<?php echo $m_key; ?>][<?php echo $action; ?>]" value="1" class="perm-cb perm-<?php echo $action; ?>" id="p_<?php echo $m_key; ?>_<?php echo $action; ?>" data-module="<?php echo htmlspecialchars($m_key); ?>" data-action="<?php echo htmlspecialchars($action); ?>">
                                            <?php else: ?>
                                                <span class="u-muted" data-tip="<?php echo h(t('roles.action_not_used')); ?>">—</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php echo uiTableClose(); ?>

                <?php echo uiModalFooter('closeRoleModal()', t('roles.save_permissions')); ?>
            </form>
        </div>
    </div>
</div>

<script>
    window.ALL_PERMISSIONS = <?php echo jsValue($all_permissions); ?>;
    // Modules whose edit/delete only admin may have (RoleRepository::modulesDefinition()).
    window.ADMIN_ONLY_EDIT_MODULES = <?php echo jsValue(array_keys(array_filter($modules_definition, fn($m) => !empty($m['admin_only_edit'])))); ?>;
</script>
<script src="<?php echo asset('/assets/js/roles.js'); ?>"></script>
