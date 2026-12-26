<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/PluginManager.php';
require_once dirname(__DIR__) . '/core/AuthReturnTo.php';

/**
 * OidcAuthService (OpenID Connect / Enterprise SSO Authentication Service)
 *
 * Supports generic OIDC 1.0 Identity Providers:
 * - Keycloak
 * - Microsoft Entra ID (Azure AD / Office 365)
 * - Authentik & Authelia
 * - Okta
 * - Google Workspace
 * - Any standard OpenID Connect 1.0 provider
 *
 * Features:
 * - OIDC Discovery (.well-known/openid-configuration) with caching
 * - Cryptographically secure CSRF state & nonce verification
 * - Auto-provisioning (Just-In-Time user creation in sys_users)
 * - Email domain allowlisting
 * - Role mapping from OIDC claims
 * - Session login and mobile app deep linking
 */
class OidcAuthService
{
    private const PLUGIN_SLUG = 'oidc-auth';
    private const DISCOVERY_CACHE_TTL = 3600; // 1 hour cache for IdP endpoints

    private static ?string $lastError = null;

    public static function getLastError(): ?string
    {
        return self::$lastError;
    }

    private static function isAllowedEndpointIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 16) {
            // Unwrap IPv4-mapped IPv6 addresses (::ffff:0:0/96)
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $mapped = @inet_ntop(substr($bin, 12));
                return is_string($mapped) && self::isAllowedEndpointIp($mapped);
            }
            // Block unspecified :: and loopback ::1
            if ($bin === str_repeat("\x00", 16) || $bin === (str_repeat("\x00", 15) . "\x01")) {
                return false;
            }
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            // Block link-local fe80::/10, multicast ff00::/8, and AWS IPv6 IMDS fd00:ec2::/32
            // (allow other RFC4193 ULA fc00::/7 addresses for enterprise IdPs)
            if (
                ($b0 === 0xFE && ($b1 & 0xC0) === 0x80)
                || $b0 === 0xFF
                || ($b0 === 0xFD && $b1 === 0x00 && ord($bin[2]) === 0x0E && ord($bin[3]) === 0xC2)
            ) {
                return false;
            }
            return true;
        }

        $b = array_values(unpack('C4', $bin) ?: []);
        if (count($b) !== 4) {
            return false;
        }
        // Allow RFC1918 private LANs for self-hosted enterprise IdPs, while blocking
        // unspecified (0.0.0.0/8), loopback (127.0.0.0/8), link-local/IMDS (169.254.0.0/16),
        // Alibaba IMDS (100.100.100.200), multicast/reserved (224.0.0.0/4+).
        if (
            $b[0] === 0
            || $b[0] === 127
            || ($b[0] === 169 && $b[1] === 254)
            || ($b[0] === 100 && $b[1] === 100 && $b[2] === 100 && $b[3] === 200)
            || $b[0] >= 224
        ) {
            return false;
        }
        return true;
    }

    /**
     * Returns true when the IP belongs to a private LAN range (RFC1918 or RFC4193 ULA
     * excluding AWS IPv6 IMDS fd00:ec2::/32) where self-hosted HTTP IdPs may operate.
     */
    private static function isPrivateLanIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 16) {
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $mapped = @inet_ntop(substr($bin, 12));
                return is_string($mapped) && self::isPrivateLanIp($mapped);
            }
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            if ($b0 === 0xFD && $b1 === 0x00 && ord($bin[2]) === 0x0E && ord($bin[3]) === 0xC2) {
                return false;
            }
            return ($b0 & 0xFE) === 0xFC;
        }
        $b = array_values(unpack('C4', $bin) ?: []);
        if (count($b) !== 4) {
            return false;
        }
        return $b[0] === 10
            || ($b[0] === 172 && $b[1] >= 16 && $b[1] <= 31)
            || ($b[0] === 192 && $b[1] === 168);
    }

    /**
     * Validates an OIDC endpoint URL (allowing RFC1918 enterprise IdPs while blocking
     * loopback, link-local/IMDS, unspecified, multicast, URL credentials, non-http(s),
     * and plaintext http:// to public internet hosts)
     * and resolves/pins safe DNS records into CURLOPT_RESOLVE format.
     *
     * @return list<string>|null null when invalid/disallowed; list of CURLOPT_RESOLVE strings otherwise
     */
    public static function validateEndpointUrl(string $url, bool $resolveDns = true): ?array
    {
        $url = trim($url);
        if (
            $url === ''
            || str_contains($url, "\0")
            || str_contains($url, "\r")
            || str_contains($url, "\n")
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $rawHost = (string)($parts['host'] ?? '');
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $rawHost = substr($rawHost, 1, -1);
        }
        $host = rtrim(strtolower($rawHost), '.');
        if ($host === '') {
            return null;
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1) {
            return null;
        }

        if (
            $host === 'localhost'
            || $host === 'localhost.localdomain'
            || $host === 'metadata.google.internal'
            || $host === 'metadata.goog'
            || str_ends_with($host, '.localhost')
        ) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isAllowedEndpointIp($host)) {
                return null;
            }
            if ($scheme === 'http' && !self::isPrivateLanIp($host)) {
                return null;
            }
            return [];
        }

        if (!$resolveDns) {
            if ($scheme === 'http') {
                return null;
            }
            return [];
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip']) && is_string($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        if ($ips === [] && $records === false) {
            $v4s = @gethostbynamel($host);
            if (is_array($v4s)) {
                $ips = $v4s;
            }
        }
        if ($ips === []) {
            return null;
        }

        $pinHost = strtolower($rawHost);
        $formattedIps = [];
        foreach (array_values(array_unique($ips)) as $ip) {
            if (!self::isAllowedEndpointIp($ip)) {
                return null;
            }
            if ($scheme === 'http' && !self::isPrivateLanIp($ip)) {
                return null;
            }
            $formattedIps[] = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        }
        return ["{$pinHost}:{$port}:" . implode(',', $formattedIps)];
    }

    public static function setLastError(?string $error): void
    {
        self::$lastError = $error;
    }

    /**
     * Checks whether OIDC SSO authentication is enabled.
     */
    public static function isEnabled(): bool
    {
        $installed = PluginManager::installedMap();
        if (empty($installed[self::PLUGIN_SLUG]['enabled'])) {
            return false;
        }

        $enabled = self::getSetting('enabled', '0');
        if ($enabled !== '1') {
            return false;
        }

        $clientId = self::getSetting('client_id', '');
        $discoveryUrl = self::getSetting('discovery_url', '');

        return !empty($clientId) && !empty($discoveryUrl);
    }

    /**
     * Get a setting value for oidc-auth.
     */
    public static function getSetting(string $key, string $default = ''): string
    {
        return PluginManager::getSetting(self::PLUGIN_SLUG, $key, $default);
    }

    /**
     * Get all settings as an array.
     *
     * @return array<string, string>
     */
    public static function getSettings(): array
    {
        return PluginManager::getAllSettings(self::PLUGIN_SLUG, false);
    }

    /**
     * Public settings for the login page button.
     *
     * @return array{enabled: bool, provider_name: string, icon: string}
     */
    public static function getPublicSettings(): array
    {
        $name = self::getSetting('provider_name', '');
        if (empty($name)) {
            $name = function_exists('t') ? t('oidc.default_btn_label', 'Corporate SSO') : 'Corporate SSO';
        }

        return [
            'enabled' => self::isEnabled(),
            'provider_name' => $name,
            'icon' => 'fas fa-shield-alt',
        ];
    }

    /**
     * Computes the authorized redirect callback URI.
     */
    public static function getRedirectUri(): string
    {
        $custom = trim(self::getSetting('custom_redirect_uri', ''));
        if (!empty($custom)) {
            return $custom;
        }

        if (class_exists('ForgotPasswordService')) {
            require_once __DIR__ . '/ForgotPasswordService.php';
            return rtrim(ForgotPasswordService::portalUrl(), '/') . '/auth/oidc/callback';
        }

        $domain = function_exists('getSystemSetting') ? getSystemSetting('portal_domain', '127.0.0.1') : '127.0.0.1';
        $isHttps = function_exists('isHttpsRequest')
            ? isHttpsRequest()
            : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $scheme = $isHttps ? 'https' : 'http';
        return "{$scheme}://{$domain}/auth/oidc/callback";
    }

    /**
     * Resolves OIDC provider endpoints via .well-known/openid-configuration.
     * Uses sys_plugin_kv for caching.
     *
     * @return array{authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string, jwks_uri: string, end_session_endpoint?: string, issuer?: string}|null
     */
    public static function getEndpoints(): ?array
    {
        $discoveryUrl = trim(self::getSetting('discovery_url', ''));
        if (empty($discoveryUrl)) {
            self::setLastError('Discovery URL is not configured');
            return null;
        }

        $cacheKey = 'endpoints:' . hash('sha256', $discoveryUrl);
        $cached = PluginManager::kvGet(self::PLUGIN_SLUG, 'discovery_cache', $cacheKey)['value'] ?? null;
        if (is_array($cached) && !empty($cached['data']) && !empty($cached['time'])
            && (time() - (int) $cached['time']) < self::DISCOVERY_CACHE_TTL) {
            return $cached['data'];
        }

        $endpoints = self::discover($discoveryUrl);
        if ($endpoints !== null) {
            PluginManager::kvSet(self::PLUGIN_SLUG, 'discovery_cache', $cacheKey, [
                'data' => $endpoints,
                'time' => time(),
            ]);
        }

        return $endpoints;
    }

    /**
     * Performs an HTTP GET request to fetch and parse the OIDC discovery document.
     *
     * @return array{authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string, jwks_uri: string, end_session_endpoint?: string, issuer?: string}|null
     */
    public static function discover(string $discoveryUrl): ?array
    {
        $url = trim($discoveryUrl);
        if (empty($url)) {
            self::setLastError('Empty discovery URL');
            return null;
        }

        // If user entered base issuer (e.g. https://auth.example.com/realms/master), append .well-known
        if (!str_contains($url, '.well-known/openid-configuration')) {
            $url = rtrim($url, '/') . '/.well-known/openid-configuration';
        }

        $resolve = self::validateEndpointUrl($url, true);
        if ($resolve === null) {
            self::setLastError('Invalid or disallowed OIDC discovery URL');
            return null;
        }

        $ch = curl_init($url);
        $body = '';
        $curlOpts = [
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT         => 8,
            CURLOPT_CONNECTTIMEOUT  => 4,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_HTTPHEADER      => ['Accept: application/json'],
            CURLOPT_USERAGENT       => 'AiPBX-OIDC-Client/1.0',
            CURLOPT_WRITEFUNCTION   => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 262144) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve !== []) {
            $curlOpts[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($ch, $curlOpts);

        $ok = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($ok === false || $code !== 200 || $body === '') {
            self::setLastError("HTTP {$code} from IdP" . ($err ? " ({$err})" : ''));
            return null;
        }

        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['authorization_endpoint'])) {
            self::setLastError('Malformed discovery document: missing authorization_endpoint');
            return null;
        }

        $issuer = trim((string)($data['issuer'] ?? ''));
        if ($issuer === '') {
            self::setLastError('Malformed discovery document: missing issuer');
            return null;
        }

        $authEndpoint = (string)$data['authorization_endpoint'];
        if (self::validateEndpointUrl($authEndpoint, false) === null) {
            self::setLastError('Discovery document contains disallowed authorization_endpoint');
            return null;
        }
        $tokenEndpoint = (string)($data['token_endpoint'] ?? '');
        $userinfoEndpoint = (string)($data['userinfo_endpoint'] ?? '');
        $jwksUri = (string)($data['jwks_uri'] ?? '');
        foreach ([$tokenEndpoint, $userinfoEndpoint, $jwksUri] as $ep) {
            if ($ep !== '' && self::validateEndpointUrl($ep, false) === null) {
                self::setLastError('Discovery document contains disallowed endpoint URL');
                return null;
            }
        }
        $endSession = isset($data['end_session_endpoint']) ? (string)$data['end_session_endpoint'] : '';
        if ($endSession !== '' && self::validateEndpointUrl($endSession, false) === null) {
            $endSession = '';
        }

        return [
            'authorization_endpoint' => $authEndpoint,
            'token_endpoint'         => $tokenEndpoint,
            'userinfo_endpoint'      => $userinfoEndpoint,
            'jwks_uri'               => $jwksUri,
            'issuer'                 => $issuer,
            'end_session_endpoint'   => $endSession,
        ];
    }

    /**
     * Generates a cryptographically secure random state, nonce, and PKCE S256 verifier.
     */
    public static function generateState(bool $isMobile = false): string
    {
        $csrf = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $stateData = [
            'csrf'   => $csrf,
            'nonce'  => $nonce,
            'mobile' => $isMobile ? 1 : 0,
            'time'   => time(),
        ];

        $state = base64_encode(json_encode($stateData, JSON_THROW_ON_ERROR));

        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_start();
        }

        $_SESSION['oidc_oauth_state'] = $state;
        $_SESSION['oidc_oauth_nonce'] = $nonce;
        $_SESSION['oidc_oauth_code_verifier'] = $codeVerifier;

        return $state;
    }

    /**
     * Validates incoming OAuth state parameter against session state.
     *
     * @return array{valid: bool, mobile: bool, nonce: string, code_verifier: string}
     */
    public static function verifyState(?string $state): array
    {
        if (empty($state) || empty($_SESSION['oidc_oauth_state'])) {
            return ['valid' => false, 'mobile' => false, 'nonce' => '', 'code_verifier' => ''];
        }

        if (!hash_equals((string)$_SESSION['oidc_oauth_state'], $state)) {
            return ['valid' => false, 'mobile' => false, 'nonce' => '', 'code_verifier' => ''];
        }

        $nonce = (string)($_SESSION['oidc_oauth_nonce'] ?? '');
        $codeVerifier = (string)($_SESSION['oidc_oauth_code_verifier'] ?? '');
        unset($_SESSION['oidc_oauth_state'], $_SESSION['oidc_oauth_nonce'], $_SESSION['oidc_oauth_code_verifier']);

        $decoded = json_decode(base64_decode($state), true);
        if (!is_array($decoded) || empty($decoded['time']) || (time() - (int)$decoded['time']) > 600) {
            return ['valid' => false, 'mobile' => false, 'nonce' => '', 'code_verifier' => ''];
        }

        return [
            'valid'         => true,
            'mobile'        => !empty($decoded['mobile']),
            'nonce'         => (string)($decoded['nonce'] ?? $nonce),
            'code_verifier' => $codeVerifier,
        ];
    }

    /**
     * Builds the authorization redirect URL to send user to IdP (with PKCE S256).
     */
    public static function getAuthUrl(bool $isMobile = false): ?string
    {
        $endpoints = self::getEndpoints();
        if (!$endpoints || empty($endpoints['authorization_endpoint'])) {
            return null;
        }

        $clientId = self::getSetting('client_id', '');
        $redirectUri = self::getRedirectUri();
        $scopes = self::getSetting('scopes', 'openid email profile');
        $state = self::generateState($isMobile);
        $nonce = $_SESSION['oidc_oauth_nonce'] ?? bin2hex(random_bytes(16));
        $codeVerifier = (string)($_SESSION['oidc_oauth_code_verifier'] ?? '');

        $params = [
            'client_id'     => $clientId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => $scopes,
            'state'         => $state,
            'nonce'         => $nonce,
            'prompt'        => 'select_account',
        ];
        if ($codeVerifier !== '') {
            $params['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
            $params['code_challenge_method'] = 'S256';
        }

        return $endpoints['authorization_endpoint'] . '?' . http_build_query($params);
    }

    /**
     * Exchanges authorization code for OIDC access and ID tokens.
     *
     * @return array{access_token?: string, id_token?: string, token_type?: string, expires_in?: int}|null
     */
    public static function exchangeCode(string $code, ?string $codeVerifier = null): ?array
    {
        $endpoints = self::getEndpoints();
        if (!$endpoints || empty($endpoints['token_endpoint'])) {
            self::setLastError('Missing token_endpoint');
            return null;
        }

        $clientId = self::getSetting('client_id', '');
        $clientSecret = self::getSetting('client_secret', '');
        $redirectUri = self::getRedirectUri();

        $postData = [
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $redirectUri,
            'client_id'    => $clientId,
        ];
        if ($codeVerifier !== null && $codeVerifier !== '') {
            $postData['code_verifier'] = $codeVerifier;
        }

        $headers = [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
            'User-Agent: AiPBX-OIDC-Client/1.0',
        ];

        // Send client secret both via Basic Auth and post body for maximum IdP compatibility
        if (!empty($clientSecret)) {
            $postData['client_secret'] = $clientSecret;
            $headers[] = 'Authorization: Basic ' . base64_encode("{$clientId}:{$clientSecret}");
        }

        $tokenResolve = self::validateEndpointUrl((string)$endpoints['token_endpoint'], true);
        if ($tokenResolve === null) {
            self::setLastError('Invalid or disallowed OIDC token endpoint');
            return null;
        }

        $ch = curl_init($endpoints['token_endpoint']);
        $response = '';
        $curlOpts = [
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => http_build_query($postData),
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT  => 5,
            CURLOPT_TIMEOUT         => 12,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_WRITEFUNCTION   => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 262144) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($tokenResolve !== []) {
            $curlOpts[CURLOPT_RESOLVE] = $tokenResolve;
        }
        curl_setopt_array($ch, $curlOpts);

        $ok = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($ok === false || $httpCode !== 200 || $response === '') {
            self::setLastError("Token exchange failed: HTTP {$httpCode}" . ($err ? " ({$err})" : ''));
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data) || empty($data['access_token'])) {
            self::setLastError('Token endpoint returned no access_token');
            return null;
        }

        return $data;
    }

    /**
     * The provider's end-session address with this session's id_token, or null when Single Logout
     * is off or the provider has none.
     */
    public static function buildLogoutUrl(string $idToken, string $returnUrl): ?string
    {
        if (self::getSetting('single_logout', '0') !== '1' || $idToken === '') {
            return null;
        }
        $endpoint = (string) (self::getEndpoints()['end_session_endpoint'] ?? '');
        if (self::validateEndpointUrl($endpoint, false) === null) {
            return null;
        }
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => $returnUrl,
        ]);
    }

    /**
     * Strictly matches the ID token `iss` claim against the configured discovery issuer.
     * Fails closed when either value is empty. Multi-tenant `{tenantid}` templates require
     * an explicit tenant allowlist (`allowed_tenants` plugin setting or `$allowedTenants`).
     *
     * @param list<string>|null $allowedTenants
     */
    public static function issuerMatches(string $expected, string $actual, ?array $allowedTenants = null): bool
    {
        $expected = rtrim(trim($expected), '/');
        $actual = rtrim(trim($actual), '/');
        if ($expected === '' || $actual === '') {
            return false;
        }
        if (!str_contains($expected, '{')) {
            return hash_equals($expected, $actual);
        }
        if (!str_contains($expected, '{tenantid}')) {
            return false;
        }
        $regex = '#^' . str_replace('\\{tenantid\\}', '([^/]+)', preg_quote($expected, '#')) . '$#';
        if (preg_match($regex, $actual, $m) !== 1) {
            return false;
        }
        $tenantId = strtolower(trim($m[1]));
        if ($allowedTenants === null) {
            $rawAllowed = trim(self::getSetting('allowed_tenants', ''));
            $allowedTenants = $rawAllowed === '' ? [] : array_values(array_filter(array_map(
                static fn(string $t): string => strtolower(trim($t)),
                explode(',', $rawAllowed)
            )));
        } else {
            $allowedTenants = array_values(array_filter(array_map(
                static fn(string $t): string => strtolower(trim($t)),
                $allowedTenants
            )));
        }
        if ($allowedTenants === []) {
            return false;
        }
        return in_array($tenantId, $allowedTenants, true);
    }

    /** The provider's signing keys, set by tests instead of a fetch. */
    public static ?array $jwksForTests = null;

    private static function idTokenSignatureValid(string $jwt): bool
    {
        $header = json_decode((string) self::base64UrlDecode(explode('.', $jwt)[0]), true);
        $alg = is_array($header) ? (string) ($header['alg'] ?? '') : '';
        $jwks = self::$jwksForTests ?? (str_starts_with($alg, 'HS') ? [] : self::fetchJwks());
        return self::verifyIdTokenSignature($jwt, $jwks, self::getSetting('client_secret', ''));
    }

    /** @return list<array<string, mixed>> */
    private static function fetchJwks(): array
    {
        $url = (string) ((self::getEndpoints() ?: [])['jwks_uri'] ?? '');
        if ($url === '') {
            return [];
        }
        $resolve = self::validateEndpointUrl($url, true);
        if ($resolve === null) {
            return [];
        }
        $ch = curl_init($url);
        $body = '';
        $curlOpts = [
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT         => 8,
            CURLOPT_CONNECTTIMEOUT  => 4,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_HTTPHEADER      => ['Accept: application/json'],
            CURLOPT_USERAGENT       => 'AiPBX-OIDC-Client/1.0',
            CURLOPT_WRITEFUNCTION   => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 262144) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve !== []) {
            $curlOpts[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($ch, $curlOpts);
        if (curl_exec($ch) === false || (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200 || $body === '') {
            return [];
        }
        $data = json_decode($body, true);
        return is_array($data) && is_array($data['keys'] ?? null) ? array_values($data['keys']) : [];
    }

    /**
     * Checks the signature with the key the token names. "none" and any other algorithm are
     * refused, and the HMAC ones work only with the client secret, never with a public key.
     *
     * @param list<mixed> $jwks
     */
    public static function verifyIdTokenSignature(string $jwt, array $jwks, string $clientSecret = ''): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        $header = json_decode((string) self::base64UrlDecode($parts[0]), true);
        $signature = self::base64UrlDecode($parts[2]);
        if (!is_array($header) || $signature === null || $signature === '') {
            return false;
        }
        $alg = (string) ($header['alg'] ?? '');
        $input = $parts[0] . '.' . $parts[1];

        $hmac = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'];
        if (isset($hmac[$alg])) {
            return $clientSecret !== '' && hash_equals(hash_hmac($hmac[$alg], $input, $clientSecret, true), $signature);
        }
        $digest = ['RS256' => 'sha256', 'RS384' => 'sha384', 'RS512' => 'sha512', 'ES256' => 'sha256', 'ES384' => 'sha384'];
        if (!isset($digest[$alg])) {
            return false;
        }
        if (str_starts_with($alg, 'ES')) {
            $signature = self::ecSignatureToDer($signature, $alg === 'ES256' ? 32 : 48);
            if ($signature === null) {
                return false;
            }
        }
        $kid = isset($header['kid']) ? (string) $header['kid'] : null;
        foreach ($jwks as $jwk) {
            if (!is_array($jwk) || ($kid !== null && (string) ($jwk['kid'] ?? '') !== $kid)
                || ($jwk['use'] ?? 'sig') !== 'sig' || (isset($jwk['alg']) && $jwk['alg'] !== $alg)) {
                continue;
            }
            $pem = self::jwkToPem($jwk, $alg);
            if ($pem !== null && openssl_verify($input, $signature, $pem, $digest[$alg]) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verify a first-party provider token against a key endpoint chosen by the caller.
     * Token fields never supply the key URL. Cache only public keys.
     */
    public static function verifyProviderToken(string $token, string $clientId, string $jwksUrl, string $issuer, string $provider, ?string $nonce = null, ?callable $keyAllowed = null): ?array
    {
        if ($clientId === '' || strlen($token) > 16384) {
            return null;
        }
        $parts = explode('.', $token);
        $header = json_decode((string) self::base64UrlDecode($parts[0]), true);
        $claims = self::parseJwtClaims($token);
        $now = time();
        if (count($parts) !== 3 || !is_array($header) || ($header['alg'] ?? null) !== 'RS256'
            || !is_string($header['kid'] ?? null) || $header['kid'] === '' || strlen($header['kid']) > 128
            || !is_array($claims) || ($claims['iss'] ?? null) !== $issuer
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now
            || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now + 60))
            || !in_array($clientId, (array) ($claims['aud'] ?? []), true)
            || (isset($claims['azp']) && $claims['azp'] !== $clientId)
            || (count((array) $claims['aud']) > 1 && ($claims['azp'] ?? null) !== $clientId)
            || !is_string($claims['sub'] ?? null) || $claims['sub'] === ''
            || ($nonce !== null && ($nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])))) {
            return null;
        }

        $cacheKey = hash('sha256', $jwksUrl);
        $cache = PluginManager::kvGet($provider, 'signing_keys', $cacheKey)['value'] ?? [];
        $matches = static fn(array $keys): array => array_values(array_filter($keys, static fn($key): bool =>
            is_array($key) && ($key['kid'] ?? null) === $header['kid'] && ($keyAllowed === null || $keyAllowed($key))));
        $keys = $matches($cache['keys'] ?? []);
        $expired = (int) ($cache['expires'] ?? 0) <= $now;
        if (($expired || $keys === []) && $now - (int) ($cache['checked'] ?? 0) >= 30) {
            $fresh = self::requestProviderKeys($jwksUrl);
            if ($fresh !== null) {
                $cache = $fresh;
                $keys = $matches($cache['keys']);
                $expired = false;
            }
            $cache['checked'] = $now;
            PluginManager::kvSet($provider, 'signing_keys', $cacheKey, $cache);
        }
        return !$expired && self::verifyIdTokenSignature($token, $keys) ? $claims : null;
    }

    public static function getFixedProviderDiscovery(string $provider, string $url): ?array
    {
        $key = hash('sha256', $url);
        $cached = PluginManager::kvGet($provider, 'issuer_discovery', $key)['value'] ?? [];
        if (($cached['expires'] ?? 0) > time()) {
            return $cached['metadata'];
        }
        $metadata = self::discover($url);
        if ($metadata !== null) {
            PluginManager::kvSet($provider, 'issuer_discovery', $key, ['expires' => time() + 3600, 'metadata' => $metadata]);
        }
        return $metadata;
    }

    private static function requestProviderKeys(string $url): ?array
    {
        $resolve = self::validateEndpointUrl($url, true);
        if ($resolve === null) {
            return null;
        }
        $curl = curl_init($url);
        $body = '';
        $maxAge = 600;
        $curlOpts = [
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$maxAge): int {
                if (preg_match('/^Cache-Control:.*\bmax-age=(\d+)/i', $line, $match)) {
                    $maxAge = min(3600, (int) $match[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 262144) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve !== []) {
            $curlOpts[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($curl, $curlOpts);
        if (curl_exec($curl) === false || (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return null;
        }
        $keys = json_decode($body, true)['keys'] ?? null;
        return is_array($keys) && $keys !== [] ? ['keys' => $keys, 'expires' => time() + $maxAge] : null;
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        return $raw === false ? null : $raw;
    }

    /** @param array<string, mixed> $jwk */
    private static function jwkToPem(array $jwk, string $alg): ?string
    {
        if (str_starts_with($alg, 'RS')) {
            $n = self::base64UrlDecode((string) ($jwk['n'] ?? ''));
            $e = self::base64UrlDecode((string) ($jwk['e'] ?? ''));
            if (($jwk['kty'] ?? '') !== 'RSA' || !$n || !$e) {
                return null;
            }
            $key = self::der(0x30, self::derInteger($n) . self::derInteger($e));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\0" . $key));
        } else {
            $size = $alg === 'ES256' ? 32 : 48;
            $curve = $alg === 'ES256' ? 'P-256' : 'P-384';
            $x = self::base64UrlDecode((string) ($jwk['x'] ?? ''));
            $y = self::base64UrlDecode((string) ($jwk['y'] ?? ''));
            if (($jwk['kty'] ?? '') !== 'EC' || ($jwk['crv'] ?? '') !== $curve
                || $x === null || $y === null || strlen($x) !== $size || strlen($y) !== $size) {
                return null;
            }
            $oid = $alg === 'ES256' ? '301306072a8648ce3d020106082a8648ce3d030107' : '301006072a8648ce3d020106052b81040022';
            $der = self::der(0x30, hex2bin($oid) . self::der(0x03, "\0\x04" . $x . $y));
        }
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** A JWS keeps r and s side by side; OpenSSL wants them as DER. */
    private static function ecSignatureToDer(string $signature, int $size): ?string
    {
        if (strlen($signature) !== $size * 2) {
            return null;
        }
        return self::der(0x30, self::derInteger(substr($signature, 0, $size)) . self::derInteger(substr($signature, $size)));
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) >= 0x80) {
            $bytes = "\0" . $bytes;
        }
        return self::der(0x02, $bytes);
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    /**
     * Parses payload claims from an unencrypted JWT (id_token).
     *
     * @return array<string, mixed>|null
     */
    public static function parseJwtClaims(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return null;
        }

        $payload = $parts[1];
        // Base64Url decode
        $remainder = strlen($payload) % 4;
        if ($remainder) {
            $payload .= str_repeat('=', 4 - $remainder);
        }
        $json = base64_decode(strtr($payload, '-_', '+/'));
        if (!$json) {
            return null;
        }

        $claims = json_decode($json, true);
        return is_array($claims) ? $claims : null;
    }

    /**
     * Verifies whether the OIDC claims explicitly assert a verified email address
     * (standard `email_verified` or Microsoft Entra `xms_edov`), failing closed when absent or false.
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

    /**
     * Validates the signed ID token, optionally enriches profile metadata from UserInfo,
     * and enforces strict issuer, audience/azp, nbf/exp, nonce, sub, and verified email checks.
     *
     * @return array{email: string, full_name: string, preferred_username: string, sub: string, issuer: string, claims: array<string, mixed>}|null
     */
    public static function getUserInfo(string $accessToken, ?string $idToken = null, ?string $expectedNonce = null): ?array
    {
        // 1. A cryptographically signed ID Token is mandatory for OIDC authentication
        if (empty($idToken)) {
            self::setLastError('OIDC ID Token is required');
            return null;
        }
        if (!self::idTokenSignatureValid($idToken)) {
            self::setLastError('OIDC ID Token signature could not be verified');
            return null;
        }
        $idClaims = self::parseJwtClaims($idToken);
        if (!is_array($idClaims)) {
            self::setLastError('OIDC ID Token payload could not be parsed');
            return null;
        }

        $now = time();
        // Validate expiration (exp) and not-before (nbf) with 120s clock skew tolerance
        if (!isset($idClaims['exp']) || !is_numeric($idClaims['exp']) || ($now - 120) >= (int)$idClaims['exp']) {
            self::setLastError('OIDC ID Token has expired');
            return null;
        }
        if (isset($idClaims['nbf']) && (!is_numeric($idClaims['nbf']) || ($now + 120) < (int)$idClaims['nbf'])) {
            self::setLastError('OIDC ID Token is not yet valid (nbf)');
            return null;
        }

        $endpoints = self::getEndpoints();
        $expectedIssuer = trim((string)(($endpoints ?: [])['issuer'] ?? ''));
        $idIssuer = trim((string)($idClaims['iss'] ?? ''));
        if ($idIssuer === '' || !self::issuerMatches($expectedIssuer, $idIssuer)) {
            self::setLastError('OIDC ID Token issuer mismatch');
            return null;
        }

        // Validate audience (aud) and authorized party (azp) when client_id is configured
        $clientId = trim(self::getSetting('client_id', ''));
        if ($clientId !== '') {
            $audList = is_array($idClaims['aud'] ?? null) ? $idClaims['aud'] : [(string)($idClaims['aud'] ?? '')];
            if (!in_array($clientId, $audList, true)) {
                self::setLastError('OIDC ID Token audience mismatch');
                return null;
            }
            if (isset($idClaims['azp']) && (string)$idClaims['azp'] !== $clientId) {
                self::setLastError('OIDC ID Token authorized party (azp) mismatch');
                return null;
            }
            if (count($audList) > 1 && (string)($idClaims['azp'] ?? '') !== $clientId) {
                self::setLastError('OIDC ID Token missing matching azp for multi-audience token');
                return null;
            }
        }

        // Validate nonce if expectedNonce was supplied
        if ($expectedNonce !== null && $expectedNonce !== '') {
            $tokenNonce = (string)($idClaims['nonce'] ?? '');
            if ($tokenNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
                self::setLastError('OIDC ID Token nonce mismatch');
                return null;
            }
        }

        $idSub = isset($idClaims['sub']) && is_scalar($idClaims['sub']) ? trim((string)$idClaims['sub']) : '';
        if ($idSub === '') {
            self::setLastError('OIDC ID Token missing sub claim');
            return null;
        }

        $claims = $idClaims;

        // 2. Query userinfo endpoint if available (supplemental attributes only; never override core identity claims)
        if ($endpoints && !empty($endpoints['userinfo_endpoint'])) {
            $uiResolve = self::validateEndpointUrl((string)$endpoints['userinfo_endpoint'], true);
            if ($uiResolve !== null) {
                $ch = curl_init($endpoints['userinfo_endpoint']);
                $body = '';
                $curlOpts = [
                    CURLOPT_HTTPHEADER      => [
                        'Authorization: Bearer ' . $accessToken,
                        'Accept: application/json',
                        'User-Agent: AiPBX-OIDC-Client/1.0',
                    ],
                    CURLOPT_FOLLOWLOCATION  => false,
                    CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT  => 4,
                    CURLOPT_TIMEOUT         => 8,
                    CURLOPT_SSL_VERIFYPEER  => true,
                    CURLOPT_SSL_VERIFYHOST  => 2,
                    CURLOPT_WRITEFUNCTION   => static function ($handle, string $chunk) use (&$body): int {
                        if (strlen($body) + strlen($chunk) > 262144) {
                            return 0;
                        }
                        $body .= $chunk;
                        return strlen($chunk);
                    },
                ];
                if ($uiResolve !== []) {
                    $curlOpts[CURLOPT_RESOLVE] = $uiResolve;
                }
                curl_setopt_array($ch, $curlOpts);

                $ok = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                if ($ok !== false && $code === 200 && $body !== '') {
                    $uiClaims = json_decode($body, true);
                    if (is_array($uiClaims)) {
                        $uiSub = isset($uiClaims['sub']) && is_scalar($uiClaims['sub']) ? trim((string)$uiClaims['sub']) : '';
                        if ($uiSub === '' || !hash_equals($idSub, $uiSub)) {
                            self::setLastError('OIDC UserInfo sub mismatch');
                            return null;
                        }
                        // Never allow UserInfo to overwrite core ID token security claims
                        foreach (['iss', 'sub', 'aud', 'azp', 'exp', 'nbf', 'iat', 'nonce'] as $protected) {
                            unset($uiClaims[$protected]);
                        }
                        // Do not overwrite an already-verified ID token email with an unverified UserInfo email
                        if (isset($idClaims['email']) && self::isClaimsEmailVerified($idClaims) && !self::isClaimsEmailVerified($uiClaims)) {
                            unset($uiClaims['email'], $uiClaims['email_verified'], $uiClaims['xms_edov']);
                        }
                        $claims = array_merge($claims, $uiClaims);
                    }
                }
            }
        }

        // Resolve Email strictly from `email` (never fall back to mutable preferred_username/upn: blocks nOAuth)
        $email = trim((string)($claims['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::setLastError('No valid email address found in OIDC claims');
            return null;
        }

        // Require explicit email verification from the Identity Provider
        if (!self::isClaimsEmailVerified($claims)) {
            self::setLastError('Email is not verified by Identity Provider');
            return null;
        }

        // Resolve Full Name
        $name = trim((string)($claims['name'] ?? ''));
        if (empty($name)) {
            $given = trim((string)($claims['given_name'] ?? ''));
            $family = trim((string)($claims['family_name'] ?? ''));
            $name = trim("{$given} {$family}");
        }
        if (empty($name)) {
            $name = explode('@', $email)[0];
        }

        // Resolve Preferred Username
        $username = trim((string)($claims['preferred_username'] ?? ($claims['nickname'] ?? explode('@', $email)[0])));

        return [
            'email'              => mb_strtolower($email),
            'full_name'          => $name,
            'preferred_username' => $username,
            'sub'                => $idSub,
            'issuer'             => $idIssuer,
            'claims'             => $claims,
        ];
    }

    /**
     * Validates whether user's email domain matches allowed_domains setting.
     */
    public static function isDomainAllowed(string $email): bool
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2 || empty($parts[0]) || empty($parts[1])) {
            return false;
        }

        $allowed = trim(self::getSetting('allowed_domains', ''));
        if (empty($allowed)) {
            return true;
        }

        $domain = mb_strtolower(trim($parts[1]));
        $list = array_filter(array_map('trim', explode(',', mb_strtolower($allowed))));
        return in_array($domain, $list, true);
    }

    /**
     * Resolves the user role based on IdP claims mapping or default setting.
     *
     * @param array<string, mixed> $claims
     */
    public static function resolveRoleFromClaims(array $claims): string
    {
        $claimName = trim(self::getSetting('role_claim_name', 'roles'));
        $adminMatch = trim(self::getSetting('admin_role_value', 'aipbx_admin'));
        $defaultRole = self::getSetting('default_role', 'user');

        $validRoles = ['user', 'admin', 'cc_manager', 'cc_agent', 'read_only_admin'];
        if (!in_array($defaultRole, $validRoles, true)) {
            $defaultRole = 'user';
        }

        if (!empty($claimName) && !empty($adminMatch)) {
            $userRoles = [];
            if (isset($claims[$claimName])) {
                $val = $claims[$claimName];
                $userRoles = is_array($val) ? $val : [$val];
            } elseif ($claimName === 'realm_access.roles' && isset($claims['realm_access']['roles'])) {
                $userRoles = (array)$claims['realm_access']['roles'];
            }

            foreach ($userRoles as $r) {
                if (strcasecmp((string)$r, $adminMatch) === 0) {
                    return 'admin';
                }
            }
        }

        return $defaultRole;
    }

    /**
     * Looks up a unique non-device user by email in sys_users (fails closed on duplicates).
     *
     * @return array<string, mixed>|null
     */
    public static function findUserByEmail(string $email): ?array
    {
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
            WHERE LOWER(TRIM(email)) = ? AND is_device = 0
            LIMIT 2
        ');
        $stmt->execute([$cleanEmail]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Looks up a user by immutable OIDC (provider, issuer, sub) identity in sys_oidc_identities,
     * or binds a first-time verified email account (or auto-provisions) atomically.
     * Prevents cross-subject account takeover (nOAuth) when email claims change on the IdP.
     *
     * @param array{email: string, full_name: string, preferred_username: string, sub: string, issuer?: string, claims: array<string, mixed>} $userInfo
     * @return array{user: array<string, mixed>|null, created: bool, error: string|null}
     */
    public static function findOrBindIdentity(string $issuer, string $sub, array $userInfo, bool $autoProvision): array
    {
        $issuer = rtrim(trim($issuer), '/');
        $sub = trim($sub);
        if ($issuer === '' || $sub === '') {
            return ['user' => null, 'created' => false, 'error' => 'Missing OIDC issuer or subject'];
        }

        $db = getDB();
        $boundStmt = $db->prepare('
            SELECT u.id, u.username, u.full_name, u.email, u.role, u.extension, u.extension_type,
                   u.sip_password, u.allowed_phone_mode, u.theme_preference, u.language_preference,
                   u.is_active, u.is_device, u.must_reset_password, u.two_factor_enabled, u.token_epoch
            FROM sys_oidc_identities oi
            INNER JOIN sys_users u ON u.id = oi.user_id
            WHERE oi.provider = ? AND oi.issuer = ? AND oi.subject = ?
            LIMIT 1
        ');
        $boundStmt->execute(['oidc', $issuer, $sub]);
        $boundUser = $boundStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($boundUser)) {
            if (!empty($boundUser['is_device'])) {
                return ['user' => null, 'created' => false, 'error' => 'Account is not eligible for SSO'];
            }
            $db->prepare('UPDATE sys_oidc_identities SET last_login_at = NOW() WHERE provider = ? AND issuer = ? AND subject = ?')
                ->execute(['oidc', $issuer, $sub]);
            return ['user' => $boundUser, 'created' => false, 'error' => null];
        }

        $email = trim(mb_strtolower($userInfo['email']));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['user' => null, 'created' => false, 'error' => 'Missing verified email'];
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $emailStmt = $db->prepare('
                SELECT id, username, full_name, email, role, extension, extension_type,
                       sip_password, allowed_phone_mode, theme_preference, language_preference,
                       is_active, is_device, must_reset_password, two_factor_enabled, token_epoch
                FROM sys_users
                WHERE LOWER(TRIM(email)) = ? AND is_device = 0
                LIMIT 2
            ');
            $emailStmt->execute([$email]);
            $matches = $emailStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($matches) > 1) {
                if ($startedTx) {
                    $db->rollBack();
                }
                self::setLastError('Ambiguous email match across multiple accounts');
                return ['user' => null, 'created' => false, 'error' => self::$lastError];
            }

            $user = $matches[0] ?? null;
            $created = false;

            if ($user !== null) {
                // Refuse linking if this local account is already bound to a different subject on this issuer.
                $existingSubStmt = $db->prepare('SELECT subject FROM sys_oidc_identities WHERE provider = ? AND issuer = ? AND user_id = ? LIMIT 1');
                $existingSubStmt->execute(['oidc', $issuer, (int)$user['id']]);
                $existingSub = $existingSubStmt->fetchColumn();
                if ($existingSub !== false && !hash_equals((string)$existingSub, $sub)) {
                    if ($startedTx) {
                        $db->rollBack();
                    }
                    self::setLastError('Account is already linked to a different OIDC identity');
                    return ['user' => null, 'created' => false, 'error' => self::$lastError];
                }
            } elseif ($autoProvision) {
                $user = self::autoProvisionUser($userInfo);
                $created = $user !== null;
            }

            if ($user === null) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return ['user' => null, 'created' => false, 'error' => null];
            }

            $db->prepare('INSERT INTO sys_oidc_identities (provider, issuer, subject, user_id, last_login_at) VALUES (?, ?, ?, ?, NOW())')
                ->execute(['oidc', $issuer, $sub, (int)$user['id']]);

            if ($startedTx) {
                $db->commit();
            }
            return ['user' => $user, 'created' => $created, 'error' => null];
        } catch (\Throwable $e) {
            if ($startedTx) {
                try {
                    $db->rollBack();
                } catch (\Throwable $ignore) {
                }
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                self::setLastError('OIDC identity binding conflict');
                return ['user' => null, 'created' => false, 'error' => self::$lastError];
            }
            throw $e;
        }
    }

    /**
     * Automatically provisions a new user record in sys_users (Just-In-Time).
     *
     * @param array{email: string, full_name: string, preferred_username: string, sub: string, claims: array<string, mixed>} $userInfo
     * @return array<string, mixed>|null
     */
    public static function autoProvisionUser(array $userInfo): ?array
    {
        $email = $userInfo['email'];
        $fullName = $userInfo['full_name'];
        $desiredUsername = $userInfo['preferred_username'];
        $role = self::resolveRoleFromClaims($userInfo['claims']);

        // Sanitize username: lowercase, letters, digits, dots, underscores, dashes
        $cleanUsername = preg_replace('/[^a-zA-Z0-9._-]/', '', $desiredUsername);
        $cleanUsername = mb_strtolower(trim((string)$cleanUsername));
        if (empty($cleanUsername)) {
            $cleanUsername = 'user_' . substr(md5($email), 0, 8);
        }

        $db = getDB();

        // Validate role exists in sys_roles to satisfy fk_users_role
        $chkRole = $db->prepare('SELECT role_key FROM sys_roles WHERE role_key = ? LIMIT 1');
        $chkRole->execute([$role]);
        if (!$chkRole->fetch()) {
            $role = 'user';
        }

        // Check for username collision and append counter if necessary
        $candidateUsername = $cleanUsername;
        $counter = 1;
        while (true) {
            $chk = $db->prepare('SELECT id FROM sys_users WHERE username = ? LIMIT 1');
            $chk->execute([$candidateUsername]);
            if (!$chk->fetch()) {
                break;
            }
            $candidateUsername = $cleanUsername . $counter;
            $counter++;
        }

        // Generate unguessable random password hash
        $randomSecret = bin2hex(random_bytes(32));
        $passHash = password_hash($randomSecret, PASSWORD_DEFAULT);

        $stmt = $db->prepare('
            INSERT INTO sys_users (username, full_name, email, role, password_hash, is_active, is_device, must_reset_password, created_at)
            VALUES (?, ?, ?, ?, ?, 1, 0, 0, NOW())
        ');
        $success = $stmt->execute([$candidateUsername, $fullName, $email, $role, $passHash]);

        if (!$success) {
            self::setLastError('Database insert failed during auto-provisioning');
            return null;
        }

        $newUserId = (int)$db->lastInsertId();

        if (function_exists('writeAuditLog')) {
            writeAuditLog(
                'security',
                'sys_users',
                (string)$newUserId,
                "User auto-provisioned via OIDC SSO: {$candidateUsername} ({$email}) with role '{$role}'",
                'create',
                $newUserId
            );
        }

        $reloaded = $db->prepare('
            SELECT id, username, full_name, email, role, extension, extension_type,
                   sip_password, allowed_phone_mode, theme_preference, language_preference, is_active,
                   is_device, must_reset_password, two_factor_enabled, token_epoch
            FROM sys_users WHERE id = ? LIMIT 1
        ');
        $reloaded->execute([$newUserId]);
        $row = $reloaded->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Synchronizes the user's profile photo from the configured OIDC claim (best-effort).
     * An empty `avatar_claim_name` setting disables the feature.
     *
     * @param array<string, mixed> $claims
     */
    public static function syncAvatarFromClaims(int $userId, array $claims): bool
    {
        if ($userId <= 0 || $claims === []) {
            return false;
        }
        $settings = self::getSettings();
        $claimName = trim((string) ($settings['avatar_claim_name'] ?? 'picture'));
        if ($claimName === '') {
            return false;
        }

        require_once __DIR__ . '/SsoAvatarSyncService.php';
        $source = SsoAvatarSyncService::extractClaimValue($claims, $claimName);
        if ($source === null) {
            return false;
        }

        $mode = trim((string) ($settings['avatar_sync_mode'] ?? SsoAvatarSyncService::MODE_MISSING_ONLY));
        $trustedOrigin = SsoAvatarSyncService::extractOriginHostPort((string) ($settings['discovery_url'] ?? ''));
        return SsoAvatarSyncService::syncUserAvatar($userId, $source, $mode, $trustedOrigin);
    }

    /**
     * The extension number the identity provider sends in the claim named by the
     * `extension_claim_name` setting (supports top-level keys and dot-separated paths such as
     * `aipbx.extension`). null when the setting is empty or the claim is absent or blank; '' when
     * the claim is there but is not a string or a number. Whether the value is a usable extension
     * is up to the caller (see isValidExtensionClaim()).
     *
     * @param array<string, mixed> $claims
     */
    public static function extensionClaim(array $claims): ?string
    {
        $name = trim(self::getSetting('extension_claim_name', ''));
        if ($name === '') {
            return null;
        }
        $found = false;
        $value = null;
        if (array_key_exists($name, $claims)) {
            $found = true;
            $value = $claims[$name];
        } elseif (str_contains($name, '.')) {
            $cur = $claims;
            $found = true;
            foreach (explode('.', $name) as $part) {
                if ($part === '' || !is_array($cur) || !array_key_exists($part, $cur)) {
                    $found = false;
                    break;
                }
                $cur = $cur[$part];
            }
            if ($found) {
                $value = $cur;
            }
        }
        if (!$found || $value === null) {
            return null;
        }
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    /** An extension number as the portal accepts it for a user (3 to 6 digits). */
    public static function isValidExtensionClaim(string $value): bool
    {
        return preg_match('/\A\d{3,6}\z/D', $value) === 1;
    }

    /**
     * Applies the extension claim at sign-in. A user created at this sign-in gets the extension,
     * like an extension added under System → Users (pending until Apply). An existing user's
     * extension is never changed here: when the claim says something else, the user is told that
     * the identity provider has the wrong extension, and the audit log records it. A sign-in never
     * fails because of the claim.
     *
     * @param array<string, mixed> $user   the sys_users row (findUserByEmail())
     * @param array<string, mixed> $claims
     * @return array{user: array<string, mixed>, notice: array{type: string, message: string}|null}
     */
    public static function applyExtensionClaim(array $user, array $claims, bool $createdNow): array
    {
        $claim = self::extensionClaim($claims);
        if ($claim === null) {
            return ['user' => $user, 'notice' => null];
        }
        $userId = (int) ($user['id'] ?? 0);
        $current = trim((string) ($user['extension'] ?? ''));
        $valid = self::isValidExtensionClaim($claim);
        // Only validated digits (or the stored extension, escaped) go into the HTML notice.
        $shown = $valid ? $claim : '(invalid)';
        $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        if (!$createdNow) {
            if ($valid && $claim === $current) {
                return ['user' => $user, 'notice' => null];
            }
            self::auditExtension($userId, "OIDC extension claim {$shown} differs from the PBX extension "
                . ($current !== '' ? $current : '(none)') . ' of ' . (string) ($user['username'] ?? '') . '; not changed');
            if (!$valid) {
                $message = t('oidc.ext_invalid', 'The extension in your identity provider account is not a valid extension number (3 to 6 digits). Ask your administrator to correct it in the identity provider.');
            } elseif ($current === '') {
                $message = sprintf(t('oidc.ext_mismatch_none', 'Your identity provider account says extension %s, but your PBX account has no extension. Nothing was changed: ask your administrator to correct it.'), $claim);
            } else {
                $message = sprintf(t('oidc.ext_mismatch', 'Your identity provider account says extension %1$s, but your extension in the PBX is %2$s. Nothing was changed: ask your administrator to correct the extension in the identity provider.'), $claim, $esc($current));
            }
            return ['user' => $user, 'notice' => ['type' => 'warning', 'message' => $message]];
        }

        if (!$valid) {
            self::auditExtension($userId, 'OIDC extension claim is not a valid extension number; user created without an extension');
            return ['user' => $user, 'notice' => ['type' => 'warning', 'message' => t('oidc.ext_invalid', 'The extension in your identity provider account is not a valid extension number (3 to 6 digits). Ask your administrator to correct it in the identity provider.')]];
        }
        if ($current !== '') {
            return ['user' => $user, 'notice' => null];
        }
        try {
            self::assignExtension($user, $claim);
        } catch (\Throwable $e) {
            self::auditExtension($userId, "OIDC extension claim {$claim} not assigned: " . mb_substr($e->getMessage(), 0, 160));
            return ['user' => $user, 'notice' => ['type' => 'warning', 'message' => sprintf(t('oidc.ext_taken', 'Extension %s from your identity provider account is already used in the PBX, so your account has no extension yet. Ask your administrator to correct it in the identity provider.'), $claim)]];
        }
        $reloaded = self::findUserByEmail((string) ($user['email'] ?? '')) ?? (['extension' => $claim] + $user);
        return ['user' => $reloaded, 'notice' => ['type' => 'info', 'message' => sprintf(t('oidc.ext_assigned', 'Extension %s from your identity provider account was assigned to you. It starts working once the pending changes are applied.'), $claim)]];
    }

    /**
     * Gives a user without an extension the number $extension, the way System → Users does:
     * a new SIP password, the PJSIP settings and the pending changes to apply.
     *
     * @param array<string, mixed> $user
     * @throws \Exception when the number is used by another user or any other internal number
     */
    private static function assignExtension(array $user, string $extension): void
    {
        require_once dirname(__DIR__) . '/internal_numbers.php';
        require_once dirname(__DIR__) . '/sip_helper.php';
        require_once dirname(__DIR__) . '/asterisk_sync.php';
        $userId = (int) $user['id'];
        $fullName = (string) ($user['full_name'] ?? '');
        $db = getDB();
        $lockName = 'aipbx_oidc_ext_' . $extension;
        $lockAcquired = false;
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $lockStmt = $db->prepare('SELECT GET_LOCK(?, 5)');
            $lockStmt->execute([$lockName]);
            if ((int) $lockStmt->fetchColumn() !== 1) {
                throw new \Exception("extension {$extension} assignment lock timed out");
            }
            $lockAcquired = true;
        }
        try {
            $db->beginTransaction();
            try {
                $taken = $db->prepare('SELECT COUNT(*) FROM sys_users WHERE extension = ? AND id != ?');
                $taken->execute([$extension, $userId]);
                if ((int) $taken->fetchColumn() > 0) {
                    throw new \Exception("extension {$extension} belongs to another user");
                }
                internalNumberValidate($extension, 'user', $userId);
                $sipPassword = \SIPHelper::generateStrongSIPPassword(20);
                $upd = $db->prepare("UPDATE sys_users SET extension = ?, cid_internal = ?, sip_password = ? WHERE id = ? AND (extension IS NULL OR extension = '')");
                $upd->execute([$extension, $extension, $sipPassword, $userId]);
                if ($upd->rowCount() !== 1) {
                    throw new \Exception("user {$userId} already has an extension or no longer exists");
                }
                \SIPHelper::syncExtensionToSIP($extension, $fullName, $sipPassword);
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        } finally {
            if ($lockAcquired) {
                try {
                    $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (\Throwable $ignore) {
                }
            }
        }
        markPendingSync('extensions', 'extension', $extension, "Extension: {$extension} ({$fullName}, OIDC)", 'create', $userId);
        markPendingSync('general_dialplan', 'extension', $extension, "Extension dialplan: {$extension}", 'update', $userId);
        self::auditExtension($userId, "Extension {$extension} assigned from the OIDC claim at first sign-in");
    }

    private static function auditExtension(int $userId, string $message): void
    {
        if (function_exists('writeAuditLog')) {
            writeAuditLog('security', 'sys_users', (string) $userId, $message, 'oidc_extension', $userId > 0 ? $userId : null);
        }
    }

    /**
     * Starts a web session for the authenticated user and returns redirect path.
     *
     * @param array<string, mixed> $user
     */
    public static function loginUser(array $user, string $clientIp = '127.0.0.1'): string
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
                logLoginAttempt($clientIp, (string)$user['username'], 'SUCCESS');
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog(
                    'security',
                    'sys_users',
                    (string)$user['id'],
                    "User '{$user['username']}' signed in with OIDC SSO, required to reset password.",
                    'oidc_login',
                    (int)$user['id']
                );
            }
            return '/force-reset';
        }

        $uiLang = (defined('UI_LANGUAGES') && isset(UI_LANGUAGES[$user['language_preference'] ?? '']))
            ? $user['language_preference']
            : (defined('DEFAULT_UI_LANGUAGE') ? DEFAULT_UI_LANGUAGE : 'en');
        $extra = [
            'role'               => $user['role'],
            'extension_type'     => $user['extension_type'] ?? '',
            'allowed_phone_mode' => $user['allowed_phone_mode'] ?? 'both',
            'theme'              => $user['theme_preference'] ?? null,
            'language'           => $user['language_preference'] ?? 'tr',
            'ui_language'        => $uiLang,
            'auth_method'        => 'oidc',
            'auth_provider'      => 'oidc',
            'auth_time'          => time(),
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
            $_SESSION['extension'] = $user['extension'] ?? '';
            $_SESSION['last_activity'] = time();
            foreach ($extra as $k => $v) {
                $_SESSION[$k] = $v;
            }
        }

        unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);

        // Log login attempt
        if (function_exists('logLoginAttempt')) {
            logLoginAttempt($clientIp, (string)$user['username'], 'SUCCESS');
        }

        // Record audit log
        if (function_exists('writeAuditLog')) {
            writeAuditLog(
                'security',
                'sys_users',
                (string)$user['id'],
                "User '{$user['username']}' signed in via OIDC SSO ({$user['email']}).",
                'oidc_login',
                (int)$user['id']
            );
        }

        $fallback = function_exists('roleHomePath') ? roleHomePath((string)$user['role']) : '/dashboard';
        return AuthReturnTo::consume($fallback, $user);
    }
}
