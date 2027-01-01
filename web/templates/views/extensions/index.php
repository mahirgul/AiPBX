<?php if (!empty($import_preview)): ?>
<div class="card u-mb-16 u-bd-1-solid-primary">
    <?php echo uiPageHeaderOpen('fa-file-csv', t('extensions.import_preview_title')); ?>
— <?php echo htmlspecialchars((string) $import_preview['file_name']); ?>
<?php echo uiPageHeaderActions(); ?>
<?php echo uiPageHeaderClose(); ?>
    <div class="u-p-0-16-16-16">
        <?php
        $total = count($import_preview['items']);
        $bad = $total - (int) $import_preview['valid_count'];
        ?>
        <div class="u-fs-13 u-m-0-0-12-0">
            <?php echo sprintf(t('extensions.import_preview_summary'), $total, (int) $import_preview['valid_count'], $bad); ?>
        </div>
        <?php echo uiTableOpen([
            t('extensions.col_extension'),
            t('extensions.col_fullname'),
            t('extensions.col_type'),
            t('extensions.import_col_mode'),
            t('system_users.import_col_status'),
        ], ['frame' => 'u-maxh-420 u-of-auto']); ?>
            <?php foreach ($import_preview['items'] as $line => $item): $r = $item['row']; ?>
                <tr style="<?php echo $item['errors'] ? 'background: rgba(239,68,68,0.08);' : ''; ?>">
                    <td><code><?php echo htmlspecialchars((string) $r['extension']); ?></code></td>
                    <td><?php echo htmlspecialchars((string) $r['full_name']); ?></td>
                    <td><span class="badge badge-secondary"><?php echo strtoupper(htmlspecialchars((string) $r['extension_type'])); ?></span></td>
                    <td>
                        <span class="badge <?php echo $item['mode'] === 'update' ? 'badge-info' : 'badge-primary'; ?>">
                            <?php echo htmlspecialchars(t($item['mode'] === 'update' ? 'extensions.import_mode_update' : 'extensions.import_mode_create')); ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($item['errors']): ?>
                            <span class="u-danger u-fs-12"><i class="fas fa-times-circle" aria-hidden="true"></i> <?php echo htmlspecialchars(implode('; ', $item['errors'])); ?></span>
                        <?php else: ?>
                            <span class="u-success u-fs-12"><i class="fas fa-check-circle" aria-hidden="true"></i> <?php echo t('system_users.import_row_ok'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
        <div class="u-d-flex u-gap-8 u-jc-flex-end u-mt-14">
            <a href="/extensions" data-spa-reload="true" class="btn btn-secondary btn-sm"><i class="fas fa-times" aria-hidden="true"></i> <?php echo t('common.cancel'); ?></a>
            <?php if ((int) $import_preview['valid_count'] > 0): ?>
            <form method="POST" class="u-m-0" onsubmit="this.querySelector('button').disabled = true;">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="csv_import" value="1">
                <input type="hidden" name="import_key" value="<?php echo htmlspecialchars((string) $import_preview['key']); ?>">
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-file-import" aria-hidden="true"></i> <?php echo t('extensions.import_apply'); ?></button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
<?php if (!empty($import_result)): ?>
<div class="card u-mb-16 u-bd-1-solid-success">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-check-circle u-success" aria-hidden="true"></i> <?php echo t('extensions.import_result_title'); ?></div>
    </div>
    <div class="u-p-0-16-16-16 u-fs-13">
        <div class="u-m-0-0-12-0">
            <?php echo sprintf(t('extensions.import_result_summary'), (int) $import_result['created'], (int) $import_result['updated'], count($import_result['failed'])); ?>
        </div>
        <?php if (!empty($import_result['failed'])): ?>
            <div class="u-danger u-mb-12">
                <?php foreach ($import_result['failed'] as $line => $f): ?>
                    <div><i class="fas fa-times-circle" aria-hidden="true"></i> #<?php echo (int) $line; ?> <?php echo htmlspecialchars((string) $f['extension']); ?>: <?php echo htmlspecialchars((string) $f['error']); ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($import_result['generated'])): ?>
            <div class="u-bd-2-solid-warning u-r-12 u-p-12-16">
                <div class="u-fw-700 u-mb-4"><i class="fas fa-key u-warning" aria-hidden="true"></i> <?php echo t('extensions.import_generated_title'); ?></div>
                <?php echo uiTableOpen([
                    t('extensions.col_extension'),
                    t('extensions.col_fullname'),
                    t('extensions.col_sip_password'),
                ]); ?>
                    <?php
                    $csvOut = "\xEF\xBB\xBFextension;full_name;sip_password\r\n";
                    foreach ($import_result['generated'] as $g):
                        $csvOut .= implode(';', array_map([ExtensionImportExportService::class, 'csvCell'], [$g['extension'], $g['full_name'], $g['sip_password']])) . "\r\n";
                    ?>
                        <tr>
                            <td><code><?php echo htmlspecialchars((string) $g['extension']); ?></code></td>
                            <td><?php echo htmlspecialchars((string) $g['full_name']); ?></td>
                            <td><code class="u-user-select-all"><?php echo htmlspecialchars((string) $g['sip_password']); ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                <?php echo uiTableClose(); ?>
                <a class="btn btn-secondary btn-sm u-mt-8" download="extension_sip_passwords.csv" href="data:text/csv;charset=utf-8;base64,<?php echo base64_encode($csvOut); ?>">
                    <i class="fas fa-download" aria-hidden="true"></i> <?php echo t('common.download'); ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<div class="card">
    <?php echo uiPageHeaderOpen('fa-phone-alt', t('extensions.title'), 'extHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

            <?php if (hasModulePermission('extensions', 'view')): ?>
                <a href="/extensions?download=extensions_export" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('extensions.export_csv_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.export_csv_tooltip'), ENT_QUOTES); ?>">
                    <i class="fas fa-file-export" aria-hidden="true"></i>
                </a>
            <?php endif; ?>
            <?php if (hasModulePermission('extensions', 'edit')): ?>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="openExtensionImportModal()" data-tip="<?php echo htmlspecialchars(t('extensions.import_csv_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.import_csv_tooltip'), ENT_QUOTES); ?>">
                    <i class="fas fa-file-import" aria-hidden="true"></i>
                </button>
                <form method="POST" autocomplete="off" class="u-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                    <input type="hidden" name="sync_all_extensions" value="1">
                    <button type="submit" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('extensions.sync_all_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.sync_all_tooltip'), ENT_QUOTES); ?>">
                        <i class="fas fa-sync-alt" aria-hidden="true"></i>
                    </button>
                </form>
                <button class="btn btn-primary btn-sm" onclick="openCreateExtensionModal()" data-tip="<?php echo htmlspecialchars(t('extensions.new_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.new_tooltip'), ENT_QUOTES); ?>">
                    <i class="fas fa-plus-circle" aria-hidden="true"></i> <?php echo t('extensions.new_tooltip'); ?>
                </button>
            <?php endif; ?>
<?php echo uiPageHeaderClose(); ?>

        <?php echo uiHelpBoxOpen('extHelpBox', t('extensions.help_title')); ?>
        <?php echo t('extensions.help_body'); ?><br>
        - <strong><?php echo t('extensions.help_wss'); ?></strong><br>
        - <strong><?php echo t('extensions.help_autoconfig'); ?></strong><br>
        - <strong><?php echo t('extensions.help_remove'); ?></strong>
<?php echo uiHelpBoxClose(); ?>

    <?php echo uiTableOpen([
        t('extensions.col_extension'),
        t('extensions.col_fullname'),
        ['label' => t('extensions.col_username'), 'class' => 'col-hide-mobile'],
        ['label' => t('extensions.col_type'), 'class' => 'col-hide-mobile'],
        ['label' => t('extensions.col_sip_password'), 'class' => 'col-hide-mobile'],
        ['label' => t('extensions.col_live_status'), 'class' => 'col-hide-mobile'],
        ['label' => t('extensions.col_perm_role'), 'class' => 'col-hide-mobile'],
        ['label' => t('common.actions'), 'class' => 'text-right'],
    ]); ?>
                <?php if (empty($extensions)): ?>
                    <?php echo uiTableEmptyRow(8, t('extensions.empty'), 'fa-phone-alt'); ?>
                <?php else: ?>
                    <?php foreach ($extensions as $e): ?>
                        <?php
                        // Dual endpoint: every extension has up to three separate PJSIP contacts,
                        // -sip, -webrtc, -mob-webrtc; the most alive state is shown (issue #198).
                        $extStatusMeta = ExtensionRepository::statusMeta(
                            ExtensionRepository::resolveStatus((string) $e['extension'], $pjsip_statuses)
                        );
                        $status_badge = $extStatusMeta['badge'];
                        $status_text = $extStatusMeta['label'];
                        ?>
                        <tr>
                            <td><span class="badge badge-info"><i class="fas fa-phone-alt"></i> <?php echo htmlspecialchars($e['extension']); ?></span></td>
                            <td class="u-strong"><?php echo htmlspecialchars($e['full_name']); ?><?php if (!empty($e['is_device'])): ?> <span class="badge badge-secondary u-fs-10 u-ml-4"><i class="fas fa-phone"></i> <?php echo t('extensions.badge_device'); ?></span><?php endif; ?></td>
                            <td class="col-hide-mobile"><?php echo htmlspecialchars($e['username']); ?></td>
                            <td class="col-hide-mobile">
                                <?php if ($e['extension_type'] === 'fax'): ?>
                                    <span class="badge badge-warning"><i class="fas fa-fax"></i> <?php echo t('extensions.type_fax'); ?></span>
                                <?php else: ?>
                                    <div class="badge-stack">
                                        <span class="badge badge-info"><i class="fas fa-phone-alt"></i> <?php echo t('extensions.type_sip'); ?></span>
                                        <?php if (isset($e['sip_auth_digest']) && (int)$e['sip_auth_digest'] === 0): ?>
                                            <span class="badge badge-warning u-fs-10" title="<?php echo t('extensions.auth_digest_off_tooltip'); ?>"><i class="fas fa-unlock"></i> <?php echo t('extensions.auth_digest_badge_off'); ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-secondary u-fs-10" title="<?php echo t('extensions.auth_digest_on_tooltip'); ?>"><i class="fas fa-lock"></i> <?php echo t('extensions.auth_digest_badge_on'); ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="col-hide-mobile">
                                <?php if ($e['extension_type'] === 'fax'): ?>
                                    <span class="text-muted u-fs-12"><?php echo t('extensions.no_sip_registration'); ?></span>
                                <?php elseif (isset($e['sip_auth_digest']) && (int)$e['sip_auth_digest'] === 0): ?>
                                    <span class="text-muted u-fs-12 u-font-style-italic"><i class="fas fa-unlock"></i> <?php echo t('extensions.no_auth_required'); ?></span>
                                <?php elseif (empty($e['can_manage_row'])): ?>
                                    <span class="text-muted u-fs-12"><i class="fas fa-lock" aria-hidden="true"></i> ••••••</span>
                                <?php else: ?>
                                    <div class="u-d-inline-flex u-ai-center u-gap-6">
                                        <code class="u-letter-spacing-1" data-pw="<?php echo htmlspecialchars((string) ($e['sip_password'] ?? '')); ?>">••••••</code>
                                        <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="toggleRowPassword(this)" title="<?php echo htmlspecialchars(t('extensions.show_hide_password_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.show_hide_password_tooltip'), ENT_QUOTES); ?>">
                                            <i class="fas fa-eye" aria-hidden="true"></i>
                                        </button>
                                        <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="copyRowPassword(this)" title="<?php echo htmlspecialchars(t('extensions.copy_password_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.copy_password_tooltip'), ENT_QUOTES); ?>">
                                            <i class="fas fa-copy" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="col-hide-mobile">
                                <?php if ($e['extension_type'] === 'fax'): ?>
                                    <span class="badge badge-secondary u-opacity-0-6">-</span>
                                <?php else: ?>
                                    <span class="badge <?php echo $status_badge; ?>" data-ext-status="<?php echo htmlspecialchars((string) $e['extension']); ?>"><?php echo htmlspecialchars($status_text); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="col-hide-mobile">
                                <div class="badge-stack">
                                    <span class="badge badge-secondary u-fs-10" title="<?php echo t('extensions.dial_group'); ?>">
                                        <i class="fas fa-shield-alt"></i> <?php echo htmlspecialchars($e['permission_group_name'] ?? t('extensions.no_restriction')); ?>
                                    </span>
                                    <?php if (!empty($e['boss_secretary_role']) && $e['boss_secretary_role'] !== 'none'): ?>
                                        <?php if ($e['boss_secretary_role'] === 'boss'): ?>
                                            <span class="badge badge-warning u-fs-10" title="<?php echo t('extensions.boss_t'); ?>"><i class="fas fa-crown"></i> <?php echo t('extensions.boss'); ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-info u-fs-10" title="<?php echo t('extensions.secretary'); ?>"><i class="fas fa-user-tie"></i> <?php echo t('extensions.secretary'); ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (($e['extension_type'] ?? 'sip') !== 'fax' && (int)($e['voicemail_enabled'] ?? 1) === 1): ?>
                                        <span class="badge badge-primary u-fs-10 u-opacity-0-8" title="<?php echo t('extensions.vm_box'); ?>"><i class="fas fa-voicemail"></i> VM</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-right">
                                <?php
                                    $rowIsProtectedAdmin = !empty($e['is_admin_account']) && empty($caller_is_admin);
                                    $toggleHtml = uiStatusToggleForm($e['id'], $e['is_active'], 'user_id', 'toggle_status', '1', $rowIsProtectedAdmin ? false : null);
                                    if ($rowIsProtectedAdmin) {
                                        echo '<div class="table-actions-cell">' . $toggleHtml . '</div>';
                                    } else {
                                        $extraBtns = $toggleHtml;
                                        if (($e['extension_type'] ?? 'sip') === 'sip' && hasModulePermission('phones', 'view')) {
                                            $extraBtns .= '<a class="btn btn-icon btn-secondary btn-sm" href="/phone-keys?user=' . (int) $e['id'] . '" data-tip="' . htmlspecialchars(t('phones.keys_title'), ENT_QUOTES) . '" aria-label="' . htmlspecialchars(t('phones.keys_title'), ENT_QUOTES) . '"><i class="fas fa-th" aria-hidden="true"></i></a>';
                                        }
                                        $actions = uiRowActions($e, 'openEditExtensionModal', 'user_id', 'remove_extension', sprintf(t('extensions.remove_confirm'), $e['full_name'], $e['extension']), t('extensions.remove_action_title'), 'fa-trash');
                                        $cell = '<div class="table-actions-cell">';
                                        $pos = strpos($actions, $cell);
                                        echo $pos !== false
                                            ? substr_replace($actions, $cell . $extraBtns, $pos, strlen($cell))
                                            : '<div class="table-actions-cell">' . $extraBtns . '</div>';
                                    }
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>

<!-- Create / Edit Extension Modal -->
<div class="modal-overlay" id="extensionModal">
    <div class="modal-card u-maxw-680">
        <div class="modal-header">
            <h3 class="u-title" id="extensionModalTitle"><i class="fas fa-plus-circle u-primary" aria-hidden="true"></i> <?php echo t('extensions.modal_new_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeExtensionModal()" title="<?php echo htmlspecialchars(t('common.close'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.close'), ENT_QUOTES); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_extension" value="1">
                <input type="hidden" name="user_id" id="modal_user_id" value="">

                <!-- Modal Tabs -->
                <div class="modal-tabs">
                    <button type="button" class="modal-tab-btn active ext-tab-btn" data-tab="basic" onclick="switchExtensionTab('basic', this)"><i class="fas fa-user"></i> <?php echo t('extensions.tab_basic'); ?></button>
                    <button type="button" class="modal-tab-btn ext-tab-btn" data-tab="call_routing" onclick="switchExtensionTab('call_routing', this)"><i class="fas fa-phone-volume"></i> <?php echo t('extensions.tab_call_routing'); ?></button>
                    <button type="button" class="modal-tab-btn ext-tab-btn" data-tab="groups" onclick="switchExtensionTab('groups', this)"><i class="fas fa-users-cog"></i> <?php echo t('extensions.tab_groups'); ?></button>
                    <button type="button" class="modal-tab-btn ext-tab-btn" data-tab="voicemail" onclick="switchExtensionTab('voicemail', this)"><i class="fas fa-voicemail"></i> <?php echo t('extensions.tab_voicemail'); ?></button>
                    <button type="button" class="modal-tab-btn ext-tab-btn" data-tab="sip_advanced" onclick="switchExtensionTab('sip_advanced', this)"><i class="fas fa-network-wired"></i> <?php echo t('extensions.tab_sip_advanced'); ?></button>
                </div>

                <!-- TAB 1: Basic -->
                <div id="ext_tab_basic" class="ext-tab-pane">
                    <div class="u-d-grid u-gtc-2fr-1fr u-gap-16">
                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.field_fullname'); ?></label>
                            <input type="text" name="full_name" id="modal_full_name" class="form-control" placeholder="<?php echo t('extensions.field_fullname_placeholder'); ?>" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.field_extension'); ?></label>
                            <input type="text" name="extension" id="modal_extension" class="form-control" placeholder="<?php echo t('extensions.field_extension_placeholder'); ?>" pattern="[0-9]{3,6}" required data-suggest="<?php echo htmlspecialchars($next_extension ?? ''); ?>">
                        </div>
                    </div>

                    <input type="hidden" name="extension_type" id="modal_extension_type" value="sip">

                    <div id="sip_password_group" class="form-group u-mt-8">
                        <label class="form-label u-d-flex u-jc-space-between u-ai-center u-mb-8">
                            <span><?php echo t('extensions.field_sip_password'); ?></span>
                            <span class="u-d-inline-flex u-gap-6">
                                <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="document.getElementById('modal_sip_password').value = generateSipPassword(); document.getElementById('modal_sip_password').type = 'text';" title="<?php echo htmlspecialchars(t('extensions.gen_password_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.gen_password_tooltip'), ENT_QUOTES); ?>">
                                    <i class="fas fa-magic" aria-hidden="true"></i>
                                </button>
                                <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="toggleSipPasswordField()" title="<?php echo htmlspecialchars(t('extensions.toggle_password_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('extensions.toggle_password_tooltip'), ENT_QUOTES); ?>">
                                    <i class="fas fa-eye" aria-hidden="true"></i>
                                </button>
                            </span>
                        </label>
                        <input type="password" name="sip_password" id="modal_sip_password" autocomplete="new-password" class="form-control" minlength="6" placeholder="<?php echo t('extensions.sip_password_placeholder'); ?>" required>
                    </div>

                    <div class="u-grid-2 u-mt-12">
                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.field_cid_internal'); ?></label>
                            <input type="text" name="cid_internal" id="modal_cid_internal" class="form-control" placeholder="<?php echo t('extensions.cid_placeholder'); ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.field_cid_external'); ?></label>
                            <input type="text" name="cid_external" id="modal_cid_external" class="form-control" placeholder="<?php echo t('extensions.cid_placeholder'); ?>">
                        </div>
                    </div>
                    <small class="u-muted u-fs-11 u-mt-8-2 u-mb-12" style="display: block;"><?php echo t('extensions.cid_help'); ?></small>

                    <div class="form-group u-mt-12">
                        <label class="form-label u-check-label">
                            <input type="checkbox" name="is_active" id="modal_is_active" value="1" checked class="u-check">
                            <span class="u-fw-600"><?php echo t('extensions.field_active'); ?></span>
                        </label>
                    </div>

                    <div class="form-group u-mt-12" id="modal_is_device_group">
                        <input type="hidden" name="is_device" value="0">
                        <label class="form-label u-check-label">
                            <input type="checkbox" name="is_device" id="modal_is_device" value="1" class="u-check">
                            <span class="u-fw-600"><?php echo t('extensions.field_is_device'); ?></span>
                        </label>
                        <small class="u-hint u-fs-11"><?php echo t('extensions.is_device_help'); ?></small>
                    </div>
                </div>

                <!-- TAB 2: Call Rules & Forwarding -->
                <div id="ext_tab_call_routing" class="ext-tab-pane" style="display:none;">
                    <div class="card u-bg-bg-input u-p-14 u-r-12 u-mb-16 u-bd-1-solid-border-color">
                        <div class="u-flex-between">
                            <div>
                                <span class="u-fw-700 u-fs-13 u-text-main"><i class="fas fa-ban text-danger"></i> <?php echo t('extensions.field_dnd'); ?></span>
                                <small class="u-hint u-fs-11" style="display:block;"><?php echo t('extensions.dnd_help'); ?></small>
                            </div>
                            <label class="u-d-inline-flex u-ai-center u-gap-6 u-fs-12 u-pointer u-m-0">
                                <input type="hidden" name="dnd_enabled" value="0">
                                <input type="checkbox" name="dnd_enabled" id="modal_dnd_enabled" value="1" class="u-accent">
                                <span><?php echo t('common.active'); ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="form-group u-mb-16">
                        <label class="form-label"><i class="fas fa-stopwatch u-primary"></i> <?php echo t('extensions.cf_noanswer_timeout'); ?></label>
                        <input type="number" name="cf_noanswer_timeout" id="modal_cf_noanswer_timeout" class="form-control" min="5" max="120" value="20" placeholder="20">
                        <small class="u-hint u-fs-11"><?php echo t('extensions.cf_noanswer_timeout_help'); ?></small>
                    </div>

                    <div class="form-group u-mb-16">
                        <label class="form-label"><i class="fas fa-share text-primary"></i> <?php echo t('extensions.cf_always'); ?></label>
                        <input type="text" name="call_forward_number" id="modal_call_forward_number" class="form-control" placeholder="1002 veya 0532xxxxxxx">
                        <small class="u-hint u-fs-11"><?php echo t('extensions.cf_always_help'); ?></small>
                    </div>

                    <div class="u-grid-2 u-gap-16">
                        <div class="form-group">
                            <label class="form-label"><i class="fas fa-phone-slash text-warning"></i> <?php echo t('extensions.cf_busy'); ?></label>
                            <input type="text" name="cf_busy_number" id="modal_cf_busy_number" class="form-control" placeholder="1002 veya 0532xxxxxxx">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.cf_busy_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><i class="fas fa-phone-volume text-info"></i> <?php echo t('extensions.cf_noanswer'); ?></label>
                            <input type="text" name="cf_noanswer_number" id="modal_cf_noanswer_number" class="form-control" placeholder="1002 veya 0532xxxxxxx">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.cf_noanswer_help'); ?></small>
                        </div>
                    </div>

                    <!-- Follow Me (DialplanExtensionBuilder::followMeConfig) -->
                    <div class="u-mt-16 u-bg-bg-card u-p-16 u-bd-1-solid-border-color u-r-8">
                        <h4 class="u-fs-13 u-fw-700 u-mb-12 u-d-flex u-ai-center u-gap-8 u-text-main">
                            <i class="fas fa-people-arrows u-primary"></i> <?php echo t('extensions.followme_title'); ?>
                        </h4>
                        <div class="form-group">
                            <label class="form-label" for="modal_followme_numbers"><?php echo t('extensions.followme_numbers'); ?></label>
                            <input type="text" name="followme_numbers" id="modal_followme_numbers" class="form-control" placeholder="05321234567, 1005">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.followme_numbers_help'); ?></small>
                        </div>
                        <div class="u-grid-2 u-gap-16">
                            <div class="form-group">
                                <label class="form-label" for="modal_followme_mode"><?php echo t('extensions.followme_mode'); ?></label>
                                <select name="followme_mode" id="modal_followme_mode" class="form-control">
                                    <option value="sequential"><?php echo t('extensions.followme_sequential'); ?></option>
                                    <option value="parallel"><?php echo t('extensions.followme_parallel'); ?></option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="modal_followme_ring_time"><?php echo t('extensions.followme_ring_time'); ?></label>
                                <input type="number" name="followme_ring_time" id="modal_followme_ring_time" class="form-control" min="5" max="120" value="20">
                            </div>
                        </div>
                        <label class="u-d-inline-flex u-ai-center u-gap-6 u-fs-12 u-pointer u-m-0">
                            <input type="hidden" name="followme_confirm" value="0">
                            <input type="checkbox" name="followme_confirm" id="modal_followme_confirm" value="1" checked class="u-accent">
                            <span><?php echo t('extensions.followme_confirm'); ?></span>
                        </label>
                    </div>
                </div>

                <!-- TAB 3: Groups & Permissions -->
                <div id="ext_tab_groups" class="ext-tab-pane" style="display:none;">
                    <?php
                    $canAssignOutboundGroup = (bool) ($can_assign_outbound_group ?? DialPermissionService::canAssignOutboundGroup());
                    ?>
                    <div class="u-grid-2 u-gap-16">
                        <div class="form-group">
                            <label class="form-label" for="modal_outbound_group">
                                <i class="fas fa-route u-primary"></i> <?php echo t('extensions.field_outbound_group'); ?>
                                <?php if (!$canAssignOutboundGroup): ?>
                                    <?php echo uiHint(t('extensions.outbound_group_locked_hint')); ?>
                                <?php endif; ?>
                            </label>
                            <input type="number" name="outbound_group" id="modal_outbound_group" class="form-control" value="1" min="1" max="99" <?php echo $canAssignOutboundGroup ? 'required' : 'disabled'; ?>>
                            <small class="u-hint u-fs-11"><?php echo t('extensions.outbound_group_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><i class="fas fa-hand-holding-water text-success"></i> <?php echo t('extensions.field_pickup_group'); ?></label>
                            <input type="text" name="pickup_group" id="modal_pickup_group" class="form-control" placeholder="sales, tech">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.pickup_group_help'); ?></small>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-language u-primary"></i> <?php echo t('extensions.field_pbx_language'); ?></label>
                        <select name="pbx_language" id="modal_pbx_language" class="form-control u-maxw-320">
                            <option value=""><?php echo t('extensions.pbx_language_default'); ?></option>
                            <?php foreach (getAvailableLanguages() as $lang_code): ?>
                                <option value="<?php echo htmlspecialchars($lang_code); ?>"><?php echo htmlspecialchars(LANGUAGE_LABELS[$lang_code] ?? $lang_code); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="u-hint u-fs-11"><?php echo t('extensions.pbx_language_help'); ?></small>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><i class="fas fa-record-vinyl u-danger"></i> <?php echo t('extensions.field_record_policy'); ?></label>
                        <select name="record_policy" id="modal_record_policy" class="form-control u-maxw-320">
                            <option value=""><?php echo t('extensions.record_policy_inherit'); ?></option>
                            <option value="always"><?php echo t('extensions.record_policy_always'); ?></option>
                            <option value="never"><?php echo t('extensions.record_policy_never'); ?></option>
                        </select>
                        <small class="u-hint u-fs-11"><?php echo t('extensions.record_policy_help'); ?></small>
                    </div>

                    <div class="u-grid-2 u-gap-16 u-mt-12">
                        <?php
                        $canAssignPermGroup = (bool) ($can_assign_permission_group ?? DialPermissionService::canAssignPermissionGroup());
                        $defaultPermGroupId = (int) ($default_permission_group_id ?? DialPermissionService::defaultGroupId());
                        ?>
                        <div class="form-group">
                            <label class="form-label" for="modal_permission_group_id">
                                <i class="fas fa-shield-alt text-info"></i> <?php echo t('extensions.field_permission_group'); ?>
                                <?php if (!$canAssignPermGroup): ?>
                                    <?php echo uiHint(t('extensions.permission_group_locked_hint')); ?>
                                <?php endif; ?>
                            </label>
                            <select name="permission_group_id" id="modal_permission_group_id" class="form-control" data-default-group="<?php echo $defaultPermGroupId; ?>" <?php echo $canAssignPermGroup ? '' : 'disabled'; ?>>
                                <?php foreach ($permission_groups ?? [] as $pg): ?>
                                    <option value="<?php echo (int) $pg['id']; ?>"><?php echo htmlspecialchars($pg['group_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><i class="fas fa-user-tie text-warning"></i> <?php echo t('extensions.field_boss_secretary_group'); ?></label>
                            <select name="boss_secretary_group_id" id="modal_boss_secretary_group_id" class="form-control">
                                <option value=""><?php echo t('extensions.no_group'); ?></option>
                                <?php foreach ($boss_secretary_groups ?? [] as $bsg): ?>
                                    <option value="<?php echo $bsg['id']; ?>"><?php echo htmlspecialchars($bsg['group_name']); ?> (<?php echo t('common.group'); ?> <?php echo $bsg['group_number']; ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- TAB 4: Voicemail -->
                <div id="ext_tab_voicemail" class="ext-tab-pane" style="display:none;">
                    <div class="card u-bg-bg-input u-p-16 u-r-12 u-bd-1-solid-border-color" id="voicemail_settings_group">
                        <div class="u-flex-between u-mb-10">
                            <span class="u-fw-700 u-fs-13 u-text-main"><i class="fas fa-voicemail u-primary"></i> <?php echo t('my_phone.vm_settings_title'); ?></span>
                            <label class="u-d-inline-flex u-ai-center u-gap-6 u-fs-12 u-pointer u-m-0">
                                <input type="hidden" name="voicemail_enabled" value="0">
                                <input type="checkbox" name="voicemail_enabled" id="modal_voicemail_enabled" value="1" checked class="u-accent">
                                <span><?php echo t('extensions.vm_enabled'); ?></span>
                            </label>
                        </div>
                        <div class="u-d-grid u-gtc-1fr-1fr u-gap-12">
                            <div class="form-group u-mb-8">
                                <label class="form-label u-fs-11"><?php echo t('my_phone.vm_pin'); ?></label>
                                <input type="text" name="voicemail_pin" id="modal_voicemail_pin" class="form-control u-fs-12" placeholder="<?php echo t('extensions.vm_pin_ph'); ?>">
                            </div>
                            <div class="form-group u-mb-8">
                                <label class="form-label u-fs-11"><?php echo t('my_phone.vm_email'); ?></label>
                                <input type="email" name="voicemail_email" id="modal_voicemail_email" class="form-control u-fs-12" placeholder="name@example.com">
                            </div>
                        </div>
                        <div class="u-d-flex u-gap-12 u-wrap u-mt-8 u-fs-11-5">
                            <input type="hidden" name="voicemail_email_notify" value="0">
                            <label class="u-d-inline-flex u-ai-center u-gap-4 u-pointer">
                                <input type="checkbox" name="voicemail_email_notify" id="modal_voicemail_email_notify" value="1" checked class="u-accent">
                                <span><?php echo t('extensions.vm_email_notify'); ?></span>
                            </label>
                            <input type="hidden" name="voicemail_attach_audio" value="0">
                            <label class="u-d-inline-flex u-ai-center u-gap-4 u-pointer">
                                <input type="checkbox" name="voicemail_attach_audio" id="modal_voicemail_attach_audio" value="1" checked class="u-accent">
                                <span><?php echo t('extensions.vm_attach'); ?></span>
                            </label>
                        </div>
                        <div class="u-d-flex u-gap-12 u-wrap u-mt-12 u-fs-11-5">
                            <label class="u-d-inline-flex u-ai-center u-gap-4 u-pointer">
                                <input type="checkbox" name="vm_on_noanswer" id="modal_vm_on_noanswer" value="1" class="u-accent">
                                <span><?php echo t('extensions.vm_noanswer'); ?></span>
                            </label>
                            <label class="u-d-inline-flex u-ai-center u-gap-4 u-pointer">
                                <input type="checkbox" name="vm_on_busy" id="modal_vm_on_busy" value="1" class="u-accent">
                                <span><?php echo t('extensions.vm_busy'); ?></span>
                            </label>
                            <label class="u-d-inline-flex u-ai-center u-gap-4 u-pointer">
                                <input type="checkbox" name="vm_on_unavail" id="modal_vm_on_unavail" value="1" class="u-accent">
                                <span><?php echo t('extensions.vm_unavail'); ?></span>
                            </label>
                            <label class="u-d-inline-flex u-ai-center u-gap-4 u-pointer">
                                <input type="checkbox" name="vm_always" id="modal_vm_always" value="1" class="u-accent">
                                <span><?php echo t('extensions.vm_always'); ?></span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- TAB 5: Advanced SIP & Media -->
                <div id="ext_tab_sip_advanced" class="ext-tab-pane" style="display:none;">
                    <div class="u-grid-2 u-gap-16">
                        <div class="form-group" id="sip_auth_digest_group">
                            <label class="form-label"><?php echo t('extensions.field_auth_digest'); ?></label>
                            <select name="sip_auth_digest" id="modal_sip_auth_digest" class="form-control" onchange="toggleAuthDigestFields()">
                                <option value="1"><?php echo t('extensions.auth_digest_enabled'); ?></option>
                                <option value="0"><?php echo t('extensions.auth_digest_disabled'); ?></option>
                            </select>
                            <small class="u-hint u-fs-11"><?php echo t('extensions.auth_digest_help'); ?></small>
                        </div>

                        <div class="form-group" id="sip_send_pai_group">
                            <input type="hidden" name="sip_send_pai" value="0">
                            <label class="u-check-label u-mt-14">
                                <input type="checkbox" name="sip_send_pai" id="modal_sip_send_pai" value="1" class="u-accent" checked>
                                <?php echo t('extensions.field_send_pai'); ?>
                            </label>
                            <small class="u-hint u-fs-11" style="display: block;"><?php echo t('extensions.send_pai_help'); ?></small>
                        </div>
                    </div>

                    <div class="u-grid-2 u-gap-16 u-mt-12" id="sip_options_group">
                        <?php
                        $sipSelect = static function (string $name, string $label, array $values, string $help = ''): void {
                            echo '<div class="form-group"><label class="form-label">' . t($label) . '</label>';
                            echo '<select name="adv_' . $name . '" id="modal_adv_' . $name . '" class="form-control sip-option"><option value="">' . t('extensions.sip_default') . '</option>';
                            foreach ($values as $value => $text) {
                                echo '<option value="' . htmlspecialchars((string) $value) . '">' . htmlspecialchars((string) $text) . '</option>';
                            }
                            echo '</select>' . ($help !== '' ? '<small class="u-hint u-fs-11">' . t($help) . '</small>' : '') . '</div>';
                        };
                        $yesNo = ['yes' => t('common.yes'), 'no' => t('common.no')];
                        $sipSelect('transport', 'extensions.sip_transport', ['udp' => 'UDP', 'tcp' => 'TCP', 'tls' => 'TLS'], 'extensions.sip_transport_help');
                        $sipSelect('dtmf_mode', 'extensions.sip_dtmf', ['rfc4733' => 'RFC 4733', 'inband' => 'Inband', 'info' => 'SIP INFO', 'auto' => 'Auto']);
                        $sipSelect('media_encryption', 'extensions.sip_srtp', ['no' => t('extensions.sip_srtp_off'), 'sdes' => 'SRTP (SDES)', 'dtls' => 'DTLS-SRTP (WebRTC)'], 'extensions.sip_srtp_help');
                        $sipSelect('media_encryption_optimistic', 'extensions.sip_media_encryption_optimistic', $yesNo, 'extensions.sip_media_encryption_optimistic_help');
                        $sipSelect('ice_support', 'extensions.sip_ice_support', $yesNo, 'extensions.sip_ice_support_help');
                        $sipSelect('direct_media', 'extensions.sip_direct_media', $yesNo);
                        $sipSelect('force_rport', 'extensions.sip_force_rport', $yesNo);
                        $sipSelect('rewrite_contact', 'extensions.sip_rewrite_contact', $yesNo);
                        $sipSelect('rtp_symmetric', 'extensions.sip_rtp_symmetric', $yesNo);
                        ?>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_media_address'); ?></label>
                            <input type="text" name="adv_media_address" id="modal_adv_media_address" class="form-control sip-option" placeholder="192.168.1.10">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.sip_media_address_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_codecs'); ?></label>
                            <input type="text" name="adv_allow" id="modal_adv_allow" class="form-control sip-option" placeholder="<?php echo htmlspecialchars((string) getSystemSetting('pjsip_wired_codecs', 'g722,alaw,ulaw,g729')); ?>" maxlength="60">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.sip_codecs_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_max_contacts'); ?></label>
                            <input type="number" name="max_contacts" id="modal_max_contacts" class="form-control sip-option" min="1" max="50">
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_qualify'); ?></label>
                            <input type="number" name="adv_qualify_frequency" id="modal_adv_qualify_frequency" class="form-control sip-option" min="0" max="3600">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.sip_qualify_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_rtp_timeout'); ?></label>
                            <input type="number" name="adv_rtp_timeout" id="modal_adv_rtp_timeout" class="form-control sip-option" min="0" max="3600" placeholder="0">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.sip_rtp_timeout_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_rtp_keepalive'); ?></label>
                            <input type="number" name="adv_rtp_keepalive" id="modal_adv_rtp_keepalive" class="form-control sip-option" min="0" max="3600" placeholder="0">
                            <small class="u-hint u-fs-11"><?php echo t('extensions.sip_rtp_keepalive_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><?php echo t('extensions.sip_language'); ?></label>
                            <input type="text" name="adv_language" id="modal_adv_language" class="form-control sip-option" placeholder="tr" maxlength="5">
                        </div>
                    </div>
                </div>

                <?php echo uiModalFooter('closeExtensionModal()', t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>

<!-- CSV Import Extensions Modal -->
<div class="modal-overlay" id="extensionImportModal">
    <div class="modal-card u-maxw-520">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-file-import u-primary" aria-hidden="true"></i> <?php echo t('extensions.import_title'); ?> <?php echo uiHint(t('extensions.import_help')); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeExtensionImportModal()" data-tip="<?php echo htmlspecialchars(t('common.close'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.close'), ENT_QUOTES); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" enctype="multipart/form-data" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="csv_preview" value="1">
                <div class="u-mb-12 u-fs-13">
                    <a href="/extensions?download=extension_import_template"><i class="fas fa-download" aria-hidden="true"></i> <?php echo t('extensions.import_template'); ?></a>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('system_users.import_file'); ?></label>
                    <input type="file" name="csv_file" accept=".csv,text/csv" class="form-control" required>
                </div>
                <div class="form-group">
                    <label class="form-label u-check-label">
                        <input type="checkbox" name="update_existing" value="1" class="u-check">
                        <span><?php echo t('extensions.import_update_existing'); ?></span>
                        <?php echo uiHint(t('extensions.import_update_existing_help')); ?>
                    </label>
                </div>
                <?php echo uiModalFooter('closeExtensionImportModal()', t('extensions.import_check'), '', 'fa-search'); ?>
            </form>
        </div>
    </div>
</div>

<script src="<?php echo asset('/assets/js/extensions.js'); ?>"></script>
