<?php
/**
 * Administration / Integrations -> Directory Sync (/directory-sync)
 *
 * @var list<array<string, mixed>> $sources
 * @var array<string, string> $providers
 * @var list<array<string, mixed>> $roles
 * @var string $csrf
 */
?>
<div class="card u-mb-20">
    <?php echo uiPageHeaderOpen('fa-sitemap', htmlspecialchars(t('directory_sync.page_title')), 'directorySyncHelpBox'); ?>
        <span class="badge badge-secondary u-fs-11 u-ml-8"><?php echo count($sources); ?></span>
    <?php echo uiPageHeaderActions(); ?>
        <div class="u-flex-center u-gap-8">
            <button type="button" class="btn btn-primary btn-sm" id="dirNewSourceBtn">
                <i class="fas fa-plus-circle"></i> <?php echo htmlspecialchars(t('directory_sync.btn_new')); ?>
            </button>
        </div>
    <?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('directorySyncHelpBox', htmlspecialchars(t('directory_sync.help_title'))); ?>
        <p class="u-m-4-0-0"><?php echo htmlspecialchars(t('directory_sync.help_body')); ?></p>
        <p class="u-mt-8 u-mb-0 u-fw-600 u-warning">
            <i class="fas fa-shield-alt"></i> <?php echo htmlspecialchars(t('directory_sync.safety_note')); ?>
        </p>
    <?php echo uiHelpBoxClose(); ?>

    <div id="dirSourceFormBox" class="u-p-20 u-border-top-1-solid-border-color u-border-bottom-1-solid-border-color u-bg-bg-card" style="display: none;">
        <h4 id="dirFormTitle" class="u-mt-0 u-mb-16">
            <i class="fas fa-plus"></i> <?php echo htmlspecialchars(t('directory_sync.btn_new')); ?>
        </h4>
        <form method="POST" id="dirSourceForm" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="action" value="save_source">
            <input type="hidden" name="id" id="dir_id" value="">

            <div class="u-grid-2 u-gap-16 u-mb-16">
                <div class="form-group">
                    <label class="form-label" for="dir_name"><?php echo htmlspecialchars(t('directory_sync.name')); ?> *</label>
                    <input type="text" name="name" id="dir_name" class="form-control" required maxlength="100" placeholder="<?php echo h(t('directory_sync.ph_name')); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="dir_provider"><?php echo htmlspecialchars(t('directory_sync.provider')); ?> *</label>
                    <select name="provider" id="dir_provider" class="form-control">
                        <?php foreach ($providers as $k => $label): ?>
                            <option value="<?php echo h($k); ?>"><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div id="dirEntraFields">
                <div class="u-grid-2 u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label" for="dir_tenant_id"><?php echo htmlspecialchars(t('directory_sync.entra_tenant_id')); ?> *</label>
                        <input type="text" name="tenant_id" id="dir_tenant_id" class="form-control u-mono" placeholder="00000000-0000-0000-0000-000000000000">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_client_id"><?php echo htmlspecialchars(t('directory_sync.entra_client_id')); ?> *</label>
                        <input type="text" name="client_id" id="dir_client_id" class="form-control u-mono">
                    </div>
                </div>
                <div class="u-grid-2 u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label" for="dir_extension_attribute"><?php echo htmlspecialchars(t('directory_sync.entra_ext_attr')); ?></label>
                        <input type="text" name="extension_attribute" id="dir_extension_attribute" class="form-control u-mono" value="businessPhones" placeholder="businessPhones">
                    </div>
                </div>
            </div>

            <div id="dirLdapFields" style="display: none;">
                <div class="u-grid-3 u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label" for="dir_ldap_scheme"><?php echo htmlspecialchars(t('directory_sync.ldap_scheme')); ?></label>
                        <select name="ldap_scheme" id="dir_ldap_scheme" class="form-control">
                            <option value="ldaps">LDAPS (636)</option>
                            <option value="ldap">LDAP / StartTLS (389)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_ldap_host"><?php echo htmlspecialchars(t('directory_sync.ldap_host')); ?> *</label>
                        <input type="text" name="ldap_host" id="dir_ldap_host" class="form-control" placeholder="dc1.corp.example.com">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_ldap_port"><?php echo htmlspecialchars(t('directory_sync.ldap_port')); ?> *</label>
                        <input type="number" name="ldap_port" id="dir_ldap_port" class="form-control" value="636" min="1" max="65535">
                    </div>
                </div>
                <div class="u-grid-2 u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label" for="dir_bind_dn"><?php echo htmlspecialchars(t('directory_sync.ldap_bind_dn')); ?></label>
                        <input type="text" name="bind_dn" id="dir_bind_dn" class="form-control u-mono" placeholder="CN=svc_aipbx,OU=ServiceAccounts,DC=corp,DC=local">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_base_dn"><?php echo htmlspecialchars(t('directory_sync.ldap_base_dn')); ?> *</label>
                        <input type="text" name="base_dn" id="dir_base_dn" class="form-control u-mono" placeholder="OU=Users,DC=corp,DC=local">
                    </div>
                </div>
                <div class="u-grid-2 u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label" for="dir_user_filter"><?php echo htmlspecialchars(t('directory_sync.ldap_filter')); ?></label>
                        <input type="text" name="user_filter" id="dir_user_filter" class="form-control u-mono" value="(&amp;(objectCategory=person)(objectClass=user))">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_extension_attr"><?php echo htmlspecialchars(t('directory_sync.ldap_ext_attr')); ?></label>
                        <input type="text" name="extension_attr" id="dir_extension_attr" class="form-control u-mono" value="ipPhone" placeholder="ipPhone">
                    </div>
                </div>
                <div class="u-grid-3 u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label" for="dir_username_attr"><?php echo htmlspecialchars(t('directory_sync.ldap_user_attr')); ?></label>
                        <input type="text" name="username_attr" id="dir_username_attr" class="form-control u-mono" value="sAMAccountName">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_email_attr"><?php echo htmlspecialchars(t('directory_sync.ldap_email_attr')); ?></label>
                        <input type="text" name="email_attr" id="dir_email_attr" class="form-control u-mono" value="mail">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="dir_name_attr"><?php echo htmlspecialchars(t('directory_sync.ldap_name_attr')); ?></label>
                        <input type="text" name="name_attr" id="dir_name_attr" class="form-control u-mono" value="displayName">
                    </div>
                </div>
                <div class="u-d-flex u-gap-16 u-wrap u-mb-16">
                    <label class="u-check-label u-fs-13">
                        <input type="checkbox" name="use_starttls" id="dir_use_starttls" value="1" class="u-accent" checked>
                        <span><?php echo htmlspecialchars(t('directory_sync.ldap_starttls')); ?></span>
                    </label>
                    <label class="u-check-label u-fs-13">
                        <input type="checkbox" name="verify_tls" id="dir_verify_tls" value="1" class="u-accent" checked>
                        <span><?php echo htmlspecialchars(t('directory_sync.ldap_verify_tls')); ?></span>
                    </label>
                </div>
            </div>

            <div class="u-grid-3 u-gap-16 u-mb-16">
                <div class="form-group">
                    <label class="form-label" for="dir_secret"><?php echo htmlspecialchars(t('directory_sync.secret')); ?></label>
                    <input type="password" name="secret" id="dir_secret" class="form-control" autocomplete="new-password" placeholder="<?php echo h(t('directory_sync.secret_keep')); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="dir_default_role"><?php echo htmlspecialchars(t('directory_sync.default_role')); ?></label>
                    <select name="default_role" id="dir_default_role" class="form-control">
                        <?php foreach ($roles as $role): ?>
                            <option value="<?php echo h((string)$role['role_key']); ?>"><?php echo h((string)$role['role_name']); ?> (<?php echo h((string)$role['role_key']); ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="dir_interval"><?php echo htmlspecialchars(t('directory_sync.interval_minutes')); ?></label>
                    <input type="number" name="interval_minutes" id="dir_interval" class="form-control" value="60" min="5" max="10080">
                </div>
            </div>

            <div class="form-group u-mb-16">
                <label class="form-label" for="dir_group_role_map"><?php echo htmlspecialchars(t('directory_sync.group_role_map')); ?></label>
                <textarea name="group_role_map" id="dir_group_role_map" class="form-control u-mono u-fs-12" rows="3" placeholder="PBX-Agents=cc_agent&#10;PBX-Supervisors=cc_manager"></textarea>
                <small class="u-hint"><?php echo htmlspecialchars(t('directory_sync.group_role_map_help')); ?></small>
            </div>

            <div class="u-d-flex u-gap-16 u-wrap u-mb-16">
                <label class="u-check-label u-fs-13">
                    <input type="checkbox" name="sync_extensions" id="dir_sync_extensions" value="1" class="u-accent">
                    <span><?php echo htmlspecialchars(t('directory_sync.sync_extensions')); ?></span>
                </label>
                <label class="u-check-label u-fs-13">
                    <input type="checkbox" name="deactivate_missing" id="dir_deactivate_missing" value="1" class="u-accent" checked>
                    <span><?php echo htmlspecialchars(t('directory_sync.deactivate_missing')); ?></span>
                </label>
                <label class="u-check-label u-fs-13">
                    <input type="checkbox" name="is_active" id="dir_is_active" value="1" class="u-accent" checked>
                    <span><?php echo htmlspecialchars(t('common.active')); ?></span>
                </label>
            </div>

            <div class="u-flex-gap u-jc-space-between u-ai-center u-wrap">
                <div>
                    <button type="button" class="btn btn-secondary btn-sm" id="dirTestBtn">
                        <i class="fas fa-plug"></i> <?php echo htmlspecialchars(t('directory_sync.btn_test')); ?>
                    </button>
                    <span id="dirTestFeedback" class="u-fs-12 u-ml-8"></span>
                </div>
                <div class="u-flex-gap">
                    <button type="button" class="btn btn-secondary" id="dirCancelFormBtn">
                        <?php echo htmlspecialchars(t('common.cancel')); ?>
                    </button>
                    <?php echo uiSaveButton(t('common.save')); ?>
                </div>
            </div>
        </form>
    </div>

    <?php echo uiTableOpen([
        htmlspecialchars(t('directory_sync.name')),
        htmlspecialchars(t('directory_sync.provider')),
        htmlspecialchars(t('directory_sync.default_role')),
        htmlspecialchars(t('directory_sync.linked_users')),
        htmlspecialchars(t('directory_sync.last_sync')),
        htmlspecialchars(t('common.status')),
        ['label' => htmlspecialchars(t('common.actions')), 'class' => 'text-right'],
    ], ['id' => 'directorySourcesTable']); ?>
        <?php if (empty($sources)): ?>
            <?php echo uiTableEmptyRow(7, t('directory_sync.empty'), 'fa-sitemap'); ?>
        <?php else: ?>
            <?php foreach ($sources as $s): ?>
                <?php
                    $summary = json_decode((string)($s['last_sync_summary'] ?? ''), true);
                    $summaryText = is_array($summary) && isset($summary['created'])
                        ? sprintf('+%d / ~%d / -%d', (int)$summary['created'], (int)$summary['updated'], (int)$summary['deactivated'])
                        : (is_array($summary) && !empty($summary['error']) ? (string)$summary['error'] : '');
                ?>
                <tr>
                    <td>
                        <strong><?php echo h((string)$s['name']); ?></strong>
                        <div class="u-muted u-fs-11">
                            <?php echo h((string)($s['provider'] === 'entra' ? ($s['config']['tenant_id'] ?? '') : (($s['config']['scheme'] ?? 'ldaps') . '://' . ($s['config']['host'] ?? '')))); ?>
                        </div>
                    </td>
                    <td><span class="badge badge-info u-fs-11"><?php echo h($providers[$s['provider']] ?? (string)$s['provider']); ?></span></td>
                    <td><code><?php echo h((string)$s['default_role']); ?></code></td>
                    <td><span class="badge badge-secondary u-fs-11"><?php echo (int)($s['linked_count'] ?? 0); ?></span></td>
                    <td>
                        <?php if (!empty($s['last_sync_at'])): ?>
                            <div class="u-fs-12"><?php echo h((string)$s['last_sync_at']); ?></div>
                            <?php
                                $stClass = match ((string)($s['last_sync_status'] ?? '')) {
                                    'ok' => 'badge-success',
                                    'partial' => 'badge-warning',
                                    'error' => 'badge-danger',
                                    default => 'badge-secondary',
                                };
                            ?>
                            <span class="badge <?php echo $stClass; ?> u-fs-10"><?php echo h((string)($s['last_sync_status'] ?? '')); ?></span>
                            <?php if ($summaryText !== ''): ?>
                                <span class="u-muted u-fs-11"><?php echo h($summaryText); ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="u-muted u-fs-12">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($s['is_active'])): ?>
                            <span class="badge badge-success"><?php echo htmlspecialchars(t('common.active')); ?></span>
                        <?php else: ?>
                            <span class="badge badge-secondary"><?php echo htmlspecialchars(t('common.passive')); ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-right">
                        <div class="table-actions-cell">
                            <button type="button" class="btn btn-icon btn-secondary btn-sm dir-dry-run-btn" data-id="<?php echo (int)$s['id']; ?>" data-name="<?php echo h((string)$s['name']); ?>" title="<?php echo h(t('directory_sync.btn_dry_run')); ?>">
                                <i class="fas fa-magnifying-glass"></i>
                            </button>
                            <button type="button" class="btn btn-icon btn-primary btn-sm dir-sync-now-btn" data-id="<?php echo (int)$s['id']; ?>" data-name="<?php echo h((string)$s['name']); ?>" title="<?php echo h(t('directory_sync.btn_sync_now')); ?>">
                                <i class="fas fa-rotate"></i>
                            </button>
                            <button type="button" class="btn btn-icon btn-secondary btn-sm dir-edit-btn" data-source="<?php echo h((string)json_encode($s, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)); ?>" title="<?php echo h(t('common.edit')); ?>">
                                <i class="fas fa-pencil-alt"></i>
                            </button>
                            <form method="POST" class="u-d-inline" onsubmit="return confirm(<?php echo jsArg(t('directory_sync.confirm_delete')); ?>);">
                                <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                                <input type="hidden" name="action" value="delete_source">
                                <input type="hidden" name="id" value="<?php echo (int)$s['id']; ?>">
                                <button type="submit" class="btn btn-icon btn-danger btn-sm" title="<?php echo h(t('common.delete')); ?>">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</div>

<div class="modal-overlay" id="dirSyncPreviewModal">
    <div class="modal-card u-maxw-720">
        <div class="modal-header">
            <h3 class="u-title" id="dirPreviewTitle"><i class="fas fa-sitemap"></i> <?php echo htmlspecialchars(t('directory_sync.preview_title')); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('dirSyncPreviewModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div id="dirPreviewStatus" class="u-mb-12 u-fw-600"></div>
            <div id="dirPreviewCounts" class="u-d-flex u-gap-8 u-wrap u-mb-12"></div>
            <div id="dirPreviewDetails" class="u-maxh-360 u-overflow-y-auto u-fs-12"></div>
            <?php echo uiModalFooter(false, false, '', '', uiCancelButton("UIHelper.closeOverlayModal('dirSyncPreviewModal')", t('common.close')) . '<button type="button" class="btn btn-primary" id="dirApplyFromPreviewBtn" style="display: none;"><i class="fas fa-play"></i> ' . htmlspecialchars(t('directory_sync.btn_sync_now')) . '</button>'); ?>
        </div>
    </div>
</div>

<script>window.DIRECTORY_SYNC = <?php echo json_encode([
    'csrf' => $csrf,
    'newLabel' => t('directory_sync.btn_new'),
    'editLabel' => t('common.edit'),
    'previewTitle' => t('directory_sync.preview_title'),
    'syncTitle' => t('directory_sync.sync_result_title'),
], JSON_HEX_TAG | JSON_HEX_AMP); ?>;</script>
<script src="<?php echo asset('/assets/js/directory_sync.js'); ?>"></script>
