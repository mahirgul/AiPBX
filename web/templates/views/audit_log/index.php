<?php
$allowedTabs = ['audit', 'logins'];
$requestedTab = (string) ($_GET['tab'] ?? '');
if ($requestedTab === '' && ($login_status_filter !== '' || $login_search_query !== '')) {
    $requestedTab = 'logins';
}
$activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'audit';
$resolveAuditDomainLabel = static fn(string $d): string => match ($d) {
    'privacy'            => t('sidebar.item_privacy', $d),
    'security'           => t('sidebar.group_security', $d),
    'fail2ban'           => t('roles.module_fail2ban', $d),
    'plugins'            => t('sidebar.item_plugins', $d),
    'users'              => t('sidebar.item_system_users', $d),
    'system'             => t('sidebar.group_system', $d),
    'settings'           => t('sidebar.group_system', $d),
    'asterisk'           => t('roles.module_asterisk_settings', $d),
    'asterisk_settings'  => t('roles.module_asterisk_settings', $d),
    'pbx'                => t('sidebar.group_pbx', $d),
    'call_center'        => t('sidebar.group_cc', $d),
    'cc_board'           => t('roles.module_cc_board', $d),
    'my_phone'           => t('roles.module_my_phone', $d),
    'fax'                => t('sidebar.group_fax', $d),
    'reports'            => t('sidebar.item_cdr_reports', $d),
    'call_quality'       => t('roles.module_call_quality', $d),
    'api_keys'           => t('roles.module_api_keys', $d),
    'webhooks'           => t('roles.module_webhooks', $d),
    'integrations'       => t('roles.module_connections', $d),
    'external_dbs'       => t('roles.module_external_dbs', $d),
    'directory_sync'     => t('roles.module_directory_sync', $d),
    'scheduled_tasks'    => t('roles.module_scheduled_tasks', $d),
    'google_integration' => t('roles.module_google_integration', $d),
    'backup'             => t('roles.module_backup', $d),
    'ha'                 => t('roles.module_high_availability', $d),
    'health'             => t('roles.module_health', $d),
    'network'            => t('sidebar.group_network', $d),
    'network_settings'   => t('sidebar.item_network_settings', $d),
    'ai_voicemail'       => t('roles.module_ai_voicemail', $d),
    'ai_agents'          => t('roles.module_builtin_ai_agent', $d),
    'ai_settings'        => t('sidebar.group_ai_settings', $d),
    'ai-engineer'        => t('pending_sync.domain_ai_engineer', 'AI Engineer'),
    default              => t('pending_sync.domain_' . $d, $d),
};
?>
<div class="card tabbed-page" id="auditLogCard">
    <?php echo uiPageHeader('fa-shield-alt', t('audit_log.title'), 'auditHelpBox'); ?>

    <?php echo uiHelpBoxOpen('auditHelpBox', t('audit_log.help_title')); ?>
        <?php echo t('audit_log.help_body'); ?>
    <?php echo uiHelpBoxClose(); ?>

    <?php echo uiTabs([
        'audit'  => ['label' => t('audit_log.title'), 'icon' => 'fa-shield-alt'],
        'logins' => ['label' => t('audit_log.header_title_logins'), 'icon' => 'fa-door-open'],
    ], $activeTab); ?>

    <div data-tab-pane="audit"<?php echo $activeTab !== 'audit' ? ' hidden' : ''; ?>>
        <form method="GET" autocomplete="off" class="u-d-flex u-gap-12 u-mb-20 u-wrap u-ai-center">
            <input type="hidden" name="tab" value="audit">
            <input type="hidden" name="login_status" value="<?php echo htmlspecialchars($login_status_filter); ?>">
            <input type="hidden" name="login_search" value="<?php echo htmlspecialchars($login_search_query); ?>">
            <select name="date_range" class="form-control form-control-sm u-w-auto">
                <option value="today" <?php echo $date_filter === 'today' ? 'selected' : ''; ?>><?php echo t('queue_logs.range_today'); ?></option>
                <option value="yesterday" <?php echo $date_filter === 'yesterday' ? 'selected' : ''; ?>><?php echo t('queue_logs.range_yesterday'); ?></option>
                <option value="week" <?php echo $date_filter === 'week' ? 'selected' : ''; ?>><?php echo t('queue_logs.range_week'); ?></option>
                <option value="month" <?php echo $date_filter === 'month' ? 'selected' : ''; ?>><?php echo t('queue_logs.range_month'); ?></option>
                <option value="all" <?php echo $date_filter === 'all' ? 'selected' : ''; ?>><?php echo t('audit_log.range_all'); ?></option>
            </select>

            <select name="domain" class="form-control form-control-sm u-w-auto">
                <option value=""><?php echo t('audit_log.all_domains'); ?></option>
                <?php foreach (array_keys($domain_map) as $d): ?>
                    <option value="<?php echo htmlspecialchars($d); ?>" <?php echo $domain_filter === $d ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($resolveAuditDomainLabel((string)$d)); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="action" class="form-control form-control-sm u-w-auto">
                <option value=""><?php echo t('audit_log.all_actions'); ?></option>
                <option value="create" <?php echo $action_filter === 'create' ? 'selected' : ''; ?>><?php echo t('pending_sync.action_create'); ?></option>
                <option value="update" <?php echo $action_filter === 'update' ? 'selected' : ''; ?>><?php echo t('pending_sync.action_update'); ?></option>
                <option value="delete" <?php echo $action_filter === 'delete' ? 'selected' : ''; ?>><?php echo t('pending_sync.action_delete'); ?></option>
                <option value="apply" <?php echo $action_filter === 'apply' ? 'selected' : ''; ?>><?php echo t('audit_log.action_apply'); ?></option>
                <option value="apply_failed" <?php echo $action_filter === 'apply_failed' ? 'selected' : ''; ?>><?php echo t('audit_log.action_apply_failed'); ?></option>
                <option value="reload" <?php echo $action_filter === 'reload' ? 'selected' : ''; ?>><?php echo t('audit_log.action_reload'); ?></option>
                <option value="restart" <?php echo $action_filter === 'restart' ? 'selected' : ''; ?>><?php echo t('audit_log.action_restart'); ?></option>
                <option value="reload_failed" <?php echo $action_filter === 'reload_failed' ? 'selected' : ''; ?>><?php echo t('audit_log.action_reload_failed'); ?></option>
                <option value="restart_failed" <?php echo $action_filter === 'restart_failed' ? 'selected' : ''; ?>><?php echo t('audit_log.action_restart_failed'); ?></option>
                <option value="login" <?php echo $action_filter === 'login' ? 'selected' : ''; ?>><?php echo t('audit_log.action_login'); ?></option>
                <option value="passkey_login" <?php echo $action_filter === 'passkey_login' ? 'selected' : ''; ?>><?php echo t('audit_log.action_passkey_login'); ?></option>
                <option value="passkey_register" <?php echo $action_filter === 'passkey_register' ? 'selected' : ''; ?>><?php echo t('audit_log.action_passkey_register'); ?></option>
                <option value="passkey_delete" <?php echo $action_filter === 'passkey_delete' ? 'selected' : ''; ?>><?php echo t('audit_log.action_passkey_delete'); ?></option>
                <option value="two_factor_login" <?php echo $action_filter === 'two_factor_login' ? 'selected' : ''; ?>><?php echo t('audit_log.action_two_factor_login'); ?></option>
                <option value="two_factor_enable" <?php echo $action_filter === 'two_factor_enable' ? 'selected' : ''; ?>><?php echo t('audit_log.action_two_factor_enable'); ?></option>
                <option value="two_factor_disable" <?php echo $action_filter === 'two_factor_disable' ? 'selected' : ''; ?>><?php echo t('audit_log.action_two_factor_disable'); ?></option>
                <option value="google_login" <?php echo $action_filter === 'google_login' ? 'selected' : ''; ?>><?php echo t('audit_log.action_google_login'); ?></option>
                <option value="oidc_login" <?php echo $action_filter === 'oidc_login' ? 'selected' : ''; ?>><?php echo t('audit_log.action_oidc_login'); ?></option>
                <option value="password_change" <?php echo $action_filter === 'password_change' ? 'selected' : ''; ?>><?php echo t('audit_log.action_password_change'); ?></option>
                <option value="password_reset" <?php echo $action_filter === 'password_reset' ? 'selected' : ''; ?>><?php echo t('audit_log.action_password_reset'); ?></option>
                <option value="mail_sent" <?php echo $action_filter === 'mail_sent' ? 'selected' : ''; ?>><?php echo t('audit_log.action_mail_sent'); ?></option>
                <option value="download" <?php echo $action_filter === 'download' ? 'selected' : ''; ?>><?php echo t('audit_log.action_download'); ?></option>
                <option value="install" <?php echo $action_filter === 'install' ? 'selected' : ''; ?>><?php echo t('audit_log.action_install'); ?></option>
                <option value="restore" <?php echo $action_filter === 'restore' ? 'selected' : ''; ?>><?php echo t('audit_log.action_restore'); ?></option>
                <option value="sync" <?php echo $action_filter === 'sync' ? 'selected' : ''; ?>><?php echo t('audit_log.action_sync'); ?></option>
                <option value="unban" <?php echo $action_filter === 'unban' ? 'selected' : ''; ?>><?php echo t('audit_log.action_unban'); ?></option>
                <option value="security" <?php echo $action_filter === 'security' ? 'selected' : ''; ?>><?php echo t('audit_log.action_security'); ?></option>
                <option value="error" <?php echo $action_filter === 'error' ? 'selected' : ''; ?>><?php echo t('audit_log.action_error'); ?></option>
            </select>

            <select name="user" class="form-control form-control-sm u-w-auto">
                <option value=""><?php echo t('audit_log.all_users'); ?></option>
                <?php foreach ($user_map as $uid => $uname): ?>
                    <option value="<?php echo htmlspecialchars((string)$uid); ?>" <?php echo $user_filter === (string)$uid ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($uname); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="u-relative u-maxw-220">
                <i class="fas fa-search u-pos-absolute u-left-10 u-top-50pc u-transform-translatey-50pc u-muted u-fs-12 u-pointer-events-none"></i>
                <input type="text" name="search" class="form-control form-control-sm u-pl-28" placeholder="<?php echo t('audit_log.search_placeholder'); ?>" value="<?php echo htmlspecialchars($search_query); ?>">
            </div>

            <button type="submit" class="btn btn-icon btn-primary btn-sm" data-tip="<?php echo h(t('queue_logs.filter_tooltip')); ?>" aria-label="<?php echo h(t('queue_logs.filter_tooltip')); ?>"><i class="fas fa-filter" aria-hidden="true"></i></button>
        </form>

        <?php echo uiTableOpen([
            t('audit_log.col_date'),
            t('audit_log.col_user'),
            t('audit_log.col_domain'),
            t('audit_log.col_action'),
            t('audit_log.col_change'),
            ['label' => t('audit_log.col_ip'), 'class' => 'col-hide-mobile'],
        ]); ?>
            <?php if (empty($logs)): ?>
                <?php echo uiTableEmptyRow(6, t('audit_log.empty'), 'fa-search-minus'); ?>
            <?php else: ?>
                <?php
                    $auditActionBadgeMap = [
                        'create' => 'success', 'update' => 'warning', 'delete' => 'danger',
                        'apply' => 'primary', 'apply_failed' => 'danger', 'reload' => 'info',
                        'restart' => 'danger', 'reload_failed' => 'danger', 'restart_failed' => 'danger',
                        'login' => 'success', 'passkey_login' => 'success', 'passkey_register' => 'success',
                        'two_factor_login' => 'success', 'two_factor_enable' => 'success',
                        'google_login' => 'success', 'google_mobile_login' => 'success', 'oidc_login' => 'success',
                        'login_failed' => 'danger', 'security' => 'danger', 'error' => 'danger',
                        'password_change' => 'warning', 'password_reset' => 'warning', 'passkey_delete' => 'warning',
                        'two_factor_disable' => 'warning', 'unban' => 'warning',
                        'restore' => 'warning', 'deactivate' => 'warning', 'hand_edit' => 'warning',
                        'install' => 'primary', 'sync' => 'info', 'mail_sent' => 'info', 'download' => 'info',
                    ];
                    $auditActionLabelMap = [
                        'create' => t('pending_sync.action_create'),
                        'update' => t('pending_sync.action_update'),
                        'delete' => t('pending_sync.action_delete'),
                        'apply' => t('audit_log.action_apply'),
                        'apply_failed' => t('audit_log.action_apply_failed'),
                        'reload' => t('audit_log.action_reload'),
                        'restart' => t('audit_log.action_restart'),
                        'reload_failed' => t('audit_log.action_reload_failed'),
                        'restart_failed' => t('audit_log.action_restart_failed'),
                    ];
                ?>
                <?php foreach ($logs as $log): ?>
                    <tr>
                        <td class="u-nowrap u-fs-12 u-muted"><?php echo htmlspecialchars(formatDateTime($log['created_at'], true)); ?></td>
                        <td><?php echo htmlspecialchars($log['username'] ?? t('pending_sync.unknown_user')); ?></td>
                        <td>
                            <?php if (!empty($log['effective_domain'])): ?>
                                <span class="badge badge-info"><?php echo htmlspecialchars($resolveAuditDomainLabel((string)$log['effective_domain'])); ?></span>
                            <?php else: ?>
                                <span class="u-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo uiStatusBadge($log['action'], $auditActionBadgeMap, 'info', $auditActionLabelMap[$log['action']] ?? t('audit_log.action_' . $log['action'], $log['action'])); ?></td>
                        <td><?php echo htmlspecialchars($log['entity_label']); ?></td>
                        <td class="col-hide-mobile u-mono u-fs-12 u-muted"><?php echo htmlspecialchars($log['ip_address'] ?? '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php echo uiTableClose(); ?>
    </div>

    <div data-tab-pane="logins"<?php echo $activeTab !== 'logins' ? ' hidden' : ''; ?>>
        <form method="GET" autocomplete="off" class="u-d-flex u-gap-12 u-mb-20 u-wrap u-ai-center">
            <input type="hidden" name="tab" value="logins">
            <input type="hidden" name="date_range" value="<?php echo htmlspecialchars($date_filter); ?>">
            <input type="hidden" name="domain" value="<?php echo htmlspecialchars($domain_filter); ?>">
            <input type="hidden" name="action" value="<?php echo htmlspecialchars($action_filter); ?>">
            <input type="hidden" name="user" value="<?php echo htmlspecialchars($user_filter); ?>">
            <input type="hidden" name="search" value="<?php echo htmlspecialchars($search_query); ?>">

            <select name="login_status" class="form-control form-control-sm u-w-auto">
                <option value=""><?php echo t('audit_log.all_statuses'); ?></option>
                <option value="SUCCESS" <?php echo $login_status_filter === 'SUCCESS' ? 'selected' : ''; ?>><?php echo t('audit_log.login_success'); ?></option>
                <option value="FAILED" <?php echo $login_status_filter === 'FAILED' ? 'selected' : ''; ?>><?php echo t('audit_log.login_failed'); ?></option>
                <option value="RESET_REQ" <?php echo $login_status_filter === 'RESET_REQ' ? 'selected' : ''; ?>><?php echo t('audit_log.login_reset_request'); ?></option>
            </select>

            <div class="u-relative u-maxw-220">
                <i class="fas fa-search u-pos-absolute u-left-10 u-top-50pc u-transform-translatey-50pc u-muted u-fs-12 u-pointer-events-none"></i>
                <input type="text" name="login_search" class="form-control form-control-sm u-pl-28" placeholder="<?php echo t('audit_log.login_search_placeholder'); ?>" value="<?php echo htmlspecialchars($login_search_query); ?>">
            </div>

            <button type="submit" class="btn btn-icon btn-primary btn-sm" data-tip="<?php echo h(t('queue_logs.filter_tooltip')); ?>" aria-label="<?php echo h(t('queue_logs.filter_tooltip')); ?>"><i class="fas fa-filter" aria-hidden="true"></i></button>
        </form>

        <?php echo uiTableOpen([
            t('audit_log.col_date'),
            t('audit_log.col_username'),
            t('audit_log.col_status'),
            ['label' => t('audit_log.col_ip'), 'class' => 'col-hide-mobile'],
            ['label' => t('audit_log.col_user_agent'), 'class' => 'col-hide-mobile'],
        ]); ?>
            <?php if (empty($login_attempts)): ?>
                <?php echo uiTableEmptyRow(5, t('audit_log.empty'), 'fa-search-minus'); ?>
            <?php else: ?>
                <?php $loginBadgeMap = ['SUCCESS' => 'success', 'FAILED' => 'danger', 'RESET_REQ' => 'info']; ?>
                <?php foreach ($login_attempts as $la): ?>
                    <tr>
                        <td class="u-nowrap u-fs-12 u-muted"><?php echo htmlspecialchars(formatDateTime($la['created_at'], true)); ?></td>
                        <td><?php echo htmlspecialchars($la['username']); ?></td>
                        <td><?php echo uiStatusBadge($la['status'], $loginBadgeMap, 'info', ['SUCCESS' => t('audit_log.login_success'), 'RESET_REQ' => t('audit_log.login_reset_request')][$la['status']] ?? t('audit_log.login_failed')); ?></td>
                        <td class="col-hide-mobile u-mono u-fs-12 u-muted"><?php echo htmlspecialchars($la['ip_address']); ?></td>
                        <td class="col-hide-mobile u-fs-11 u-muted u-maxw-260 u-of-hidden u-text-overflow-ellipsis u-nowrap" data-tip="<?php echo h($la['user_agent'] ?? ''); ?>"><?php echo htmlspecialchars($la['user_agent'] ?? '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php echo uiTableClose(); ?>
    </div>
</div>
<script>
(function () {
    const card = document.getElementById('auditLogCard');
    if (!card) return;
    card.addEventListener('tabchange', function (e) {
        const key = String(e.detail || 'audit');
        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            window.history.replaceState({ url: url.pathname + url.search }, '', url.pathname + url.search);
        }
    });
})();
</script>
