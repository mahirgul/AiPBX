<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/services/PortRegistry.php';
require_once dirname(__DIR__, 2) . '/src/services/FirewallService.php';
require_once dirname(__DIR__, 2) . '/src/services/ReverseProxyService.php';
require_once dirname(__DIR__, 2) . '/src/services/TransportService.php';
require_once dirname(__DIR__, 2) . '/src/services/AsteriskSettingsService.php';

/**
 * Verifies PortRegistry read-only queries, unified port collision checks,
 * and strictly lower-triangular Axiomatic Design across the network/port services.
 */
final class PortRegistryTest extends TestCase
{
    public function testRangesAndPortalPortUseConfiguredSettingsWithSafeFallbacks(): void
    {
        $db = getDB();
        $keys = ['rtp_start', 'rtp_end', 'udptl_start', 'udptl_end', 'portal_https_port'];
        $orig = [];
        foreach ($keys as $k) {
            $st = $db->prepare('SELECT setting_value FROM sys_settings WHERE setting_key = ?');
            $st->execute([$k]);
            $orig[$k] = $st->fetchColumn();
        }
        $upsert = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');

        try {
            $upsert->execute(['rtp_start', '22000']);
            $upsert->execute(['rtp_end', '24000']);
            $upsert->execute(['udptl_start', '6100']);
            $upsert->execute(['udptl_end', '6500']);
            $upsert->execute(['portal_https_port', '8444']);

            $this->assertSame([22000, 24000], PortRegistry::rtpRange());
            $this->assertSame([6100, 6500], PortRegistry::udptlRange());
            $this->assertSame([13479, 14999], PortRegistry::turnRange());
            $this->assertSame([[22000, 24000], [6100, 6500], [13479, 14999], [49152, 65535]], PortRegistry::mediaRanges());
            $this->assertSame(8444, PortRegistry::portalHttpsPort());

            // Live custom RTP and UDPTL ranges block portal HTTPS port selection.
            $this->assertFalse(PortRegistry::isPortalPortUsable(23000));
            $this->assertFalse(PortRegistry::isPortalPortUsable(6200));
            $this->assertTrue(PortRegistry::isPortalPortUsable(9443));

            // Invalid DB values fall back safely to canonical defaults.
            $upsert->execute(['rtp_start', '200']);
            $upsert->execute(['rtp_end', '100']);
            $upsert->execute(['udptl_start', '5000']);
            $upsert->execute(['udptl_end', '4000']);
            $upsert->execute(['portal_https_port', '80']);

            $this->assertSame([10000, 12999], PortRegistry::rtpRange());
            $this->assertSame([4100, 4999], PortRegistry::udptlRange());
            $this->assertSame(443, PortRegistry::portalHttpsPort());
        } finally {
            foreach ($orig as $k => $v) {
                if ($v === false) {
                    $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?')->execute([$k]);
                } else {
                    $upsert->execute([$k, (string) $v]);
                }
            }
        }
    }

    public function testSipTransportPortsAndPortalPortRejectCustomTcpAndTlsTransports(): void
    {
        $override = [
            'builtin' => [
                ['key' => 'udp', 'name' => 'transport-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => 7060, 'enabled' => true],
                ['key' => 'tcp', 'name' => 'transport-tcp', 'protocol' => 'tcp', 'bind_addr' => '0.0.0.0', 'port' => 7062, 'enabled' => true],
                ['key' => 'tls', 'name' => 'transport-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 7061, 'enabled' => false],
            ],
            'custom' => [
                ['name' => 'office-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 8445, 'is_active' => 1],
                ['name' => 'branch-udp', 'protocol' => 'udp', 'bind_addr' => '0.0.0.0', 'port' => 8446, 'is_active' => 1],
                ['name' => 'disabled-tls', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 8447, 'is_active' => 0],
            ],
        ];

        $udpPorts = array_column(PortRegistry::sipTransportPorts('udp', $override), 'port');
        $tcpPorts = array_column(PortRegistry::sipTransportPorts('tcp', $override), 'port');
        $this->assertSame([7060, 8446], $udpPorts);
        $this->assertSame([7062, 8445], $tcpPorts);

        // Active built-in TCP and custom TLS SIP transports are rejected as portal HTTPS ports.
        $this->assertFalse(PortRegistry::isPortalPortUsable(7062, $override, [10000, 12999], [4100, 4999]));
        $this->assertFalse(PortRegistry::isPortalPortUsable(8445, $override, [10000, 12999], [4100, 4999]));
        // Disabled TLS transport and unrelated port remain usable.
        $this->assertTrue(PortRegistry::isPortalPortUsable(8447, $override, [10000, 12999], [4100, 4999]));
        $this->assertTrue(PortRegistry::isPortalPortUsable(8444, $override, [10000, 12999], [4100, 4999]));
    }

    /**
     * Axiomatic Design invariant: PortRegistry is Layer 0 (zero upward dependencies),
     * FirewallService depends only downward on PortRegistry, and TransportService /
     * ReverseProxyService / AsteriskSettingsService have ZERO circular edges.
     */
    public function testPortServicesFormStrictlyLowerTriangularAcyclicDesignMatrix(): void
    {
        $servicesDir = dirname(__DIR__, 2) . '/src/services';
        $codeOf = static function (string $file): string {
            $tokens = token_get_all((string) file_get_contents($file));
            $out = '';
            foreach ($tokens as $t) {
                if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $out .= is_array($t) ? $t[1] : $t;
            }
            return $out;
        };

        $forbidden = [
            'PortRegistry.php' => ['TransportService', 'FirewallService', 'ReverseProxyService', 'AsteriskSettingsService', 'NetworkSettingsService', 'PhoneProvisionService'],
            'FirewallService.php' => ['ReverseProxyService', 'TransportService', 'AsteriskSettingsService'],
            'ReverseProxyService.php' => ['TransportService', 'AsteriskSettingsService'],
            'TransportService.php' => ['ReverseProxyService', 'AsteriskSettingsService'],
            'AsteriskSettingsService.php' => ['TransportService', 'FirewallService', 'ReverseProxyService'],
            'PhoneProvisionService.php' => ['TransportService'],
        ];

        foreach ($forbidden as $file => $disallowedRefs) {
            $src = $codeOf($servicesDir . '/' . $file);
            foreach ($disallowedRefs as $ref) {
                $this->assertStringNotContainsString(
                    $ref,
                    $src,
                    "{$file} must not depend on {$ref} (breaks lower-triangular Axiomatic Design matrix)"
                );
            }
        }
    }
}
