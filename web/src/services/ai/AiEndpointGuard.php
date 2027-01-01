<?php
/**
 * Which addresses an AI provider may be asked at: the check that keeps a server-side request away from the
 * machine's own services (metadata, link-local, loopback and local-network addresses unless the provider is a server
 * of the administrator's own).
 *
 * The lowest layer of the account code: it needs only the exception and the translation function.
 */

require_once dirname(__DIR__, 2) . '/core/OutboundUrlGuard.php';
require_once dirname(__DIR__, 2) . '/helpers.php';
require_once __DIR__ . '/CloudAiException.php';

final class AiEndpointGuard
{
    /**
     * Optional DNS lookup hook for offline unit tests: `fn(string $host): list<string>`.
     * Null uses live PHP `dns_get_record()` / `gethostbynamel()`.
     *
     * @var (callable(string): list<string>)|null
     */
    public static $resolver = null;

    private static function isPrivateOrLoopbackIp(string $ip): bool
    {
        return OutboundUrlGuard::isPrivateOrLoopbackIp($ip);
    }

    private static function isBlockedIp(string $ip, bool $allowPrivate, ?bool $allowLoopback = null): bool
    {
        return OutboundUrlGuard::isBlockedIp($ip, $allowPrivate, $allowLoopback);
    }

    private static function extractNormalizedHost(string $url): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), "[] \t\r\n");
        return strtolower(rtrim($host, '.'));
    }

    /**
     * An IPv4 address written in a form PHP's resolvers do not see as one (0x7f000001, 0x7f.1,
     * 0177.0.0.1, 2130706433, 127.1) while the C library's inet_aton() still connects to it:
     * never a real host name, so a host check refuses it. Also used by the external database,
     * LDAP and SFTP checks.
     */
    public static function isNonCanonicalIpv4(string $host): bool
    {
        require_once dirname(__DIR__, 2) . '/core/ProxyTrust.php';
        return ProxyTrust::isNonCanonicalIpv4($host);
    }

    private static function isLocalHostname(string $host): bool
    {
        return $host === 'localhost'
            || $host === 'localhost.localdomain'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || (!str_contains($host, '.') && !str_contains($host, ':'));
    }

    private static function isBlockedHost(string $host, bool $allowPrivate, ?bool $allowLoopback = null): bool
    {
        return OutboundUrlGuard::isBlockedHost($host, $allowPrivate, $allowLoopback);
    }

    /** @return list<string> cURL resolve entries for the validated connection. */
    public static function validatedResolve(string $url, bool $allowPrivate, ?bool $allowLoopback = null): array
    {
        $allowLoopback ??= $allowPrivate;
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        $rawPort = parse_url($url, PHP_URL_PORT);
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/?#]+:0(?:$|[/?#])~i', $url) || $rawPort === false) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        if ($scheme === 'http' && !$allowPrivate && !$allowLoopback) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        $host = self::extractNormalizedHost($url);
        if (self::isBlockedHost($host, $allowPrivate, $allowLoopback)) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host, $allowPrivate, $allowLoopback)) {
                throw new CloudAiException(t('ai_cloud.err_base_url'));
            }
            if ($scheme === 'http' && !self::isPrivateOrLoopbackIp($host)) {
                throw new CloudAiException(t('ai_cloud.err_base_url'));
            }
            return [];
        }
        $ips = OutboundUrlGuard::resolveDnsIps($host, self::$resolver);
        if ($ips === []) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        $allPrivateOrLoopback = true;
        foreach ($ips as $ip) {
            if (self::isBlockedIp($ip, $allowPrivate, $allowLoopback)) {
                throw new CloudAiException(t('ai_cloud.err_base_url'));
            }
            if (!self::isPrivateOrLoopbackIp($ip)) {
                $allPrivateOrLoopback = false;
            }
        }
        if ($scheme === 'http' && !$allPrivateOrLoopback) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        $port = $rawPort ?? ($scheme === 'https' ? 443 : 80);
        $connectHost = (string) parse_url($url, PHP_URL_HOST);
        $addresses = array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, array_unique($ips));
        return [$connectHost . ':' . $port . ':' . implode(',', $addresses)];
    }

    /**
     * Address of an OpenAI-compatible chat API, or null: https (or http only for private/local hosts
     * when allowed), no credentials or fragments in it, at most 200 characters.
     */
    public static function validBaseUrl(string $url, bool $allowPrivate = true, ?bool $allowLoopback = null): ?string
    {
        $allowLoopback ??= $allowPrivate;
        $url = rtrim(trim($url), '/');
        if ($url === '' || strlen($url) > 200 || !preg_match('~^https?://[^\s/?#@]+(/[^\s?#]*)?$~D', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $rawPort = parse_url($url, PHP_URL_PORT);
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/?#]+:0(?:$|[/?#])~i', $url) || $rawPort === false) {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = self::extractNormalizedHost($url);
        if (self::isBlockedHost($host, $allowPrivate, $allowLoopback)) {
            return null;
        }
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIp && self::isBlockedIp($host, $allowPrivate, $allowLoopback)) {
            return null;
        }
        if ($scheme === 'http') {
            if (!$allowPrivate && !$allowLoopback) {
                return null;
            }
            if ($isIp ? !self::isPrivateOrLoopbackIp($host) : !self::isLocalHostname($host)) {
                return null;
            }
        }
        return $url;
    }

    /**
     * External HTTP(S) lookup/tool URL that may carry query parameters and `{placeholder}` tokens
     * in its path or query string (never in scheme or host). Enforces HTTPS for public hosts and
     * blocks loopback/private/IMDS/non-canonical IP hosts when `$allowPrivate` is false.
     */
    public static function validExternalUrl(string $url, bool $allowPrivate = false, int $maxLen = 500): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > $maxLen || preg_match('/[\s\x00-\x1F\x7F#|]/', $url)) {
            return null;
        }
        if (!preg_match('~^(https?)://([^/?#]+)(.*)$~iD', $url, $m)) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $authority = $m[2];
        $rest = $m[3];
        if (str_contains($authority, '@') || str_contains($authority, '{') || str_contains($authority, '}')) {
            return null;
        }
        $probeRest = preg_replace('/\{[A-Za-z0-9_]{1,40}\}/', 'placeholder', $rest);
        if (!is_string($probeRest) || str_contains($probeRest, '{') || str_contains($probeRest, '}')) {
            return null;
        }
        $probeUrl = $scheme . '://' . $authority . $probeRest;
        if (filter_var($probeUrl, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $rawPort = parse_url($probeUrl, PHP_URL_PORT);
        if (preg_match('~:0$~', $authority) || $rawPort === false) {
            return null;
        }
        $host = self::extractNormalizedHost($probeUrl);
        if (self::isBlockedHost($host, $allowPrivate, $allowPrivate)) {
            return null;
        }
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIp && self::isBlockedIp($host, $allowPrivate, $allowPrivate)) {
            return null;
        }
        if ($scheme === 'http') {
            if (!$allowPrivate) {
                return null;
            }
            if ($isIp ? !self::isPrivateOrLoopbackIp($host) : !self::isLocalHostname($host)) {
                return null;
            }
        }
        return $url;
    }

    /**
     * WebSocket address of a Realtime API, or null: wss (or ws only for private/local hosts when
     * allowed), no credentials, query string or fragments, at most 200 characters, and not a
     * blocked/private host or IP.
     */
    public static function validWsUrl(string $url, bool $allowPrivate = true, ?bool $allowLoopback = null): ?string
    {
        $allowLoopback ??= $allowPrivate;
        $url = trim($url);
        if ($url === '' || strlen($url) > 200 || !preg_match('~^wss?://[^\s/?#@]+(/[^\s?#]*)?$~D', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $rawPort = parse_url($url, PHP_URL_PORT);
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/?#]+:0(?:$|[/?#])~i', $url) || $rawPort === false) {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = self::extractNormalizedHost($url);
        if (self::isBlockedHost($host, $allowPrivate, $allowLoopback)) {
            return null;
        }
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIp && self::isBlockedIp($host, $allowPrivate, $allowLoopback)) {
            return null;
        }
        if ($scheme === 'ws') {
            if (!$allowPrivate && !$allowLoopback) {
                return null;
            }
            if ($isIp ? !self::isPrivateOrLoopbackIp($host) : !self::isLocalHostname($host)) {
                return null;
            }
        }
        return $url;
    }
}
