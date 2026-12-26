<?php
/**
 * GoogleAuthService (Google OAuth 2.0 & OpenID Connect authentication service)
 * Lets users sign in to the web portal and the mobile apps with their Google account, without a password.
 */

require_once dirname(__DIR__) . '/secret_box.php';
require_once dirname(__DIR__) . '/core/AuthReturnTo.php';

class GoogleAuthService
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const SECRET_CONTEXT = 'google_client_secret';

    /**
     * Checks whether Google sign-in is enabled.
     */
    public static function isEnabled(): bool
    {
        if (is_file(dirname(__DIR__) . '/core/PluginManager.php')) {
            require_once dirname(__DIR__) . '/core/PluginManager.php';
            if (!PluginManager::isEnabled('google-auth')) {
                return false;
            }
        }
        $enabled = function_exists('getSystemSetting') ? getSystemSetting('google_oauth_enabled', '0') : '0';
        return $enabled === '1' && !empty(self::getClientId());
    }

    /**
     * Google OAuth Client ID
     */
    public static function getClientId(): string
    {
        return function_exists('getSystemSetting') ? trim(getSystemSetting('google_client_id', '')) : '';
    }

    /**
     * Google OAuth Client Secret (transparently decrypts SecretBox v2/v1 or legacy plaintext).
     */
    public static function getClientSecret(): string
    {
        $raw = function_exists('getSystemSetting') ? trim(getSystemSetting('google_client_secret', '')) : '';
        if ($raw === '') {
            return '';
        }
        return trim(SecretBox::decryptWithContext($raw, self::SECRET_CONTEXT));
    }

    /**
     * Builds the web redirect callback (redirect URI) address.
     */
    public static function getRedirectUri(): string
    {
        $customUri = function_exists('getSystemSetting') ? trim(getSystemSetting('google_redirect_uri', '')) : '';
        if (!empty($customUri)) {
            return $customUri;
        }

        require_once __DIR__ . '/ForgotPasswordService.php';
        return rtrim(ForgotPasswordService::portalUrl(), '/') . '/auth/google/callback';
    }

    /**
     * Settings shown on the admin forms (Google Integration and Security pages).
     * Never exposes the raw client secret back into rendered HTML.
     *
     * @return array{enabled: bool, raw_enabled: bool, client_id: string, client_secret: string, has_client_secret: bool, redirect_uri: string}
     */
    public static function settingsForPage(): array
    {
        return [
            'enabled' => self::isEnabled(),
            'raw_enabled' => (function_exists('getSystemSetting') ? getSystemSetting('google_oauth_enabled', '0') : '0') === '1',
            'client_id' => self::getClientId(),
            'client_secret' => '',
            'has_client_secret' => self::getClientSecret() !== '',
            'redirect_uri' => self::getRedirectUri(),
        ];
    }

    /**
     * Creates the OAuth state, OIDC nonce, and PKCE S256 verifier and stores them in the session.
     */
    public static function generateState(bool $isMobile = false): string
    {
        $nonce = bin2hex(random_bytes(16));
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $stateData = [
            'csrf' => bin2hex(random_bytes(16)),
            'nonce' => $nonce,
            'mobile' => $isMobile ? 1 : 0,
            'time' => time()
        ];
        $state = base64_encode(json_encode($stateData));
        if (session_status() === PHP_SESSION_ACTIVE || !headers_sent()) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                @session_start();
            }
            $_SESSION['google_oauth_state'] = $state;
            $_SESSION['google_oauth_nonce'] = $nonce;
            $_SESSION['google_oauth_code_verifier'] = $codeVerifier;
        }
        return $state;
    }

    /**
     * Builds the Google OAuth authorization redirect URL (with PKCE S256 and OIDC nonce).
     */
    public static function getAuthUrl(bool $isMobile = false): string
    {
        $state = self::generateState($isMobile);
        $nonce = (string)($_SESSION['google_oauth_nonce'] ?? '');
        $codeVerifier = (string)($_SESSION['google_oauth_code_verifier'] ?? '');

        $params = [
            'client_id' => self::getClientId(),
            'redirect_uri' => self::getRedirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'access_type' => 'online',
            'prompt' => 'select_account'
        ];
        if ($nonce !== '') {
            $params['nonce'] = $nonce;
        }
        if ($codeVerifier !== '') {
            $params['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
            $params['code_challenge_method'] = 'S256';
        }

        return self::AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Validates the incoming OAuth state parameter.
     * @return array{valid:bool, mobile:bool, nonce:string, code_verifier:string}
     */
    public static function verifyState(?string $state): array
    {
        if (empty($state) || empty($_SESSION['google_oauth_state'])) {
            return ['valid' => false, 'mobile' => false, 'nonce' => '', 'code_verifier' => ''];
        }

        if (!hash_equals($_SESSION['google_oauth_state'], $state)) {
            return ['valid' => false, 'mobile' => false, 'nonce' => '', 'code_verifier' => ''];
        }

        $nonce = (string)($_SESSION['google_oauth_nonce'] ?? '');
        $codeVerifier = (string)($_SESSION['google_oauth_code_verifier'] ?? '');
        $decoded = json_decode(base64_decode($state), true);
        unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_nonce'], $_SESSION['google_oauth_code_verifier']);

        if (!is_array($decoded) || empty($decoded['time']) || (time() - $decoded['time']) > 600) {
            return ['valid' => false, 'mobile' => false, 'nonce' => '', 'code_verifier' => ''];
        }

        return [
            'valid' => true,
            'mobile' => !empty($decoded['mobile']),
            'nonce' => (string)($decoded['nonce'] ?? $nonce),
            'code_verifier' => $codeVerifier,
        ];
    }

    /**
     * Exchanges the authorization code for Google access/ID tokens.
     */
    public static function exchangeCode(string $code, ?string $codeVerifier = null): ?array
    {
        $clientId = self::getClientId();
        $clientSecret = self::getClientSecret();
        $redirectUri = self::getRedirectUri();

        $postData = [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code'
        ];
        if ($codeVerifier !== null && $codeVerifier !== '') {
            $postData['code_verifier'] = $codeVerifier;
        }

        $ch = curl_init(self::TOKEN_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($postData),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode !== 200 || empty($response)) {
            return null;
        }

        $data = json_decode($response, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Fetches the Google user profile with the access token.
     */
    public static function getUserInfo(string $accessToken): ?array
    {
        $ch = curl_init(self::USERINFO_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Accept: application/json'
            ],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode !== 200 || empty($response)) {
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data) || !self::isEmailVerified($data)) {
            return null;
        }
        return $data;
    }

    /** Whether Google verified the email (OIDC email_verified). */
    private static function isEmailVerified(array $data): bool
    {
        $v = $data['email_verified'] ?? ($data['verified_email'] ?? false);
        return $v === true || $v === 'true' || $v === 1 || $v === '1';
    }

    /**
     * Verifies a Google id_token (from web callback or Android / iOS Credential Manager).
     */
    public static function verifyIdToken(string $idToken, ?string $expectedNonce = null): ?array
    {
        require_once __DIR__ . '/OidcAuthService.php';
        $issuer = OidcAuthService::parseJwtClaims($idToken)['iss'] ?? '';
        if (!in_array($issuer, ['accounts.google.com', 'https://accounts.google.com'], true)) {
            return null;
        }
        $claims = OidcAuthService::verifyProviderToken(
            $idToken, self::getClientId(), 'https://www.googleapis.com/oauth2/v3/certs', $issuer, 'google-auth', $expectedNonce
        );
        return $claims !== null && is_string($claims['email'] ?? null) && self::isEmailVerified($claims) ? $claims : null;
    }

    public const MOBILE_NONCE_PREFIX = 'apx_';
    public const MOBILE_NONCE_TTL = 600;

    /**
     * Issues a single-use server nonce for mobile Google Sign-In (Android Credential Manager / iOS).
     *
     * @return array{nonce: string, expires_in: int, client_id: string}
     */
    public static function issueMobileNonce(): array
    {
        $nonce = self::MOBILE_NONCE_PREFIX . bin2hex(random_bytes(16));
        $now = time();
        $expiresAt = $now + self::MOBILE_NONCE_TTL;
        $db = getDB();
        $db->prepare('DELETE FROM mobile_oauth_nonces WHERE expires_at < ?')->execute([$now]);
        $db->prepare('INSERT INTO mobile_oauth_nonces (nonce_hash, expires_at) VALUES (?, ?)')->execute([
            hash('sha256', $nonce),
            $expiresAt,
        ]);
        return [
            'nonce' => $nonce,
            'expires_in' => self::MOBILE_NONCE_TTL,
            'client_id' => self::getClientId(),
        ];
    }

    /**
     * Verifies and atomically consumes a single-use mobile Google Sign-In nonce.
     *
     * Fails closed: requires a valid server-issued `apx_*` nonce (either matched against
     * `$expectedNonce` raw/SHA-256 or carried directly as an `apx_*` claim in the ID token).
     */
    public static function verifyMobileNonce(string $tokenNonce, string $expectedNonce = ''): bool
    {
        $tokenNonce = trim($tokenNonce);
        $expectedNonce = trim($expectedNonce);

        if ($expectedNonce !== '') {
            if ($tokenNonce === '') {
                return false;
            }
            $matchesRaw = hash_equals($expectedNonce, $tokenNonce);
            $matchesSha = hash_equals(hash('sha256', $expectedNonce), $tokenNonce);
            if (!$matchesRaw && !$matchesSha) {
                return false;
            }
            return self::consumeMobileNonce($expectedNonce);
        }

        if ($tokenNonce !== '' && str_starts_with($tokenNonce, self::MOBILE_NONCE_PREFIX)) {
            return self::consumeMobileNonce($tokenNonce);
        }

        return false;
    }

    /**
     * Records a verified mobile Google ID token SHA-256 digest until its `exp` to block replay.
     */
    public static function consumeMobileIdToken(string $idToken, int $exp): bool
    {
        if ($idToken === '') {
            return false;
        }
        $now = time();
        $db = getDB();
        $db->prepare('DELETE FROM sys_mobile_used_id_tokens WHERE expires_at < ?')->execute([$now]);
        $stmt = $db->prepare('INSERT IGNORE INTO sys_mobile_used_id_tokens (token_hash, expires_at) VALUES (?, ?)');
        $stmt->execute([hash('sha256', $idToken), max($exp, $now + 60)]);
        return $stmt->rowCount() === 1;
    }

    private static function consumeMobileNonce(string $rawNonce): bool
    {
        if (!str_starts_with($rawNonce, self::MOBILE_NONCE_PREFIX)) {
            return false;
        }
        $now = time();
        $stmt = getDB()->prepare('DELETE FROM mobile_oauth_nonces WHERE nonce_hash = ? AND expires_at >= ?');
        $stmt->execute([hash('sha256', $rawNonce), $now]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Finds the unique active non-device user matching the email address in the database.
     */
    public static function findUserByEmail(string $email): ?array
    {
        require_once __DIR__ . '/SsoOnlyService.php';
        if (SsoOnlyService::isActive()) {
            return null;
        }

        $cleanEmail = trim(mb_strtolower($email));
        if (empty($cleanEmail)) {
            return null;
        }

        $db = getDB();
        $stmt = $db->prepare('
            SELECT id, username, full_name, email, role, extension, extension_type,
                   sip_password, allowed_phone_mode, theme_preference, language_preference, is_active,
                   is_device, must_reset_password, two_factor_enabled, token_epoch
            FROM sys_users
            WHERE LOWER(TRIM(email)) = ? AND is_active = 1 AND is_device = 0
            LIMIT 2
        ');
        $stmt->execute([$cleanEmail]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Starts a web session (fills the session variables as if the password had been verified).
     */
    public static function loginUser(array $user, string $clientIp = '127.0.0.1', string $provider = 'Google'): string
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }

        if (!empty($user['must_reset_password'])) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['pending_reset_user_id'] = (int)$user['id'];
            $_SESSION['pending_reset_expires_at'] = time() + 300;
            $_SESSION['pending_reset_epoch'] = (int)($user['token_epoch'] ?? 0);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $user['username'], 'SUCCESS');
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog('security', 'sys_users', (string)$user['id'], "User '{$user['username']}' signed in with {$provider}, required to reset password.", strtolower($provider) . '_login', (int)$user['id']);
            }
            return '/force-reset';
        }

        $uiLang = (defined('UI_LANGUAGES') && isset(UI_LANGUAGES[$user['language_preference'] ?? '']))
            ? $user['language_preference']
            : DEFAULT_UI_LANGUAGE;
        $extra = [
            'auth_method' => strtolower($provider),
            'auth_time' => time(),
            'theme' => $user['theme_preference'] ?? null,
            'ui_language' => $uiLang,
        ];
        if (function_exists('establishUserSession')) {
            establishUserSession($user, $extra);
        } else {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['extension'] = $user['extension'];
            $_SESSION['last_activity'] = time();
            foreach ($extra as $k => $v) {
                $_SESSION[$k] = $v;
            }
        }

        unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);

        // Logging
        if (function_exists('logLoginAttempt')) {
            logLoginAttempt($clientIp, $user['username'], 'SUCCESS');
        }
        if (function_exists('writeAuditLog')) {
            writeAuditLog('security', 'sys_users', (string)$user['id'], "User '{$user['username']}' signed in with {$provider} ({$user['email']}).", strtolower($provider) . '_login', (int)$user['id']);
        }

        return AuthReturnTo::consume(roleHomePath($user['role']), $user);
    }

    /**
     * Updates the Google settings (encrypting client secret at rest with SecretBox).
     */
    public static function saveSettings(array $post): array
    {
        $enabled = !empty($post['google_oauth_enabled']) ? '1' : '0';
        $clientId = trim($post['google_client_id'] ?? '');
        $clientSecret = trim($post['google_client_secret'] ?? '');

        if ($enabled === '1' && empty($clientId)) {
            return ['success' => false, 'error' => t('srv_google.err_client_id')];
        }

        try {
            $db = getDB();
            // sys_settings has no updated_at column: writing one failed every save (#9).
            $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');

            $stmt->execute(['google_oauth_enabled', $enabled]);
            $stmt->execute(['google_client_id', $clientId]);
            if ($clientSecret !== '') {
                $encryptedSecret = SecretBox::encryptWithContext($clientSecret, self::SECRET_CONTEXT);
                $stmt->execute(['google_client_secret', $encryptedSecret]);
            } elseif ($enabled === '0') {
                $stmt->execute(['google_client_secret', '']);
            }
            if (function_exists('resetSystemSettingsCache')) {
                resetSystemSettingsCache();
            }
            // The secret itself is never written to the log, only that it changed.
            writeAuditLog('google_integration', 'settings', 0, 'Google sign-in: ' . ($enabled === '1' ? 'on' : 'off')
                . ($clientSecret !== '' ? ', client secret changed' : ''), 'update', $_SESSION['user_id'] ?? null);

            return ['success' => true, 'message' => t('srv_google.saved')];
        } catch (\Throwable $e) {
            error_log('GoogleAuthService::saveSettings error: ' . $e->getMessage());
            return ['success' => false, 'error' => sprintf(t('common.err_save'), t('common.error'))];
        }
    }
}
