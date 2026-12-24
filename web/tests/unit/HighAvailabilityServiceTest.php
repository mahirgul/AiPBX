<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/HighAvailabilityService.php';

final class HighAvailabilityServiceTest extends TestCase
{
    private const SAMPLE_PUBKEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl aipbx-ha';
    private const SAMPLE_KNOWN_HOST = '10.0.0.12 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

    private int $adminId = 0;
    private string $ssoBefore = '0';

    protected function setUp(): void
    {
        if (DB_NAME !== 'asterisk_test') {
            $this->fail('tests must run only on asterisk_test');
        }
        $_SESSION = [];
        PrivHelper::$fake = null;
        $this->ssoBefore = (string) getSystemSetting('auth_sso_only', '0');
        setSystemSetting('auth_sso_only', '0');

        $db = getDB();
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, role, is_active) VALUES (?, ?, 'HA Admin', 'admin', 1)")
            ->execute(['ha_test_' . bin2hex(random_bytes(4)), password_hash('Correct-HA-Pass-1!', PASSWORD_DEFAULT)]);
        $this->adminId = (int) $db->lastInsertId();
        $_SESSION['user_id'] = $this->adminId;
        $_SESSION['user_role'] = 'admin';
    }

    protected function tearDown(): void
    {
        PrivHelper::$fake = null;
        $_SESSION = [];
        setSystemSetting('auth_sso_only', $this->ssoBefore);
        $db = getDB();
        if ($this->adminId > 0) {
            $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$this->adminId]);
            $db->prepare('DELETE FROM sys_audit_log WHERE user_id = ?')->execute([$this->adminId]);
        }
    }

    public function testHealthEvaluationCoversStandaloneSplitBrainSyncAndStaleStates(): void
    {
        $now = 1765000000;

        $this->assertSame(['off', 'HA is disabled (standalone node)'], HighAvailabilityService::healthEvaluation([], $now));
        $this->assertSame(['off', 'HA is disabled (standalone node)'], HighAvailabilityService::healthEvaluation(['role' => 'standalone'], $now));

        // Standby with active fenced telephony units -> split-brain fail
        [$level, $msg] = HighAvailabilityService::healthEvaluation([
            'role' => 'standby',
            'standby_fenced' => true,
            'fenced_units_active' => ['asterisk.service', 'aipbx-webhook-worker.service'],
            'last_sync_at' => $now - 60,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('fail', $level);
        $this->assertStringContainsString('asterisk.service', $msg);

        // Standby without fence -> fail
        [$levelNoFence] = HighAvailabilityService::healthEvaluation([
            'role' => 'standby',
            'standby_fenced' => false,
            'fenced_units_active' => [],
            'last_sync_at' => $now - 60,
        ], $now);
        $this->assertSame('fail', $levelNoFence);

        // Dual primary -> fail
        [$levelDual] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'peer_role' => 'primary',
            'last_sync_at' => $now - 60,
        ], $now);
        $this->assertSame('fail', $levelDual);

        // Failed recent sync -> fail
        [$levelFailed, $msgFailed] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'last_sync_status' => 'failed',
            'last_sync_error' => 'SSH timeout',
            'last_sync_at' => $now - 60,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('fail', $levelFailed);
        $this->assertStringContainsString('SSH timeout', $msgFailed);

        // Peer unreachable -> warn
        [$levelUnreach] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'peer_reachable' => false,
            'last_sync_status' => 'ok',
            'last_sync_at' => $now - 60,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('warn', $levelUnreach);

        // Version mismatch -> warn
        [$levelMismatch] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'version' => '1.80.0',
            'peer_version' => '1.79.9',
            'last_sync_status' => 'ok',
            'last_sync_at' => $now - 60,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('warn', $levelMismatch);

        // Never synced -> warn
        [$levelNever] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'last_sync_at' => 0,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('warn', $levelNever);

        // Stale sync (> 3 * interval * 60) -> warn
        [$levelStale] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'last_sync_status' => 'ok',
            'last_sync_at' => $now - 901,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('warn', $levelStale);

        // Enabled watchdog with inactive service -> warn
        [$levelWdWarn] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'version' => '1.80.0',
            'peer_version' => '1.80.0',
            'last_sync_status' => 'ok',
            'last_sync_at' => $now - 60,
            'sync_interval_min' => 5,
            'watchdog' => ['enabled' => true, 'service_active' => false],
        ], $now);
        $this->assertSame('warn', $levelWdWarn);

        // Healthy within threshold -> ok
        [$levelOk] = HighAvailabilityService::healthEvaluation([
            'role' => 'primary',
            'version' => '1.80.0',
            'peer_version' => '1.80.0',
            'last_sync_status' => 'ok',
            'last_sync_at' => $now - 120,
            'sync_interval_min' => 5,
        ], $now);
        $this->assertSame('ok', $levelOk);
    }

    public function testValidatePeerConfigAcceptsValidAndRejectsUnsafeInputs(): void
    {
        $pri = HighAvailabilityService::validatePeerConfig([
            'peer_host' => '10.0.0.12',
            'ssh_port' => '2222',
            'known_hosts' => self::SAMPLE_KNOWN_HOST,
            'sync_interval_min' => '10',
            'sync_media' => '1',
        ], false);
        $this->assertSame('10.0.0.12', $pri['peer_host']);
        $this->assertSame(2222, $pri['ssh_port']);
        $this->assertSame(10, $pri['sync_interval_min']);
        $this->assertTrue($pri['sync_media']);

        $stb = HighAvailabilityService::validatePeerConfig([
            'peer_host' => 'primary.pbx.local',
            'ssh_port' => 22,
            'peer_pubkey' => self::SAMPLE_PUBKEY,
            'known_hosts' => '',
            'sync_media' => '0',
        ], true);
        $this->assertSame('primary.pbx.local', $stb['peer_host']);
        $this->assertSame(self::SAMPLE_PUBKEY, $stb['peer_pubkey']);
        $this->assertFalse($stb['sync_media']);

        foreach ([
            ['peer_host' => '-oProxyCommand=id'],
            ['peer_host' => '0.0.0.0'],
            ['peer_host' => '127.0.0.1'],
            ['peer_host' => '127.0.1.1'],
            ['peer_host' => '::1'],
            ['peer_host' => '[::ffff:127.0.0.1]'],
            ['peer_host' => '169.254.169.254'],
            ['peer_host' => 'fe80::1'],
            ['peer_host' => 'localhost'],
            ['peer_host' => 'localhost.localdomain'],
            ['ssh_port' => '65536'],
            ['known_hosts' => ''],
            ['known_hosts' => '@cert-authority * ssh-ed25519 YWJj'],
            ['sync_interval_min' => '0'],
        ] as $override) {
            $bad = array_replace([
                'peer_host' => '10.0.0.12',
                'ssh_port' => '22',
                'known_hosts' => self::SAMPLE_KNOWN_HOST,
                'sync_interval_min' => '5',
            ], $override);
            try {
                HighAvailabilityService::validatePeerConfig($bad, false);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($override));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }

        $priWithKey = HighAvailabilityService::validatePeerConfig([
            'peer_host' => '10.0.0.12',
            'ssh_port' => '22',
            'known_hosts' => self::SAMPLE_KNOWN_HOST,
            'peer_pubkey' => self::SAMPLE_PUBKEY,
            'sync_interval_min' => '5',
        ], false);
        $this->assertSame(self::SAMPLE_PUBKEY, $priWithKey['peer_pubkey']);

        try {
            HighAvailabilityService::validatePeerConfig([
                'peer_host' => '10.0.0.12',
                'ssh_port' => '22',
                'known_hosts' => self::SAMPLE_KNOWN_HOST,
                'peer_pubkey' => 'ssh-dss AAAA_bad_key',
                'sync_interval_min' => '5',
            ], false);
            $this->fail('Expected InvalidArgumentException for invalid primary peer_pubkey');
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
        }

        try {
            HighAvailabilityService::validatePeerConfig([
                'peer_host' => '10.0.0.11',
                'ssh_port' => '22',
                'peer_pubkey' => "command=\"id\" " . self::SAMPLE_PUBKEY,
            ], true);
            $this->fail('Expected InvalidArgumentException for SSH pubkey with command option');
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function testValidateWatchdogConfig(): void
    {
        $valid = HighAvailabilityService::validateWatchdogConfig([
            'enabled' => '1',
            'preferred_role' => 'standby',
            'check_interval_sec' => '5',
            'failover_timeout_sec' => '20',
            'auto_failback' => '1',
            'failback_stable_sec' => '60',
            'failback_wait_idle' => '0',
            'quorum_host' => '10.0.0.1',
            'readdress_on_failover' => '1',
            'failover_old_ip' => '10.0.0.11',
            'failover_new_ip' => '10.0.0.12',
        ]);
        $this->assertTrue($valid['enabled']);
        $this->assertSame('standby', $valid['preferred_role']);
        $this->assertSame(5, $valid['check_interval_sec']);
        $this->assertSame(20, $valid['failover_timeout_sec']);
        $this->assertTrue($valid['auto_failback']);
        $this->assertSame(60, $valid['failback_stable_sec']);
        $this->assertFalse($valid['failback_wait_idle']);
        $this->assertSame('10.0.0.1', $valid['quorum_host']);
        $this->assertTrue($valid['readdress_on_failover']);
        $this->assertSame('10.0.0.11', $valid['failover_old_ip']);
        $this->assertSame('10.0.0.12', $valid['failover_new_ip']);

        foreach ([
            ['preferred_role' => 'master'],
            ['check_interval_sec' => '1'],
            ['check_interval_sec' => '31'],
            ['failover_timeout_sec' => '9'],
            ['check_interval_sec' => '15', 'failover_timeout_sec' => '10'],
            ['failback_stable_sec' => '9'],
            ['quorum_host' => '0.0.0.0'],
            ['readdress_on_failover' => '1', 'failover_old_ip' => '10.0.0.11', 'failover_new_ip' => '10.0.0.11'],
            ['readdress_on_failover' => '1', 'failover_old_ip' => 'bad', 'failover_new_ip' => '10.0.0.12'],
        ] as $override) {
            try {
                HighAvailabilityService::validateWatchdogConfig($override);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($override));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testValidateVipConfig(): void
    {
        $valid = HighAvailabilityService::validateVipConfig([
            'interface' => 'eth0',
            'vip_cidr' => '10.0.0.100/24',
            'virtual_router_id' => '51',
            'priority' => '150',
            'unicast_peer' => '10.0.0.12',
            'auth_pass' => 'VipPass1',
        ]);
        $this->assertSame('eth0', $valid['interface']);
        $this->assertSame('10.0.0.100/24', $valid['vip_cidr']);
        $this->assertSame(51, $valid['virtual_router_id']);
        $this->assertSame(150, $valid['priority']);

        foreach ([
            ['interface' => 'lo'],
            ['interface' => '-eth0'],
            ['vip_cidr' => '10.0.0.100'],
            ['vip_cidr' => '127.0.0.1/8'],
            ['vip_cidr' => '10.0.0.0/24'],
            ['vip_cidr' => '10.0.0.255/24'],
            ['virtual_router_id' => '256'],
            ['priority' => '255'],
            ['unicast_peer' => 'not-an-ip'],
            ['auth_pass' => 'longer_than_8'],
            ['auth_pass' => 'pass#1'],
            ['auth_pass' => 'pass!1'],
        ] as $override) {
            $bad = array_replace([
                'interface' => 'eth0',
                'vip_cidr' => '10.0.0.100/24',
                'virtual_router_id' => '51',
                'priority' => '150',
                'unicast_peer' => '',
                'auth_pass' => '',
            ], $override);
            try {
                HighAvailabilityService::validateVipConfig($bad);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($override));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPromoteDemoteDisableRequireTypedPhraseAndPassword(): void
    {
        $calls = [];
        PrivHelper::$fake = static function (array $args, ?string $input = null) use (&$calls): array {
            $calls[] = [$args, $input];
            return ['success' => true, 'output' => '{"ok":true}'];
        };

        // Wrong confirmation phrase
        $badPhrase = HighAvailabilityService::promote([
            'confirm_phrase' => 'WRONG',
            'password' => 'Correct-HA-Pass-1!',
        ], $this->adminId);
        $this->assertFalse($badPhrase['success']);
        $this->assertSame([], $calls);

        // Wrong password
        $badPw = HighAvailabilityService::promote([
            'confirm_phrase' => 'PROMOTE',
            'password' => 'wrong-pass',
        ], $this->adminId);
        $this->assertFalse($badPw['success']);
        $this->assertSame([], $calls);

        // Mutually exclusive --force and --switchover
        $badCombo = HighAvailabilityService::promote([
            'confirm_phrase' => 'PROMOTE',
            'password' => 'Correct-HA-Pass-1!',
            'force' => '1',
            'switchover' => '1',
        ], $this->adminId);
        $this->assertFalse($badCombo['success']);
        $this->assertSame([], $calls);

        // Invalid readdress IP
        $badReaddr = HighAvailabilityService::promote([
            'confirm_phrase' => 'PROMOTE',
            'password' => 'Correct-HA-Pass-1!',
            'readdress_old' => '10.0.0.10',
            'readdress_new' => 'bad-ip',
        ], $this->adminId);
        $this->assertFalse($badReaddr['success']);
        $this->assertSame([], $calls);

        // Valid promote with switchover + readdress
        $okPromote = HighAvailabilityService::promote([
            'confirm_phrase' => 'PROMOTE',
            'password' => 'Correct-HA-Pass-1!',
            'switchover' => '1',
            'readdress_old' => '10.0.0.10',
            'readdress_new' => '10.0.0.11',
        ], $this->adminId);
        $this->assertTrue($okPromote['success']);
        $this->assertSame(['ha', 'promote', '--switchover', '--readdress', '10.0.0.10', '10.0.0.11'], $calls[0][0]);

        // Demote requires DEMOTE
        $badDemote = HighAvailabilityService::demote([
            'confirm_phrase' => 'PROMOTE',
            'password' => 'Correct-HA-Pass-1!',
        ], $this->adminId);
        $this->assertFalse($badDemote['success']);

        $okDemote = HighAvailabilityService::demote([
            'confirm_phrase' => 'DEMOTE',
            'password' => 'Correct-HA-Pass-1!',
        ], $this->adminId);
        $this->assertTrue($okDemote['success']);
        $this->assertSame(['ha', 'demote'], $calls[1][0]);

        // Disable requires DISABLE
        $okDisable = HighAvailabilityService::disable([
            'confirm_phrase' => 'DISABLE',
            'password' => 'Correct-HA-Pass-1!',
        ], $this->adminId);
        $this->assertTrue($okDisable['success']);
        $this->assertSame(['ha', 'disable'], $calls[2][0]);

        // 5 consecutive wrong password attempts trigger relogin lockout
        for ($i = 1; $i <= 5; $i++) {
            $fail = HighAvailabilityService::demote([
                'confirm_phrase' => 'DEMOTE',
                'password' => 'bad-' . $i,
            ], $this->adminId);
            $this->assertFalse($fail['success']);
            if ($i < 5) {
                $this->assertArrayNotHasKey('relogin', $fail);
            } else {
                $this->assertTrue($fail['relogin'] ?? false);
            }
        }
    }

    public function testInitSyncCheckAndVipDispatchPrivHelperWithExpectedPayloads(): void
    {
        $calls = [];
        PrivHelper::$fake = static function (array $args, ?string $input = null) use (&$calls): array {
            $calls[] = [$args, $input];
            if ($args === ['ha', 'check']) {
                return ['success' => false, 'output' => '{"code":2,"status":"warn","summary":"Peer unreachable","issues":[{"level":"warn","message":"Peer unreachable"}]}'];
            }
            if ($args === ['ha', 'status']) {
                return ['success' => true, 'output' => '{"role":"primary","peer_host":"10.0.0.12","ssh_port":22,"has_peer_pubkey":true,"has_known_hosts":true,"sync_interval_min":5,"last_sync_at":1765000000,"last_sync_status":"ok","standby_fenced":false,"fenced_units_active":[],"vip":{"enabled":false},"keepalived_installed":true,"watchdog":{"enabled":true,"preferred_role":"primary","check_interval_sec":5,"failover_timeout_sec":20,"auto_failback":true,"failback_stable_sec":60,"failback_wait_idle":true,"quorum_host":"","readdress_on_failover":false,"failover_old_ip":"","failover_new_ip":"","service_active":true},"watchdog_state":{"phase":"watching","peer_down_sec":0,"peer_stable_sec":0}}'];
            }
            if ($args === ['ha', 'ensure-key']) {
                return ['success' => true, 'output' => json_encode(['ok' => true, 'pubkey' => self::SAMPLE_PUBKEY, 'pubkey_fingerprint' => 'SHA256:test'])];
            }
            if ($args === ['ha', 'scan-host']) {
                return ['success' => true, 'output' => json_encode(['ok' => true, 'known_hosts' => self::SAMPLE_KNOWN_HOST, 'fingerprints' => ['SHA256:test']])];
            }
            return ['success' => true, 'output' => '{}'];
        };

        $r1 = HighAvailabilityService::initPrimary([
            'peer_host' => '10.0.0.12',
            'ssh_port' => '22',
            'known_hosts' => self::SAMPLE_KNOWN_HOST,
            'sync_interval_min' => '5',
        ]);
        $this->assertTrue($r1['success']);
        $this->assertSame(['ha', 'init-primary'], $calls[0][0]);
        $this->assertSame('10.0.0.12', json_decode((string) $calls[0][1], true)['peer_host']);

        $r2 = HighAvailabilityService::initStandby([
            'peer_host' => '10.0.0.11',
            'ssh_port' => '22',
            'peer_pubkey' => self::SAMPLE_PUBKEY,
        ]);
        $this->assertTrue($r2['success']);
        $this->assertSame(['ha', 'init-standby'], $calls[1][0]);

        $r3 = HighAvailabilityService::syncNow();
        $this->assertTrue($r3['success']);
        $this->assertSame(['ha', 'sync'], $calls[2][0]);

        // Even when aipbx-ha check exits 2 (warn), checkCluster parses JSON report cleanly
        $r4 = HighAvailabilityService::checkCluster();
        $this->assertTrue($r4['success']);
        $this->assertSame('warn', $r4['report']['status']);

        $r5 = HighAvailabilityService::configureVip([
            'interface' => 'eth0',
            'vip_cidr' => '10.0.0.100/24',
            'virtual_router_id' => '51',
            'priority' => '150',
        ]);
        $this->assertTrue($r5['success']);
        $this->assertSame(['ha', 'vip-configure'], $calls[4][0]);

        $r6 = HighAvailabilityService::disableVip();
        $this->assertTrue($r6['success']);
        $this->assertSame(['ha', 'vip-disable'], $calls[5][0]);

        $r7 = HighAvailabilityService::ensureKey();
        $this->assertTrue($r7['success']);
        $this->assertSame(['ha', 'ensure-key'], $calls[6][0]);
        $this->assertSame(self::SAMPLE_PUBKEY, $r7['pubkey']);

        $r8 = HighAvailabilityService::scanHost(['peer_host' => '10.0.0.12', 'ssh_port' => '22']);
        $this->assertTrue($r8['success']);
        $this->assertSame(['ha', 'scan-host'], $calls[7][0]);
        $this->assertSame(self::SAMPLE_KNOWN_HOST, $r8['known_hosts']);

        $r9 = HighAvailabilityService::installKeepalived();
        $this->assertTrue($r9['success']);
        $this->assertSame(['ha', 'install-keepalived'], $calls[8][0]);

        $r10 = HighAvailabilityService::configureWatchdog([
            'enabled' => '1',
            'preferred_role' => 'primary',
            'check_interval_sec' => '5',
            'failover_timeout_sec' => '20',
            'auto_failback' => '1',
            'failback_stable_sec' => '60',
        ]);
        $this->assertTrue($r10['success']);
        $this->assertSame(['ha', 'watchdog-configure'], $calls[9][0]);

        $r11 = HighAvailabilityService::disableWatchdog();
        $this->assertTrue($r11['success']);
        $this->assertSame(['ha', 'watchdog-disable'], $calls[10][0]);

        $st = HighAvailabilityService::status();
        $this->assertSame('primary', $st['role']);
        $this->assertTrue($st['keepalived_installed']);
        $this->assertTrue($st['has_peer_pubkey']);
        $this->assertTrue($st['watchdog']['enabled']);
        $this->assertSame(20, $st['watchdog']['failover_timeout_sec']);
        $this->assertSame(60, $st['watchdog']['failback_stable_sec']);
        $this->assertSame('watching', $st['watchdog_state']['phase']);
    }

    public function testTailscaleMissingPropagatesIntoStatusAndHealthEvaluation(): void
    {
        $now = 1765000000;
        PrivHelper::$fake = static fn(array $args): array => [
            'success' => true,
            'output' => (string) json_encode([
                'role' => 'primary',
                'version' => '1.86.0',
                'peer_version' => '1.86.0',
                'last_sync_status' => 'ok',
                'last_sync_at' => $now - 30,
                'sync_interval_min' => 5,
                'tailscale_missing' => true,
            ]),
        ];

        $st = HighAvailabilityService::status();
        $this->assertTrue($st['tailscale_missing']);

        [$level, $msg] = HighAvailabilityService::healthEvaluation($st, $now);
        $this->assertSame('warn', $level);
        $this->assertStringContainsString('Tailscale', $msg);

        $st['tailscale_missing'] = false;
        $this->assertSame('ok', HighAvailabilityService::healthEvaluation($st, $now)[0]);
    }
}
