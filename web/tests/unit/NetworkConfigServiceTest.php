<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/NetworkConfigService.php';

final class NetworkConfigServiceTest extends TestCase
{
    public function testPrefixAndMaskConversion(): void
    {
        $this->assertSame(24, NetworkConfigService::prefixOf('255.255.255.0'));
        $this->assertSame(24, NetworkConfigService::prefixOf('24'));
        $this->assertSame(16, NetworkConfigService::prefixOf('255.255.0.0'));
        $this->assertSame(32, NetworkConfigService::prefixOf('255.255.255.255'));
        $this->assertNull(NetworkConfigService::prefixOf('255.0.255.0'));
        $this->assertNull(NetworkConfigService::prefixOf('33'));

        $this->assertSame('255.255.255.0', NetworkConfigService::maskOf(24));
        $this->assertSame('255.255.255.255', NetworkConfigService::maskOf(32));
        $this->assertSame('0.0.0.0', NetworkConfigService::maskOf(0));
    }

    public function testCurrentIpv4ForInterfaceHandlesUnknownGracefully(): void
    {
        $ifaces = [
            ['name' => 'eth0', 'addresses' => ['10.23.3.70/24']],
            ['name' => 'eth1', 'addresses' => []],
        ];
        $this->assertSame('10.23.3.70', NetworkConfigService::currentIpv4ForInterface($ifaces, 'eth0'));
        $this->assertSame('', NetworkConfigService::currentIpv4ForInterface($ifaces, 'eth1'));
        $this->assertSame('', NetworkConfigService::currentIpv4ForInterface($ifaces, 'nonexistent_nic_99'));
        $this->assertSame('', NetworkConfigService::currentIpv4ForInterface([], ''));
    }
}
