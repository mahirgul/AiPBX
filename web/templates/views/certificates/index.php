<?php
/** @var array $st  CertificateService::status() */
$a = $st['active'];
$leaf = $a['leaf'] ?? null;
$domain = $st['domain'];
$level_color = ['ok' => 'var(--success)', 'warning' => 'var(--warning)', 'danger' => 'var(--danger)'][$a['level']];
$level_icon = ['ok' => 'fa-circle-check', 'warning' => 'fa-triangle-exclamation', 'danger' => 'fa-circle-xmark'][$a['level']];
$mode_labels = [
    'letsencrypt' => t('certificates.mode_letsencrypt'),
    'custom' => t('certificates.mode_custom'),
    'selfsigned' => t('certificates.mode_selfsigned'),
    '' => t('certificates.mode_unknown'),
];
$fmt = fn(?int $ts) => $ts ? formatDateTime($ts) : '—';
$is_le = $st['mode'] === 'letsencrypt' && $st['le_lineage'];
$le_enabled = !empty($st['le_enabled']);
$certTabs = [
    'status' => ['label' => t('certificates.header_title'), 'icon' => 'fa-certificate'],
    'custom' => ['label' => t('certificates.upload_title'), 'icon' => 'fa-file-arrow-up'],
    'pqc'    => ['label' => t('pqc.card_title'), 'icon' => 'fa-shield-halved'],
];
$postAction = (string) ($_POST['action'] ?? '');
$defaultCertTab = 'status';
if (in_array($postAction, ['upload', 'selfsigned'], true)) {
    $defaultCertTab = 'custom';
} elseif (in_array($postAction, ['tls_policy', 'tls_probe'], true) || !empty($probe_result)) {
    $defaultCertTab = 'pqc';
}
$activeCertTab = (string) ($_GET['tab'] ?? $defaultCertTab);
if (!isset($certTabs[$activeCertTab])) {
    $activeCertTab = 'status';
}
?>
<div class="card">
    <?php echo uiPageHeaderOpen('fa-certificate', t('certificates.header_title'), 'certHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

<?php echo uiPageHeaderClose(); ?>
    <?php echo uiTabs($certTabs, $activeCertTab); ?>
    <?php echo uiHelpBoxOpen('certHelpBox', t('certificates.help_title')); ?>
        <?php echo t('certificates.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

    <?php if ($output !== ''): ?>
    <div class="u-p-16-20">
        <div class="u-strong u-fs-12 u-mb-6"><i class="fas fa-terminal u-primary"></i> <?php echo t('certificates.output'); ?></div>
        <pre class="u-m-0 u-white-space-pre-wrap u-bg-0f172a u-c-e2e8f0 u-r-8 u-p-12-16 u-fs-11 u-maxh-320 u-of-auto"><?php echo h($output); ?></pre>
    </div>
    <?php endif; ?>

    <div data-tab-pane="status"<?php echo $activeCertTab === 'status' ? '' : ' hidden'; ?>>
        <div class="u-p-16-20">
            <div class="u-flex-gap u-ai-center u-mb-14">
                <i class="fas <?php echo $level_icon; ?>" style="font-size: 28px; color: <?php echo $level_color; ?>;"></i>
                <div>
                    <div style="font-size: 18px; font-weight: 800; color: <?php echo $level_color; ?>;"><?php echo t('certificates.level_' . $a['level']); ?></div>
                    <div class="u-muted u-fs-12"><?php echo h($domain); ?> · <?php echo $mode_labels[$st['mode']]; ?></div>
                </div>
            </div>

            <?php if (!empty($a['issues'])): ?>
                <ul class="u-m-0-0-16-20 u-p-0">
                    <?php foreach ($a['issues'] as $issue): ?>
                        <li class="u-fs-12 u-mb-4"><?php echo sprintf(t('certificates.issue_' . $issue), h($domain)); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($leaf): ?>
            <?php echo uiTableOpen([]); ?>
                        <tr><td class="u-muted u-w-220"><?php echo t('certificates.field_subject'); ?></td><td><?php echo h($leaf['subject_cn']); ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('certificates.field_names'); ?></td><td class="u-mono u-fs-12"><?php echo h(implode(', ', array_column($leaf['san'], 'value')) ?: '—'); ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('certificates.field_issuer'); ?></td><td><?php echo h(trim($leaf['issuer_o'] . ' ' . $leaf['issuer_cn'])); ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('certificates.field_valid'); ?></td><td><?php echo $fmt($leaf['not_before']); ?> → <strong><?php echo $fmt($leaf['not_after']); ?></strong>
                            <span class="badge <?php echo $a['days_left'] < 0 ? 'badge-danger' : ($a['days_left'] < CertificateService::WARN_DAYS ? 'badge-warning' : 'badge-success'); ?> u-fs-11 u-ml-6"><?php echo sprintf(t('certificates.days_left'), $a['days_left']); ?></span></td></tr>
                        <tr><td class="u-muted"><?php echo t('certificates.field_chain'); ?></td><td><?php echo (int) $a['chain_length']; ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('certificates.field_fingerprint'); ?></td><td class="u-mono u-fs-11 u-word-break-break-all"><?php echo h(strtoupper(implode(':', str_split($leaf['fingerprint'], 2)))); ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('certificates.field_services'); ?></td><td>
                            <span class="badge badge-success u-fs-11"><i class="fas fa-check"></i> <?php echo t('certificates.svc_portal'); ?></span>
                            <?php foreach (['coturn' => t('certificates.svc_turn'), 'asterisk' => t('certificates.svc_sip')] as $svc => $label): ?>
                                <?php $same = $st['copies'][$svc]['same']; ?>
                                <span class="badge <?php echo $same ? 'badge-success' : 'badge-danger'; ?> u-fs-11" title="<?php echo $same ? '' : h(t('certificates.copy_differs')); ?>">
                                    <i class="fas <?php echo $same ? 'fa-check' : 'fa-xmark'; ?>"></i> <?php echo $label; ?>
                                </span>
                            <?php endforeach; ?>
                        </td></tr>
                        <?php if ($is_le): ?>
                        <tr><td class="u-muted"><?php echo t('certificates.field_next_check'); ?></td><td><?php echo $fmt($st['next_renewal_check']); ?> <span class="u-muted u-fs-11"><?php echo t('certificates.next_check_hint'); ?></span></td></tr>
                        <?php endif; ?>
                        <?php if (!empty($st['last'])): ?>
                        <tr><td class="u-muted"><?php echo t('certificates.field_last'); ?></td><td>
                            <i class="fas <?php echo !empty($st['last']['ok']) ? 'fa-check u-success' : 'fa-xmark u-danger'; ?>"></i>
                            <?php echo $fmt(strtotime((string) ($st['last']['at'] ?? '')) ?: null); ?> — <span class="u-fs-12"><?php echo h($st['last']['message'] ?? ''); ?></span>
                        </td></tr>
                        <?php endif; ?>
                    <?php echo uiTableClose(); ?>
            <?php endif; ?>

            <div class="u-mt-20 u-pt-16 u-border-top-1-solid-border-color">
                <h4 class="u-fs-14 u-fw-700 u-m-0-0-8"><i class="fas fa-globe u-primary"></i> <?php echo t('certificates.names_title'); ?> <?php echo uiHint(t('certificates.names_help')); ?></h4>
                <form method="POST" action="/certificates?tab=status" class="cert-form" data-confirm="<?php echo h(t('certificates.confirm_names')); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                    <input type="hidden" name="action" value="names">
                    <textarea name="names" class="form-control u-mono u-maxw-520" rows="4" placeholder="pbx.example.com&#10;sip.example.com"><?php echo h(implode("\n", array_merge([$domain], $st['extra_names']))); ?></textarea>
                    <button type="submit" class="btn btn-primary u-mt-10"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button>
                </form>
            </div>

            <div class="u-mt-20 u-pt-16 u-border-top-1-solid-border-color">
                <?php
                $leHintText = $is_le
                    ? t('certificates.le_active_text')
                    : sprintf(t('certificates.le_requirements'), h($domain));
                ?>
                <div class="u-flex-between u-ai-center u-wrap u-gap-10<?php echo $le_enabled ? ' u-mb-12' : ''; ?>">
                    <h4 class="u-fs-14 u-fw-700 u-m-0 u-d-flex u-ai-center u-gap-8">
                        <i class="fas fa-lock u-primary" aria-hidden="true"></i>
                        <?php echo t('certificates.le_title'); ?>
                        <?php echo uiHint($leHintText); ?>
                    </h4>
                    <form method="POST" action="/certificates?tab=status" class="u-m-0">
                        <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                        <input type="hidden" name="action" value="le_toggle">
                        <label class="u-check-label u-fs-12 u-fw-600 u-pointer u-m-0">
                            <input type="checkbox" name="letsencrypt_enabled" value="1" class="u-accent" <?php echo $le_enabled ? 'checked' : ''; ?> onchange="this.form.submit()">
                            <span class="badge <?php echo $le_enabled ? 'badge-success' : 'badge-secondary'; ?> u-fs-11">
                                <?php echo $le_enabled ? t('common.active') : t('common.passive'); ?>
                            </span>
                        </label>
                    </form>
                </div>

                <?php if ($le_enabled): ?>
                    <?php if (!$st['le_possible']): ?>
                        <div class="u-muted u-fs-12"><?php echo sprintf(t('certificates.le_not_possible_long'), h($domain)); ?></div>
                    <?php elseif (!$st['certbot']): ?>
                        <div class="u-danger u-fs-12"><?php echo t('certificates.le_no_certbot'); ?></div>
                    <?php elseif ($is_le): ?>
                        <div class="u-flex-gap u-wrap">
                            <form method="POST" action="/certificates?tab=status" class="u-inline cert-form">
                                <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                                <input type="hidden" name="action" value="renew_test">
                                <button type="submit" class="btn btn-secondary"><i class="fas fa-vial"></i> <?php echo t('certificates.btn_renew_test'); ?></button>
                            </form>
                            <form method="POST" action="/certificates?tab=status" class="u-inline cert-form" data-confirm="<?php echo h(t('certificates.confirm_renew')); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                                <input type="hidden" name="action" value="renew">
                                <button type="submit" class="btn btn-primary"><i class="fas fa-rotate"></i> <?php echo t('certificates.btn_renew'); ?></button>
                            </form>
                        </div>
                    <?php else: ?>
                        <?php
                        $selValMethod = ($val_method ?? 'http01') === 'dns_cloudflare' ? 'dns_cloudflare' : 'http01';
                        $selWildcard = !empty($cf_wildcard);
                        $selEmail = (string) ($email ?? '');
                        ?>
                        <form method="POST" action="/certificates?tab=status" class="cert-form" autocomplete="off">
                            <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">

                            <div class="form-group u-maxw-520 u-mb-14">
                                <label class="form-label"><?php echo t('certificates.field_validation_method'); ?></label>
                                <div class="u-d-flex u-gap-16 u-mt-6">
                                    <label class="u-check-label u-fs-12 u-pointer">
                                        <input type="radio" name="validation_method" value="http01" <?php echo $selValMethod === 'http01' ? 'checked' : ''; ?> onchange="toggleValMethod(this.value)">
                                        <strong>HTTP-01</strong> (<?php echo t('certificates.val_http01_desc'); ?>)
                                    </label>
                                    <label class="u-check-label u-fs-12 u-pointer">
                                        <input type="radio" name="validation_method" value="dns_cloudflare" <?php echo $selValMethod === 'dns_cloudflare' ? 'checked' : ''; ?> onchange="toggleValMethod(this.value)">
                                        <strong>DNS-01 Cloudflare</strong> (<?php echo t('certificates.val_dns_cloudflare_desc'); ?>)
                                    </label>
                                </div>
                            </div>

                            <div id="cfDnsFields" style="display: <?php echo $selValMethod === 'dns_cloudflare' ? 'block' : 'none'; ?>; background: var(--bg-surface, #f8fafc); border: 1px solid var(--border-color, #e2e8f0); border-radius: 6px; padding: 14px; margin-bottom: 16px; max-width: 520px;">
                                <div class="form-group u-mb-12">
                                    <label class="form-label"><?php echo t('certificates.field_cf_token'); ?> <span class="u-danger">*</span></label>
                                    <input type="password" name="cf_api_token" id="cfApiTokenInput" class="form-control" placeholder="<?php echo !empty($st['cf_configured']) ? '•••••••• (Saved on server)' : 'Cloudflare API Token'; ?>" autocomplete="new-password">
                                    <div class="u-hint"><?php echo t('certificates.cf_token_hint'); ?></div>
                                </div>
                                <label class="u-check-label u-fs-12" style="display: block;">
                                    <input type="checkbox" name="cf_wildcard" value="1" class="u-accent" <?php echo $selWildcard ? 'checked' : ''; ?>>
                                    <?php echo sprintf(t('certificates.cf_wildcard_label'), h($domain)); ?>
                                </label>
                            </div>

                            <div class="form-group u-maxw-520">
                                <label class="form-label"><?php echo t('certificates.field_email'); ?></label>
                                <input type="email" name="email" class="form-control" value="<?php echo h($selEmail); ?>" placeholder="admin@<?php echo h($domain); ?>">
                                <div class="u-hint"><?php echo t('certificates.email_hint'); ?></div>
                            </div>

                            <div class="u-flex-gap u-wrap">
                                <button type="submit" name="action" value="le_test" class="btn btn-secondary"><i class="fas fa-vial"></i> <?php echo t('certificates.btn_le_test'); ?></button>
                                <button type="submit" name="action" value="le_issue" class="btn btn-primary" data-confirm="<?php echo h(t('certificates.confirm_switch')); ?>"><i class="fas fa-certificate"></i> <?php echo t('certificates.btn_le_issue'); ?></button>
                            </div>
                        </form>
                        <script>
                        function toggleValMethod(m) {
                            var el = document.getElementById('cfDnsFields');
                            if (el) {
                                el.style.display = (m === 'dns_cloudflare') ? 'block' : 'none';
                            }
                        }
                        </script>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div data-tab-pane="custom"<?php echo $activeCertTab === 'custom' ? '' : ' hidden'; ?>>
        <form method="POST" action="/certificates?tab=custom" enctype="multipart/form-data" class="cert-form u-p-16-20" autocomplete="off" data-confirm="<?php echo h(t('certificates.confirm_switch')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
            <input type="hidden" name="action" value="upload">
            <div class="u-grid-2">
                <div>
                    <div class="u-strong u-mb-10"><?php echo t('certificates.upload_pem'); ?> <?php echo uiHint(t('certificates.upload_text')); ?></div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('certificates.field_cert_file'); ?></label>
                        <input type="file" name="cert" class="form-control" accept=".pem,.crt,.cer">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('certificates.field_chain_file'); ?></label>
                        <input type="file" name="chain" class="form-control" accept=".pem,.crt,.cer">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('certificates.field_key_file'); ?></label>
                        <input type="file" name="key" class="form-control" accept=".pem,.key">
                    </div>
                </div>
                <div>
                    <div class="u-strong u-mb-10"><?php echo t('certificates.upload_pfx'); ?></div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('certificates.field_pfx_file'); ?></label>
                        <input type="file" name="pfx" class="form-control" accept=".pfx,.p12">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('certificates.field_password'); ?></label>
                        <input type="password" name="password" class="form-control" autocomplete="new-password">
                        <div class="u-hint"><?php echo t('certificates.password_hint'); ?></div>
                    </div>
                </div>
            </div>
            <label class="u-check-label u-fs-12 u-mb-10" style="display: block;">
                <input type="checkbox" name="allow_mismatch" value="1" class="u-accent"> <?php echo sprintf(t('certificates.allow_mismatch'), h($domain)); ?>
            </label>
            <button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> <?php echo t('certificates.btn_upload'); ?></button>
        </form>

        <?php if ($st['mode'] !== 'selfsigned'): ?>
        <div class="u-p-16-20 u-border-top-1-solid-border-color">
            <h4 class="u-fs-14 u-fw-700 u-m-0-0-8"><i class="fas fa-rotate-left u-primary"></i> <?php echo t('certificates.selfsigned_title'); ?> <?php echo uiHint(t('certificates.selfsigned_text')); ?></h4>
            <form method="POST" action="/certificates?tab=custom" class="cert-form" data-confirm="<?php echo h(t('certificates.confirm_selfsigned')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                <input type="hidden" name="action" value="selfsigned">
                <button type="submit" class="btn btn-warning"><i class="fas fa-rotate-left"></i> <?php echo t('certificates.btn_selfsigned'); ?></button>
            </form>
        </div>
        <?php endif; ?>
    </div>

    <div data-tab-pane="pqc"<?php echo $activeCertTab === 'pqc' ? '' : ' hidden'; ?>>
        <div class="u-p-16-20">
            <div class="u-flex-gap u-wrap u-ai-center u-mb-16">
                <?php echo uiHint(t('pqc.card_intro')); ?>
                <span class="badge <?php echo !empty($pqc['pq_kem_supported']) ? 'badge-success' : 'badge-secondary'; ?>">
                    <?php echo t('pqc.cap_openssl'); ?>:
                    <?php echo !empty($pqc['pq_kem_supported']) ? h(implode(', ', (array) ($pqc['supported_pq_groups'] ?? []))) : t('pqc.cap_unavailable'); ?>
                    <?php if (!empty($pqc['openssl_version'])): ?>(<?php echo h((string) $pqc['openssl_version']); ?>)<?php endif; ?>
                </span>
                <span class="badge <?php echo !empty($pqc['nginx_preread_present']) ? 'badge-success' : 'badge-secondary'; ?>">
                    <?php echo t('pqc.cap_nginx_preread'); ?>: <?php echo !empty($pqc['nginx_preread_present']) ? t('pqc.state_active') : t('pqc.state_default'); ?>
                </span>
                <?php $ageCap = (array) ($pqc['age'] ?? []); ?>
                <span class="badge <?php echo !empty($ageCap['pq_supported']) ? 'badge-success' : 'badge-info'; ?>">
                    <?php echo t('pqc.cap_age'); ?>: <?php echo h((string) ($ageCap['scheme'] ?? 'X25519')); ?>
                    <?php if (!empty($ageCap['version'])): ?>(<?php echo h((string) $ageCap['version']); ?>)<?php endif; ?>
                </span>
                <?php $turnsTls13 = !empty($pqc['turns_tls13_supported']); ?>
                <span class="badge <?php echo $turnsTls13 ? 'badge-success' : 'badge-info'; ?>">
                    <?php echo t('pqc.cap_turns'); ?>: <?php echo $turnsTls13 ? t('pqc.turns_tls13_ready') : t('pqc.turns_tls12_max'); ?>
                </span>
                <?php if (!empty($pqc['turns_has_ec_curve_name'])): ?>
                    <span class="badge badge-danger"><?php echo t('pqc.warn_turn_ec_curve'); ?></span>
                <?php endif; ?>
            </div>

            <form method="POST" action="/certificates?tab=pqc" class="cert-form u-mb-16" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                <input type="hidden" name="action" value="tls_policy">
                <div class="u-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="pqc_web_policy"><?php echo t('pqc.field_web_policy'); ?></label>
                        <select name="web_tls_policy" id="pqc_web_policy" class="form-control">
                            <option value="hybrid" <?php echo (($pqc['web_mode'] ?? 'hybrid') === 'hybrid') ? 'selected' : ''; ?>><?php echo t('pqc.web_mode_hybrid'); ?></option>
                            <option value="strict_tls13" <?php echo (($pqc['web_mode'] ?? '') === 'strict_tls13') ? 'selected' : ''; ?>><?php echo t('pqc.web_mode_strict_tls13'); ?></option>
                            <option value="classical" <?php echo (($pqc['web_mode'] ?? '') === 'classical') ? 'selected' : ''; ?>><?php echo t('pqc.web_mode_classical'); ?></option>
                        </select>
                        <div class="u-hint"><?php echo t('pqc.web_policy_help'); ?></div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pqc_turns_policy"><?php echo t('pqc.field_turns_policy'); ?></label>
                        <select name="turns_tls_policy" id="pqc_turns_policy" class="form-control">
                            <option value="default" <?php echo (($pqc['turns_mode'] ?? 'default') === 'default') ? 'selected' : ''; ?>><?php echo t('pqc.turns_mode_default'); ?></option>
                            <option value="tls13_only" <?php echo (($pqc['turns_mode'] ?? '') === 'tls13_only') ? 'selected' : ''; ?> <?php echo !$turnsTls13 ? 'disabled' : ''; ?>>
                                <?php echo $turnsTls13 ? t('pqc.turns_mode_tls13_only') : t('pqc.turns_mode_tls13_only_unavailable'); ?>
                            </option>
                        </select>
                        <div class="u-hint"><?php echo t('pqc.turns_policy_help'); ?></div>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('pqc.btn_apply'); ?></button>
            </form>

            <form method="POST" action="/certificates?tab=pqc" class="cert-form u-flex-gap u-wrap u-ai-flex-end" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf_token); ?>">
                <input type="hidden" name="action" value="tls_probe">
                <div class="form-group u-m-0">
                    <label class="form-label" for="pqc_probe_target"><?php echo t('pqc.field_probe_target'); ?></label>
                    <select name="probe_target" id="pqc_probe_target" class="form-control">
                        <option value="web" <?php echo ($probe_target ?? 'web') === 'web' ? 'selected' : ''; ?>><?php echo t('pqc.probe_web'); ?></option>
                        <option value="turns" <?php echo ($probe_target ?? '') === 'turns' ? 'selected' : ''; ?>><?php echo t('pqc.probe_turns'); ?></option>
                        <option value="coturn" <?php echo ($probe_target ?? '') === 'coturn' ? 'selected' : ''; ?>><?php echo t('pqc.probe_coturn'); ?></option>
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary"><i class="fas fa-stethoscope"></i> <?php echo t('pqc.btn_probe'); ?></button>
            </form>

            <?php if (!empty($probe_result) && is_array($probe_result)): ?>
                <div class="u-mt-12">
                    <?php echo uiTableOpen([]); ?>
                        <tr><td class="u-muted u-w-220"><?php echo t('pqc.probe_endpoint'); ?></td><td class="u-mono u-fs-12"><?php echo h(($probe_result['host'] ?? '127.0.0.1') . ':' . (int) ($probe_result['port'] ?? 0)); ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('pqc.probe_protocol'); ?></td><td><?php echo h((string) ($probe_result['protocol'] ?: '—')); ?></td></tr>
                        <tr><td class="u-muted"><?php echo t('pqc.probe_cipher'); ?></td><td class="u-mono u-fs-12"><?php echo h((string) ($probe_result['cipher'] ?: '—')); ?></td></tr>
                        <tr>
                            <td class="u-muted"><?php echo t('pqc.probe_group'); ?></td>
                            <td>
                                <span class="u-mono u-fs-12"><?php echo h((string) ($probe_result['group'] ?: '—')); ?></span>
                                <?php if (!empty($probe_result['ok'])): ?>
                                    <span class="badge <?php echo !empty($probe_result['pq_negotiated']) ? 'badge-success' : 'badge-secondary'; ?> u-fs-11 u-ml-8">
                                        <?php echo !empty($probe_result['pq_negotiated']) ? t('pqc.probe_badge_pq') : t('pqc.probe_badge_classical'); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php echo uiTableClose(); ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>window.CERTIFICATES_WORKING = <?php echo json_encode(t('certificates.working')); ?>;</script>
<script src="<?php echo asset('/assets/js/certificates.js'); ?>"></script>
