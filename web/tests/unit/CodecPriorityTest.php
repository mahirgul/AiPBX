<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/services/CodecPriority.php';
require_once dirname(__DIR__, 2) . '/src/services/AsteriskSettingsService.php';
require_once dirname(__DIR__, 2) . '/src/services/PhoneProvisionService.php';
require_once dirname(__DIR__, 2) . '/src/services/PhoneRegionService.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';

/**
 * Verifies codec priority ordering from /asterisk-settings through:
 *  - AsteriskSettingsService::saveSettings()
 *  - SyncExtensions, SyncWidgets, SyncTrunks
 *  - PhoneProvisionService & PhoneRegionService & vendor phone templates
 */
final class CodecPriorityTest extends TestCase
{
    use \ResetsSuperglobals;

    private PDO $db;
    /** @var array<string, string|false> */
    private array $savedSettings = [];
    private int $userId = 0;
    private const EXT = '7791';
    private const MAC = '001565998877';

    protected function setUp(): void
    {
        $this->db = getDB();
        $_SESSION['csrf_token'] = 'codec-priority-csrf';

        foreach (['pjsip_codecs', 'pjsip_wired_codecs', 'provision_codecs', 'video_calls_enabled'] as $key) {
            $st = $this->db->prepare('SELECT setting_value FROM sys_settings WHERE setting_key = ?');
            $st->execute([$key]);
            $this->savedSettings[$key] = $st->fetchColumn();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSettings as $key => $val) {
            if ($val === false) {
                $this->db->prepare('DELETE FROM sys_settings WHERE setting_key = ?')->execute([$key]);
            } else {
                $this->db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                    ->execute([$key, (string) $val]);
            }
        }
        $this->db->prepare('DELETE FROM pbx_phones WHERE mac = ?')->execute([self::MAC]);
        $this->db->prepare('DELETE FROM pbx_phone_regions WHERE name = ?')->execute(['zzCodecRegion']);
        $this->db->prepare('DELETE FROM sip WHERE id = ?')->execute([self::EXT]);
        if ($this->userId > 0) {
            $this->db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$this->userId]);
            $this->userId = 0;
        }
        PhoneRegionService::resetCache();
    }

    public function testPureCodecPriorityNormalizationAndMapping(): void
    {
        $this->assertSame('alaw,opus,g722', CodecPriority::normalizeWebrtc(['alaw', 'opus', 'bad', 'alaw', 'g722']));
        $this->assertSame('ulaw,g729,alaw,g722,opus', CodecPriority::normalizeWired(['ulaw', 'g729', 'alaw', 'g722', 'opus', 'vp8']));
        $this->assertSame('opus', CodecPriority::normalizeWebrtc(['invalid']));
        $this->assertSame('g722,alaw,ulaw,g729', CodecPriority::normalizeWired([]));

        $this->assertSame(
            ['alaw', 'g729', 'g722', 'ulaw', 'opus'],
            CodecPriority::displayOrder(['alaw', 'g729'], CodecPriority::WIRED_AUDIO_CODECS)
        );
        $this->assertSame(
            ['pcmu', 'pcma', 'g722', 'opus', 'g729'],
            CodecPriority::provisioningOrder('ulaw,alaw,g722,opus')
        );
        $this->assertSame(
            ['pcma', 'g722', 'opus'],
            CodecPriority::orderProvisioningSelection(['opus', 'g722', 'pcma', 'invalid'], 'alaw,g722,ulaw,opus')
        );
    }

    public function testAsteriskSettingsPreservesSubmittedCodecPriority(): void
    {
        $res = AsteriskSettingsService::saveSettings([
            'csrf_token' => 'codec-priority-csrf',
            'codecs' => ['alaw', 'g722', 'opus', 'alaw'],
            'wired_codecs' => ['alaw', 'ulaw', 'g729', 'g722', 'opus'],
        ]);
        $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));
        $this->assertSame('alaw,g722,opus', getSystemSetting('pjsip_codecs'));
        $this->assertSame('alaw,ulaw,g729,g722,opus', getSystemSetting('pjsip_wired_codecs'));
    }

    public function testAsteriskSyncGeneratorsFollowSavedCodecOrder(): void
    {
        Fixtures::load();
        $this->db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute(['video_calls_enabled', '0']);

        $res = AsteriskSettingsService::saveSettings([
            'csrf_token' => 'codec-priority-csrf',
            'codecs' => ['g722', 'alaw', 'opus'],
            'wired_codecs' => ['alaw', 'g729', 'ulaw', 'g722'],
        ]);
        $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));

        syncAllExtensions();
        $epConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_endpoints.conf');
        $this->assertMatchesRegularExpression('/\[endpoint-sip\]\(!\).*?allow=alaw,g729,ulaw,g722\n/s', $epConf);
        $this->assertMatchesRegularExpression('/\[endpoint-wss\]\(!\).*?allow=g722,alaw,opus\n/s', $epConf);
        $this->assertMatchesRegularExpression('/\[meeting-guest\]\(endpoint-wss\).*?allow=g722,alaw,opus,vp8,h264\n/s', $epConf);

        $widgetConf = buildWidgetPjsipConf([[
            'id' => 99,
            'name' => 'Support',
            'number' => '800',
            'sip_secret' => 'abcdef123456',
        ]], true);
        $this->assertStringContainsString("allow=g722,alaw,opus\n", $widgetConf);

        // Trunk with empty codecs falls back to pjsip_wired_codecs priority order.
        $this->db->prepare('UPDATE pbx_trunks SET codecs = ? WHERE trunk_name = ?')->execute(['', Fixtures::TRUNK_NAME]);
        SIPHelper::deleteSettings(Fixtures::TRUNK_NAME);
        syncAllTrunks();
        $trunkConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_trunks.conf');
        $this->assertStringContainsString("allow=alaw,g729,ulaw,g722\n", $trunkConf);
    }

    public function testProvisioningAndPhoneTemplatesFollowAsteriskCodecPriority(): void
    {
        $ins = $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
            VALUES ('codectestuser', '', 'Codec Tester', 'codectest@example.com', 'user', ?, 'sip', 'CodecPass-99!', 1)");
        $ins->execute([self::EXT]);
        $this->userId = (int) $this->db->lastInsertId();

        $phoneId = PhoneProvisionService::upsertPhone(0, self::MAC, 'yealink-t46u', $this->userId);
        $phone = PhoneProvisionService::getPhone($phoneId);
        $this->assertNotNull($phone);
        $user = PhoneProvisionService::userRow($this->userId);
        $this->assertNotNull($user);

        // Set custom priority in /asterisk-settings: aLaw -> uLaw -> G.729 -> G.722
        $res = AsteriskSettingsService::saveSettings([
            'csrf_token' => 'codec-priority-csrf',
            'codecs' => ['opus'],
            'wired_codecs' => ['alaw', 'ulaw', 'g729', 'g722'],
        ]);
        $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));

        $this->assertSame(['pcma', 'pcmu', 'g729', 'g722', 'opus'], PhoneProvisionService::orderedCodecs());

        // Without explicit provision_codecs override, defaults follow pjsip_wired_codecs.
        $this->db->prepare('DELETE FROM sys_settings WHERE setting_key = ?')->execute(['provision_codecs']);
        $this->assertSame('pcma,pcmu,g729,g722', PhoneProvisionService::settings()['provision_codecs']);

        // Even when general provisioning picks a subset (g722, pcma, pcmu), it follows PBX order.
        $s = PhoneProvisionService::settings();
        $saveProv = PhoneProvisionService::saveSettings([
            'csrf_token' => 'codec-priority-csrf',
            'provision_codecs' => ['g722', 'pcmu', 'pcma'],
        ] + $s);
        $this->assertTrue($saveProv['success'], (string) ($saveProv['message'] ?? ''));
        $this->assertSame('pcma,pcmu,g722', getSystemSetting('provision_codecs'));

        $ctx = PhoneProvisionService::buildContext($phone, $user);
        $this->assertSame(['pcma', 'pcmu', 'g722'], $ctx['codecs']);

        // Vendor templates respect the exact order from buildContext().
        $yealink = (new YealinkTemplate())->render($ctx);
        $this->assertStringContainsString('account.1.codec.pcma.priority = 1', $yealink);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 2', $yealink);
        $this->assertStringContainsString('account.1.codec.g722.priority = 3', $yealink);

        $grandstream = (new GrandstreamTemplate())->render($ctx);
        $this->assertStringContainsString('<P57>8</P57>', $grandstream); // PCMA
        $this->assertStringContainsString('<P58>0</P58>', $grandstream); // PCMU
        $this->assertStringContainsString('<P59>9</P59>', $grandstream); // G.722

        $snom = (new SnomTemplate())->render($ctx);
        $this->assertStringContainsString('pcma,pcmu,g722', $snom);

        // Changing priority in /asterisk-settings dynamically updates buildContext() without re-saving /phones!
        $res2 = AsteriskSettingsService::saveSettings([
            'csrf_token' => 'codec-priority-csrf',
            'codecs' => ['opus'],
            'wired_codecs' => ['g722', 'ulaw', 'alaw'],
        ]);
        $this->assertTrue($res2['success'], (string) ($res2['error'] ?? ''));
        $ctx2 = PhoneProvisionService::buildContext($phone, $user);
        $this->assertSame(['g722', 'pcmu', 'pcma'], $ctx2['codecs']);

        // Region codec overrides also follow the PBX priority order.
        $validated = PhoneRegionService::validate(['codecs' => ['pcma', 'g722', 'pcmu']]);
        $this->assertSame('g722,pcmu,pcma', $validated['codecs']);
    }

    public function testFreshInstallSeedAndStaticEndpointsMatchDefaultWiredCodecs(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $seed = (string) file_get_contents($repoRoot . '/db/seed.sql');
        $this->assertStringContainsString(
            "('pjsip_wired_codecs','" . CodecPriority::DEFAULT_WIRED . "')",
            $seed,
            'db/seed.sql must seed pjsip_wired_codecs with CodecPriority::DEFAULT_WIRED'
        );

        $staticConf = (string) file_get_contents($repoRoot . '/conf/asterisk/pbx/pjsip_endpoints.conf');
        $this->assertMatchesRegularExpression(
            '/\[endpoint-sip\]\(!\).*?allow=' . preg_quote(CodecPriority::DEFAULT_WIRED, '/') . '\n/s',
            $staticConf,
            'conf/asterisk/pbx/pjsip_endpoints.conf [endpoint-sip] must match CodecPriority::DEFAULT_WIRED'
        );
    }
}
