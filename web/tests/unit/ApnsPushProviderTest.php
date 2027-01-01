<?php

use PHPUnit\Framework\TestCase;
use App\Services\Push\ApnsPushProvider;
use App\Services\Push\CompositePushProvider;
use App\Services\Push\PushProviderInterface;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/push/PushService.php';
require_once __DIR__ . '/../../src/services/push/PushBadgeService.php';
require_once __DIR__ . '/../../src/services/PushSettingsService.php';

/**
 * iOS push (APNs): the ES256 provider token, the request the app receives
 * (chat category for the Reply action, VoIP push for calls) and the routing
 * between FCM and APNs when both channels are on.
 */
final class ApnsPushProviderTest extends TestCase
{
    private static function newEcKey(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);
        return [$pem, openssl_pkey_get_details($key)['key']];
    }

    private static function rawToDer(string $raw): string
    {
        $int = function (string $i): string {
            $i = ltrim($i, "\x00");
            if (ord($i[0]) & 0x80) {
                $i = "\x00" . $i;
            }
            return "\x02" . chr(strlen($i)) . $i;
        };
        $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
        return "\x30" . chr(strlen($seq)) . $seq;
    }

    private function provider(string $pem = 'unused'): ApnsPushProvider
    {
        return new ApnsPushProvider('ABC123DEFG', 'TEAM123456', 'com.mhrgl.AiPBX', $pem, 'sandbox');
    }

    public function testJwtIsAValidEs256SignatureWithAppleClaims(): void
    {
        [$pem, $pub] = self::newEcKey();
        // Many runs: a DER integer with a leading zero or a short R/S must still give 64 bytes.
        for ($i = 0; $i < 50; $i++) {
            $jwt = ApnsPushProvider::signJwt($pem, 'ABC123DEFG', 'TEAM123456', 1700000000 + $i);
            [$h, $c, $s] = explode('.', $jwt);
            $raw = base64_decode(strtr($s, '-_', '+/'));
            $this->assertSame(64, strlen($raw));
            $this->assertSame(1, openssl_verify("$h.$c", self::rawToDer($raw), $pub, OPENSSL_ALGO_SHA256));
        }
        $this->assertSame(['alg' => 'ES256', 'kid' => 'ABC123DEFG'], json_decode(base64_decode(strtr($h, '-_', '+/')), true));
        $this->assertSame('TEAM123456', json_decode(base64_decode(strtr($c, '-_', '+/')), true)['iss']);
    }

    public function testChatMessageUsesTheReplyCategoryAndConversationKeys(): void
    {
        [$headers, $body] = $this->provider()->buildRequest([
            'action' => 'new_message',
            'title' => 'Ali',
            'body' => 'Merhaba',
            'conversation_id' => '12',
        ], false);

        $this->assertSame('com.mhrgl.AiPBX', $headers['apns-topic']);
        $this->assertSame('alert', $headers['apns-push-type']);
        $this->assertSame('chat_12', $headers['apns-collapse-id']);
        $this->assertSame('CHAT_MESSAGE', $body['aps']['category']);
        $this->assertSame('conv_12', $body['aps']['thread-id']);
        $this->assertSame(['title' => 'Ali', 'body' => 'Merhaba'], $body['aps']['alert']);
        // ChatNotifications.swift reads conversation_id as a number.
        $this->assertSame(12, $body['conversation_id']);
        $this->assertSame('Ali', $body['chat_title']);
    }

    public function testExternalInboxPushUsesExternalCategoryAndThreadWithoutCollapse(): void
    {
        [$headers, $body] = $this->provider()->buildRequest([
            'action' => 'new_message',
            'title' => 'WhatsApp',
            'body' => 'Jane: Need help',
            'conversation_id' => '99',
            'system_event' => 'app_notice',
            'external_channel' => 'whatsapp',
            'external_thread_id' => '42',
        ], false);

        $this->assertArrayNotHasKey('apns-collapse-id', $headers);
        $this->assertSame('EXTERNAL_MESSAGE', $body['aps']['category']);
        $this->assertSame('ext_whatsapp_42', $body['aps']['thread-id']);
        $this->assertSame('whatsapp', $body['external_channel']);
        $this->assertSame('42', $body['external_thread_id']);
        $this->assertSame(99, $body['conversation_id']);
    }

    public function testReadOnlyAppNoticeOmitsChatReplyCategory(): void
    {
        [$headers, $body] = $this->provider()->buildRequest([
            'action' => 'new_message',
            'title' => 'Support',
            'body' => 'Ticket #42 updated',
            'conversation_id' => '55',
            'system_event' => 'app_notice',
        ], false);

        $this->assertSame('chat_55', $headers['apns-collapse-id']);
        $this->assertArrayNotHasKey('category', $body['aps']);
        $this->assertSame('conv_55', $body['aps']['thread-id']);
    }

    public function testIncomingCallGoesAsVoipPushToTheVoipTopic(): void
    {
        [$headers, $body] = $this->provider()->buildRequest([
            'action' => 'incoming_call',
            'caller_id' => '1002',
            'caller_name' => 'Veli',
        ], true);

        $this->assertSame('com.mhrgl.AiPBX.voip', $headers['apns-topic']);
        $this->assertSame('voip', $headers['apns-push-type']);
        $this->assertArrayHasKey('apns-expiration', $headers);
        $this->assertSame('{}', json_encode($body['aps']));
        $this->assertSame('1002', $body['caller_id']);
        $this->assertSame('Veli', $body['caller_name']);
    }

    public function testIncomingCallWithoutVoipTokenFallsBackToAnAlert(): void
    {
        [$headers, $body] = $this->provider()->buildRequest([
            'action' => 'incoming_call',
            'caller_id' => '1002',
            'caller_name' => '',
        ], false);

        $this->assertSame('alert', $headers['apns-push-type']);
        $this->assertSame('1002', $body['aps']['alert']['body']);
        $this->assertNotSame('', $body['aps']['alert']['title']);
    }

    public function testDeviceTokenChoice(): void
    {
        $voip = str_repeat('ab', 32);
        $alert = str_repeat('cd', 32);
        $p = $this->provider();
        // A device without any APNs-shaped token is skipped (no network call).
        $this->assertNull($p->sendToDevice(['fcm_token' => 'fcm:APA91b', 'voip_token' => null], ['action' => 'new_message']));
        $this->assertTrue(ApnsPushProvider::looksLikeApnsToken($voip));
        $this->assertTrue(ApnsPushProvider::looksLikeApnsToken($alert));
        $this->assertFalse(ApnsPushProvider::looksLikeApnsToken('dGVzdA:APA91bHPRgkF'));
    }

    public function testCompositeRoutesRawTokensByShapeAndSumsDeliveries(): void
    {
        $fake = function (string $id) {
            return new class($id) implements PushProviderInterface {
                public array $tokens = [];
                public function __construct(private string $id) {}
                public function getIdentifier(): string { return $this->id; }
                public function isConfigured(): bool { return true; }
                public function sendToExtension(string $extension, array $payload = []): array
                {
                    return ['success' => true, 'delivered' => 1, 'failed' => 0, 'errors' => []];
                }
                public function sendToToken(string $token, array $payload = []): array
                {
                    $this->tokens[] = $token;
                    return ['success' => true, 'message' => $this->id];
                }
            };
        };
        $fcm = $fake('fcm');
        $apns = $fake('apns');
        $c = new CompositePushProvider([$fcm, $apns]);

        $this->assertSame('fcm+apns', $c->getIdentifier());
        $this->assertSame('apns', $c->sendToToken(str_repeat('0f', 32))['message']);
        $this->assertSame('fcm', $c->sendToToken('dGVzdA:APA91bHPRgkF')['message']);
        $this->assertSame(2, $c->sendToExtension('1001')['delivered']);
    }

    public function testSaveRejectsApnsWithoutIdsOrWithANonEcKey(): void
    {
        $_SESSION['user_id'] = null;
        $res = PushSettingsService::saveSettings([
            'push_enabled' => '1',
            'push_provider' => 'none',
            'push_apns_enabled' => '1',
            'push_apns_key_id' => 'short',
            'push_apns_team_id' => 'TEAM123456',
        ]);
        $this->assertFalse($res['success']);

        $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($rsa, $rsaPem);
        $res = PushSettingsService::saveSettings([
            'push_enabled' => '1',
            'push_provider' => 'none',
            'push_apns_enabled' => '1',
            'push_apns_key_id' => 'ABC123DEFG',
            'push_apns_team_id' => 'TEAM123456',
            'push_apns_key' => $rsaPem,
        ]);
        $this->assertFalse($res['success']);
    }

    public function testSaveKeepsTheStoredKeyWhenTheFieldIsEmpty(): void
    {
        $db = getDB();
        $_SESSION['user_id'] = null;
        [$pem] = self::newEcKey();
        $base = [
            'push_enabled' => '1',
            'push_provider' => 'none',
            'push_apns_enabled' => '1',
            'push_apns_key_id' => 'abc123defg',
            'push_apns_team_id' => 'TEAM123456',
            'push_apns_environment' => 'sandbox',
        ];

        $res = PushSettingsService::saveSettings($base + ['push_apns_key' => $pem]);
        $this->assertTrue($res['success'], $res['error'] ?? '');
        $res = PushSettingsService::saveSettings($base);
        $this->assertTrue($res['success'], $res['error'] ?? '');

        $storedKey = (string) getSystemSetting('push_apns_key', '');
        $this->assertStringStartsWith('sb1:', $storedKey);
        require_once __DIR__ . '/../../src/secret_box.php';
        $this->assertSame(trim($pem), SecretBox::decrypt($storedKey));

        $loadedProvider = new \App\Services\Push\ApnsPushProvider();
        $this->assertTrue($loadedProvider->isConfigured());

        $this->assertSame('ABC123DEFG', (string) getSystemSetting('push_apns_key_id', ''));
        $this->assertSame('sandbox', (string) getSystemSetting('push_apns_environment', ''));

        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'push\\_apns\\_%' OR setting_key = 'push_enabled'");
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'push_settings'");
    }

    public function testAlertPushIncludesValidIntegerBadgeAndOmitsInvalidOrVoipBadges(): void
    {
        [, $body] = $this->provider()->buildRequest([
            'action' => 'external_message',
            'title' => 'WhatsApp',
            'body' => 'Hello',
            'external_channel' => 'whatsapp',
            'external_thread_id' => '99',
            'badge' => '7',
        ], false);
        $this->assertSame(7, $body['aps']['badge']);

        [, $zeroBody] = $this->provider()->buildRequest([
            'action' => 'new_message',
            'title' => 'Ali',
            'body' => 'Hi',
            'badge' => '0',
        ], false);
        $this->assertSame(0, $zeroBody['aps']['badge']);

        foreach (['-1', 'abc', '1.5', '100000', ''] as $bad) {
            [, $badBody] = $this->provider()->buildRequest([
                'action' => 'new_message',
                'title' => 'Ali',
                'body' => 'Hi',
                'badge' => $bad,
            ], false);
            $this->assertArrayNotHasKey('badge', $badBody['aps'], "bad badge {$bad} must be omitted");
        }

        [, $voipBody] = $this->provider()->buildRequest([
            'action' => 'incoming_call',
            'caller_id' => '1001',
            'badge' => '5',
        ], true);
        $this->assertSame('{}', json_encode($voipBody['aps']));
    }

    public function testPushBadgeServiceCountsUnreadChatVoicemailAndActiveApnsDevice(): void
    {
        $db = getDB();
        $ext = '98765';
        $peer = '98766';
        $convId = 0;

        try {
            $db->prepare("DELETE FROM sys_mobile_devices WHERE extension = ?")->execute([$ext]);
            $this->assertFalse(\App\Services\Push\PushBadgeService::hasActiveApnsDevice($ext, $db));

            $db->prepare(
                "INSERT INTO sys_mobile_devices (user_id, extension, fcm_token, push_type, is_active, created_at, updated_at)
                 VALUES (1, ?, ?, 'apns', 1, NOW(), NOW())"
            )->execute([$ext, str_repeat('a', 64)]);
            $this->assertTrue(\App\Services\Push\PushBadgeService::hasActiveApnsDevice($ext, $db));

            $this->assertNull(\App\Services\Push\PushBadgeService::badgeForAlertAction($ext, 'incoming_call', [], $db));

            $db->prepare(
                "INSERT INTO chat_conversations (type, direct_key, title, avatar_url, description, created_by, created_at, updated_at, is_deleted)
                 VALUES ('direct', ?, '', '', '', ?, NOW(), NOW(), 0)"
            )->execute(['test_badge_' . $ext . '_' . $peer, $peer]);
            $convId = (int) $db->lastInsertId();

            $db->prepare(
                "INSERT INTO chat_participants (conversation_id, extension, role, last_read_message_id, joined_at)
                 VALUES (?, ?, 'member', 0, NOW())"
            )->execute([$convId, $ext]);

            // Two unread messages from peer, one own message (ignored), one deleted (ignored)
            $ins = $db->prepare(
                "INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, is_deleted, created_at)
                 VALUES (?, ?, 'text', ?, ?, NOW())"
            );
            $ins->execute([$convId, $peer, 'msg 1', 0]);
            $ins->execute([$convId, $peer, 'msg 2', 0]);
            $ins->execute([$convId, $ext, 'my own', 0]);
            $ins->execute([$convId, $peer, 'deleted', 1]);

            $this->assertSame(2, \App\Services\Push\PushBadgeService::internalChatUnread($ext, $db));
            $this->assertSame(2, \App\Services\Push\PushBadgeService::badgeForAlertAction($ext, 'new_message', [], $db));
            $this->assertSame(5, \App\Services\Push\PushBadgeService::badgeForAlertAction($ext, 'voicemail', ['new_count' => '3'], $db));

            $enriched = \App\Services\Push\PushBadgeService::enrichApnsPayload($ext, ['action' => 'new_message', 'title' => 'Peer'], $db);
            $this->assertSame('2', $enriched['badge']);
            $preserved = \App\Services\Push\PushBadgeService::enrichApnsPayload($ext, ['action' => 'new_message', 'badge' => '9'], $db);
            $this->assertSame('9', $preserved['badge']);
            $voip = \App\Services\Push\PushBadgeService::enrichApnsPayload($ext, ['action' => 'incoming_call', 'caller_id' => '1000'], $db);
            $this->assertArrayNotHasKey('badge', $voip);
        } finally {
            if ($convId > 0) {
                $db->prepare("DELETE FROM chat_messages WHERE conversation_id = ?")->execute([$convId]);
                $db->prepare("DELETE FROM chat_participants WHERE conversation_id = ?")->execute([$convId]);
                $db->prepare("DELETE FROM chat_conversations WHERE id = ?")->execute([$convId]);
            }
            $db->prepare("DELETE FROM sys_mobile_devices WHERE extension = ?")->execute([$ext]);
        }
    }
}
