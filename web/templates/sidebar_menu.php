<?php
/**
 * Sidebar menu definition, rendered by templates/sidebar.php.
 *
 * Group:  id, icon (full class list), icon_style?, label, items,
 *         open_on? (extra pages that open the group without an item of their own)
 * Item:   href, icon, icon_style?, label, title? (tooltip, defaults to label),
 *         show (bool), pages (basenames that mark it active), uri? (request-URI
 *         part that also marks it active), experimental? (shows the Experimental badge)
 * label/title: a translation key, or [key, default].
 *
 * A group is shown when at least one of its items is shown, and opened when
 * one of its items (or an open_on page) is active.
 *
 * Expects $role and $user (set by app_header.php).
 */
$can = fn(string $module) => hasModulePermission($module, 'view');
$isAdmin = userHasRole('admin');

// The call-center board is also open to queue supervisors without the
// cc_board permission.
$canSuperviseQueues = !empty($user['can_view_queue_monitor'])
    || $can('queue_monitor')
    || CcBoardRepository::supervisesAnyQueue((string) ($user['extension'] ?? ''));

require_once dirname(__DIR__) . '/src/core/PluginManager.php';
$pluginOn = fn(string $slug) => PluginManager::isEnabled($slug);

return [
    [
        'id' => 'dashboard', 'section' => 'ops', 'icon' => 'fas fa-chart-pie u-primary', 'label' => 'sidebar.group_dashboard',
        'open_on' => ['index.php'],
        'items' => [
            ['href' => '/assistant', 'icon' => 'fas fa-wand-magic-sparkles', 'label' => 'sidebar.item_assistant', 'show' => $can('assistant') && $pluginOn('pbx-assistant'), 'pages' => ['assistant.php'], 'experimental' => true],
            ['href' => '/dashboard', 'icon' => 'fas fa-tachometer-alt', 'label' => 'sidebar.item_dashboard_overview', 'show' => $can('dashboard'), 'pages' => ['dashboard.php']],
            ['href' => '/my-phone', 'icon' => 'fas fa-phone-volume', 'label' => 'sidebar.item_my_phone', 'show' => $can('my_phone'), 'pages' => [], 'uri' => '/my-phone'],
            ['href' => '/contacts', 'icon' => 'fas fa-star', 'label' => 'sidebar.item_contacts', 'show' => $can('my_phone'), 'pages' => ['contacts.php'], 'uri' => '/contacts'],
            ['href' => '/reminders', 'icon' => 'fas fa-bell', 'label' => 'sidebar.item_reminders', 'show' => $can('my_phone'), 'pages' => ['reminders.php'], 'uri' => '/reminders'],
            ['href' => '/chat', 'icon' => 'fas fa-comments', 'label' => 'sidebar.item_chat', 'show' => $can('chat'), 'pages' => ['chat.php']],
            ['href' => '/meetings', 'icon' => 'fas fa-video', 'label' => 'sidebar.item_meetings', 'show' => $can('meetings'), 'pages' => ['meetings.php'], 'uri' => '/meetings'],
            ['href' => '/cdr-reports', 'icon' => 'fas fa-file-audio', 'label' => 'sidebar.item_cdr_reports', 'show' => $can('cdr_reports') || $can('cc_reports'), 'pages' => ['cdr_reports.php', 'reports.php']],
            ['href' => '/phonebook', 'icon' => 'fas fa-address-book', 'label' => 'sidebar.item_phonebook', 'show' => $can('phonebook'), 'pages' => ['phonebook.php']],
            ...PluginManager::userSidebarItems((array) ($user ?? [])),
        ],
    ],
    [
        'id' => 'admin', 'section' => 'settings', 'icon' => 'fas fa-user-shield u-warning', 'label' => 'sidebar.group_system',
        'items' => [
            ['href' => '/system-users', 'icon' => 'fas fa-users-cog', 'label' => 'sidebar.item_system_users', 'show' => $can('system_users'), 'pages' => ['system_users.php']],
            ['href' => '/roles', 'icon' => 'fas fa-user-shield', 'label' => 'sidebar.item_roles', 'show' => $can('roles'), 'pages' => ['roles.php']],
            ['href' => '/brand-settings', 'icon' => 'fas fa-palette', 'label' => 'sidebar.item_brand_settings', 'show' => $can('brand_settings'), 'pages' => ['brand_settings.php']],
            ['href' => '/push-settings', 'icon' => 'fas fa-bell', 'label' => 'sidebar.item_push_settings', 'show' => $can('push_settings'), 'pages' => ['push_settings.php']],
            ['href' => '/mail-settings', 'icon' => 'fas fa-envelope-open-text', 'label' => 'sidebar.item_mail_settings', 'show' => $can('mail_settings'), 'pages' => ['mail_settings.php']],
            ['href' => '/file-storage', 'icon' => 'fas fa-hard-drive', 'label' => 'sidebar.item_file_storage', 'show' => $can('file_storage'), 'pages' => ['file_storage.php']],
            ['href' => '/pending-sync', 'icon' => 'fas fa-cloud-upload-alt', 'label' => 'sidebar.item_pending_sync', 'show' => $can('pending_sync'), 'pages' => ['pending_sync.php']],
            ['href' => '/backup', 'icon' => 'fas fa-box-archive', 'label' => 'sidebar.item_backup', 'show' => $isAdmin, 'pages' => ['backup.php']],
            ['href' => '/high-availability', 'icon' => 'fas fa-clone', 'label' => 'sidebar.item_high_availability', 'show' => $isAdmin, 'pages' => ['high_availability.php']],
            ['href' => '/system-update', 'icon' => 'fas fa-cloud-arrow-down', 'label' => 'sidebar.item_system_update', 'show' => $isAdmin, 'pages' => ['system_update.php']],
            ['href' => '/scheduled-tasks', 'icon' => 'fas fa-calendar-check', 'label' => 'sidebar.item_scheduled_tasks', 'show' => $isAdmin, 'pages' => ['scheduled_tasks.php']],
            ['href' => '/agi-scripts', 'icon' => 'fas fa-terminal', 'label' => 'agi_scripts.title', 'show' => $isAdmin, 'pages' => ['agi_scripts.php']],
            ['href' => '/health', 'icon' => 'fas fa-heart-pulse', 'label' => 'sidebar.item_health', 'show' => $isAdmin, 'pages' => ['health.php']],
            ['href' => '/help', 'icon' => 'fas fa-book', 'label' => 'sidebar.item_help', 'show' => $isAdmin, 'pages' => ['help.php']],
        ],
    ],
    [
        'id' => 'trunks', 'section' => 'settings', 'icon' => 'fas fa-network-wired u-primary', 'label' => 'sidebar.group_trunks',
        'items' => [
            ['href' => '/trunks', 'icon' => 'fas fa-server', 'label' => 'sidebar.item_trunks', 'show' => $can('trunks'), 'pages' => ['trunks.php']],
            ['href' => $can('did_routes') ? '/did-routes' : '/outbound-routes', 'icon' => 'fas fa-route', 'label' => 'sidebar.item_routes', 'show' => $can('did_routes') || $can('outbound_routes'), 'pages' => ['did_routes.php', 'outbound_routes.php']],
            ['href' => '/blacklist', 'icon' => 'fas fa-ban', 'label' => 'sidebar.item_blacklist', 'show' => $can('did_routes'), 'pages' => ['blacklist.php']],
            ['href' => $can('did_routes') ? '/inbound-normalization' : '/dialplan-rules', 'icon' => 'fas fa-sliders-h', 'label' => 'sidebar.item_normalization', 'show' => $can('did_routes') || $can('outbound_routes'), 'pages' => ['inbound_normalization.php', 'dialplan_rules.php']],
            ['href' => '/dial-permissions', 'icon' => 'fas fa-shield-alt', 'label' => 'sidebar.item_dial_permissions', 'title' => 'sidebar.item_dial_permissions', 'show' => $can('dial_permissions'), 'pages' => ['dial_permissions.php'], 'uri' => '/dial-permissions'],
        ],
    ],
    [
        'id' => 'pbx', 'section' => 'settings', 'icon' => 'fas fa-phone-alt u-primary', 'label' => 'sidebar.group_pbx',
        'items' => [
            ['href' => '/asterisk-settings', 'icon' => 'fas fa-cogs', 'label' => 'sidebar.item_asterisk_settings', 'show' => $can('asterisk_settings'), 'pages' => ['asterisk_settings.php']],
            ['href' => '/transports', 'icon' => 'fas fa-route', 'label' => 'sidebar.item_transports', 'show' => $isAdmin, 'pages' => ['transports.php']],
            ['href' => '/extensions', 'icon' => 'fas fa-phone-square-alt', 'label' => 'sidebar.item_extensions', 'show' => $can('extensions'), 'pages' => ['extensions.php', 'users.php']],
            ['href' => '/ivrs', 'icon' => 'fas fa-microphone-alt', 'label' => 'sidebar.item_ivrs', 'show' => $can('ivrs'), 'pages' => ['ivrs.php']],
            ['href' => '/time-conditions', 'icon' => 'fas fa-clock', 'label' => 'sidebar.item_time_conditions', 'show' => $can('time_conditions'), 'pages' => ['time_conditions.php']],
            ['href' => '/ring-groups', 'icon' => 'fas fa-users', 'label' => 'sidebar.item_ring_groups', 'show' => $can('ring_groups'), 'pages' => ['ring_groups.php'], 'uri' => '/ring-groups'],
            ['href' => '/conferences', 'icon' => 'fas fa-users-rectangle', 'label' => 'sidebar.item_conferences', 'show' => $can('conferences'), 'pages' => ['conferences.php'], 'uri' => '/conferences'],
            ['href' => '/paging', 'icon' => 'fas fa-bullhorn', 'label' => 'sidebar.item_paging', 'show' => $isAdmin, 'pages' => ['paging.php'], 'uri' => '/paging'],
            ['href' => '/voicemail-blast', 'icon' => 'fas fa-voicemail', 'label' => 'sidebar.item_voicemail_blast', 'show' => $isAdmin, 'pages' => ['voicemail_blast.php'], 'uri' => '/voicemail-blast'],
            ['href' => '/boss-secretary', 'icon' => 'fas fa-user-tie', 'label' => 'sidebar.item_boss_secretary', 'show' => $can('boss_secretary'), 'pages' => ['boss_secretary.php'], 'uri' => '/boss-secretary'],
            ['href' => '/end-call', 'icon' => 'fas fa-phone-slash', 'label' => 'sidebar.item_end_call', 'show' => $can('end_call'), 'pages' => ['end_call.php']],
            ['href' => '/call-modifiers', 'icon' => 'fas fa-tags', 'label' => 'sidebar.item_call_modifiers', 'show' => $isAdmin, 'pages' => ['call_modifiers.php']],
            ['href' => '/parking', 'icon' => 'fas fa-parking', 'label' => 'sidebar.item_parking', 'show' => $isAdmin, 'pages' => ['parking.php']],
            ['href' => '/sounds', 'icon' => 'fas fa-music', 'label' => 'sidebar.item_sounds', 'show' => $can('sounds'), 'pages' => ['sounds.php']],
            ['href' => '/feature-codes', 'icon' => 'fas fa-hashtag', 'label' => 'sidebar.item_feature_codes', 'title' => 'sidebar.item_feature_codes_tooltip', 'show' => $can('feature_codes'), 'pages' => ['feature_codes.php']],
            ['href' => '/feature-codes-status', 'icon' => 'fas fa-list-check', 'label' => 'sidebar.item_feature_codes_status', 'show' => $can('feature_codes'), 'pages' => ['feature_codes_status.php']],
            ['href' => '/custom-dialplan', 'icon' => 'fas fa-code', 'label' => 'sidebar.item_custom_dialplan', 'show' => $can('custom_dialplan'), 'pages' => ['custom_dialplan.php'], 'uri' => '/custom-dialplan'],
            ['href' => '/custom-configs', 'icon' => 'fas fa-file-code', 'label' => 'sidebar.item_custom_configs', 'show' => $isAdmin, 'pages' => ['custom_configs.php'], 'uri' => '/custom-configs'],
            ['href' => '/advanced-config', 'icon' => 'fas fa-sliders-h', 'label' => 'sidebar.item_advanced_config', 'show' => $can('advanced_config'), 'pages' => ['advanced_config.php'], 'uri' => '/advanced-config'],
        ],
    ],
    [
        // The address phones are given and how they find it (DHCP/TFTP/FTP); their
        // files and logs are under Provisioning, below.
        'id' => 'network', 'section' => 'settings', 'icon' => 'fas fa-ethernet u-primary', 'label' => 'sidebar.group_network',
        'items' => [
            ['href' => '/network-settings', 'icon' => 'fas fa-network-wired', 'label' => 'sidebar.item_network_settings', 'show' => $isAdmin, 'pages' => ['network_settings.php']],
            ['href' => '/network-services', 'icon' => 'fas fa-ethernet', 'label' => 'sidebar.item_network_services', 'show' => $isAdmin, 'pages' => ['network_services.php']],
            ['href' => '/vpn-server', 'icon' => 'fas fa-shield-halved', 'label' => ['sidebar.item_vpn', 'VPN'], 'show' => $isAdmin, 'pages' => ['vpn_server.php', 'vpn_client.php']],
            ['href' => '/reverse-proxy', 'icon' => 'fas fa-shield-alt', 'label' => 'sidebar.item_reverse_proxy', 'show' => $isAdmin, 'pages' => ['reverse_proxy.php'], 'uri' => '/reverse-proxy'],
        ],
    ],
    [
        'id' => 'provisioning', 'section' => 'settings', 'icon' => 'fas fa-phone u-primary', 'label' => 'sidebar.group_provisioning',
        'items' => [
            ['href' => '/phones', 'icon' => 'fas fa-phone', 'label' => 'sidebar.item_phones', 'show' => $can('phones'), 'pages' => ['phones.php', 'phone_keys.php']],
            ['href' => '/phone-regions', 'icon' => 'fas fa-map-marker-alt', 'label' => 'sidebar.item_phone_regions', 'show' => $isAdmin, 'pages' => ['phone_regions.php']],
        ],
    ],
    [
        'id' => 'cc', 'section' => 'ops', 'icon' => 'fas fa-headset u-success', 'label' => 'sidebar.group_cc',
        'items' => [
            ['href' => '/cc-board', 'icon' => 'fas fa-chart-line u-primary', 'label' => 'sidebar.item_cc_board_unified', 'title' => 'sidebar.item_cc_board_unified_tooltip', 'show' => $canSuperviseQueues || $can('cc_board'), 'pages' => ['cc_board.php', 'cc_supervisor.php']],
            ['href' => '/cc-agent', 'icon' => 'fas fa-phone-alt', 'label' => 'sidebar.item_cc_agent', 'show' => $can('cc_agent'), 'pages' => ['cc_agent.php']],
            ['href' => '/queues', 'icon' => 'fas fa-layer-group', 'label' => 'sidebar.item_queues', 'show' => $can('queues'), 'pages' => ['queues.php']],
            ['href' => '/queue-reports', 'icon' => 'fas fa-chart-column', 'label' => 'sidebar.item_queue_reports', 'show' => $can('queue_reports'), 'pages' => ['queue_reports.php']],
            ['href' => '/pause-reports', 'icon' => 'fas fa-coffee', 'label' => 'sidebar.item_pause_reports', 'show' => $can('pause_reports'), 'pages' => [], 'uri' => '/pause-reports'],
            ['href' => '/pause-reasons', 'icon' => 'fas fa-mug-hot', 'label' => 'pause_reports.col_reason', 'show' => $isAdmin || $canSuperviseQueues, 'pages' => ['pause_reasons.php'], 'uri' => '/pause-reasons'],
            ['href' => '/queue-logs', 'icon' => 'fas fa-list-alt', 'label' => 'sidebar.item_queue_logs', 'show' => $can('queue_logs'), 'pages' => ['queue_logs.php']],
            // Plugins that put their page under "call_center" (e.g. the auto-dialer) join this menu.
            ...PluginManager::dynamicSidebarItems($isAdmin, 'call_center'),
            ...(!$isAdmin ? PluginManager::userSidebarItems((array) ($user ?? []), 'call_center') : []),
        ],
    ],
    [
        'id' => 'fax', 'section' => 'ops', 'icon' => 'fas fa-fax u-primary', 'label' => 'sidebar.group_fax',
        'items' => [
            ['href' => '/fax-inbox', 'icon' => 'fas fa-inbox', 'label' => 'sidebar.item_fax_inbox', 'show' => $can('fax_inbox'), 'pages' => ['fax_inbox.php']],
            ['href' => '/fax-send', 'icon' => 'fas fa-paper-plane', 'label' => 'sidebar.item_fax_send', 'show' => $can('fax_send'), 'pages' => ['fax_send.php']],
            ['href' => '/fax-sent', 'icon' => 'fas fa-history', 'label' => 'sidebar.item_fax_sent', 'show' => $can('fax_sent'), 'pages' => ['fax_sent.php']],
            ['href' => '/fax-settings', 'icon' => 'fas fa-fax', 'label' => 'sidebar.item_fax_settings', 'show' => $can('fax_settings'), 'pages' => ['fax_settings.php']],
            ['href' => '/fax-mail-settings', 'icon' => 'fas fa-sliders', 'label' => 'fax_mail_settings.title', 'show' => $can('fax_mail_settings'), 'pages' => ['fax_mail_settings.php']],
        ],
    ],
    [
        'id' => 'ai', 'section' => 'ops', 'icon' => 'fas fa-wand-magic-sparkles', 'icon_style' => 'color: var(--purple);', 'label' => ['sidebar.group_ai_apps', 'AI Apps'],
        'items' => [
            ['href' => '/ai-tts', 'icon' => 'fas fa-comment-dots', 'label' => 'sidebar.item_ai_tts', 'show' => $can('ai_tts') && $pluginOn('ai-tts'), 'pages' => ['ai_tts.php']],
            ['href' => '/ai-agent', 'icon' => 'fas fa-headset', 'label' => 'builtin_ai_agent.title', 'show' => $isAdmin, 'pages' => ['builtin_ai_agent.php']],
            ...PluginManager::dynamicSidebarItems($isAdmin, 'ai'),
        ],
    ],
    [
        'id' => 'ai_settings', 'section' => 'settings', 'icon' => 'fas fa-sliders', 'icon_style' => 'color: var(--purple);', 'label' => ['sidebar.group_ai_settings', 'AI Settings'],
        'items' => [
            ['href' => '/ai-local', 'icon' => 'fas fa-microchip', 'label' => ['sidebar.item_ai_local', 'Local TTS'], 'show' => $isAdmin && $pluginOn('ailocal'), 'pages' => ['ai_local.php']],
            ['href' => '/ai-cloud', 'icon' => 'fas fa-cloud', 'label' => ['sidebar.item_ai_cloud', 'Cloud AI'], 'show' => $isAdmin && $pluginOn('aicloud'), 'pages' => ['ai_cloud.php']],
            ['href' => '/ai-voicemail', 'icon' => 'fas fa-voicemail', 'label' => 'sidebar.item_ai_voicemail', 'show' => $can('ai_voicemail') && $pluginOn('ai-voicemail'), 'pages' => ['ai_voicemail.php']],
            ['href' => '/ai-call-analysis', 'icon' => 'fas fa-chart-line', 'label' => 'sidebar.item_ai_call_analysis', 'show' => $can('ai_call_analysis') && $pluginOn('ai-call-analysis'), 'pages' => ['ai_call_analysis.php']],
            ['href' => '/ai-knowledge', 'icon' => 'fas fa-book-open', 'label' => 'sidebar.item_ai_knowledge', 'show' => $can('ai_knowledge') && $pluginOn('ai-knowledge'), 'pages' => ['ai_knowledge.php']],
            ['href' => '/pbx-assistant', 'icon' => 'fas fa-robot', 'label' => ['ai_settings.ast_title', 'Assistant Settings'], 'show' => $isAdmin && $pluginOn('pbx-assistant'), 'pages' => ['ai_assistant.php'], 'experimental' => true],
        ],
    ],
    [
        'id' => 'integrations', 'section' => 'settings', 'icon' => 'fas fa-plug', 'icon_style' => 'color: #3b82f6;', 'label' => 'sidebar.group_integrations',
        'items' => [
            ['href' => '/plugins', 'icon' => 'fas fa-puzzle-piece', 'label' => 'sidebar.item_plugins', 'show' => $isAdmin, 'pages' => ['plugins.php']],
            ['href' => '/api-keys', 'icon' => 'fas fa-key', 'label' => 'sidebar.item_api_keys', 'show' => $isAdmin, 'pages' => ['api_keys.php'], 'uri' => '/api-keys'],
            ['href' => '/webhooks', 'icon' => 'fas fa-satellite-dish', 'label' => 'sidebar.item_webhooks', 'show' => $isAdmin, 'pages' => ['webhooks.php'], 'uri' => '/webhooks'],
            ['href' => '/connections', 'icon' => 'fas fa-link', 'label' => 'sidebar.item_connections', 'show' => $isAdmin, 'pages' => ['connections.php'], 'uri' => '/connections'],
            ['href' => '/external-dbs', 'icon' => 'fas fa-database', 'label' => 'sidebar.item_external_dbs', 'show' => $isAdmin, 'pages' => ['external_dbs.php'], 'uri' => '/external-dbs'],
            ['href' => '/dynamic-routing', 'icon' => 'fas fa-route', 'label' => 'dynamic_routing.title', 'show' => $isAdmin, 'pages' => ['ivr_data_steps.php']],
            ['href' => '/directory-sync', 'icon' => 'fas fa-users-between-lines', 'label' => 'sidebar.item_directory_sync', 'show' => $isAdmin, 'pages' => ['directory_sync.php'], 'uri' => '/directory-sync'],
            ['href' => '/ms-teams', 'icon' => 'fas fa-users-rectangle u-info', 'label' => 'sidebar.item_ms_teams', 'show' => $can('ms_teams') && $pluginOn('ms-teams'), 'pages' => ['ms_teams.php']],
            ['href' => '/web-widgets', 'icon' => 'fas fa-headset', 'label' => 'sidebar.item_web_widgets', 'show' => $can('web_widgets') && $pluginOn('web-widgets'), 'pages' => ['web_widgets.php']],
            ...PluginManager::dynamicSidebarItems($isAdmin, 'integrations'),
        ],
    ],
    [
        // Tools for a problem with calls or phones; each its own page, admin only.
        'id' => 'troubleshooting', 'section' => 'settings', 'icon' => 'fas fa-stethoscope u-warning', 'label' => 'sidebar.group_troubleshooting',
        'items' => [
            ['href' => '/sip-traffic', 'icon' => 'fas fa-route', 'label' => 'sidebar.item_sip_traffic', 'show' => $isAdmin, 'pages' => ['sip_traffic.php']],
            ['href' => '/sip-live', 'icon' => 'fas fa-satellite-dish', 'label' => 'sidebar.item_sip_live', 'show' => $isAdmin, 'pages' => ['sip_live.php']],
            ['href' => '/problem-recording', 'icon' => 'fas fa-file-medical', 'label' => 'sidebar.item_problem_recording', 'show' => $isAdmin, 'pages' => ['problem_recording.php']],
            ['href' => '/registrations', 'icon' => 'fas fa-plug', 'label' => 'sidebar.item_registrations', 'show' => $isAdmin, 'pages' => ['registrations.php']],
            ['href' => '/call-quality', 'icon' => 'fas fa-chart-line', 'label' => 'sidebar.item_call_quality', 'show' => $isAdmin, 'pages' => ['call_quality.php']],
            ['href' => '/phone-logs', 'icon' => 'fas fa-scroll', 'label' => 'sidebar.item_phone_logs', 'show' => $isAdmin, 'pages' => ['phone_logs.php']],
            ['href' => '/asterisk-logs', 'icon' => 'fas fa-file-alt', 'label' => 'sidebar.item_asterisk_logs', 'show' => $isAdmin, 'pages' => ['asterisk_logs.php']],
            ['href' => '/sip-capture-settings', 'icon' => 'fas fa-sliders', 'label' => 'sidebar.item_sip_capture_settings', 'show' => $isAdmin, 'pages' => ['sip_capture_settings.php']],
        ],
    ],
    [
        // Firewall/fail2ban/certificates are ALWAYS admin-only (auth.php
        // circuit breaker), independent of the role permission matrix.
        'id' => 'security', 'section' => 'settings', 'icon' => 'fas fa-shield-halved u-danger', 'label' => 'sidebar.group_security',
        'items' => [
            ['href' => '/firewall', 'icon' => 'fas fa-fire', 'label' => 'sidebar.item_firewall', 'show' => $isAdmin, 'pages' => ['firewall.php']],
            ['href' => '/fail2ban', 'icon' => 'fas fa-user-shield', 'label' => 'sidebar.item_fail2ban', 'show' => $isAdmin, 'pages' => ['fail2ban.php']],
            ['href' => '/sign-in-settings', 'icon' => 'fas fa-right-to-bracket', 'label' => 'sidebar.item_sign_in_settings', 'show' => $isAdmin, 'pages' => ['sign_in_settings.php']],
            ['href' => '/google-integration', 'icon' => 'fas fa-user-shield u-primary', 'label' => 'sidebar.item_google_integration', 'show' => $isAdmin && $pluginOn('google-auth'), 'pages' => ['google_integration.php'], 'uri' => '/google-integration'],
            ['href' => '/certificates', 'icon' => 'fas fa-certificate', 'label' => 'sidebar.item_certificates', 'show' => $isAdmin, 'pages' => ['certificates.php']],
            ['href' => '/privacy', 'icon' => 'fas fa-user-lock', 'label' => 'sidebar.item_privacy', 'show' => $isAdmin, 'pages' => ['privacy.php']],
            ['href' => '/audit-log', 'icon' => 'fas fa-shield-alt', 'label' => 'sidebar.item_audit_log', 'show' => $can('audit_log'), 'pages' => ['audit_log.php']],
            ...PluginManager::dynamicSidebarItems($isAdmin, 'security'),
        ],
    ],
];
