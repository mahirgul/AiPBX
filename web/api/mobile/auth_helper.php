<?php
/**
 * Shared entry point of the mobile JSON API: response helpers and the
 * Bearer token issue/validation used by the Android and iOS apps.
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/core/PortalSecrets.php';
require_once __DIR__ . '/../../src/bootstrap_hooks.php';

/**
 * Common JSON/CORS headers; answers the CORS preflight (OPTIONS) and ends it.
 */
function mobileApiStart(string $methods = 'GET, POST, OPTIONS'): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-App-Language');
    header('Access-Control-Allow-Methods: ' . $methods);
    // Messages in the language picked in the app (X-App-Language: en|tr; else
    // Accept-Language); English when neither names a supported language.
    $lang = strtolower(substr((string) ($_SERVER['HTTP_X_APP_LANGUAGE'] ?? $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2));
    $GLOBALS['AIPBX_REQUEST_LANGUAGE'] = isset(UI_LANGUAGES[$lang]) ? $lang : DEFAULT_UI_LANGUAGE;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

/** Sends a JSON response with the given HTTP status and ends the request. */
function mobileJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Shorthand for an error response: {"success": false, "error": ...}. */
function mobileError(string $error, int $status, array $extra = []): never
{
    mobileJson(['success' => false] + $extra + ['error' => $error], $status);
}

/** JSON request body as an array (empty when the body is not JSON). */
function mobileInput(): array
{
    $json = json_decode((string) file_get_contents('php://input'), true);
    return is_array($json) ? $json : [];
}

function getMobileTokenSecret(): string
{
    return PortalSecrets::mobileTokenSecret();
}

/**
 * The signed text. With token_epoch 0 the old form ("id:exp") — so tokens
 * issued before the column was added stay valid. chat/auth.go does the same.
 */
function mobileTokenPayload(int $userId, int $expiresAt, int $epoch): string
{
    return $epoch > 0 ? "{$userId}:{$expiresAt}:{$epoch}" : "{$userId}:{$expiresAt}";
}

/**
 * Generate HMAC Bearer token for given user array or user ID
 */
function generateMobileToken($user, int $ttl = 2592000): string
{
    $userId = is_array($user) ? (int)$user['id'] : (int)$user;
    $stmt = getDB()->prepare('SELECT token_epoch FROM sys_users WHERE id = ?');
    $stmt->execute([$userId]);
    $epoch = (int) $stmt->fetchColumn();
    $expiresAt = time() + $ttl;
    $sig = hash_hmac('sha256', mobileTokenPayload($userId, $expiresAt, $epoch), getMobileTokenSecret());
    return base64_encode($userId . ':' . $expiresAt . ':' . $sig);
}

/**
 * Extract Bearer token from HTTP Authorization header or query parameter
 */
function getMobileBearerToken(): ?string
{
    $headers = null;
    if (isset($_SERVER['Authorization'])) {
        $headers = trim($_SERVER['Authorization']);
    } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
    } elseif (function_exists('apache_request_headers')) {
        $requestHeaders = apache_request_headers();
        $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));
        if (isset($requestHeaders['Authorization'])) {
            $headers = trim($requestHeaders['Authorization']);
        }
    }

    if (!empty($headers) && preg_match('/Bearer\s+(\S+)/i', $headers, $matches)) {
        return $matches[1];
    }

    return null;
}

/**
 * Validate HMAC Bearer token and return user array if valid
 */
function validateMobileToken(?string $token): ?array
{
    if (empty($token)) {
        return null;
    }

    $decoded = base64_decode($token, true);
    if ($decoded === false) {
        return null;
    }

    $parts = explode(':', $decoded);
    if (count($parts) !== 3) {
        return null;
    }

    [$userId, $expiresAt, $sig] = $parts;

    // Expiry check
    if (time() > (int)$expiresAt) {
        return null;
    }

    // DB user check - T-6: sip_password added so refresh.php does not return an empty password
    $db = getDB();
    $stmt = $db->prepare('SELECT id, username, full_name, email, role, extension, extension_type, sip_password, allowed_phone_mode, is_active, is_device, token_epoch FROM sys_users WHERE id = ?');
    $stmt->execute([(int)$userId]);
    $user = $stmt->fetch();

    if (!$user || empty($user['is_active']) || !empty($user['is_device'])) {
        return null;
    }

    // HMAC verification (token_epoch included — old tokens drop when the password is reset)
    $payload = mobileTokenPayload((int)$userId, (int)$expiresAt, (int)$user['token_epoch']);
    $expected_sig = hash_hmac('sha256', $payload, getMobileTokenSecret());

    if (!hash_equals($expected_sig, $sig) || $userId !== (string)(int)$userId) {
        return null;
    }

    // Hydrate multi-role set from sys_user_roles so mobile endpoints enforce full RBAC.
    $roles = [];
    try {
        $rStmt = $db->prepare('SELECT role_key FROM sys_user_roles WHERE user_id = ?');
        $rStmt->execute([(int) $user['id']]);
        $roles = array_values(array_filter(array_map('strval', $rStmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    } catch (\Throwable $e) {
        // Minimal schema fallback
    }
    if ($roles === [] && !empty($user['role'])) {
        $roles = [(string) $user['role']];
    }
    $user['roles'] = $roles;

    return $user;
}

/**
 * Checks whether a mobile-authenticated user holds a role (multi-role safe).
 */
function mobileUserHasRole(array $user, string $role): bool
{
    $roles = is_array($user['roles'] ?? null) && $user['roles'] !== []
        ? $user['roles']
        : array_filter([(string) ($user['role'] ?? '')]);
    return in_array($role, $roles, true);
}

/**
 * Checks RBAC module permissions for a mobile-authenticated user without needing a web session.
 * Enforces the read_only_admin write ban for edit/delete actions.
 */
function mobileUserHasPermission(array $user, string $module, string $action = 'view'): bool
{
    $fallbackRole = trim((string) ($user['role'] ?? ''));
    $roles = is_array($user['roles'] ?? null) && $user['roles'] !== []
        ? array_values($user['roles'])
        : ($fallbackRole !== '' ? [$fallbackRole] : []);
    if ($roles === []) {
        return false;
    }
    if (in_array('admin', $roles, true)) {
        return true;
    }
    if (in_array($action, ['edit', 'delete'], true) && array_diff($roles, ['read_only_admin']) === []) {
        return false;
    }
    $col = match ($action) {
        'access' => 'can_access',
        'view'   => 'can_view',
        'edit'   => 'can_edit',
        'delete' => 'can_delete',
        default  => null,
    };
    if ($col === null) {
        return false;
    }
    $in = implode(',', array_fill(0, count($roles), '?'));
    $stmt = getDB()->prepare("SELECT 1 FROM sys_role_permissions WHERE role_key IN ({$in}) AND module_key = ? AND {$col} = 1 LIMIT 1");
    $stmt->execute([...$roles, $module]);
    return (bool) $stmt->fetchColumn();
}

function requireMobilePermission(array $user, string $module, string $action = 'view'): void
{
    if (!mobileUserHasPermission($user, $module, $action)) {
        mobileError(t('api.err_no_permission'), 403);
    }
}

/**
 * Require valid mobile authentication or terminate with 401
 */
function requireMobileAuth(): array
{
    $token = getMobileBearerToken();
    $user = validateMobileToken($token);

    if (!$user) {
        header('Content-Type: application/json; charset=utf-8');
        mobileError(t('mobile_api.unauthorized'), 401);
    }

    return $user;
}

/**
 * Builds the standard session response package (token, SIP, TURN, push) for mobile clients.
 */
function buildMobileLoginResponse(array $user): array
{
    $token = generateMobileToken($user, 30 * 86400);

    $webrtc_suffix = getSystemSetting('webrtc_username_suffix', '-webrtc');
    $ws_path = getSystemSetting('pjsip_ws_path', '/ws');

    // Read from the database when the caller's query did not select it: a missing
    // column must not count as "every client allowed" (Google sign-in did that).
    if (!array_key_exists('allowed_phone_mode', $user)) {
        $st = getDB()->prepare('SELECT allowed_phone_mode FROM sys_users WHERE id = ?');
        $st->execute([(int) $user['id']]);
        $user['allowed_phone_mode'] = $st->fetchColumn() ?: null;
    }
    $mobil_allowed = in_array('mobil', parsePhoneModes($user['allowed_phone_mode'] ?? null), true);

    // Prefer configured canonical portal domain over untrusted Host header so an attacker
    // cannot poison ws_url / sip.domain via Host header spoofing.
    $configuredAuthority = '';
    $envDomain = trim((string) (function_exists('portalEnv') ? portalEnv('PORTAL_DOMAIN', '') : ''));
    $extDomain = trim((string) getSystemSetting('pjsip_external_domain', ''));
    $portalDomain = trim((string) getSystemSetting('portal_domain', ''));
    if ($envDomain !== '' || $extDomain !== '') {
        require_once dirname(__DIR__, 2) . '/src/services/ForgotPasswordService.php';
        $parsedCanonical = parse_url(ForgotPasswordService::portalUrl());
        if (is_array($parsedCanonical) && !empty($parsedCanonical['host'])) {
            $configuredAuthority = (string) $parsedCanonical['host'];
            if (!empty($parsedCanonical['port'])) {
                $configuredAuthority .= ':' . (int) $parsedCanonical['port'];
            }
        }
    } elseif ($portalDomain !== ''
        && !in_array(strtolower($portalDomain), ['localhost', '127.0.0.1', '::1'], true)
        && preg_match('/^(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9.-]+)(:\d{1,5})?$/', $portalDomain) === 1
    ) {
        $configuredAuthority = $portalDomain;
    }

    $rawHost = $configuredAuthority !== ''
        ? $configuredAuthority
        : trim((string) ($_SERVER['HTTP_HOST'] ?? ($portalDomain !== '' ? $portalDomain : 'localhost')));
    $parsedHost = $rawHost !== '' ? parse_url('https://' . $rawHost) : false;
    $parsedDomain = (is_array($parsedHost) && !empty($parsedHost['host'])) ? (string) $parsedHost['host'] : 'localhost';
    $parsedPort = (is_array($parsedHost) && !empty($parsedHost['port']))
        ? (int) $parsedHost['port']
        : null;
    $domain = trim($parsedDomain, '[]');
    $wsHost = str_contains($domain, ':') ? '[' . $domain . ']' : $domain;
    $wsAuthority = ($parsedPort !== null && $parsedPort !== 443) ? $wsHost . ':' . $parsedPort : $wsHost;

    // TURN over UDP 3478 and TURNS over 443, valid for 30 days (the app keeps it).
    $turn_host = defined('TURN_HOST') && TURN_HOST !== '' ? TURN_HOST : ($wsHost !== '' ? $wsHost : '127.0.0.1');
    $turn = $mobil_allowed ? turnIceServer((string) $user['extension'], 2592000, $turn_host) : null;

    $sipPort = 5060;
    try {
        $portVal = getDB()->query("SELECT data FROM pjsipsettings WHERE keyword = 'bindport' LIMIT 1")->fetchColumn();
        $parsedSipPort = is_numeric($portVal) ? (int) $portVal : 0;
        if ($parsedSipPort >= 1 && $parsedSipPort <= 65535) {
            $sipPort = $parsedSipPort;
        }
    } catch (\Throwable $e) {
        // Keep default 5060 when pjsipsettings is unavailable.
    }

    $push_config = [
        'enabled' => getSystemSetting('push_enabled', '0') === '1',
        'provider' => getSystemSetting('push_provider', 'none'),
        'fcm_project_id' => getSystemSetting('push_fcm_project_id', ''),
        'fcm_app_id' => getSystemSetting('push_fcm_app_id', ''),
        'fcm_api_key' => getSystemSetting('push_fcm_api_key', ''),
        'fcm_sender_id' => getSystemSetting('push_fcm_sender_id', ''),
    ];

    return [
        'success' => true,
        'token' => $token,
        'user' => [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'full_name' => $user['full_name'],
            'email' => $user['email'] ?? null,
            'extension' => $user['extension'],
            'role' => $user['role']
        ],
        'sip' => [
            'extension' => $user['extension'],
            'sip_username' => $user['extension'] . '-mob-webrtc',
            'native_sip_username' => $user['extension'],
            'webrtc_username' => $user['extension'] . '-mob-webrtc',
            'sip_password' => $mobil_allowed ? ($user['sip_password'] ?? '') : '',
            'domain' => $domain,
            'sip_port' => $sipPort,
            'ws_url' => 'wss://' . $wsAuthority . $ws_path,
            'turn' => $turn
        ],
        'push_config' => $push_config
    ];
}

/**
 * Video calls for the apps: on for the PBX (Admin -> Asterisk -> Video) and
 * allowed in the user's phone modes, with the PBX's resolution and frame rate.
 */
function mobileVideoSettings(?string $phoneModes): array
{
    return [
        'enabled' => getSystemSetting('video_calls_enabled', '0') === '1' && in_array('video', parsePhoneModes($phoneModes ?? 'both'), true),
        'resolution' => getSystemSetting('video_max_resolution', '1280x720'),
        'fps' => (int) getSystemSetting('video_max_framerate', '24'),
    ];
}
