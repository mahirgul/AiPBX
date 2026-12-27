<?php
/**
 * Which addresses an AI provider may be asked at: the check that keeps a server-side request away from the
 * machine's own services (metadata, link-local, loopback and local-network addresses unless the provider is a server
 * of the administrator's own).
 *
 * The lowest layer of the account code: it needs only the exception and the translation function.
 */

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
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // Loopback, RFC1918, CGNAT (Tailscale/VPN — excluding Alibaba IMDS 100.100.100.200)
            if ($packed === "\x64\x64\x64\xc8") {
                return false;
            }
            return $b0 === 127
                || $b0 === 10
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 168)
                || ($b0 === 100 && ($b1 & 0xC0) === 64);
        }
        // IPv6 loopback ::1 or ULA fc00::/7 (excluding AWS IPv6 IMDS fd00:ec2::/32)
        if ($packed === str_repeat("\x00", 15) . "\x01") {
            return true;
        }
        if (substr($packed, 0, 4) === "\xfd\x00\x0e\xc2") {
            return false;
        }
        return (ord($packed[0]) & 0xFE) === 0xFC;
    }

    private static function isBlockedIp(string $ip, bool $allowPrivate, ?bool $allowLoopback = null): bool
    {
        $allowLoopback ??= $allowPrivate;
        if ($ip === '') {
            return true;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        // IPv4-mapped IPv6 (::ffff:0:0/96): inspect embedded IPv4
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            $b2 = ord($packed[2]);
            // Always block: unspecified (0.0.0.0/8), link-local/IMDS (169.254.0.0/16),
            // Alibaba IMDS (100.100.100.200), multicast (224.0.0.0/4), reserved/broadcast (240.0.0.0/4)
            if ($b0 === 0 || ($b0 === 169 && $b1 === 254) || $packed === "\x64\x64\x64\xc8" || $b0 >= 224) {
                return true;
            }
            // Loopback (127.0.0.0/8)
            if ($b0 === 127) {
                return !$allowLoopback;
            }
            // RFC1918 & CGNAT (100.64.0.0/10)
            $isPriv = $b0 === 10
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 168)
                || ($b0 === 100 && ($b1 & 0xC0) === 64);
            if ($isPriv) {
                return !$allowPrivate;
            }
            // Special-use / documentation / benchmarking (always blocked for public targets)
            if (($b0 === 192 && $b1 === 0 && ($b2 === 0 || $b2 === 2))
                || ($b0 === 198 && ($b1 === 18 || $b1 === 19))
                || ($b0 === 198 && $b1 === 51 && $b2 === 100)
                || ($b0 === 203 && $b1 === 0 && $b2 === 113)) {
                return !$allowPrivate;
            }
            if ($allowPrivate) {
                return false;
            }
            $norm = inet_ntop($packed);
            return $norm === false || filter_var($norm, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        // IPv6 loopback (::1)
        if ($packed === str_repeat("\x00", 15) . "\x01") {
            return !$allowLoopback;
        }
        // Always-blocked IPv6 ranges:
        // - unspecified (::) and deprecated IPv4-compatible (::/96)
        // - IPv4-translated (::ffff:0:0:0/96)
        // - AWS EC2 IPv6 IMDS (fd00:ec2::/32)
        // - link-local (fe80::/10), deprecated site-local (fec0::/10), multicast (ff00::/8)
        // - discard-only (100::/64), documentation (2001:db8::/32)
        // - Teredo (2001::/32), 6to4 (2002::/16), NAT64 (64:ff9b::/96, 64:ff9b:1::/48)
        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);
        if (substr($packed, 0, 12) === str_repeat("\x00", 12)
            || substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00"
            || substr($packed, 0, 4) === "\xfd\x00\x0e\xc2"
            || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80)
            || ($b0 === 0xFE && ($b1 & 0xC0) === 0xC0)
            || $b0 === 0xFF
            || substr($packed, 0, 8) === "\x01\x00\x00\x00\x00\x00\x00\x00"
            || substr($packed, 0, 4) === "\x20\x01\x0d\xb8"
            || substr($packed, 0, 4) === "\x20\x01\x00\x00"
            || substr($packed, 0, 2) === "\x20\x02"
            || substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
            || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
            return true;
        }
        // ULA (fc00::/7)
        if (($b0 & 0xFE) === 0xFC) {
            return !$allowPrivate;
        }
        if ($allowPrivate) {
            return false;
        }
        $norm = inet_ntop($packed);
        return $norm === false || filter_var($norm, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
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
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || str_contains($host, ':')) {
            return false;
        }
        // Reject integer (2852039166), hex (0x7f000001), octal (0177.0.0.1), and short dotted (127.1) IPv4 forms.
        if (preg_match('/^(?:0x[0-9a-f]+|\d+)$/iD', $host)) {
            return true;
        }
        $parts = explode('.', $host);
        if (count($parts) >= 2 && count($parts) <= 4) {
            $allNum = true;
            foreach ($parts as $part) {
                if ($part === '' || !preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)$/iD', $part)) {
                    $allNum = false;
                    break;
                }
            }
            if ($allNum) {
                return true;
            }
        }
        return false;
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
        $allowLoopback ??= $allowPrivate;
        if ($host === ''
            || self::isNonCanonicalIpv4($host)
            || $host === 'metadata.google.internal'
            || str_ends_with($host, '.metadata.google.internal')
            || $host === 'metadata.goog'
            || str_ends_with($host, '.metadata.goog')
            || $host === 'instance-data'
            || $host === 'instance-data.ec2.internal') {
            return true;
        }
        if (!$allowLoopback && ($host === 'localhost' || $host === 'localhost.localdomain' || str_ends_with($host, '.localhost'))) {
            return true;
        }
        if (!$allowPrivate && (str_ends_with($host, '.local') || str_ends_with($host, '.internal'))) {
            return true;
        }
        return false;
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
        $ips = [];
        if (self::$resolver !== null) {
            foreach ((self::$resolver)($host) as $ip) {
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
        } else {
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
            if ($ips === []) {
                $v4s = @gethostbynamel($host);
                if (is_array($v4s)) {
                    $ips = $v4s;
                }
            }
        }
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
