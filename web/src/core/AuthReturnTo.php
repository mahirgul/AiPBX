<?php

declare(strict_types=1);

require_once __DIR__ . '/PortalHooks.php';
require_once __DIR__ . '/PluginState.php';

/**
 * L2 kernel helper for safe session-expiry → /login → post-login `return_to` redirects.
 *
 * Centralizes validation, capture, login URL generation, single-use consumption, and
 * post-login RBAC verification so every auth flow (password, 2FA, Passkey, Google,
 * Microsoft, OIDC, SAML) shares one loop-proof, open-redirect-proof contract without
 * coupling L2 kernel code to L3 services or PluginManager.
 */
final class AuthReturnTo
{
    public const SESSION_KEY = 'return_to';
    public const SESSION_AT_KEY = 'return_to_at';
    public const MAX_TTL_SECONDS = 1800;
    public const MAX_URI_LENGTH = 512;

    /** Exact paths that must never be stored or replayed after sign-in. */
    private const EXCLUDED_PATHS = [
        '/'                => true,
        '/index.php'       => true,
        '/login'           => true,
        '/login-2fa'       => true,
        '/logout'          => true,
        '/force-reset'     => true,
        '/reset-password'  => true,
        '/forgot-password' => true,
        '/mobile-login'    => true,
        '/set-language'    => true,
        '/accept-license'  => true,
    ];

    /** Path prefixes that must never be stored or replayed after sign-in. */
    private const EXCLUDED_PREFIXES = [
        '/auth/',
        '/api/',
        '/chat/api/',
        '/provision',
        '/widget-api',
        '/meet',
        '/assets/',
        '/.well-known/',
    ];

    /** Transient query keys stripped before storing/replaying return_to. */
    private const STRIPPED_QUERY_KEYS = [
        'spa'        => true,
        'return_to'  => true,
        'timeout'    => true,
        'signed_out' => true,
        'recovery'   => true,
        'logout'     => true,
    ];

    /**
     * Unconfigured-module fallback roles mirroring auth.php::requireRole() so
     * standard role home pages remain accessible on minimal DB schemas while
     * never overriding an explicit deny in sys_role_permissions.
     *
     * @var array<string, list<string>>
     */
    private const UNCONFIGURED_ROLE_ALLOW = [
        'dashboard'     => ['admin'],
        'cc_agent'      => ['admin', 'cc_manager', 'cc_agent'],
        'queue_monitor' => ['admin', 'cc_manager'],
        'cc_board'      => ['admin', 'cc_manager'],
        'fax_inbox'     => ['admin', 'fax_user'],
        'fax_send'      => ['admin', 'fax_user'],
        'fax_sent'      => ['admin', 'fax_user'],
    ];

    /** @var array<string, mixed>|null */
    private static ?array $routesCache = null;

    /**
     * Returns the canonical route table from web/src/routes.php (cached per request).
     *
     * @return array<string, mixed>
     */
    private static function routes(): array
    {
        if (self::$routesCache === null) {
            $table = require dirname(__DIR__) . '/routes.php';
            self::$routesCache = is_array($table) ? $table : [];
        }
        return self::$routesCache;
    }

    /**
     * Validates and normalizes a candidate same-origin portal target URL.
     *
     * Returns a clean relative path (plus safe query string) if and only if:
     *  - it stays strictly same-origin with no control chars, backslashes, or schemes,
     *  - it is NOT an auth, logout, API, asset, or loop-prone route, and
     *  - its path matches a real portal route in routes.php (or /plugins/<slug> or /apps/<slug>).
     */
    public static function sanitize(?string $uri): ?string
    {
        if (!is_string($uri)) {
            return null;
        }
        $uri = trim($uri);
        if ($uri === '' || strlen($uri) > self::MAX_URI_LENGTH) {
            return null;
        }
        if (
            preg_match('/[\x00-\x1f\x7f]/', $uri) === 1
            || preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $uri) === 1
        ) {
            return null;
        }
        if ($uri[0] !== '/' || (isset($uri[1]) && ($uri[1] === '/' || $uri[1] === '\\'))) {
            return null;
        }
        if (str_contains($uri, '\\')) {
            return null;
        }

        $parsed = parse_url($uri);
        if (
            !is_array($parsed)
            || isset($parsed['scheme'])
            || isset($parsed['host'])
            || isset($parsed['port'])
            || isset($parsed['user'])
            || isset($parsed['pass'])
        ) {
            return null;
        }

        $rawPath = (string) ($parsed['path'] ?? '');
        if (
            $rawPath === ''
            || $rawPath[0] !== '/'
            || str_contains($rawPath, '//')
            || str_contains($rawPath, '..')
            || preg_match('/%(?:2f|5c)/i', $rawPath) === 1
        ) {
            return null;
        }

        $path = rtrim($rawPath, '/');
        if ($path === '' || str_ends_with(strtolower($path), '.php')) {
            return null;
        }

        if (isset(self::EXCLUDED_PATHS[$path])) {
            return null;
        }
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if ($path === rtrim($prefix, '/') || str_starts_with($path, $prefix)) {
                return null;
            }
        }

        $routes = self::routes();
        $isKnownRoute = isset($routes[$path]) && is_array($routes[$path]);
        $isPluginRoute = !$isKnownRoute
            && preg_match('#^/(?:plugins|apps)/[a-z0-9][a-z0-9-]{1,48}$#D', $path) === 1;
        if (!$isKnownRoute && !$isPluginRoute) {
            return null;
        }

        $cleanQuery = '';
        if (isset($parsed['query']) && $parsed['query'] !== '') {
            $kept = [];
            foreach (explode('&', (string) $parsed['query']) as $part) {
                if ($part === '') {
                    continue;
                }
                $eqPos = strpos($part, '=');
                $rawKey = $eqPos === false ? $part : substr($part, 0, $eqPos);
                $key = strtolower(rawurldecode($rawKey));
                if (isset(self::STRIPPED_QUERY_KEYS[$key])) {
                    continue;
                }
                $kept[] = $part;
            }
            $cleanQuery = implode('&', $kept);
        }

        $clean = $cleanQuery !== '' ? ($path . '?' . $cleanQuery) : $path;
        if (strlen($clean) > self::MAX_URI_LENGTH) {
            return null;
        }
        if (function_exists('safeLocalRedirect') && safeLocalRedirect($clean, '') === '') {
            return null;
        }
        return $clean;
    }

    /**
     * Extracts a safe return_to target for the current HTTP request, or null when
     * the request is not an interactive GET portal page (e.g. POST or JSON API).
     */
    public static function currentRequestTarget(): ?string
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET') {
            return null;
        }
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $isSpa = !empty($_SERVER['HTTP_X_SPA_REQUEST']);
        if (!$isSpa && str_contains($accept, 'application/json') && !str_contains($accept, 'text/html')) {
            return null;
        }
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : null;
        return self::sanitize($uri);
    }

    /**
     * Builds the /login redirect URL preserving optional timeout=1 and sanitized return_to.
     */
    public static function loginUrl(bool $timeout = false, ?string $returnTo = null): string
    {
        $params = [];
        if ($timeout) {
            $params['timeout'] = '1';
        }
        $safe = self::sanitize($returnTo);
        if ($safe !== null) {
            $params['return_to'] = $safe;
        }
        return $params === [] ? '/login' : ('/login?' . http_build_query($params));
    }

    /**
     * Stores a sanitized return_to target in the current session with a freshness timestamp.
     */
    public static function capture(?string $raw): ?string
    {
        $safe = self::sanitize($raw);
        if ($safe !== null) {
            $_SESSION[self::SESSION_KEY] = $safe;
            $_SESSION[self::SESSION_AT_KEY] = time();
        }
        return $safe;
    }

    /**
     * Clears any pending post-login redirect from the session.
     */
    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY], $_SESSION[self::SESSION_AT_KEY]);
    }

    /**
     * Reads the pending return_to target without consuming it (enforcing TTL and validation).
     */
    public static function peek(?int $now = null): ?string
    {
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            return null;
        }
        $ts = isset($_SESSION[self::SESSION_AT_KEY]) ? (int) $_SESSION[self::SESSION_AT_KEY] : 0;
        $clock = $now ?? time();
        if ($ts > 0 && ($clock - $ts) > self::MAX_TTL_SECONDS) {
            self::clear();
            return null;
        }
        $safe = self::sanitize($_SESSION[self::SESSION_KEY]);
        if ($safe === null) {
            self::clear();
        }
        return $safe;
    }

    /**
     * Checks whether the authenticated user is allowed to open $safeTarget so a
     * different role signing in on the same browser never lands on a 403/404 page.
     *
     * @param array<string, mixed>|null $user
     */
    public static function canUserAccessTarget(string $safeTarget, ?array $user = null): bool
    {
        $path = rtrim((string) parse_url($safeTarget, PHP_URL_PATH), '/');
        if ($path === '') {
            return false;
        }

        $roles = self::resolveRoles($user);
        if ($roles === []) {
            return false;
        }
        $isAdmin = in_array('admin', $roles, true);

        if (preg_match('#^/plugins/([a-z0-9][a-z0-9-]{1,48})$#D', $path, $m) === 1) {
            return $isAdmin && PluginState::isInstalled($m[1]);
        }

        if (preg_match('#^/apps/([a-z0-9][a-z0-9-]{1,48})$#D', $path, $m) === 1) {
            if (!PluginState::isEnabled($m[1])) {
                return false;
            }
            $effectiveUser = $user ?? (function_exists('getCurrentUser') ? (array) (getCurrentUser() ?: []) : []);
            $allowed = PortalHooks::query('auth.user_app_accessible', $m[1], $effectiveUser);
            return is_bool($allowed) ? $allowed : true;
        }

        $routes = self::routes();
        $entry = $routes[$path] ?? null;
        if (!is_array($entry) || empty($entry['module'])) {
            return false;
        }
        $moduleFile = (string) $entry['module'];

        if ($moduleFile === 'security.php') {
            return true;
        }

        $moduleKey = function_exists('getModuleKeyForPage')
            ? (string) getModuleKeyForPage($moduleFile)
            : str_replace('.php', '', $moduleFile);

        if ($moduleFile === 'chat.php') {
            $ext = trim((string) (($user['extension'] ?? null) ?? ($_SESSION['extension'] ?? '')));
            if ($ext === '') {
                return false;
            }
            return self::anyRoleHasPermission($roles, 'chat', 'view')
                || self::anyRoleHasPermission($roles, 'chat', 'access');
        }

        if ($moduleFile === 'my_phone.php') {
            return self::anyRoleHasPermission($roles, 'my_phone', 'view')
                || self::anyRoleHasPermission($roles, 'my_phone', 'access');
        }

        if (self::anyRoleHasPermission($roles, $moduleKey, 'access')) {
            return true;
        }

        $fallbackRoles = self::UNCONFIGURED_ROLE_ALLOW[$moduleKey] ?? null;
        if ($fallbackRoles !== null && function_exists('getRolePermissionsMap')) {
            foreach ($roles as $r) {
                if (in_array($r, $fallbackRoles, true) && !isset(getRolePermissionsMap($r)[$moduleKey])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Consumes (single-use) any pending return_to target and returns either the
     * validated, RBAC-permitted destination or the user's role home / fallback path.
     *
     * @param array<string, mixed>|null $user
     */
    public static function consume(
        ?string $fallback = null,
        ?array $user = null,
        ?string $candidate = null,
        ?int $now = null
    ): string {
        $role = (string) (($user['role'] ?? null) ?? ($_SESSION['user_role'] ?? 'user'));
        $roleHome = function_exists('roleHomePath') ? roleHomePath($role) : '/dashboard';
        $default = ($fallback !== null && $fallback !== '')
            ? (function_exists('safeLocalRedirect') ? safeLocalRedirect($fallback, $roleHome) : $fallback)
            : $roleHome;

        $target = self::peek($now);
        self::clear();

        if ($target === null && $candidate !== null) {
            $target = self::sanitize($candidate);
        }
        if ($target === null) {
            return $default;
        }
        if (!self::canUserAccessTarget($target, $user)) {
            return $default;
        }
        return $target;
    }

    /**
     * @param array<string, mixed>|null $user
     * @return list<string>
     */
    private static function resolveRoles(?array $user): array
    {
        $sessionUid = (int) ($_SESSION['user_id'] ?? 0);
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;

        if ($user === null || ($sessionUid > 0 && $userId === $sessionUid)) {
            if (function_exists('userRoles')) {
                $roles = userRoles();
                if ($roles !== []) {
                    return $roles;
                }
            }
        }

        if (is_array($user)) {
            $mainRole = trim((string) ($user['role'] ?? ''));
            if ($mainRole === '') {
                return [];
            }
            if ($userId > 0 && function_exists('loadUserRoles')) {
                return loadUserRoles($userId, $mainRole);
            }
            return [$mainRole];
        }

        return [];
    }

    /**
     * @param list<string> $roles
     */
    private static function anyRoleHasPermission(array $roles, string $moduleKey, string $action): bool
    {
        if (!function_exists('roleHasModulePermission')) {
            return in_array('admin', $roles, true);
        }
        foreach ($roles as $role) {
            if (roleHasModulePermission($role, $moduleKey, $action)) {
                return true;
            }
        }
        return false;
    }
}
