<?php
/**
 * Microsoft Teams integration screen (Direct Routing, user mapping, webhooks, PowerShell)
 */
$is_teams_enabled = !empty($settings['teams_enabled']) && $settings['teams_enabled'] !== '0';
$is_webhook_enabled = !empty($settings['teams_webhook_enabled']) && $settings['teams_webhook_enabled'] !== '0';
$cert = $certInfo ?? ['exists' => false, 'message' => t('ms_teams.cert_not_checked')];

if (!$cert['exists']) {
    $cert_badge_text = $cert['message'] ?? t('ms_teams.cert_not_found');
} elseif (!empty($cert['is_expired'])) {
    $cert_badge_text = sprintf(t('ms_teams.cert_expired'), abs((int)($cert['days_remaining'] ?? 0)));
} elseif (!empty($cert['is_expiring_soon'])) {
    $cert_badge_text = sprintf(t('ms_teams.cert_expiring_soon'), (int)($cert['days_remaining'] ?? 0));
} else {
    $cert_badge_text = sprintf(t('ms_teams.cert_valid'), (int)($cert['days_remaining'] ?? 0));
}
?>

<div class="card">
    <?php echo uiPageHeaderOpen('fas fa-users-rectangle u-info', t('ms_teams.title'), 'teamsHelpBox'); ?>
<?php if ($is_teams_enabled): ?>
                <span class="badge badge-success"><i class="fas fa-check-circle"></i> <?php echo t('ms_teams.badge_dr_active'); ?></span>
            <?php else: ?>
                <span class="badge badge-secondary"><i class="fas fa-pause-circle"></i> <?php echo t('ms_teams.badge_dr_inactive'); ?></span>
            <?php endif; ?>
            <?php if ($is_webhook_enabled): ?>
                <span class="badge badge-success"><i class="fas fa-bell"></i> <?php echo t('ms_teams.badge_webhook_active'); ?></span>
            <?php endif; ?>
<?php echo uiPageHeaderActions(); ?>
<?php echo uiPageHeaderClose(); ?>

    <!-- Guide box -->
    <?php echo uiHelpBoxOpen('teamsHelpBox', t('ms_teams.guide_title')); ?>
        <p class="u-fs-13 u-lh-1-6 u-mb-8">
            <?php echo t('ms_teams.guide_intro'); ?>
        </p>
        <ul class="u-fs-13 u-lh-1-6 u-mb-8">
            <li><strong><?php echo t('ms_teams.guide_dr_title'); ?></strong> <?php echo t('ms_teams.guide_dr_desc'); ?></li>
            <li><strong><?php echo t('ms_teams.guide_webhook_title'); ?></strong> <?php echo t('ms_teams.guide_webhook_desc'); ?></li>
            <li><strong><?php echo t('ms_teams.guide_ps_title'); ?></strong> <?php echo t('ms_teams.guide_ps_desc'); ?></li>
        </ul>
<?php echo uiHelpBoxClose(); ?>

    <?php echo uiTabs([
        'direct_routing' => ['label' => t('ms_teams.tab_direct_routing'), 'icon' => 'fa-network-wired', 'onclick' => 'openTeamsTab(this)'],
        'users' => ['label' => t('ms_teams.tab_users'), 'icon' => 'fa-users-cog', 'badge' => (string) count($mappings), 'onclick' => 'openTeamsTab(this)'],
        'webhooks' => ['label' => t('ms_teams.tab_webhooks'), 'icon' => 'fa-paper-plane', 'onclick' => 'openTeamsTab(this)'],
        'powershell' => ['label' => t('ms_teams.tab_powershell'), 'icon' => 'fa-terminal', 'onclick' => 'openTeamsTab(this)'],
    ], $active_tab); ?>

    <!-- ========================================== -->
    <!-- TAB 1: Direct Routing (SBC / SIP)       -->
    <!-- ========================================== -->
    <div id="tab-direct_routing" data-tab-pane="direct_routing"<?php echo $active_tab !== 'direct_routing' ? ' hidden' : ''; ?>>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
            <input type="hidden" name="save_direct_routing" value="1">

            <div class="u-grid-2 u-mb-20">
                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo t('ms_teams.dr_status'); ?></label>
                    <select name="teams_enabled" class="form-control" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                        <option value="1" <?php echo ($settings['teams_enabled'] === '1') ? 'selected' : ''; ?>><?php echo t('ms_teams.dr_status_enabled'); ?></option>
                        <option value="0" <?php echo ($settings['teams_enabled'] === '0') ? 'selected' : ''; ?>><?php echo t('ms_teams.dr_status_disabled'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('ms_teams.dr_status_help'); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo t('ms_teams.sbc_fqdn'); ?> <span class="u-danger">*</span></label>
                    <input type="text" name="teams_domain" class="form-control" value="<?php echo htmlspecialchars($settings['teams_domain']); ?>" placeholder="<?php echo t('ms_teams.sbc_fqdn_placeholder'); ?>" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                    <small class="u-hint"><?php echo t('ms_teams.sbc_fqdn_help'); ?></small>
                </div>
            </div>

            <div class="u-grid-2 u-mb-20">
                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo t('ms_teams.sip_tls_port'); ?></label>
                    <input type="number" name="teams_sip_port" class="form-control" value="<?php echo htmlspecialchars($settings['teams_sip_port'] ?: '5061'); ?>" min="1" max="65535" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                    <small class="u-hint"><?php echo t('ms_teams.sip_tls_port_help'); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo t('ms_teams.sbc_name'); ?></label>
                    <input type="text" name="teams_sbc_name" class="form-control" value="<?php echo htmlspecialchars($settings['teams_sbc_name']); ?>" placeholder="<?php echo t('ms_teams.sbc_name_placeholder'); ?>" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                    <small class="u-hint"><?php echo t('ms_teams.sbc_name_help'); ?></small>
                </div>
            </div>

            <!-- Certificate source & status (managed in /certificates by default) -->
            <?php
            $tls_source = ($tlsCert['source'] ?? $settings['teams_tls_cert_source'] ?? 'system') === 'custom' ? 'custom' : 'system';
            $sys_mode_label = match ((string)($tlsCert['system_mode'] ?? '')) {
                'letsencrypt' => t('certificates.mode_letsencrypt', "Let's Encrypt"),
                'custom'      => t('certificates.mode_custom', 'Custom'),
                'selfsigned'  => t('certificates.mode_selfsigned', 'Self-signed'),
                default       => '',
            };
            ?>
            <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-16 u-mb-24">
                <div class="u-d-flex u-ai-center u-jc-space-between u-wrap u-gap-8 u-mb-12">
                    <h4 class="u-m-0 u-fs-15 u-fw-700 u-d-flex u-ai-center u-gap-8">
                        <i class="fas fa-lock u-success"></i> <?php echo t('ms_teams.tls_section_title'); ?>
                    </h4>
                    <a href="/certificates" class="btn btn-sm btn-outline-secondary">
                        <i class="fas fa-certificate"></i> <?php echo t('certificates.title', 'Certificates'); ?>
                    </a>
                </div>

                <div class="form-group u-maxw-320 u-mb-12">
                    <label class="form-label u-fs-13 u-fw-600" for="teamsTlsCertSource"><?php echo t('ms_teams.tls_cert_source', 'TLS Certificate Source'); ?></label>
                    <select name="teams_tls_cert_source" id="teamsTlsCertSource" class="form-control" <?php echo !$can_edit ? 'disabled' : ''; ?>
                            onchange="var el=document.getElementById('teamsCustomCertPaths'); if(el){el.style.display=this.value==='custom'?'':'none';}">
                        <option value="system" <?php echo $tls_source === 'system' ? 'selected' : ''; ?>>
                            <?php echo t('ms_teams.tls_source_system', 'Active System Certificate (/certificates)'); ?><?php echo $sys_mode_label !== '' ? ' (' . htmlspecialchars($sys_mode_label) . ')' : ''; ?>
                        </option>
                        <option value="custom" <?php echo $tls_source === 'custom' ? 'selected' : ''; ?>>
                            <?php echo t('ms_teams.tls_source_custom', 'Custom Certificate Path'); ?>
                        </option>
                    </select>
                </div>

                <div id="teamsCustomCertPaths" class="u-grid-2 u-mb-12" style="<?php echo $tls_source === 'custom' ? '' : 'display:none;'; ?>">
                    <div class="form-group">
                        <label class="form-label u-fs-13 u-fw-600"><?php echo t('ms_teams.tls_cert_path'); ?></label>
                        <input type="text" name="teams_tls_cert_path" class="form-control" value="<?php echo htmlspecialchars($settings['teams_tls_cert_path']); ?>" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                    </div>
                    <div class="form-group">
                        <label class="form-label u-fs-13 u-fw-600"><?php echo t('ms_teams.tls_key_path'); ?></label>
                        <input type="text" name="teams_tls_key_path" class="form-control" value="<?php echo htmlspecialchars($settings['teams_tls_key_path']); ?>" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                    </div>
                </div>

                <!-- Certificate inspection badge -->
                <div class="u-bg-bg-card u-bd-1-solid-border-color u-p-16 u-mt-10">
                    <div class="u-d-flex u-ai-center u-jc-space-between u-wrap u-gap-8">
                        <div>
                            <span class="badge badge-<?php echo htmlspecialchars($cert['color'] ?? 'secondary'); ?> u-fs-12 u-p-4-8">
                                <?php echo htmlspecialchars($cert_badge_text); ?>
                            </span>
                            <?php if (!empty($cert['cn'])): ?>
                                <strong class="u-ml-8 u-fs-13">CN: <?php echo htmlspecialchars($cert['cn']); ?></strong>
                                <span class="u-muted u-fs-12">(<?php echo t('ms_teams.cert_issuer'); ?>: <?php echo htmlspecialchars($cert['issuer']); ?>)</span>
                            <?php elseif (!empty($tlsCert['system_domain'])): ?>
                                <strong class="u-ml-8 u-fs-13"><?php echo htmlspecialchars((string)$tlsCert['system_domain']); ?></strong>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($cert['valid_to'])): ?>
                            <div class="u-muted u-fs-12">
                                <?php echo t('ms_teams.cert_valid_until'); ?>: <strong><?php echo htmlspecialchars($cert['valid_to']); ?></strong>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Microsoft PSTN hub proxy info card -->
            <div class="u-bg-rgba-98-100-167-0-05 u-bd-1-solid-rgba-98-100-167-0-2 u-r-8 u-p-16 u-mb-24">
                <h5 class="u-m-0-0-12-0 u-purple u-fs-14 u-fw-700">
                    <i class="fas fa-globe"></i> <?php echo t('ms_teams.proxy_title'); ?>
                </h5>
                <p class="u-fs-12 u-muted u-mb-8">
                    <?php echo t('ms_teams.proxy_desc'); ?>
                </p>
                <div class="u-d-flex u-wrap u-gap-12 u-fs-13">
                    <code class="u-bg-bg-card u-p-4-8 u-r-4 u-bd-1-solid-border-color">sip.pstnhub.microsoft.com:5061</code>
                    <code class="u-bg-bg-card u-p-4-8 u-r-4 u-bd-1-solid-border-color">sip2.pstnhub.microsoft.com:5061</code>
                    <code class="u-bg-bg-card u-p-4-8 u-r-4 u-bd-1-solid-border-color">sip3.pstnhub.microsoft.com:5061</code>
                </div>
            </div>

            <?php if ($can_edit): ?>
                <div class="u-d-flex u-jc-flex-end">
                    <button type="submit" class="btn btn-primary u-fw-600">
                        <i class="fas fa-save"></i> <?php echo t('ms_teams.save_dr_settings'); ?>
                    </button>
                </div>
            <?php endif; ?>
        </form>
    </div>

    <!-- ========================================== -->
    <!-- TAB 2: User mapping                        -->
    <!-- ========================================== -->
    <div id="tab-users" data-tab-pane="users"<?php echo $active_tab !== 'users' ? ' hidden' : ''; ?>>
        <div class="u-d-flex u-jc-space-between u-ai-center u-mb-12 u-wrap u-gap-10">
            <?php echo uiHint(t('ms_teams.users_desc')); ?>
            <?php if ($can_edit): ?>
                <button type="button" class="btn btn-primary btn-sm" onclick="openMappingModal()">
                    <i class="fas fa-plus"></i> <?php echo t('ms_teams.btn_new_mapping'); ?>
                </button>
            <?php endif; ?>
        </div>

        <?php echo uiTableOpen([
            ['label' => t('ms_teams.col_ext'), 'class' => 'u-w-140'],
            t('ms_teams.col_user_name'),
            t('ms_teams.col_upn'),
            t('ms_teams.col_phone'),
            t('ms_teams.col_notes'),
            ['label' => t('common.actions'), 'class' => 'u-ta-right u-w-120'],
        ]); ?>
                    <?php if (empty($mappings)): ?>
                        <?php echo uiTableEmptyRow(6, t('ms_teams.empty_mappings'), 'fa-user-slash'); ?>
                    <?php else: ?>
                        <?php foreach ($mappings as $m): ?>
                            <tr id="mapping-row-<?php echo $m['id']; ?>">
                                <td>
                                    <span class="u-mono u-fs-14 u-fw-700 u-c-6264a7">
                                        <i class="fas fa-phone-alt u-fs-11"></i> <?php echo htmlspecialchars($m['extension']); ?>
                                    </span>
                                </td>
                                <td>
                                    <strong><?php echo htmlspecialchars($m['full_name'] ?: '-'); ?></strong>
                                </td>
                                <td>
                                    <i class="fas fa-users-rectangle u-info u-mr-4"></i>
                                    <code><?php echo htmlspecialchars($m['teams_upn']); ?></code>
                                </td>
                                <td>
                                    <?php echo !empty($m['phone_number']) ? htmlspecialchars($m['phone_number']) : '<span class="u-muted">-</span>'; ?>
                                </td>
                                <td class="u-muted u-fs-13">
                                    <?php echo htmlspecialchars($m['notes'] ?: '-'); ?>
                                </td>
                                <td class="u-text-right">
                                    <div class="table-actions-cell">
                                        <?php echo uiStatusToggleForm($m['id'], !empty($m['direct_routing_enabled']) ? 1 : 0, 'mapping_id'); ?>
                                        <?php if ($can_edit): ?>
                                            <button type="button" class="btn btn-icon btn-sm btn-outline-primary" onclick='editMapping(<?php echo json_encode($m, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' title="<?php echo t('ms_teams.btn_edit'); ?>">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if ($can_delete): ?>
                                            <button type="button" class="btn btn-icon btn-sm btn-outline-danger" onclick="deleteMapping(<?php echo (int)$m['id']; ?>, <?php echo jsArg($m['extension']); ?>)" title="<?php echo t('ms_teams.btn_delete'); ?>">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php echo uiTableClose(); ?>
    </div>

    <!-- ========================================== -->
    <!-- TAB 3: Webhook & notifications            -->
    <!-- ========================================== -->
    <div id="tab-webhooks" data-tab-pane="webhooks"<?php echo $active_tab !== 'webhooks' ? ' hidden' : ''; ?>>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
            <input type="hidden" name="save_webhook_settings" value="1">

            <div class="u-bg-bg-input u-bd-1-solid-border-color u-p-20 u-mb-24">
                <h4 class="u-mt-0 u-fs-16 u-fw-700 u-purple u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-plug"></i> <?php echo t('ms_teams.webhook_section_title'); ?>
                </h4>
                <p class="u-fs-13 u-muted u-mb-16">
                    <?php echo t('ms_teams.webhook_section_desc'); ?>
                    <span>Notification format: MessageCard</span>
                </p>

                <div class="u-d-grid u-gtc-200-1fr u-gap-16 u-ai-start">
                    <div class="form-group">
                        <label class="form-label u-fw-600"><?php echo t('ms_teams.webhook_status'); ?></label>
                        <select name="teams_webhook_enabled" id="webhookEnabledSelect" class="form-control" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                            <option value="1" <?php echo ($settings['teams_webhook_enabled'] === '1') ? 'selected' : ''; ?>><?php echo t('ms_teams.webhook_status_enabled'); ?></option>
                            <option value="0" <?php echo ($settings['teams_webhook_enabled'] === '0') ? 'selected' : ''; ?>><?php echo t('ms_teams.webhook_status_disabled'); ?></option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label u-fw-600"><?php echo t('ms_teams.webhook_url'); ?></label>
                        <div class="u-flex-gap">
                            <input type="url" name="teams_webhook_url" id="teamsWebhookUrlInput" class="form-control" value="" data-has-stored="<?php echo !empty($has_webhook_url) ? '1' : '0'; ?>" placeholder="<?php echo !empty($webhook_url_masked) ? htmlspecialchars((string)$webhook_url_masked) : t('ms_teams.webhook_url_placeholder'); ?>" <?php echo !$can_edit ? 'disabled' : ''; ?>>
                            <?php if ($can_edit): ?>
                                <button type="button" class="btn btn-outline-secondary u-nowrap" id="btnTestWebhook" onclick="testTeamsWebhook()">
                                    <i class="fas fa-paper-plane"></i> <?php echo t('ms_teams.btn_test'); ?>
                                </button>
                            <?php endif; ?>
                        </div>
                        <small class="u-hint"><?php echo t('ms_teams.webhook_url_help'); ?></small>
                    </div>
                </div>

                <label class="u-flex-gap">
                    <input type="checkbox" name="teams_mask_numbers" value="1" <?= !empty($settings['teams_mask_numbers']) ? 'checked' : '' ?> <?= !$can_edit ? 'disabled' : '' ?>>
                    <span>Mask caller and destination numbers in notifications</span>
                </label>
                <div class="u-mt-12" id="webhookTestResult" style="display: none;"></div>
            </div>

            <!-- Notification events (event toggles) -->
            <div class="u-bd-1-solid-border-color u-p-20 u-mb-24">
                <h4 class="u-mt-0 u-fs-15 u-fw-700 u-mb-16">
                    <i class="fas fa-bell u-primary"></i> <?php echo t('ms_teams.events_title'); ?>
                </h4>

                <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-280-1fr u-gap-16">
                    <label class="u-d-flex u-ai-flex-start u-gap-10 u-pointer">
                        <input class="u-mt-4" type="checkbox" name="teams_notify_missed_calls" value="1" <?php echo !empty($settings['teams_notify_missed_calls']) ? 'checked' : ''; ?> <?php echo !$can_edit ? 'disabled' : ''; ?>>
                        <div>
                            <strong><?php echo t('ms_teams.event_missed_calls'); ?></strong>
                            <div class="u-muted u-fs-12"><?php echo t('ms_teams.event_missed_calls_desc'); ?></div>
                        </div>
                    </label>

                    <label class="u-d-flex u-ai-flex-start u-gap-10 u-pointer">
                        <input class="u-mt-4" type="checkbox" name="teams_notify_voicemail" value="1" <?php echo !empty($settings['teams_notify_voicemail']) ? 'checked' : ''; ?> <?php echo !$can_edit ? 'disabled' : ''; ?>>
                        <div>
                            <strong><?php echo t('ms_teams.event_voicemail'); ?></strong>
                            <div class="u-muted u-fs-12"><?php echo t('ms_teams.event_voicemail_desc'); ?></div>
                        </div>
                    </label>

                    <label class="u-d-flex u-ai-flex-start u-gap-10 u-pointer">
                        <input class="u-mt-4" type="checkbox" name="teams_notify_queue_alerts" value="1" <?php echo !empty($settings['teams_notify_queue_alerts']) ? 'checked' : ''; ?> <?php echo !$can_edit ? 'disabled' : ''; ?>>
                        <div>
                            <strong><?php echo t('ms_teams.event_queue_alerts'); ?></strong>
                            <div class="u-muted u-fs-12"><?php echo t('ms_teams.event_queue_alerts_desc'); ?></div>
                        </div>
                    </label>

                    <label class="u-d-flex u-ai-flex-start u-gap-10 u-pointer">
                        <input class="u-mt-4" type="checkbox" name="teams_notify_fax" value="1" <?php echo !empty($settings['teams_notify_fax']) ? 'checked' : ''; ?> <?php echo !$can_edit ? 'disabled' : ''; ?>>
                        <div>
                            <strong><?php echo t('ms_teams.event_fax'); ?></strong>
                            <div class="u-muted u-fs-12"><?php echo t('ms_teams.event_fax_desc'); ?></div>
                        </div>
                    </label>

                    <label class="u-d-flex u-ai-flex-start u-gap-10 u-pointer">
                        <input class="u-mt-4" type="checkbox" name="teams_notify_cdr_summary" value="1" <?php echo !empty($settings['teams_notify_cdr_summary']) ? 'checked' : ''; ?> <?php echo !$can_edit ? 'disabled' : ''; ?>>
                        <div>
                            <strong><?php echo t('ms_teams.event_cdr_summary'); ?></strong>
                            <div class="u-muted u-fs-12"><?php echo t('ms_teams.event_cdr_summary_desc'); ?></div>
                        </div>
                    </label>
                </div>
            </div>

            <?php if ($can_edit): ?>
                <div class="u-d-flex u-jc-flex-end">
                    <button type="submit" class="btn btn-primary u-fw-600">
                        <i class="fas fa-save"></i> <?php echo t('ms_teams.save_webhook_settings'); ?>
                    </button>
                </div>
            <?php endif; ?>
        </form>
    </div>

    <!-- ========================================== -->
    <!-- TAB 4: M365 PowerShell guide             -->
    <!-- ========================================== -->
    <div id="tab-powershell" data-tab-pane="powershell"<?php echo $active_tab !== 'powershell' ? ' hidden' : ''; ?>>
        <div class="u-d-flex u-jc-space-between u-ai-center u-mb-12 u-wrap u-gap-10">
            <?php echo uiHint(t('ms_teams.ps_desc')); ?>
            <div class="u-flex-gap">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copyPowerShellScript()">
                    <i class="fas fa-copy"></i> <?php echo t('ms_teams.btn_copy'); ?>
                </button>
                <a href="/ms-teams?action=download_powershell" class="btn btn-sm btn-primary">
                    <i class="fas fa-download"></i> <?php echo t('ms_teams.btn_download_ps'); ?>
                </a>
            </div>
        </div>

        <pre class="u-bg-bg-input u-bd-1-solid-border-color u-fs-13 u-lh-1-5 u-p-16 u-overflow-x-auto" id="powerShellCodeBlock"><?php echo htmlspecialchars($powerShellScript); ?></pre>

        <div class="u-mt-20 u-bg-bg-input u-bd-1-solid-border-color u-p-16">
            <h5 class="u-mt-0 u-fs-14 u-fw-700">
                <i class="fas fa-info-circle u-primary"></i> <?php echo t('ms_teams.ps_steps_title'); ?>
            </h5>
            <ol class="u-fs-13 u-lh-1-7 u-mb-0 u-pl-20">
                <li><?php echo t('ms_teams.ps_step_1'); ?></li>
                <li><?php echo t('ms_teams.ps_step_2'); ?></li>
                <li><?php echo t('ms_teams.ps_step_3'); ?></li>
                <li><?php echo t('ms_teams.ps_step_4'); ?></li>
            </ol>
        </div>
    </div>
</div>

<!-- ========================================== -->
<!-- USER MAPPING MODAL                         -->
<!-- ========================================== -->
<div class="modal-overlay" id="mappingModal">
    <div class="modal-card u-maxw-540">
        <div class="modal-header">
            <h3 class="u-title" id="mappingModalTitle">
                <i class="fas fa-user-plus u-primary"></i> <?php echo t('ms_teams.modal_new_title'); ?>
            </h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeMappingModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">

        <form id="mappingForm" onsubmit="submitMappingForm(event)">
            <input type="hidden" name="id" id="mapId" value="">
            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">

            <div class="form-group u-mb-14">
                <label class="form-label u-fw-600"><?php echo t('ms_teams.modal_ext_label'); ?> <span class="u-danger">*</span></label>
                <select name="extension" id="mapExtension" class="form-control" required>
                    <option value=""><?php echo t('ms_teams.modal_select_ext'); ?></option>
                    <?php foreach ($extensions as $ext): ?>
                        <option value="<?php echo htmlspecialchars($ext['extension']); ?>">
                            <?php echo htmlspecialchars($ext['extension'] . ' - ' . $ext['full_name'] . ($ext['email'] ? ' (' . $ext['email'] . ')' : '')); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group u-mb-14">
                <label class="form-label u-fw-600"><?php echo t('ms_teams.modal_upn_label'); ?> <span class="u-danger">*</span></label>
                <input type="email" name="teams_upn" id="mapTeamsUpn" class="form-control" placeholder="<?php echo t('ms_teams.modal_upn_placeholder'); ?>" required>
                <small class="u-muted u-fs-12"><?php echo t('ms_teams.modal_upn_help'); ?></small>
            </div>

            <div class="form-group u-mb-14">
                <label class="form-label u-fw-600"><?php echo t('ms_teams.modal_phone_label'); ?></label>
                <input type="text" name="phone_number" id="mapPhoneNumber" class="form-control" placeholder="<?php echo t('ms_teams.modal_phone_placeholder'); ?>">
                <small class="u-muted u-fs-12"><?php echo t('ms_teams.modal_phone_help'); ?></small>
            </div>

            <div class="form-group u-mb-14">
                <label class="form-label u-fw-600"><?php echo t('ms_teams.modal_dr_label'); ?></label>
                <select name="direct_routing_enabled" id="mapDirectRouting" class="form-control">
                    <option value="1"><?php echo t('ms_teams.modal_dr_enabled'); ?></option>
                    <option value="0"><?php echo t('ms_teams.modal_dr_disabled'); ?></option>
                </select>
            </div>

            <div class="form-group u-mb-18">
                <label class="form-label u-fw-600"><?php echo t('ms_teams.modal_notes_label'); ?></label>
                <input type="text" name="notes" id="mapNotes" class="form-control" placeholder="<?php echo t('ms_teams.modal_notes_placeholder'); ?>">
            </div>

            <div class="u-mb-16" id="modalAlert" style="display: none;"></div>

            <div class="u-d-flex u-jc-flex-end u-gap-8">
                <button type="button" class="btn btn-secondary" onclick="closeMappingModal()"><?php echo t('ms_teams.btn_cancel'); ?></button>
                <button type="submit" class="btn btn-primary" id="btnSaveMapping">
                    <i class="fas fa-save"></i> <?php echo t('ms_teams.btn_save'); ?>
                </button>
            </div>
        </form>
        </div>
    </div>
</div>

<script>
window.MS_TEAMS_I18N = {
    modal_new_title: <?php echo json_encode(t('ms_teams.modal_new_title'), JSON_UNESCAPED_UNICODE); ?>,
    modal_edit_title: <?php echo json_encode(t('ms_teams.modal_edit_title'), JSON_UNESCAPED_UNICODE); ?>,
    btn_save: <?php echo json_encode(t('ms_teams.btn_save'), JSON_UNESCAPED_UNICODE); ?>,
    saving: <?php echo json_encode(t('ms_teams.saving'), JSON_UNESCAPED_UNICODE); ?>,
    sending: <?php echo json_encode(t('ms_teams.sending'), JSON_UNESCAPED_UNICODE); ?>,
    btn_test: <?php echo json_encode(t('ms_teams.btn_test'), JSON_UNESCAPED_UNICODE); ?>,
    delete_confirm: <?php echo json_encode(t('ms_teams.js_delete_confirm'), JSON_UNESCAPED_UNICODE); ?>,
    enter_webhook_url: <?php echo json_encode(t('ms_teams.js_enter_webhook_url'), JSON_UNESCAPED_UNICODE); ?>,
    copied: <?php echo json_encode(t('ms_teams.js_copied'), JSON_UNESCAPED_UNICODE); ?>,
    delete_failed: <?php echo json_encode(t('ms_teams.js_delete_failed'), JSON_UNESCAPED_UNICODE); ?>,
    conn_error: <?php echo json_encode(t('ms_teams.js_conn_error'), JSON_UNESCAPED_UNICODE); ?>,
    test_failed: <?php echo json_encode(t('ms_teams.js_test_failed'), JSON_UNESCAPED_UNICODE); ?>
};
</script>
<script src="<?php echo asset('/assets/js/ms_teams.js'); ?>"></script>
