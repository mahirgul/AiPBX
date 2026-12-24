<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/AsteriskSettingsService.php';

/**
 * The TLS transport is the one phones register against when the provider
 * publishes sip-tls.<domain>. Settings that decide what it looks like:
 *
 *   tls_bindport — port Asterisk listens on for TLS (default 5061)
 *   tls_domain   — written as `domain=` so contacts and AORs addressed to that
 *                  name resolve onto THIS transport instead of whichever UDP
 *                  transport happens to answer first. Absent by default: the
 *                  generated file stays byte-identical to what shipped before.
 *   tls_method   — the negotiated method list, default tlsv1_2 so an upgrade
 *                  never silently changes what existing phones negotiate.
 *
 * SAFETY: bootstrap.php points ASTERISK_PBX_DIR at a temp directory and sets
 * AIPBX_NO_ASTERISK=1, so nothing here touches /etc/asterisk or the live
 * Asterisk.
 */
final class PjsipTransportTest extends TestCase
{
    private PDO $db;

    /** @var list<array{keyword: string, data: string, seq: int, type: int}> */
    private array $origSettings = [];

    protected function setUp(): void
    {
        $this->db = getDB();
        $stmt = $this->db->query('SELECT keyword, data, seq, type FROM pjsipsettings');
        $this->origSettings = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    protected function tearDown(): void
    {
        $this->db->exec('DELETE FROM pjsipsettings');
        if ($this->origSettings !== []) {
            $ins = $this->db->prepare('INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES (?, ?, ?, ?)');
            foreach ($this->origSettings as $row) {
                $ins->execute([$row['keyword'], $row['data'], $row['seq'], $row['type']]);
            }
        }
        // Leave pjsip_transports.conf describing the restored settings, not these.
        syncTransports();
    }

    /**
     * Generates pjsip_transports.conf with a working TLS transport plus the
     * given settings on top, and returns the file content.
     *
     * @param array<string, string|null> $settings null removes the row
     */
    private function generate(array $settings): string
    {
        $this->db->exec('DELETE FROM pjsipsettings');
        $ins = $this->db->prepare('INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES (?, ?, 1, 0)');
        $base = [
            'tls_enabled'       => '1',
            'tls_bindaddr'      => '0.0.0.0',
            'tls_bindport'      => '5061',
            'tls_cert_file'     => '/etc/asterisk/keys/aipbx.crt',
            'tls_priv_key_file' => '/etc/asterisk/keys/aipbx.key',
        ];
        foreach (array_merge($base, $settings) as $key => $value) {
            if ($value !== null) {
                $ins->execute([$key, $value]);
            }
        }

        $this->assertTrue(syncTransports());

        $path = ASTERISK_PBX_DIR . '/pjsip_transports.conf';
        $this->assertFileExists($path, 'the transport config was not generated');
        return (string) file_get_contents($path);
    }

    /** The text of one generated [section], without the next one. */
    private function block(string $conf, string $section): string
    {
        $start = strpos($conf, "[{$section}]\n");
        $this->assertNotFalse($start, "no [{$section}] section was generated");
        $rest = substr($conf, $start + strlen($section) + 3);
        $end = strpos($rest, "\n[");
        return $end === false ? $rest : substr($rest, 0, $end);
    }

    public function testNothingIsWrittenToTheLiveConfigDirectory(): void
    {
        $this->assertStringStartsWith(sys_get_temp_dir(), ASTERISK_PBX_DIR,
            'SAFETY: this test would write into the live /etc/asterisk');
    }

    public function testTlsDomainIsWrittenToTheTlsTransport(): void
    {
        $conf = $this->generate(['tls_domain' => 'sip-tls.example.test']);
        $tls = $this->block($conf, 'transport-tls');

        $this->assertStringContainsString('protocol=tls', $tls);
        $this->assertStringContainsString("domain=sip-tls.example.test\n", $tls,
            'domain= must sit inside [transport-tls], or a URI for that name lands on another transport');
    }

    public function testNoDomainLineWithoutTheSetting(): void
    {
        $conf = $this->generate([]);
        $tls = $this->block($conf, 'transport-tls');

        $this->assertStringNotContainsString('domain=', $tls,
            'an upgrade must not change the generated file for a box that never set tls_domain');
    }

    public function testTlsMethodDefaultsToTlsv12(): void
    {
        $conf = $this->generate([]);
        $this->assertStringContainsString("method=tlsv1_2\n", $this->block($conf, 'transport-tls'));
    }

    public function testTlsMethodIsConfigurable(): void
    {
        $conf = $this->generate(['tls_method' => 'default']);
        $this->assertStringContainsString("method=default\n", $this->block($conf, 'transport-tls'));

        $confTls13 = $this->generate(['tls_method' => 'tlsv1_3']);
        $this->assertStringContainsString("method=tlsv1_3\n", $this->block($confTls13, 'transport-tls'));

        // Legacy comma-separated DB rows map to Asterisk-valid method=default.
        $confLegacy = $this->generate(['tls_method' => 'tlsv1_2,tlsv1_3']);
        $tlsLegacy = $this->block($confLegacy, 'transport-tls');
        $this->assertStringContainsString("method=default\n", $tlsLegacy);
        $this->assertStringNotContainsString('method=tlsv1_2,tlsv1_3', $tlsLegacy);
    }

    public function testDomainAppliesToTlsOnly(): void
    {
        $conf = $this->generate([
            'bindaddr'   => '0.0.0.0',
            'bindport'   => '5060',
            'tls_domain' => 'sip-tls.example.test',
        ]);

        $this->assertStringNotContainsString('domain=', $this->block($conf, 'transport-udp'),
            'domain= on the UDP transport would pull every URI onto the wrong transport');
        $this->assertStringContainsString("domain=sip-tls.example.test\n", $this->block($conf, 'transport-tls'));
    }

    /**
     * The TLS block only exists while tls_enabled is on and bound: a domain
     * setting alone must not conjure a transport Asterisk cannot listen on.
     */
    public function testNoTlsBlockWhenTheTransportIsOff(): void
    {
        $conf = $this->generate(['tls_enabled' => '0', 'tls_domain' => 'sip-tls.example.test']);
        $this->assertStringNotContainsString('[transport-tls]', $conf);
        $this->assertStringNotContainsString('domain=sip-tls.example.test', $conf);
    }

    /**
     * A value pasted out of a document can carry a line break; the setting is
     * written straight into the config, so a break must not become a second
     * directive inside [transport-tls].
     */
    public function testADomainCannotSmuggleInASecondDirective(): void
    {
        $tls = $this->block($this->generate(['tls_domain' => "sip-tls.example.test\r\nevildirective=1"]), 'transport-tls');

        $this->assertSame(1, substr_count($tls, 'domain='), 'one domain= line, whatever was pasted');
        $this->assertDoesNotMatchRegularExpression('/^evildirective=/m', $tls);
    }

    public function testAsteriskSettingsServiceDefaultsIncludeTls(): void
    {
        $defaults = AsteriskSettingsService::defaults();
        $this->assertSame('5061', $defaults['pjsip_tls_port']);
        $this->assertSame('', $defaults['pjsip_tls_domain']);
        $this->assertSame('tlsv1_2', $defaults['pjsip_tls_method']);
        $this->assertSame('opus', $defaults['pjsip_codecs']);
        $this->assertSame('g722,alaw,ulaw,g729', $defaults['pjsip_wired_codecs']);
    }

    public function testAsteriskSettingsServiceSavesTlsSettingsAndMirrorsToPjsipSettings(): void
    {
        $post = [
            'csrf_token'       => getCSRFToken(),
            'pjsip_wss_port'   => '8089',
            'pjsip_udp_port'   => '5060',
            'pjsip_tls_port'   => '5062',
            'pjsip_tls_domain' => 'sip-tls.example.org',
            'pjsip_tls_method' => 'default',
        ];

        $res = AsteriskSettingsService::saveSettings($post);
        $this->assertTrue($res['success'], 'saveSettings failed: ' . ($res['error'] ?? ''));

        $this->assertSame('5062', getSystemSetting('pjsip_tls_port'));
        $this->assertSame('sip-tls.example.org', getSystemSetting('pjsip_tls_domain'));
        $this->assertSame('default', getSystemSetting('pjsip_tls_method'));

        $stmt = $this->db->prepare('SELECT data FROM pjsipsettings WHERE keyword = ?');
        $stmt->execute(['tls_bindport']);
        $this->assertSame('5062', $stmt->fetchColumn());

        $stmt->execute(['tls_domain']);
        $this->assertSame('sip-tls.example.org', $stmt->fetchColumn());

        $stmt->execute(['tls_method']);
        $this->assertSame('default', $stmt->fetchColumn());

        // Legacy POST payloads using "tlsv1_2,tlsv1_3" are normalised to "default".
        $legacyRes = AsteriskSettingsService::saveSettings(['pjsip_tls_method' => 'tlsv1_2,tlsv1_3'] + $post);
        $this->assertTrue($legacyRes['success'], 'legacy saveSettings failed: ' . ($legacyRes['error'] ?? ''));
        $this->assertSame('default', getSystemSetting('pjsip_tls_method'));
        $stmt->execute(['tls_method']);
        $this->assertSame('default', $stmt->fetchColumn());
    }

    public function testGeneralSaveValidatesAndStoresPjsipPortsAndAddressesTogether(): void
    {
        $this->db->beginTransaction();
        $previousPending = $_SESSION['pending_sync_marked'] ?? null;
        try {
            $before = NetworkSettingsService::serverSettings();
            $tlsPort = getSystemSetting('pjsip_tls_port', '5061');
            $newPort = $tlsPort === '5071' ? '5072' : '5071';
            $post = [
                'csrf_token' => getCSRFToken(),
                'pjsip_tls_port' => $newPort,
                'server_ip' => '192.0.2.20',
                'pjsip_external_media_ip' => '203.0.113.20',
                'pjsip_local_net' => '',
            ];

            $result = AsteriskSettingsService::saveSettings($post + ['pjsip_external_ip' => '']);
            $this->assertFalse($result['success']);
            $this->assertSame($tlsPort, getSystemSetting('pjsip_tls_port', '5061'));
            $this->assertSame($before, NetworkSettingsService::serverSettings());

            $result = AsteriskSettingsService::saveSettings($post + ['pjsip_external_ip' => 'pbx.example.test']);
            $this->assertTrue($result['success'], $result['error'] ?? '');
            $this->assertSame($newPort, getSystemSetting('pjsip_tls_port'));
            $settings = NetworkSettingsService::serverSettings();
            $this->assertSame('192.0.2.20', $settings['server_ip']);
            $this->assertSame('', $settings['pjsip_local_net']);
            $stmt = $this->db->query("SELECT keyword, data FROM pjsipsettings WHERE keyword IN ('externip_val', 'externmedia_val', 'tls_bindport', 'localnet_0')");
            $mirrored = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            $this->assertSame('pbx.example.test', $mirrored['externip_val']);
            $this->assertSame('203.0.113.20', $mirrored['externmedia_val']);
            $this->assertSame($newPort, $mirrored['tls_bindport']);
            $this->assertArrayNotHasKey('localnet_0', $mirrored);
        } finally {
            $this->db->rollBack();
            if ($previousPending === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $previousPending;
            }
        }
    }

    public function testPbxSettingsSaveWithoutPortsPreservesTransportsOwnedPorts(): void
    {
        $this->db->beginTransaction();
        $previousPending = $_SESSION['pending_sync_marked'] ?? null;
        try {
            $pj = $this->db->prepare('INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES (?, ?, 1, 0) ON DUPLICATE KEY UPDATE data = VALUES(data)');
            $pj->execute(['bindport', '5080']);
            $pj->execute(['tls_bindport', '5081']);

            $res = AsteriskSettingsService::saveSettings([
                'csrf_token' => getCSRFToken(),
                'pjsip_tls_domain' => 'pbx.example.test',
                'pjsip_tls_method' => 'tlsv1_2',
            ]);
            $this->assertTrue($res['success'], $res['error'] ?? '');

            $rows = $this->db->query("SELECT keyword, data FROM pjsipsettings WHERE keyword IN ('bindport', 'tls_bindport', 'tls_domain')")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
            $this->assertSame('5080', $rows['bindport']);
            $this->assertSame('5081', $rows['tls_bindport']);
            $this->assertSame('pbx.example.test', $rows['tls_domain']);
        } finally {
            $this->db->rollBack();
            if ($previousPending === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $previousPending;
            }
        }
    }

    public function testUdptlRangeRejectsOrderAndRtpOrTurnOverlap(): void
    {
        $this->assertNull(AsteriskSettingsService::udptlRangeError(4100, 4999, 10000, 12999));
        $this->assertNotNull(AsteriskSettingsService::udptlRangeError(5000, 5000, 10000, 12999), 'end must exceed start');
        $this->assertNotNull(AsteriskSettingsService::udptlRangeError(9500, 10050, 10000, 12999), 'overlap with RTP must be refused');
        $this->assertNotNull(AsteriskSettingsService::udptlRangeError(13400, 13600, 10000, 12999), 'overlap with coturn TURN must be refused');

        $res = AsteriskSettingsService::saveSettings([
            'csrf_token' => getCSRFToken(),
            'rtp_start' => '10000',
            'rtp_end' => '12999',
            'udptl_start' => '12500',
            'udptl_end' => '13100',
        ]);
        $this->assertFalse($res['success']);
        $this->assertStringContainsString('12500-13100', (string) ($res['error'] ?? ''));

        // Active built-in and custom UDP SIP transport ports must be refused inside RTP or UDPTL ranges.
        $udpTransports = [
            ['name' => 'transport-udp', 'port' => 5060],
            ['name' => 'branch-udp', 'port' => 11200],
        ];
        $this->assertNotNull(AsteriskSettingsService::udptlRangeError(4100, 5100, 10000, 12999, 13479, 14999, $udpTransports));
        $this->assertNotNull(AsteriskSettingsService::sipPortOverlapError(10000, 12999, $udpTransports));
        $this->assertNull(AsteriskSettingsService::sipPortOverlapError(20000, 22000, $udpTransports));

        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO pbx_transports (name, protocol, bind_addr, port, external_address, is_active, verify_server, tls_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(['zz-udp-overlap', 'udp', '0.0.0.0', 21500, '', 1, 0, null]);
            $resOverlapRtp = AsteriskSettingsService::saveSettings([
                'csrf_token' => getCSRFToken(),
                'rtp_start' => '21000',
                'rtp_end' => '22000',
                'udptl_start' => '4100',
                'udptl_end' => '4999',
            ]);
            $this->assertFalse($resOverlapRtp['success']);
            $this->assertStringContainsString('21500', (string) ($resOverlapRtp['error'] ?? ''));
            $this->assertStringContainsString('zz-udp-overlap', (string) ($resOverlapRtp['error'] ?? ''));
        } finally {
            $this->db->rollBack();
        }
    }
}
