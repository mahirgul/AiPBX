<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/core/PluginState.php';
require_once __DIR__ . '/src/core/AuthReturnTo.php';

/**
 * Per-request auth cache store (memoizes session epoch, current user, and
 * active queue membership in web requests; cleared on login/logout/epoch change).
 *
 * @return array{epoch: array<int, bool>, user: array<int, mixed>, queue_exts: array<string, true>|null}
 */
function &_authRequestCache(): array {
    static $cache = [
        'epoch' => [],
        'user' => [],
        'queue_exts' => null,
    ];
    return $cache;
}

function resetAuthRequestCache(): void {
    $cache = &_authRequestCache();
    $cache['epoch'] = [];
    $cache['user'] = [];
    $cache['queue_exts'] = null;
}

/**
 * Validates that a redirect target stays strictly on this origin (single leading
 * slash, no protocol-relative //, no backslash /\, no CR/LF control characters).
 */
function safeLocalRedirect(?string $uri, string $fallback = '/dashboard'): string {
    if (!is_string($uri) || $uri === '') {
        return $fallback;
    }
    if (preg_match('/[\x00-\x1f\x7f]/', $uri) === 1 || preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $uri) === 1) {
        return $fallback;
    }
    if ($uri[0] !== '/' || (isset($uri[1]) && ($uri[1] === '/' || $uri[1] === '\\'))) {
        return $fallback;
    }
    $parsed = parse_url($uri);
    if (!is_array($parsed) || isset($parsed['scheme']) || isset($parsed['host']) || isset($parsed['user'])) {
        return $fallback;
    }
    $path = (string) ($parsed['path'] ?? '');
    if ($path === '' || $path[0] !== '/' || str_contains($path, '\\')) {
        return $fallback;
    }
    return $uri;
}

/**
 * Clears session state and expires the session cookie preserving its SameSite
 * and Secure/HttpOnly attributes.
 */
function destroySessionAndCookie(): void {
    $_SESSION = [];
    if (PHP_SAPI !== 'cli' && !headers_sent() && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => (string) $params['path'],
            'domain'   => (string) $params['domain'],
            'secure'   => (bool) $params['secure'],
            'httponly' => (bool) $params['httponly'],
            'samesite' => (string) $params['samesite'],
        ]);
        // The web chat's token cookie (ChatController) goes with the session.
        if (isset($_COOKIE['chat_token'])) {
            setcookie('chat_token', '', ['expires' => time() - 42000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => true]);
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    resetAuthRequestCache();
}

/**
 * Centralized post-authentication session establishment.
 * Regenerates the session ID, clears stale pre-auth/pending keys, stamps
 * session_epoch immediately, rotates the CSRF token, and loads multi-roles.
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $extra
 */
function establishUserSession(array $user, array $extra = []): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $userId = (int) ($user['id'] ?? 0);
    $role = (string) ($user['role'] ?? 'user');

    // Clear any stale auth/login/challenge flow keys before establishing session.
    foreach (array_keys($_SESSION) as $k) {
        if (str_starts_with((string) $k, 'pending_')
            || str_starts_with((string) $k, 'force_reset_')
            || str_starts_with((string) $k, 'webauthn_')
            || str_starts_with((string) $k, 'oauth_')
            || str_starts_with((string) $k, 'oidc_')
            || str_starts_with((string) $k, 'google_oauth_')
            || str_starts_with((string) $k, 'ms_oauth_')
            || str_starts_with((string) $k, 'microsoft_oauth_')
            || $k === 'password_change_failures'
            || $k === 'reauth_failures') {
            unset($_SESSION[$k]);
        }
    }

    $tokenEpoch = array_key_exists('token_epoch', $user) ? (int) $user['token_epoch'] : null;
    if ($tokenEpoch === null && $userId > 0) {
        try {
            $st = getDB()->prepare('SELECT token_epoch FROM sys_users WHERE id = ?');
            $st->execute([$userId]);
            $tokenEpoch = (int) $st->fetchColumn();
        } catch (\Throwable $e) {
            $tokenEpoch = 0;
        }
    }

    $_SESSION['user_id'] = $userId;
    $_SESSION['username'] = (string) ($user['username'] ?? '');
    $_SESSION['full_name'] = (string) ($user['full_name'] ?? '');
    $_SESSION['user_role'] = $role;
    $_SESSION['user_roles'] = $userId > 0 ? loadUserRoles($userId, $role) : ($role !== '' ? [$role] : []);
    $_SESSION['extension'] = (string) ($user['extension'] ?? '');
    $_SESSION['last_activity'] = time();
    $_SESSION['session_epoch'] = $userId . ':' . (int) ($tokenEpoch ?? 0);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    if (!empty($user['theme_preference']) && in_array($user['theme_preference'], ['light', 'dark'], true)) {
        $_SESSION['theme'] = (string) $user['theme_preference'];
    }
    if (!empty($user['language_preference']) && isset(UI_LANGUAGES[$user['language_preference']])) {
        $_SESSION['ui_language'] = (string) $user['language_preference'];
    }

    foreach ($extra as $k => $v) {
        $_SESSION[$k] = $v;
    }

    resetAuthRequestCache();

    // Whatever the sign-in method (bootstrap_hooks.php: a call center agent's shift starts here).
    if ($userId > 0) {
        PortalHooks::emit('auth.session_established', ['user_id' => $userId]);
    }
}

/**
 * Increments sys_users.token_epoch and revokes any unredeemed QR login tokens
 * for the user so stolen sessions, mobile Bearer tokens, and QR codes drop immediately.
 */
function bumpUserTokenEpoch(int $userId): void {
    if ($userId <= 0) {
        return;
    }
    $db = getDB();
    $db->prepare('UPDATE sys_users SET token_epoch = token_epoch + 1 WHERE id = ?')->execute([$userId]);
    try {
        $db->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
    } catch (\Throwable $e) {
        // Table may not exist in pre-migration bootstrap.
    }
    resetAuthRequestCache();
    // Best-effort instant eviction of cached Bearer tokens & active WebSockets in aipbx-chat.
    if (PHP_SAPI !== 'cli' && function_exists('curl_init') && class_exists('PortalSecrets')) {
        try {
            $secret = PortalSecrets::mobileTokenSecret();
            $chatPort = filter_var(portalEnv('CHAT_PORT', '8086'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) ?: 8086;
            $tok = hash_hmac('sha256', 'chat-internal:revoke', $secret);
            $ch = curl_init("http://127.0.0.1:{$chatPort}/api/internal/revoke-user");
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_POST              => true,
                    CURLOPT_POSTFIELDS        => json_encode(['user_id' => $userId]),
                    CURLOPT_HTTPHEADER        => ['Content-Type: application/json', 'X-AiPBX-Internal: ' . $tok],
                    CURLOPT_RETURNTRANSFER    => true,
                    CURLOPT_PROXY             => '',
                    CURLOPT_CONNECTTIMEOUT_MS => 300,
                    CURLOPT_TIMEOUT_MS        => 500,
                ]);
                @curl_exec($ch);
            }
        } catch (\Throwable $e) {
            // Best-effort only: short authCache TTL + periodic WS recheck cover chat restarts.
        }
    }
}

/**
 * Counts other active users holding the 'admin' role (either as primary role
 * in sys_users.role or as an extra role in sys_user_roles).
 */
function countOtherActiveAdmins(int $excludeUserId): int {
    $db = getDB();
    try {
        $st = $db->prepare(
            "SELECT COUNT(DISTINCT u.id) FROM sys_users u
             WHERE u.is_active = 1 AND COALESCE(u.is_device, 0) = 0 AND u.id != ?
               AND (u.role = 'admin' OR EXISTS (SELECT 1 FROM sys_user_roles ur WHERE ur.user_id = u.id AND ur.role_key = 'admin'))"
        );
        $st->execute([$excludeUserId]);
        return (int) $st->fetchColumn();
    } catch (\Throwable $e) {
        $st = $db->prepare("SELECT COUNT(*) FROM sys_users WHERE role = 'admin' AND is_active = 1 AND id != ?");
        $st->execute([$excludeUserId]);
        return (int) $st->fetchColumn();
    }
}

function requireLogin() {
    if (!isset($_SESSION['user_id'])) {
        header('Location: ' . AuthReturnTo::loginUrl(false, AuthReturnTo::currentRequestTarget()));
        exit;
    }

    // There was no application-level idle timeout — a session could stay valid
    // until the browser closed (cookie lifetime=0) or PHP's unreliable,
    // probabilistic GC kicked in (a risk on shared computers, found in the
    // 2026-08-21 audit). The session ends after 60 minutes of inactivity;
    // every request refreshes last_activity (pages doing AJAX polling —
    // cc_agent etc. — therefore never time out while "in use", exactly the
    // desired behaviour).
    if (!_isSessionActivityFresh()) {
        $returnTo = AuthReturnTo::currentRequestTarget();
        destroySessionAndCookie();
        header('Location: ' . AuthReturnTo::loginUrl(true, $returnTo));
        exit;
    }
    if (!_isSessionEpochCurrent()) {
        $returnTo = AuthReturnTo::currentRequestTarget();
        destroySessionAndCookie();
        header('Location: ' . AuthReturnTo::loginUrl(false, $returnTo));
        exit;
    }
    $_SESSION['last_activity'] = time();
    _touchLastSeen($_SESSION['user_id']);
}

/**
 * Web sessions follow sys_users.token_epoch, which goes up when a password is
 * changed: without this, changing the password of a stolen account left the
 * thief's browser signed in. A session is stamped on login via
 * establishUserSession() (and stamped once for legacy pre-upgrade sessions),
 * and the stamp names the user because signing in as someone else keeps the
 * same session data. A disabled or removed account loses its session here too.
 * The role is read again on every request: an admin turned into a user kept
 * admin rights until signing out.
 */
function _isSessionEpochCurrent(): bool {
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }
    $cache = &_authRequestCache();
    if (PHP_SAPI !== 'cli' && array_key_exists($userId, $cache['epoch'])) {
        return $cache['epoch'][$userId];
    }
    $stmt = getDB()->prepare('SELECT token_epoch, is_active, is_device, role, extension FROM sys_users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    // A device-only extension is no account, however the session came to be.
    if (!$row || empty($row['is_active']) || !empty($row['is_device'])) {
        if (PHP_SAPI !== 'cli') {
            $cache['epoch'][$userId] = false;
        }
        return false;
    }
    if (!(PHP_SAPI === 'cli' && defined('AIPBX_SMOKE_FORGED_ROLE'))) {
        $_SESSION['user_role'] = (string) $row['role'];
        // Read on every request like the main role: a role or extension change applies at once.
        $_SESSION['user_roles'] = loadUserRoles($userId, (string) $row['role']);
        $_SESSION['extension'] = (string) ($row['extension'] ?? '');
    }
    $stamp = $userId . ':' . (int) $row['token_epoch'];
    $held = $_SESSION['session_epoch'] ?? null;
    if ($held === null || !str_starts_with((string) $held, $userId . ':')) {
        $_SESSION['session_epoch'] = $stamp;
        $ok = true;
    } else {
        $ok = hash_equals($stamp, (string) $held);
    }
    if (PHP_SAPI !== 'cli') {
        $cache['epoch'][$userId] = $ok;
    }
    return $ok;
}

/** After changing their own password the user keeps this session; the others end. */
function refreshOwnSessionEpoch(int $changedUserId): void {
    resetAuthRequestCache();
    if ((int) ($_SESSION['user_id'] ?? 0) !== $changedUserId) {
        return;
    }
    unset($_SESSION['session_epoch']);
    _isSessionEpochCurrent();
}

/**
 * requireLogin()'s counterpart for the JSON/fetch()-based api/*.php
 * endpoints — applies the same session + idle-timeout rule but returns JSON
 * 401 instead of redirecting to an HTML page (fetch() does not try to parse a
 * login page's HTML as a "successful response", it sees a clean error). Used
 * by api/_bootstrap.php — gathers into one place the "every api file writes
 * its own auth check by hand/inconsistently" risk found in the 2026-08-23 review.
 */
function requireApiLogin(bool $recordActivity = true) {
    $valid = isset($_SESSION['user_id']) && _isSessionActivityFresh() && _isSessionEpochCurrent();
    if (!$valid) {
        if (isset($_SESSION['user_id'])) {
            destroySessionAndCookie();
        }
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
        exit;
    }
    if ($recordActivity) {
        $_SESSION['last_activity'] = time();
        _touchLastSeen($_SESSION['user_id']);
    }
}

/**
 * For the "another admin is in the system right now" warning (2026-08-24,
 * user request) — updates sys_users.last_seen_at, but not on EVERY request:
 * at most every ~20 seconds (throttled by a timestamp in the session) —
 * otherwise pages with heavy AJAX polling (like cc_agent) would run several
 * pointless UPDATE queries per second.
 */
function _touchLastSeen($user_id) {
    if (empty($user_id)) return;
    $now = time();
    if (isset($_SESSION['_last_seen_touch']) && ($now - $_SESSION['_last_seen_touch']) < 20) {
        return;
    }
    $_SESSION['_last_seen_touch'] = $now;
    try {
        $stmt = getDB()->prepare("UPDATE sys_users SET last_seen_at = NOW() WHERE id = ?");
        $stmt->execute([$user_id]);
    } catch (\Exception $e) {
        // Skip silently — a best-effort feature, it never blocks the actual request.
    }
}

/**
 * Is ANOTHER admin active right now (made a request in the last ~2 minutes)
 * — for the "another admin is in the system right now" warning in the
 * sidebar. $exclude_user_id removes the caller's own session from the list.
 */
function getOtherActiveAdmins($exclude_user_id, $window_seconds = 120) {
    try {
        $stmt = getDB()->prepare(
            "SELECT DISTINCT u.id, u.full_name, u.last_seen_at FROM sys_users u
             WHERE (u.role = 'admin' OR EXISTS (SELECT 1 FROM sys_user_roles ur WHERE ur.user_id = u.id AND ur.role_key = 'admin'))
             AND u.is_active = 1 AND COALESCE(u.is_device, 0) = 0 AND u.id != ?
             AND u.last_seen_at IS NOT NULL AND u.last_seen_at >= (NOW() - INTERVAL ? SECOND)
             ORDER BY u.last_seen_at DESC"
        );
        $stmt->execute([$exclude_user_id, $window_seconds]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {
        try {
            $stmt = getDB()->prepare(
                "SELECT id, full_name, last_seen_at FROM sys_users
                 WHERE role = 'admin' AND is_active = 1 AND id != ?
                 AND last_seen_at IS NOT NULL AND last_seen_at >= (NOW() - INTERVAL ? SECOND)
                 ORDER BY last_seen_at DESC"
            );
            $stmt->execute([$exclude_user_id, $window_seconds]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e2) {
            return [];
        }
    }
}

/**
 * Landing page after sign-in for a role (all login flows and "/" use this).
 */
function roleHomePath(string $role): string {
    return match ($role) {
        'admin' => '/dashboard',
        'cc_agent' => '/cc-agent',
        'cc_manager' => '/cc-supervisor',
        'fax_user' => '/fax-inbox',
        default => '/contacts',
    };
}

/**
 * Maps page filenames to RBAC module keys
 */
function getModuleKeyForPage($page = null) {
    if ($page === null) {
        $page = basename($_SERVER['PHP_SELF']);
    }
    $map = [
        'dashboard.php'         => 'dashboard',
        'my_phone.php'          => 'my_phone',
        'chat.php'              => 'chat',
        'trunks.php'            => 'trunks',
        'did_routes.php'        => 'did_routes',
        'blacklist.php'         => 'did_routes',
        'inbound_normalization.php' => 'did_routes',
        'outbound_routes.php'   => 'outbound_routes',
        'dialplan_rules.php'    => 'outbound_routes',
        'dial_permissions.php' => 'dial_permissions',
        'time_conditions.php'   => 'time_conditions',
        'ivrs.php'              => 'ivrs',
        // Dynamic Routing (/dynamic-routing): admin-only under PBX Management.
        'ivr_data_steps.php'    => 'dynamic_routing',
        // Code that runs on the server: administrators only, like scheduled tasks.
        'agi_scripts.php'       => 'scheduled_tasks',
        'extensions.php'        => 'extensions',
        'phones.php'            => 'phones',
        'phone_keys.php'        => 'phones',
        'phonebook.php'         => 'phonebook',
        'phone_regions.php'     => 'phones',
        // DHCP/TFTP for desk phones: admin-only like the Phones page.
        'network_services.php'  => 'phones',
        'network_settings.php'  => 'phones',
        'vpn_server.php'        => 'phones',
        'vpn_client.php'        => 'phones',
        'reverse_proxy.php'     => 'phones',
        'phone_logs.php'        => 'troubleshooting',
        'asterisk_logs.php'     => 'troubleshooting',
        'call_modifiers.php'    => 'call_modifiers',
        'ring_groups.php'       => 'ring_groups',
        'conferences.php'       => 'conferences',
        'paging.php'            => 'paging',
        'voicemail_blast.php'   => 'voicemail_blast',
        'meetings.php'          => 'meetings',
        'boss_secretary.php'    => 'boss_secretary',
        'users.php'             => 'system_users',
        'queues.php'            => 'queues',
        'sounds.php'            => 'sounds',
        'end_call.php'          => 'end_call',
        'cdr_reports.php'       => 'cdr_reports',
        'system_users.php'      => 'system_users',
        'roles.php'             => 'roles',
        'asterisk_settings.php' => 'asterisk_settings',
        'transports.php'        => 'asterisk_settings',
        'ui_kit.php'            => 'asterisk_settings',
        'brand_settings.php'    => 'brand_settings',
        'fax_mail_settings.php' => 'fax_mail_settings',
        'fax_settings.php'      => 'fax_settings',
        'fax_inbox.php'         => 'fax_inbox',
        'fax_send.php'          => 'fax_send',
        'fax_sent.php'          => 'fax_sent',
        'cc_agent.php'          => 'cc_agent',
        'cc_supervisor.php'     => 'queue_monitor',
        'cc_board.php'          => 'cc_board',
        'pause_reports.php'     => 'pause_reports',
        'queue_reports.php'     => 'queue_reports',
        'queue_logs.php'        => 'queue_logs',
        'feature_codes.php'        => 'feature_codes',
        'feature_codes_status.php' => 'feature_codes',
        'pending_sync.php'         => 'pending_sync',
        'audit_log.php'            => 'audit_log',
        'firewall.php'              => 'firewall',
        'fail2ban.php'              => 'fail2ban',
        // Sign-in settings (sign-in check, alerts, SSO only): admin-only like the other security pages.
        'sign_in_settings.php'      => 'fail2ban',
        'certificates.php'          => 'certificates',
        'system_update.php'         => 'system_update',
        'backup.php'                => 'backup',
        'high_availability.php'     => 'high_availability',
        'scheduled_tasks.php'       => 'scheduled_tasks',
        // Admin → Help (system guide): admins only (HelpController), listed with System update.
        'help.php'                  => 'system_update',
        'push_settings.php'         => 'push_settings',
        'plugins.php'               => 'plugins',
        'api_keys.php'              => 'api_keys',
        'webhooks.php'              => 'webhooks',
        'connections.php'           => 'connections',
        'external_dbs.php'          => 'external_dbs',
        'directory_sync.php'        => 'directory_sync',
        'google_integration.php'    => 'google_integration',
        'ms_teams.php'              => 'ms_teams',
        'web_widgets.php'           => 'web_widgets',
        'ai_tts.php'                => 'ai_tts',
        'ai_local.php'              => 'ai_local',
        'ai_cloud.php'              => 'ai_cloud',
        'builtin_ai_agent.php'      => 'builtin_ai_agent',
        'ai_voicemail.php'          => 'ai_voicemail',
        'ai_call_analysis.php'      => 'ai_call_analysis',
        'ai_knowledge.php'          => 'ai_knowledge',
        'privacy.php'               => 'privacy',
        'mail_settings.php'         => 'mail_settings',
        'file_storage.php'          => 'file_storage',
        'health.php'                => 'health',
        'call_quality.php'          => 'call_quality',
        // Troubleshooting menu: admin-only tools that look into calls and registrations.
        'problem_recording.php'     => 'troubleshooting',
        'registrations.php'         => 'troubleshooting',
        'sip_traffic.php'           => 'troubleshooting',
        'sip_live.php'              => 'troubleshooting',
        'sip_capture_settings.php'  => 'troubleshooting',
    ];
    if (str_starts_with((string)$page, 'plugin_') && str_ends_with((string)$page, '.php')) {
        return 'plugins';
    }
    // A plugin's page for users (/apps/<slug>): the plugin's user/visible.php decides who opens it.
    if (str_starts_with((string)$page, 'app_') && str_ends_with((string)$page, '.php')) {
        return 'plugin_apps';
    }
    return $map[$page] ?? str_replace('.php', '', $page);
}

/**
 * Fetch permissions matrix for a given role key
 */
function getRolePermissionsMap($role_key = null, bool $reset = false) {
    static $cache = [];
    if ($reset) {
        $cache = [];
        if ($role_key === null) {
            return [];
        }
    }
    if ($role_key === null) {
        $role_key = $_SESSION['user_role'] ?? 'user';
    }
    
    if (isset($cache[$role_key])) {
        return $cache[$role_key];
    }

    $db = getDB();
    try {
        $stmt = $db->prepare("SELECT module_key, can_view, can_access, can_edit, can_delete FROM sys_role_permissions WHERE role_key = ?");
        $stmt->execute([$role_key]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $row) {
            $map[$row['module_key']] = [
                'view' => (int)$row['can_view'],
                'access' => (int)$row['can_access'],
                'edit' => (int)$row['can_edit'],
                'delete' => (int)$row['can_delete']
            ];
        }
        $cache[$role_key] = $map;
        return $map;
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Check if current user's role has permission for a module action ('view', 'access', 'edit', 'delete')
 */
/** Whether the signed-in user is on a fax number (Fax Units). Asked often, so kept for the request. */
function userIsOnFaxNumber(): bool
{
    static $cache = [];
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }
    if (!isset($cache[$userId])) {
        try {
            $stmt = getDB()->prepare('SELECT 1 FROM pbx_fax_number_users f JOIN sys_did_mappings m ON m.id = f.did_mapping_id WHERE f.user_id = ? AND m.is_active = 1 LIMIT 1');
            $stmt->execute([$userId]);
            $cache[$userId] = $stmt->fetchColumn() !== false;
        } catch (\Throwable $e) {
            $cache[$userId] = false; // During an update, before the table exists.
        }
    }
    return $cache[$userId];
}

/**
 * A user's roles: the main one (sys_users.role) first, then the extra ones (sys_user_roles).
 * @return list<string>
 */
function loadUserRoles(int $userId, string $mainRole): array {
    $roles = $mainRole !== '' ? [$mainRole] : [];
    try {
        $st = getDB()->prepare('SELECT role_key FROM sys_user_roles WHERE user_id = ? ORDER BY role_key');
        $st->execute([$userId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $r) {
            if (!in_array($r, $roles, true)) {
                $roles[] = (string) $r;
            }
        }
    } catch (\PDOException $e) {
        // Before the migration: the main role alone.
    }
    return $roles;
}

/** @return list<string> the signed-in user's roles, main role first */
function userRoles(): array {
    $main = (string) ($_SESSION['user_role'] ?? '');
    $roles = $_SESSION['user_roles'] ?? null;
    if (!is_array($roles) || ($roles[0] ?? null) !== $main) {
        return $main !== '' ? [$main] : [];
    }
    return array_values(array_map('strval', $roles));
}

/** Whether one of the signed-in user's roles is $role (an agent who is also a fax user, say). */
function userHasRole(string $role): bool {
    return in_array($role, userRoles(), true);
}

/** The role to act as where one role is asked for: admin when the user has it, else the main role. */
function userEffectiveRole(): string {
    return userHasRole('admin') ? 'admin' : (string) ($_SESSION['user_role'] ?? '');
}

/** Any of the user's roles opens the module for $action (each role is checked as before). */
function hasModulePermission($module_key, $action = 'access') {
    foreach (userRoles() as $role) {
        if (roleHasModulePermission($role, $module_key, $action)) {
            return true;
        }
    }
    return false;
}

/**
 * Like hasModulePermission(), but ignores the viewer-only `read_only_admin` role so
 * multi-role users (e.g. `read_only_admin` + `user`) never inherit mutating or
 * phone-control permissions from `read_only_admin`'s read/access grants.
 */
function hasNonReadOnlyModulePermission(string $module_key, string $action = 'access'): bool {
    foreach (userRoles() as $role) {
        if ($role === 'read_only_admin') {
            continue;
        }
        if (roleHasModulePermission($role, $module_key, $action)) {
            return true;
        }
    }
    return false;
}

/** Whether $ext belongs to at least one active call-center queue (dynamic or static members). */
function userExtensionInActiveQueue(string $ext): bool
{
    $ext = preg_replace('/[^0-9]/', '', $ext);
    if ($ext === '') {
        return false;
    }
    $cache = &_authRequestCache();
    if (PHP_SAPI !== 'cli' && $cache['queue_exts'] !== null) {
        return isset($cache['queue_exts'][$ext]);
    }
    try {
        $stmt = getDB()->query('SELECT members_json, static_members_json FROM pbx_queues WHERE is_active = 1');
        $exts = [];
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            foreach (['members_json', 'static_members_json'] as $col) {
                $mArr = json_decode((string) ($row[$col] ?? '[]'), true);
                if (is_array($mArr)) {
                    foreach ($mArr as $m) {
                        $exts[(string) $m] = true;
                    }
                }
            }
        }
        if (PHP_SAPI !== 'cli') {
            $cache['queue_exts'] = $exts;
        }
        return isset($exts[$ext]);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * The agent screen's access permission (or direct assignment to an active queue)
 * includes operating the signed-in agent's phone and queues.
 * read_only_admin is strictly viewer-only and never operates queues.
 */
function canOperateOwnCallCenterAgent(?string $extension = null): bool
{
    $roles = userRoles();
    if ($roles === [] || array_diff($roles, ['read_only_admin']) === []) {
        return false;
    }
    foreach ($roles as $role) {
        if ($role !== 'read_only_admin' && roleHasModulePermission($role, 'cc_agent', 'access')) {
            return true;
        }
    }
    if ($extension !== null) {
        $ext = $extension;
    } elseif (!empty($_SESSION['user_id'])) {
        $cur = getCurrentUser();
        $ext = (string) ($cur['extension'] ?? '');
    } else {
        $ext = (string) ($_SESSION['extension'] ?? '');
    }
    return userExtensionInActiveQueue($ext);
}

function roleHasModulePermission(string $role, $module_key, $action = 'access') {

    // The 'roles', 'system_users', 'firewall' and 'fail2ban' modules are under a SYMMETRIC circuit breaker:
    // admin can ALWAYS access them (if the roles page got locked the admin could
    // not recover), and NO non-admin role can EVER access them — whatever
    // sys_role_permissions says for these modules (the roles.php permission
    // matrix offered them like any other module, so a role could be given
    // user/role management by mistake or via "Select all", leading to full
    // privilege escalation (making one's own role admin) — found in the
    // 2026-08-21 audit).
    // 'firewall' and 'fail2ban' are under the same circuit breaker (2026-08-31 / 2026-09-01
    // RbacTest): these pages run real sudo, they can NEVER open for a non-admin role.
    // 'system_update' too: it updates the system and restarts services.
    // 'backup': a backup holds every secret of the system, and a restore replaces it.
    // 'certificates': installs the TLS key and reloads Apache, coturn and Asterisk.
    // 'phones': the provisioning URLs it shows hand out SIP passwords.
    // 'web_widgets': an external destination or the call-back form can cost money.
    // 'file_storage': holds the S3 secret key of the bucket with all chat files.
    // 'ai_local', 'ai_cloud': installs software as root, downloads models, and holds paid cloud AI API keys.
    // 'builtin_ai_agent': the built-in agent runs database queries and tools for callers.
    // Keep in sync with RoleRepository::modulesDefinition() 'admin_only' (RbacTest checks it).
    if (in_array($module_key, ['advanced_config', 'roles', 'system_users', 'firewall', 'fail2ban', 'mail_settings', 'system_update', 'backup', 'high_availability', 'scheduled_tasks', 'certificates', 'privacy', 'plugins', 'api_keys', 'webhooks', 'connections', 'external_dbs', 'dynamic_routing', 'directory_sync', 'google_integration', 'phones', 'web_widgets', 'file_storage', 'ai_local', 'ai_cloud', 'builtin_ai_agent', 'ai_voicemail', 'ai_call_analysis', 'ai_knowledge', 'health', 'call_quality', 'custom_dialplan', 'custom_configs', 'troubleshooting', 'call_modifiers', 'parking', 'paging', 'voicemail_blast'], true)) {
        return $role === 'admin';
    }

    // Plugin-backed delegable modules ('ms_teams' -> 'ms-teams', 'ai_tts' -> 'ai-tts'):
    // when a plugin is not enabled in sys_plugins, non-admin roles must never access
    // its pages or API endpoints even if sys_role_permissions grants them access.
    $pluginModuleSlugs = [
        'ms_teams' => 'ms-teams',
        'ai_tts'   => 'ai-tts',
    ];
    if ($role !== 'admin' && isset($pluginModuleSlugs[$module_key])) {
        if (!PluginState::isEnabled($pluginModuleSlugs[$module_key])) {
            return false;
        }
    }

    // Read-only viewer (read_only_admin) rule: can never change settings (edit) or delete (delete) in any module!
    // Per the user's request: "it must stay a viewer only and not be able to change settings."
    if ($role === 'read_only_admin' && ($action === 'edit' || $action === 'delete')) {
        return false;
    }

    // The 'push_settings' module:
    // holds the Google Cloud service account JSON private key.
    // Editing ('edit') and deleting ('delete') are open ONLY to the 'admin' role.
    if ($module_key === 'push_settings' && ($action === 'edit' || $action === 'delete')) {
        return $role === 'admin';
    }

    // Being on a fax number opens the fax pages for it, whatever the role: a person with a phone needs
    // no second account. Deleting stays a right of the role.
    if (in_array($module_key, ['fax_inbox', 'fax_send', 'fax_sent'], true) && $action !== 'delete'
        && ($module_key === 'fax_send' || $action !== 'edit') && userIsOnFaxNumber()) {
        return true;
    }

    $map = getRolePermissionsMap($role);

    // Read only admin fallback if not explicitly in table
    if ($role === 'read_only_admin' && !isset($map[$module_key])) {
        if ($action === 'view' || $action === 'access') return true;
        return false;
    }

    // Admin fallback: do NOT block admin by default on a module that was never
    // configured (newly added, no permission row in roles.php yet) — otherwise
    // the admin would be locked out of every newly added page.
    // If the module has a row (falls through below), that row's value applies.
    if ($role === 'admin' && !isset($map[$module_key])) {
        return true;
    }

    if (!isset($map[$module_key])) {
        return false;
    }

    $perm = $map[$module_key];
    return !empty($perm[$action]);
}

/**
 * Detect if an incoming POST request is strictly an entity deletion action.
 *
 * Security: inspects ONLY $_POST (never $_GET['action']), validates string types,
 * and returns false if any non-delete mutation submit key is present alongside a
 * delete key so a role with delete=1, edit=0 cannot smuggle a write action by
 * appending delete=1 or ?action=delete.
 */
function isPostDeleteRequest(): bool {
    $hasDeleteSignal = false;
    $hasNonDeleteAction = false;
    foreach ($_POST as $k => $v) {
        if (!is_string($k)) {
            continue;
        }
        if (str_starts_with($k, 'delete_') || str_starts_with($k, 'remove_') || str_starts_with($k, 'cancel_') || $k === 'delete') {
            $hasDeleteSignal = true;
            continue;
        }
        if (preg_match('/^(?:save|add|create|update|edit|toggle|reset|import|bulk|upload|enable|disable|send|generate|test|sync|apply|discard|assign|unblock|clear|rotate)_/', $k) === 1
            || $k === 'apply') {
            $hasNonDeleteAction = true;
        }
    }
    $reqAction = $_POST['action'] ?? '';
    if (is_string($reqAction) && $reqAction !== '') {
        if (str_starts_with($reqAction, 'delete_') || str_starts_with($reqAction, 'remove_') || str_starts_with($reqAction, 'cancel_') || $reqAction === 'delete') {
            $hasDeleteSignal = true;
        } else {
            $hasNonDeleteAction = true;
        }
    }
    return $hasDeleteSignal && !$hasNonDeleteAction;
}

/**
 * Guard function to enforce module permissions on pages
 */
function requireModulePermission($module_key, $action = 'access') {
    requireLogin();

    // NOTE: hasModulePermission() applies the nuanced logic to admin too (see
    // the comment there) — no separate unconditional admin shortcut needed here.
    $allowed = hasModulePermission($module_key, $action);

    // Block POST mutation if user lacks edit or delete permission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isPostDeleteRequest()) {
            if (!hasModulePermission($module_key, 'delete')) {
                if (function_exists('notify')) {
                    notify(t('auth.no_delete_module'), "danger");
                }
                header('Location: ' . safeLocalRedirect($_SERVER['REQUEST_URI'] ?? null));
                exit;
            }
        } elseif (!hasModulePermission($module_key, 'edit')) {
            if (function_exists('notify')) {
                notify(t('auth.no_edit_module'), "danger");
            }
            header('Location: ' . safeLocalRedirect($_SERVER['REQUEST_URI'] ?? null));
            exit;
        }
    }

    if (!$allowed) {
        require_once __DIR__ . '/src/ui_helpers.php';
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="' . getUserLanguage() . '"><head><title>403 - ' . t('auth.forbidden') . '</title><link rel="stylesheet" href="/assets/css/variables.css"><link rel="stylesheet" href="/assets/css/layout.css">' . uiStylesheets() . '<link rel="stylesheet" href="/assets/css/fontawesome.min.css"><link rel="stylesheet" href="/assets/css/style.css"></head>';
        echo '<body class="auth-body"><div class="auth-card" style="text-align:center; max-width:480px;">';
        echo '<h2 style="color:var(--danger);"><i class="fas fa-lock"></i> 403 - ' . t('auth.forbidden') . '</h2>';
        echo '<p style="margin:20px 0; color:var(--text-muted);">' . sprintf(t('auth.no_module_access'), htmlspecialchars($module_key)) . '</p>';
        echo '<a href="/" class="btn btn-primary"><i class="fas fa-arrow-left"></i> ' . t('auth.back_home') . '</a>';
        echo '</div></body></html>';
        exit;
    }
}

/**
 * Central requireRole function integrated with dynamic RBAC permissions
 */
function requireRole($allowed_roles) {
    $module_key = getModuleKeyForPage();
    $isApiRequest = ($module_key === 'cc') || str_starts_with((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/api/');
    if ($isApiRequest) {
        requireApiLogin();
    } else {
        requireLogin();
    }

    // NOTE: there used to be an unconditional shortcut for $user_role === 'admin' here.
    // hasModulePermission() now applies the same nuanced logic to admin too
    // (roles.php/system_users.php stay open unconditionally — a lockout
    // guard — on every other module the admin's DB permission applies, allowed
    // by default when there is no row), so admin goes through the general
    // flow below as well; no separate shortcut needed.
    // A user may have several roles (main + extra): any of them can open the page.
    $roles = userRoles();

    if (!is_array($allowed_roles)) {
        $allowed_roles = [$allowed_roles];
    }

    $forbidden = static function () use ($isApiRequest): void {
        http_response_code(403);
        if ($isApiRequest) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
            exit;
        }
        require_once __DIR__ . '/src/ui_helpers.php';
        echo '<!DOCTYPE html><html lang="' . getUserLanguage() . '"><head><title>' . t('auth.blocked') . '</title><link rel="stylesheet" href="/assets/css/variables.css"><link rel="stylesheet" href="/assets/css/layout.css">' . uiStylesheets() . '<link rel="stylesheet" href="/assets/css/fontawesome.min.css"><link rel="stylesheet" href="/assets/css/style.css"></head>';
        echo '<body class="auth-body"><div class="auth-card" style="text-align:center; max-width:480px;">';
        echo '<h2 style="color:var(--danger);"><i class="fas fa-lock"></i> 403 - ' . t('auth.forbidden') . '</h2>';
        echo '<p style="margin:20px 0; color:var(--text-muted);">' . t('auth.no_page_access') . '</p>';
        echo '<a href="/" class="btn btn-primary"><i class="fas fa-arrow-left"></i> ' . t('auth.back_home') . '</a>';
        echo '</div></body></html>';
        exit;
    };
    $enforcePostPerm = static function () use ($module_key, $isApiRequest, $forbidden): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return;
        }
        if (isPostDeleteRequest()) {
            if (!hasModulePermission($module_key, 'delete')) {
                if ($isApiRequest) {
                    $forbidden();
                }
                if (function_exists('notify')) {
                    notify(t('auth.no_delete_page'), "danger");
                }
                header('Location: ' . safeLocalRedirect($_SERVER['REQUEST_URI'] ?? null));
                exit;
            }
        } elseif (!hasModulePermission($module_key, 'edit')) {
            if ($isApiRequest) {
                $forbidden();
            }
            if (function_exists('notify')) {
                notify(t('auth.no_edit_page'), "danger");
            }
            header('Location: ' . safeLocalRedirect($_SERVER['REQUEST_URI'] ?? null));
            exit;
        }
    };
    // Explicitly set in roles.php for every one of the user's roles (closed, not just unconfigured).
    $setForAllRoles = static function (array $modules) use ($roles): bool {
        foreach ($roles as $r) {
            if (array_intersect_key(getRolePermissionsMap($r), array_flip($modules)) === []) {
                return false;
            }
        }
        return $roles !== [];
    };

    if ($module_key === 'cc') {
        if (array_diff($roles, ['read_only_admin']) === [] && !in_array('read_only_admin', $allowed_roles, true)) {
            $forbidden();
        }
        $readOnlyAllowed = in_array('read_only_admin', $allowed_roles, true);
        if ($readOnlyAllowed) {
            $cc_modules = ['cc_agent', 'queue_monitor', 'cc_board', 'queue_reports', 'queue_logs', 'pause_reports'];
            foreach ($cc_modules as $cm) {
                if (hasModulePermission($cm, 'access') || hasModulePermission($cm, 'view')) {
                    return;
                }
            }
            if ($setForAllRoles($cc_modules)) {
                $forbidden();
            }
        } else {
            // Mutating call-center actions must never pass via view-only board/report permissions.
            $cc_write_modules = ['cc_agent', 'queue_monitor'];
            foreach ($cc_write_modules as $cm) {
                if (hasModulePermission($cm, 'edit') || hasModulePermission($cm, 'access')) {
                    return;
                }
            }
            if ($setForAllRoles($cc_write_modules)) {
                $forbidden();
            }
        }
    }

    if (hasModulePermission($module_key, 'access')) {
        $enforcePostPerm();
        return;
    }

    // hasModulePermission() returned false above — but that did not tell apart
    // whether the role's access to this module was EXPLICITLY closed in
    // roles.php or the module was simply never configured for this role. If
    // it was explicitly closed, the fixed $allowed_roles list below must NEVER
    // override it — otherwise closing a role's access in roles.php did nothing
    // on pages whose fixed list names that role (inconsistent access behaviour).
    // With several roles: a role named in the list opens the page only when its
    // own access to the module is not set (closed) in roles.php.
    foreach ($roles as $r) {
        if (in_array($r, $allowed_roles, true) && !isset(getRolePermissionsMap($r)[$module_key])) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && array_diff($roles, ['read_only_admin']) === []) {
                if ($isApiRequest) {
                    $forbidden();
                }
                if (function_exists('notify')) {
                    notify(t('auth.no_edit_page'), "danger");
                }
                header('Location: ' . safeLocalRedirect($_SERVER['REQUEST_URI'] ?? null));
                exit;
            }
            return;
        }
    }
    $forbidden();
}

function getCurrentUser() {
    if (!isset($_SESSION['user_id'])) return null;
    $uid = (int) $_SESSION['user_id'];
    if ($uid <= 0) return null;
    $cache = &_authRequestCache();
    if (PHP_SAPI !== 'cli' && array_key_exists($uid, $cache['user'])) {
        return $cache['user'][$uid];
    }
    $db = getDB();
    $stmt = $db->prepare('SELECT u.id, u.username, u.full_name, u.email, u.extension, u.sip_password, u.role, u.can_listen_recordings, u.can_view_all_cdrs, u.can_view_queue_monitor, u.allowed_phone_mode, u.auto_answer_mode, u.auto_answer_allowed, u.outbound_group, u.permission_group_id, u.theme_preference, COALESCE(r.role_name, u.role) as role_display_name FROM sys_users u LEFT JOIN sys_roles r ON u.role = r.role_key WHERE u.id = ?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    if (PHP_SAPI !== 'cli') {
        $cache['user'][$uid] = $row;
    }
    return $row;
}
