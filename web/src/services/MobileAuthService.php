<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/core/PortalSecrets.php';

/**
 * L2 stateless mobile authentication, RBAC, and login payload builder.
 *
 * Extracted from `web/api/mobile/auth_helper.php` so domain controllers and
 * services (`ChatController`, `QrLoginService`, `api/chat_token.php`, and
 * `api/mobile/*`) depend downward on an L2 service instead of upward on an
 * HTTP API entry point.
 */
final class MobileAuthService
{
    public static function tokenSecret(): string
    {
        return PortalSecrets::mobileTokenSecret();
    }

    /**
     * Signed token payload. With token_epoch 0 uses the legacy form ("id:exp")
     * matching `chat/auth.go`.
     */
    public static function tokenPayload(int $userId, int $expiresAt, int $epoch): string
    {
        return $epoch > 0 ? "{$userId}:{$expiresAt}:{$epoch}" : "{$userId}:{$expiresAt}";
    }

    /**
     * Generate an HMAC Bearer token for a user row or numeric user ID.
     *
     * @param array<string, mixed>|int|string $user
     */
    public static function generateToken(array|int|string $user, int $ttl = 2592000): string
    {
        return self::signToken($user, $ttl, self::tokenSecret());
    }

    /**
     * Key of the web chat's tokens (the chat page and the portal's chat widget). The chat
     * service accepts them like a mobile token; the mobile API (validateToken()) does not, so a
     * web chat token cannot be renewed into a 30-day mobile token through /api/mobile/refresh.php
     * nor read the SIP password.
     */
    public static function chatWebSecret(): string
    {
        return hash_hmac('sha256', 'chat-web', self::tokenSecret());
    }

    /**
     * A token for the web chat only (see chatWebSecret()).
     *
     * @param array<string, mixed>|int|string $user
     */
    public static function generateChatToken(array|int|string $user, int $ttl = 86400): string
    {
        return self::signToken($user, $ttl, self::chatWebSecret());
    }

    /** @param array<string, mixed>|int|string $user */
    private static function signToken(array|int|string $user, int $ttl, string $secret): string
    {
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : (int) $user;
        $stmt = getDB()->prepare('SELECT token_epoch FROM sys_users WHERE id = ?');
        $stmt->execute([$userId]);
        $epoch = (int) $stmt->fetchColumn();
        $expiresAt = time() + $ttl;
        $sig = hash_hmac('sha256', self::tokenPayload($userId, $expiresAt, $epoch), $secret);
        return base64_encode($userId . ':' . $expiresAt . ':' . $sig);
    }

    /**
     * Validate an HMAC Bearer token and return the hydrated user record (with
     * primary `role` preserved and multi-role `roles` array merged from `sys_user_roles`),
     * or null when invalid, expired, disabled, or device-only.
     *
     * @return array<string, mixed>|null
     */
    public static function validateToken(?string $token): ?array
    {
        if ($token === null || $token === '') {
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

        if (time() > (int) $expiresAt) {
            return null;
        }

        $db = getDB();
        $stmt = $db->prepare(
            'SELECT id, username, full_name, email, role, extension, extension_type, sip_password,
                    allowed_phone_mode, is_active, is_device, must_reset_password, token_epoch
             FROM sys_users WHERE id = ?'
        );
        $stmt->execute([(int) $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || empty($user['is_active']) || !empty($user['is_device'])) {
            return null;
        }

        $payload = self::tokenPayload((int) $userId, (int) $expiresAt, (int) $user['token_epoch']);
        $expectedSig = hash_hmac('sha256', $payload, self::tokenSecret());

        if (!hash_equals($expectedSig, $sig) || $userId !== (string) (int) $userId) {
            return null;
        }

        // Preserve primary sys_users.role and append any secondary roles from sys_user_roles.
        $roles = [];
        $primaryRole = trim((string) ($user['role'] ?? ''));
        if ($primaryRole !== '') {
            $roles[] = $primaryRole;
        }
        try {
            $rStmt = $db->prepare('SELECT role_key FROM sys_user_roles WHERE user_id = ? ORDER BY role_key');
            $rStmt->execute([(int) $user['id']]);
            foreach ($rStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sr) {
                $srStr = trim((string) $sr);
                if ($srStr !== '' && !in_array($srStr, $roles, true)) {
                    $roles[] = $srStr;
                }
            }
        } catch (\Throwable $e) {
            // Minimal schema fallback
        }
        $user['roles'] = $roles;

        return $user;
    }

    /**
     * Resolved role list for a mobile-authenticated user.
     *
     * @param array<string, mixed> $user
     * @return list<string>
     */
    public static function rolesOf(array $user): array
    {
        $roles = [];
        $primary = trim((string) ($user['role'] ?? ''));
        if ($primary !== '') {
            $roles[] = $primary;
        }
        if (is_array($user['roles'] ?? null)) {
            foreach ($user['roles'] as $r) {
                $rStr = trim((string) $r);
                if ($rStr !== '' && !in_array($rStr, $roles, true)) {
                    $roles[] = $rStr;
                }
            }
        }
        return $roles;
    }

    /**
     * Checks whether a mobile-authenticated user holds a role (multi-role safe).
     *
     * @param array<string, mixed> $user
     */
    public static function userHasRole(array $user, string $role): bool
    {
        return in_array($role, self::rolesOf($user), true);
    }

    /**
     * Stateless per-role RBAC permission check for mobile-authenticated users.
     * Evaluates `read_only_admin` per-role so a multi-role user never inherits
     * edit/delete rights from `read_only_admin`.
     *
     * @param array<string, mixed> $user
     */
    public static function userHasPermission(array $user, string $module, string $action = 'view'): bool
    {
        $roles = self::rolesOf($user);
        if ($roles === []) {
            return false;
        }
        if (in_array('admin', $roles, true)) {
            return true;
        }
        $isWrite = in_array($action, ['edit', 'delete'], true);
        $effectiveRoles = $isWrite
            ? array_values(array_filter($roles, static fn(string $r): bool => $r !== 'read_only_admin'))
            : $roles;
        if ($effectiveRoles === []) {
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
        $in = implode(',', array_fill(0, count($effectiveRoles), '?'));
        $stmt = getDB()->prepare("SELECT 1 FROM sys_role_permissions WHERE role_key IN ({$in}) AND module_key = ? AND {$col} = 1 LIMIT 1");
        $stmt->execute([...$effectiveRoles, $module]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Stateless check matching `canOperateOwnCallCenterAgent()` in `auth.php`
     * without touching `$_SESSION`.
     *
     * @param array<string, mixed> $user
     */
    public static function canOperateOwnAgent(array $user, string $extension): bool
    {
        $roles = self::rolesOf($user);
        $nonRoRoles = array_values(array_filter($roles, static fn(string $r): bool => $r !== 'read_only_admin'));
        if ($nonRoRoles === []) {
            return false;
        }
        if (in_array('admin', $nonRoRoles, true)) {
            return true;
        }
        $in = implode(',', array_fill(0, count($nonRoRoles), '?'));
        $stmt = getDB()->prepare("SELECT 1 FROM sys_role_permissions WHERE role_key IN ({$in}) AND module_key = 'cc_agent' AND can_access = 1 LIMIT 1");
        $stmt->execute($nonRoRoles);
        if ((bool) $stmt->fetchColumn()) {
            return true;
        }

        $ext = (string) preg_replace('/[^0-9]/', '', $extension);
        if ($ext === '') {
            return false;
        }
        try {
            $qStmt = getDB()->query('SELECT members_json, static_members_json FROM pbx_queues WHERE is_active = 1');
            foreach ($qStmt ? $qStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                foreach (['members_json', 'static_members_json'] as $col) {
                    $mArr = json_decode((string) ($row[$col] ?? '[]'), true);
                    if (is_array($mArr) && in_array($ext, array_map('strval', $mArr), true)) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    /**
     * Builds the standard session response package (token, SIP, TURN, push) for mobile clients.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function buildLoginResponse(array $user): array
    {
        $token = self::generateToken($user, 30 * 86400);

        $wsPath = getSystemSetting('pjsip_ws_path', '/ws');

        if (!array_key_exists('allowed_phone_mode', $user)) {
            $st = getDB()->prepare('SELECT allowed_phone_mode FROM sys_users WHERE id = ?');
            $st->execute([(int) $user['id']]);
            $user['allowed_phone_mode'] = $st->fetchColumn() ?: null;
        }
        // A viewer-only account (read_only_admin) gets no SIP credentials, as on the web phone
        // (api/sip_credentials.php): the app signs in for chat and directory only.
        $roles = self::rolesOf($user);
        if (!is_array($user['roles'] ?? null)) {
            try {
                $st = getDB()->prepare('SELECT role_key FROM sys_user_roles WHERE user_id = ?');
                $st->execute([(int) ($user['id'] ?? 0)]);
                $roles = array_values(array_unique(array_merge($roles, array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []))));
            } catch (\Throwable $e) {
                // Minimal schema: the primary role alone.
            }
        }
        $viewerOnly = $roles !== [] && array_diff($roles, ['read_only_admin']) === [];
        $mobilAllowed = !$viewerOnly && in_array('mobil', parsePhoneModes($user['allowed_phone_mode'] ?? null), true);

        // Prefer configured canonical portal domain over untrusted Host header so an attacker
        // cannot poison ws_url / sip.domain via Host header spoofing.
        $configuredAuthority = '';
        $envDomain = trim((string) (function_exists('portalEnv') ? portalEnv('PORTAL_DOMAIN', '') : ''));
        $extDomain = trim((string) getSystemSetting('pjsip_external_domain', ''));
        $portalDomain = trim((string) getSystemSetting('portal_domain', ''));
        if ($envDomain !== '' || $extDomain !== '') {
            $parsedCanonical = parse_url(portalBaseUrl());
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

        $turnHost = defined('TURN_HOST') && TURN_HOST !== '' ? TURN_HOST : ($wsHost !== '' ? $wsHost : '127.0.0.1');
        $turn = $mobilAllowed ? turnIceServer((string) $user['extension'], 2592000, $turnHost) : null;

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

        $pushEnabled = getSystemSetting('push_enabled', '0') === '1';
        $rawProvider = (string) getSystemSetting('push_provider', 'none');
        if ($pushEnabled && $rawProvider === 'relay') {
            require_once __DIR__ . '/push/RelayPushProvider.php';
            $relayFcm = \App\Services\Push\RelayPushProvider::fetchFcmClientConfig();
            $pushConfig = [
                'enabled'        => $relayFcm !== null,
                'provider'       => $relayFcm !== null ? 'fcm' : 'none',
                'fcm_project_id' => (string) ($relayFcm['project_id'] ?? ''),
                'fcm_app_id'     => (string) ($relayFcm['app_id'] ?? ''),
                'fcm_api_key'    => (string) ($relayFcm['api_key'] ?? ''),
                'fcm_sender_id'  => (string) ($relayFcm['sender_id'] ?? ''),
            ];
        } else {
            $pushConfig = [
                'enabled'        => $pushEnabled,
                'provider'       => $rawProvider === 'fcm' ? 'fcm' : 'none',
                'fcm_project_id' => getSystemSetting('push_fcm_project_id', ''),
                'fcm_app_id'     => getSystemSetting('push_fcm_app_id', ''),
                'fcm_api_key'    => getSystemSetting('push_fcm_api_key', ''),
                'fcm_sender_id'  => getSystemSetting('push_fcm_sender_id', ''),
            ];
        }

        return [
            'success' => true,
            'token'   => $token,
            'user'    => [
                'id'        => (int) $user['id'],
                'username'  => $user['username'],
                'full_name' => $user['full_name'],
                'email'     => $user['email'] ?? null,
                'extension' => $user['extension'],
                'role'      => $user['role'],
            ],
            'sip' => [
                'extension'           => $user['extension'],
                'sip_username'        => $user['extension'] . '-mob-webrtc',
                'native_sip_username' => $user['extension'],
                'webrtc_username'     => $user['extension'] . '-mob-webrtc',
                'sip_password'        => $mobilAllowed ? ($user['sip_password'] ?? '') : '',
                'domain'              => $domain,
                'sip_port'            => $sipPort,
                'ws_url'              => 'wss://' . $wsAuthority . $wsPath,
                'turn'                => $turn,
            ],
            'push_config' => $pushConfig,
        ];
    }

    /**
     * @return array{enabled: bool, resolution: string, fps: int}
     */
    public static function videoSettings(?string $phoneModes): array
    {
        return [
            'enabled'    => getSystemSetting('video_calls_enabled', '0') === '1' && in_array('video', parsePhoneModes($phoneModes ?? 'both'), true),
            'resolution' => getSystemSetting('video_max_resolution', '1280x720'),
            'fps'        => (int) getSystemSetting('video_max_framerate', '24'),
        ];
    }
}
