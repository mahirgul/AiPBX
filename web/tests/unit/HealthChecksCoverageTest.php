<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/health/HealthChecks.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_helper.php';

final class HealthChecksCoverageTest extends TestCase
{
    private const TEST_NOTICE_KEY = 'zz_cov_notice_7905';
    private const TEST_SYNC_ENTITY = 'zz_cov_sync_7905';

    protected function tearDown(): void
    {
        $db = getDB();
        $db->prepare("DELETE FROM sys_notices WHERE notice_key = ?")->execute([self::TEST_NOTICE_KEY]);
        $db->prepare("DELETE FROM sys_pending_sync WHERE entity_id = ?")->execute([self::TEST_SYNC_ENTITY]);
        $db->exec("DELETE FROM fax_sent WHERE destination_number = '7905999'");
    }

    public function testCountRecentFailures(): void
    {
        $log = <<<'LOG'
SecurityEvent="InvalidAccountID",EventTV="2026-10-25T01:00:00.000+0200",Severity="Error"
SecurityEvent="InvalidPassword",EventTV="2026-10-25T01:10:00.000+0200",Severity="Error"
SecurityEvent="ChallengeResponseFailed",EventTV="2026-10-25T01:20:00.000+0200",Severity="Error"
Some other log line without event tv
LOG;

        $t05 = (int)strtotime('2026-10-25T01:05:00+0200');
        $t15 = (int)strtotime('2026-10-25T01:15:00+0200');
        $t25 = (int)strtotime('2026-10-25T01:25:00+0200');

        $this->assertSame(2, HealthChecks::countRecentFailures($log, $t05));
        $this->assertSame(1, HealthChecks::countRecentFailures($log, $t15));
        $this->assertSame(0, HealthChecks::countRecentFailures($log, $t25));
        $this->assertSame(0, HealthChecks::countRecentFailures('', $t05));
    }

    public function testCallRecordsStatusThresholds(): void
    {
        // 1. Asterisk uptime < 900 seconds: just started, no alarm
        [$status1, $msg1] = HealthChecks::callRecordsStatus(300, 10, 0);
        $this->assertSame('ok', $status1);
        $this->assertStringContainsString('0', $msg1);

        // 2. Asterisk uptime >= 900 seconds but processed calls < 3: no alarm
        [$status2, $msg2] = HealthChecks::callRecordsStatus(1200, 2, 0);
        $this->assertSame('ok', $status2);

        // 3. Asterisk uptime >= 900 seconds, processed >= 3, but records === 0: failure!
        [$status3, $msg3] = HealthChecks::callRecordsStatus(1200, 10, 0);
        $this->assertSame('fail', $status3);
        $this->assertStringContainsString('10', $msg3);

        // 4. Normal operation: records exist
        [$status4, $msg4] = HealthChecks::callRecordsStatus(1200, 10, 8);
        $this->assertSame('ok', $status4);
        $this->assertStringContainsString('8', $msg4);
    }

    public function testDeskPhoneCheckUsesOnlySelectedDeskPhoneContacts(): void
    {
        $contacts = <<<'CONTACTS'
  Contact:  1000-sip/sip:1000@192.0.2.1:5060         0123456789 Avail 0.1
  Contact:  1001-sip/sip:1001@192.0.2.2:5060         1123456789 Unavail nan
  Contact:  1001-webrtc/sip:1001@192.0.2.3:5060      2123456789 Avail 0.1
  Contact:  1002-mob-webrtc/sip:1002@192.0.2.3:5060  3123456789 Avail 0.1
  Contact:  1003-sip/sip:1003@192.0.2.4:5060         4123456789 NonQual nan
  Contact:  1003-sip/sip:1003@192.0.2.5:5060         5123456789 Unavail nan
  Contact:  1004-sip/sip:1004@192.0.2.6:5060         6123456789 Unknown nan
Objects found: 7
CONTACTS;
        [$status, $message] = HealthChecks::deskPhoneStatus(['1000', '1001', '1002', '1003'], $contacts);
        $this->assertSame('fail', $status);
        $this->assertStringContainsString('1001, 1002', $message);
        $this->assertSame('ok', HealthChecks::deskPhoneStatus(['1000', '1003'], $contacts)[0]);
        $this->assertSame('info', HealthChecks::deskPhoneStatus(['1004'], $contacts)[0]);
        $this->assertSame('info', HealthChecks::deskPhoneStatus(['1000'], 'Unable to connect')[0]);
        $this->assertSame('fail', HealthChecks::deskPhoneStatus(['1000'], 'No objects found.')[0]);
    }

    public function testTrunkLimitsStatusThresholds(): void
    {
        $now = 1_700_000_900;

        // 1. Output without "results found" -> unread / info
        [$status1] = HealthChecks::trunkLimitsStatus('CLI error or empty', $now);
        $this->assertSame('info', $status1);

        // 2. Output with 0 results found -> ok
        [$status2, $msg2] = HealthChecks::trunkLimitsStatus("0 results found.\n", $now);
        $this->assertSame('ok', $status2);
        $this->assertSame(t('health.msg_trunk_limits_ok'), $msg2);

        // 3. Refusal within 900 seconds -> warn
        $astdbRecent = "/trunkblock/TrunkNectip : 1700000000:15:rate:1700000850\n1 results found.\n";
        [$status3, $msg3] = HealthChecks::trunkLimitsStatus($astdbRecent, $now);
        $this->assertSame('warn', $status3);
        $this->assertStringContainsString('TrunkNectip', $msg3);
        $this->assertStringContainsString('15', $msg3);

        // 4. Refusal older than 900 seconds -> ok
        $astdbOld = "/trunkblock/TrunkOld : 1700000000:15:channels:1699999000\n1 results found.\n";
        [$status4, $msg4] = HealthChecks::trunkLimitsStatus($astdbOld, $now);
        $this->assertSame('ok', $status4);
        $this->assertSame(t('health.msg_trunk_limits_ok'), $msg4);
    }

    public function testByteFormatting(): void
    {
        $this->assertSame('500 B', HealthChecks::bytes(500.0));
        $this->assertSame('1.0 KB', HealthChecks::bytes(1024.0));
        $this->assertSame('1.5 KB', HealthChecks::bytes(1536.0));
        $this->assertSame('1.0 MB', HealthChecks::bytes(1048576.0));
        $this->assertSame('1.0 GB', HealthChecks::bytes(1073741824.0));
        $this->assertSame('1.0 TB', HealthChecks::bytes(1099511627776.0));
        $this->assertSame('2.5 TB', HealthChecks::bytes(2748779069440.0));
    }

    public function testDurationFormatting(): void
    {
        // Unit words come from the language files (common.min_short / hour_short / day_short).
        $_SESSION['ui_language'] = 'en';
        $this->assertSame('0min', HealthChecks::duration(0));
        $this->assertSame('0min', HealthChecks::duration(59));
        $this->assertSame('1min', HealthChecks::duration(60));
        $this->assertSame('59min', HealthChecks::duration(3599));
        $this->assertSame('1h 0min', HealthChecks::duration(3600));
        $this->assertSame('1h 1min', HealthChecks::duration(3665));
        $this->assertSame('1d 0h', HealthChecks::duration(86400));
        $this->assertSame('2d 3h', HealthChecks::duration(183600));
        $_SESSION['ui_language'] = 'tr';
        $this->assertSame('1sa 1dk', HealthChecks::duration(3665));
        $this->assertSame('2g 3sa', HealthChecks::duration(183600));
        unset($_SESSION['ui_language']);
    }

    public function testAsteriskHelperReplacedSecurityLibrariesFiltering(): void
    {
        $securityLibs = [
            'libssl.so.3',
            'libcrypto.so.3',
            'libgnutls.so.30',
            'libnettle.so.8',
            'libhogweed.so.6',
            'libsrtp.so.1',
            'libsrtp2.so.1',
            'libc.so.6',
            'libcurl.so.4',
            'libxml2.so.2',
            'libnghttp2.so.14',
            'libssh.so.4',
            'libjansson.so.4',
            'libpcre2-8.so.0',
            'libpcre-posix.so.3',
            'libsqlite3.so.0',
            'libz.so.1',
        ];

        $nonSecurityLibs = [
            'libpcre.so.3',
            'libudev.so.1',
            'libsystemd.so.0',
            'libvorbis.so.0',
            'libasound.so.2',
            'libspeex.so.1',
            'libogg.so.0',
            'libm.so.6',
            'custom_addon.so',
        ];

        $mixed = array_merge($securityLibs, $nonSecurityLibs);
        $filtered = AsteriskHelper::replacedSecurityLibraries($mixed);

        $this->assertSame($securityLibs, $filtered, 'Security libraries must be kept, non-security discarded');
    }

    public function testAlertsCheckFromOpenNotices(): void
    {
        $db = getDB();
        $existing = $db->query("SELECT notice_key FROM sys_notices WHERE resolved_at IS NULL")->fetchAll(PDO::FETCH_COLUMN);
        $db->exec("UPDATE sys_notices SET resolved_at = NOW() WHERE resolved_at IS NULL");

        try {
            // 1. Without notices -> ok
            $db->prepare("DELETE FROM sys_notices WHERE notice_key = ?")->execute([self::TEST_NOTICE_KEY]);
            [$statusOk] = HealthChecks::run('alerts');
            $this->assertSame('ok', $statusOk);

            // 2. With warning notice -> warn
            $ins = $db->prepare("INSERT INTO sys_notices (notice_key, severity, title, message, source, raised_at) VALUES (?, ?, ?, ?, 'core', NOW()) ON DUPLICATE KEY UPDATE severity = VALUES(severity), title = VALUES(title), message = VALUES(message), resolved_at = NULL");
            $ins->execute([self::TEST_NOTICE_KEY, 'warn', 'Disk Alert', 'Disk is getting full']);
            [$statusWarn, $msgWarn] = HealthChecks::run('alerts');
            $this->assertSame('warn', $statusWarn);
            $this->assertStringContainsString('Disk Alert', $msgWarn);

            // 3. With failure notice -> fail
            $ins->execute([self::TEST_NOTICE_KEY, 'fail', 'Critical Trunk Down', 'Trunk cannot register']);
            [$statusFail, $msgFail] = HealthChecks::run('alerts');
            $this->assertSame('fail', $statusFail);
            $this->assertStringContainsString('Critical Trunk Down', $msgFail);

            // Clean up
            $db->prepare("DELETE FROM sys_notices WHERE notice_key = ?")->execute([self::TEST_NOTICE_KEY]);
            [$statusAfter] = HealthChecks::run('alerts');
            $this->assertSame('ok', $statusAfter);
        } finally {
            $db->prepare("DELETE FROM sys_notices WHERE notice_key = ?")->execute([self::TEST_NOTICE_KEY]);
            if (!empty($existing)) {
                $placeholders = implode(',', array_fill(0, count($existing), '?'));
                $db->prepare("UPDATE sys_notices SET resolved_at = NULL WHERE notice_key IN ($placeholders)")->execute($existing);
            }
        }
    }

    public function testDatabaseCheckDecision(): void
    {
        [$status, $msg] = HealthChecks::run('database');
        $this->assertSame('ok', $status);
        $this->assertMatchesRegularExpression('/\d+/', $msg);
    }

    public function testPendingChangesCheck(): void
    {
        $db = getDB();

        // 1. Without pending changes -> ok
        [$status1] = HealthChecks::run('pending_changes');
        $this->assertSame('ok', $status1);

        // 2. With an old pending sync row (> 1 hour) -> warn
        $ins = $db->prepare("INSERT INTO sys_pending_sync (domain, entity_type, entity_id, entity_label, action, changed_at) VALUES ('extensions', 'extension', ?, 'Ext 7905', 'update', NOW() - INTERVAL 2 HOUR)");
        $ins->execute([self::TEST_SYNC_ENTITY]);

        [$status2, $msg2] = HealthChecks::run('pending_changes');
        $this->assertSame('warn', $status2);
        $this->assertMatchesRegularExpression('/\d+/', $msg2);

        // Clean up
        $db->prepare("DELETE FROM sys_pending_sync WHERE entity_id = ?")->execute([self::TEST_SYNC_ENTITY]);
        [$status3] = HealthChecks::run('pending_changes');
        $this->assertSame('ok', $status3);
    }

    public function testFaxQueueCheck(): void
    {
        $db = getDB();

        // 1. Without stuck faxes -> ok
        [$status1] = HealthChecks::run('fax_queue');
        $this->assertSame('ok', $status1);

        // 2. With stuck pending fax (> 1 hour old) -> warn
        $stmt = $db->prepare("INSERT INTO fax_sent (user_id, sender_extension, destination_number, pdf_path, tif_path, status, created_at) VALUES (1, '7905', '7905999', '/tmp/fake.pdf', '/tmp/fake.tif', 'PENDING', NOW() - INTERVAL 2 HOUR)");
        $stmt->execute();

        [$status2, $msg2] = HealthChecks::run('fax_queue');
        $this->assertSame('warn', $status2);
        $this->assertMatchesRegularExpression('/\d+/', $msg2);

        // Clean up
        $db->exec("DELETE FROM fax_sent WHERE destination_number = '7905999'");
        [$status3] = HealthChecks::run('fax_queue');
        $this->assertSame('ok', $status3);
    }

    public function testFaxQueueStatusWarnsOnRepeatedInboundFailuresWithoutSuccess(): void
    {
        $this->assertSame('warn', HealthChecks::faxQueueStatus(1, 0, 0, 0)[0]);
        [$stWarn, $msgWarn] = HealthChecks::faxQueueStatus(0, 0, 0, 5);
        $this->assertSame('warn', $stWarn);
        $this->assertStringContainsString('5', $msgWarn);
        $this->assertSame('ok', HealthChecks::faxQueueStatus(0, 0, 1, 5)[0]);
        $this->assertSame('ok', HealthChecks::faxQueueStatus(0, 0, 0, 4)[0]);
    }

    public function testUnknownCheckReturnsFail(): void
    {
        [$status, $msg] = HealthChecks::run('zz_cov_nonexistent_check');
        $this->assertSame('fail', $status);
        $this->assertSame('unknown check', $msg);
    }

    public function testConstantsAndIntervalsValidity(): void
    {
        $this->assertSame(['ok', 'warn', 'fail', 'info', 'off', 'unknown'], HealthChecks::STATUSES);
        $this->assertSame([0, 5, 15, 60, 360, 1440], HealthChecks::INTERVALS);
        $this->assertCount(29, HealthChecks::DEFAULTS);

        [$haStatus] = HealthChecks::run('high_availability');
        $this->assertContains($haStatus, HealthChecks::STATUSES);

        foreach (HealthChecks::DEFAULTS as $k => $interval) {
            $this->assertContains($interval, HealthChecks::INTERVALS);
        }
    }

    public function testMonitoredDeskPhonesSkipsBlankAndDuplicateExtensions(): void
    {
        $db = getDB();
        $prev = getSystemSetting('health_desk_phone_ids', '[]');
        $db->exec("DELETE FROM sys_users WHERE username LIKE 'zz_hp_%'");
        $db->exec("INSERT INTO sys_users (username, full_name, password_hash, role, extension, extension_type, is_active) VALUES
            ('zz_hp_1', 'HP1', 'x', 'user', '7910', 'sip', 1),
            ('zz_hp_2', 'HP2', 'x', 'user', '', 'sip', 1),
            ('zz_hp_3', 'HP3', 'x', 'user', '7910', 'sip', 1),
            ('zz_hp_4', 'HP4', 'x', 'user', '7911', 'sip', 0)");
        $ids = array_map('intval', $db->query("SELECT id FROM sys_users WHERE username LIKE 'zz_hp_%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        try {
            $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('health_desk_phone_ids', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([json_encode($ids)]);
            $this->assertSame(['7910'], HealthService::monitoredDeskPhones());
        } finally {
            $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('health_desk_phone_ids', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$prev]);
            $db->exec("DELETE FROM sys_users WHERE username LIKE 'zz_hp_%'");
        }
    }

    public function testVpnStatusEvaluatesTailscaleAlongWithServerAndTunnels(): void
    {
        $now = 1_765_000_000;
        $base = [
            'server' => ['type' => 'off', 'active' => false],
            'tunnels' => [],
            'tailscale' => ['enabled' => false, 'active' => false, 'online' => false, 'key_expiry' => 0],
        ];

        // Nothing enabled -> off
        $this->assertSame('off', HealthChecks::vpnStatus($base, $now)[0]);

        // Helper unavailable -> fail
        $this->assertSame('fail', HealthChecks::vpnStatus(['unavailable' => true] + $base, $now)[0]);

        // Tailscale is the ONLY enabled VPN and is online -> ok (not off!)
        $tsOk = $base;
        $tsOk['tailscale'] = ['enabled' => true, 'active' => true, 'online' => true, 'key_expiry' => $now + 86400];
        $this->assertSame('ok', HealthChecks::vpnStatus($tsOk, $now)[0]);

        // Tailscale enabled but offline -> fail naming Tailscale
        $tsOffline = $base;
        $tsOffline['tailscale'] = ['enabled' => true, 'active' => true, 'online' => false, 'key_expiry' => 0];
        [$stOff, $msgOff] = HealthChecks::vpnStatus($tsOffline, $now);
        $this->assertSame('fail', $stOff);
        $this->assertStringContainsString('Tailscale', $msgOff);

        // Tailscale enabled but unit inactive -> fail
        $tsStopped = $base;
        $tsStopped['tailscale'] = ['enabled' => true, 'active' => false, 'online' => true, 'key_expiry' => 0];
        [$stStop, $msgStop] = HealthChecks::vpnStatus($tsStopped, $now);
        $this->assertSame('fail', $stStop);
        $this->assertStringContainsString('Tailscale', $msgStop);

        // Tailscale enabled with expired key -> fail
        $tsExpired = $base;
        $tsExpired['tailscale'] = ['enabled' => true, 'active' => true, 'online' => true, 'key_expiry' => $now - 60];
        [$stExp, $msgExp] = HealthChecks::vpnStatus($tsExpired, $now);
        $this->assertSame('fail', $stExp);
        $this->assertStringContainsString('Tailscale', $msgExp);
    }

    public function testAsteriskUbuntuPlcPackageAdvisory(): void
    {
        $affected = '1:22.5.2~dfsg+~cs6.15.60671435-1';
        $this->assertTrue(HealthChecks::isAffectedUbuntuPlcPackage($affected));
        $this->assertTrue(HealthChecks::isAffectedUbuntuPlcPackage($affected . "\n"));
        $this->assertFalse(HealthChecks::isAffectedUbuntuPlcPackage('1:22.5.2~dfsg+~cs6.15.60671435-1ubuntu0~aipbx1'));
        $this->assertFalse(HealthChecks::isAffectedUbuntuPlcPackage('1:22.5.2~dfsg+~cs6.15.60671435-1ubuntu0.1'));
        $this->assertFalse(HealthChecks::isAffectedUbuntuPlcPackage('1:22.8.0~dfsg+~cs6.15.60671435-1'));
        $this->assertFalse(HealthChecks::isAffectedUbuntuPlcPackage(''));

        // Clean package -> ok
        [$stClean, $msgClean] = HealthChecks::asteriskStatus(3600, 2, [], false, '1:22.5.2~dfsg+~cs6.15.60671435-1ubuntu0.1');
        $this->assertSame('ok', $stClean);
        $this->assertStringNotContainsString('LP#2193661', $msgClean);

        // Affected Ubuntu 26.04 package -> info (never triggers alarm e-mails)
        [$stInfo, $msgInfo] = HealthChecks::asteriskStatus(3600, 2, [], false, $affected);
        $this->assertSame('info', $stInfo);
        $this->assertStringContainsString('LP#2193661', $msgInfo);

        // Affected package + pending security libs (night restart off) -> stays warn and keeps both notices
        [$stWarn, $msgWarn] = HealthChecks::asteriskStatus(3600, 2, ['libssl.so.3'], false, $affected);
        $this->assertSame('warn', $stWarn);
        $this->assertStringContainsString('libssl.so.3', $msgWarn);
        $this->assertStringContainsString('LP#2193661', $msgWarn);
    }
}
