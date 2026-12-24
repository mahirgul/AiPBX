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

    private static function isBlockedIp(string $ip, bool $allowPrivate): bool
    {
        if ($ip === '') {
            return true;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // Unspecified (0.0.0.0/8), link-local/IMDS (169.254.0.0/16), Alibaba IMDS (100.100.100.200), multicast (224.0.0.0/4)
            if ($b0 === 0 || ($b0 === 169 && $b1 === 254) || $packed === "\x64\x64\x64\xc8" || ($b0 >= 224 && $b0 <= 239) || $packed === "\xff\xff\xff\xff") {
                return true;
            }
            if ($allowPrivate) {
                return false;
            }
            // Loopback (127.0.0.0/8), RFC1918, CGNAT (100.64.0.0/10)
            if ($b0 === 127 || $b0 === 10 || ($b0 === 172 && $b1 >= 16 && $b1 <= 31) || ($b0 === 192 && $b1 === 168) || ($b0 === 100 && ($b1 & 0xC0) === 64)) {
                return true;
            }
            $norm = inet_ntop($packed);
            return $norm === false || filter_var($norm, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        // IPv6: unspecified (::), link-local (fe80::/10), multicast (ff00::/8)
        if ($packed === str_repeat("\x00", 16)
            || (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80)
            || ord($packed[0]) === 0xFF) {
            return true;
        }
        if ($allowPrivate) {
            return false;
        }
        // Loopback (::1), ULA (fc00::/7)
        if ($packed === str_repeat("\x00", 15) . "\x01" || (ord($packed[0]) & 0xFE) === 0xFC) {
            return true;
        }
        $norm = inet_ntop($packed);
        return $norm === false || filter_var($norm, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function extractNormalizedHost(string $url): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), "[] \t\r\n");
        return strtolower(rtrim($host, '.'));
    }

    private static function isBlockedHost(string $host, bool $allowPrivate): bool
    {
        if ($host === '' || $host === 'metadata.google.internal' || $host === 'metadata.goog') {
            return true;
        }
        if (!$allowPrivate && (
            $host === 'localhost'
            || $host === 'localhost.localdomain'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        )) {
            return true;
        }
        return false;
    }

    /** @return list<string> cURL resolve entries for the validated connection. */
    public static function validatedResolve(string $url, bool $allowPrivate): array
    {
        $host = self::extractNormalizedHost($url);
        if (self::isBlockedHost($host, $allowPrivate)) {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host, $allowPrivate)) {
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
        foreach ($ips as $ip) {
            if (self::isBlockedIp($ip, $allowPrivate)) {
                throw new CloudAiException(t('ai_cloud.err_base_url'));
            }
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);
        $connectHost = (string) parse_url($url, PHP_URL_HOST);
        $addresses = array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, array_unique($ips));
        return [$connectHost . ':' . $port . ':' . implode(',', $addresses)];
    }

    /**
     * Address of an OpenAI-compatible chat API, or null: http(s), no
     * credentials or fragments in it, at most 200 characters.
     */
    public static function validBaseUrl(string $url, bool $allowPrivate = true): ?string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '' || strlen($url) > 200 || !preg_match('~^https?://[^\s/?#@]+(/[^\s?#]*)?$~', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $host = self::extractNormalizedHost($url);
        if (self::isBlockedHost($host, $allowPrivate) || (filter_var($host, FILTER_VALIDATE_IP) !== false && self::isBlockedIp($host, $allowPrivate))) {
            return null;
        }
        return $url;
    }

    /**
     * WebSocket address of a Realtime API, or null: ws(s) (`wss://` only when private hosts are
     * disallowed), no credentials, query string or fragments, at most 200 characters, and not a
     * blocked/private host or IP.
     */
    public static function validWsUrl(string $url, bool $allowPrivate = true): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 200 || !preg_match('~^wss?://[^\s/?#@]+(/[^\s?#]*)?$~D', $url)
            || (!$allowPrivate && !str_starts_with(strtolower($url), 'wss://'))
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $host = self::extractNormalizedHost($url);
        if (self::isBlockedHost($host, $allowPrivate) || (filter_var($host, FILTER_VALIDATE_IP) !== false && self::isBlockedIp($host, $allowPrivate))) {
            return null;
        }
        return $url;
    }
}
