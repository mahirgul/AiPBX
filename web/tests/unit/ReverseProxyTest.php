<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/ReverseProxyService.php';
require_once dirname(__DIR__, 2) . '/src/services/FirewallService.php';

final class ReverseProxyTest extends TestCase
{
    private ?\Closure $previousPrivFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousPrivFake = PrivHelper::$fake;
        PrivHelper::$fake = static fn(array $args, ?string $input): array => ['success' => true, 'output' => ''];
        // Reset sys_settings for proxy keys
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'proxy_%' OR setting_key = 'portal_https_port'");
    }

    protected function tearDown(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'proxy_%' OR setting_key = 'portal_https_port'");
        PrivHelper::$fake = $this->previousPrivFake;
        parent::tearDown();
    }

    public function testUnsafeProxiesAreRejectedBeforePrivilegedApply(): void
    {
        PrivHelper::$fake = static function (): array {
            throw new \LogicException('Invalid input reached the privileged helper');
        };
        foreach (["127.0.0.1\nInclude /tmp/evil", '0.0.0.0/no', '::1/129', '127.0.0.1/33',
                  '127.0.0.1/-1', '127.0.0.1/255.255.255.0', 'fe80::1%eth0',
                  str_repeat('127.0.0.1,', 129)] as $list) {
            $result = ReverseProxyService::saveSettings(['enabled' => 1, 'trusted_proxies' => $list]);
            $this->assertFalse($result['success'], $list);
        }
        $this->assertFalse(ReverseProxyService::getSettings()['enabled']);
        $this->assertFalse(ReverseProxyService::ipInCidr('203.0.113.7', '0.0.0.0/invalid'));
    }

    public function testFailedApacheApplyDoesNotSaveNewTrust(): void
    {
        $this->assertTrue(ReverseProxyService::saveSettings(['enabled' => 1, 'trusted_proxies' => '::1'])['success']);
        PrivHelper::$fake = static function (array $args, ?string $input): array {
            self::assertSame(['proxy-https', 'apply'], $args);
            self::assertSame(['enabled' => true, 'trusted_proxies' => '0.0.0.0/0'], json_decode((string) $input, true));
            return ['success' => false, 'output' => 'Apache refused the policy'];
        };
        $this->assertFalse(ReverseProxyService::saveSettings(['enabled' => 1, 'trusted_proxies' => '0.0.0.0/0'])['success']);
        $this->assertSame('::1', ReverseProxyService::getSettings()['trusted_proxies']);
    }

    public function testExistingTransactionIsNotRolledBackByFailedSave(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->assertFalse(ReverseProxyService::saveSettings(['enabled' => 1])['success']);
            $this->assertTrue($db->inTransaction());
        } finally {
            if ($db->inTransaction()) { $db->rollBack(); }
        }
    }

    public function testPortsMatrixContainsEssentialVoipAndWebPorts(): void
    {
        $ports = ReverseProxyService::portsMatrix(
            443,
            [4100, 4999],
            [10000, 12999],
            [
                'builtin' => [
                    ['key' => 'udp', 'name' => 'transport-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => 5060, 'enabled' => true],
                    ['key' => 'tcp', 'name' => 'transport-tcp', 'protocol' => 'tcp', 'bind_addr' => '0.0.0.0', 'port' => 5060, 'enabled' => true],
                    ['key' => 'tls', 'name' => 'transport-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 5061, 'enabled' => true],
                ],
                'custom' => [],
            ]
        );
        $this->assertNotEmpty($ports);

        $byPort = [];
        foreach ($ports as $p) {
            $byPort[$p['port']] = $p;
        }

        // Essential VoIP ports must bypass HTTP reverse proxy
        $this->assertArrayHasKey('5060', $byPort);
        $this->assertTrue($byPort['5060']['bypass'], 'SIP 5060 must bypass HTTP reverse proxy');

        $this->assertArrayHasKey('5061', $byPort);
        $this->assertTrue($byPort['5061']['bypass'], 'SIP-TLS 5061 must bypass HTTP reverse proxy');

        $this->assertArrayHasKey('10000-12999', $byPort);
        $this->assertTrue($byPort['10000-12999']['bypass'], 'RTP range must bypass HTTP reverse proxy');

        // Web ports can be reverse proxied
        $this->assertArrayHasKey('80', $byPort);
        $this->assertFalse($byPort['80']['bypass'], 'HTTP 80 can be proxied');

        $this->assertArrayHasKey('443', $byPort);
        $this->assertFalse($byPort['443']['bypass'], 'HTTPS 443 can be proxied');

        // Asterisk listens on loopback only (conf/asterisk/http.conf)
        $this->assertStringContainsString('127.0.0.1', $byPort['8089']['scope']);
        $this->assertStringContainsString('127.0.0.1', $byPort['8088']['scope']);
    }

    public function testFirewallScriptGeneratorIsRemoved(): void
    {
        $this->assertFalse(
            method_exists(ReverseProxyService::class, 'generateFirewallCommands'),
            'Obsolete firewall script generator must be removed in favor of Security -> Firewall (#263)'
        );
    }

    public function testPortsMatrixReflectsConfiguredBuiltinAndCustomSipTransports(): void
    {
        $ports = ReverseProxyService::portsMatrix(
            443,
            [4200, 4699],
            [11000, 12500],
            [
                'builtin' => [
                    ['key' => 'udp', 'name' => 'transport-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => 7060, 'enabled' => true],
                    ['key' => 'tcp', 'name' => 'transport-tcp', 'protocol' => 'tcp', 'bind_addr' => '0.0.0.0', 'port' => 7060, 'enabled' => true],
                    ['key' => 'tls', 'name' => 'transport-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 5061, 'enabled' => false],
                ],
                'custom' => [
                    ['name' => 'office-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 5561, 'is_active' => 1],
                    ['name' => 'disabled-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => 6060, 'is_active' => 0],
                ],
            ]
        );

        $byPort = [];
        foreach ($ports as $p) {
            $byPort[$p['port']] = $p;
        }

        $this->assertArrayNotHasKey('5060', $byPort, 'Stale default SIP 5060 must not appear when SIP is moved to 7060');
        $this->assertArrayNotHasKey('5061', $byPort, 'Disabled built-in TLS listener must not appear');
        $this->assertArrayNotHasKey('6060', $byPort, 'Inactive custom transport must not appear');

        $this->assertArrayHasKey('7060', $byPort);
        $this->assertSame('UDP / TCP', $byPort['7060']['proto']);
        $this->assertTrue($byPort['7060']['bypass']);

        $this->assertArrayHasKey('5561', $byPort);
        $this->assertSame('TCP', $byPort['5561']['proto']);
        $this->assertStringContainsString('office-tls', $byPort['5561']['service']);
        $this->assertTrue($byPort['5561']['bypass']);

        $this->assertArrayHasKey('11000-12500', $byPort);
        $this->assertTrue($byPort['11000-12500']['bypass']);
        $this->assertArrayHasKey('4200-4699', $byPort);
        $this->assertTrue($byPort['4200-4699']['bypass']);
    }

    public function testPortsMatrixReadsLiveDbTransportsAndRtpSettings(): void
    {
        $db = getDB();
        $origBindPort = $db->query("SELECT data FROM pjsipsettings WHERE keyword = 'bindport'")->fetchColumn();
        $origTcpPort = $db->query("SELECT data FROM pjsipsettings WHERE keyword = 'tcp_bindport'")->fetchColumn();
        $origTcpEnabled = $db->query("SELECT data FROM pjsipsettings WHERE keyword = 'tcp_enabled'")->fetchColumn();
        $origRtpStart = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'rtp_start'")->fetchColumn();
        $origRtpEnd = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'rtp_end'")->fetchColumn();

        try {
            $upsertPjsip = $db->prepare('INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES (?, ?, 1, 0) ON DUPLICATE KEY UPDATE data = VALUES(data)');
            $upsertPjsip->execute(['bindport', '7060']);
            $upsertPjsip->execute(['tcp_bindport', '7060']);
            $upsertPjsip->execute(['tcp_enabled', '1']);
            $upsertSetting = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $upsertSetting->execute(['rtp_start', '10500']);
            $upsertSetting->execute(['rtp_end', '11500']);
            $db->prepare('DELETE FROM pbx_transports WHERE name = ?')->execute(['zz-rp-263']);
            $db->prepare('INSERT INTO pbx_transports (name, protocol, bind_addr, port, external_address, is_active, verify_server, tls_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(['zz-rp-263', 'tls', '0.0.0.0', 7561, '', 1, 0, null]);

            $ports = ReverseProxyService::portsMatrix();
            $byPort = [];
            foreach ($ports as $p) {
                $byPort[$p['port']] = $p;
            }

            $this->assertArrayHasKey('7060', $byPort);
            $this->assertArrayNotHasKey('5060', $byPort);
            $this->assertArrayHasKey('7561', $byPort);
            $this->assertArrayHasKey('10500-11500', $byPort);
        } finally {
            $db->prepare('DELETE FROM pbx_transports WHERE name = ?')->execute(['zz-rp-263']);
            $restorePjsip = static function (string $key, mixed $val) use ($db): void {
                if ($val === false) {
                    $db->prepare('DELETE FROM pjsipsettings WHERE keyword = ?')->execute([$key]);
                } else {
                    $db->prepare('UPDATE pjsipsettings SET data = ? WHERE keyword = ?')->execute([(string) $val, $key]);
                }
            };
            $restorePjsip('bindport', $origBindPort);
            $restorePjsip('tcp_bindport', $origTcpPort);
            $restorePjsip('tcp_enabled', $origTcpEnabled);
            $restoreSetting = static function (string $key, mixed $val) use ($db): void {
                if ($val === false) {
                    $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?')->execute([$key]);
                } else {
                    $db->prepare('UPDATE sys_settings SET setting_value = ? WHERE setting_key = ?')->execute([(string) $val, $key]);
                }
            };
            $restoreSetting('rtp_start', $origRtpStart);
            $restoreSetting('rtp_end', $origRtpEnd);
        }
    }

    public function testIpInCidrIpv4(): void
    {
        // Exact IP match
        $this->assertTrue(ReverseProxyService::ipInCidr('192.168.1.10', '192.168.1.10'));
        $this->assertFalse(ReverseProxyService::ipInCidr('192.168.1.11', '192.168.1.10'));

        // CIDR subnet matches
        $this->assertTrue(ReverseProxyService::ipInCidr('10.20.30.40', '10.0.0.0/8'));
        $this->assertTrue(ReverseProxyService::ipInCidr('172.16.5.99', '172.16.0.0/12'));
        $this->assertTrue(ReverseProxyService::ipInCidr('172.31.255.254', '172.16.0.0/12'));
        $this->assertTrue(ReverseProxyService::ipInCidr('192.168.1.254', '192.168.1.0/24'));

        // CIDR subnet non-matches
        $this->assertFalse(ReverseProxyService::ipInCidr('11.0.0.1', '10.0.0.0/8'));
        $this->assertFalse(ReverseProxyService::ipInCidr('172.32.0.1', '172.16.0.0/12'));
        $this->assertFalse(ReverseProxyService::ipInCidr('192.168.2.1', '192.168.1.0/24'));

        // Edge case: invalid CIDR or IP
        $this->assertFalse(ReverseProxyService::ipInCidr('not-an-ip', '10.0.0.0/8'));
        $this->assertFalse(ReverseProxyService::ipInCidr('10.0.0.1', 'invalid-cidr'));
    }

    public function testIpInCidrIpv6(): void
    {
        $this->assertTrue(ReverseProxyService::ipInCidr('::1', '::1'));
        $this->assertTrue(ReverseProxyService::ipInCidr('2001:db8:85a3::8a2e:370:7334', '2001:db8::/32'));
        $this->assertTrue(ReverseProxyService::ipInCidr('fd12:3456:789a:1::1', 'fd00::/8'));

        $this->assertFalse(ReverseProxyService::ipInCidr('2001:db9::1', '2001:db8::/32'));
        $this->assertFalse(ReverseProxyService::ipInCidr('fe80::1', 'fd00::/8'));

        // Cross-family mismatch
        $this->assertFalse(ReverseProxyService::ipInCidr('192.168.1.1', '2001:db8::/32'));
        $this->assertFalse(ReverseProxyService::ipInCidr('2001:db8::1', '192.168.1.0/24'));
    }

    public function testIsIpTrusted(): void
    {
        $trustedList = "127.0.0.1, ::1\n10.0.0.0/8 192.168.0.0/16";

        $this->assertTrue(ReverseProxyService::isIpTrusted('127.0.0.1', $trustedList));
        $this->assertTrue(ReverseProxyService::isIpTrusted('::1', $trustedList));
        $this->assertTrue(ReverseProxyService::isIpTrusted('::1', '0:0:0:0:0:0:0:1'));
        $this->assertFalse(ReverseProxyService::isIpTrusted('invalid', 'invalid'));
        $this->assertTrue(ReverseProxyService::isIpTrusted('10.5.9.1', $trustedList));
        $this->assertTrue(ReverseProxyService::ipInCidr('192.168.10.50', '192.168.0.0/16'));

        $this->assertFalse(ReverseProxyService::isIpTrusted('203.0.113.195', $trustedList));
        $this->assertFalse(ReverseProxyService::isIpTrusted('8.8.8.8', $trustedList));
    }

    public function testResolveClientIpWhenDisabled(): void
    {
        // Reverse proxy disabled by default
        $server = [
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
            'HTTP_X_REAL_IP' => '5.6.7.8',
        ];

        $resolved = ReverseProxyService::resolveClientIp('203.0.113.50', $server);
        $this->assertSame('203.0.113.50', $resolved, 'Must ignore X-Forwarded headers when proxy mode is disabled');
    }

    public function testResolveClientIpWithUntrustedRemote(): void
    {
        // Enable reverse proxy mode with trusted proxies: 127.0.0.1, 10.0.0.0/8
        ReverseProxyService::saveSettings([
            'enabled' => 1,
            'trusted_proxies' => '127.0.0.1, 10.0.0.0/8',
            'external_fqdn' => 'pbx.example.com',
        ]);

        // Attacker connects directly from 198.51.100.99 and fakes headers
        $server = [
            'REMOTE_ADDR' => '198.51.100.99',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.5, 127.0.0.1',
            'HTTP_X_REAL_IP' => '127.0.0.1',
        ];

        $resolved = ReverseProxyService::resolveClientIp('198.51.100.99', $server);
        $this->assertSame('198.51.100.99', $resolved, 'Must NEVER trust headers from untrusted immediate connections');
    }

    public function testResolveClientIpWithTrustedProxyChain(): void
    {
        // Enable reverse proxy mode with trusted proxies
        ReverseProxyService::saveSettings([
            'enabled' => 1,
            'trusted_proxies' => '127.0.0.1, 10.0.0.0/8, 172.16.0.0/12',
            'external_fqdn' => 'pbx.example.com',
        ]);

        // Connection comes from local proxy 10.0.0.2 with real client 203.0.113.77
        $server = [
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.77, 10.0.0.2',
        ];

        $resolved = ReverseProxyService::resolveClientIp('10.0.0.2', $server);
        $this->assertSame('203.0.113.77', $resolved);

        // Fallback to X-Real-IP
        $server2 = [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_REAL_IP' => '198.51.100.33',
        ];
        $resolved2 = ReverseProxyService::resolveClientIp('127.0.0.1', $server2);
        $this->assertSame('198.51.100.33', $resolved2);
    }

    public function testSaveSettingsValidation(): void
    {
        // Valid settings save
        $res = ReverseProxyService::saveSettings([
            'enabled' => 1,
            'trusted_proxies' => '127.0.0.1, 192.168.1.0/24',
            'tls_termination' => 're_encrypt',
            'external_fqdn' => 'telecom.mycompany.org',
            'external_port' => 8443,
            'proxy_type' => 'caddy',
        ]);
        $this->assertTrue($res['success']);

        $st = ReverseProxyService::getSettings();
        $this->assertTrue($st['enabled']);
        $this->assertSame('127.0.0.1, 192.168.1.0/24', $st['trusted_proxies']);
        $this->assertSame('re_encrypt', $st['tls_termination']);
        $this->assertSame('telecom.mycompany.org', $st['external_fqdn']);
        $this->assertSame(8443, $st['external_port']);
        $this->assertSame('caddy', $st['proxy_type']);

        // Invalid FQDN rejection
        $resBad = ReverseProxyService::saveSettings([
            'external_fqdn' => 'bad domain with spaces!',
        ]);
        $this->assertFalse($resBad['success']);
    }

    public function testConfigGenerators(): void
    {
        $fqdn = 'pbx.example.com';
        $backendIp = '192.168.1.150';
        $backendPort = 80;

        // Nginx
        $nginx = ReverseProxyService::generateProxyConfig('nginx', $fqdn, $backendIp, $backendPort, 'edge');
        $this->assertStringContainsString('server_name pbx.example.com;', $nginx);
        $this->assertStringContainsString('proxy_pass http://aipbx_web_backend;', $nginx);
        $this->assertStringContainsString('proxy_set_header Upgrade $http_upgrade;', $nginx);
        $this->assertStringContainsString('proxy_set_header Connection $connection_upgrade;', $nginx);
        $this->assertStringContainsString('location /ws {', $nginx);
        $this->assertStringContainsString('proxy_read_timeout 3600s;', $nginx);

        // Caddy
        $caddy = ReverseProxyService::generateProxyConfig('caddy', $fqdn, $backendIp, $backendPort, 'edge');
        $this->assertStringContainsString('pbx.example.com {', $caddy);
        $this->assertStringContainsString('reverse_proxy http://192.168.1.150:80', $caddy);

        // Traefik
        $traefik = ReverseProxyService::generateProxyConfig('traefik', $fqdn, $backendIp, $backendPort, 'edge');
        $this->assertStringContainsString('Host(`pbx.example.com`)', $traefik);
        $this->assertStringContainsString('url: "http://192.168.1.150:80"', $traefik);

        // HAProxy
        $haproxy = ReverseProxyService::generateProxyConfig('haproxy', $fqdn, $backendIp, $backendPort, 'edge');
        $this->assertStringContainsString('frontend http_in', $haproxy);
        $this->assertStringContainsString('acl is_websocket hdr(Upgrade) -i WebSocket', $haproxy);
        $this->assertStringContainsString('server aipbx1 192.168.1.150:80', $haproxy);

        // Apache
        $apache = ReverseProxyService::generateProxyConfig('apache', $fqdn, $backendIp, $backendPort, 'edge');
        $this->assertStringContainsString('ServerName pbx.example.com', $apache);
        $this->assertStringContainsString('ProxyPass /ws ws://192.168.1.150:80/ws', $apache);
        $pluginWsLine = 'ProxyPassMatch "^/api/plugins/([a-z0-9-]+)/ws$" "ws://192.168.1.150:80/api/plugins/$1/ws"';
        $this->assertStringContainsString($pluginWsLine, $apache);
        $this->assertStringContainsString('ProxyPass / http://192.168.1.150:80/', $apache);
        $this->assertLessThan(
            strpos($apache, 'ProxyPass / http://192.168.1.150:80/'),
            strpos($apache, $pluginWsLine),
            'Plugin WebSocket ProxyPassMatch must appear before ProxyPass /'
        );
    }

    public function testNoGeneratedProxyPointsAtAsteriskWhichOnlyListensOnLoopback(): void
    {
        foreach (['nginx', 'caddy', 'traefik', 'haproxy', 'apache'] as $type) {
            foreach (['edge', 're_encrypt'] as $mode) {
                $config = ReverseProxyService::generateProxyConfig($type, 'pbx.example.com', '192.168.1.150', 443, $mode);
                $this->assertStringNotContainsString(':8089', $config, "$type $mode");
                $this->assertStringNotContainsString(':8088', $config, "$type $mode");
            }
        }
    }

    public function testOnlyHaproxyOffersReEncryptionBecauseThePortalNeedsAlpn(): void
    {
        $config = fn(string $type): string => ReverseProxyService::generateProxyConfig($type, 'pbx.example.com', '192.168.1.150', 443, 're_encrypt');
        $this->assertStringContainsString('server aipbx_ws1 192.168.1.150:443 check ssl verify none alpn http/1.1', $config('haproxy'));
        foreach (['nginx', 'caddy', 'traefik', 'apache'] as $type) {
            $this->assertStringContainsString('cannot connect to AiPBX with re-encryption', $config($type), $type);
            $this->assertStringNotContainsString('192.168.1.150', $config($type), $type);
        }
    }

    public function testIsHttpsDetection(): void
    {
        // Direct HTTPS via $_SERVER['HTTPS'] or SERVER_PORT 443
        $this->assertTrue(ReverseProxyService::isHttps(['HTTPS' => 'on', 'REMOTE_ADDR' => '198.51.100.10']));
        $this->assertTrue(ReverseProxyService::isHttps(['SERVER_PORT' => '443', 'REMOTE_ADDR' => '198.51.100.10']));
        $this->assertFalse(ReverseProxyService::isHttps(['HTTPS' => 'off', 'REMOTE_ADDR' => '198.51.100.10']));

        // X-Forwarded-Proto ignored when reverse proxy is disabled
        $this->assertFalse(ReverseProxyService::isHttps([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        // Enable reverse proxy with trusted 10.0.0.0/8
        ReverseProxyService::saveSettings([
            'enabled' => 1,
            'trusted_proxies' => '127.0.0.1, 10.0.0.0/8',
            'external_fqdn' => 'pbx.example.com',
        ]);

        // Trusted proxy sending X-Forwarded-Proto: https -> true
        $this->assertTrue(ReverseProxyService::isHttps([
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        $this->assertTrue(ReverseProxyService::isHttps([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'http, https',
        ]));
        foreach ([
            ['HTTP_X_FORWARDED_PROTO' => 'https, http'],
            ['HTTP_X_FORWARDED_PROTO' => 'http', 'HTTP_X_FORWARDED_SSL' => 'on'],
            ['HTTP_X_FORWARDED_PROTO' => 'http', 'HTTPS' => 'on'],
            ['HTTP_X_FORWARDED_SSL' => 'on'],
        ] as $headers) {
            $this->assertFalse(ReverseProxyService::isHttps($headers + ['REMOTE_ADDR' => '127.0.0.1']));
        }

        // Untrusted remote spoofing X-Forwarded-Proto: https -> false
        $this->assertFalse(ReverseProxyService::isHttps([
            'REMOTE_ADDR' => '198.51.100.77',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
    }

    public function testDefaultTrustsOnlyThisHost(): void
    {
        $this->assertSame('127.0.0.1, ::1', ReverseProxyService::DEFAULT_TRUSTED_PROXIES);
    }

    public function testProvisioningAndWidgetSeeTheRealClientBehindAProxy(): void
    {
        foreach (['ProvisionController', 'WidgetApiController'] as $c) {
            $src = (string)file_get_contents(dirname(__DIR__, 2) . "/src/controllers/{$c}.php");
            $this->assertStringContainsString('getClientIP()', $src, $c);
            $this->assertStringNotContainsString("\$_SERVER['REMOTE_ADDR']", $src, $c);
        }
    }

    public function testGenerateProxyConfigHonorsExternalPort(): void
    {
        $nginx = ReverseProxyService::generateProxyConfig('nginx', 'pbx.example.com', '10.0.0.5', 80, 'edge', 8443);
        $this->assertStringContainsString('listen 8443 ssl http2;', $nginx);
        $this->assertStringContainsString('https://pbx.example.com:8443$request_uri', $nginx);

        $caddy = ReverseProxyService::generateProxyConfig('caddy', 'pbx.example.com', '10.0.0.5', 80, 'edge', 8443);
        $this->assertStringContainsString('pbx.example.com:8443 {', $caddy);

        $traefik = ReverseProxyService::generateProxyConfig('traefik', 'pbx.example.com', '10.0.0.5', 80, 'edge', 8443);
        $this->assertStringContainsString('port: "8443"', $traefik);

        $haproxy = ReverseProxyService::generateProxyConfig('haproxy', 'pbx.example.com', '10.0.0.5', 80, 'edge', 8443);
        $this->assertStringContainsString('bind *:8443 ssl crt', $haproxy);
        $this->assertStringContainsString('acl is_aipbx hdr(host),field(1,:) -i pbx.example.com', $haproxy);
        $this->assertStringContainsString('http-request del-header X-Real-IP', $haproxy);
        $this->assertStringContainsString('http-request set-header X-Real-IP %[src]', $haproxy);
        $this->assertStringContainsString('https://pbx.example.com:8443%[url] code 301 if is_aipbx !{ ssl_fc }', $haproxy);

        $apache = ReverseProxyService::generateProxyConfig('apache', 'pbx.example.com', '10.0.0.5', 80, 'edge', 8443);
        $this->assertStringContainsString('<VirtualHost *:8443>', $apache);
        $this->assertStringContainsString('RequestHeader unset X-Real-IP', $apache);
        $this->assertStringContainsString('RequestHeader set X-Forwarded-Port "8443"', $apache);
    }

    public function testPortalPortDefaultsTo443AndRejectsServicePorts(): void
    {
        $this->assertSame(443, ReverseProxyService::getSettings()['portal_port'], 'nothing configured: 443');

        $this->assertTrue(ReverseProxyService::portalPortIsUsable(8444));
        $this->assertTrue(ReverseProxyService::portalPortIsUsable(9443));
        $this->assertTrue(ReverseProxyService::portalPortIsUsable(443));
        $this->assertFalse(ReverseProxyService::portalPortIsUsable(0));
        $this->assertFalse(ReverseProxyService::portalPortIsUsable(70000));
        foreach ([21, 22, 69, 80, 5060, 5061, 3478, 5349, 8088, 8089, 8443, 15349, 15000, 40010] as $taken) {
            $this->assertFalse(ReverseProxyService::portalPortIsUsable($taken), "port {$taken} belongs to another service");
        }
    }

    public function testPortalPortIsSavedAndAppliedToTheListener(): void
    {
        $calls = [];
        PrivHelper::$fake = static function (array $args, ?string $input) use (&$calls): array {
            $calls[] = $args;
            return ['success' => true, 'output' => ''];
        };

        $this->assertTrue(ReverseProxyService::saveSettings(['enabled' => 0, 'portal_port' => 8444])['success']);
        $this->assertSame(8444, ReverseProxyService::getSettings()['portal_port']);
        $this->assertContains(['web-port', 'apply', '8444'], $calls, 'the nginx listener is written');
        $this->assertContains(['f2b', 'sync-web-ports', '8444'], $calls, 'the fail2ban jail follows the port');

        // A save that does not mention the port keeps it.
        $calls = [];
        $this->assertTrue(ReverseProxyService::saveSettings(['enabled' => 0])['success']);
        $this->assertSame(8444, ReverseProxyService::getSettings()['portal_port']);
        $this->assertContains(['web-port', 'apply', '8444'], $calls);

        // Back to 443: the extra listener is removed again.
        $calls = [];
        $this->assertTrue(ReverseProxyService::saveSettings(['enabled' => 0, 'portal_port' => 443])['success']);
        $this->assertContains(['web-port', 'apply', '443'], $calls);
    }

    public function testPortalPortValidationHappensBeforeAnyPrivilegedCall(): void
    {
        PrivHelper::$fake = static function (): array {
            throw new \LogicException('an invalid port reached the privileged helper');
        };
        foreach ([0, 80, 8443, 5060, 10001, 40001, 99999] as $bad) {
            $res = ReverseProxyService::saveSettings(['enabled' => 0, 'portal_port' => $bad]);
            $this->assertFalse($res['success'], (string) $bad);
            $this->assertNotSame('', (string) $res['error'], 'the error is a translated message');
        }
        $this->assertSame(443, ReverseProxyService::getSettings()['portal_port']);
    }

    public function testRefusedListenerRestoresSettingsAndApachevPolicy(): void
    {
        $this->assertTrue(ReverseProxyService::saveSettings(['enabled' => 1, 'portal_port' => 443])['success']);

        $calls = [];
        PrivHelper::$fake = static function (array $args, ?string $input) use (&$calls): array {
            $calls[] = $args;
            if ($args === ['web-port', 'apply', '8444']) {
                return ['success' => false, 'output' => 'nginx: [emerg] bind() to 0.0.0.0:8444 failed'];
            }
            return ['success' => true, 'output' => ''];
        };

        $res = ReverseProxyService::saveSettings(['enabled' => 1, 'portal_port' => 8444]);
        $this->assertFalse($res['success']);
        $this->assertNotSame('', (string) $res['error'], 'the listener error is shown, not a generic one');
        $this->assertSame(443, ReverseProxyService::getSettings()['portal_port'], 'the port was not saved');
        // The privileged handler restores nginx's previous file itself when it
        // refuses a port, so the failed port is tried exactly once.
        $attempts = array_filter($calls, static fn(array $c): bool => $c === ['web-port', 'apply', '8444']);
        $this->assertCount(1, $attempts);
    }

    public function testPortsMatrixFollowsThePortalPort(): void
    {
        $ports = ReverseProxyService::portsMatrix(8444);
        $values = array_column($ports, 'port');
        $this->assertContains('8444', $values);
        $this->assertContains('443', $values, '443 stays in the matrix');
        $this->assertNotContains('8444', array_column(ReverseProxyService::portsMatrix(443), 'port'), 'default: no extra row');
    }

    public function testFirewallTreatsThePortalPortAsCritical(): void
    {
        $this->assertTrue(ReverseProxyService::saveSettings(['enabled' => 0, 'portal_port' => 8444])['success']);

        $this->assertTrue(FirewallService::isProtected('8444'), 'the portal port cannot be closed by accident');
        $this->assertTrue(FirewallService::isProtected('8400-8500'), 'a range covering it is protected too');
        $this->assertFalse(FirewallService::isProtected('9443'), 'another free port is not');
    }

    public function testPortsMatrixIncludesDynamicUdptlRange(): void
    {
        $ports = ReverseProxyService::portsMatrix(443, [4200, 4699]);
        $byPort = [];
        foreach ($ports as $p) {
            $byPort[$p['port']] = $p;
        }
        $this->assertArrayHasKey('4200-4699', $byPort);
        $this->assertTrue($byPort['4200-4699']['bypass'], 'UDPTL must bypass HTTP reverse proxy');
    }

    public function testPortalPortRejectsConfiguredCustomSipTransportAndCustomRtpUdptl(): void
    {
        $transports = [
            'builtin' => [
                ['key' => 'udp', 'name' => 'transport-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => 5060, 'enabled' => true],
            ],
            'custom' => [
                ['name' => 'corp-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 9443, 'is_active' => 1],
            ],
        ];
        $this->assertFalse(ReverseProxyService::portalPortIsUsable(9443, $transports, [21000, 22000], [6100, 6500]));
        $this->assertFalse(ReverseProxyService::portalPortIsUsable(21500, $transports, [21000, 22000], [6100, 6500]));
        $this->assertFalse(ReverseProxyService::portalPortIsUsable(6300, $transports, [21000, 22000], [6100, 6500]));
        $this->assertTrue(ReverseProxyService::portalPortIsUsable(9444, $transports, [21000, 22000], [6100, 6500]));
    }

    public function testPortalPortSyncPropagatesToSplitCardAndManagedVpnTailscaleZones(): void
    {
        $overviewText = <<<'TXT'
default public
iface eth0 public
iface eth1 aipbx-card1
iface aipbxs0 aipbx-vpn
iface aipbxc1 aipbx-vpnc
iface aipbxc2 aipbx-vpnm
iface aipbxts0 aipbx-vpntm
### zone public
public (default, active)
  target: default
  services: http https ssh
  ports: 5060/udp
  rich rules:
### zone aipbx-card1
aipbx-card1 (active)
  target: default
  services: http https ssh
  ports: 5060/udp
  rich rules:
### zone aipbx-vpn
aipbx-vpn (active)
  target: default
  services:
  ports: 80/tcp 443/tcp
  rich rules:
### zone aipbx-vpnc
aipbx-vpnc (active)
  target: default
  services:
  ports: 5060/udp
  rich rules:
### zone aipbx-vpnm
aipbx-vpnm (active)
  target: default
  services:
  ports: 22/tcp 80/tcp 443/tcp
  rich rules:
### zone aipbx-vpnt
aipbx-vpnt
  target: default
  services:
  ports: 80/tcp 443/tcp
  rich rules:
### zone aipbx-vpntm
aipbx-vpntm (active)
  target: default
  services:
  ports: 22/tcp 80/tcp 443/tcp
  rich rules:
TXT;
        $overview = FirewallService::parseOverview($overviewText);
        $zones = FirewallService::portalZones($overview);
        $this->assertSame(['public', 'aipbx-card1', 'aipbx-vpn', 'aipbx-vpnm', 'aipbx-vpnt', 'aipbx-vpntm'], $zones);
        $this->assertNotContains('aipbx-vpnc', $zones, 'unmanaged VPN client zone must not expose the portal');

        $calls = [];
        PrivHelper::$fake = static function (array $args) use (&$calls): array {
            $calls[] = $args;
            return ['success' => true, 'output' => ''];
        };

        FirewallService::syncPortalPort(9443, 8444, true, $overview);

        foreach ($zones as $z) {
            $this->assertContains(['fw', 'zone', $z, 'remove-port', '8444', 'tcp'], $calls);
            $this->assertContains(['fw', 'zone', $z, 'remove-port', '8444', 'tcp', '--permanent'], $calls);
            $this->assertContains(['fw', 'zone', $z, 'add-port', '9443', 'tcp'], $calls);
            $this->assertContains(['fw', 'zone', $z, 'add-port', '9443', 'tcp', '--permanent'], $calls);
        }
        foreach ($calls as $c) {
            $this->assertNotContains('aipbx-vpnc', $c);
        }
    }
}
