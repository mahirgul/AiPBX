<?php

use PHPUnit\Framework\TestCase;
use App\Services\Push\ApnsPushProvider;
use App\Services\Push\CompositePushProvider;
use App\Services\Push\FcmPushProvider;
use App\Services\Push\PushPayloadSanitizer;
use App\Services\Push\PushService;
use App\Services\Push\RelayPushProvider;
use App\Services\Push\WebPushProvider;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/push/PushService.php';
require_once __DIR__ . '/../../src/services/PushSettingsService.php';
require_once __DIR__ . '/../../src/services/MobileAuthService.php';
require_once __DIR__ . '/../../src/repositories/PushSettingsRepository.php';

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

    public function testPrivacyModeSanitizesIncomingCallChatExternalAndVoicemailPayloads(): void
    {
        // Incoming call: strips caller_id, caller_name, and extra content; keeps wake-up + video flag.
        $call = PushPayloadSanitizer::sanitize([
            'action' => 'incoming_call',
            'caller_id' => '+436641234567',
            'caller_name' => 'Jane Confidential',
            'video' => '1',
            'timestamp' => '1700000001',
        ], true);
        $this->assertSame('incoming_call', $call['action']);
        $this->assertSame('1', $call['privacy']);
        $this->assertSame('1', $call['video']);
        $this->assertArrayNotHasKey('caller_id', $call);
        $this->assertArrayNotHasKey('caller_name', $call);

        // Internal chat: strips sender name, ext, group title, and preview text; keeps opaque conv ID & badge.
        $chat = PushPayloadSanitizer::sanitize([
            'action' => 'new_message',
            'title' => 'Finance Group',
            'body' => 'Wire $50,000 to IBAN AT1234',
            'sender_name' => 'CFO Alice',
            'sender_ext' => '1005',
            'group_title' => 'Finance Group',
            'conversation_id' => '42',
            'conversation_type' => 'group',
            'badge' => '3',
        ], true);
        $this->assertSame('new_message', $chat['action']);
        $this->assertSame('AiPBX', $chat['title']);
        $this->assertSame('New message', $chat['body']);
        $this->assertSame('42', $chat['conversation_id']);
        $this->assertSame('3', $chat['badge']);
        $this->assertArrayNotHasKey('sender_name', $chat);
        $this->assertArrayNotHasKey('sender_ext', $chat);
        $this->assertArrayNotHasKey('group_title', $chat);

        // External inbox (WhatsApp/SMS): strips customer phone in thread_id/app_focus and maps to app_notice.
        $ext = PushPayloadSanitizer::sanitize([
            'action' => 'external_message',
            'title' => 'WhatsApp: +436641234567',
            'body' => 'My medical test results are ready',
            'channel' => 'whatsapp',
            'thread_id' => '+436641234567@s.whatsapp.net',
            'external_channel' => 'whatsapp',
            'external_thread_id' => '+436641234567',
            'app_slug' => 'whatsapp',
            'app_focus' => '+436641234567',
            'badge' => '7',
        ], true);
        $this->assertSame('new_message', $ext['action']);
        $this->assertSame('app_notice', $ext['system_event']);
        $this->assertSame('AiPBX', $ext['title']);
        $this->assertSame('New message', $ext['body']);
        $this->assertSame('7', $ext['badge']);
        foreach (['channel', 'thread_id', 'external_channel', 'external_thread_id', 'app_slug', 'app_focus'] as $k) {
            $this->assertArrayNotHasKey($k, $ext);
        }

        // Voicemail: strips caller, duration, and AI transcript/summary.
        $vm = PushPayloadSanitizer::sanitize([
            'action' => 'voicemail',
            'title' => 'Voicemail',
            'body' => '+905321234567 00:45 — Confidential contract details',
            'caller' => '+905321234567',
            'duration' => '45',
            'new_count' => '2',
            'text' => 'Confidential contract details',
            'badge' => '4',
        ], true);
        $this->assertSame('voicemail', $vm['action']);
        $this->assertSame('AiPBX', $vm['title']);
        $this->assertSame('New voicemail', $vm['body']);
        $this->assertSame('2', $vm['new_count']);
        $this->assertSame('4', $vm['badge']);
        $this->assertArrayNotHasKey('caller', $vm);
        $this->assertArrayNotHasKey('duration', $vm);
        $this->assertArrayNotHasKey('text', $vm);

        // Unknown action fails closed.
        $unknown = PushPayloadSanitizer::sanitize([
            'action' => 'future_secret_event',
            'secret_note' => 'do not leak',
        ], true);
        $this->assertSame('future_secret_event', $unknown['action']);
        $this->assertSame('AiPBX', $unknown['title']);
        $this->assertSame('New notification', $unknown['body']);
        $this->assertArrayNotHasKey('secret_note', $unknown);

        // Disabled mode leaves payload untouched.
        $raw = ['action' => 'incoming_call', 'caller_id' => '1002', 'caller_name' => 'Alice'];
        $this->assertSame($raw, PushPayloadSanitizer::sanitize($raw, false));
    }

    public function testPrivacyModeAppliedAcrossRelayApnsFcmAndWebPushProviders(): void
    {
        $relay = new RelayPushProvider('apns', 'https://push.aipbx.bid', true);
        $relayBody = $relay->buildRelayBody(str_repeat('b', 64), [
            'action' => 'incoming_call',
            'caller_id' => '1009',
            'caller_name' => 'Secret Caller',
        ], true);
        $this->assertArrayNotHasKey('caller_id', $relayBody['payload']);
        $this->assertArrayNotHasKey('caller_name', $relayBody['payload']);
        $this->assertSame('1', $relayBody['payload']['privacy']);

        $apns = new ApnsPushProvider('ABC123DEFG', 'TEAM123456', 'com.mhrgl.AiPBX', 'unused', 'sandbox', true);
        [, $apnsBody] = $apns->buildRequest([
            'action' => 'voicemail',
            'caller' => '+436641234567',
            'text' => 'Private voicemail transcript',
            'body' => '+436641234567 — Private voicemail transcript',
            'badge' => '2',
        ], false);
        $this->assertSame(['title' => 'AiPBX', 'body' => 'New voicemail'], $apnsBody['aps']['alert']);
        $this->assertSame(2, $apnsBody['aps']['badge']);
        $this->assertArrayNotHasKey('caller', $apnsBody);
        $this->assertArrayNotHasKey('text', $apnsBody);

        $fcm = new FcmPushProvider('', '', true);
        $fcmData = $fcm->buildDataPayload([
            'action' => 'new_message',
            'title' => 'Boss',
            'body' => 'Confidential salary PDF attached',
            'sender_name' => 'Boss',
            'conversation_id' => '18',
        ]);
        $this->assertSame('AiPBX', $fcmData['title']);
        $this->assertSame('New message', $fcmData['body']);
        $this->assertSame('', $fcmData['caller_id']);
        $this->assertSame('', $fcmData['caller_name']);
        $this->assertArrayNotHasKey('sender_name', $fcmData);

        $web = new WebPushProvider('', '', '', true);
        $webData = $web->normalizePayload([
            'action' => 'external_message',
            'title' => 'WhatsApp Customer',
            'body' => 'Private order #12345',
            'external_channel' => 'whatsapp',
            'external_thread_id' => '+436641234567',
            'url' => '/apps/whatsapp?focus=%2B436641234567',
        ]);
        $this->assertSame('AiPBX', $webData['title']);
        $this->assertSame('New message', $webData['body']);
        $this->assertSame('/chat', $webData['url']);
        $this->assertStringNotContainsString('436641234567', json_encode($webData) ?: '');
    }

    public function testFreshDefaultsAreOptInOffAndEnableOfficialRelayOptsInCleanly(): void
    {
        $db = getDB();
        $_SESSION['user_id'] = null;
        $keys = [
            'push_enabled',
            'push_provider',
            'push_relay_url',
            'push_privacy_mode',
            'push_apns_enabled',
            'push_apns_mode',
            'push_wait_seconds',
            'push_web_enabled',
        ];
        $before = [];
        foreach ($keys as $k) {
            $before[$k] = getSystemSetting($k, null);
        }

        try {
            $del = $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?');
            foreach ($keys as $k) {
                $del->execute([$k]);
            }
            resetSystemSettingsCache();
            PushService::setProvider(null);

            // Fresh installation defaults: opt-in OFF, zero relay activation.
            $defaults = PushSettingsRepository::currentSettings();
            $this->assertSame('0', $defaults['push_enabled']);
            $this->assertSame('none', $defaults['push_provider']);
            $this->assertSame('0', $defaults['push_apns_enabled']);
            $this->assertSame('none', $defaults['push_apns_mode']);
            $this->assertSame('0', $defaults['push_privacy_mode']);
            $this->assertSame('https://push.aipbx.bid', $defaults['push_relay_url']);
            $this->assertFalse(PushService::isEnabled());

            // Explicit opt-in with Privacy Mode enabled.
            $optIn = PushSettingsService::enableOfficialRelay(true);
            $this->assertTrue($optIn['success'], $optIn['error'] ?? '');
            $this->assertSame('1', getSystemSetting('push_enabled', '0'));
            $this->assertSame('relay', getSystemSetting('push_provider', 'none'));
            $this->assertSame('1', getSystemSetting('push_apns_enabled', '0'));
            $this->assertSame('relay', getSystemSetting('push_apns_mode', 'none'));
            $this->assertSame('1', getSystemSetting('push_privacy_mode', '0'));
            $this->assertTrue(PushService::isEnabled());
            $this->assertTrue(PushPayloadSanitizer::isEnabled());

            // Legacy saveSettings call omitting push_privacy_mode preserves it.
            $keep = PushSettingsService::saveSettings([
                'push_enabled' => '1',
                'push_provider' => 'relay',
                'push_apns_mode' => 'relay',
                'push_wait_seconds' => '15',
            ]);
            $this->assertTrue($keep['success'], $keep['error'] ?? '');
            $this->assertSame('1', getSystemSetting('push_privacy_mode', '0'));

            // Explicit disable of push_privacy_mode works.
            $off = PushSettingsService::saveSettings([
                'push_enabled' => '1',
                'push_provider' => 'relay',
                'push_apns_mode' => 'relay',
                'push_privacy_mode' => '0',
                'push_wait_seconds' => '15',
            ]);
            $this->assertTrue($off['success'], $off['error'] ?? '');
            $this->assertSame('0', getSystemSetting('push_privacy_mode', '1'));
            $this->assertFalse(PushPayloadSanitizer::isEnabled());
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
            PushService::setProvider(null);
            $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'push_settings'");
        }
    }
}
