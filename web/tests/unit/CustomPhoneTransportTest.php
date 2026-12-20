<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/services/TransportService.php';
require_once dirname(__DIR__, 2) . '/src/services/PhoneProvisionService.php';
require_once dirname(__DIR__, 2) . '/src/services/PhoneRegionService.php';

/**
 * Tests custom SIP transport selection as desk-phone default and per Phone Region,
 * automatic port resolution, NAT port override, rename propagation, and in-use guards.
 */
final class CustomPhoneTransportTest extends TestCase
{
    private const TEST_MAC = '000413cc9901';
    private const TEST_USER = 'zz_tr_user';

    private string $origDefaultTransport = 'udp';
    /** @var array<string, mixed> */
    private array $origSession = [];

    protected function setUp(): void
    {
        $this->origDefaultTransport = (string) getSystemSetting('provision_transport', 'udp');
        $this->origSession = $_SESSION;
        $_SESSION['csrf_token'] = 'test-csrf-custom-tr';
        $_SESSION['user_id'] = 1;
        $_SESSION['user_role'] = 'admin';
        SecretBox::useKey(str_repeat('t', 32));
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        setSystemSetting('provision_transport', $this->origDefaultTransport);
        SecretBox::useKey(null);
        $_SESSION = $this->origSession;
    }

    private function cleanup(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM pbx_phones WHERE mac = '" . self::TEST_MAC . "'");
        $db->exec("DELETE FROM sip WHERE id = '7981'");
        $db->exec("DELETE FROM sys_users WHERE username = '" . self::TEST_USER . "'");
        $db->exec("DELETE FROM pbx_phone_regions WHERE name LIKE 'zz_tr_%'");
        $db->exec("DELETE FROM pbx_transports WHERE name LIKE 'zz-%'");
        $db->exec("DELETE FROM sys_pending_sync WHERE domain = 'transports'");
        PhoneRegionService::resetCache();
    }

    /** @return array{phone: array<string, mixed>, user: array<string, mixed>} */
    private function makePhoneAndUser(int $regionId): array
    {
        $db = getDB();
        $db->exec("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, role, is_active)
                   VALUES ('" . self::TEST_USER . "', 'x', 'Transport Tester', '7981', 'secret123', 'user', 1)");
        $uid = (int) $db->lastInsertId();
        $encPass = SecretBox::encrypt('adm12345');
        $stmt = $db->prepare('INSERT INTO pbx_phones (mac, model, user_id, region_id, token, admin_password) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([self::TEST_MAC, 'yealink-t46u', $uid, $regionId, bin2hex(random_bytes(16)), $encPass]);
        $pid = (int) $db->lastInsertId();

        return [
            'phone' => $db->query("SELECT * FROM pbx_phones WHERE id = {$pid}")->fetch(PDO::FETCH_ASSOC),
            'user' => $db->query("SELECT * FROM sys_users WHERE id = {$uid}")->fetch(PDO::FETCH_ASSOC),
        ];
    }

    public function testCustomTransportAsGlobalDefaultResolvesProtocolAndPortAutomatically(): void
    {
        $res = TransportService::saveCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'name' => 'zz-office-tls',
            'protocol' => 'tls',
            'bind_addr' => '0.0.0.0',
            'port' => '5561',
            'is_active' => '1',
            'set_default_phone' => '1',
        ]);
        $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));
        $this->assertSame('custom:zz-office-tls', TransportService::defaultPhoneTransport());

        // Phone in default Internal region (transport='' inherits global custom default)
        $fixtures = $this->makePhoneAndUser(PhoneRegionService::defaultId());
        $ctx = PhoneProvisionService::buildContext($fixtures['phone'], $fixtures['user']);
        $this->assertSame('tls', $ctx['transport']);
        $this->assertSame(5561, $ctx['port']);

        // Updating custom transport port automatically updates provisioning context
        $id = (int) getDB()->query("SELECT id FROM pbx_transports WHERE name = 'zz-office-tls'")->fetchColumn();
        $upd = TransportService::saveCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'id' => $id,
            'name' => 'zz-office-tls',
            'protocol' => 'tls',
            'bind_addr' => '0.0.0.0',
            'port' => '5571',
            'is_active' => '1',
        ]);
        $this->assertTrue($upd['success'], (string) ($upd['error'] ?? ''));
        $ctx2 = PhoneProvisionService::buildContext($fixtures['phone'], $fixtures['user']);
        $this->assertSame('tls', $ctx2['transport']);
        $this->assertSame(5571, $ctx2['port']);
    }

    public function testRegionCustomTransportAndOptionalNatPortOverride(): void
    {
        $res = TransportService::saveCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'name' => 'zz-branch-udp',
            'protocol' => 'udp',
            'bind_addr' => '0.0.0.0',
            'port' => '5560',
            'is_active' => '1',
        ]);
        $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));

        // Create region pointing to custom:zz-branch-udp without manual sip_port
        $regSave = PhoneRegionService::save([
            'csrf_token' => 'test-csrf-custom-tr',
            'name' => 'zz_tr_branch',
            'transport' => 'custom:zz-branch-udp',
            'sip_port' => '',
        ]);
        $this->assertTrue($regSave['success'], (string) ($regSave['error'] ?? ''));
        $regionId = (int) getDB()->query("SELECT id FROM pbx_phone_regions WHERE name = 'zz_tr_branch'")->fetchColumn();

        $fixtures = $this->makePhoneAndUser($regionId);
        $ctx = PhoneProvisionService::buildContext($fixtures['phone'], $fixtures['user']);
        $this->assertSame('udp', $ctx['transport']);
        $this->assertSame(5560, $ctx['port']);

        // Explicit manual NAT port override wins while keeping custom transport protocol
        $regOverride = PhoneRegionService::save([
            'csrf_token' => 'test-csrf-custom-tr',
            'region_id' => $regionId,
            'name' => 'zz_tr_branch',
            'transport' => 'custom:zz-branch-udp',
            'sip_port' => '5599',
        ]);
        $this->assertTrue($regOverride['success'], (string) ($regOverride['error'] ?? ''));
        $ctxOverride = PhoneProvisionService::buildContext($fixtures['phone'], $fixtures['user']);
        $this->assertSame('udp', $ctxOverride['transport']);
        $this->assertSame(5599, $ctxOverride['port']);
    }

    public function testRenamePropagatesAndInUsePreventsDisableOrDelete(): void
    {
        TransportService::saveCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'name' => 'zz-ext-tcp',
            'protocol' => 'tcp',
            'bind_addr' => '0.0.0.0',
            'port' => '5562',
            'is_active' => '1',
            'set_default_phone' => '1',
        ]);
        PhoneRegionService::save([
            'csrf_token' => 'test-csrf-custom-tr',
            'name' => 'zz_tr_remote',
            'transport' => 'custom:zz-ext-tcp',
        ]);
        $id = (int) getDB()->query("SELECT id FROM pbx_transports WHERE name = 'zz-ext-tcp'")->fetchColumn();

        // Cannot disable while in use
        $dis = TransportService::saveCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'id' => $id,
            'name' => 'zz-ext-tcp',
            'protocol' => 'tcp',
            'bind_addr' => '0.0.0.0',
            'port' => '5562',
            'is_active' => '0',
        ]);
        $this->assertFalse($dis['success']);

        // Cannot delete while in use
        $del = TransportService::deleteCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'id' => $id,
        ]);
        $this->assertFalse($del['success']);

        // Renaming propagates cleanly to both default setting and region row
        $ren = TransportService::saveCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'id' => $id,
            'name' => 'zz-remote-tcp',
            'protocol' => 'tcp',
            'bind_addr' => '0.0.0.0',
            'port' => '5562',
            'is_active' => '1',
        ]);
        $this->assertTrue($ren['success'], (string) ($ren['error'] ?? ''));
        $this->assertSame('custom:zz-remote-tcp', TransportService::defaultPhoneTransport());
        $storedRegionTr = (string) getDB()->query("SELECT transport FROM pbx_phone_regions WHERE name = 'zz_tr_remote'")->fetchColumn();
        $this->assertSame('custom:zz-remote-tcp', $storedRegionTr);

        // Once references are switched back to udp, delete succeeds
        PhoneProvisionService::saveAddressSettings([
            'provision_ntp' => 'pool.ntp.org',
            'provision_allowed_networks' => '',
            'provision_transport' => 'udp',
        ]);
        $regionId = (int) getDB()->query("SELECT id FROM pbx_phone_regions WHERE name = 'zz_tr_remote'")->fetchColumn();
        PhoneRegionService::save([
            'csrf_token' => 'test-csrf-custom-tr',
            'region_id' => $regionId,
            'name' => 'zz_tr_remote',
            'transport' => '',
        ]);
        $delOk = TransportService::deleteCustom([
            'csrf_token' => 'test-csrf-custom-tr',
            'id' => $id,
        ]);
        $this->assertTrue($delOk['success'], (string) ($delOk['error'] ?? ''));
    }
}
