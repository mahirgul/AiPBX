<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PushSettingsService.php';

/**
 * When a push setting changed, markPendingSync('dialplan') was called: a domain
 * that does not exist + too few arguments → ArgumentCountError, the save died.
 */
final class PushSettingsSaveTest extends TestCase
{
    public function testChangingSettingsMarksGeneralDialplanForSync(): void
    {
        $db = getDB();
        $_SESSION['user_id'] = null;
        $before = (string) getSystemSetting('push_wait_seconds', '8');
        $new = $before === '9' ? 10 : 9;

        $res = PushSettingsService::saveSettings(['push_provider' => 'none', 'push_wait_seconds' => $new]);
        $this->assertTrue($res['success'], $res['error'] ?? '');

        $n = $db->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_id = 'push_settings'")->fetchColumn();
        $this->assertGreaterThan(0, (int) $n);

        PushSettingsService::saveSettings(['push_provider' => 'none', 'push_wait_seconds' => (int) $before]);
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'push_settings'");
    }

    public function testParseGoogleServicesJsonSelectsAndroidClientAndExtractsKeys(): void
    {
        $multiClient = json_encode([
            'project_info' => [
                'project_number' => '1022332601167',
                'project_id'     => 'kobimate-pbx',
            ],
            'client' => [
                [
                    'client_info' => [
                        'mobilesdk_app_id'    => '1:1022332601167:android:111111',
                        'android_client_info' => ['package_name' => 'com.other.app'],
                    ],
                    'api_key' => [['current_key' => 'AIzaOtherKey']],
                ],
                [
                    'client_info' => [
                        'mobilesdk_app_id'    => '1:1022332601167:android:d9ab0e4bd08e260304bb3a',
                        'android_client_info' => ['package_name' => 'com.mhrgl.AiPBX'],
                    ],
                    'api_key' => [['current_key' => 'AIzaExpectedAiPbxKey123']],
                ],
            ],
        ]);

        $parsed = PushSettingsService::parseGoogleServicesJson((string) $multiClient);
        $this->assertSame([
            'project_id'   => 'kobimate-pbx',
            'sender_id'    => '1022332601167',
            'app_id'       => '1:1022332601167:android:d9ab0e4bd08e260304bb3a',
            'api_key'      => 'AIzaExpectedAiPbxKey123',
            'package_name' => 'com.mhrgl.AiPBX',
        ], $parsed);

        $this->assertNull(PushSettingsService::parseGoogleServicesJson('not json'));
        $this->assertNull(PushSettingsService::parseGoogleServicesJson('{"project_info":{"project_id":"x"}}'));
        $this->assertNull(PushSettingsService::parseGoogleServicesJson(json_encode([
            'project_info' => ['project_id' => 'x'],
            'client'       => [['client_info' => ['mobilesdk_app_id' => '1:2:android:3'], 'api_key' => []]],
        ]) ?: ''));
    }

    public function testSaveSettingsFillsClientParamsFromGoogleServicesJson(): void
    {
        $db = getDB();
        $_SESSION['user_id'] = null;
        $keysToRestore = ['push_provider', 'push_enabled', 'push_fcm_project_id', 'push_fcm_app_id', 'push_fcm_api_key', 'push_fcm_sender_id'];
        $before = [];
        foreach ($keysToRestore as $k) {
            $before[$k] = getSystemSetting($k, '');
        }

        $gs = (string) json_encode([
            'project_info' => ['project_number' => '9988776655', 'project_id' => 'demo-pbx'],
            'client' => [[
                'client_info' => [
                    'mobilesdk_app_id'    => '1:9988776655:android:abcdef123456',
                    'android_client_info' => ['package_name' => 'com.mhrgl.AiPBX'],
                ],
                'api_key' => [['current_key' => 'AIzaDemoKeyFromGsJson']],
            ]],
        ]);

        try {
            $bad = PushSettingsService::saveSettings([
                'push_enabled'                   => '0',
                'push_provider'                  => 'none',
                'push_fcm_google_services_json'  => '{"bad":true}',
            ]);
            $this->assertFalse($bad['success']);

            $res = PushSettingsService::saveSettings([
                'push_enabled'                   => '0',
                'push_provider'                  => 'fcm',
                'push_fcm_google_services_json'  => $gs,
            ]);
            $this->assertTrue($res['success'], $res['error'] ?? '');
            $this->assertSame('demo-pbx', getSystemSetting('push_fcm_project_id', ''));
            $this->assertSame('1:9988776655:android:abcdef123456', getSystemSetting('push_fcm_app_id', ''));
            $this->assertSame('AIzaDemoKeyFromGsJson', getSystemSetting('push_fcm_api_key', ''));
            $this->assertSame('9988776655', getSystemSetting('push_fcm_sender_id', ''));
        } finally {
            $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach ($before as $k => $v) {
                $stmt->execute([$k, (string) $v]);
            }
            $db->exec("DELETE FROM sys_pending_sync WHERE entity_id = 'push_settings'");
        }
    }
}
