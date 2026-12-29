<?php

declare(strict_types=1);

require_once __DIR__ . '/ProxyTrust.php';

/**
 * L0 Outbound URL & SSRF Guard.
 *
 * Pure network/URL/DNS validation primitive with zero dependencies on higher
 * portal layers (DB, auth, repositories, services, or controllers). Validates
 * outbound HTTP/HTTPS targets, blocks link-local/IMDS/loopback/non-canonical IP
 * forms and unsafe IPv6 transition ranges, and formats CURLOPT_RESOLVE pins.
 */
final class OutboundUrlGuard
{
    /**
     * Optional DNS resolver hook for offline unit tests: `fn(string $host): list<string>`.
     *
     * @var (callable(string): list<string>)|null
     */
    public static $resolver = null;

    /**
     * True when $ip is loopback, RFC1918, CGNAT (excluding Alibaba IMDS 100.100.100.200),
     * or IPv6 ULA fc00::/7 (excluding AWS EC2 IPv6 IMDS fd00:ec2::/32).
     */
    public static function isPrivateOrLoopbackIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            if ($packed === "\x64\x64\x64\xc8") {
                return false;
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            return $b0 === 127
                || $b0 === 10
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 168)
                || ($b0 === 100 && ($b1 & 0xC0) === 64);
        }
        if ($packed === str_repeat("\x00", 15) . "\x01") {
            return true;
        }
        if (substr($packed, 0, 4) === "\xfd\x00\x0e\xc2") {
            return false;
        }
        return (ord($packed[0]) & 0xFE) === 0xFC;
    }

    /**
     * True when $ip is strictly RFC1918 (10/8, 172.16/12, 192.168/16) or RFC4193 ULA
     * (fc00::/7 excluding AWS IMDS fd00:ec2::/32), excluding loopback and CGNAT.
     */
    public static function isPrivateLanOnlyIp(string $ip): bool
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
            return $b0 === 10
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 168);
        }
        if (substr($packed, 0, 4) === "\xfd\x00\x0e\xc2") {
            return false;
        }
        return (ord($packed[0]) & 0xFE) === 0xFC;
    }

    /**
     * True when $ip must be blocked under the requested private/loopback policy.
     */
    public static function isBlockedIp(string $ip, bool $allowPrivate = false, ?bool $allowLoopback = null): bool
    {
        $allowLoopback ??= $allowPrivate;
        if ($ip === '') {
            return true;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        // Unwrap IPv4-mapped IPv6 (::ffff:0:0/96)
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $packed = substr($packed, 12);
        }
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            $flags |= FILTER_FLAG_GLOBAL_RANGE;
        }
        if (strlen($packed) === 4) {
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            $b2 = ord($packed[2]);
            // Always block unspecified (0/8), link-local/IMDS (169.254/16), Alibaba IMDS (100.100.100.200), multicast/reserved (224/4+)
            if ($b0 === 0 || ($b0 === 169 && $b1 === 254) || $packed === "\x64\x64\x64\xc8" || $b0 >= 224) {
                return true;
            }
            if ($b0 === 127) {
                return !$allowLoopback;
            }
            $isPriv = $b0 === 10
                || ($b0 === 172 && $b1 >= 16 && $b1 <= 31)
                || ($b0 === 192 && $b1 === 168)
                || ($b0 === 100 && ($b1 & 0xC0) === 64);
            if ($isPriv) {
                return !$allowPrivate;
            }
            if (($b0 === 192 && $b1 === 0 && ($b2 === 0 || $b2 === 2))
                || ($b0 === 198 && ($b1 === 18 || $b1 === 19))
                || ($b0 === 198 && $b1 === 51 && $b2 === 100)
                || ($b0 === 203 && $b1 === 0 && $b2 === 113)) {
                return !$allowPrivate;
            }
            if ($allowPrivate) {
                return false;
            }
            $norm = @inet_ntop($packed);
            return $norm === false || filter_var($norm, FILTER_VALIDATE_IP, $flags) === false;
        }

        // IPv6 loopback (::1)
        if ($packed === str_repeat("\x00", 15) . "\x01") {
            return !$allowLoopback;
        }
        // Always-blocked IPv6 ranges: ::/96, ::ffff:0:0:0/96, fd00:ec2::/32 (AWS IMDS),
        // fe80::/10, fec0::/10, ff00::/8, 100::/64, 2001:db8::/32, 2001::/32 (Teredo),
        // 2002::/16 (6to4), 64:ff9b::/96 & 64:ff9b:1::/48 (NAT64).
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
        $norm = @inet_ntop($packed);
        return $norm === false || filter_var($norm, FILTER_VALIDATE_IP, $flags) === false;
    }

    /**
     * True when a normalized lowercase hostname (brackets/trailing dot stripped) is blocked.
     */
    public static function isBlockedHost(string $host, bool $allowPrivate = false, ?bool $allowLoopback = null): bool
    {
        $allowLoopback ??= $allowPrivate;
        if ($host === ''
            || ProxyTrust::isNonCanonicalIpv4($host)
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

    /**
     * Resolves A + AAAA records for $host, using an optional test resolver hook.
     *
     * @param (callable(string): list<string>)|null $resolver
     * @return list<string>
     */
    public static function resolveDnsIps(string $host, ?callable $resolver = null): array
    {
        $activeResolver = $resolver ?? self::$resolver;
        $ips = [];
        if ($activeResolver !== null) {
            foreach ($activeResolver($host) as $ip) {
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
            return array_values(array_unique($ips));
        }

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
        return array_values(array_unique($ips));
    }

    /**
     * Formats CURLOPT_RESOLVE entries pinning $pinHost:$port to all resolved IPs.
     *
     * @param list<string> $ips
     * @return list<string>
     */
    public static function formatCurlResolve(string $pinHost, int $port, array $ips): array
    {
        $unique = array_values(array_unique(array_filter($ips, static fn(string $ip): bool => $ip !== '')));
        if ($unique === []) {
            return [];
        }
        $formatted = array_map(
            static fn(string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            $unique
        );
        return [strtolower($pinHost) . ':' . $port . ':' . implode(',', $formatted)];
    }

    /**
     * Validates an outbound HTTP/HTTPS endpoint URL and returns CURLOPT_RESOLVE entries,
     * or null when the URL is malformed or violates the requested SSRF policy.
     *
     * Supported $options:
     * - schemes: list<string> (default ['https'])
     * - allow_private: bool (default false)
     * - allow_loopback: bool (default false)
     * - http_private_only: bool (default true; requires private/loopback IP for plaintext http://)
     * - http_lan_only: bool (default false; restricts plaintext http:// to RFC1918/ULA excluding CGNAT)
     * - resolve_dns: bool (default true; when false, skips DNS lookup completely)
     * - require_dns: bool (default true; when false and DNS returns empty, accepts https URLs with [])
     * - allowed_ports: list<int>|null (default null => 1..65535)
     * - require_fqdn: bool (default false; requires multi-label TLD hostname for non-IP hosts)
     * - max_length: int (default 0 => unlimited)
     * - resolver: (callable(string): list<string>)|null
     *
     * @param array<string, mixed> $options
     * @return list<string>|null
     */
    public static function validateEndpoint(string $url, array $options = []): ?array
    {
        $maxLength = (int) ($options['max_length'] ?? 0);
        if (
            $url === ''
            || ($maxLength > 0 && strlen($url) > $maxLength)
            || str_contains($url, "\0")
            || str_contains($url, "\r")
            || str_contains($url, "\n")
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/?#]+:0(?:$|[/?#])~i', $url) === 1
            || parse_url($url, PHP_URL_PORT) === false) {
            return null;
        }

        $parts = @parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $schemes = $options['schemes'] ?? ['https'];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!is_array($schemes) || !in_array($scheme, $schemes, true)) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1) {
            return null;
        }
        $allowedPorts = $options['allowed_ports'] ?? null;
        if (is_array($allowedPorts) && !in_array($port, $allowedPorts, true)) {
            return null;
        }

        $rawHost = (string) ($parts['host'] ?? '');
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $rawHost = substr($rawHost, 1, -1);
        }
        $host = strtolower(rtrim($rawHost, '.'));
        if ($host === '') {
            return null;
        }

        $allowPrivate = !empty($options['allow_private']);
        $allowLoopback = array_key_exists('allow_loopback', $options)
            ? (bool) $options['allow_loopback']
            : false;
        $httpPrivateOnly = array_key_exists('http_private_only', $options)
            ? (bool) $options['http_private_only']
            : true;
        $httpLanOnly = !empty($options['http_lan_only']);

        if ($scheme === 'http' && $httpPrivateOnly && !$allowPrivate && !$allowLoopback) {
            return null;
        }

        if (self::isBlockedHost($host, $allowPrivate, $allowLoopback)) {
            return null;
        }

        $checkHttpIpAllowed = static function (string $ip) use ($scheme, $httpPrivateOnly, $httpLanOnly): bool {
            if ($scheme !== 'http') {
                return true;
            }
            if ($httpLanOnly) {
                return self::isPrivateLanOnlyIp($ip);
            }
            if ($httpPrivateOnly) {
                return self::isPrivateOrLoopbackIp($ip);
            }
            return true;
        };

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host, $allowPrivate, $allowLoopback)) {
                return null;
            }
            if (!$checkHttpIpAllowed($host)) {
                return null;
            }
            return [];
        }

        if (!empty($options['require_fqdn'])
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-\.]+\.[a-zA-Z]{2,}$/', $host) !== 1) {
            return null;
        }

        $resolveDns = array_key_exists('resolve_dns', $options) ? (bool) $options['resolve_dns'] : true;
        if (!$resolveDns) {
            if ($scheme === 'http' && ($httpLanOnly || $httpPrivateOnly)) {
                return null;
            }
            return [];
        }

        $requireDns = array_key_exists('require_dns', $options) ? (bool) $options['require_dns'] : true;
        /** @var (callable(string): list<string>)|null $resolver */
        $resolver = is_callable($options['resolver'] ?? null) ? $options['resolver'] : null;
        $ips = self::resolveDnsIps($host, $resolver);
        if ($ips === []) {
            if (!$requireDns && $scheme === 'https') {
                return [];
            }
            return null;
        }

        foreach ($ips as $ip) {
            if (self::isBlockedIp($ip, $allowPrivate, $allowLoopback)) {
                return null;
            }
            if (!$checkHttpIpAllowed($ip)) {
                return null;
            }
        }

        return self::formatCurlResolve(strtolower($rawHost), $port, $ips);
    }
}
