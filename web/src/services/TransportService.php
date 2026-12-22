<?php
require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/asterisk_helper.php';
require_once dirname(__DIR__) . '/asterisk_sync.php';
require_once __DIR__ . '/FirewallService.php';

/**
 * PBX → Transports: the addresses and ports Asterisk listens on for SIP.
 *
 * Built-in UDP, TCP and TLS live in pjsipsettings, as they always have. WS and WSS are shown but not
 * changed: web phones reach them through the web server. An added transport is a row of
 * pbx_transports. Asterisk keeps an open socket until it restarts (measured), so every change here
 * asks for a restart, which stays the administrator's choice because it ends calls.
 */
final class TransportService
{
    public const PROTOCOLS = ['udp', 'tcp', 'tls'];
    public const TLS_METHODS = ['', 'tlsv1_2', 'default', 'tlsv1_3'];
    public const CUSTOM_PREFIX = 'custom:';
    public const DEFAULT_PHONE_SETTING = 'provision_transport';
    private const CHANGED_SETTING = 'transports_changed_at';

    /** Ports other services of AiPBX use. Ranges of settings are checked apart. */
    private const RESERVED = [
        21, 22, 25, 53, 67, 69, 80, 123, 443, 514, 3306, 3478, 5038, 5349, 8088, 8089,
    ];

    /** Protocol => the keywords of a built-in transport in pjsipsettings. */
    private const BUILTIN = [
        'udp' => ['bindaddr', 'bindport', null],
        'tcp' => ['tcp_bindaddr', 'tcp_bindport', 'tcp_enabled'],
        'tls' => ['tls_bindaddr', 'tls_bindport', 'tls_enabled'],
    ];

    /** @return array<string, string> */
    private static function pjsipSettings(): array
    {
        return getDB()->query('SELECT keyword, data FROM pjsipsettings')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    }

    private static function isOn(?string $value): bool
    {
        return !empty($value) && strtolower($value) !== 'no';
    }

    /** @return list<array{key: string, name: string, protocol: string, bind_addr: string, port: int, enabled: bool, editable: bool}> */
    public static function builtin(): array
    {
        $s = self::pjsipSettings();
        $rows = [];
        foreach (self::BUILTIN as $protocol => [$addr, $port, $switch]) {
            $rows[] = [
                'key' => $protocol, 'name' => 'transport-' . $protocol, 'protocol' => $protocol,
                'bind_addr' => (string) ($s[$addr] ?? ''), 'port' => (int) ($s[$port] ?? 0),
                'enabled' => $switch === null || self::isOn($s[$switch] ?? null), 'editable' => true,
            ];
        }
        $wssOn = !isset($s['wss_enabled']) || self::isOn($s['wss_enabled']);
        $rows[] = ['key' => 'wss', 'name' => 'transport-wss', 'protocol' => 'wss', 'bind_addr' => (string) ($s['wss_bindaddr'] ?? ''), 'port' => (int) ($s['wss_bindport'] ?? 0), 'enabled' => $wssOn, 'editable' => false];
        $rows[] = ['key' => 'ws', 'name' => 'transport-ws', 'protocol' => 'ws', 'bind_addr' => (string) ($s['ws_bindaddr'] ?? ''), 'port' => (int) ($s['ws_bindport'] ?? 0), 'enabled' => self::isOn($s['ws_enabled'] ?? null), 'editable' => false];
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public static function custom(): array
    {
        return getDB()->query('SELECT * FROM pbx_transports ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Stored desk-phone default transport choice ('udp'|'tcp'|'tls'|'custom:<name>'). */
    public static function defaultPhoneTransport(): string
    {
        $val = trim((string) getSystemSetting(self::DEFAULT_PHONE_SETTING, 'udp'));
        return $val !== '' ? $val : 'udp';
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
        foreach (self::builtin() as $b) {
            if (!in_array($b['protocol'], self::PROTOCOLS, true)) {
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
        foreach (self::custom() as $c) {
            $name = (string) ($c['name'] ?? '');
            $protocol = (string) ($c['protocol'] ?? '');
            if ($name === '' || !in_array($protocol, self::PROTOCOLS, true)) {
                continue;
            }
            $value = self::CUSTOM_PREFIX . $name;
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
        if (in_array($choice, self::PROTOCOLS, true)) {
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
        if (str_starts_with($choice, self::CUSTOM_PREFIX)) {
            $name = substr($choice, strlen(self::CUSTOM_PREFIX));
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
        if (in_array($choice, self::PROTOCOLS, true)) {
            return true;
        }
        if (!str_starts_with($choice, self::CUSTOM_PREFIX)) {
            return false;
        }
        $name = substr($choice, strlen(self::CUSTOM_PREFIX));
        if ($name === '') {
            return false;
        }
        $stmt = getDB()->prepare('SELECT 1 FROM pbx_transports WHERE name = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$name]);
        return $stmt->fetchColumn() !== false;
    }

    /** Human-readable label for a stored transport choice (e.g. "office-tls (TLS :5561)" or "UDP (:5060)"). */
    public static function formatSipChoice(string $choice): string
    {
        $resolved = self::resolveSipChoice($choice);
        return $resolved['label'];
    }

    /**
     * Places referencing a custom transport by name (provisioning default and phone regions).
     *
     * @return list<string>
     */
    private static function customUsage(string $name): array
    {
        $ref = self::CUSTOM_PREFIX . $name;
        $used = [];
        if (self::defaultPhoneTransport() === $ref) {
            $used[] = t('phones.settings_title');
        }
        try {
            $stmt = getDB()->prepare('SELECT name FROM pbx_phone_regions WHERE transport = ? ORDER BY name');
            $stmt->execute([$ref]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $regionName) {
                $used[] = t('phones.region_title') . ': ' . (string) $regionName;
            }
        } catch (\Throwable $e) {
            // pbx_phone_regions absent in minimal test schemas.
        }
        return $used;
    }

    /** Updates stored references when a custom transport is renamed. */
    private static function propagateRename(string $oldName, string $newName): void
    {
        if ($oldName === '' || $oldName === $newName) {
            return;
        }
        $oldRef = self::CUSTOM_PREFIX . $oldName;
        $newRef = self::CUSTOM_PREFIX . $newName;
        if (self::defaultPhoneTransport() === $oldRef) {
            setSystemSetting(self::DEFAULT_PHONE_SETTING, $newRef);
        }
        try {
            getDB()->prepare('UPDATE pbx_phone_regions SET transport = ? WHERE transport = ?')->execute([$newRef, $oldRef]);
        } catch (\Throwable $e) {
            // pbx_phone_regions absent in minimal test schemas.
        }
    }

    /** Whether a transport changed since Asterisk last started. */
    public static function restartNeeded(): bool
    {
        $changed = (int) getSystemSetting(self::CHANGED_SETTING, '0');
        if ($changed === 0) {
            return false;
        }
        $uptime = self::parseUptime((string) (AsteriskHelper::execCLI('core show uptime seconds')['output'] ?? ''));
        return $uptime !== null && time() - $uptime < $changed;
    }

    /** Seconds in "System uptime: 1234", or null when Asterisk did not answer. */
    public static function parseUptime(string $output): ?int
    {
        return preg_match('/System uptime:\s*(\d+)/', $output, $m) === 1 ? (int) $m[1] : null;
    }

    /** "tcp" for a transport that holds a TCP port, "udp" otherwise. */
    public static function socketKind(string $protocol): string
    {
        return $protocol === 'udp' ? 'udp' : 'tcp';
    }

    /**
     * Why a port cannot be used, or '' when it can.
     *
     * @param list<array{name: string, protocol: string, port: int}> $others the transports it must not meet
     * @param list<array{0: int, 1: int}> $ranges port ranges in use by media
     */
    public static function portProblem(int $port, string $protocol, array $others, array $ranges): string
    {
        if ($port < 1 || $port > 65535) {
            return t('transports.err_port');
        }
        if (in_array($port, self::RESERVED, true)) {
            return sprintf(t('transports.err_port_reserved'), $port);
        }
        foreach ($ranges as [$from, $to]) {
            if ($port >= $from && $port <= $to) {
                return sprintf(t('transports.err_port_range'), $port, $from, $to);
            }
        }
        foreach ($others as $other) {
            if ((int) $other['port'] === $port && self::socketKind((string) $other['protocol']) === self::socketKind($protocol)) {
                return sprintf(t('transports.err_port_used'), $port, $other['name']);
            }
        }
        return '';
    }

    /** @return list<array{0: int, 1: int}> */
    private static function mediaRanges(): array
    {
        return [
            [(int) getSystemSetting('rtp_start', '10000'), (int) getSystemSetting('rtp_end', '12999')],
            [4100, 4999],       // T.38 (udptl.conf)
            [13479, 14999],     // coturn
            [49152, 65535],     // coturn relay
        ];
    }

    /** @return list<array{name: string, protocol: string, port: int}> every transport but the one being saved */
    private static function othersThan(string $key, int $customId): array
    {
        $others = [];
        foreach (self::builtin() as $b) {
            if ($b['key'] !== $key && $b['enabled']) {
                $others[] = ['name' => $b['name'], 'protocol' => $b['protocol'], 'port' => $b['port']];
            }
        }
        foreach (self::custom() as $c) {
            if ((int) $c['id'] !== $customId) {
                $others[] = ['name' => (string) $c['name'], 'protocol' => (string) $c['protocol'], 'port' => (int) $c['port']];
            }
        }
        return $others;
    }

    private static function checkBind(string $addr): string
    {
        $addr = trim($addr);
        if (filter_var($addr, FILTER_VALIDATE_IP) === false) {
            throw new \Exception(t('transports.err_addr'));
        }
        return $addr;
    }

    /** Changes a built-in UDP, TCP or TLS transport. */
    public static function saveBuiltin(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $key = (string) ($data['key'] ?? '');
            if (!isset(self::BUILTIN[$key])) {
                throw new \Exception(t('transports.err_missing'));
            }
            [$addrKey, $portKey, $switchKey] = self::BUILTIN[$key];
            $addr = self::checkBind((string) ($data['bind_addr'] ?? ''));
            $port = (int) ($data['port'] ?? 0);
            $enabled = $switchKey === null || !empty($data['enabled']);
            $problem = $enabled ? self::portProblem($port, $key, self::othersThan($key, 0), self::mediaRanges()) : '';
            if ($problem !== '') {
                throw new \Exception($problem);
            }
            $db = getDB();
            $set = $db->prepare('INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES (?, ?, 1, 0) ON DUPLICATE KEY UPDATE data = VALUES(data)');
            $set->execute([$addrKey, $addr]);
            $set->execute([$portKey, (string) $port]);
            if ($switchKey !== null) {
                $set->execute([$switchKey, $enabled ? '1' : '0']);
            }
            // The Asterisk settings page and the API read the port from here.
            if ($key !== 'tcp') {
                setSystemSetting("pjsip_{$key}_port", (string) $port);
            }
            if ($enabled && !empty($data['set_default_phone'])) {
                setSystemSetting(self::DEFAULT_PHONE_SETTING, $key);
            }
            return self::afterChange("transport-{$key}", $enabled ? $port : 0, $key, 'update', (string) ($data['csrf_token'] ?? ''));
        });
    }

    /** Adds or changes a transport of the administrator's own. */
    public static function saveCustom(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $id = (int) ($data['id'] ?? 0);
            $name = trim((string) ($data['name'] ?? ''));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/D', $name) !== 1) {
                throw new \Exception(t('transports.err_name'));
            }
            $protocol = (string) ($data['protocol'] ?? '');
            if (!in_array($protocol, self::PROTOCOLS, true)) {
                throw new \Exception(t('transports.err_protocol'));
            }
            $addr = self::checkBind((string) ($data['bind_addr'] ?? ''));
            $port = (int) ($data['port'] ?? 0);
            $problem = self::portProblem($port, $protocol, self::othersThan('', $id), self::mediaRanges());
            if ($problem !== '') {
                throw new \Exception($problem);
            }
            $external = trim((string) ($data['external_address'] ?? ''));
            if ($external !== '' && preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,253}[A-Za-z0-9])?$/D', $external) !== 1) {
                throw new \Exception(t('transports.err_external'));
            }
            $active = empty($data['is_active']) ? 0 : 1;
            $verifyServer = !empty($data['verify_server']) ? 1 : 0;
            $tlsMethod = self::normalizeTlsMethod($protocol, (string) ($data['tls_method'] ?? ''));
            $taken = in_array($name, ['transport-udp', 'transport-tcp', 'transport-tls', 'transport-ws', 'transport-wss'], true);
            $db = getDB();
            $same = $db->prepare('SELECT id FROM pbx_transports WHERE name = ? AND id <> ?');
            $same->execute([$name, $id]);
            if ($taken || $same->fetchColumn() !== false) {
                throw new \Exception(t('transports.err_name_taken'));
            }
            $oldName = '';
            if ($id > 0) {
                $prev = $db->prepare('SELECT name FROM pbx_transports WHERE id = ?');
                $prev->execute([$id]);
                $oldName = (string) ($prev->fetchColumn() ?: '');
                if ($active === 0 && $oldName !== '') {
                    $used = self::customUsage($oldName);
                    if ($used !== []) {
                        throw new \Exception(sprintf(t('transports.err_in_use'), implode(', ', $used)));
                    }
                }
                $db->prepare('UPDATE pbx_transports SET name = ?, protocol = ?, bind_addr = ?, port = ?, external_address = ?, is_active = ?, verify_server = ?, tls_method = ? WHERE id = ?')
                    ->execute([$name, $protocol, $addr, $port, $external, $active, $verifyServer, $tlsMethod, $id]);
                self::propagateRename($oldName, $name);
            } else {
                $db->prepare('INSERT INTO pbx_transports (name, protocol, bind_addr, port, external_address, is_active, verify_server, tls_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$name, $protocol, $addr, $port, $external, $active, $verifyServer, $tlsMethod]);
            }
            if ($active === 1 && !empty($data['set_default_phone'])) {
                setSystemSetting(self::DEFAULT_PHONE_SETTING, self::CUSTOM_PREFIX . $name);
            }
            return self::afterChange($name, $active ? $port : 0, $protocol, $id > 0 ? 'update' : 'create', (string) ($data['csrf_token'] ?? ''));
        });
    }

    public static function deleteCustom(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $db = getDB();
            $stmt = $db->prepare('SELECT name, port FROM pbx_transports WHERE id = ?');
            $stmt->execute([(int) ($data['id'] ?? 0)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new \Exception(t('transports.err_missing'));
            }
            $used = self::customUsage((string) $row['name']);
            if ($used !== []) {
                throw new \Exception(sprintf(t('transports.err_in_use'), implode(', ', $used)));
            }
            $db->prepare('DELETE FROM pbx_transports WHERE id = ?')->execute([(int) $data['id']]);
            self::markChanged((string) $row['name'], 'delete');
            return sprintf(t('transports.deleted'), (int) $row['port']);
        });
    }

    public static function normalizeTlsMethod(string $protocol, string $method): ?string
    {
        if ($protocol !== 'tls') {
            return null;
        }
        $trimmed = trim($method);
        if ($trimmed === '') {
            return null;
        }
        if ($trimmed === 'tlsv1_2,tlsv1_3') {
            $trimmed = 'default';
        }
        if (!in_array($trimmed, ['tlsv1_2', 'default', 'tlsv1_3'], true)) {
            throw new \Exception(t('transports.err_tls_method'));
        }
        return $trimmed;
    }

    /** The new port opens in the firewall now; an old one stays open until somebody closes it. */
    private static function afterChange(string $name, int $port, string $protocol, string $action, string $csrf): string
    {
        self::markChanged($name, $action);
        $message = t('transports.saved');
        if ($port > 0 && firewalld_is_active()) {
            $open = FirewallService::addRule((string) $port, self::socketKind($protocol), '', 'all', $csrf);
            $message .= ' ' . (!empty($open['success']) ? sprintf(t('transports.firewall_opened'), "{$port}/" . self::socketKind($protocol)) : sprintf(t('transports.firewall_failed'), "{$port}/" . self::socketKind($protocol)));
        }
        return $message;
    }

    private static function markChanged(string $name, string $action): void
    {
        setSystemSetting(self::CHANGED_SETTING, (string) time());
        $uid = $_SESSION['user_id'] ?? null;
        markPendingSync('transports', 'transports', 'all', "Transport: {$name}", $action, $uid);
        if ($name === 'transport-ws') {
            // The web phone and website widget endpoints name this transport only while it is on.
            markPendingSync('extensions', 'transports', 'all', "Transport: {$name}", $action, $uid);
            markPendingSync('widgets', 'transports', 'all', "Transport: {$name}", $action, $uid);
        }
        writeAuditLog('transports', 'transport', 0, $name, $action, $uid);
    }
}
