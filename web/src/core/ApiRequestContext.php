<?php

declare(strict_types=1);

require_once __DIR__ . '/ApiResponse.php';
require_once dirname(__DIR__, 2) . '/auth.php';

/**
 * Stateless authentication, scope authorization, IP allowlist verification,
 * rate limiting, and in-memory request context for /api/v1/* endpoints.
 */
final class ApiRequestContext
{
    /** @var array<string, mixed>|null */
    private static ?array $tokenRow = null;

    /** @var list<string> */
    private static array $scopes = [];

    private static string $internalCsrf = '';

    /**
     * Authenticate the incoming API request via Bearer token (`apbx_...`)
     * or an active admin browser session (for interactive OpenAPI / admin tools).
     * A dedicated bearer-only scope disables session authentication and wildcard grants.
     */
    public static function authenticate(?string $bearerOnlyScope = null, array $additionalScopes = []): void
    {
        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $authHeader = (string)($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }

        if (preg_match('/^Bearer\s+(apbx_[A-Za-z0-9_-]{20,80})$/i', trim($authHeader), $m)) {
            self::authenticateBearerToken($m[1], $bearerOnlyScope, $additionalScopes);
            return;
        }

        if ($bearerOnlyScope !== null) {
            header('WWW-Authenticate: Bearer');
            ApiResponse::error('UNAUTHORIZED', 'An API bearer token is required.', 401);
        }

        // Allow logged-in admin session for browser-based GETs or CSRF-verified mutations.
        // The epoch check first, as on every page: it also reloads the role.
        if (isset($_SESSION['user_id']) && _isSessionActivityFresh() && _isSessionEpochCurrent() && userHasRole('admin')) {
            $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
            if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                $csrfHeader = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
                if (!verifyCSRFToken($csrfHeader)) {
                    ApiResponse::error('CSRF_REQUIRED', 'Missing or invalid X-CSRF-Token header for session-authenticated API mutation.', 403);
                }
            }
            self::$scopes = ['*'];
            self::$internalCsrf = getCSRFToken();
            $GLOBALS['AIPBX_AUDIT_ACTOR'] = null;
            return;
        }

        ApiResponse::error(
            'UNAUTHORIZED',
            'Missing or invalid Authorization: Bearer apbx_<token> header.',
            401
        );
    }

    private static function authenticateBearerToken(string $rawToken, ?string $bearerOnlyScope, array $additionalScopes): void
    {
        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        // Admission before resolving trusted proxy settings or looking up the token.
        self::rateLimitClient('api-bearer-peer:' . $peer, 10_000, false, 'peer');
        $clientIp = getClientIP();
        self::rateLimitClient('api-bearer-ip:' . $clientIp, 1200, false, 'client');
        $hash = hash('sha256', $rawToken);
        $db = getDB();
        $stmt = $db->prepare('SELECT * FROM sys_api_tokens WHERE token_hash = ? LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['is_active'])) {
            if ($bearerOnlyScope !== null) {
                header('WWW-Authenticate: Bearer error="invalid_token"');
            }
            ApiResponse::error('INVALID_TOKEN', 'API token is invalid or has been revoked.', 401);
        }

        if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) {
            if ($bearerOnlyScope !== null) {
                header('WWW-Authenticate: Bearer error="invalid_token"');
            }
            ApiResponse::error('TOKEN_EXPIRED', 'API token has expired.', 401);
        }

        $decodedScopes = json_decode((string)($row['scopes_json'] ?? '[]'), true);
        if ($bearerOnlyScope !== null && (!is_array($decodedScopes)
            || !self::matchesDedicatedScopes($decodedScopes, $bearerOnlyScope, $additionalScopes))) {
            ApiResponse::error('FORBIDDEN_SCOPE', "A dedicated API token for {$bearerOnlyScope} is required.", 403);
        }
        $scopes = is_array($decodedScopes) ? array_values(array_map('strval', $decodedScopes)) : [];

        if (!self::isIpAllowed($clientIp, (string)($row['allowed_ips'] ?? ''))) {
            ApiResponse::error('IP_NOT_ALLOWED', "Client IP ({$clientIp}) is not in the token's allowlist.", 403);
        }

        $rateLimit = max(10, (int)($row['rate_limit_per_min'] ?? 120));
        self::enforceRateLimit((int)$row['id'], $rateLimit);

        // Throttled update of last_used_at (at most once every 30 seconds)
        $lastUsed = !empty($row['last_used_at']) ? strtotime((string)$row['last_used_at']) : 0;
        if ((time() - $lastUsed) >= 30 || ($row['last_used_ip'] ?? '') !== $clientIp) {
            try {
                $upd = $db->prepare('UPDATE sys_api_tokens SET last_used_at = NOW(), last_used_ip = ? WHERE id = ?');
                $upd->execute([$clientIp, $row['id']]);
            } catch (\Throwable $e) {
                // Non-blocking telemetry
            }
        }

        self::$tokenRow = $row;
        self::$scopes = $scopes;
        if (!empty($row['plugin_slug'])) {
            $GLOBALS['AIPBX_AUDIT_ACTOR'] = '[Plugin: ' . $row['plugin_slug'] . ']';
        } else {
            $GLOBALS['AIPBX_AUDIT_ACTOR'] = '[API: ' . $row['name'] . ']';
        }
        if ($bearerOnlyScope !== null) {
            return;
        }

        // Detach any active PHP session before populating in-memory admin context
        // so Bearer-authenticated API requests can never persist admin privileges
        // back into a browser's PHPSESSID session store.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        $_SESSION = [];

        // Populate in-memory request context so existing services work without cookies
        self::$internalCsrf = bin2hex(random_bytes(32));
        $_SESSION['csrf_token'] = self::$internalCsrf;
        $_SESSION['user_id'] = !empty($row['created_by']) ? (int)$row['created_by'] : null;
        $_SESSION['user_role'] = 'admin';
        $_SESSION['user_roles'] = ['admin'];
    }

    /**
     * Enforce that the current token holds the required scope.
     * Note: `<domain>:write` automatically grants `<domain>:read`, and `*` grants all scopes.
     */
    public static function requireScope(string $requiredScope): void
    {
        if (self::hasScope($requiredScope)) {
            return;
        }
        ApiResponse::error(
            'FORBIDDEN_SCOPE',
            "API token lacks the required scope: {$requiredScope}",
            403,
            ['required_scope' => $requiredScope, 'granted_scopes' => self::$scopes]
        );
    }

    public static function hasScope(string $requiredScope): bool
    {
        if (in_array('*', self::$scopes, true) || in_array($requiredScope, self::$scopes, true)) {
            return true;
        }
        if (str_contains($requiredScope, ':')) {
            [$domain, $action] = explode(':', $requiredScope, 2);
            if (in_array($domain . ':*', self::$scopes, true)) {
                return true;
            }
            if ($action === 'read' && in_array($domain . ':write', self::$scopes, true)) {
                return true;
            }
        }
        return false;
    }

    public static function matchesDedicatedScopes(array $scopes, string $requiredScope, array $additionalScopes = []): bool
    {
        return array_is_list($scopes) && in_array($requiredScope, $scopes, true)
            && array_all($scopes, static fn(mixed $scope): bool => $scope === $requiredScope || in_array($scope, $additionalScopes, true));
    }

    public static function csrfToken(): string
    {
        if (self::$internalCsrf === '') {
            self::$internalCsrf = getCSRFToken();
        }
        return self::$internalCsrf;
    }

    /**
     * Parse JSON request body (or form-encoded fallback) and inject internal CSRF token.
     *
     * @return array<string, mixed>
     */
    public static function jsonBody(): array
    {
        $raw = (string)file_get_contents('php://input');
        $data = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                ApiResponse::error('INVALID_JSON', 'Request body must be a valid JSON object.', 400);
            }
            $data = $decoded;
        } elseif (!empty($_POST)) {
            $data = $_POST;
        }
        $data['csrf_token'] = self::csrfToken();
        return $data;
    }

    /**
     * Parse `page` and `per_page` query parameters.
     *
     * @return array{page: int, per_page: int, offset: int}
     */
    public static function pagination(int $defaultPerPage = 50, int $maxPerPage = 200): array
    {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = max(1, min($maxPerPage, (int)($_GET['per_page'] ?? $defaultPerPage)));
        return [
            'page'     => $page,
            'per_page' => $perPage,
            'offset'   => ($page - 1) * $perPage,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function tokenRow(): ?array
    {
        return self::$tokenRow;
    }

    /** @return list<string> */
    public static function grantedScopes(): array
    {
        return self::$scopes;
    }

    public static function userId(): ?int
    {
        return isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0
            ? (int)$_SESSION['user_id']
            : null;
    }

    public static function isIpAllowed(string $clientIp, string $allowlist): bool
    {
        $allowlist = trim($allowlist);
        if ($allowlist === '' || $allowlist === '*') {
            return true;
        }
        $normClient = ProxyTrust::normalizeIp($clientIp);
        $clientBin = @inet_pton($normClient);
        if ($clientBin === false) {
            return false;
        }
        $entries = array_values(array_filter(
            array_map('trim', explode(',', $allowlist)),
            static fn(string $e): bool => $e !== ''
        ));
        if ($entries === []) {
            return false;
        }
        foreach ($entries as $entry) {
            if (!str_contains($entry, '/')) {
                $normEntry = ProxyTrust::normalizeIp($entry);
                $entryBin = @inet_pton($normEntry);
                if ($entryBin !== false && $entryBin === $clientBin) {
                    return true;
                }
                continue;
            }
            $parts = explode('/', $entry);
            if (count($parts) !== 2 || $parts[1] === '' || !ctype_digit($parts[1])) {
                continue;
            }
            $bits = (int) $parts[1];
            if ($bits === 0) {
                $subNorm = ProxyTrust::normalizeIp($parts[0]);
                $subBin = @inet_pton($subNorm);
                if ($subBin !== false && strlen($subBin) === strlen($clientBin)) {
                    $canon = @inet_ntop($subBin);
                    if ((strlen($clientBin) === 4 && $canon === '0.0.0.0') || (strlen($clientBin) === 16 && $canon === '::')) {
                        return true;
                    }
                }
                continue;
            }
            if (ProxyTrust::ipInCidr($normClient, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function rateLimitClient(string $key, int $limitPerMin, bool $sendHeaders = true, string $bucket = 'client'): void
    {
        $bucket = in_array($bucket, ['client', 'peer', 'oauth'], true) ? $bucket : 'client';
        self::enforceRateLimit('external:' . $key, $limitPerMin, $sendHeaders, $bucket);
    }

    public static function rateLimitDirectory(): string
    {
        $dir = (string) portalEnv('AIPBX_API_RATE_LIMIT_DIR', '/var/lib/aipbx/api-ratelimit');
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            ApiResponse::error('RATE_LIMIT_UNAVAILABLE', 'The request limiter is temporarily unavailable.', 503);
        }
        return $dir;
    }

    private static function rateLimitSecret(): string
    {
        $secret = portalEnv('APP_KEY') ?: portalEnv('JWT_SECRET') ?: portalEnv('CHAT_JWT_SECRET');
        if ($secret !== '') {
            return (string) $secret;
        }
        $dbPass = defined('DB_PASS') ? (string) constant('DB_PASS') : '';
        return $dbPass !== '' ? $dbPass : __FILE__;
    }

    private static function enforceRateLimit(int|string $tokenId, int $limitPerMin, bool $sendHeaders = true, string $bucket = 'client'): void
    {
        $window = intdiv(time(), 60);
        $resetAt = ($window + 1) * 60;
        $key = hash_hmac('sha256', (string) $tokenId, self::rateLimitSecret());
        // Keep anonymous traffic, proxy peers, OAuth principals, and tokens in isolated shards.
        $prefix = is_int($tokenId) ? 'token-' : ($bucket . '-');
        $base = self::rateLimitDirectory() . '/' . $prefix . substr($key, 0, 2);
        $lock = @fopen($base . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            ApiResponse::error('RATE_LIMIT_UNAVAILABLE', 'The request limiter is temporarily unavailable.', 503);
        }

        try {
            $file = $base . '.json';
            $raw = is_file($file) ? @file_get_contents($file, false, null, 0, 65536) : null;
            $stored = is_string($raw) ? json_decode($raw, true) : null;
            if ($raw !== null && (!is_array($stored) || !is_int($stored['window'] ?? null) || !is_array($stored['counts'] ?? null))) {
                error_log('ApiRequestContext: resetting corrupt rate-limit shard ' . basename($file));
                $stored = null;
            }
            $counts = (is_array($stored) && ($stored['window'] ?? null) === $window) ? $stored['counts'] : [];
            if (!isset($counts[$key]) && count($counts) >= 512) {
                $count = $limitPerMin + 1;
            } else {
                $count = ($counts[$key] ?? 0) + 1;
                // Saturated counters do not need another disk write.
                if ($count <= $limitPerMin) {
                    $counts[$key] = $count;
                    $encoded = json_encode(['window' => $window, 'counts' => $counts], JSON_THROW_ON_ERROR);
                    $temp = $base . '.next';
                    if (@file_put_contents($temp, $encoded) !== strlen($encoded) || !@rename($temp, $file)) {
                        throw new RuntimeException('Request limiter state could not be saved');
                    }
                }
            }
        } catch (Throwable $e) {
            ApiResponse::error('RATE_LIMIT_UNAVAILABLE', 'The request limiter is temporarily unavailable.', 503);
        } finally {
            fclose($lock);
        }

        if ($sendHeaders || $count > $limitPerMin) {
            header('X-RateLimit-Limit: ' . $limitPerMin);
            header('X-RateLimit-Remaining: ' . max(0, $limitPerMin - $count));
            header('X-RateLimit-Reset: ' . $resetAt);
        }
        if ($count > $limitPerMin) {
            $retryAfter = max(1, $resetAt - time());
            header('Retry-After: ' . $retryAfter);
            ApiResponse::error(
                'RATE_LIMIT_EXCEEDED',
                "Rate limit of {$limitPerMin} requests per minute exceeded. Retry in {$retryAfter}s.",
                429
            );
        }
    }
}
