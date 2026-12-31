<?php
/**
 * Front controller (router) — AI PBX portal
 * Maps clean URLs (whitelist) to their targets; permanently redirects old URLs.
 * httpd mod_rewrite sends every request that is not a file/directory here.
 *
 * 2026-08-22: $ROUTES values support both forms —
 *  - string  (old/existing pages): a direct file path, required.
 *  - array   (pages moved to MVC): ['controller' => X::class, 'action' => 'y', 'module' => 'old_file_name.php']
 *    The 'module' key keeps the getModuleKeyForPage() mapping in auth.php
 *    (which works from basename($_SERVER['PHP_SELF'])) working UNCHANGED
 *    after the MVC migration — the RBAC mapping is not touched at all.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/src/bootstrap_hooks.php';
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

$path = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if ($path === '') {
    $path = '/';
}

// 0. Language switch — a cross-cutting action shared by all pages and tied
//    to no single module, hence a separate mini-route (called from the
//    language picker in header.php). It needs no CSRF (a low-risk preference
//    change), but 'lang' is checked against a whitelist and 'redirect' is
//    strictly validated against open redirects.
if ($path === '/set-language') {
    $lang = $_GET['lang'] ?? '';
    if (!isset(UI_LANGUAGES[$lang])) {
        $lang = DEFAULT_UI_LANGUAGE;
    }
    $_SESSION['ui_language'] = $lang;
    setcookie('aipbx_lang', $lang, [
        'expires'  => time() + 365 * 86400,
        'path'     => '/',
        'secure'   => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (isset($_SESSION['user_id'])) {
        $stmt = getDB()->prepare('UPDATE sys_users SET language_preference = ? WHERE id = ?');
        $stmt->execute([$lang, $_SESSION['user_id']]);
    }
    $redirect = safeLocalRedirect(is_string($_GET['redirect'] ?? null) ? $_GET['redirect'] : null, '/');
    header('Location: ' . $redirect);
    exit;
}

// 0a. First-time Open Source License & Telecom Disclaimer acceptance (admin click-wrap)
if ($path === '/accept-license' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireLogin();
    header('Content-Type: application/json; charset=utf-8');
    if (!userHasRole('admin')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Admin privileges required.']);
        exit;
    }
    $csrf = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCSRFToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
        exit;
    }
    $acceptedAt = date('Y-m-d H:i:s');
    $clientIp = function_exists('getClientIP') ? getClientIP() : (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $acceptedBy = (string)($_SESSION['username'] ?? 'admin') . ' (' . $clientIp . ')';
    $db = getDB();
    $stmt = $db->prepare(
        'INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['license_accepted_at', $acceptedAt]);
    $stmt->execute(['license_accepted_by', $acceptedBy]);
    $stmt->execute(['license_accepted_version', defined('AIPBX_VERSION') ? AIPBX_VERSION : '']);
    resetSystemSettingsCache();
    if (function_exists('writeAuditLog')) {
        writeAuditLog('security', 'license_acceptance', 'mit_disclaimer', "Accepted MIT & Telecom Disclaimer by {$acceptedBy}", 'update', $_SESSION['user_id'] ?? null);
    }
    echo json_encode(['success' => true, 'accepted_at' => $acceptedAt]);
    exit;
}

// 0b. Desk phone configuration files (/provision/<token>/<file> and
//     /provision/<file>): anonymous, prefix-matched, outside the page table.
if ($path === '/provision' || str_starts_with($path, '/provision/')) {
    require_once __DIR__ . '/src/controllers/ProvisionController.php';
    ProvisionController::serve($path);
}

// 0c. Website call widget API (/widget-api/config|call|callback): anonymous,
//     called from other websites (CORS), see WidgetApiController.
if ($path === '/widget-api' || str_starts_with($path, '/widget-api/')) {
    require_once __DIR__ . '/src/controllers/WidgetApiController.php';
    WidgetApiController::serve($path);
}

// 0d. REST API v1 (/api/v1 and /api/v1/*): stateless Bearer-authenticated JSON API.
if ($path === '/api/v1' || str_starts_with($path, '/api/v1/')) {
    require_once __DIR__ . '/src/controllers/ApiV1Controller.php';
    ApiV1Controller::serve($path);
}

// 0e. Public Plugin Endpoints (/api/plugins/<slug> and /api/plugins/<slug>/*)
if (preg_match('#^/\.well-known/oauth-protected-resource/api/plugins/([a-z0-9][a-z0-9-]{1,48})$#D', $path, $_metadataMatch)) {
    require_once __DIR__ . '/src/core/PluginManager.php';
    PluginManager::servePublicEndpoint($_metadataMatch[1], '', true);
    exit;
}
if (preg_match('#^/api/plugins/([a-z0-9][a-z0-9-]{1,48})(?:/(.*))?$#', $path, $_pubPluginMatch)) {
    require_once __DIR__ . '/src/core/PluginManager.php';
    PluginManager::servePublicEndpoint($_pubPluginMatch[1], (string)($_pubPluginMatch[2] ?? ''));
    exit;
}

// 0f. Plugin Detail / Settings page (/plugins/<slug>)
if (preg_match('#^/plugins/([a-z0-9][a-z0-9-]{1,48})$#', $path, $_pluginMatch)) {
    require_once __DIR__ . '/src/core/BaseController.php';
    require_once __DIR__ . '/src/controllers/PluginsController.php';
    $_SERVER['PHP_SELF'] = '/plugin_' . $_pluginMatch[1] . '.php';
    PluginsController::detail($_pluginMatch[1]);
    exit;
}

// 0f2. A plugin's page for signed-in users (/apps/<slug>, `user_page` hook)
if (preg_match('#^/apps/([a-z0-9][a-z0-9-]{1,48})$#', $path, $_appMatch)) {
    require_once __DIR__ . '/src/core/BaseController.php';
    require_once __DIR__ . '/src/controllers/PluginsController.php';
    $_SERVER['PHP_SELF'] = '/app_' . $_appMatch[1] . '.php';
    PluginsController::userPage($_appMatch[1]);
    exit;
}

// 0g. Public Video Meeting Lobby (/meet and /meet/<token>)
if ($path === '/meet' || str_starts_with($path, '/meet/')) {
    $meetToken = trim(substr($path, strlen('/meet')), '/');
    require_once __DIR__ . '/src/controllers/MeetingLobbyController.php';
    MeetingLobbyController::index($meetToken);
    exit;
}

// 1. Old URLs → permanent redirect (exact-match whitelist)
$LEGACY = [
    '/admin'                   => '/',
    '/admin/index.php'         => '/',
    '/admin/dashboard.php'     => '/dashboard',
    '/admin/trunks.php'        => '/trunks',
    '/admin/did_routes.php'    => '/did-routes',
    '/admin/outbound_routes.php' => '/outbound-routes',
    '/admin/time_conditions.php' => '/time-conditions',
    '/admin/ivrs.php'          => '/ivrs',
    '/admin/extensions.php'    => '/extensions',
    '/admin/queues.php'        => '/queues',
    '/admin/sounds.php'        => '/sounds',
    '/admin/end_call.php'      => '/end-call',
    '/admin/system_users.php'  => '/system-users',
    '/admin/roles.php'         => '/roles',
    '/admin/asterisk_settings.php' => '/asterisk-settings',
    '/admin/push_settings.php' => '/push-settings',
    '/admin/fax_settings.php'  => '/fax-settings',
    '/admin/fax_mail_settings.php' => '/fax-mail-settings',
    '/admin/cdr_reports.php'   => '/cdr-reports',
    '/admin/pause_reports.php' => '/pause-reports',
    '/admin/queue_logs.php'    => '/queue-logs',
    '/admin/cc_agent.php'      => '/cc-agent',
    '/admin/cc_supervisor.php' => '/cc-supervisor',
    '/admin/fax_inbox.php'     => '/fax-inbox',
    '/admin/fax_send.php'      => '/fax-send',
    '/admin/fax_sent.php'      => '/fax-sent',
    '/fax/inbox.php'           => '/fax-inbox',
    '/fax/send.php'            => '/fax-send',
    '/fax/sent.php'            => '/fax-sent',
    '/cc'                      => '/cc-agent',
    '/cc/agent.php'            => '/cc-agent',
    '/cc/supervisor.php'       => '/cc-supervisor',
    '/ai-models'               => '/ai-local',
    '/ai-settings'             => '/ai-local',
    '/ai-apps'                 => '/ai-agent',
];
if ($path === '/fax') {
    if (!empty($_SESSION['user_id'])) {
        $faxTarget = hasModulePermission('fax_inbox', 'access')
            ? '/fax-inbox'
            : (hasModulePermission('fax_sent', 'access')
                ? '/fax-sent'
                : (hasModulePermission('fax_send', 'access') ? '/fax-send' : '/fax-inbox'));
    } else {
        $faxTarget = '/fax-inbox';
    }
    header('Location: ' . $faxTarget, true, 302);
    exit;
}

if (isset($LEGACY[$path])) {
    $target = $LEGACY[$path];
    if ($path === '/ai-settings') {
        $tab = (string) ($_GET['tab'] ?? '');
        $target = match ($tab) {
            'cloud' => '/ai-cloud',
            'voicemail' => '/ai-voicemail',
            'cdr' => '/ai-call-analysis',
            default => '/ai-local',
        };
    }
    header('Location: ' . $target, true, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' ? 301 : 308);
    exit;
}

// 2. Clean URLs (exact-match whitelist) — the table lives in src/routes.php,
//    because bin/smoke.php reads the same table (single source of truth).
$ROUTES = require __DIR__ . '/src/routes.php';

if (!isset($ROUTES[$path])) {
    http_response_code(404);
    $auth_title = '404';
    $auth_head = '';
    require __DIR__ . '/templates/layouts/auth_header.php';
    View::render('errors/404');
    require __DIR__ . '/templates/layouts/auth_footer.php';
    exit;
}

// 3. Role redirect (home page)
if ($ROUTES[$path] === 'role') {
    if (!isset($_SESSION['user_id'])) {
        header('Location: /login');
        exit;
    }
    header('Location: ' . roleHomePath($_SESSION['user_role'] ?? ''));
    exit;
}

// 4. Target (PHP_SELF is set to the target file path/module name so the RBAC
//    and active-tab checks work from basename — consumers: auth.php,
//    header.php)
$target = $ROUTES[$path];

if (is_array($target)) {
    // Page moved to MVC: static Controller::action() call
    $_SERVER['PHP_SELF'] = '/' . $target['module'];
    [$controllerClass, $action] = [$target['controller'], $target['action']];
    $controllerClass::$action();
} else {
    // Old/not yet migrated page: require the file directly
    $_SERVER['PHP_SELF'] = '/' . $target;
    require __DIR__ . '/' . $target;
}
