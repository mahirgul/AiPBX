<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';

/**
 * Pure, read-only lower-layer registry of configured AiPBX network ports and media ranges.
 *
 * Architectural role (Axiomatic Design):
 *   Depends ONLY on database/settings primitives (getDB / getSystemSetting).
 *   Has ZERO dependency on TransportService, FirewallService, ReverseProxyService,
 *   or AsteriskSettingsService, keeping the service dependency matrix strictly
 *   lower-triangular with zero circular coupling.
 */
final class PortRegistry
{
    public const DEFAULT_RTP_START = 10000;
    public const DEFAULT_RTP_END = 12999;

    public const DEFAULT_UDPTL_START = 4100;
    public const DEFAULT_UDPTL_END = 4999;

    /** @var array{0: int, 1: int} */
    public const LEGACY_RTP_RESERVED_RANGE = [10000, 20000];

    /** @var array{0: int, 1: int} */
    public const TURN_RANGE = [13479, 14999];

    /** @var array{0: int, 1: int} */
    public const TURN_RELAY_RANGE = [49152, 65535];

    /** @var array{0: int, 1: int} */
    public const FTP_PASSIVE_RANGE = [40000, 40049];

    /**
     * Ports AiPBX binds for other services that the portal HTTPS listener may never take.
     *
     * @var list<int>
     */
    public const RESERVED_PORTAL_PORTS = [
        21, 22, 25, 53, 69, 80, 389, 636, 3306, 3478, 5038, 5060, 5061, 5349, 8088, 8089, 8443, 15349,
    ];

    /**
     * Ports reserved by system/PBX services that SIP transports may never take.
     *
     * @var list<int>
     */
    public const RESERVED_TRANSPORT_PORTS = [
        21, 22, 25, 53, 67, 69, 80, 123, 389, 443, 514, 636, 3306, 3478, 5038, 5349, 8088, 8089, 8443, 15349, 41641,
    ];

    /** Protocol => [bindaddr_key, bindport_key, enabled_key|null] in pjsipsettings. */
    private const BUILTIN_PJSIP = [
        'udp' => ['bindaddr', 'bindport', null],
        'tcp' => ['tcp_bindaddr', 'tcp_bindport', 'tcp_enabled'],
        'tls' => ['tls_bindaddr', 'tls_bindport', 'tls_enabled'],
    ];

    /**
     * Configured RTP / SRTP media port range (default 10000-12999).
     *
     * @param array{0: int, 1: int}|null $override
     * @return array{0: int, 1: int}
     */
    public static function rtpRange(?array $override = null): array
    {
        if ($override !== null) {
            $start = (int) $override[0];
            $end = (int) $override[1];
        } else {
            try {
                $start = (int) getSystemSetting('rtp_start', (string) self::DEFAULT_RTP_START);
                $end = (int) getSystemSetting('rtp_end', (string) self::DEFAULT_RTP_END);
            } catch (\Throwable $e) {
                return [self::DEFAULT_RTP_START, self::DEFAULT_RTP_END];
            }
        }
        if ($start < 1024 || $start > 65534 || $end < 1025 || $end > 65535 || $end <= $start) {
            return [self::DEFAULT_RTP_START, self::DEFAULT_RTP_END];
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
            $start = (int) $override[0];
            $end = (int) $override[1];
        } else {
            try {
                $start = (int) getSystemSetting('udptl_start', (string) self::DEFAULT_UDPTL_START);
                $end = (int) getSystemSetting('udptl_end', (string) self::DEFAULT_UDPTL_END);
            } catch (\Throwable $e) {
                return [self::DEFAULT_UDPTL_START, self::DEFAULT_UDPTL_END];
            }
        }
        if ($start < 1024 || $start > 65534 || $end < 1025 || $end > 65535 || $end <= $start) {
            return [self::DEFAULT_UDPTL_START, self::DEFAULT_UDPTL_END];
        }
        return [$start, $end];
    }

    /**
     * Coturn TURN port range (13479-14999).
     *
     * @return array{0: int, 1: int}
     */
    public static function turnRange(): array
    {
        return self::TURN_RANGE;
    }

    /**
     * All active media & relay port ranges (RTP, T.38 UDPTL, coturn, coturn relay).
     *
     * @param array{0: int, 1: int}|null $rtpOverride
     * @param array{0: int, 1: int}|null $udptlOverride
     * @return list<array{0: int, 1: int}>
     */
    public static function mediaRanges(?array $rtpOverride = null, ?array $udptlOverride = null): array
    {
        return [
            self::rtpRange($rtpOverride),
            self::udptlRange($udptlOverride),
            self::TURN_RANGE,
            self::TURN_RELAY_RANGE,
        ];
    }

    /** "tcp" for protocols holding a TCP socket (tcp/tls/ws/wss), "udp" for udp. */
    public static function socketKind(string $protocol): string
    {
        return strtolower($protocol) === 'udp' ? 'udp' : 'tcp';
    }

    private static function isFlagOn(?string $value): bool
    {
        return $value !== null && $value !== '' && strtolower($value) !== 'no' && $value !== '0';
    }

    /**
     * Built-in PJSIP transports from `pjsipsettings` (same row shape as TransportService::builtin()).
     *
     * @return list<array{key: string, name: string, protocol: string, bind_addr: string, port: int, enabled: bool, editable: bool}>
     */
    public static function builtinTransports(): array
    {
        $s = [];
        try {
            $stmt = getDB()->query('SELECT keyword, data FROM pjsipsettings');
            if ($stmt !== false) {
                $fetched = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
                if (is_array($fetched)) {
                    $s = $fetched;
                }
            }
        } catch (\Throwable $e) {
            $s = [];
        }

        $rows = [];
        foreach (self::BUILTIN_PJSIP as $protocol => [$addr, $port, $switch]) {
            $rows[] = [
                'key' => $protocol,
                'name' => 'transport-' . $protocol,
                'protocol' => $protocol,
                'bind_addr' => (string) ($s[$addr] ?? ''),
                'port' => (int) ($s[$port] ?? 0),
                'enabled' => $switch === null || self::isFlagOn(isset($s[$switch]) ? (string) $s[$switch] : null),
                'editable' => true,
            ];
        }
        $wssOn = !isset($s['wss_enabled']) || self::isFlagOn((string) $s['wss_enabled']);
        $rows[] = [
            'key' => 'wss',
            'name' => 'transport-wss',
            'protocol' => 'wss',
            'bind_addr' => (string) ($s['wss_bindaddr'] ?? ''),
            'port' => (int) ($s['wss_bindport'] ?? 0),
            'enabled' => $wssOn,
            'editable' => false,
        ];
        $rows[] = [
            'key' => 'ws',
            'name' => 'transport-ws',
            'protocol' => 'ws',
            'bind_addr' => (string) ($s['ws_bindaddr'] ?? ''),
            'port' => (int) ($s['ws_bindport'] ?? 0),
            'enabled' => self::isFlagOn(isset($s['ws_enabled']) ? (string) $s['ws_enabled'] : null),
            'editable' => false,
        ];
        return $rows;
    }

    /**
     * Custom SIP transport rows from `pbx_transports`.
     *
     * @return list<array<string, mixed>>
     */
    public static function customTransports(): array
    {
        try {
            $stmt = getDB()->query('SELECT * FROM pbx_transports ORDER BY name');
            if ($stmt === false) {
                return [];
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Active built-in and custom SIP transports with resolved ports and socket kinds.
     *
     * @param string|null $socketKind filter by 'udp' or 'tcp' (null = both)
     * @param array{
     *   builtin?: list<array{key?: string, name: string, protocol: string, bind_addr?: string, port: int, enabled: bool}>,
     *   custom?: list<array<string, mixed>>
     * }|null $override optional transport data override for unit tests
     * @return list<array{name: string, protocol: string, socket: string, port: int, bind_addr: string, custom: bool, enabled: bool}>
     */
    public static function sipTransportPorts(?string $socketKind = null, ?array $override = null): array
    {
        $builtin = $override !== null ? ($override['builtin'] ?? []) : self::builtinTransports();
        $custom = $override !== null ? ($override['custom'] ?? []) : self::customTransports();

        $udpFallback = 5060;
        $tlsFallback = 5061;
        if ($override === null) {
            try {
                $udpFallback = max(1, min(65535, (int) getSystemSetting('pjsip_udp_port', '5060')));
                $tlsFallback = max(1, min(65535, (int) getSystemSetting('pjsip_tls_port', '5061')));
            } catch (\Throwable $e) {
                $udpFallback = 5060;
                $tlsFallback = 5061;
            }
        }

        $out = [];
        foreach ($builtin as $b) {
            $proto = strtolower($b['protocol']);
            if (!in_array($proto, ['udp', 'tcp', 'tls'], true) || empty($b['enabled'])) {
                continue;
            }
            $port = $b['port'];
            if ($port <= 0) {
                $port = match ($proto) {
                    'tls' => $tlsFallback,
                    'udp' => $udpFallback,
                    default => 5060,
                };
            }
            if ($port > 65535) {
                continue;
            }
            $sock = self::socketKind($proto);
            if ($socketKind !== null && $sock !== $socketKind) {
                continue;
            }
            $out[] = [
                'name' => $b['name'],
                'protocol' => $proto,
                'socket' => $sock,
                'port' => $port,
                'bind_addr' => trim((string) ($b['bind_addr'] ?? '')) ?: '0.0.0.0',
                'custom' => false,
                'enabled' => true,
            ];
        }

        foreach ($custom as $c) {
            if (empty($c['is_active'])) {
                continue;
            }
            $name = trim((string) ($c['name'] ?? ''));
            $proto = strtolower(trim((string) ($c['protocol'] ?? '')));
            $port = (int) ($c['port'] ?? 0);
            if ($name === '' || !in_array($proto, ['udp', 'tcp', 'tls'], true) || $port < 1 || $port > 65535) {
                continue;
            }
            $sock = self::socketKind($proto);
            if ($socketKind !== null && $sock !== $socketKind) {
                continue;
            }
            $out[] = [
                'name' => $name,
                'protocol' => $proto,
                'socket' => $sock,
                'port' => $port,
                'bind_addr' => trim((string) ($c['bind_addr'] ?? '')) ?: '0.0.0.0',
                'custom' => true,
                'enabled' => true,
            ];
        }

        return $out;
    }

    /**
     * Checks whether a TCP port is allowed for the portal's own HTTPS listener (443 or a free custom port).
     * Rejects reserved service ports, FTP passive range, legacy 10000-20000 RTP reservation,
     * live configured RTP/UDPTL/TURN ranges, and active built-in or custom TCP/TLS SIP transports.
     *
     * @param array{
     *   builtin?: list<array{key?: string, name: string, protocol: string, bind_addr?: string, port: int, enabled: bool}>,
     *   custom?: list<array<string, mixed>>
     * }|null $transportsOverride
     * @param array{0: int, 1: int}|null $rtpOverride
     * @param array{0: int, 1: int}|null $udptlOverride
     */
    public static function isPortalPortUsable(
        int $port,
        ?array $transportsOverride = null,
        ?array $rtpOverride = null,
        ?array $udptlOverride = null
    ): bool {
        if ($port < 1 || $port > 65535) {
            return false;
        }
        if (in_array($port, self::RESERVED_PORTAL_PORTS, true)) {
            return false;
        }
        $blockedRanges = array_merge(
            [self::LEGACY_RTP_RESERVED_RANGE, self::FTP_PASSIVE_RANGE],
            self::mediaRanges($rtpOverride, $udptlOverride)
        );
        foreach ($blockedRanges as [$from, $to]) {
            if ($port >= $from && $port <= $to) {
                return false;
            }
        }
        foreach (self::sipTransportPorts('tcp', $transportsOverride) as $t) {
            if ($port === $t['port']) {
                return false;
            }
        }
        $builtin = $transportsOverride !== null ? ($transportsOverride['builtin'] ?? []) : self::builtinTransports();
        foreach ($builtin as $b) {
            $proto = strtolower($b['protocol']);
            if (in_array($proto, ['ws', 'wss'], true) && !empty($b['enabled']) && $b['port'] === $port) {
                return false;
            }
        }
        return true;
    }

    /**
     * Pure transport port conflict checker (lower-layer primitive shared by
     * TransportService and AsteriskSettingsService without upward coupling).
     *
     * @param list<array{name: string, protocol: string, port: int}> $others
     * @param list<array{0: int, 1: int}> $ranges
     */
    public static function transportPortProblem(
        int $port,
        string $protocol,
        array $others,
        array $ranges,
        ?int $portalPort = null
    ): string {
        if ($port < 1 || $port > 65535) {
            return t('transports.err_port');
        }
        $effectivePortalPort = $portalPort ?? self::portalHttpsPort();
        if (in_array($port, self::RESERVED_TRANSPORT_PORTS, true) || $port === $effectivePortalPort) {
            return sprintf(t('transports.err_port_reserved'), $port);
        }
        foreach ($ranges as [$from, $to]) {
            if ($port >= $from && $port <= $to) {
                return sprintf(t('transports.err_port_range'), $port, $from, $to);
            }
        }
        $socketKind = static fn(string $p): string => $p === 'udp' ? 'udp' : 'tcp';
        foreach ($others as $other) {
            if ((int) $other['port'] === $port && $socketKind((string) $other['protocol']) === $socketKind($protocol)) {
                return sprintf(t('transports.err_port_used'), $port, $other['name']);
            }
        }
        return '';
    }

    /**
     * Configured portal HTTPS port (`portal_https_port`), defaulting to 443 when unset or unusable.
     */
    public static function portalHttpsPort(): int
    {
        try {
            $raw = getSystemSetting('portal_https_port', '443');
            $port = (int) $raw;
        } catch (\Throwable $e) {
            return 443;
        }
        return self::isPortalPortUsable($port) ? $port : 443;
    }

    /**
     * Selectable SIP transports for desk-phone provisioning and phone regions
     * (built-in UDP/TCP/TLS plus custom rows from pbx_transports).
     *
     * @return list<array{value: string, name: string, protocol: string, port: int, custom: bool, enabled: bool, label: string}>
     */
    public static function sipChoices(bool $onlyEnabled = false, string $includeValue = ''): array
    {
        $choices = [];
        foreach (self::builtinTransports() as $b) {
            if (!in_array($b['protocol'], ['udp', 'tcp', 'tls'], true)) {
                continue;
            }
            $value = $b['key'];
            $port = $b['port'] > 0 ? $b['port'] : ($b['protocol'] === 'tls' ? 5061 : 5060);
            if ($onlyEnabled && !$b['enabled'] && $value !== $includeValue) {
                continue;
            }
            $choices[] = [
                'value' => $value,
                'name' => $b['name'],
                'protocol' => $b['protocol'],
                'port' => $port,
                'custom' => false,
                'enabled' => $b['enabled'],
                'label' => sprintf('%s (:%d)', strtoupper($b['protocol']), $port),
            ];
        }
        foreach (self::customTransports() as $c) {
            $name = (string) ($c['name'] ?? '');
            $protocol = (string) ($c['protocol'] ?? '');
            if ($name === '' || !in_array($protocol, ['udp', 'tcp', 'tls'], true)) {
                continue;
            }
            $value = 'custom:' . $name;
            $enabled = !empty($c['is_active']);
            $port = (int) ($c['port'] ?? 0);
            if ($onlyEnabled && !$enabled && $value !== $includeValue) {
                continue;
            }
            $choices[] = [
                'value' => $value,
                'name' => $name,
                'protocol' => $protocol,
                'port' => $port > 0 ? $port : ($protocol === 'tls' ? 5061 : 5060),
                'custom' => true,
                'enabled' => $enabled,
                'label' => sprintf('%s (%s :%d)', $name, strtoupper($protocol), $port),
            ];
        }
        return $choices;
    }

    /**
     * Resolves a stored choice ('udp'|'tcp'|'tls'|'custom:<name>') into protocol + port.
     * Falls back safely to built-in UDP if an unknown or inactive custom transport is referenced.
     *
     * @return array{value: string, name: string, protocol: string, port: int, custom: bool, label: string, found: bool}
     */
    public static function resolveSipChoice(string $choice): array
    {
        $choice = trim($choice);
        if (in_array($choice, ['udp', 'tcp', 'tls'], true)) {
            foreach (self::sipChoices(false) as $item) {
                if ($item['value'] === $choice) {
                    return [
                        'value' => $item['value'],
                        'name' => $item['name'],
                        'protocol' => $item['protocol'],
                        'port' => $item['port'],
                        'custom' => false,
                        'label' => $item['label'],
                        'found' => true,
                    ];
                }
            }
        }
        if (str_starts_with($choice, 'custom:')) {
            $name = substr($choice, 7);
            foreach (self::sipChoices(true) as $item) {
                if ($item['custom'] && $item['name'] === $name) {
                    return [
                        'value' => $item['value'],
                        'name' => $item['name'],
                        'protocol' => $item['protocol'],
                        'port' => $item['port'],
                        'custom' => true,
                        'label' => $item['label'],
                        'found' => true,
                    ];
                }
            }
        }
        $udp = self::sipChoices(false)[0] ?? [
            'value' => 'udp', 'name' => 'transport-udp', 'protocol' => 'udp', 'port' => 5060, 'label' => 'UDP (:5060)',
        ];
        return [
            'value' => 'udp',
            'name' => (string) $udp['name'],
            'protocol' => 'udp',
            'port' => (int) $udp['port'],
            'custom' => false,
            'label' => (string) $udp['label'],
            'found' => false,
        ];
    }

    /** Whether $choice is a valid desk-phone SIP transport choice. */
    public static function isValidSipChoice(string $choice, bool $allowEmpty = false): bool
    {
        $choice = trim($choice);
        if ($choice === '') {
            return $allowEmpty;
        }
        if (in_array($choice, ['udp', 'tcp', 'tls'], true)) {
            return true;
        }
        if (!str_starts_with($choice, 'custom:')) {
            return false;
        }
        $name = substr($choice, 7);
        if ($name === '') {
            return false;
        }
        $stmt = getDB()->prepare('SELECT 1 FROM pbx_transports WHERE name = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$name]);
        return $stmt->fetchColumn() !== false;
    }
}
