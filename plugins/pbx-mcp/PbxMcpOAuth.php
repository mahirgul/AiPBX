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
        $slot = self::acquireIntrospectionSlot();
        try {
            $claims = self::introspect($token, $config);
        } finally {
            fclose($slot);
        }
        $principal = self::principal($claims, $config, time());
        if ($principal === null) {
            self::challenge(401, 'invalid_token');
        }
        ApiRequestContext::rateLimitClient('mcp-oauth-user:' . $principal['user_id'], 120, true, 'oauth');
        if (!$principal['read'] || !self::isActiveAdmin($principal['user_id'])) {
            self::challenge(403, 'insufficient_scope');
        }
        return $principal;
    }

    private static function acquireIntrospectionSlot()
    {
        $dir = ApiRequestContext::rateLimitDirectory();
        for ($i = 0; $i < 4; $i++) {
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

    private static function introspect(string $token, array $config): array
    {
        $curl = curl_init($config['endpoint']);
        if ($curl === false) {
            ApiResponse::error('OAUTH_UNAVAILABLE', 'The MCP authorization server is unavailable.', 503);
        }
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 2000, CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => urlencode($config['client']) . ':' . urlencode($config['secret']),
            CURLOPT_POSTFIELDS => http_build_query(['token' => $token, 'token_type_hint' => 'access_token']),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 16384) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (curl_exec($curl) !== true || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            ApiResponse::error('OAUTH_UNAVAILABLE', 'The MCP authorization server is unavailable.', 503);
        }
        $claims = json_decode($body, true);
        return is_array($claims) ? $claims : [];
    }

    public static function principal(array $claims, array $config, int $now): ?array
    {
        $audience = $claims['aud'] ?? [];
        $subject = $claims['sub'] ?? null;
        $ttl = $claims['exp'] ?? 0;
        if (($claims['active'] ?? false) !== true
            || !is_string($claims['iss'] ?? null) || !hash_equals($config['issuer'], $claims['iss'])
            || (isset($claims['token_type']) && (!is_string($claims['token_type']) || strcasecmp($claims['token_type'], 'Bearer') !== 0))
            || !is_int($ttl) || $ttl <= $now || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now))
            || !in_array($config['resource'], is_array($audience) ? $audience : [$audience], true)
            || !is_string($subject) || $subject === '') {
            return null;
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
