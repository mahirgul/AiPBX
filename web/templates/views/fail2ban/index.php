<?php
$f2bTabs = [];
if (empty($jails)) {
    $f2bTabs['jails'] = ['label' => 'Jails', 'icon' => 'fa-gavel'];
} else {
    foreach ($jails as $j) {
        $jKey = 'jail_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $j['name']);
        $f2bTabs[$jKey] = [
            'label' => (string) $j['name'],
            'icon'  => 'fa-gavel',
            'badge' => (string) ((int) $j['currently_banned']),
        ];
    }
}
$f2bTabs['whitelist'] = [
    'label' => t('fail2ban.whitelist_title'),
    'icon'  => 'fa-list-check',
    'badge' => (string) count($ignoreips),
];
$activeAclCount = 0;
foreach ((array) ($acl_blocks ?? []) as $blkRow) {
    if (!empty($blkRow['is_active'])) {
        $activeAclCount++;
    }
}
$f2bTabs['pjsip_acl'] = [
    'label' => t('asterisk_settings.sec_acl_security'),
    'icon'  => 'fa-shield-alt',
    'badge' => (string) $activeAclCount,
];
$activeF2bTab = (string) ($_GET['tab'] ?? array_key_first($f2bTabs));
if (!isset($f2bTabs[$activeF2bTab])) {
    $activeF2bTab = (string) array_key_first($f2bTabs);
}
?>
<div class="card">
    <?php echo uiPageHeaderOpen('fa-user-shield', t('fail2ban.header_title'), 'fail2banHelpBox'); ?>
<?php echo uiBoolBadge(!empty($service_active), t('firewall.service_active'), t('firewall.service_inactive'), 'u-ml-8 u-fs-11', 'danger'); ?>
<?php echo uiPageHeaderActions(); ?>

<?php echo uiPageHeaderClose(); ?>
<?php echo uiTabs($f2bTabs, $activeF2bTab); ?>
    <?php echo uiHelpBoxOpen('fail2banHelpBox', t('fail2ban.help_title')); ?>
        <?php echo t('fail2ban.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

<?php if (empty($jails)): ?>
    <div data-tab-pane="jails"<?php echo $activeF2bTab === 'jails' ? '' : ' hidden'; ?>>
        <div class="u-p-20 u-muted"><?php echo t('fail2ban.no_jails'); ?></div>
    </div>
<?php else: ?>
    <?php foreach ($jails as $j):
        $jKey = 'jail_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $j['name']);
    ?>
        <div data-tab-pane="<?php echo htmlspecialchars($jKey); ?>"<?php echo $activeF2bTab === $jKey ? '' : ' hidden'; ?>>
            <div class="u-d-flex u-ai-center u-gap-8 u-wrap u-mb-12">
                <?php echo uiBoolBadge($j['currently_banned'] === 0, sprintf(t('fail2ban.currently_banned_badge'), $j['currently_banned']), null, 'u-fs-11', 'danger'); ?>
                <span class="badge badge-info u-fs-11"><?php echo sprintf(t('fail2ban.total_banned_badge'), $j['total_banned']); ?></span>
            </div>

            <?php echo uiTableOpen([
                t('fail2ban.col_ip'),
                ['label' => '', 'class' => 'u-text-right'],
            ]); ?>
                <?php if (empty($j['banned_ips'])): ?>
                    <?php echo uiTableEmptyRow(2, t('fail2ban.no_banned_ips'), 'fa-check-circle'); ?>
                <?php else: ?>
                    <?php foreach ($j['banned_ips'] as $ip): ?>
                        <tr>
                            <td class="u-mono"><?php echo htmlspecialchars($ip); ?></td>
                            <td class="u-text-right">
                                <?php if (hasModulePermission('fail2ban', 'edit')): ?>
                                    <form method="POST" action="/fail2ban?tab=<?php echo htmlspecialchars($jKey); ?>" autocomplete="off" class="u-inline" onsubmit="return confirm(<?php echo jsArg(t('fail2ban.unban_confirm')); ?>);">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                        <input type="hidden" name="unban_ip" value="1">
                                        <input type="hidden" name="jail" value="<?php echo htmlspecialchars($j['name']); ?>">
                                        <input type="hidden" name="ip" value="<?php echo htmlspecialchars($ip); ?>">
                                        <button type="submit" class="btn btn-icon btn-warning btn-sm" title="<?php echo t('fail2ban.unban_tooltip'); ?>"><i class="fas fa-unlock"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>

            <?php if (hasModulePermission('fail2ban', 'edit')): ?>
            <form class="u-mt-16 u-pt-16 u-border-top-1-solid-border-color" method="POST" action="/fail2ban?tab=<?php echo htmlspecialchars($jKey); ?>" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="update_jail_config" value="1">
                <input type="hidden" name="jail" value="<?php echo htmlspecialchars($j['name']); ?>">
                <div class="u-d-grid u-gtc-1fr-1fr-1fr-auto u-gap-12 u-ai-flex-end">
                    <div class="form-group u-m-0">
                        <label class="form-label"><?php echo t('fail2ban.field_bantime'); ?></label>
                        <input type="number" name="bantime" class="form-control" value="<?php echo (int) $j['bantime']; ?>" min="60" required>
                    </div>
                    <div class="form-group u-m-0">
                        <label class="form-label"><?php echo t('fail2ban.field_findtime'); ?></label>
                        <input type="number" name="findtime" class="form-control" value="<?php echo (int) $j['findtime']; ?>" min="60" required>
                    </div>
                    <div class="form-group u-m-0">
                        <label class="form-label"><?php echo t('fail2ban.field_maxretry'); ?></label>
                        <input type="number" name="maxretry" class="form-control" value="<?php echo (int) $j['maxretry']; ?>" min="1" required>
                    </div>
                    <button type="submit" class="btn btn-primary u-d-inline-flex u-ai-center u-jc-center u-gap-8" title="<?php echo t('fail2ban.save_config_tooltip'); ?>"><i class="fas fa-save"></i> <span class="d-md-none"><?php echo t('fail2ban.save_config_tooltip'); ?></span></button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

    <div data-tab-pane="whitelist"<?php echo $activeF2bTab === 'whitelist' ? '' : ' hidden'; ?>>
        <?php echo uiTableOpen([]); ?>
            <?php foreach ($ignoreips as $ip): $is_protected = in_array($ip, $protected_ignoreips, true); ?>
                <tr>
                    <td class="u-mono"><?php echo htmlspecialchars($ip); ?></td>
                    <td class="u-text-right">
                        <?php if ($is_protected): ?>
                            <span class="badge badge-warning" title="<?php echo htmlspecialchars(t('fail2ban.protected_tooltip')); ?>"><i class="fas fa-lock"></i></span>
                        <?php elseif (hasModulePermission('fail2ban', 'edit')): ?>
                            <form method="POST" action="/fail2ban?tab=whitelist" autocomplete="off" class="u-inline" onsubmit="return confirm(<?php echo jsArg(t('fail2ban.remove_ignoreip_confirm')); ?>);">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <input type="hidden" name="remove_ignoreip" value="1">
                                <input type="hidden" name="ip" value="<?php echo htmlspecialchars($ip); ?>">
                                <button type="submit" class="btn btn-icon btn-danger btn-sm" title="<?php echo t('fail2ban.remove_ignoreip_tooltip'); ?>"><i class="fas fa-trash-alt"></i></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
        <?php if (hasModulePermission('fail2ban', 'edit')): ?>
        <form method="POST" action="/fail2ban?tab=whitelist" autocomplete="off" class="u-mt-12 u-d-flex u-gap-10 u-ai-flex-end u-maxw-620">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="add_ignoreip" value="1">
            <div class="form-group u-m-0 u-flex-1">
                <label class="form-label"><?php echo t('fail2ban.field_add_ignoreip'); ?></label>
                <input type="text" name="ip" class="form-control" placeholder="192.168.1.0/24">
            </div>
            <button type="submit" class="btn btn-icon btn-primary"><i class="fas fa-plus"></i></button>
        </form>
        <?php endif; ?>
    </div>

    <div data-tab-pane="pjsip_acl"<?php echo $activeF2bTab === 'pjsip_acl' ? '' : ' hidden'; ?>>
        <?php $aclCfg = (array) ($acl_settings ?? []); ?>
        <form method="POST" action="/fail2ban?tab=pjsip_acl" autocomplete="off" class="u-mb-16">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="save_pjsip_acl" value="1">
            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16 u-ai-flex-end">
                <div class="form-group u-mb-0">
                    <label class="form-label"><?php echo t('asterisk_settings.field_failed_reg_acl_enabled'); ?></label>
                    <select name="failed_reg_acl_enabled" class="form-control">
                        <option value="0" <?php echo ($aclCfg['failed_reg_acl_enabled'] ?? '0') !== '1' ? 'selected' : ''; ?>><?php echo t('common.passive'); ?></option>
                        <option value="1" <?php echo ($aclCfg['failed_reg_acl_enabled'] ?? '0') === '1' ? 'selected' : ''; ?>><?php echo t('common.active'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('asterisk_settings.failed_reg_acl_enabled_help'); ?></small>
                </div>
                <div class="form-group u-mb-0">
                    <label class="form-label"><?php echo t('asterisk_settings.field_failed_reg_threshold'); ?></label>
                    <input type="number" name="failed_reg_threshold" class="form-control" value="<?php echo htmlspecialchars($aclCfg['failed_reg_threshold'] ?? '10'); ?>" min="1" max="1000" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.failed_reg_threshold_help'); ?></small>
                </div>
                <div class="form-group u-mb-0">
                    <label class="form-label"><?php echo t('asterisk_settings.field_failed_reg_acl_duration_min'); ?></label>
                    <input type="number" name="failed_reg_acl_duration_min" class="form-control" value="<?php echo htmlspecialchars($aclCfg['failed_reg_acl_duration_min'] ?? '60'); ?>" min="1" max="43200" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.failed_reg_acl_duration_help'); ?></small>
                </div>
                <?php if (hasModulePermission('fail2ban', 'edit')): ?>
                    <div class="form-group u-mb-0">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="fas fa-save"></i> <?php echo t('common.save'); ?>
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        </form>

        <div class="u-p-12 u-bg-bg-card u-bd-1-solid-border-color u-r-8">
            <div class="u-d-flex u-wrap u-gap-8 u-ai-center u-mb-12">
                <strong class="u-fs-12"><i class="fas fa-lock u-success"></i> <?php echo t('asterisk_settings.acl_safelist_label'); ?>:</strong>
                <?php foreach ((array) ($acl_safelist ?? []) as $safeEntry): ?>
                    <span class="badge badge-secondary u-mono u-fs-11"><?php echo htmlspecialchars((string) $safeEntry); ?></span>
                <?php endforeach; ?>
            </div>

            <?php if (hasModulePermission('fail2ban', 'edit')): ?>
                <form method="POST" action="/fail2ban?tab=pjsip_acl" autocomplete="off" class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-8 u-mb-12">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="add_acl_block" value="1">
                    <div class="form-group u-mb-0">
                        <label class="form-label u-fs-12"><?php echo t('asterisk_settings.acl_manual_ip'); ?></label>
                        <input type="text" name="ip_cidr" class="form-control u-mono" placeholder="<?php echo t('asterisk_settings.acl_manual_ip_ph'); ?>" required>
                    </div>
                    <div class="form-group u-mb-0">
                        <label class="form-label u-fs-12"><?php echo t('asterisk_settings.acl_manual_duration'); ?></label>
                        <input type="number" name="duration_min" class="form-control" min="0" max="43200" value="60">
                    </div>
                    <div class="form-group u-mb-0">
                        <label class="form-label u-fs-12"><?php echo t('asterisk_settings.acl_manual_reason'); ?></label>
                        <input type="text" name="reason" class="form-control" maxlength="120" placeholder="<?php echo t('asterisk_settings.acl_manual_reason_ph'); ?>">
                    </div>
                    <div class="form-group u-mb-0 u-d-flex u-ai-flex-end">
                        <button type="submit" class="btn btn-danger btn-sm">
                            <i class="fas fa-ban"></i> <?php echo t('asterisk_settings.acl_btn_block'); ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>

            <?php echo uiTableOpen([
                t('asterisk_settings.acl_col_ip'),
                t('asterisk_settings.acl_col_source'),
                t('asterisk_settings.acl_col_reason'),
                t('asterisk_settings.acl_col_hits'),
                t('asterisk_settings.acl_col_expires'),
                t('common.status'),
                ['label' => t('my_phone.col_actions'), 'class' => 'text-right'],
            ], ['search' => false]); ?>
                <?php if (empty($acl_blocks)): ?>
                    <?php echo uiTableEmptyRow(7, t('asterisk_settings.acl_empty'), 'fa-shield-alt'); ?>
                <?php else: ?>
                    <?php foreach ($acl_blocks as $blk): ?>
                        <?php $blkActive = !empty($blk['is_active']); ?>
                        <tr>
                            <td class="u-mono u-strong"><?php echo htmlspecialchars((string) $blk['ip_cidr']); ?></td>
                            <td>
                                <span class="badge <?php echo ($blk['source'] ?? '') === 'manual' ? 'badge-warning' : 'badge-info'; ?>">
                                    <?php echo htmlspecialchars((string) (($blk['source'] ?? '') === 'manual' ? t('asterisk_settings.acl_source_manual') : t('asterisk_settings.acl_source_auto'))); ?>
                                </span>
                            </td>
                            <td class="u-fs-12"><?php echo htmlspecialchars((string) ($blk['reason'] ?? '')); ?></td>
                            <td><span class="badge badge-secondary"><?php echo (int) ($blk['failed_count'] ?? 0); ?></span></td>
                            <td class="u-fs-12"><?php echo !empty($blk['expires_at']) ? htmlspecialchars((string) $blk['expires_at']) : htmlspecialchars(t('asterisk_settings.acl_permanent')); ?></td>
                            <td>
                                <?php if ($blkActive): ?>
                                    <span class="badge badge-danger"><?php echo t('asterisk_settings.acl_state_blocked'); ?></span>
                                <?php else: ?>
                                    <span class="badge badge-secondary"><?php echo t('asterisk_settings.acl_state_inactive'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <?php if ($blkActive && hasModulePermission('fail2ban', 'edit')): ?>
                                    <button type="button" class="btn btn-secondary btn-sm"
                                            onclick='submitAclUnblock(<?php echo (int) $blk['id']; ?>, <?php echo jsArg((string) $blk['ip_cidr']); ?>)'>
                                        <i class="fas fa-unlock"></i> <?php echo t('asterisk_settings.acl_btn_unblock'); ?>
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
        </div>

        <form id="acl-unblock-form" method="POST" action="/fail2ban?tab=pjsip_acl" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="unblock_acl" value="1">
            <input type="hidden" name="acl_block_id" id="acl_unblock_id" value="0">
        </form>
    </div>
</div>
<script src="<?php echo asset('/assets/js/asterisk_settings.js'); ?>"></script>
