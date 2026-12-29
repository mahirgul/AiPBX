<?php

declare(strict_types=1);

/**
 * L0 kernel primitive for reverse-proxy IP trust, CIDR matching, X-Forwarded-For
 * right-to-left fail-closed resolution, and HTTPS scheme detection.
 *
 * Intentionally has ZERO dependency on domain services, helpers.php, auth.php,
 * or ReverseProxyService so config.php can resolve client IPs and HTTPS status
 * without circular or upward coupling.
 */
final class ProxyTrust
{
    public const DEFAULT_TRUSTED_PROXIES = '127.0.0.1, ::1';

    /**
     * An IPv4 address written in a non-canonical form PHP's validators do not treat as IP
     * (0x7f000001, 0x7f.1, 0177.0.0.1, 2130706433, 127.1) while C resolvers (inet_aton) still
     * dial it: L0 network primitive shared across AI, DB, LDAP, and SFTP guards without
     * introducing cross-domain L3 coupling.
     */
    public static function isNonCanonicalIpv4(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || str_contains($host, ':')) {
            return false;
        }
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

    /**
     * Unwraps IPv4-mapped IPv6 addresses (::ffff:a.b.c.d / ::ffff:xxxx:xxxx) to
     * canonical IPv4 strings so dual-stack listeners match IPv4 allowlists and
     * trusted-proxy rules consistently.
     */
    public static function normalizeIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $v4 = @inet_ntop(substr($packed, 12, 4));
            if ($v4 !== false) {
                return $v4;
            }
        }
        $canon = @inet_ntop($packed);
        return $canon !== false ? $canon : $ip;
    }

    /**
     * Strips well-formed client port suffixes from an X-Forwarded-For / X-Real-IP
     * hop (`1.2.3.4:12345` or `[2001:db8::1]:12345`) without mangling bare IPv6.
     */
    public static function stripPort(string $hop): string
    {
        $hop = trim($hop);
        if ($hop === '') {
            return '';
        }
        // Bracketed IPv6 with optional :port -> [2001:db8::1]:443
        if (preg_match('/^\[([0-9a-fA-F:]+)\](?::[0-9]{1,5})?$/D', $hop, $m) === 1) {
            return $m[1];
        }
        // IPv4 with :port -> 203.0.113.5:54321
        if (preg_match('/^([0-9]{1,3}(?:\.[0-9]{1,3}){3}):[0-9]{1,5}$/D', $hop, $m) === 1) {
            return $m[1];
        }
        return $hop;
    }

    /**
     * Reads minimal proxy trust settings directly from PDO without loading
     * ReverseProxyService or domain services.
     *
     * @return array{enabled: bool, trusted_proxies: string}
     */
    public static function readSettings(PDO $db): array
    {
        try {
            $stmt = $db->prepare(
                "SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ('proxy_enabled', 'proxy_trusted_proxies')"
            );
            $stmt->execute();
            /** @var array<string, string> $pairs */
            $pairs = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
            return [
                'enabled' => ($pairs['proxy_enabled'] ?? '0') === '1',
                'trusted_proxies' => $pairs['proxy_trusted_proxies'] ?? self::DEFAULT_TRUSTED_PROXIES,
            ];
        } catch (\Throwable $e) {
            return [
                'enabled' => false,
                'trusted_proxies' => self::DEFAULT_TRUSTED_PROXIES,
            ];
        }
    }

    /**
     * Resolves the real client IP address.
     *
     * Fail-closed right-to-left traversal of X-Forwarded-For:
     * - Untrusted REMOTE_ADDR connections NEVER have forwarded headers honored.
     * - If X-Forwarded-For is present, hops are scanned right-to-left. Any
     *   malformed hop terminates traversal immediately so an attacker cannot
     *   inject garbage to force skipping past an untrusted edge hop.
     * - X-Real-IP is consulted ONLY when X-Forwarded-For is absent/empty.
     *
     * @param array<string, mixed> $server
     */
    public static function resolveClientIp(
        string $remoteAddr,
        array $server,
        bool $enabled,
        string $trustedProxies
    ): string {
        $remote = self::normalizeIp(trim($remoteAddr));
        if ($remote === '') {
            $remote = '127.0.0.1';
        }

        if (!$enabled || !self::isIpTrusted($remote, $trustedProxies)) {
            return $remote;
        }

        $forwardedFor = trim((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwardedFor !== '') {
            $hops = array_map('trim', explode(',', $forwardedFor));
            $lastValidTrusted = null;
            for ($i = count($hops) - 1; $i >= 0; $i--) {
                $candidateRaw = self::stripPort($hops[$i]);
                if ($candidateRaw === '' || filter_var($candidateRaw, FILTER_VALIDATE_IP) === false) {
                    // Fail closed: stop immediately on malformed hop; never skip leftward.
                    break;
                }
                $candidate = self::normalizeIp($candidateRaw);
                if (!self::isIpTrusted($candidate, $trustedProxies)) {
                    return $candidate;
                }
                $lastValidTrusted = $candidate;
            }
            // Do NOT fall back to X-Real-IP when X-Forwarded-For was present.
            return $lastValidTrusted ?? $remote;
        }

        $realIpRaw = self::stripPort(trim((string) ($server['HTTP_X_REAL_IP'] ?? '')));
        if ($realIpRaw !== '' && filter_var($realIpRaw, FILTER_VALIDATE_IP) !== false) {
            return self::normalizeIp($realIpRaw);
        }

        return $remote;
    }

    /**
     * Determines whether the current request is over HTTPS, either directly
     * or via a trusted reverse proxy sending X-Forwarded-Proto: https.
     *
     * @param array<string, mixed> $server
     */
    public static function isHttps(array $server, bool $enabled, string $trustedProxies): bool
    {
        $direct = isset($server['HTTPS'])
            ? in_array(strtolower((string) $server['HTTPS']), ['on', '1'], true)
            : (int) ($server['SERVER_PORT'] ?? 0) === 443;
        $remote = self::normalizeIp(trim((string) ($server['REMOTE_ADDR'] ?? '')));
        if ($remote === '' || !isset($server['HTTP_X_FORWARDED_PROTO'])) {
            return $direct;
        }

        if (!$enabled || !self::isIpTrusted($remote, $trustedProxies)) {
            return $direct;
        }

        $protocols = explode(',', (string) $server['HTTP_X_FORWARDED_PROTO']);
        return strtolower(trim((string) end($protocols))) === 'https';
    }

    /**
     * Checks if an IP is in the trusted proxies list (exact IP or CIDR, IPv4/IPv6).
     */
    public static function isIpTrusted(string $ip, string $trustedList): bool
    {
        $ip = self::normalizeIp($ip);
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        $tokens = preg_split('/[\s,]+/', trim($trustedList), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (str_contains($token, '/')) {
                if (self::ipInCidr($ip, $token)) {
                    return true;
                }
            } else {
                $tokenNorm = self::normalizeIp($token);
                if (@inet_pton($tokenNorm) === $packed) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks if an IP is within a CIDR subnet (IPv4 or IPv6, with IPv4-mapped IPv6 normalization).
     */
    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $ip = self::normalizeIp($ip);
        if (!str_contains($cidr, '/')) {
            $packed = @inet_pton($ip);
            $cidrNorm = self::normalizeIp($cidr);
            return $packed !== false && $packed === @inet_pton($cidrNorm);
        }

        [$subnet, $mask] = explode('/', $cidr, 2);
        if (!preg_match('/^[0-9]{1,3}$/D', $mask)) {
            return false;
        }
        $mask = (int) $mask;
        $subnet = trim($subnet);

        // Normalize ::ffff:a.b.c.d/96..128 CIDRs cleanly to IPv4 when applicable.
        if (str_contains($subnet, ':')) {
            $subPackedRaw = @inet_pton($subnet);
            if ($subPackedRaw !== false && strlen($subPackedRaw) === 16
                && substr($subPackedRaw, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
                && $mask >= 96 && $mask <= 128) {
                $v4 = @inet_ntop(substr($subPackedRaw, 12, 4));
                if ($v4 !== false) {
                    $subnet = $v4;
                    $mask -= 96;
                }
            }
        }

        $isIpV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isSubnetV6 = filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

        if ($isIpV6 !== $isSubnetV6) {
            return false;
        }

        if (!$isIpV6) {
            if ($mask < 0 || $mask > 32) {
                return false;
            }
            $ipLong = ip2long($ip);
            $subnetLong = ip2long($subnet);
            if ($ipLong === false || $subnetLong === false) {
                return false;
            }
            if ($mask === 0) {
                return true;
            }
            $netmask = ~((1 << (32 - $mask)) - 1);
            return ($ipLong & $netmask) === ($subnetLong & $netmask);
        }

        if ($mask < 0 || $mask > 128) {
            return false;
        }
        $ipPacked = @inet_pton($ip);
        $subnetPacked = @inet_pton($subnet);
        if ($ipPacked === false || $subnetPacked === false) {
            return false;
        }

        $bytes = intdiv($mask, 8);
        $remainder = $mask % 8;

        if (strncmp($ipPacked, $subnetPacked, $bytes) !== 0) {
            return false;
        }

        if ($remainder > 0 && isset($ipPacked[$bytes], $subnetPacked[$bytes])) {
            $byteMask = (0xFF << (8 - $remainder)) & 0xFF;
            return (ord($ipPacked[$bytes]) & $byteMask) === (ord($subnetPacked[$bytes]) & $byteMask);
        }

        return true;
    }
}
