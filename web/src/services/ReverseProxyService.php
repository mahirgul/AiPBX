<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/audit_log.php';
require_once dirname(__DIR__) . '/priv_helper.php';
require_once __DIR__ . '/PqcService.php';

/**
 * Service for Reverse Proxy management, client IP resolution behind trusted proxies,
 * live reverse proxy configuration generation (Nginx, Caddy, Traefik, HAProxy, Apache),
 * and dynamic upstream firewall & NAT port requirements.
 */
final class ReverseProxyService
{
    public const DEFAULT_TRUSTED_PROXIES = '127.0.0.1, ::1';

    /**
     * Settings keys stored in sys_settings.
     */
    public const SETTING_ENABLED = 'proxy_enabled';
    public const SETTING_TRUSTED_PROXIES = 'proxy_trusted_proxies';
    public const SETTING_TLS_TERMINATION = 'proxy_tls_termination';
    public const SETTING_EXTERNAL_FQDN = 'proxy_external_fqdn';
    public const SETTING_EXTERNAL_PORT = 'proxy_external_port';
    public const SETTING_PROXY_TYPE = 'proxy_type';
    /** The port the portal itself listens on for HTTPS, beside 443 (default 443). */
    public const SETTING_PORTAL_PORT = 'portal_https_port';

    /**
     * Ports AiPBX binds for other services. Binding one of them a second time in
     * nginx would fail: Apache's HTTPS backend (8443), the ALPN multiplexer's
     * internal sockets, Asterisk, coturn, TFTP, FTP and SIP/RTP.
     */
    public const RESERVED_PORTAL_PORTS = [21, 22, 69, 80, 5060, 5061, 3478, 5349, 8088, 8089, 8443, 15349];

    /**
     * Get all reverse proxy settings with defaults.
     *
     * @return array{
     *   enabled: bool,
     *   trusted_proxies: string,
     *   tls_termination: string,
     *   external_fqdn: string,
     *   external_port: int,
     *   portal_port: int,
     *   proxy_type: string
     * }
     */
    public static function getSettings(): array
    {
        $pairs = [];
        try {
            $db = getDB();
            $keys = [
                self::SETTING_ENABLED,
                self::SETTING_TRUSTED_PROXIES,
                self::SETTING_TLS_TERMINATION,
                self::SETTING_EXTERNAL_FQDN,
                self::SETTING_EXTERNAL_PORT,
                self::SETTING_PORTAL_PORT,
                self::SETTING_PROXY_TYPE,
            ];
            $placeholders = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $db->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ($placeholders)");
            $stmt->execute($keys);
            /** @var array<string, string> $fetched */
            $fetched = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
            $pairs = $fetched;
        } catch (\Throwable $e) {
            $pairs = [];
        }

        $defaultFqdn = strtolower(trim((string) portalEnv('PORTAL_DOMAIN', '')));
        $portalPort = (int) ($pairs[self::SETTING_PORTAL_PORT] ?? 443);

        return [
            'enabled' => ($pairs[self::SETTING_ENABLED] ?? '0') === '1',
            'trusted_proxies' => $pairs[self::SETTING_TRUSTED_PROXIES] ?? self::DEFAULT_TRUSTED_PROXIES,
            'tls_termination' => in_array($pairs[self::SETTING_TLS_TERMINATION] ?? '', ['edge', 're_encrypt', 'none'], true)
                ? $pairs[self::SETTING_TLS_TERMINATION]
                : 'edge',
            'external_fqdn' => $pairs[self::SETTING_EXTERNAL_FQDN] ?? $defaultFqdn,
            'external_port' => max(1, min(65535, (int) ($pairs[self::SETTING_EXTERNAL_PORT] ?? 443))),
            'portal_port' => self::portalPortIsUsable($portalPort) ? $portalPort : 443,
            'proxy_type' => in_array($pairs[self::SETTING_PROXY_TYPE] ?? '', ['nginx', 'caddy', 'traefik', 'haproxy', 'apache'], true)
                ? $pairs[self::SETTING_PROXY_TYPE]
                : 'nginx',
        ];
    }

    /**
     * Is the portal allowed to listen on this HTTPS port? 443 is the default;
     * 80 and the ports of the other services AiPBX runs are not available.
     */
    public static function portalPortIsUsable(int $port): bool
    {
        if ($port < 1 || $port > 65535) {
            return false;
        }
        if (in_array($port, self::RESERVED_PORTAL_PORTS, true)) {
            return false;
        }
        // RTP media and the FTP passive range belong to other listeners.
        return !($port >= 10000 && $port <= 20000) && !($port >= 40000 && $port <= 40049);
    }

    /**
     * Is anything on this machine listening on the TCP port? Read from
     * /proc/net/tcp{,6} so it needs no root and no `ss` call from the portal.
     */
    public static function portHasListener(int $port): bool
    {
        if ($port < 1 || $port > 65535) {
            return false;
        }
        $needle = strtoupper(str_pad(dechex($port), 4, '0', STR_PAD_LEFT));
        foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $file) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                continue;
            }
            array_shift($lines); // header
            foreach ($lines as $line) {
                $fields = preg_split('/\s+/', trim($line));
                if ($fields === false || count($fields) < 4 || $fields[3] !== '0A') {
                    continue; // 0A = LISTEN
                }
                $local = $fields[1];
                $colon = strrpos($local, ':');
                if ($colon !== false && strtoupper(substr($local, $colon + 1)) === $needle) {
                    return true;
                }
            }
        }
        return false;
    }


    /**
     * Save reverse proxy settings.
     *
     * @param array<string, mixed> $input
     * @param int|string|null $userId
     * @return array{success: bool, error?: string}
     */
    public static function saveSettings(array $input, int|string|null $userId = null): array
    {
        $db = getDB();

        $enabled = !empty($input['enabled']) ? '1' : '0';
        $trustedProxies = trim((string) ($input['trusted_proxies'] ?? self::DEFAULT_TRUSTED_PROXIES));
        if (!self::validTrustedProxies($trustedProxies)) {
            return ['success' => false, 'error' => t('reverse_proxy.err_invalid_proxies')];
        }
        $tlsTermination = (string) ($input['tls_termination'] ?? 'edge');
        if (!in_array($tlsTermination, ['edge', 're_encrypt', 'none'], true)) {
            $tlsTermination = 'edge';
        }

        $fqdn = strtolower(trim((string) ($input['external_fqdn'] ?? '')));
        if ($fqdn !== '' && !preg_match('/^[a-z0-9.-]+$/i', $fqdn)) {
            return ['success' => false, 'error' => t('reverse_proxy.err_invalid_fqdn')];
        }

        $port = (int) ($input['external_port'] ?? 443);
        if ($port < 1 || $port > 65535) {
            $port = 443;
        }

        // A partial save (enabled/trusted proxies only) must not drop a port that
        // was configured earlier, so an absent key keeps the stored value.
        $portalPort = array_key_exists('portal_port', $input)
            ? (int) $input['portal_port']
            : self::getSettings()['portal_port'];
        if (!self::portalPortIsUsable($portalPort)) {
            return ['success' => false, 'error' => t('reverse_proxy.err_invalid_portal_port')];
        }

        $proxyType = (string) ($input['proxy_type'] ?? 'nginx');
        if (!in_array($proxyType, ['nginx', 'caddy', 'traefik', 'haproxy', 'apache'], true)) {
            $proxyType = 'nginx';
        }

        $stmt = $db->prepare(
            'INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );

        $updates = [
            self::SETTING_ENABLED => $enabled,
            self::SETTING_TRUSTED_PROXIES => $trustedProxies,
            self::SETTING_TLS_TERMINATION => $tlsTermination,
            self::SETTING_EXTERNAL_FQDN => $fqdn,
            self::SETTING_EXTERNAL_PORT => (string) $port,
            self::SETTING_PORTAL_PORT => (string) $portalPort,
            self::SETTING_PROXY_TYPE => $proxyType,
        ];

        $applied = false;
        $listener = false;
        $portStage = false;
        $started = false;
        $before = null;
        try {
            $db->beginTransaction();
            $started = true;
            // Serialize concurrent saves before changing either DB or Apache state.
            $db->query("SELECT setting_key FROM sys_settings WHERE setting_key = 'proxy_enabled' FOR UPDATE");
            $before = self::getSettings();
            foreach ($updates as $k => $v) {
                $stmt->execute([$k, $v]);
            }
            $result = PrivHelper::run(['proxy-https', 'apply'], self::httpsPolicyInput($enabled === '1', $trustedProxies));
            if (!$result['success']) {
                throw new \RuntimeException('Apache proxy policy could not be applied');
            }
            $applied = true;
            // The listener goes in before the commit: nginx validating its own
            // configuration is what proves the port can really be served.
            // Skip when keeping default 443 with no custom listener file so
            // pre-upgrade callers (older aipbx-priv without web-port) succeed.
            $needsWebPortApply = $portalPort !== 443
                || $before['portal_port'] !== 443
                || is_file('/etc/nginx/aipbx-stream.d/portal-port.conf');
            if ($needsWebPortApply) {
                $portStage = true;
                $result = PrivHelper::run(['web-port', 'apply', (string) $portalPort]);
                if (!$result['success']) {
                    throw new \RuntimeException('Portal HTTPS listener could not be applied');
                }
                $listener = true;
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($started && $db->inTransaction()) {
                $db->rollBack();
            }
            if ($listener) {
                $restored = PrivHelper::run(['web-port', 'apply', (string) $before['portal_port']]);
                if (!$restored['success']) {
                    error_log('Reverse proxy settings: portal HTTPS listener rollback failed');
                }
            }
            if ($applied) {
                $restored = PrivHelper::run(['proxy-https', 'apply'], self::httpsPolicyInput($before['enabled'], $before['trusted_proxies']));
                if (!$restored['success']) {
                    error_log('Reverse proxy settings: Apache policy rollback failed');
                }
            }
            $errorKey = ($portStage && !$listener) ? 'reverse_proxy.err_port_apply' : 'reverse_proxy.err_apply_failed';
            return ['success' => false, 'error' => t($errorKey)];
        }

        self::syncPortalServices($portalPort, (int) $before['portal_port']);

        writeAuditLog('security', 'reverse_proxy', 'update', "Updated reverse proxy settings (enabled={$enabled}, fqdn={$fqdn}, portal_port={$portalPort})", 'update', $userId);

        return ['success' => true];
    }

    /**
     * Keeps fail2ban and firewalld in step with the portal port. The listener is
     * already live, so a failure here is logged instead of undoing the save.
     */
    private static function syncPortalServices(int $portalPort, int $previousPort): void
    {
        $res = PrivHelper::run(['f2b', 'sync-web-ports', (string) $portalPort]);
        if (!$res['success']) {
            error_log('Reverse proxy settings: the aipbx-web jail ports could not be updated: ' . $res['output']);
        }

        require_once __DIR__ . '/FirewallService.php';
        if (!function_exists('firewalld_is_active') || !firewalld_is_active()) {
            return;
        }
        // Close the port the portal used before, unless it is 443 or still one
        // of the ports the other services need.
        if ($previousPort !== $portalPort && $previousPort !== 443 && self::portalPortIsUsable($previousPort)) {
            PrivHelper::run(['fw', 'remove-port', (string) $previousPort, 'tcp']);
            PrivHelper::run(['fw', 'remove-port', (string) $previousPort, 'tcp', '--permanent']);
        }
        if ($portalPort !== 443) {
            PrivHelper::run(['fw', 'add-port', (string) $portalPort, 'tcp']);
            PrivHelper::run(['fw', 'add-port', (string) $portalPort, 'tcp', '--permanent']);
        }
    }

    private static function httpsPolicyInput(bool $enabled, string $trustedProxies): string
    {
        return json_encode(['enabled' => $enabled, 'trusted_proxies' => $trustedProxies], JSON_THROW_ON_ERROR);
    }

    /** Only numeric IPv4/IPv6 addresses and CIDRs can reach the root policy writer. */
    private static function validTrustedProxies(string $list): bool
    {
        if (strlen($list) > 8192) {
            return false;
        }
        $tokens = preg_split('/[\s,]+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($tokens) > 128) {
            return false;
        }
        foreach ($tokens as $token) {
            $parts = explode('/', $token);
            if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
                return false;
            }
            if (isset($parts[1]) && (!preg_match('/^[0-9]{1,3}$/D', $parts[1])
                    || (int) $parts[1] > (str_contains($parts[0], ':') ? 128 : 32))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolves the real client IP address.
     * When reverse proxy support is enabled and the immediate connection ($_SERVER['REMOTE_ADDR'])
     * originates from an address in the trusted proxies list, X-Forwarded-For or X-Real-IP is used.
     * Untrusted connections will NEVER have their headers honored, preventing spoofing.
     *
     * @param string $remoteAddr
     * @param array<string, mixed> $server
     * @return string
     */
    public static function resolveClientIp(string $remoteAddr, array $server = []): string
    {
        if ($server === []) {
            $server = $_SERVER;
        }

        $remote = trim($remoteAddr);
        if ($remote === '') {
            $remote = '127.0.0.1';
        }

        $settings = self::getSettings();
        if (!$settings['enabled']) {
            return $remote;
        }

        if (!self::isIpTrusted($remote, $settings['trusted_proxies'])) {
            return $remote;
        }

        // Remote is trusted. Traverse X-Forwarded-For from right to left to find the first untrusted IP.
        $forwardedFor = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($forwardedFor !== '') {
            $hops = array_map('trim', explode(',', $forwardedFor));
            $clientCandidate = null;
            for ($i = count($hops) - 1; $i >= 0; $i--) {
                $candidate = $hops[$i];
                if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    if (!self::isIpTrusted($candidate, $settings['trusted_proxies'])) {
                        return $candidate;
                    }
                    $clientCandidate = $candidate;
                }
            }
            if ($clientCandidate !== null) {
                return $clientCandidate;
            }
        }

        // Fallback to X-Real-IP
        $realIp = trim((string) ($server['HTTP_X_REAL_IP'] ?? ''));
        if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP) !== false) {
            return $realIp;
        }

        return $remote;
    }

    /**
     * Determines whether the current request is over HTTPS, either directly
     * or via a trusted reverse proxy sending X-Forwarded-Proto: https.
     *
     * @param array<string, mixed> $server
     */
    public static function isHttps(array $server = []): bool
    {
        if ($server === []) {
            $server = $_SERVER;
        }

        $direct = isset($server['HTTPS'])
            ? in_array(strtolower((string) $server['HTTPS']), ['on', '1'], true)
            : (int) ($server['SERVER_PORT'] ?? 0) === 443;
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '' || !isset($server['HTTP_X_FORWARDED_PROTO'])) {
            return $direct;
        }

        $settings = self::getSettings();
        if (!$settings['enabled'] || !self::isIpTrusted($remote, $settings['trusted_proxies'])) {
            return $direct;
        }

        // Even when the backend connection is TLS, the last trusted hop's
        // scheme describes the client connection. Older SSL aliases are ignored.
        $protocols = explode(',', (string) $server['HTTP_X_FORWARDED_PROTO']);
        return strtolower(trim(end($protocols))) === 'https';
    }

    /**
     * Checks if a given IP is in the trusted proxies list (supports exact IP and CIDR).
     */
    public static function isIpTrusted(string $ip, string $trustedList): bool
    {
        $ip = trim($ip);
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
                if (@inet_pton($token) === $packed) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks if an IP is within a CIDR subnet (IPv4 or IPv6).
     */
    public static function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            $packed = @inet_pton($ip);
            return $packed !== false && $packed === @inet_pton($cidr);
        }

        [$subnet, $mask] = explode('/', $cidr, 2);
        if (!preg_match('/^[0-9]{1,3}$/D', $mask)) {
            return false;
        }
        $mask = (int) $mask;

        $isIpV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isSubnetV6 = filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

        if ($isIpV6 !== $isSubnetV6) {
            return false;
        }

        if (!$isIpV6) {
            // IPv4 CIDR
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

        // IPv6 CIDR
        if ($mask < 0 || $mask > 128) {
            return false;
        }
        $ipPacked = inet_pton($ip);
        $subnetPacked = inet_pton($subnet);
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

    /**
     * Configured RTP / SRTP media port range (default 10000-12999, matching rtp.conf).
     *
     * @param array{0: int, 1: int}|null $override
     * @return array{0: int, 1: int}
     */
    public static function rtpRange(?array $override = null): array
    {
        if ($override !== null) {
            $start = $override[0];
            $end = $override[1];
        } else {
            try {
                $start = (int) getSystemSetting('rtp_start', '10000');
                $end = (int) getSystemSetting('rtp_end', '12999');
            } catch (\Throwable $e) {
                return [10000, 12999];
            }
        }
        if ($start < 1024 || $start > 65534 || $end < 1025 || $end > 65535 || $end <= $start) {
            return [10000, 12999];
        }
        return [$start, $end];
    }

    /**
     * Configured T.38 UDPTL port range (default 4100-4999).
     *
     * @param array{0: int, 1: int}|null $override
     * @return array{0: int, 1: int}
     */
    public static function udptlRange(?array $override = null): array
    {
        if ($override !== null) {
            $start = $override[0];
            $end = $override[1];
        } else {
            try {
                $start = (int) getSystemSetting('udptl_start', '4100');
                $end = (int) getSystemSetting('udptl_end', '4999');
            } catch (\Throwable $e) {
                return [4100, 4999];
            }
        }
        if ($start < 1024 || $start > 65534 || $end < 1025 || $end > 65535 || $end <= $start) {
            return [4100, 4999];
        }
        return [$start, $end];
    }

    /**
     * Effective SIP transport rows derived from built-in pjsipsettings and active custom pbx_transports.
     *
     * @param array{
     *   builtin?: list<array{key: string, name: string, protocol: string, bind_addr: string, port: int, enabled: bool}>,
     *   custom?: list<array<string, mixed>>
     * }|null $override
     * @return list<array{
     *   port: string,
     *   proto: string,
     *   service: string,
     *   scope: string,
     *   bypass: bool,
     *   description: string
     * }>
     */
    private static function effectiveSipPortRows(?array $override = null): array
    {
        $builtin = [];
        $custom = [];
        if ($override !== null) {
            $builtin = $override['builtin'] ?? [];
            $custom = $override['custom'] ?? [];
        } else {
            try {
                require_once __DIR__ . '/TransportService.php';
                $builtin = TransportService::builtin();
                $custom = TransportService::custom();
            } catch (\Throwable $e) {
                $builtin = [];
                $custom = [];
            }
        }

        if ($builtin === []) {
            $udpFallback = max(1, min(65535, (int) getSystemSetting('pjsip_udp_port', '5060')));
            $tlsFallback = max(1, min(65535, (int) getSystemSetting('pjsip_tls_port', '5061')));
            $builtin = [
                ['key' => 'udp', 'name' => 'transport-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => $udpFallback, 'enabled' => true],
                ['key' => 'tcp', 'name' => 'transport-tcp', 'protocol' => 'tcp', 'bind_addr' => '0.0.0.0', 'port' => $udpFallback, 'enabled' => true],
                ['key' => 'tls', 'name' => 'transport-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => $tlsFallback, 'enabled' => true],
            ];
        }

        $byKey = [];
        foreach ($builtin as $b) {
            $k = (string) $b['key'];
            if (in_array($k, ['udp', 'tcp', 'tls'], true)) {
                $port = (int) $b['port'];
                if ($port <= 0) {
                    $port = ($k === 'tls') ? 5061 : 5060;
                }
                $byKey[$k] = [
                    'port' => $port,
                    'enabled' => (bool) $b['enabled'],
                    'bind_addr' => trim((string) $b['bind_addr']) ?: '0.0.0.0',
                ];
            }
        }

        $rows = [];
        $udp = $byKey['udp'] ?? ['port' => 5060, 'enabled' => true, 'bind_addr' => '0.0.0.0'];
        $tcp = $byKey['tcp'] ?? ['port' => 5060, 'enabled' => false, 'bind_addr' => '0.0.0.0'];
        $tls = $byKey['tls'] ?? ['port' => 5061, 'enabled' => false, 'bind_addr' => '0.0.0.0'];

        if ($udp['enabled'] && $tcp['enabled'] && $udp['port'] === $tcp['port']) {
            $rows[] = [
                'port' => (string) $udp['port'],
                'proto' => 'UDP / TCP',
                'service' => 'SIP Signaling',
                'scope' => 'Public / LAN',
                'bypass' => true,
                'description' => 'Configured SIP phone signaling, PBX trunks, and softphone registrations (PBX → Transports).',
            ];
        } else {
            if ($udp['enabled']) {
                $rows[] = [
                    'port' => (string) $udp['port'],
                    'proto' => 'UDP',
                    'service' => 'SIP Signaling (UDP)',
                    'scope' => 'Public / LAN',
                    'bypass' => true,
                    'description' => 'Configured built-in SIP UDP listener (PBX → Transports). Must route directly.',
                ];
            }
            if ($tcp['enabled']) {
                $rows[] = [
                    'port' => (string) $tcp['port'],
                    'proto' => 'TCP',
                    'service' => 'SIP Signaling (TCP)',
                    'scope' => 'Public / LAN',
                    'bypass' => true,
                    'description' => 'Configured built-in SIP TCP listener (PBX → Transports). Must route directly.',
                ];
            }
        }

        if ($tls['enabled']) {
            $rows[] = [
                'port' => (string) $tls['port'],
                'proto' => 'TCP',
                'service' => 'SIP-TLS Signaling',
                'scope' => 'Public / LAN',
                'bypass' => true,
                'description' => 'Configured encrypted SIP signaling via TLS (PBX → Transports).',
            ];
        }

        foreach ($custom as $c) {
            if (empty($c['is_active'])) {
                continue;
            }
            $name = trim((string) ($c['name'] ?? ''));
            $protocol = strtolower(trim((string) ($c['protocol'] ?? '')));
            $port = (int) ($c['port'] ?? 0);
            if ($name === '' || !in_array($protocol, ['udp', 'tcp', 'tls'], true) || $port < 1 || $port > 65535) {
                continue;
            }
            $bindAddr = trim((string) ($c['bind_addr'] ?? '')) ?: '0.0.0.0';
            $protoLabel = ($protocol === 'udp') ? 'UDP' : 'TCP';
            $svcLabel = ($protocol === 'tls' ? 'SIP-TLS' : 'SIP') . " ({$name})";
            $rows[] = [
                'port' => (string) $port,
                'proto' => $protoLabel,
                'service' => $svcLabel,
                'scope' => 'Public / LAN',
                'bypass' => true,
                'description' => sprintf(
                    'Custom %s SIP transport "%s" on %s:%d (PBX → Transports). Must route directly.',
                    strtoupper($protocol),
                    $name,
                    $bindAddr,
                    $port
                ),
            ];
        }

        return $rows;
    }

    /**
     * Dynamic upstream firewall & NAT port requirements matrix for AiPBX.
     *
     * Reflects live configured built-in/custom SIP transports, RTP media range,
     * T.38 UDPTL range, and configured portal HTTPS port.
     *
     * @param ?int $portalPort the portal's own HTTPS port when it is not 443 (null = read configured setting)
     * @param array{0: int, 1: int}|null $udptlRange optional T.38 UDPTL range override
     * @param array{0: int, 1: int}|null $rtpRange optional RTP range override
     * @param array{
     *   builtin?: list<array{key: string, name: string, protocol: string, bind_addr: string, port: int, enabled: bool}>,
     *   custom?: list<array<string, mixed>>
     * }|null $transports optional transport list override for testing
     * @return list<array{
     *   port: string,
     *   proto: string,
     *   service: string,
     *   scope: string,
     *   bypass: bool,
     *   description: string
     * }>
     */
    public static function portsMatrix(
        ?int $portalPort = null,
        ?array $udptlRange = null,
        ?array $rtpRange = null,
        ?array $transports = null
    ): array {
        if ($portalPort === null) {
            $portalPort = self::getSettings()['portal_port'];
        }
        [$rtpStart, $rtpEnd] = self::rtpRange($rtpRange);
        [$udptlStart, $udptlEnd] = self::udptlRange($udptlRange);
        $stunPort = (defined('STUN_PORT') && is_numeric(STUN_PORT)) ? (int) STUN_PORT : 3478;
        $turnsPort = (defined('TURN_TLS_PORT') && is_numeric(TURN_TLS_PORT)) ? (int) TURN_TLS_PORT : 5349;
        $wssPort = max(1, min(65535, (int) getSystemSetting('pjsip_wss_port', '8089')));
        $hepPort = max(1, min(65535, (int) getSystemSetting('sip_capture_hep_port', '9061')));

        $ports = [
            ...self::effectiveSipPortRows($transports),
            [
                'port' => "{$rtpStart}-{$rtpEnd}",
                'proto' => 'UDP',
                'service' => 'RTP / SRTP Media',
                'scope' => 'Public / LAN',
                'bypass' => true,
                'description' => 'Configured Real-time Transport Protocol streams for two-way audio and video calls (PBX Settings → RTP).',
            ],
            [
                'port' => "{$udptlStart}-{$udptlEnd}",
                'proto' => 'UDP',
                'service' => 'T.38 Fax (UDPTL)',
                'scope' => 'Public / LAN',
                'bypass' => true,
                'description' => 'UDP Transport Layer (UDPTL) media ports for T.38 Fax over IP (PBX Settings → T.38 / UDPTL).',
            ],
            [
                'port' => '80',
                'proto' => 'TCP',
                'service' => 'HTTP Web Portal / ACME',
                'scope' => 'Public / LAN',
                'bypass' => false,
                'description' => 'Web administration portal, phone auto-provisioning, and Let\'s Encrypt HTTP-01 challenge.',
            ],
            [
                'port' => '443',
                'proto' => 'TCP',
                'service' => 'HTTPS Web Portal',
                'scope' => 'Public / LAN',
                'bypass' => false,
                'description' => 'Encrypted Web portal, REST API endpoints, and WebSocket proxying.',
            ],
            ...($portalPort !== 443 ? [[
                'port' => (string) $portalPort,
                'proto' => 'TCP',
                'service' => 'HTTPS Web Portal (configured port)',
                'scope' => 'Public / LAN',
                'bypass' => false,
                'description' => 'The portal HTTPS port set on this page. It is served in addition to 443, which stays open for SIP-TLS, TURNS and the ALPN multiplexer.',
            ]] : []),
            [
                'port' => (string) $wssPort,
                'proto' => 'TCP',
                'service' => 'Asterisk WSS (WebRTC)',
                'scope' => 'Localhost (127.0.0.1)',
                'bypass' => false,
                'description' => 'Not used by clients and never opened: browsers and the mobile apps reach WebRTC signaling over 443 at /ws.',
            ],
            [
                'port' => '8088',
                'proto' => 'TCP',
                'service' => 'Asterisk HTTP / WS',
                'scope' => 'Localhost (127.0.0.1)',
                'bypass' => false,
                'description' => 'Behind /ws of the portal. A reverse proxy connects to the portal, not to this port.',
            ],
            [
                'port' => "{$stunPort} / {$turnsPort}",
                'proto' => 'UDP / TCP',
                'service' => 'STUN / TURNS (coturn)',
                'scope' => 'Public',
                'bypass' => true,
                'description' => 'NAT traversal relay for WebRTC media behind symmetric NAT or corporate firewalls.',
            ],
            [
                'port' => '69',
                'proto' => 'UDP',
                'service' => 'TFTP Provisioning',
                'scope' => 'LAN only',
                'bypass' => true,
                'description' => 'Legacy desk phone configuration and firmware downloads.',
            ],
            [
                'port' => (string) $hepPort,
                'proto' => 'UDP',
                'service' => 'HEP / Homer SIP Capture',
                'scope' => 'Internal / Monitoring',
                'bypass' => true,
                'description' => 'Encapsulated SIP packet capture streaming for Homer VoIP monitoring.',
            ],
            [
                'port' => '5038',
                'proto' => 'TCP',
                'service' => 'AMI (Asterisk Manager)',
                'scope' => 'Localhost only (127.0.0.1)',
                'bypass' => true,
                'description' => 'Internal Asterisk management interface. NEVER expose to the internet.',
            ],
            [
                'port' => '3306',
                'proto' => 'TCP',
                'service' => 'MariaDB Database',
                'scope' => 'Localhost only (127.0.0.1)',
                'bypass' => true,
                'description' => 'Core PBX database. Bound to 127.0.0.1 only.',
            ],
        ];

        return $ports;
    }

    /**
     * Inspect incoming request headers for live diagnostics.
     *
     * @param array<string, mixed> $server
     * @return array{
     *   remote_addr: string,
     *   is_trusted: bool,
     *   forwarded_for: string,
     *   forwarded_proto: string,
     *   forwarded_host: string,
     *   forwarded_port: string,
     *   real_ip: string,
     *   resolved_client_ip: string,
     *   proxy_enabled: bool
     * }
     */
    public static function inspectCurrentRequest(array $server = []): array
    {
        if ($server === []) {
            $server = $_SERVER;
        }

        $settings = self::getSettings();
        $remote = (string) ($server['REMOTE_ADDR'] ?? '127.0.0.1');
        $isTrusted = self::isIpTrusted($remote, $settings['trusted_proxies']);
        $resolved = self::resolveClientIp($remote, $server);

        return [
            'remote_addr' => $remote,
            'is_trusted' => $isTrusted,
            'forwarded_for' => (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''),
            'forwarded_proto' => (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''),
            'forwarded_host' => (string) ($server['HTTP_X_FORWARDED_HOST'] ?? ''),
            'forwarded_port' => (string) ($server['HTTP_X_FORWARDED_PORT'] ?? ''),
            'real_ip' => (string) ($server['HTTP_X_REAL_IP'] ?? ''),
            'resolved_client_ip' => $resolved,
            'proxy_enabled' => $settings['enabled'],
        ];
    }

    /**
     * Generate Reverse Proxy configuration files.
     */
    public static function generateProxyConfig(
        string $type,
        string $fqdn,
        string $backendIp = '127.0.0.1',
        int $backendPort = 80,
        string $tlsMode = 'edge',
        int $externalPort = 443,
        ?string $pqcMode = null
    ): string {
        $fqdn = trim($fqdn) ?: 'pbx.example.com';
        $backendIp = trim($backendIp) ?: '127.0.0.1';
        $backendPort = ($backendPort > 0 && $backendPort <= 65535) ? $backendPort : 80;
        $externalPort = ($externalPort > 0 && $externalPort <= 65535) ? $externalPort : 443;

        $names = ['nginx' => 'Nginx', 'caddy' => 'Caddy', 'traefik' => 'Traefik', 'apache' => 'Apache'];
        if ($tlsMode === 're_encrypt' && isset($names[$type])) {
            return self::reEncryptionNotPossible($names[$type]);
        }

        return match ($type) {
            'caddy' => self::generateCaddyConfig($fqdn, $backendIp, $backendPort, $tlsMode, $externalPort, $pqcMode),
            'traefik' => self::generateTraefikConfig($fqdn, $backendIp, $backendPort, $tlsMode, $externalPort, $pqcMode),
            'haproxy' => self::generateHAProxyConfig($fqdn, $backendIp, $backendPort, $tlsMode, $externalPort, $pqcMode),
            'apache' => self::generateApacheConfig($fqdn, $backendIp, $backendPort, $tlsMode, $externalPort, $pqcMode),
            default => self::generateNginxConfig($fqdn, $backendIp, $backendPort, $tlsMode, $externalPort, $pqcMode),
        };
    }

    /**
     * Port 443 of the portal tells TURNS from HTTPS by ALPN: a connection without it goes to coturn
     * and closes (/etc/nginx/aipbx-stream.conf). Tried with all five: Nginx and Apache send no ALPN
     * to a backend, Caddy and Traefik send none for a WebSocket. HAProxy can be told to.
     */
    private static function reEncryptionNotPossible(string $proxy): string
    {
        return <<<TEXT
# {$proxy} cannot connect to AiPBX with re-encryption.
#
# Port 443 of AiPBX tells HTTPS from TURNS by the ALPN of the connection, and
# {$proxy} does not send it on the connections softphones need, so they would
# fail with 502. Use Edge Termination over a private network, or use HAProxy,
# which can send ALPN.
TEXT;
    }

    private static function effectivePqcPolicy(?string $pqcMode): array
    {
        $mode = ($pqcMode !== null && in_array($pqcMode, PqcService::WEB_MODES, true))
            ? $pqcMode
            : PqcService::webMode();
        return [
            'mode' => $mode,
            'nginx_protocols' => PqcService::proxyProtocols($mode),
            'apache_protocols' => PqcService::apacheProtocols($mode),
            'curves' => PqcService::proxyCurves($mode),
        ];
    }

    private static function generateNginxConfig(string $fqdn, string $backendIp, int $backendPort, string $tlsMode, int $externalPort = 443, ?string $pqcMode = null): string
    {
        $pqc = self::effectivePqcPolicy($pqcMode);
        $redirectTarget = $externalPort === 443
            ? 'https://$host$request_uri'
            : "https://\$host:{$externalPort}\$request_uri";
        return <<<NGINX
# ==============================================================================
# /etc/nginx/sites-available/aipbx.conf
# AiPBX Reverse Proxy Configuration (Nginx)
# External FQDN: {$fqdn} (HTTPS Port: {$externalPort})
# Backend Target: http://{$backendIp}:{$backendPort}
#
# IMPORTANT: VoIP protocols (SIP 5060/5061 and RTP 10000-20000 UDP) MUST bypass
# this HTTP proxy and connect directly to the server host.
# ==============================================================================

map \$http_upgrade \$connection_upgrade {
    default upgrade;
    ''      close;
}

upstream aipbx_web_backend {
    server {$backendIp}:{$backendPort};
    keepalive 32;
}

# Provisioning paths contain credentials.
map \$uri \$aipbx_log_request {
    default 1;
    ~^/provision(?:/|$) 0;
}

# Redirect HTTP to HTTPS
server {
    listen 80;
    listen [::]:80;
    server_name {$fqdn};
    access_log /var/log/nginx/aipbx-access.log combined if=\$aipbx_log_request;

    location /.well-known/acme-challenge/ {
        root /var/www/html;
    }

    location / {
        return 301 {$redirectTarget};
    }
}

# Main HTTPS Server
server {
    listen {$externalPort} ssl http2;
    listen [::]:{$externalPort} ssl http2;
    server_name {$fqdn};
    access_log /var/log/nginx/aipbx-access.log combined if=\$aipbx_log_request;

    # TLS Certificates (manage via certbot or centralized PKI)
    # PQC TLS Policy: {$pqc['mode']}
    ssl_certificate /etc/letsencrypt/live/{$fqdn}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{$fqdn}/privkey.pem;
    ssl_protocols {$pqc['nginx_protocols']};
    ssl_ecdh_curve {$pqc['curves']};
    ssl_ciphers HIGH:!aNULL:!MD5;
    ssl_prefer_server_ciphers on;
    ssl_session_cache shared:SSL:10m;
    ssl_session_timeout 1d;

    client_max_body_size 64M;

    # 1. WebRTC WebSocket Signaling (Softphones)
    location /ws {
        proxy_pass http://aipbx_web_backend/ws;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$connection_upgrade;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-SSL "";

        # Keep alive for long WebRTC sessions
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }

    # 2. Main Portal, Chat WebSocket & Desk Phone Provisioning
    location / {
        proxy_pass http://aipbx_web_backend;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$connection_upgrade;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-SSL "";
        proxy_set_header X-Forwarded-Host \$host;
        proxy_set_header X-Forwarded-Port \$server_port;

        proxy_connect_timeout 60s;
        proxy_send_timeout 3600s;
        proxy_read_timeout 3600s;
        proxy_buffering off;
    }
}
NGINX;
    }

    private static function generateCaddyConfig(string $fqdn, string $backendIp, int $backendPort, string $tlsMode, int $externalPort = 443, ?string $pqcMode = null): string
    {
        $pqc = self::effectivePqcPolicy($pqcMode);
        $siteAddr = $externalPort === 443 ? $fqdn : "{$fqdn}:{$externalPort}";
        return <<<CADDY
# ==============================================================================
# /etc/caddy/Caddyfile
# AiPBX Reverse Proxy Configuration (Caddy)
# External FQDN: {$fqdn} (HTTPS Port: {$externalPort})
# PQC TLS Policy: {$pqc['mode']} (Protocols: {$pqc['nginx_protocols']}, Curves: {$pqc['curves']})
#
# IMPORTANT: SIP (5060/5061) and RTP (10000-20000 UDP) MUST route directly.
# ==============================================================================

{$siteAddr} {
    encode zstd gzip
    # Caddy 2.8+
    @provisioning path /provision /provision/*
    log_skip @provisioning

    # Web Portal, Phone Provisioning and the WebSockets (/ws, /chat/ws)
    reverse_proxy http://{$backendIp}:{$backendPort} {
        header_up Host {host}
        header_up X-Real-IP {remote_host}
        header_up X-Forwarded-For {remote_host}
        header_up X-Forwarded-Proto {scheme}
        header_up -X-Forwarded-SSL
        header_up X-Forwarded-Host {host}
    }
}
CADDY;
    }

    private static function generateTraefikConfig(string $fqdn, string $backendIp, int $backendPort, string $tlsMode, int $externalPort = 443, ?string $pqcMode = null): string
    {
        $pqc = self::effectivePqcPolicy($pqcMode);
        $portLine = $externalPort === 443 ? '' : "\n        port: \"{$externalPort}\"";
        return <<<YAML
# ==============================================================================
# traefik-dynamic.yaml
# AiPBX Reverse Proxy Configuration (Traefik Dynamic File Provider)
# External FQDN: {$fqdn} (HTTPS Port: {$externalPort})
# PQC TLS Policy: {$pqc['mode']} (Protocols: {$pqc['nginx_protocols']}, Curves: {$pqc['curves']})
#
# IMPORTANT: SIP (5060/5061) and RTP (10000-20000 UDP) MUST route directly.
# ==============================================================================

http:
  routers:
    aipbx-web-http:
      rule: "Host(`{$fqdn}`)"
      entryPoints: ["web"]
      middlewares: ["redirect-to-https"]
      service: "noop@internal"

    aipbx-web:
      rule: "Host(`{$fqdn}`)"
      entryPoints: ["websecure"]
      service: "aipbx-web-svc"
      middlewares: ["forwarded-https"]
      tls:
        certResolver: "letsencrypt"

    # Traefik 3.3+ can omit access logs for these credential-bearing routes.
    aipbx-provision-http:
      rule: "Host(`{$fqdn}`) && (Path(`/provision`) || PathPrefix(`/provision/`))"
      entryPoints: ["web"]
      middlewares: ["redirect-to-https"]
      service: "noop@internal"
      observability:
        accessLogs: false

    aipbx-provision:
      rule: "Host(`{$fqdn}`) && (Path(`/provision`) || PathPrefix(`/provision/`))"
      entryPoints: ["websecure"]
      service: "aipbx-web-svc"
      middlewares: ["forwarded-https"]
      tls:
        certResolver: "letsencrypt"
      observability:
        accessLogs: false

  middlewares:
    redirect-to-https:
      redirectScheme:
        scheme: "https"{$portLine}
        permanent: true
    # Traefik says "wss" for a WebSocket, and the portal redirects anything but "https".
    forwarded-https:
      headers:
        customRequestHeaders:
          X-Forwarded-Proto: "https"
          X-Forwarded-SSL: ""

  services:
    aipbx-web-svc:
      loadBalancer:
        passHostHeader: true
        servers:
          - url: "http://{$backendIp}:{$backendPort}"
YAML;
    }

    private static function generateHAProxyConfig(string $fqdn, string $backendIp, int $backendPort, string $tlsMode, int $externalPort = 443, ?string $pqcMode = null): string
    {
        $pqc = self::effectivePqcPolicy($pqcMode);
        // The portal's certificate is often its own self-signed one.
        $backendTls = ($tlsMode === 're_encrypt') ? ' ssl verify none alpn http/1.1' : '';
        $redirectLine = $externalPort === 443
            ? 'http-request redirect scheme https code 301 unless { ssl_fc }'
            : "http-request redirect location https://%[hdr(host),field(1,:)]:{$externalPort}%[url] code 301 unless { ssl_fc }";

        return <<<HAPROXY
# ==============================================================================
# /etc/haproxy/haproxy.cfg (Snippet for AiPBX)
# External FQDN: {$fqdn} (HTTPS Port: {$externalPort})
# PQC TLS Policy: {$pqc['mode']} (Protocols: {$pqc['nginx_protocols']}, Curves: {$pqc['curves']})
#
# IMPORTANT: SIP (5060/5061) and RTP (10000-20000 UDP) MUST route directly.
# ==============================================================================

frontend http_in
    bind *:80
    bind *:{$externalPort} ssl crt /etc/ssl/certs/{$fqdn}.pem alpn h2,http/1.1
    http-request set-log-level silent if { path,url_dec -m beg /provision/ } || { path,url_dec -m str /provision }
    http-request del-header X-Forwarded-SSL
    {$redirectLine}

    acl is_aipbx hdr(host),field(1,:) -i {$fqdn}
    acl is_websocket hdr(Upgrade) -i WebSocket
    acl is_ws_path path_beg /ws

    use_backend aipbx_ws_backend if is_aipbx is_websocket or is_aipbx is_ws_path
    use_backend aipbx_web_backend if is_aipbx

backend aipbx_web_backend
    mode http
    option forwardfor
    http-request set-header X-Forwarded-Proto https if { ssl_fc }
    http-request set-header X-Forwarded-Proto http unless { ssl_fc }
    http-request set-header X-Forwarded-Host %[req.hdr(host)]
    server aipbx1 {$backendIp}:{$backendPort} check{$backendTls}

backend aipbx_ws_backend
    mode http
    option forwardfor
    timeout tunnel 3600s
    http-request set-header X-Forwarded-Proto https if { ssl_fc }
    http-request set-header X-Forwarded-Proto http unless { ssl_fc }
    server aipbx_ws1 {$backendIp}:{$backendPort} check{$backendTls}
HAPROXY;
    }

    private static function generateApacheConfig(string $fqdn, string $backendIp, int $backendPort, string $tlsMode, int $externalPort = 443, ?string $pqcMode = null): string
    {
        $pqc = self::effectivePqcPolicy($pqcMode);
        $apacheRedirect = $externalPort === 443
            ? 'https://%{SERVER_NAME}%{REQUEST_URI}'
            : "https://%{SERVER_NAME}:{$externalPort}%{REQUEST_URI}";
        return <<<APACHE
# ==============================================================================
# /etc/apache2/sites-available/aipbx-reverse-proxy.conf
# AiPBX Reverse Proxy Configuration (Apache 2.4)
# External FQDN: {$fqdn} (HTTPS Port: {$externalPort})
#
# Required modules: a2enmod proxy proxy_http proxy_wstunnel ssl rewrite headers setenvif
# IMPORTANT: SIP (5060/5061) and RTP (10000-20000 UDP) MUST route directly.
# ==============================================================================

<VirtualHost *:80>
    ServerName {$fqdn}
    SetEnvIf Request_URI "^/provision(?:/|$)" aipbx_provision
    CustomLog \${APACHE_LOG_DIR}/aipbx-proxy-access.log combined env=!aipbx_provision
    RewriteEngine On
    RewriteRule ^ {$apacheRedirect} [END,NE,R=permanent]
</VirtualHost>

<VirtualHost *:{$externalPort}>
    ServerName {$fqdn}
    SetEnvIf Request_URI "^/provision(?:/|$)" aipbx_provision
    CustomLog \${APACHE_LOG_DIR}/aipbx-proxy-access.log combined env=!aipbx_provision

    # PQC TLS Policy: {$pqc['mode']}
    SSLEngine on
    SSLProtocol {$pqc['apache_protocols']}
    SSLOpenSSLConfCmd Groups {$pqc['curves']}
    SSLCertificateFile /etc/letsencrypt/live/{$fqdn}/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/{$fqdn}/privkey.pem

    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto "https"
    RequestHeader unset X-Forwarded-SSL
    RequestHeader set X-Forwarded-Port "{$externalPort}"

    # WebRTC WebSocket Signaling
    ProxyPass /ws ws://{$backendIp}:{$backendPort}/ws
    ProxyPassReverse /ws ws://{$backendIp}:{$backendPort}/ws
    ProxyPass /chat/ws ws://{$backendIp}:{$backendPort}/chat/ws
    ProxyPassReverse /chat/ws ws://{$backendIp}:{$backendPort}/chat/ws

    # Main Web Portal
    ProxyPass / http://{$backendIp}:{$backendPort}/
    ProxyPassReverse / http://{$backendIp}:{$backendPort}/
</VirtualHost>
APACHE;
    }
}
