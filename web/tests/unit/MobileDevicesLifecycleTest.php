<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/repositories/MyPhoneRepository.php';
require_once __DIR__ . '/../../src/repositories/PushSettingsRepository.php';

final class MobileDevicesLifecycleTest extends TestCase
{
    public function testExpiredRowsAreHiddenAndDeactivateIsScopedToOwner(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_mobile_devices WHERE device_id LIKE 'test-lifecycle-%'");

        try {
            $ins = $db->prepare(
                "INSERT INTO sys_mobile_devices (user_id, extension, fcm_token, push_type, device_id, device_name, platform, app_version, is_active, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), ?)"
            );
            $freshDate = date('Y-m-d H:i:s');
            $staleDate = date('Y-m-d H:i:s', time() - 50 * 86400);

            $ins->execute([1, '1000', 'tok-fresh-0123456789abcdef', 'fcm', 'test-lifecycle-fresh', 'Xiaomi 2611FPNFAG', 'android', '1.86.2', $freshDate]);
            $freshId = (int)$db->lastInsertId();

            $ins->execute([1, '1000', 'tok-stale-0123456789abcdef', 'fcm', 'test-lifecycle-stale', 'Xiaomi 22041216G', 'android', '1.50.5', $staleDate]);
            $ins->execute([1, '1000', null, 'none', 'test-lifecycle-nopush', 'Xiaomi NoPush', 'android', '1.85.5', $freshDate]);

            $list = MyPhoneRepository::getUserMobileDevices(1);
            $ids = array_column($list, 'device_id');
            $this->assertContains('test-lifecycle-fresh', $ids);
            $this->assertNotContains('test-lifecycle-stale', $ids);

            $pushList = PushSettingsRepository::activeMobileDevices();
            $pushTokens = array_column($pushList, 'fcm_token');
            $this->assertContains('tok-fresh-0123456789abcdef', $pushTokens);
            $this->assertNotContains('tok-stale-0123456789abcdef', $pushTokens);
            $this->assertNotContains(null, $pushTokens);

            // Different user cannot deactivate user 1's device
            $this->assertFalse(MyPhoneRepository::deactivateMobileDevice(999999, $freshId));
            // Owner can deactivate it
            $this->assertTrue(MyPhoneRepository::deactivateMobileDevice(1, $freshId));
            $this->assertFalse(MyPhoneRepository::deactivateMobileDevice(1, $freshId));
        } finally {
            $db->exec("DELETE FROM sys_mobile_devices WHERE device_id LIKE 'test-lifecycle-%'");
        }
    }
}
