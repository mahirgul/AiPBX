<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/services/AsteriskAclService.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncPjsipAcl.php';

final class AsteriskAclServiceTest extends TestCase
{
    private PDO $db;
    private array $origSettings = [];

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $_SESSION['user_id'] = null;

        foreach (['failed_reg_acl_enabled', 'failed_reg_threshold', 'failed_reg_acl_duration_min'] as $k) {
            $val = $this->db->query("SELECT setting_value FROM sys_settings WHERE setting_key = " . $this->db->quote($k))->fetchColumn();
            $this->origSettings[$k] = $val === false ? null : (string) $val;
        }
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        foreach ($this->origSettings as $k => $v) {
            if ($v === null) {
                $this->db->prepare("DELETE FROM sys_settings WHERE setting_key = ?")->execute([$k]);
            } else {
                $this->db->prepare(
                    "INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
                )->execute([$k, $v]);
            }
        }
        @unlink(ASTERISK_PBX_DIR . '/pjsip_acl.conf');
    }

    private function cleanup(): void
    {
        $this->db->exec("DELETE FROM sys_asterisk_acl_blocks");
        $this->db->exec("DELETE FROM pjsipsettings WHERE keyword IN ('localnet_90', 'netmask_90')");
    }

    public function testParseFailedRegistrationsByIp(): void
    {
        $now = strtotime('2026-12-09 12:00:00');
        $recentTs = date('Y-m-d\TH:i:s.000O', $now - 120);
        $staleTs = date('Y-m-d\TH:i:s.000O', $now - 3600);

        $log = implode("\n", [
            "[Dec  9 11:58:00] SECURITY[123] res_security_log.c: SecurityEvent=\"InvalidPassword\",EventTV=\"{$recentTs}\",RemoteAddress=\"IPV4/UDP/203.0.113.10/5060\"",
            "[Dec  9 11:58:05] SECURITY[123] res_security_log.c: SecurityEvent=\"ChallengeResponseFailed\",EventTV=\"{$recentTs}\",RemoteAddress=\"IPV4/TCP/203.0.113.10/5060\"",
            "[Dec  9 11:58:10] SECURITY[123] res_security_log.c: SecurityEvent=\"InvalidAccountID\",EventTV=\"{$recentTs}\",RemoteAddress=\"IPV6/TLS/2001:db8::55/5061\"",
            "[Dec  9 11:58:15] SECURITY[123] res_security_log.c: SecurityEvent=\"FailedACL\",EventTV=\"{$recentTs}\",RemoteAddress=\"IPV4/WSS/198.51.100.7/44321\"",
            "[Dec  9 11:58:20] SECURITY[123] res_security_log.c: SecurityEvent=\"SuccessfulAuth\",EventTV=\"{$recentTs}\",RemoteAddress=\"IPV4/UDP/203.0.113.10/5060\"",
            "[Dec  9 10:00:00] SECURITY[123] res_security_log.c: SecurityEvent=\"InvalidPassword\",EventTV=\"{$staleTs}\",RemoteAddress=\"IPV4/UDP/203.0.113.99/5060\"",
        ]);

        $counts = AsteriskAclService::parseFailedRegistrationsByIp($log, $now - 900);
        $this->assertSame([
            '203.0.113.10' => 2,
            '2001:db8::55' => 1,
            '198.51.100.7' => 1,
        ], $counts);
    }

    public function testSafelistProtectsLoopbackLocalNetAndActiveTrunks(): void
    {
        $this->db->exec("INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES ('localnet_90', '10.20.0.0', 90, 0), ('netmask_90', '255.255.0.0', 90, 0)");
        $safelist = AsteriskAclService::safelistEntries($this->db);

        $this->assertTrue(AsteriskAclService::isSafelisted('127.0.0.1', $safelist));
        $this->assertTrue(AsteriskAclService::isSafelisted('::1', $safelist));
        $this->assertTrue(AsteriskAclService::isSafelisted('192.0.2.10', $safelist), 'active fixture trunk must be safelisted');
        $this->assertTrue(AsteriskAclService::ipMatchesCidr('10.20.5.42', '10.20.0.0/255.255.0.0'));
        $this->assertFalse(AsteriskAclService::isSafelisted('203.0.113.77', $safelist));

        $this->expectException(\Exception::class);
        AsteriskAclService::addManualBlock('127.0.0.1', 'Cannot block localhost');
    }

    public function testRejectsWildcardCidrBlock(): void
    {
        $this->expectException(\Exception::class);
        AsteriskAclService::validateBlockIpOrCidr('0.0.0.0/0');
    }

    public function testThresholdEnforcementManualBlocksExpiryAndSync(): void
    {
        $st = $this->db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->execute(['failed_reg_acl_enabled', '1']);
        $st->execute(['failed_reg_threshold', '3']);
        $st->execute(['failed_reg_acl_duration_min', '30']);

        $now = time();
        $tv = date('Y-m-d\TH:i:s.000+0000', $now - 30);
        $log = '';
        for ($i = 0; $i < 4; $i++) {
            $log .= "SecurityEvent=\"InvalidPassword\",EventTV=\"{$tv}\",RemoteAddress=\"IPV4/UDP/203.0.113.77/5060\"\n";
            // Even if an active trunk IP generates failures, safelist prevents blocking
            $log .= "SecurityEvent=\"InvalidPassword\",EventTV=\"{$tv}\",RemoteAddress=\"IPV4/UDP/192.0.2.10/5060\"\n";
        }
        $log .= "SecurityEvent=\"InvalidAccountID\",EventTV=\"{$tv}\",RemoteAddress=\"IPV4/UDP/198.51.100.8/5060\"\n";

        $res = AsteriskAclService::enforceFailedRegistrationThreshold($log, $now, ['127.0.0.0/8', '::1/128', '192.0.2.10']);
        $this->assertTrue($res['enabled']);
        $this->assertTrue($res['changed']);
        $this->assertSame(['203.0.113.77'], $res['blocked']);

        // Manual block marks pjsip_acl pending sync (without writing pjsip_acl.conf directly)
        $man = AsteriskAclService::addManualBlock('198.51.100.0/24', 'Scanner subnet', 60, null);
        $this->assertTrue($man['success']);
        $pending = $this->db->query("SELECT domain FROM sys_pending_sync")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('pjsip_acl', $pending);

        // Sync generates pjsip_acl.conf with permit before deny and contact_permit before contact_deny
        $this->assertTrue((bool) syncPjsipAcl());
        $aclPath = ASTERISK_PBX_DIR . '/pjsip_acl.conf';
        $this->assertFileExists($aclPath);
        $conf = (string) file_get_contents($aclPath);

        $this->assertStringContainsString('[aipbx-failed-reg-acl]', $conf);
        $this->assertStringContainsString("permit=0.0.0.0/0", $conf);
        $this->assertStringContainsString("deny=203.0.113.77", $conf);
        $this->assertStringContainsString("deny=198.51.100.0/24", $conf);
        $this->assertStringContainsString("contact_permit=0.0.0.0/0", $conf);
        $this->assertStringContainsString("contact_deny=203.0.113.77", $conf);
        $this->assertLessThan(strpos($conf, 'deny=203.0.113.77'), strpos($conf, 'permit=0.0.0.0/0'));
        $this->assertLessThan(strpos($conf, 'contact_deny=203.0.113.77'), strpos($conf, 'contact_permit=0.0.0.0/0'));

        // Expired block automatically deactivates on sync
        $this->db->exec("UPDATE sys_asterisk_acl_blocks SET expires_at = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE ip_cidr = '203.0.113.77'");
        $this->assertTrue((bool) syncPjsipAcl());
        $confAfterExpiry = (string) file_get_contents($aclPath);
        $this->assertStringNotContainsString('203.0.113.77', $confAfterExpiry);
        $this->assertStringContainsString('198.51.100.0/24', $confAfterExpiry);

        // Manual unblock removes remaining block on next sync
        $unb = AsteriskAclService::unblock((int) $man['id']);
        $this->assertTrue($unb['success']);
        $this->assertTrue((bool) syncPjsipAcl());
        $confAfterUnblock = (string) file_get_contents($aclPath);
        $this->assertStringNotContainsString('198.51.100.0/24', $confAfterUnblock);
    }

    public function testToggleBlockReEnablesClearsStaleExpiryAndDeletePurges(): void
    {
        $man = AsteriskAclService::addManualBlock('198.51.100.42', 'Test toggle', 30, null);
        $id = (int) $man['id'];

        // Toggle off -> inactive
        $off = AsteriskAclService::toggleBlock($id, null);
        $this->assertTrue($off['success']);
        $this->assertSame(0, $off['is_active']);
        $this->assertTrue((bool) syncPjsipAcl());
        $aclPath = ASTERISK_PBX_DIR . '/pjsip_acl.conf';
        $this->assertStringNotContainsString('198.51.100.42', (string) file_get_contents($aclPath));

        // Simulate expired timestamp while inactive, then toggle on -> active & stale expiry cleared
        $this->db->prepare("UPDATE sys_asterisk_acl_blocks SET expires_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = ?")->execute([$id]);
        $on = AsteriskAclService::toggleBlock($id, null);
        $this->assertTrue($on['success']);
        $this->assertSame(1, $on['is_active']);
        $this->assertNull($on['expires_at']);
        $this->assertTrue((bool) syncPjsipAcl());
        $this->assertStringContainsString('deny=198.51.100.42', (string) file_get_contents($aclPath));

        // Delete active row -> row purged from DB & removed on next sync
        $del = AsteriskAclService::deleteBlock($id, null);
        $this->assertTrue($del['success']);
        $remaining = (int) $this->db->query("SELECT COUNT(*) FROM sys_asterisk_acl_blocks WHERE id = {$id}")->fetchColumn();
        $this->assertSame(0, $remaining);
        $this->assertTrue((bool) syncPjsipAcl());
        $this->assertStringNotContainsString('198.51.100.42', (string) file_get_contents($aclPath));
    }

    public function testToggleBlockRefusesReEnablingSafelistedIp(): void
    {
        $man = AsteriskAclService::addManualBlock('203.0.113.99', 'Before localnet added', null, null);
        $id = (int) $man['id'];
        AsteriskAclService::toggleBlock($id, null);

        // Now add 203.0.113.0/24 to PJSIP localnet so 203.0.113.99 becomes safelisted
        $this->db->exec("INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES ('localnet_90', '203.0.113.0', 90, 0), ('netmask_90', '255.255.255.0', 90, 0)");

        $this->expectException(\Exception::class);
        AsteriskAclService::toggleBlock($id, null);
    }
}
