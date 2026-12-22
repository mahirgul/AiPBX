<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/services/VpnService.php';

/** The PBX side of the VPN pages; profiles and keys are tested in scripts/test_aipbx_vpn.py. */
class VpnServiceTest extends TestCase
{
    public function testLocalNetsAddedAndTakenBack(): void
    {
        $merged = VpnService::mergeLocalNets(['192.168.1.0/24'], [], ['10.99.0.0/24']);
        $this->assertSame(['192.168.1.0/24', '10.99.0.0/24'], $merged['nets']);
        $this->assertSame(['10.99.0.0/24'], $merged['ours']);

        $merged = VpnService::mergeLocalNets($merged['nets'], $merged['ours'], []);
        $this->assertSame(['192.168.1.0/24'], $merged['nets'], 'only what the page added goes away');
    }

    public function testNetworkTheAdminCoversIsNeitherAddedNorRemoved(): void
    {
        $merged = VpnService::mergeLocalNets(['10.0.0.0/8'], [], ['10.99.0.0/24']);
        $this->assertSame(['10.0.0.0/8'], $merged['nets']);
        $this->assertSame([], $merged['ours']);
        $this->assertSame(['10.0.0.0/8'], VpnService::mergeLocalNets(['10.0.0.0/8'], $merged['ours'], [])['nets']);
    }

    public function testWantedNetsFollowTheStatus(): void
    {
        $this->assertSame([], VpnService::wantedLocalNets(['server' => ['type' => 'off', 'net' => '10.99.0.0/24'], 'tunnels' => []]));
        $this->assertSame(['10.99.0.0/24', '192.168.50.0/24'], VpnService::wantedLocalNets([
            'server' => ['type' => 'wg', 'net' => '10.99.0.0/24'],
            'tunnels' => [
                ['enabled' => true, 'routes' => ['192.168.50.0/24']],
                ['enabled' => false, 'routes' => ['192.168.51.0/24']],
            ],
        ]), 'a connection switched off carries nothing');
    }

    public function testServerFormBecomesHelperArguments(): void
    {
        $this->assertSame(['type=off'], VpnService::serverArgs(['vpn_type' => 'off', 'vpn_port' => '1']));
        $this->assertSame(['type=wg', 'port=51820', 'proto=udp', 'net=10.99.0.0/24', 'endpoint=pbx.example.com'], VpnService::serverArgs(
            ['vpn_type' => 'wg', 'vpn_port' => '51820', 'vpn_proto' => 'tcp', 'vpn_net' => ' 10.99.0.0/24 ', 'vpn_endpoint' => 'pbx.example.com']
        ), 'WireGuard is always UDP');
    }

    public function testProfileTypeComesFromTheContent(): void
    {
        $this->assertSame('wg', VpnService::detectType("# x\n[Interface]\nPrivateKey = a\n"));
        $this->assertSame('ovpn', VpnService::detectType("client\ndev tun\nremote a 1194\n"));
    }

    public function testServerFormRefusesUnknownType(): void
    {
        $this->expectException(\Exception::class);
        VpnService::serverArgs(['vpn_type' => 'tap']);
    }

    public function testServerFormRefusesControlCharacters(): void
    {
        $this->expectException(\Exception::class);
        VpnService::serverArgs(['vpn_type' => 'wg', 'vpn_port' => '51820', 'vpn_net' => "10.99.0.0/24\nx", 'vpn_endpoint' => 'a']);
    }

    public function testTailnetIsLocalWhileTailscaleIsOn(): void
    {
        $status = ['server' => ['type' => 'off'], 'tunnels' => [], 'tailscale' => ['enabled' => true, 'net' => '100.64.0.0/10']];
        $this->assertSame(['100.64.0.0/10'], VpnService::wantedLocalNets($status));
        $status['tailscale']['enabled'] = false;
        $this->assertSame([], VpnService::wantedLocalNets($status));
    }

    public function testTailnetHostsTakeOnlyOtherDevices(): void
    {
        $this->assertSame(['100.64.0.5', '100.127.1.2'], VpnService::tailnetHosts(' 100.64.0.5, 100.127.1.2 100.64.0.5', '100.64.0.2'));
        $this->assertSame([], VpnService::tailnetHosts('', ''));
        foreach (['100.64.0.2', '100.100.100.100', '100.100.100.200', '100.128.0.1', '10.0.0.1', '127.0.0.1', '100.64.0.0/10', 'host', 'fd7a:115c:a1e0::5'] as $bad) {
            try {
                VpnService::tailnetHosts($bad, '100.64.0.2');
                $this->fail("{$bad} must be refused");
            } catch (\Exception $e) {
                $this->assertStringContainsString($bad, $e->getMessage());
            }
        }
    }

    public function testWebhooksReachOnlyListedTailnetAddresses(): void
    {
        putenv('ALLOW_PRIVATE_WEBHOOKS=0');
        // A row written past the form does not open the resolver or the metadata service either.
        setSystemSetting(VpnService::TAILNET_HOSTS_KEY, '100.64.0.5,100.100.100.200,10.0.0.1');
        try {
            $this->assertSame([], WebhookService::validatedResolve('http://100.64.0.5:8080/hook'));
            foreach (['100.64.0.6', '100.100.100.200', '10.0.0.1'] as $ip) {
                try {
                    WebhookService::validateTargetUrl("http://{$ip}/hook");
                    $this->fail("{$ip} must stay blocked");
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            setSystemSetting(VpnService::TAILNET_HOSTS_KEY, '');
        }
    }

    public function testAiServerOfTheAdminMayBeInTheTailnet(): void
    {
        require_once __DIR__ . '/../../src/services/ai/AiEndpointGuard.php';
        $this->assertSame([], AiEndpointGuard::validatedResolve('http://100.64.0.5:11434', true));
        $this->expectException(\CloudAiException::class);
        AiEndpointGuard::validatedResolve('http://100.64.0.5:11434', false);
    }

    public function testTrunkInTailnetRangeBlocksTheFirstSignInAndTheKeyGoesOverStdin(): void
    {
        $_SESSION['csrf_token'] = 'ts-csrf';
        $db = getDB();
        $calls = [];
        PrivHelper::$fake = function (array $args, ?string $input) use (&$calls): array {
            $calls[] = [$args, $input];
            return ['success' => true, 'output' => $args[1] === 'status' ? '{"caps":{},"server":{"type":"off"},"tunnels":[]}' : ''];
        };
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO pbx_trunks (trunk_name, title, ip_address, is_active) VALUES ('zz_cgnat', 'zz', '100.70.1.1', 1)");
            $post = ['csrf_token' => 'ts-csrf', 'ts_key' => 'made-up-secret-for-tests', 'ts_hostname' => 'pbx'];
            $res = VpnService::connectTailscale($post);
            $this->assertFalse($res['success']);
            $this->assertStringContainsString('zz_cgnat', $res['message'] ?? $res['error'] ?? '');
            $this->assertNotContains('ts-connect', array_map(fn($c) => $c[0][1], $calls));

            $db->exec("UPDATE pbx_trunks SET is_active = 0 WHERE trunk_name = 'zz_cgnat'");
            $this->assertTrue(VpnService::connectTailscale($post)['success']);
            $connect = array_values(array_filter($calls, fn($c) => $c[0][1] === 'ts-connect'))[0];
            $this->assertStringNotContainsString('secret', implode(' ', $connect[0]));
            $this->assertStringContainsString('made-up-secret-for-tests', (string) $connect[1]);
        } finally {
            $db->rollBack();
            PrivHelper::$fake = null;
        }
    }

    /** The tab in one state of the helper. */
    private function tailscaleTab(array $state): string
    {
        PrivHelper::$fake = fn(array $args) => ['success' => true, 'output' => (string) json_encode(
            ['caps' => [], 'server' => ['type' => 'off'], 'tunnels' => [], 'tailscale' => $state]
        )];
        try {
            $ts = VpnService::status()['tailscale'];
        } finally {
            PrivHelper::$fake = null;
        }
        $csrf = 'x';
        $tsLog = null;
        $tailnetHosts = '100.64.0.5,100.64.0.6';
        $size = static fn(int $bytes): string => $bytes . ' B';
        ob_start();
        require __DIR__ . '/../../templates/views/vpn/tailscale.php';
        return (string) ob_get_clean();
    }

    public function testTailscaleTabOffersOnlyWhatTheStateAllows(): void
    {
        $html = $this->tailscaleTab(['installed' => false, 'install_error' => '<b>apt</b>']);
        $this->assertStringContainsString('name="ts_install"', $html);
        $this->assertStringContainsString('&lt;b&gt;apt', $html);
        $this->assertStringNotContainsString('name="ts_key"', $html);

        $this->assertStringNotContainsString('<form', $this->tailscaleTab(['foreign' => true, 'installed' => true]));
        $this->assertStringContainsString('id="tsInstalling"', $this->tailscaleTab(['installing' => true]));

        $html = $this->tailscaleTab(['installed' => true]);
        $this->assertStringContainsString('name="ts_connect"', $html);
        $this->assertStringNotContainsString('name="ts_logout"', $html);

        $on = ['installed' => true, 'configured' => true, 'enabled' => true, 'online' => true, 'state' => 'Running', 'hostname' => 'pbx',
            'address' => '100.64.0.2', 'peers' => [['name' => '<i>x', 'ip' => '100.64.0.5', 'os' => 'linux', 'path' => 'relay', 'relay' => 'mad', 'rx' => 1, 'tx' => 2]]];
        $html = $this->tailscaleTab($on);
        $this->assertStringContainsString('&lt;i&gt;x', $html);
        $this->assertStringContainsString('(mad)', $html);
        $this->assertStringContainsString('value="100.64.0.5, 100.64.0.6"', $html);
        $this->assertStringNotContainsString('name="ts_key"', $html, 'a sign-in that does not expire needs no new key');

        $this->assertStringContainsString('alert-warning', $this->tailscaleTab(['key_expiry' => time() + 86400] + $on));
        $html = $this->tailscaleTab(['state' => 'NeedsLogin', 'online' => false] + $on);
        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('name="ts_key"', $html);
    }

    public function testReEnablingTailscaleBlocksCgnatTrunkAndStripsOwnIp(): void
    {
        $_SESSION['csrf_token'] = 'ts-csrf';
        $db = getDB();
        $tsOn = false;
        PrivHelper::$fake = function (array $args) use (&$tsOn): array {
            if ($args[1] === 'status') {
                return ['success' => true, 'output' => (string) json_encode([
                    'caps' => [],
                    'server' => ['type' => 'off'],
                    'tunnels' => [],
                    'tailscale' => ['installed' => true, 'configured' => true, 'enabled' => $tsOn, 'address' => $tsOn ? '100.64.0.2' : ''],
                ])];
            }
            if ($args[1] === 'ts-set') {
                $tsOn = in_array('enabled=1', $args, true);
            }
            return ['success' => true, 'output' => ''];
        };
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO pbx_trunks (trunk_name, title, ip_address, is_active) VALUES ('zz_cgnat_re', 'zz', '100.70.2.2', 1)");
            $blocked = VpnService::setTailscale(['csrf_token' => 'ts-csrf', 'ts_enabled' => '1', 'ts_manage' => '0', 'ts_webhook_hosts' => '100.64.0.5']);
            $this->assertFalse($blocked['success']);
            $this->assertStringContainsString('zz_cgnat_re', $blocked['message'] ?? $blocked['error'] ?? '');

            $db->exec("UPDATE pbx_trunks SET is_active = 0 WHERE trunk_name = 'zz_cgnat_re'");
            $ok = VpnService::setTailscale(['csrf_token' => 'ts-csrf', 'ts_enabled' => '1', 'ts_manage' => '0', 'ts_webhook_hosts' => '100.64.0.2, 100.64.0.5']);
            $this->assertTrue($ok['success']);
            $this->assertSame('100.64.0.5', getSystemSetting(VpnService::TAILNET_HOSTS_KEY, ''));
        } finally {
            setSystemSetting(VpnService::TAILNET_HOSTS_KEY, '');
            $db->rollBack();
            PrivHelper::$fake = null;
        }
    }
}
