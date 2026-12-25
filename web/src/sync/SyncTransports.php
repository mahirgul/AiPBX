<?php
/**
 * Global PJSIP Transport Sync Module (/etc/asterisk/pbx/pjsip_transports.conf)
 * Generates global PJSIP transports (UDP, TCP, TLS, WSS, WS) reading strictly from `pjsipsettings` key-value DB table.
 */

require_once __DIR__ . '/ConfWriter.php';
require_once __DIR__ . '/../priv_helper.php';

/** Match only generated SIP transport listeners, excluding HTTP/WebSocket. */
function transportJailPorts(string $config): array
{
    preg_match_all('/^\[[^\r\n\]]+\]\r?\ntype=transport\r?\nprotocol=(?:udp|tcp|tls)\r?\nbind=[0-9a-fA-F:.\[\]]+:([0-9]{1,5})\r?$/m', $config, $matches);
    $ports = array_filter($matches[1], static fn(string $p): bool => (int) $p >= 1 && (int) $p <= 65535);
    return array_values(array_unique($ports));
}

function formatTransportBind(string $addr, int $port): string
{
    if ($addr !== '' && str_contains($addr, ':') && $addr[0] !== '[') {
        $addr = "[{$addr}]";
    }
    return "{$addr}:{$port}";
}

function syncTransportJailPorts(): void
{
    if (ASTERISK_CONF_DIR !== '/etc/asterisk' || getenv('AIPBX_NO_ASTERISK') === '1') {
        return;
    }
    $generated = ASTERISK_PBX_DIR . '/pjsip_transports.conf';
    $config = is_file($generated) ? file_get_contents($generated) : '';
    if ($config === false) {
        throw new RuntimeException('Cannot read the generated SIP transports for Fail2ban.');
    }
    $result = PrivHelper::run(['f2b', 'sync-sip-ports', implode(',', transportJailPorts($config))]);
    if (!$result['success']) {
        throw new RuntimeException('Fail2ban SIP port update failed: ' . $result['output']);
    }
}

/**
 * Normalises a stored/configured TLS method to a single Asterisk 22 PJSIP token.
 * Asterisk's transport_tls_method_handler rejects comma-separated lists such as
 * "tlsv1_2,tlsv1_3"; mapping that legacy value to "default" negotiates TLSv1.2+
 * TLSv1.3 under OpenSSL's system MinProtocol=TLSv1.2 policy.
 */
function pjsipTlsMethodValue(string $raw, string $fallback = 'tlsv1_2'): string
{
    $safeFallback = ($fallback === 'tlsv1_2,tlsv1_3')
        ? 'default'
        : (in_array($fallback, ['default', 'tlsv1_2', 'tlsv1_3'], true) ? $fallback : 'tlsv1_2');
    if (preg_match('/[\r\n]/', $raw)) {
        return $safeFallback;
    }
    $m = trim($raw);
    if ($m === 'tlsv1_2,tlsv1_3') {
        return 'default';
    }
    return in_array($m, ['default', 'tlsv1_2', 'tlsv1_3'], true) ? $m : $safeFallback;
}

/**
 * A transport the administrator added (Transports page). symmetric_transport makes Asterisk answer
 * and call a phone from the port it registered on: with two transports of a protocol it would
 * otherwise send from the first.
 *
 * @param array<string, mixed> $t row of pbx_transports
 */
function buildCustomTransport(array $t, string $localNets, string $external, string $cert, string $key, string $method): string
{
    $name = (string) preg_replace('/[^a-z0-9-]/', '', (string) $t['name']);
    $protocol = in_array($t['protocol'], ['udp', 'tcp', 'tls'], true) ? $t['protocol'] : 'udp';
    $addr = (string) preg_replace('/[^0-9a-fA-F:.]/', '', (string) $t['bind_addr']);
    $port = max(1, min(65535, (int) $t['port']));
    $bind = formatTransportBind($addr, $port);
    $conf = "[{$name}]\ntype=transport\nprotocol={$protocol}\nbind={$bind}\nsymmetric_transport=yes\n";
    if ($protocol === 'tls') {
        $effectiveMethod = pjsipTlsMethodValue((string) ($t['tls_method'] ?? ''), $method);
        $conf .= ($cert !== '' ? "cert_file={$cert}\n" : '') . ($key !== '' ? "priv_key_file={$key}\n" : '') . "method={$effectiveMethod}\n";
        if (is_file('/etc/ssl/certs/ca-certificates.crt')) {
            $conf .= "ca_list_file=/etc/ssl/certs/ca-certificates.crt\n";
        }
        if (!empty($t['verify_server'])) {
            $conf .= "verify_server=yes\n";
        }
    }
    $own = (string) preg_replace('/[^A-Za-z0-9.-]/', '', (string) $t['external_address']);
    $conf .= $localNets;
    $conf .= $own !== '' ? "external_media_address={$own}\nexternal_signaling_address={$own}\n" : $external;
    return $conf . "\n";
}

function syncTransports() {
    return withSyncLock('transports', '__syncTransportsBody');
}

function __syncTransportsBody() {
    $db = getDB();

    // Fetch settings map from pjsipsettings DB table
    $stmt = $db->query("SELECT keyword, data FROM pjsipsettings");
    $settings = $stmt ? $stmt->fetchAll(PDO::FETCH_KEY_PAIR) : [];

    $cleanAddr = static fn(string $v): string => preg_replace('/[^0-9a-fA-F:.\[\]]/', '', trim($v)) ?? '';
    $cleanPort = static function ($v): string {
        $p = (int)$v;
        return ($p >= 1 && $p <= 65535) ? (string)$p : '';
    };

    $bind_udp = $cleanAddr((string)($settings['bindaddr'] ?? ''));
    $bind_udp_port = $cleanPort($settings['bindport'] ?? '');

    $tcp_enabled = !empty($settings['tcp_enabled']) && $settings['tcp_enabled'] !== '0' && strtolower($settings['tcp_enabled']) !== 'no';
    $bind_tcp = $cleanAddr((string)($settings['tcp_bindaddr'] ?? ''));
    $bind_tcp_port = $cleanPort($settings['tcp_bindport'] ?? '');

    $cleanFilePath = static function (string $v, bool $strictPath = false): string {
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F;]+/', '', $v));
        if ($v === '' || str_contains($v, '..')) {
            return '';
        }
        if ($strictPath && !preg_match('/^[A-Za-z0-9_.\/-]+$/D', $v)) {
            return '';
        }
        return $v;
    };

    $tls_enabled = !empty($settings['tls_enabled']) && $settings['tls_enabled'] !== '0' && strtolower($settings['tls_enabled']) !== 'no';
    $bind_tls = $cleanAddr((string)($settings['tls_bindaddr'] ?? ''));
    $bind_tls_port = $cleanPort($settings['tls_bindport'] ?? '');
    $tls_cert = $cleanFilePath((string)($settings['tls_cert_file'] ?? ''));
    $tls_priv_key = $cleanFilePath((string)($settings['tls_priv_key_file'] ?? ''));

    // The name phones are told to register against, e.g. sip-tls.example.com.
    // A transport's `domain` is the default domain PJSIP uses for URIs on that
    // transport, so a contact addressed to that name lands on the TLS transport
    // instead of whichever UDP transport happens to answer first. Empty keeps
    // the previous behaviour exactly: no domain= line at all.
    $tls_domain = preg_replace('/[^A-Za-z0-9.:_-]/', '', (string)($settings['tls_domain'] ?? '')) ?? '';

    // Asterisk 22 PJSIP accepts single method tokens (e.g. default, tlsv1_2, tlsv1_3)
    // and rejects comma-separated lists like "tlsv1_2,tlsv1_3". Legacy stored
    // "tlsv1_2,tlsv1_3" maps to "default" (TLSv1.2 + TLSv1.3 via OpenSSL MinProtocol=TLSv1.2).
    // Empty stays on tlsv1_2, the value that was hardcoded, so an upgrade cannot
    // silently change what existing phones negotiate.
    $tls_method = pjsipTlsMethodValue((string) ($settings['tls_method'] ?? ''), 'tlsv1_2');

    $wss_enabled = !isset($settings['wss_enabled']) || ($settings['wss_enabled'] !== '0' && strtolower($settings['wss_enabled']) !== 'no');
    $wss_bind = $cleanAddr((string)($settings['wss_bindaddr'] ?? ''));
    $wss_port = $cleanPort($settings['wss_bindport'] ?? '');

    $ws_enabled = !empty($settings['ws_enabled']) && $settings['ws_enabled'] !== '0' && strtolower($settings['ws_enabled']) !== 'no';
    $ws_bind = $cleanAddr((string)($settings['ws_bindaddr'] ?? ''));
    $ws_port = $cleanPort($settings['ws_bindport'] ?? '');

    $extern_ip = preg_replace('/[^a-zA-Z0-9.:_-]/', '', (string)($settings['externip_val'] ?? ''));
    // Media can leave from a different address than signaling. A name works too: Asterisk's DNS
    // manager looks it up again (dnsmgr.conf).
    $extern_media = preg_replace('/[^a-zA-Z0-9.:_-]/', '', (string)($settings['externmedia_val'] ?? ''));
    $external_lines = '';
    if (!empty($extern_ip)) {
        $external_lines = 'external_media_address=' . ($extern_media !== '' ? $extern_media : $extern_ip) . "\n"
            . "external_signaling_address={$extern_ip}\n";
    }

    // Local networks: read from the dynamic localnet_* / netmask_* records in the DB
    $local_nets = [];
    for ($i = 0; isset($settings["localnet_{$i}"]); $i++) {
        $net = trim((string) $settings["localnet_{$i}"]);
        if ($net === '' || filter_var($net, FILTER_VALIDATE_IP) === false) {
            continue;
        }
        $isV6 = str_contains($net, ':');
        $mask = isset($settings["netmask_{$i}"]) && trim((string) $settings["netmask_{$i}"]) !== ''
            ? trim((string) $settings["netmask_{$i}"])
            : ($isV6 ? '64' : '255.255.255.0');
        $maskOk = false;
        if (preg_match('/^\d{1,3}$/D', $mask)) {
            $prefixLen = (int) $mask;
            $maskOk = $prefixLen >= 0 && $prefixLen <= ($isV6 ? 128 : 32);
        } elseif (!$isV6 && filter_var($mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $maskOk = true;
        }
        if ($maskOk) {
            $local_nets[] = $net . '/' . $mask;
        }
    }

    // The networks of the server's own cards are local whether listed or not.
    require_once __DIR__ . '/../services/NetworkSettingsService.php';
    $local_nets = array_merge($local_nets, NetworkSettingsService::connectedNetworks($local_nets, NetworkSettingsService::addressList()));

    $local_net_lines = '';
    foreach ($local_nets as $ln) {
        $local_net_lines .= "local_net={$ln}\n";
    }

    $conf = "; ==========================================================\n";
    $conf .= "; Master PJSIP Transports Configuration (Auto-generated by AI PBX via pjsipsettings DB)\n";
    $conf .= "; ==========================================================\n\n";

    // The [global] and [system] sections are generated here (Roadmap 2.5):
    $user_agent = confValue(toCleanAscii(getSystemSetting('pjsip_user_agent', 'Asterisk PBX')));
    $max_forwards = max(1, min(255, intval(getSystemSetting('pjsip_max_forwards', '70'))));
    $timer_t1 = max(50, min(10000, intval(getSystemSetting('pjsip_timer_t1', '500'))));
    $timer_b = max(500, min(64000, intval(getSystemSetting('pjsip_timer_b', '32000'))));

    $conf .= "[system]\n";
    $conf .= "type=system\n";
    $conf .= "timer_t1={$timer_t1}\n";
    $conf .= "timer_b={$timer_b}\n";
    $conf .= "threadpool_initial_size=10\n";
    $conf .= "threadpool_auto_increment=5\n";
    $conf .= "threadpool_idle_timeout=60\n";
    $conf .= "threadpool_max_size=500\n\n";

    $conf .= "[global]\n";
    $conf .= "type=global\n";
    if ($user_agent !== '') {
        $conf .= "user_agent={$user_agent}\n";
    }
    $conf .= "max_forwards={$max_forwards}\n\n";

    // 1. Standard UDP Transport for Desk Phones & SIP Trunks
    if (!empty($bind_udp) && !empty($bind_udp_port)) {
        $conf .= "[transport-udp]\n";
        $conf .= "type=transport\n";
        $conf .= "protocol=udp\n";
        $conf .= "bind=" . formatTransportBind($bind_udp, (int) $bind_udp_port) . "\n";
        $conf .= $local_net_lines;
        $conf .= $external_lines;
        $conf .= "\n";
    }

    // 2. TCP Transport
    if ($tcp_enabled && !empty($bind_tcp) && !empty($bind_tcp_port)) {
        $conf .= "[transport-tcp]\n";
        $conf .= "type=transport\n";
        $conf .= "protocol=tcp\n";
        $conf .= "bind=" . formatTransportBind($bind_tcp, (int) $bind_tcp_port) . "\n";
        $conf .= $local_net_lines;
        $conf .= $external_lines;
        $conf .= "\n";
    }

    // 3. TLS Transport (Encrypted SIP)
    if ($tls_enabled && !empty($bind_tls) && !empty($bind_tls_port)) {
        $conf .= "[transport-tls]\n";
        $conf .= "type=transport\n";
        $conf .= "protocol=tls\n";
        $conf .= "bind=" . formatTransportBind($bind_tls, (int) $bind_tls_port) . "\n";
        if (!empty($tls_cert)) {
            $conf .= "cert_file={$tls_cert}\n";
        }
        if (!empty($tls_priv_key)) {
            $conf .= "priv_key_file={$tls_priv_key}\n";
        }
        if ($tls_domain !== '') {
            $conf .= "domain={$tls_domain}\n";
        }
        $tls_ca_file = $cleanFilePath((string)($settings['tls_ca_file'] ?? ''), true);
        if (!empty($tls_ca_file)) {
            $conf .= "ca_list_file={$tls_ca_file}\n";
        } elseif (is_file('/etc/ssl/certs/ca-certificates.crt')) {
            $conf .= "ca_list_file=/etc/ssl/certs/ca-certificates.crt\n";
        }
        $tls_verify_server = trim((string)($settings['tls_verify_server'] ?? ''));
        if ($tls_verify_server === 'yes' || $tls_verify_server === '1') {
            $conf .= "verify_server=yes\n";
        } elseif ($tls_verify_server === 'no' || $tls_verify_server === '0') {
            $conf .= "verify_server=no\n";
        }
        $conf .= "method={$tls_method}\n";
        $conf .= $local_net_lines;
        $conf .= $external_lines;
        $conf .= "\n";
    }

    // 4. WSS Transport for Secure WebRTC Browser Clients
    if ($wss_enabled && !empty($wss_bind) && !empty($wss_port)) {
        $conf .= "[transport-wss]\n";
        $conf .= "type=transport\n";
        $conf .= "protocol=wss\n";
        $conf .= "bind=" . formatTransportBind($wss_bind, (int) $wss_port) . "\n";
        if (!empty($tls_cert)) {
            $conf .= "cert_file={$tls_cert}\n";
        }
        if (!empty($tls_priv_key)) {
            $conf .= "priv_key_file={$tls_priv_key}\n";
        }
        $conf .= $local_net_lines;
        $conf .= $external_lines;
        $conf .= "\n";
    }

    // 5. WS Transport for Unencrypted WebRTC Clients
    if ($ws_enabled && !empty($ws_bind) && !empty($ws_port)) {
        $conf .= "[transport-ws]\n";
        $conf .= "type=transport\n";
        $conf .= "protocol=ws\n";
        $conf .= "bind=" . formatTransportBind($ws_bind, (int) $ws_port) . "\n";
        $conf .= $local_net_lines;
        $conf .= $external_lines;
        $conf .= "\n";
    }

    foreach ($db->query('SELECT * FROM pbx_transports WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $conf .= buildCustomTransport($t, $local_net_lines, $external_lines, (string) $tls_cert, (string) $tls_priv_key, $tls_method);
    }

    $ok = writeConfWithRollback("pjsip_transports.conf", $conf, function() {
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadPJSIP()], t('pending_sync.domain_transports'));
    }, t('pending_sync.domain_transports'));
    if ($ok) {
        syncTransportJailPorts();
    }
    return $ok;
}


