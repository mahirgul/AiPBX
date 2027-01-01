<?php

declare(strict_types=1);

require_once __DIR__ . '/ui/LayoutThemeService.php';

/**
 * Synchronizes user profile photos from corporate SSO claims/attributes (OIDC & SAML).
 *
 * Security invariants:
 * - Server-side fetch only (never hotlinks external URLs in browser markup).
 * - Blocks loopback, link-local/IMDS, multicast/reserved, credentials-in-URL,
 *   and non-HTTP(S) schemes on every hop (including redirects).
 * - Blocks RFC1918/ULA private LAN targets unless the host:port matches the
 *   administrator-configured IdP origin (trustedOrigin).
 * - Pins resolved DNS records via CURLOPT_RESOLVE to defeat DNS rebinding.
 * - Hard-caps streamed downloads at LayoutThemeService::AVATAR_MAX_BYTES (2 MB).
 * - Re-encodes every image through LayoutThemeService::saveUserAvatarBytes() (GD)
 *   to strip EXIF metadata and reject SVG/HTML/polyglot payloads.
 * - Best-effort only: failures never interrupt or delay the user's login flow.
 */
class SsoAvatarSyncService
{
    public const MODE_MISSING_ONLY = 'missing_only';
    public const MODE_ALWAYS = 'always';

    private const MAX_REDIRECTS = 3;
    private const CONNECT_TIMEOUT_SEC = 2;
    private const REQUEST_TIMEOUT_SEC = 4;

    /**
     * Optional test seam replacing the outbound HTTP fetch.
     * Signature: fn(string $url, ?string $trustedOrigin): ?string
     */
    public static ?\Closure $httpFetcherForTests = null;

    /**
     * Extracts a single trimmed string value from a claims/attributes map.
     * Supports flat keys (including URI keys) and dot-delimited nested paths.
     *
     * @param array<string, mixed> $claims
     */
    public static function extractClaimValue(array $claims, string $claimPath): ?string
    {
        $path = trim($claimPath);
        if ($path === '') {
            return null;
        }

        $value = null;
        if (array_key_exists($path, $claims)) {
            $value = $claims[$path];
        } elseif (str_contains($path, '.')) {
            $cur = $claims;
            $found = true;
            foreach (explode('.', $path) as $seg) {
                if (is_array($cur) && array_key_exists($seg, $cur)) {
                    $cur = $cur[$seg];
                } else {
                    $found = false;
                    break;
                }
            }
            if ($found) {
                $value = $cur;
            }
        }

        if (is_array($value)) {
            $first = reset($value);
            $value = $first !== false ? $first : null;
        }
        if (!is_scalar($value)) {
            return null;
        }
        $str = trim((string) $value);
        return $str !== '' ? $str : null;
    }

    /**
     * Extracts canonical "host:port" from an administrator-configured IdP URL,
     * used only to allow self-hosted private-LAN IdPs to serve avatars from their own origin.
     */
    public static function extractOriginHostPort(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $parts = @parse_url(trim($url));
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $rawHost = (string) ($parts['host'] ?? '');
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $rawHost = substr($rawHost, 1, -1);
        }
        $host = rtrim(strtolower($rawHost), '.');
        if ($host === '') {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1) {
            return null;
        }
        return (str_contains($host, ':') ? "[{$host}]" : $host) . ':' . $port;
    }

    /**
     * Checks whether an IP address is safe to connect to for fetching an avatar.
     * Loopback, link-local/IMDS, unspecified, multicast and reserved ranges are
     * always denied. Private LAN ranges (RFC1918/CGNAT/ULA) are denied unless
     * $allowPrivateLan is true (reserved exclusively for the configured IdP host).
     */
    public static function isAllowedAvatarIp(string $ip, bool $allowPrivateLan = false): bool
    {
        require_once dirname(__DIR__) . '/core/OutboundUrlGuard.php';
        return !OutboundUrlGuard::isBlockedIp($ip, $allowPrivateLan, false);
    }

    /**
     * Validates an avatar URL against SSRF rules and resolves/pins safe DNS records
     * into CURLOPT_RESOLVE format.
     *
     * @return list<string>|null null when invalid or disallowed; list of CURLOPT_RESOLVE entries otherwise
     */
    public static function validateAvatarUrl(string $url, bool $resolveDns = true, ?string $trustedOrigin = null): ?array
    {
        require_once dirname(__DIR__) . '/core/OutboundUrlGuard.php';
        $url = trim($url);
        if (
            $url === ''
            || strlen($url) > 2048
            || str_contains($url, "\0")
            || str_contains($url, "\r")
            || str_contains($url, "\n")
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $rawHost = (string) ($parts['host'] ?? '');
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $rawHost = substr($rawHost, 1, -1);
        }
        $host = rtrim(strtolower($rawHost), '.');
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $thisOrigin = (str_contains($host, ':') ? "[{$host}]" : $host) . ':' . $port;
        $trusted = self::extractOriginHostPort($trustedOrigin) ?? $trustedOrigin;
        $allowPrivateLan = is_string($trusted) && $trusted !== '' && strcasecmp($thisOrigin, $trusted) === 0;

        return OutboundUrlGuard::validateEndpoint($url, [
            'schemes' => ['http', 'https'],
            'allow_private' => $allowPrivateLan,
            'allow_loopback' => false,
            'http_private_only' => false,
            'resolve_dns' => $resolveDns,
            'max_length' => 2048,
        ]);
    }

    /**
     * Resolves a relative HTTP Location header against a base URL.
     */
    private static function resolveRedirectUrl(string $baseUrl, string $location): ?string
    {
        $loc = trim($location);
        if ($loc === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $loc)) {
            return $loc;
        }
        $base = @parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }
        $scheme = strtolower((string) $base['scheme']);
        if (str_starts_with($loc, '//')) {
            return $scheme . ':' . $loc;
        }
        $portPart = isset($base['port']) ? ':' . (int) $base['port'] : '';
        $origin = $scheme . '://' . $base['host'] . $portPart;
        if (str_starts_with($loc, '/')) {
            return $origin . $loc;
        }
        $basePath = (string) ($base['path'] ?? '/');
        $dir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
        return $origin . $dir . $loc;
    }

    /**
     * Downloads raw image bytes from an avatar URL with DNS pinning, SSRF guards,
     * manual redirect re-validation, and a strict 2 MB download cap.
     */
    public static function fetchImageBytes(string $url, ?string $trustedOrigin = null): ?string
    {
        if (self::$httpFetcherForTests !== null) {
            if (self::validateAvatarUrl($url, false, $trustedOrigin) === null) {
                return null;
            }
            $res = (self::$httpFetcherForTests)($url, $trustedOrigin);
            return is_string($res) && $res !== '' ? $res : null;
        }

        if (!function_exists('curl_init')) {
            return null;
        }

        $currentUrl = trim($url);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $resolve = self::validateAvatarUrl($currentUrl, true, $trustedOrigin);
            if ($resolve === null) {
                return null;
            }

            $buffer = '';
            $overflow = false;
            $redirectLocation = null;

            $ch = curl_init($currentUrl);
            if ($ch === false) {
                return null;
            }

            $opts = [
                CURLOPT_RETURNTRANSFER  => false,
                CURLOPT_FOLLOWLOCATION  => false,
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT  => self::CONNECT_TIMEOUT_SEC,
                CURLOPT_TIMEOUT         => self::REQUEST_TIMEOUT_SEC,
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_SSL_VERIFYHOST  => 2,
                CURLOPT_HTTPHEADER      => [
                    'Accept: image/png, image/jpeg, image/webp, image/gif;q=0.8, */*;q=0.1',
                    'User-Agent: AiPBX-SSO-Avatar/1.0',
                ],
                CURLOPT_HEADERFUNCTION  => static function ($ch, string $header) use (&$redirectLocation): int {
                    if (stripos($header, 'Location:') === 0) {
                        $redirectLocation = trim(substr($header, 9));
                    }
                    return strlen($header);
                },
                CURLOPT_WRITEFUNCTION   => static function ($ch, string $chunk) use (&$buffer, &$overflow): int {
                    $len = strlen($chunk);
                    if (strlen($buffer) + $len > LayoutThemeService::AVATAR_MAX_BYTES) {
                        $overflow = true;
                        return 0; // Abort transfer immediately
                    }
                    $buffer .= $chunk;
                    return $len;
                },
            ];
            if ($resolve !== []) {
                $opts[CURLOPT_RESOLVE] = $resolve;
            }
            curl_setopt_array($ch, $opts);

            $ok = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($overflow) {
                return null;
            }

            if ($ok !== false && in_array($httpCode, [301, 302, 303, 307, 308], true) && is_string($redirectLocation)) {
                $nextUrl = self::resolveRedirectUrl($currentUrl, $redirectLocation);
                if ($nextUrl === null) {
                    return null;
                }
                $currentUrl = $nextUrl;
                continue;
            }

            if ($ok === false || $httpCode !== 200 || $buffer === '') {
                return null;
            }
            return $buffer;
        }

        return null;
    }

    /**
     * Decodes inline base64 image data (data:image/...;base64,... or raw base64
     * such as SAML/LDAP thumbnailPhoto / jpegPhoto attributes).
     */
    public static function decodeInlineAvatar(string $value): ?string
    {
        $raw = trim($value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('#^data:image/(?:png|jpeg|jpg|gif|webp);base64,(.+)$#is', $raw, $m)) {
            $b64 = preg_replace('/\s+/', '', $m[1]);
        } else {
            // Raw base64 payload (e.g. AD/LDAP thumbnailPhoto / jpegPhoto)
            $b64 = preg_replace('/\s+/', '', $raw);
        }

        if (!is_string($b64) || $b64 === '') {
            return null;
        }
        // Reject oversized base64 before decoding (4/3 expansion + slack)
        $maxB64 = (int) ceil(LayoutThemeService::AVATAR_MAX_BYTES * 4 / 3) + 16;
        if (strlen($b64) > $maxB64) {
            return null;
        }
        if (!preg_match('/^[A-Za-z0-9+\/]+=*$/', $b64)) {
            return null;
        }

        $bytes = base64_decode($b64, true);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > LayoutThemeService::AVATAR_MAX_BYTES) {
            return null;
        }
        return $bytes;
    }

    /**
     * Synchronizes a user's avatar from a claim/attribute value (URL or inline base64).
     *
     * @param int         $userId        Target sys_users.id
     * @param string      $sourceValue   URL (http/https) or base64 image string
     * @param string      $mode          'missing_only' (default) or 'always'
     * @param string|null $trustedOrigin Optional IdP origin URL (allows self-hosted LAN IdP avatars)
     */
    public static function syncUserAvatar(
        int $userId,
        string $sourceValue,
        string $mode = self::MODE_MISSING_ONLY,
        ?string $trustedOrigin = null
    ): bool {
        try {
            $source = trim($sourceValue);
            if ($userId <= 0 || $source === '') {
                return false;
            }

            $normalizedMode = ($mode === self::MODE_ALWAYS) ? self::MODE_ALWAYS : self::MODE_MISSING_ONLY;
            if ($normalizedMode === self::MODE_MISSING_ONLY && is_file(LayoutThemeService::userAvatarFile($userId))) {
                return false;
            }

            if (preg_match('#^https?://#i', $source)) {
                $bytes = self::fetchImageBytes($source, $trustedOrigin);
            } else {
                $bytes = self::decodeInlineAvatar($source);
            }

            if ($bytes === null || $bytes === '') {
                return false;
            }

            $res = LayoutThemeService::saveUserAvatarBytes($userId, $bytes);
            return !empty($res['success']);
        } catch (\Throwable $e) {
            error_log('[SsoAvatarSync] Failed to sync avatar for user ' . $userId . ': ' . $e->getMessage());
            return false;
        }
    }
}
