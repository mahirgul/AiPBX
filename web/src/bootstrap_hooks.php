<?php

declare(strict_types=1);

/**
 * L4 composition root — wires higher-level domain services into L0 PortalHooks
 * lazily so lower kernel layers (config.php, auth.php, BaseController) never
 * directly require or depend on domain services.
 */
require_once __DIR__ . '/core/PortalHooks.php';

PortalHooks::on('auth.before_login_success', 'login_alert', static function (array $payload): void {
    if (!class_exists('LoginAlertService', false)) {
        $file = __DIR__ . '/services/LoginAlertService.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (class_exists('LoginAlertService', false)) {
        LoginAlertService::beforeSuccessfulLogin(
            (string) ($payload['ip'] ?? ''),
            (string) ($payload['username'] ?? '')
        );
    }
});

PortalHooks::on('auth.session_established', 'agent_shift', static function (array $payload): void {
    // A call center agent's working time starts when they sign in to the portal.
    require_once __DIR__ . '/services/AgentShiftService.php';
    $db = getDB();
    $st = $db->prepare('SELECT id, username, full_name, extension, role FROM sys_users WHERE id = ?');
    $st->execute([(int) ($payload['user_id'] ?? 0)]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (is_array($user)) {
        AgentShiftService::start($db, $user);
    }
});

PortalHooks::on('auth.login_failed', 'webhook_login_failed', static function (array $payload): void {
    $file = __DIR__ . '/services/WebhookService.php';
    if (!class_exists('WebhookService', false) && is_file($file)) {
        require_once $file;
    }
    if (class_exists('WebhookService', false)) {
        WebhookService::emit('security.login_failed', [
            'ip_address' => (string) ($payload['ip'] ?? ''),
            'username'   => (string) ($payload['username'] ?? ''),
            'user_agent' => (string) ($payload['user_agent'] ?? ''),
        ]);
    }
});

PortalHooks::setProvider('layout.pre_content_banners', static function (string $requestPath): void {
    $welcomeFile = __DIR__ . '/services/WelcomeService.php';
    if (!class_exists('WelcomeService', false) && is_file($welcomeFile)) {
        require_once $welcomeFile;
    }
    if (class_exists('WelcomeService', false) && WelcomeService::shouldShow()) {
        require dirname(__DIR__) . '/templates/welcome_card.php';
    }
    if (!empty($_SESSION['ai_wizard_return']) && function_exists('userHasRole') && userHasRole('admin')) {
        $wizardFile = __DIR__ . '/services/ai/BuiltinAiAgentService.php';
        if (!class_exists('BuiltinAiAgentService', false) && is_file($wizardFile)) {
            require_once $wizardFile;
        }
        if (class_exists('BuiltinAiAgentService', false)) {
            $wizardBar = BuiltinAiAgentService::wizardBar($requestPath);
            if ($wizardBar !== null) {
                require dirname(__DIR__) . '/templates/views/builtin_ai_agent/wizard_bar.php';
            }
        }
    }
});

PortalHooks::on('asterisk.pjsip_pre_reload', 'advanced_pjsip', static function (): void {
    if (!function_exists('refreshAdvancedPjsipOverlay')) {
        $file = __DIR__ . '/sync/SyncAdvancedPjsip.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (function_exists('refreshAdvancedPjsipOverlay')) {
        refreshAdvancedPjsipOverlay();
    }
});

PortalHooks::on('dialplan.isolated_general_sync', 'pbx_tool_dialplan', static function (array $payload): void {
    if (getenv('AIPBX_NO_ASTERISK') === '1') {
        return;
    }
    $file = __DIR__ . '/sync/SyncGeneralDialplan.php';
    if (!function_exists('applyIsolatedGeneralDialplanChange') && is_file($file)) {
        require_once $file;
    }
    if (function_exists('applyIsolatedGeneralDialplanChange')) {
        $applied = applyIsolatedGeneralDialplanChange(
            (int) ($payload['pending_id'] ?? 0),
            (int) ($payload['revision'] ?? 0),
            (int) ($payload['user_id'] ?? 0),
            (string) ($payload['source'] ?? 'AI Tool')
        );
        if ($applied && !empty($payload['refresh_lamps']) && class_exists('LampService')) {
            LampService::refresh();
        }
    }
});

PortalHooks::on('plugin.enabled', 'ms_teams_sync_settings', static function (array $payload): void {
    if ((string) ($payload['slug'] ?? '') !== 'ms-teams') {
        return;
    }
    $file = __DIR__ . '/services/MsTeamsService.php';
    if (!class_exists('MsTeamsService', false) && is_file($file)) {
        require_once $file;
    }
    if (class_exists('MsTeamsService', false)) {
        MsTeamsService::syncPluginWebhookSettings();
    }
});

PortalHooks::setProvider('auth.user_app_accessible', static function (string $slug, array $user): bool {
    $file = __DIR__ . '/core/PluginManager.php';
    if (!class_exists('PluginManager', false) && is_file($file)) {
        require_once $file;
    }
    if (!class_exists('PluginManager', false)) {
        return false;
    }
    return PluginManager::userPageDir($slug, $user) !== null;
});

PortalHooks::setProvider('destinations.is_registered', static function (string $type): bool {
    if (!class_exists('\PBX\Destinations\DestinationRegistry', false)) {
        $regFile = dirname(__DIR__) . '/modules/destinations/DestinationRegistry.php';
        if (is_file($regFile)) {
            require_once $regFile;
        }
    }
    return class_exists('\PBX\Destinations\DestinationRegistry', false)
        && \PBX\Destinations\DestinationRegistry::getModule($type) !== null;
});
