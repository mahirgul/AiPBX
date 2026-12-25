<?php
require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/../priv_helper.php';
require_once __DIR__ . '/NetworkSettingsService.php';
require_once __DIR__ . '/PortRegistry.php';

/**
 * Firewall (firewalld) management service
 * Runs `firewall-cmd` as root through PrivHelper (the aipbx-priv `fw`
 * subcommands) — no direct sudo call.
 */
class FirewallService {

    /**
     * These ports can NEVER be removed — closing SSH (22), the web panel
     * (80/443) or SIP signalling (5060) could lock the admin out of their own
     * access/the PBX. Protected regardless of protocol (both tcp and udp).
     */
    const PROTECTED_PORTS = ['22', '80', '443', '5060'];

    /**
     * Additionally protected ranges: the RTP audio ports — closing them cuts
     * the audio on every call (added in the 2026-08-31 audit).
     */
    const PROTECTED_RANGES = [[10000, 20000]];

    /**
     * Service-name equivalents of PROTECTED_PORTS — a rich rule can open a
     * port by firewalld service name too (`service name="ssh"`), not only by
     * number.
     */
    const PROTECTED_SERVICES = ['ssh', 'http', 'https', 'sip', 'sips'];

    /**
     * Does the given port or range ("22" or "20-30") cover a protected port/
     * range? Only exact matches used to be checked; a range rule such as
     * "20-30/tcp" could be removed although it covered SSH.
     */
    private static function coversProtectedPort(string $port): bool {
        $parts = explode('-', $port, 2);
        $from = (int) $parts[0];
        $to = isset($parts[1]) ? (int) $parts[1] : $from;
        if ($from > $to) { [$from, $to] = [$to, $from]; }

        foreach (self::PROTECTED_PORTS as $p) {
            if ((int) $p >= $from && (int) $p <= $to) return true;
        }
        foreach (self::PROTECTED_RANGES as [$rf, $rt]) {
            if ($from <= $rt && $to >= $rf) return true; // ranges overlap
        }
        [$rtpStart, $rtpEnd] = PortRegistry::rtpRange();
        if ($from <= $rtpEnd && $to >= $rtpStart) return true;
        // A configured portal HTTPS port is as critical as 443: closing it cuts
        // the connection the administrator is working through.
        $portal = self::portalPort();
        return $portal >= $from && $portal <= $to;
    }

    /** The portal's own HTTPS port; 443 when the setting cannot be read. */
    public static function portalPort(): int {
        return PortRegistry::portalHttpsPort();
    }

    /** What a plain port is for, including the configured portal port and live media/SIP ports. */
    private static function portUse(string $port): string {
        $use = self::PORT_USES[$port] ?? '';
        if ($use !== '') {
            return $use;
        }
        if ($port === (string) self::portalPort()) {
            return 'Web';
        }
        [$rtpStart, $rtpEnd] = PortRegistry::rtpRange();
        if ($port === "{$rtpStart}-{$rtpEnd}") {
            return 'RTP';
        }
        [$udptlStart, $udptlEnd] = PortRegistry::udptlRange();
        if ($port === "{$udptlStart}-{$udptlEnd}") {
            return 'T.38';
        }
        if (ctype_digit($port)) {
            $num = (int) $port;
            foreach (PortRegistry::sipTransportPorts() as $t) {
                if ($t['port'] === $num) {
                    return $t['protocol'] === 'tls' ? 'SIP TLS' : 'SIP';
                }
            }
        }
        return '';
    }

    /** Web and SSH: closing them on the card you are connected through locks you out. */
    private static function isAccessPort(string $port): bool {
        return in_array($port, self::ACCESS_PORTS, true) || $port === (string) self::portalPort();
    }

    /**
     * Returns whether the given port number, range or rich rule is protected
     * (to show a lock badge in the UI).
     */
    public static function isProtected(string $portOrRule): bool {
        if (preg_match('/port="([0-9\-]+)"/', $portOrRule, $m)) {
            return self::coversProtectedPort($m[1]);
        }
        if (preg_match('/service name="([a-zA-Z0-9_-]+)"/', $portOrRule, $m)) {
            return in_array(strtolower($m[1]), self::PROTECTED_SERVICES, true);
        }
        return self::coversProtectedPort($portOrRule);
    }

    /**
     * The same `fw` operation live (effective at once) and with --permanent
     * (survives a reload): one for now, one for later.
     */
    private static function runLiveAndPermanent(array $args): array {
        $r1 = PrivHelper::run(array_merge(['fw'], $args));
        $r2 = PrivHelper::run(array_merge(['fw'], $args, ['--permanent']));
        return [
            'success' => $r1['success'] && $r2['success'],
            'output' => trim($r1['output'] . ' ' . $r2['output']),
        ];
    }

    /**
     * Turns the current zone state (active ports + rich rules) into a
     * structured array. Parses the text output of `firewall-cmd --list-all`
     * line by line (not an official/stable API, but the format has not changed
     * across firewalld versions for a long time).
     */
    public static function getStatus(): array {
        // NOTE: read commands MUST run as root too — firewall-cmd returns
        // "Authorization failed" for a non-root user; a direct call as the
        // web user yields an EMPTY list (found in the 2026-08-31 audit; it was
        // missed because the CLI tests run as root).
        $zone_out = PrivHelper::run(['fw', 'get-default-zone'])['output'];
        $zone = trim($zone_out) ?: 'public';

        $list = PrivHelper::run(['fw', 'list-all'])['output'];

        $ports = [];
        if (preg_match('/^\s*ports:\s*(.*)$/m', $list, $m)) {
            foreach (preg_split('/\s+/', trim($m[1])) as $p) {
                if ($p === '') continue;
                [$num, $proto] = array_pad(explode('/', $p), 2, 'tcp');
                $ports[] = ['port' => $num, 'protocol' => $proto];
            }
        }

        $rich_rules = [];
        if (preg_match('/rich rules:\s*\n(.*)$/s', $list, $m)) {
            foreach (explode("\n", trim($m[1])) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                $rich_rules[] = $line;
            }
        }

        return [
            'zone' => $zone,
            'active' => (bool) firewalld_is_active(),
            'ports' => $ports,
            'rich_rules' => $rich_rules,
        ];
    }

    /** Ports of the firewalld services a zone usually holds, to show them like any other rule. */
    const SERVICE_PORTS = [
        'ssh' => ['22', 'tcp'], 'http' => ['80', 'tcp'], 'https' => ['443', 'tcp'],
        'sip' => ['5060', ''], 'sips' => ['5061', ''], 'dhcp' => ['67', 'udp'],
        'dhcpv6-client' => ['546', 'udp'], 'tftp' => ['69', 'udp'], 'ntp' => ['123', 'udp'],
    ];

    /** What a port is for, in the words of the page. Key: port or range. */
    const PORT_USES = [
        '21' => 'FTP', '22' => 'SSH', '67' => 'DHCP', '69' => 'TFTP', '80' => 'Web', '123' => 'NTP',
        '443' => 'Web', '514' => 'Syslog', '546' => 'DHCPv6', '3478' => 'TURN', '5349' => 'TURN TLS',
        '4100-4999' => 'T.38', '5060' => 'SIP', '5061' => 'SIP TLS', '10000-20000' => 'RTP',
        '40000-40049' => 'FTP', '49152-65535' => 'TURN',
    ];

    /** Web and SSH: closing them on the card you are connected through locks you out. */
    const ACCESS_PORTS = ['22', '80', '443'];

    /** Parses one zone's `--list-all` text. */
    public static function parseZone(string $list): array {
        $target = preg_match('/^\s*target:\s*(\S+)/m', $list, $m) ? $m[1] : 'default';
        $services = preg_match('/^\s*services:[ \t]*(.*)$/m', $list, $m) ? preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) : [];
        $ports = preg_match('/^\s*ports:[ \t]*(.*)$/m', $list, $m) ? preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) : [];
        $rich = [];
        if (preg_match('/rich rules:[ \t]*\n(.*)$/s', $list, $m)) {
            foreach (explode("\n", $m[1]) as $line) {
                if (trim($line) !== '') {
                    $rich[] = trim($line);
                }
            }
        }
        $rules = [];
        foreach ($services as $name) {
            [$port, $proto] = self::SERVICE_PORTS[$name] ?? ['', ''];
            $rules[] = ['kind' => 'service', 'value' => $name, 'port' => $port, 'protocol' => $proto, 'source' => '', 'use' => self::portUse($port) ?: $name];
        }
        foreach ($ports as $spec) {
            [$port, $proto] = array_pad(explode('/', $spec, 2), 2, 'tcp');
            $rules[] = ['kind' => 'port', 'value' => $spec, 'port' => $port, 'protocol' => $proto, 'source' => '', 'use' => self::portUse($port)];
        }
        foreach ($rich as $rule) {
            $plain = preg_match('/^rule family="ipv4" source address="([^"]+)" port port="([0-9-]+)" protocol="(tcp|udp)" accept$/', $rule, $m) === 1;
            $rules[] = [
                'kind' => 'rich', 'value' => $rule,
                'port' => $plain ? $m[2] : '', 'protocol' => $plain ? $m[3] : '', 'source' => $plain ? $m[1] : '',
                // Anything else (log, reject, a service...) is shown as written.
                'use' => $plain ? self::portUse($m[2]) : '', 'custom' => !$plain,
            ];
        }
        usort($rules, static fn(array $a, array $b): int => [(int) $a['port'], $a['protocol'], $a['source']] <=> [(int) $b['port'], $b['protocol'], $b['source']]);
        return ['target' => $target, 'rules' => $rules];
    }

    /**
     * Parses `fw overview`: the default zone, each interface's zone, each zone's rules.
     *
     * @return array{default: string, ifaces: array<string,string>, zones: array<string,array>}
     */
    public static function parseOverview(string $text): array {
        $default = 'public';
        $ifaces = [];
        $zones = [];
        $current = null;
        $body = '';
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^### zone (\S+)$/', $line, $m)) {
                if ($current !== null) {
                    $zones[$current] = self::parseZone($body);
                }
                $current = $m[1];
                $body = '';
            } elseif ($current !== null) {
                $body .= $line . "\n";
            } elseif (preg_match('/^default (\S+)$/', $line, $m)) {
                $default = $m[1];
            } elseif (preg_match('/^iface (\S+) (\S+)$/', $line, $m)) {
                $ifaces[$m[1]] = $m[2];
            }
        }
        if ($current !== null) {
            $zones[$current] = self::parseZone($body);
        }
        return ['default' => $default, 'ifaces' => $ifaces, 'zones' => $zones];
    }

    /**
     * Every interface with its rules, network cards first. Each rule says what removing it can do.
     *
     * @param array{default: string, ifaces: array<string,string>, zones: array<string,array>} $overview
     * @param array<string,list<string>> $ips interface => addresses
     */
    public static function buildCards(array $overview, array $ips, ?string $sessionIface): array {
        $real = [];
        $others = [];
        foreach ($overview['ifaces'] as $iface => $zone) {
            $z = $overview['zones'][$zone] ?? ['target' => 'default', 'rules' => []];
            $card = [
                'iface' => $iface, 'ips' => $ips[$iface] ?? [], 'zone' => $zone,
                'own' => $zone !== $overview['default'],
                'removable_zone' => preg_match('/^aipbx-card[0-9]+$/', $zone) === 1,
                // A zone that lets everything in (trusted) has no rules to manage.
                'open_all' => $z['target'] === 'ACCEPT',
                'rules' => $z['rules'],
            ];
            if (NetworkSettingsService::isVirtualInterface($iface)) {
                $card['virtual'] = true;
                $others[] = $card;
            } else {
                $real[] = $card;
            }
        }
        foreach ($real as $i => $card) {
            foreach ($card['rules'] as $j => $rule) {
                $real[$i]['rules'][$j]['warn'] = self::removalWarning($rule, $card, $real, $sessionIface);
            }
        }
        foreach ($others as $i => $card) {
            foreach ($card['rules'] as $j => $rule) {
                $others[$i]['rules'][$j]['warn'] = '';
            }
        }

        // Common rules: the default zone's. A card in it uses them as they are; a card with a zone of
        // its own has a copy, and shows only what differs: its own rules and the common ones it closed.
        $common = ($overview['zones'][$overview['default']] ?? ['rules' => []])['rules'];
        $commonKeys = array_map([self::class, 'ruleKey'], $common);
        foreach ($real as $i => $card) {
            $keys = array_map([self::class, 'ruleKey'], $card['rules']);
            $shares = $card['zone'] === $overview['default'] || $card['open_all'];
            $real[$i]['extra'] = $shares ? [] : array_values(array_filter($card['rules'], static fn(array $r): bool => !in_array(self::ruleKey($r), $commonKeys, true)));
            $real[$i]['closed_common'] = $shares ? [] : array_values(array_filter($common, static fn(array $r): bool => !in_array(self::ruleKey($r), $keys, true)));
        }
        foreach ($common as $j => $rule) {
            $closedOn = [];
            foreach ($real as $card) {
                if (in_array(self::ruleKey($rule), array_map([self::class, 'ruleKey'], $card['closed_common']), true)) {
                    $closedOn[] = $card['iface'];
                }
            }
            $common[$j]['closed_on'] = $closedOn;
            // Removing a common rule takes it off every card.
            $critical = ($rule['kind'] === 'service' && in_array(strtolower($rule['value']), self::PROTECTED_SERVICES, true))
                || ($rule['port'] !== '' && self::coversProtectedPort($rule['port']));
            $common[$j]['warn'] = !$critical ? '' : (self::isAccessPort($rule['port']) ? 'session' : 'last');
        }
        foreach ($others as $i => $card) {
            $others[$i]['extra'] = $card['rules'];
            $others[$i]['closed_common'] = [];
        }
        return ['cards' => array_merge($real, $others), 'common' => $common];
    }

    /** One rule, whatever zone it is in. */
    public static function ruleKey(array $rule): string {
        return $rule['kind'] . '|' . $rule['value'];
    }

    /**
     * What removing this rule can do, to say before it is removed. Nothing here stops the admin.
     * 'session': this connection may be cut. 'last': no other card offers the port.
     *
     * @param list<array> $cards the network cards, without virtual interfaces
     */
    private static function removalWarning(array $rule, array $card, array $cards, ?string $sessionIface): string {
        $critical = $rule['kind'] === 'service' && in_array(strtolower($rule['value']), self::PROTECTED_SERVICES, true);
        if (!$critical && ($rule['port'] === '' || !self::coversProtectedPort($rule['port']))) {
            return '';
        }
        if (self::isAccessPort($rule['port'])
            && ($sessionIface === null || $sessionIface === $card['iface'])) {
            return 'session';
        }
        foreach ($cards as $other) {
            // A card without an address serves nobody, whatever its rules say.
            if ($other['iface'] === $card['iface'] || $other['ips'] === []) {
                continue;
            }
            if ($other['open_all']) {
                return '';
            }
            foreach ($other['rules'] as $r) {
                if ($r['port'] === $rule['port'] && $r['protocol'] === $rule['protocol'] && $r['source'] === '') {
                    return '';
                }
            }
        }
        return 'last';
    }

    /** The interface this session reaches the server through; null when it cannot be told. */
    private static function sessionIface(): ?string {
        $ip = function_exists('getClientIP') ? getClientIP() : '';
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || str_starts_with($ip, '127.')) {
            return null;
        }
        $out = (string) @shell_exec('ip -o route get ' . escapeshellarg($ip) . ' 2>/dev/null');
        return preg_match('/\bdev (\S+)/', $out, $m) ? $m[1] : null;
    }

    /** @return array<string,int> interface => phones registered through it right now */
    private static function phonesByIface(): array {
        $out = (string) AsteriskHelper::execCLI('pjsip show contacts')['output'];
        preg_match_all('/sip:[^@\s]*@(\d+\.\d+\.\d+\.\d+)/', $out, $m);
        $by = [];
        foreach (array_count_values($m[1]) as $ip => $n) {
            if (preg_match('/\bdev (\S+)/', (string) @shell_exec('ip -o route get ' . escapeshellarg((string) $ip) . ' 2>/dev/null'), $d)) {
                $by[$d[1]] = ($by[$d[1]] ?? 0) + $n;
            }
        }
        return $by;
    }

    /** Managed VPN/Tailscale zones that expose the portal (excludes unmanaged client zone aipbx-vpnc). */
    public const PORTAL_VPN_ZONES = ['aipbx-vpn', 'aipbx-vpnm', 'aipbx-vpnt', 'aipbx-vpntm'];

    /**
     * Zones that must receive portal HTTPS port additions/removals:
     * the default zone, every split per-NIC `aipbx-cardN` zone, and every existing
     * managed VPN/Tailscale portal zone (`aipbx-vpn`, `aipbx-vpnm`, `aipbx-vpnt`, `aipbx-vpntm`).
     *
     * @param array{default: string, ifaces: array<string,string>, zones: array<string,array>}|null $overview
     * @return list<string>
     */
    public static function portalZones(?array $overview = null): array {
        if ($overview === null) {
            $res = PrivHelper::run(['fw', 'overview']);
            if (!$res['success'] || trim((string) $res['output']) === '') {
                return [];
            }
            $overview = self::parseOverview((string) $res['output']);
        }
        $zones = [];
        $default = trim($overview['default']);
        if ($default !== '') {
            $zones[] = $default;
        }
        $candidates = array_unique(array_merge(
            array_keys($overview['zones']),
            array_values($overview['ifaces'])
        ));
        foreach ($candidates as $z) {
            $z = (string) $z;
            if ($z === '' || $z === $default) {
                continue;
            }
            $zoneInfo = $overview['zones'][$z] ?? null;
            if (is_array($zoneInfo) && ($zoneInfo['target'] ?? '') === 'ACCEPT') {
                continue;
            }
            if (preg_match('/^aipbx-card[0-9]+$/', $z) === 1 || in_array($z, self::PORTAL_VPN_ZONES, true)) {
                $zones[] = $z;
            }
        }
        return array_values(array_unique($zones));
    }

    /**
     * Propagates portal HTTPS port changes across the default zone, every split
     * `aipbx-cardN` zone, and every existing managed VPN/Tailscale portal zone.
     *
     * @param array{default: string, ifaces: array<string,string>, zones: array<string,array>}|null $overview
     */
    public static function syncPortalPort(int $portalPort, int $previousPort, bool $previousPortRemovable, ?array $overview = null): void {
        $zones = self::portalZones($overview);
        if ($zones === []) {
            if ($previousPort !== $portalPort && $previousPort !== 443 && $previousPortRemovable) {
                self::runLiveAndPermanent(['remove-port', (string) $previousPort, 'tcp']);
            }
            if ($portalPort !== 443) {
                self::runLiveAndPermanent(['add-port', (string) $portalPort, 'tcp']);
            }
            return;
        }
        foreach ($zones as $zone) {
            if ($previousPort !== $portalPort && $previousPort !== 443 && $previousPortRemovable) {
                self::runLiveAndPermanent(['zone', $zone, 'remove-port', (string) $previousPort, 'tcp']);
            }
            if ($portalPort !== 443) {
                self::runLiveAndPermanent(['zone', $zone, 'add-port', (string) $portalPort, 'tcp']);
            }
        }
    }

    /** Would closing this rule on a card cut phones off? For the confirmation. */
    public static function isCallPort(string $port): bool {
        [$rtpStart, $rtpEnd] = PortRegistry::rtpRange();
        if (in_array($port, ['5060', '5061', '10000-20000', "{$rtpStart}-{$rtpEnd}"], true)) {
            return true;
        }
        if (ctype_digit($port)) {
            $num = (int) $port;
            foreach (PortRegistry::sipTransportPorts() as $t) {
                if ($t['port'] === $num) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Everything the page shows. */
    public static function overview(): array {
        $res = PrivHelper::run(['fw', 'overview']);
        $overview = self::parseOverview($res['success'] ? (string) $res['output'] : '');
        $built = self::buildCards($overview, NetworkSettingsService::interfaceAddresses(), self::sessionIface());
        $phones = self::phonesByIface();
        foreach ($built['cards'] as $i => $card) {
            $built['cards'][$i]['phones'] = $phones[$card['iface']] ?? 0;
        }
        return $built + ['active' => (bool) firewalld_is_active(), 'default_zone' => $overview['default'], 'disabled' => self::disabledRules()];
    }

    /**
     * The zone to change for this card. While it shares a zone with others (or the default one)
     * it first gets its own copy, so the change reaches this card only. With one card there is
     * nothing to separate.
     */
    private static function zoneForChange(array $state, string $iface): ?string {
        foreach ($state['cards'] as $card) {
            if ($card['iface'] !== $iface) {
                continue;
            }
            $sharers = count(array_filter($state['cards'], static fn(array $c): bool => $c['zone'] === $card['zone']));
            if ($sharers === 1 || count(array_filter($state['cards'], static fn(array $c): bool => empty($c['virtual']))) < 2) {
                return $card['zone'];
            }
            $res = PrivHelper::run(['fw', 'split', $iface]);
            $zone = trim((string) $res['output']);
            return $res['success'] && preg_match('/^aipbx-card[0-9]+$/', $zone) ? $zone : null;
        }
        return null;
    }

    /**
     * Adds a rule on one card, or on all of them ($target 'all'). With a source only that source
     * may use the port; without one it is open to everyone on that card.
     */
    public static function addRule(string $port, string $protocol, string $source, string $target, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $port = trim($port);
        $protocol = in_array($protocol, ['tcp', 'udp'], true) ? $protocol : 'tcp';
        $source = trim($source);
        if (!preg_match('/^([0-9]{1,5})(?:-([0-9]{1,5}))?$/', $port, $pm)) {
            return ['success' => false, 'error' => t('srv_fw.err_port')];
        }
        $pFrom = (int) $pm[1];
        $pTo = isset($pm[2]) ? (int) $pm[2] : $pFrom;
        if ($pFrom < 1 || $pTo > 65535 || $pFrom > $pTo) {
            return ['success' => false, 'error' => t('srv_fw.err_port')];
        }
        if ($source !== '') {
            if (!preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})(?:/(\d{1,2}))?$#', $source, $sm)) {
                return ['success' => false, 'error' => t('srv_fw.err_subnet')];
            }
            if (!filter_var($sm[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return ['success' => false, 'error' => t('srv_fw.err_ip')];
            }
            if (isset($sm[2]) && ((int) $sm[2] < 0 || (int) $sm[2] > 32)) {
                return ['success' => false, 'error' => t('srv_fw.err_subnet')];
            }
        }

        $state = self::overview();
        if ($target === 'all' || $target === 'common') {
            // The default zone too, so a card added later has the rule as well.
            $zones = [$state['default_zone']];
            foreach ($state['cards'] as $card) {
                // Not tunnels and bridges: a VPN zone opens only what the VPN needs.
                if (!$card['open_all'] && empty($card['virtual'])) {
                    $zones[] = $card['zone'];
                }
            }
            $zones = array_values(array_unique($zones));
        } else {
            $zone = self::zoneForChange($state, $target);
            if ($zone === null) {
                return ['success' => false, 'error' => t('srv_fw.err_card')];
            }
            $zones = [$zone];
        }
        $args = $source !== '' ? ['add-source-rule', $source, $port, $protocol] : ['add-port', $port, $protocol];
        foreach ($zones as $zone) {
            $res = self::runLiveAndPermanent(array_merge(['zone', $zone], $args));
            if (!$res['success']) {
                return ['success' => false, 'error' => sprintf(t('srv_fw.err_add'), $res['output'])];
            }
        }
        $what = "{$port}/{$protocol}" . ($source !== '' ? " ({$source})" : '');
        writeAuditLog(null, 'firewall', $port, "Firewall rule added on {$target}: {$what}", 'create', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => sprintf(t('srv_fw.added'), $what)];
    }

    /** Removes one rule from one card. The rule is looked up again, so the lock is the server's. */
    public static function removeRule(string $iface, string $kind, string $value, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $state = self::overview();
        if ($iface === 'common') {
            $res = self::removeEverywhere($state, $kind, $value);
            if (!$res['success']) {
                return ['success' => false, 'error' => $res['error']];
            }
            writeAuditLog(null, 'firewall', 'common', "Firewall common rule removed: {$value}", 'delete', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'message' => t('srv_fw.removed')];
        }
        $found = null;
        foreach ($state['cards'] as $card) {
            if ($card['iface'] !== $iface) {
                continue;
            }
            foreach ($card['rules'] as $rule) {
                if ($rule['kind'] === $kind && $rule['value'] === $value) {
                    $found = $rule;
                }
            }
        }
        if ($found === null) {
            return ['success' => false, 'error' => t('srv_fw.err_rule')];
        }
        if (self::wouldLockOutAdmin($state, $iface, $found)) {
            return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), t('srv_fw.err_rule'))];
        }
        $zone = self::zoneForChange($state, $iface);
        if ($zone === null) {
            return ['success' => false, 'error' => t('srv_fw.err_card')];
        }
        $args = match ($kind) {
            'service' => ['remove-service', $value],
            'port' => ['remove-port', $found['port'], $found['protocol']],
            default => ['remove-rich-rule', $value],
        };
        $res = self::runLiveAndPermanent(array_merge(['zone', $zone], $args));
        if (!$res['success']) {
            return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), $res['output'])];
        }
        writeAuditLog(null, 'firewall', $iface, "Firewall rule removed on {$iface}: {$value}", 'delete', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('srv_fw.removed')];
    }

    /** fw arguments that take $rule out of a zone, or put it in; null for a rule the page cannot rebuild. */
    private static function ruleArgs(array $rule, bool $add): ?array {
        if ($rule['kind'] === 'service') {
            return [$add ? 'add-service' : 'remove-service', $rule['value']];
        }
        if ($rule['kind'] === 'port') {
            return [$add ? 'add-port' : 'remove-port', $rule['port'], $rule['protocol']];
        }
        if (!$add) {
            return ['remove-rich-rule', $rule['value']];
        }
        return empty($rule['custom']) && $rule['source'] !== '' ? ['add-source-rule', $rule['source'], $rule['port'], $rule['protocol']] : null;
    }

    /** Zones that hold common rules: the default one and every network card's own copy. */
    private static function commonZones(array $state): array {
        $zones = [$state['default_zone']];
        foreach ($state['cards'] as $card) {
            if (!$card['open_all'] && empty($card['virtual'])) {
                $zones[] = $card['zone'];
            }
        }
        return array_values(array_unique($zones));
    }

    /** The rule as the page shows it, looked up again on the server. */
    private static function findRule(array $state, string $scope, string $kind, string $value): ?array {
        $rules = $scope === 'common' ? $state['common'] : [];
        foreach ($state['cards'] as $card) {
            if ($card['iface'] === $scope) {
                $rules = $card['rules'];
            }
        }
        foreach ($rules as $r) {
            if ($r['kind'] === $kind && $r['value'] === $value) {
                return $r;
            }
        }
        return null;
    }

    /**
     * Takes a common rule off every zone that has it.
     *
     * @return array{success: bool, error: string, zones: list<string>}
     */
    private static function removeEverywhere(array $state, string $kind, string $value): array {
        $rule = self::findRule($state, 'common', $kind, $value);
        if ($rule === null) {
            return ['success' => false, 'error' => t('srv_fw.err_rule'), 'zones' => []];
        }
        if (self::wouldLockOutAdmin($state, 'common', $rule)) {
            return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), t('srv_fw.err_rule')), 'zones' => []];
        }
        $args = self::ruleArgs($rule, false);
        $zones = [];
        foreach (self::commonZones($state) as $zone) {
            $has = $zone === $state['default_zone'];
            foreach ($state['cards'] as $card) {
                if ($card['zone'] === $zone && !in_array(self::ruleKey($rule), array_map([self::class, 'ruleKey'], $card['closed_common']), true)) {
                    $has = true;
                }
            }
            if (!$has) {
                continue;
            }
            $res = self::runLiveAndPermanent(array_merge(['zone', $zone], (array) $args));
            if (!$res['success']) {
                return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), $res['output']), 'zones' => $zones];
            }
            $zones[] = $zone;
        }
        return ['success' => true, 'error' => '', 'zones' => $zones];
    }

    /**
     * Turns a rule off (out of firewalld, kept in fw_disabled_rules) or back on, as it was. $scope is
     * 'common' (every card) or an interface.
     */
    public static function toggleRule(string $scope, string $kind, string $value, bool $on, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $db = getDB();
        if ($on) {
            $st = $db->prepare('SELECT * FROM fw_disabled_rules WHERE scope = ? AND kind = ? AND value = ?');
            $st->execute([$scope, $kind, $value]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['success' => false, 'error' => t('srv_fw.err_rule')];
            }
            $args = self::ruleArgs($row, true);
            if ($args === null) {
                return ['success' => false, 'error' => t('srv_fw.err_rule')];
            }
            $state = self::overview();
            $zones = array_filter(explode(',', (string) $row['zones']));
            if ($scope !== 'common') {
                // The card may have gone back to the common rules meanwhile.
                $zones = [];
                foreach ($state['cards'] as $card) {
                    if ($card['iface'] === $scope) {
                        $zones = [$card['zone']];
                    }
                }
            }
            foreach ($zones as $zone) {
                $res = self::runLiveAndPermanent(array_merge(['zone', $zone], $args));
                if (!$res['success'] && !str_contains($res['output'], 'ALREADY_ENABLED')) {
                    return ['success' => false, 'error' => sprintf(t('srv_fw.err_add'), $res['output'])];
                }
            }
            $db->prepare('DELETE FROM fw_disabled_rules WHERE id = ?')->execute([$row['id']]);
            writeAuditLog(null, 'firewall', $scope, "Firewall rule turned on ({$scope}): {$value}", 'update', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'message' => t('firewall.turned_on')];
        }

        $state = self::overview();
        $rule = self::findRule($state, $scope, $kind, $value);
        if ($rule === null) {
            return ['success' => false, 'error' => t('srv_fw.err_rule')];
        }
        if (self::ruleArgs($rule, true) === null) {
            return ['success' => false, 'error' => t('firewall.err_custom_toggle')];
        }
        if ($scope !== 'common' && self::wouldLockOutAdmin($state, $scope, $rule)) {
            return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), t('srv_fw.err_rule'))];
        }
        if ($scope === 'common') {
            $res = self::removeEverywhere($state, $kind, $value);
            if (!$res['success']) {
                return ['success' => false, 'error' => $res['error']];
            }
            $zones = $res['zones'];
        } else {
            $zone = self::zoneForChange($state, $scope);
            if ($zone === null) {
                return ['success' => false, 'error' => t('srv_fw.err_card')];
            }
            $res = self::runLiveAndPermanent(array_merge(['zone', $zone], (array) self::ruleArgs($rule, false)));
            if (!$res['success']) {
                return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), $res['output'])];
            }
            $zones = [$zone];
        }
        $db->prepare('INSERT INTO fw_disabled_rules (scope, zones, kind, value, port, protocol, source, disabled_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE zones = VALUES(zones), disabled_by = VALUES(disabled_by), disabled_at = NOW()')
            ->execute([$scope, implode(',', $zones), $kind, $value, $rule['port'], $rule['protocol'], $rule['source'], $_SESSION['user_id'] ?? null]);
        writeAuditLog(null, 'firewall', $scope, "Firewall rule turned off ({$scope}): {$value}", 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('firewall.turned_off')];
    }

    /** A rule turned off is deleted for good: it is only in the list. */
    public static function deleteDisabled(string $scope, string $kind, string $value, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        getDB()->prepare('DELETE FROM fw_disabled_rules WHERE scope = ? AND kind = ? AND value = ?')->execute([$scope, $kind, $value]);
        writeAuditLog(null, 'firewall', $scope, "Firewall rule deleted while off ({$scope}): {$value}", 'delete', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('srv_fw.removed')];
    }

    /**
     * A common rule closed on one card only, or opened there again.
     */
    public static function commonOnCard(string $iface, string $kind, string $value, bool $on, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $state = self::overview();
        $rule = self::findRule($state, 'common', $kind, $value);
        $args = $rule === null ? null : self::ruleArgs($rule, $on);
        if ($args === null) {
            return ['success' => false, 'error' => t('srv_fw.err_rule')];
        }
        if (!$on && self::wouldLockOutAdmin($state, $iface, $rule)) {
            return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), t('srv_fw.err_rule'))];
        }
        $zone = self::zoneForChange($state, $iface);
        if ($zone === null || $zone === $state['default_zone']) {
            return ['success' => false, 'error' => t('srv_fw.err_card')];
        }
        $res = self::runLiveAndPermanent(array_merge(['zone', $zone], $args));
        if (!$res['success']) {
            return ['success' => false, 'error' => sprintf(t($on ? 'srv_fw.err_add' : 'srv_fw.err_remove'), $res['output'])];
        }
        writeAuditLog(null, 'firewall', $iface, "Firewall common rule " . ($on ? 'opened' : 'closed') . " on {$iface}: {$value}", 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => sprintf(t($on ? 'firewall.common_opened' : 'firewall.common_closed'), $iface)];
    }

    /**
     * Prevents removing or disabling the last open SSH (22/tcp) or portal HTTPS (443 / custom
     * portal_https_port) rule across `common` or the sole remaining non-virtual interface.
     */
    private static function isAdminAccessRule(array $rule): bool {
        $kind = (string) ($rule['kind'] ?? '');
        $val = strtolower((string) ($rule['value'] ?? ''));
        $portalPort = PortRegistry::portalHttpsPort();
        if ($kind === 'service') {
            return in_array($val, ['ssh', 'https'], true);
        }
        $proto = strtolower((string) ($rule['protocol'] ?? ''));
        if ($proto !== 'tcp') {
            return false;
        }
        $portStr = (string) ($rule['port'] ?? '');
        if (!preg_match('/^(\d+)(?:-(\d+))?$/', $portStr, $m)) {
            return false;
        }
        $from = (int) $m[1];
        $to = isset($m[2]) ? (int) $m[2] : $from;
        foreach (array_unique([22, 443, $portalPort]) as $p) {
            if ($p >= $from && $p <= $to) {
                return true;
            }
        }
        return false;
    }

    private static function wouldLockOutAdmin(array $state, string $scope, array $rule): bool {
        if (!self::isAdminAccessRule($rule)) {
            return false;
        }
        if ($scope === 'common') {
            return true;
        }
        $ruleKey = self::ruleKey($rule);
        $physicalCards = array_values(array_filter(
            (array) ($state['cards'] ?? []),
            static fn(array $c): bool => empty($c['virtual'])
        ));
        if (count($physicalCards) <= 1) {
            return true;
        }
        // Allow closing on one NIC only if at least one other physical NIC still permits it.
        foreach ($physicalCards as $card) {
            if (($card['iface'] ?? '') === $scope) {
                continue;
            }
            if (!empty($card['open_all'])) {
                return false;
            }
            foreach ((array) ($card['rules'] ?? []) as $other) {
                if (self::ruleKey($other) === $ruleKey || self::isAdminAccessRule($other)) {
                    return false;
                }
            }
            $closedKeys = array_map([self::class, 'ruleKey'], (array) ($card['closed_common'] ?? []));
            foreach ((array) ($state['common'] ?? []) as $commonRule) {
                if (in_array(self::ruleKey($commonRule), $closedKeys, true)) {
                    continue;
                }
                if (self::ruleKey($commonRule) === $ruleKey) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return array<string, list<array<string, mixed>>> scope => rules turned off */
    public static function disabledRules(): array {
        $by = [];
        try {
            foreach (getDB()->query('SELECT * FROM fw_disabled_rules ORDER BY disabled_at')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $r['use'] = self::portUse($r['port']) ?: ($r['kind'] === 'service' ? $r['value'] : '');
                $by[$r['scope']][] = $r;
            }
        } catch (\PDOException $e) {
            // Before the migration ran.
        }
        return $by;
    }

    /** The card goes back to the general rules; its own rules are dropped. */
    public static function useGeneralRules(string $iface, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        foreach (self::overview()['cards'] as $card) {
            if ($card['iface'] === $iface && $card['removable_zone']) {
                $res = PrivHelper::run(['fw', 'merge', $iface]);
                if (!$res['success']) {
                    return ['success' => false, 'error' => sprintf(t('srv_fw.err_remove'), $res['output'])];
                }
                getDB()->prepare('DELETE FROM fw_disabled_rules WHERE scope = ?')->execute([$iface]);
                writeAuditLog(null, 'firewall', $iface, "Firewall: {$iface} back on the general rules", 'update', $_SESSION['user_id'] ?? null);
                return ['success' => true, 'message' => sprintf(t('firewall.general_done'), $iface)];
            }
        }
        return ['success' => false, 'error' => t('srv_fw.err_card')];
    }
}

/**
 * Is the firewalld service really active (read-only, no sudo needed).
 */
function firewalld_is_active(): bool {
    $out = shell_exec('systemctl is-active firewalld 2>&1');
    return trim((string) $out) === 'active';
}
