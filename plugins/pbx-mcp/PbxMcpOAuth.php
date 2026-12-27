<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/src/services/ForgotPasswordService.php';

final class PbxMcpOAuth
{
    public const READ = 'mcp:read';
    public const PROPOSE = 'mcp:propose';
    public const CDR = 'mcp:cdr';
    public const RECORDINGS = 'mcp:recordings';
    public const CALL_CONTROL = 'mcp:call_control';
    public const PATH = '/api/plugins/pbx-mcp';
    public const METADATA_PATH = '/.well-known/oauth-protected-resource' . self::PATH;

    public static function configuration(): ?array
    {
        $issuer = (string) portalEnv('AIPBX_MCP_OAUTH_ISSUER', '');
        $endpoint = (string) portalEnv('AIPBX_MCP_OAUTH_INTROSPECTION_URL', '');
        $client = (string) portalEnv('AIPBX_MCP_OAUTH_CLIENT_ID', '');
        $secret = (string) portalEnv('AIPBX_MCP_OAUTH_CLIENT_SECRET', '');
        $subjects = json_decode((string) portalEnv('AIPBX_MCP_OAUTH_SUBJECTS', ''), true);
        $issuerOrigin = self::origin($issuer);
        if ($issuerOrigin === null || $issuerOrigin !== self::origin($endpoint) || $client === '' || $secret === ''
            || !is_array($subjects) || $subjects === []) {
            return null;
        }
        $resource = rtrim(ForgotPasswordService::portalUrl(), '/') . self::PATH;
        if (self::origin($resource) === null) {
            return null;
        }
        return [
            'issuer' => $issuer, 'endpoint' => $endpoint, 'client' => $client, 'secret' => $secret, 'subjects' => $subjects,
            'resource' => $resource,
        ];
    }

    public static function metadata(array $config): array
    {
        return [
            'resource' => $config['resource'], 'authorization_servers' => [$config['issuer']],
            'scopes_supported' => [self::READ, self::PROPOSE, self::CDR, self::RECORDINGS, self::CALL_CONTROL], 'bearer_methods_supported' => ['header'],
        ];
    }

    public static function toolScope(string $name): ?string
    {
        return match ($name) {
            'call_history' => self::CDR,
            'recording_search' => self::RECORDINGS,
            'propose_extension_dnd' => self::PROPOSE,
            'call_originate', 'call_transfer', 'call_park', 'call_hangup' => self::CALL_CONTROL,
            default => null,
        };
    }

    public static function hasToolScope(string $scope, array $principal): bool
    {
        return $scope === self::PROPOSE ? $principal['propose'] : in_array($scope, $principal['scopes'] ?? [], true);
    }

    public static function challenge(int $status = 401, string $error = '', string $scope = self::READ): never
    {
        $sanitize = static fn(string $v): string => str_replace(["\r", "\n", '"', '\\'], '', $v);
        $parameters = [];
        if ($error !== '') {
            $parameters[] = 'error="' . $sanitize($error) . '"';
        }
        if (self::configuration() !== null) {
            $parameters[] = 'resource_metadata="' . $sanitize(rtrim(ForgotPasswordService::portalUrl(), '/') . self::METADATA_PATH) . '"';
            $parameters[] = 'scope="' . $sanitize($scope) . '"';
        }
        header('WWW-Authenticate: Bearer' . ($parameters === [] ? '' : ' ' . implode(', ', $parameters)));
        ApiResponse::error($status === 403 ? 'FORBIDDEN_SCOPE' : ($error === '' ? 'UNAUTHORIZED' : 'INVALID_TOKEN'), 'MCP authorization is required.', $status);
    }

    public static function authenticate(string $token, array $config): array
    {
        $clientIp = function_exists('getClientIP') ? getClientIP() : 'unknown';
        $cacheKey = self::tokenCacheKey($token, $config['issuer']);
        $cached = self::readTokenCache($cacheKey);
        if ($cached !== null) {
            if (($cached['active'] ?? false) !== true) {
                ApiRequestContext::rateLimitClient('mcp-oauth-fail:' . $clientIp, 15, false, 'mcp_ip');
                self::challenge(401, 'invalid_token');
            }
            $claims = is_array($cached['claims'] ?? null) ? $cached['claims'] : [];
        } else {
            // Limit per-IP in-flight introspection so one abusive IP cannot starve all global slots.
            $ipSlot = self::acquirePerIpIntrospectionSlot($clientIp);
            try {
                $slot = self::acquireIntrospectionSlot();
                try {
                    $claims = self::introspect($token, $config);
                } finally {
                    fclose($slot);
                }
            } finally {
                fclose($ipSlot);
            }
        }
        $now = time();
        $principal = self::principal($claims, $config, $now);
        if ($principal === null) {
            self::writeTokenCache($cacheKey, ['active' => false], 20);
            ApiRequestContext::rateLimitClient('mcp-oauth-fail:' . $clientIp, 15, false, 'mcp_ip');
            self::challenge(401, 'invalid_token');
        }
        if ($cached === null) {
            $ttl = max(5, min(30, ((int) ($claims['exp'] ?? ($now + 30))) - $now));
            self::writeTokenCache($cacheKey, ['active' => true, 'claims' => $claims], $ttl);
        }
        ApiRequestContext::rateLimitClient('mcp-oauth-user:' . $principal['user_id'], 100, true, 'oauth');
        if (!$principal['read'] || !self::isActiveAdmin($principal['user_id'])) {
            self::challenge(403, 'insufficient_scope');
        }
        return $principal;
    }

    private static function acquirePerIpIntrospectionSlot(string $clientIp)
    {
        $dir = ApiRequestContext::rateLimitDirectory();
        $bucket = substr(hash('sha256', 'mcp-ip-slot:' . $clientIp), 0, 16);
        $fp = @fopen($dir . '/mcp-introspect-ip-' . $bucket . '.lock', 'c');
        if ($fp !== false && flock($fp, LOCK_EX | LOCK_NB)) {
            return $fp;
        }
        if ($fp !== false) {
            fclose($fp);
        }
        header('Retry-After: 1');
        ApiResponse::error('OAUTH_BUSY', 'MCP authorization is busy. Retry shortly.', 503);
    }

    private static function acquireIntrospectionSlot()
    {
        $dir = ApiRequestContext::rateLimitDirectory();
        for ($i = 0; $i < 8; $i++) {
            $fp = @fopen($dir . '/mcp-introspection-' . $i . '.lock', 'c');
            if ($fp !== false) {
                if (flock($fp, LOCK_EX | LOCK_NB)) {
                    return $fp;
                }
                fclose($fp);
            }
        }
        header('Retry-After: 1');
        ApiResponse::error('OAUTH_BUSY', 'MCP authorization is busy. Retry shortly.', 503);
    }

    private static function tokenCacheKey(string $token, string $issuer): string
    {
        $secret = (string) (portalEnv('APP_KEY', '') ?: portalEnv('JWT_SECRET', '') ?: portalEnv('CHAT_JWT_SECRET', '') ?: (defined('DB_PASS') ? constant('DB_PASS') : __FILE__));
        return hash_hmac('sha256', $issuer . "\0" . $token, $secret);
    }

    /** @return array<string, mixed>|null */
    private static function readTokenCache(string $key): ?array
    {
        $path = ApiRequestContext::rateLimitDirectory() . '/mcp-tok-' . substr($key, 0, 24) . '.json';
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, 16384);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['key'] ?? '') !== $key || !is_int($data['expires'] ?? null) || $data['expires'] <= time()) {
            return null;
        }
        return $data;
    }

    /** @param array<string, mixed> $entry */
    private static function writeTokenCache(string $key, array $entry, int $ttl): void
    {
        $dir = ApiRequestContext::rateLimitDirectory();
        $path = $dir . '/mcp-tok-' . substr($key, 0, 24) . '.json';
        if (is_link($path)) {
            return;
        }
        $payload = json_encode($entry + ['key' => $key, 'expires' => time() + max(1, $ttl)], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            return;
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $payload, LOCK_EX) === strlen($payload)) {
            @chmod($tmp, 0640);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
            }
        } else {
            @unlink($tmp);
        }
    }

    /**
     * Optional HTTP transport hook for offline unit tests:
     * `fn(string $url, list<string> $resolve, array<string, mixed> $config, string $token): ?array{status: int, body: string}`
     *
     * @var (callable(string, list<string>, array<string, mixed>, string): ?array{status: int, body: string})|null
     */
    public static $introspectTransport = null;

    /**
     * Resolve and call the configured RFC 7662 introspection endpoint with DNS pinning.
     *
     * @param array<string, mixed> $config
     * @return array{ok: true, claims: array<string, mixed>}|array{ok: false, code: string, message: string, status: int}
     */
    public static function introspectClaims(string $token, array $config): array
    {
        require_once dirname(__DIR__, 2) . '/web/src/services/ai/AiEndpointGuard.php';
        $allowPrivate = portalEnv('AIPBX_MCP_OAUTH_ALLOW_PRIVATE', '0') === '1';
        try {
            $resolve = AiEndpointGuard::validatedResolve((string) $config['endpoint'], $allowPrivate, false);
        } catch (CloudAiException) {
            return [
                'ok' => false,
                'code' => 'OAUTH_UNAVAILABLE',
                'message' => 'The MCP authorization server endpoint is invalid or blocked.',
                'status' => 503,
            ];
        }
        if (self::$introspectTransport !== null) {
            $response = (self::$introspectTransport)((string) $config['endpoint'], $resolve, $config, $token);
            if ($response === null || ($response['status'] ?? 0) !== 200) {
                return [
                    'ok' => false,
                    'code' => 'OAUTH_UNAVAILABLE',
                    'message' => 'The MCP authorization server is unavailable.',
                    'status' => 503,
                ];
            }
            $claims = json_decode((string) ($response['body'] ?? ''), true);
            return ['ok' => true, 'claims' => is_array($claims) ? $claims : []];
        }
        $curl = curl_init((string) $config['endpoint']);
        if ($curl === false) {
            return [
                'ok' => false,
                'code' => 'OAUTH_UNAVAILABLE',
                'message' => 'The MCP authorization server is unavailable.',
                'status' => 503,
            ];
        }
        $body = '';
        $opts = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 2000, CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => urlencode((string) $config['client']) . ':' . urlencode((string) $config['secret']),
            CURLOPT_POSTFIELDS => http_build_query(['token' => $token, 'token_type_hint' => 'access_token']),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 16384) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve !== []) {
            $opts[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($curl, $opts);
        if (curl_exec($curl) !== true || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return [
                'ok' => false,
                'code' => 'OAUTH_UNAVAILABLE',
                'message' => 'The MCP authorization server is unavailable.',
                'status' => 503,
            ];
        }
        $claims = json_decode($body, true);
        return ['ok' => true, 'claims' => is_array($claims) ? $claims : []];
    }

    /** @return array<string, mixed> */
    private static function introspect(string $token, array $config): array
    {
        $result = self::introspectClaims($token, $config);
        if (!$result['ok']) {
            ApiResponse::error($result['code'], $result['message'], $result['status']);
        }
        return $result['claims'];
    }

    public static function principal(array $claims, array $config, int $now): ?array
    {
        $audience = $claims['aud'] ?? [];
        $subject = $claims['sub'] ?? null;
        $ttl = $claims['exp'] ?? 0;
        $maxTtl = max(60, (int) portalEnv('AIPBX_MCP_OAUTH_MAX_TTL', '86400'));
        if (($claims['active'] ?? false) !== true
            || !is_string($claims['iss'] ?? null) || !hash_equals($config['issuer'], $claims['iss'])
            || (isset($claims['token_type']) && (!is_string($claims['token_type']) || strcasecmp($claims['token_type'], 'Bearer') !== 0))
            || !is_int($ttl) || $ttl <= $now || ($ttl - $now) > $maxTtl
            || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now))
            || !in_array($config['resource'], is_array($audience) ? $audience : [$audience], true)
            || !is_string($subject) || $subject === '') {
            return null;
        }
        $allowedClientsRaw = trim((string) portalEnv('AIPBX_MCP_OAUTH_ALLOWED_CLIENTS', ''));
        if ($allowedClientsRaw !== '') {
            $allowedClients = array_values(array_filter(array_map('trim', explode(',', $allowedClientsRaw))));
            $tokenClient = is_string($claims['client_id'] ?? null) ? $claims['client_id']
                : (is_string($claims['azp'] ?? null) ? $claims['azp'] : '');
            if ($tokenClient === '' || !in_array($tokenClient, $allowedClients, true)) {
                return null;
            }
        }
        $userId = $config['subjects'][$subject] ?? null;
        if (!is_int($userId) || $userId <= 0) {
            return null;
        }
        $scopeStr = is_string($claims['scope'] ?? null) ? trim($claims['scope']) : '';
        $scopes = $scopeStr === '' ? [] : (preg_split('/\s+/', $scopeStr, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        return ['user_id' => $userId, 'subject' => $subject, 'issuer' => $config['issuer'], 'read' => in_array(self::READ, $scopes, true), 'propose' => in_array(self::PROPOSE, $scopes, true), 'scopes' => $scopes];
    }

    public static function isActiveAdmin(int $userId): bool
    {
        return (bool) DBHelper::fetchColumn(
            "SELECT 1 FROM sys_users u WHERE u.id = ? AND u.is_active = 1 AND u.is_device = 0
             AND (u.role = 'admin' OR EXISTS (SELECT 1 FROM sys_user_roles r WHERE r.user_id = u.id AND r.role_key = 'admin'))",
            [$userId]
        );
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])
            || preg_match('/[\s"\\\\]/', $url)) {
            return null;
        }
        return strtolower($parts['host']) . ':' . ($parts['port'] ?? 443);
    }
}
