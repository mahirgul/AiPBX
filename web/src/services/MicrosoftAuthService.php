<?php
require_once __DIR__ . '/../core/PluginManager.php';
require_once __DIR__ . '/GoogleAuthService.php';
require_once __DIR__ . '/ForgotPasswordService.php';

/**
 * Microsoft Entra ID / Microsoft 365 OAuth 2.0 Sign-In Service.
 */
class MicrosoftAuthService
{
    public const SLUG = 'microsoft-auth';

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        return PluginManager::getAllSettings(self::SLUG);
    }

    public static function isEnabled(): bool
    {
        if (!PluginManager::isEnabled(self::SLUG)) {
            return false;
        }
        $s = self::settings();
        return (($s['enabled'] ?? '0') === '1') && trim((string) ($s['client_id'] ?? '')) !== '';
    }

    public static function getTenant(): string
    {
        $t = trim((string) (self::settings()['tenant_id'] ?? 'common'));
        return preg_match('/^[a-zA-Z0-9._-]+$/', $t) ? $t : 'common';
    }

    public static function getRedirectUri(): string
    {
        return rtrim(ForgotPasswordService::portalUrl(), '/') . '/auth/microsoft/callback';
    }

    public static function getAuthUrl(): string
    {
        $s = self::settings();
        $state = bin2hex(random_bytes(24));
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        $_SESSION['microsoft_oauth_state'] = $state;
        $_SESSION['microsoft_oauth_state_at'] = time();
        $_SESSION['microsoft_oauth_nonce'] = bin2hex(random_bytes(24));
        $_SESSION['microsoft_oauth_verifier'] = $codeVerifier;

        $params = [
            'client_id'             => trim((string) ($s['client_id'] ?? '')),
            'response_type'         => 'code',
            'redirect_uri'          => self::getRedirectUri(),
            'response_mode'         => 'query',
            'scope'                 => 'openid profile email User.Read',
            'state'                 => $state,
            'nonce'                 => $_SESSION['microsoft_oauth_nonce'],
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
        ];
        return 'https://login.microsoftonline.com/' . rawurlencode(self::getTenant()) . '/oauth2/v2.0/authorize?' . http_build_query($params);
    }

    public static function verifyState(string $state): bool
    {
        $expected = (string) ($_SESSION['microsoft_oauth_state'] ?? '');
        $at = (int) ($_SESSION['microsoft_oauth_state_at'] ?? 0);
        unset($_SESSION['microsoft_oauth_state'], $_SESSION['microsoft_oauth_state_at']);
        if ($state === '' || $expected === '' || (time() - $at) > 600) {
            unset($_SESSION['microsoft_oauth_nonce'], $_SESSION['microsoft_oauth_verifier']);
            return false;
        }
        $valid = hash_equals($expected, $state);
        if (!$valid) {
            unset($_SESSION['microsoft_oauth_nonce'], $_SESSION['microsoft_oauth_verifier']);
        }
        return $valid;
    }

    /** @return array<string, mixed>|null */
    public static function exchangeCode(string $code): ?array
    {
        $s = self::settings();
        $codeVerifier = (string) ($_SESSION['microsoft_oauth_verifier'] ?? '');
        unset($_SESSION['microsoft_oauth_verifier']);
        $postFields = [
            'client_id'     => trim((string) ($s['client_id'] ?? '')),
            'client_secret' => trim((string) ($s['client_secret'] ?? '')),
            'code'          => $code,
            'redirect_uri'  => self::getRedirectUri(),
            'grant_type'    => 'authorization_code',
        ];
        if ($codeVerifier !== '') {
            $postFields['code_verifier'] = $codeVerifier;
        }
        $url = 'https://login.microsoftonline.com/' . rawurlencode(self::getTenant()) . '/oauth2/v2.0/token';
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST            => true,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_TIMEOUT         => 12,
            CURLOPT_POSTFIELDS      => http_build_query($postFields),
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (!is_string($raw) || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** @return array{email: string, name: string, identity_key: string, app_key: string, email_verified: bool}|null */
    public static function resolveProfile(array $tokenData): ?array
    {
        require_once __DIR__ . '/OidcAuthService.php';
        $nonce = (string) ($_SESSION['microsoft_oauth_nonce'] ?? '');
        unset($_SESSION['microsoft_oauth_nonce']);
        $token = $tokenData['id_token'] ?? null;
        if ($nonce === '' || !is_string($token)) {
            return null;
        }
        $raw = OidcAuthService::parseJwtClaims($token);
        $tenantId = $raw['tid'] ?? '';
        if (!is_string($tenantId) || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $tenantId)) {
            return null;
        }
        $base = 'https://login.microsoftonline.com/';
        $issuer = $base . $tenantId . '/v2.0';
        $configured = strtolower(self::getTenant());
        $personal = $tenantId === '9188040d-6c67-4c5b-b112-36a304b66dad';
        $tenantAllowed = match ($configured) {
            'common' => true,
            'organizations' => !$personal,
            'consumers' => $personal,
            default => $tenantId === $configured,
        };
        if (!$tenantAllowed && str_contains($configured, '.')) {
            $metadata = OidcAuthService::getFixedProviderDiscovery(self::SLUG, $base . rawurlencode($configured) . '/v2.0');
            $tenantAllowed = ($metadata['issuer'] ?? null) === $issuer;
        }
        if (!$tenantAllowed || ($raw['iss'] ?? null) !== $issuer) {
            return null;
        }
        $clientId = trim((string) (self::settings()['client_id'] ?? ''));
        $claims = OidcAuthService::verifyProviderToken(
            $token, $clientId, $base . 'common/discovery/v2.0/keys', $issuer, self::SLUG, $nonce,
            static fn(array $key): bool => in_array($key['issuer'] ?? '', [$issuer, $base . '{tenantid}/v2.0'], true)
        );
        if ($claims === null) {
            return null;
        }
        $emailVerified = self::isClaimsEmailVerified($claims);
        $email = trim((string) ($claims['email'] ?? ($claims['preferred_username'] ?? ($claims['upn'] ?? ''))));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $name = trim((string) ($claims['name'] ?? ''));
        return [
            'email' => strtolower($email),
            'name' => $name !== '' ? $name : $email,
            'identity_key' => hash('sha256', $clientId . "\0" . $issuer . "\0" . $claims['sub']),
            'app_key' => hash('sha256', $clientId),
            'email_verified' => $emailVerified,
        ];
    }

    public static function findOrLinkVerifiedUser(array $profile): ?array
    {
        require_once __DIR__ . '/SsoOnlyService.php';
        if (SsoOnlyService::isActive()) {
            return null;
        }
        $db = getDB();
        $find = $db->prepare('SELECT u.* FROM sys_microsoft_identity m JOIN sys_users u ON u.id = m.user_id WHERE m.identity_key = ?');
        $find->execute([$profile['identity_key']]);
        $user = $find->fetch(PDO::FETCH_ASSOC);
        if ($user !== false) {
            return !empty($user['is_active']) && empty($user['is_device']) ? $user : null;
        }

        // First-time linking or JIT provisioning strictly requires explicit email verification (email_verified / xms_edov)
        // in both single-tenant and multi-tenant configurations to block nOAuth account takeover.
        if (empty($profile['email_verified'])) {
            return null;
        }

        $db->beginTransaction();
        try {
            $user = self::findOrProvisionUser($profile['email'], $profile['name']);
            if ($user === null) {
                $db->rollBack();
                return null;
            }
            $db->prepare('INSERT INTO sys_microsoft_identity (identity_key, app_key, user_id) VALUES (?, ?, ?)')
                ->execute([$profile['identity_key'], $profile['app_key'], $user['id']]);
            $db->commit();
            return $user;
        } catch (Throwable $e) {
            $db->rollBack();
            if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Strictly verifies email ownership claims from Entra ID tokens (`email_verified` or `xms_edov`),
     * failing closed in both single-tenant and multi-tenant modes.
     *
     * @param array<string, mixed> $claims
     */
    public static function isClaimsEmailVerified(array $claims): bool
    {
        $truthy = [true, 'true', 1, '1'];
        if (array_key_exists('email_verified', $claims) && !in_array($claims['email_verified'], $truthy, true)) {
            return false;
        }
        if (array_key_exists('xms_edov', $claims) && !in_array($claims['xms_edov'], $truthy, true)) {
            return false;
        }
        return in_array($claims['email_verified'] ?? null, $truthy, true)
            || in_array($claims['xms_edov'] ?? null, $truthy, true);
    }

    public static function isDomainAllowed(string $email): bool
    {
        $raw = trim((string) (self::settings()['allowed_domains'] ?? ''));
        if ($raw === '') {
            return true;
        }
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        $allowed = array_filter(array_map(static fn($d) => strtolower(trim($d)), explode(',', $raw)));
        return in_array($domain, $allowed, true);
    }

    /** @return array<string, mixed>|null */
    public static function findOrProvisionUser(string $email, string $fullName): ?array
    {
        require_once __DIR__ . '/SsoOnlyService.php';
        if (SsoOnlyService::isActive()) {
            return null;
        }
        $db = getDB();
        $matches = $db->prepare('SELECT * FROM sys_users WHERE LOWER(TRIM(email)) = ? AND is_active = 1 AND is_device = 0 LIMIT 2');
        $matches->execute([$email]);
        $users = $matches->fetchAll(PDO::FETCH_ASSOC);
        if ($users !== []) {
            return count($users) === 1 ? $users[0] : null;
        }
        $s = self::settings();
        if (($s['auto_provision'] ?? '0') !== '1') {
            return null;
        }
        $role = (string) ($s['default_role'] ?? 'user');
        if (!in_array($role, ['user', 'cc_agent', 'cc_manager'], true)) {
            $role = 'user';
        }
        $base = preg_replace('/[^a-z0-9._-]/', '', strtolower((string) strstr($email, '@', true) ?: 'msuser')) ?: 'msuser';
        $username = substr($base, 0, 32);
        $chk = $db->prepare('SELECT 1 FROM sys_users WHERE username = ? LIMIT 1');
        $suffix = 0;
        $candidate = $username;
        while (true) {
            $chk->execute([$candidate]);
            if (!$chk->fetchColumn()) {
                break;
            }
            $suffix++;
            $candidate = substr($username, 0, 26) . '_' . $suffix;
        }
        $passHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        $stmt = $db->prepare('INSERT INTO sys_users (username, password_hash, full_name, email, role, is_active, is_device) VALUES (?, ?, ?, ?, ?, 1, 0)');
        $stmt->execute([$candidate, $passHash, $fullName, $email, $role]);
        $created = DBHelper::fetchOne('SELECT * FROM sys_users WHERE id = ?', [(int) $db->lastInsertId()]);
        return $created ?: null;
    }
}
