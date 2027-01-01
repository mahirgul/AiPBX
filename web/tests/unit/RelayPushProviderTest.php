<?php

use PHPUnit\Framework\TestCase;
use App\Services\Push\CompositePushProvider;
use App\Services\Push\PushService;
use App\Services\Push\RelayPushProvider;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/push/PushService.php';
require_once __DIR__ . '/../../src/services/PushSettingsService.php';
require_once __DIR__ . '/../../src/services/MobileAuthService.php';

final class RelayPushProviderTest extends TestCase
{
    public function testNormalizeRelayUrlAcceptsPublicHttpsAndRejectsUnsafeTargets(): void
    {
        $this->assertSame('https://push.aipbx.bid', RelayPushProvider::normalizeRelayUrl(''));
        $this->assertSame('https://push.aipbx.bid', RelayPushProvider::normalizeRelayUrl('https://push.aipbx.bid/'));
        $this->assertSame('', RelayPushProvider::normalizeRelayUrl('http://push.aipbx.bid'));
        $this->assertSame('', RelayPushProvider::normalizeRelayUrl('https://127.0.0.1'));
        $this->assertSame('', RelayPushProvider::normalizeRelayUrl('https://10.8.0.1'));
        $this->assertSame('', RelayPushProvider::normalizeRelayUrl('https://169.254.169.254'));
        $this->assertSame('', RelayPushProvider::normalizeRelayUrl('https://localhost'));
        $this->assertSame('', RelayPushProvider::normalizeRelayUrl('https://push.aipbx.bid?foo=1'));
    }

    public function testBuildRelayBodyStripsApsAndSetsChannelFlags(): void
    {
        $apns = new RelayPushProvider('apns', 'https://push.aipbx.bid');
        $body = $apns->buildRelayBody(str_repeat('a', 64), [
            'action' => 'incoming_call',
            'caller_id' => '1002',
            'aps' => 'injected',
        ], true);

        $this->assertSame('apns', $body['platform']);
        $this->assertTrue($body['voip']);
        $this->assertArrayNotHasKey('aps', $body['payload']);
        $this->assertSame('1002', $body['payload']['caller_id']);

        $fcm = new RelayPushProvider('fcm', 'https://push.aipbx.bid');
        $fcmBody = $fcm->buildRelayBody('fcm_token_sample_1234567890', ['action' => 'new_message', 'title' => 'Hi'], true);
        $this->assertSame('fcm', $fcmBody['platform']);
        $this->assertFalse($fcmBody['voip']);
        $this->assertSame('Hi', $fcmBody['payload']['title']);
    }

    public function testSaveSettingsAcceptsRelayModesWithoutPrivateKeysAndComposesProvider(): void
    {
        $db = getDB();
        $_SESSION['user_id'] = null;
        $keysToRestore = [
            'push_enabled',
            'push_provider',
            'push_relay_url',
            'push_apns_enabled',
            'push_apns_mode',
            'push_wait_seconds',
        ];
        $before = [];
        foreach ($keysToRestore as $k) {
            $before[$k] = getSystemSetting($k, null);
        }

        try {
            $badUrl = PushSettingsService::saveSettings([
                'push_enabled' => '1',
                'push_provider' => 'relay',
                'push_apns_mode' => 'relay',
                'push_relay_url' => 'http://127.0.0.1:8787',
            ]);
            $this->assertFalse($badUrl['success']);

            $ok = PushSettingsService::saveSettings([
                'push_enabled' => '1',
                'push_provider' => 'relay',
                'push_apns_mode' => 'relay',
                'push_relay_url' => 'https://push.aipbx.bid',
                'push_wait_seconds' => '8',
            ]);
            $this->assertTrue($ok['success'], $ok['error'] ?? '');
            $this->assertSame('relay', PushService::resolvedApnsMode());
            $this->assertTrue(PushService::isEnabled());

            $provider = PushService::getProvider();
            $this->assertInstanceOf(CompositePushProvider::class, $provider);
            $this->assertSame('fcm+apns', $provider->getIdentifier());
            $this->assertTrue($provider->isConfigured());
        } finally {
            $up = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $del = $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?');
            foreach ($before as $k => $v) {
                if ($v === null) {
                    $del->execute([$k]);
                } else {
                    $up->execute([$k, (string)$v]);
                }
            }
            resetSystemSettingsCache();
            PushService::setProvider(null);
            $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'push_settings'");
        }
    }

    public function testMobileLoginUsesCachedRelayFcmClientConfig(): void
    {
        $db = getDB();
        $keysToRestore = ['push_enabled', 'push_provider', 'push_relay_url', 'push_relay_fcm_cache'];
        $before = [];
        foreach ($keysToRestore as $k) {
            $before[$k] = getSystemSetting($k, null);
        }

        try {
            $up = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $up->execute(['push_enabled', '1']);
            $up->execute(['push_provider', 'relay']);
            $up->execute(['push_relay_url', 'https://push.aipbx.bid']);
            $up->execute(['push_relay_fcm_cache', json_encode([
                'relay_url' => 'https://push.aipbx.bid',
                'project_id' => 'relay-demo-proj',
                'app_id' => '1:111:android:222',
                'api_key' => 'sample-public-client-key',
                'sender_id' => '111',
                'fetched_at' => time(),
            ])]);
            resetSystemSettingsCache();
            RelayPushProvider::clearMemoryCache();

            $resp = MobileAuthService::buildLoginResponse([
                'id' => 1,
                'username' => 'tester',
                'full_name' => 'Tester',
                'email' => 't@example.com',
                'extension' => '1001',
                'role' => 'user',
                'allowed_phone_mode' => 'mobil',
                'sip_password' => 'secret',
            ]);
            $this->assertTrue($resp['push_config']['enabled']);
            $this->assertSame('fcm', $resp['push_config']['provider']);
            $this->assertSame('relay-demo-proj', $resp['push_config']['fcm_project_id']);
            $this->assertSame('1:111:android:222', $resp['push_config']['fcm_app_id']);
            $this->assertSame('111', $resp['push_config']['fcm_sender_id']);
        } finally {
            $up = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $del = $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?');
            foreach ($before as $k => $v) {
                if ($v === null) {
                    $del->execute([$k]);
                } else {
                    $up->execute([$k, (string)$v]);
                }
            }
            resetSystemSettingsCache();
            RelayPushProvider::clearMemoryCache();
        }
    }
}
