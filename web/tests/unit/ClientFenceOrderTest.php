<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/ClientFenceOrderService.php';

final class ClientFenceOrderTest extends TestCase
{
    public function testOrderRetriesOwnershipAndLifecycle(): void
    {
        $db = getDB();
        $owner = random_int(1_000_000, 2_000_000);
        $order = random_int(1_000_000, 2_000_000);
        $group = DBHelper::insert('pbx_permission_groups', ['group_name' => 'ClientFence test', 'default_action' => 'deny']);
        $range = 990100;
        while (internalNumberOwner((string) $range) !== null) {
            $range++;
        }
        $env = [
            'AIPBX_CLIENTFENCE_EXTENSION_START' => $range,
            'AIPBX_CLIENTFENCE_EXTENSION_END' => $range,
            'AIPBX_CLIENTFENCE_PERMISSION_GROUP' => $group,
            'AIPBX_CLIENTFENCE_OUTBOUND_GROUP' => 81,
        ];
        $originalEnv = [];
        foreach ($env as $key => $value) {
            $originalEnv[$key] = getenv($key);
            putenv("{$key}={$value}");
        }
        $previousPending = $_SESSION['pending_sync_marked'] ?? null;
        $csrf = getCSRFToken();
        $userId = null;
        $pluginInstalled = false;
        try {
            putenv('AIPBX_CLIENTFENCE_PERMISSION_GROUP=1');
            try {
                ClientFenceOrderService::process($owner, $order, 'activate', $csrf);
                $this->fail('An order was provisioned with the unrestricted default group.');
            } catch (DomainException $e) {
                $this->assertSame(503, $e->getCode());
            }
            DBHelper::insert('sys_plugins', [
                'slug' => 'clientfence-orders',
                'name' => 'ClientFence SIP Orders',
                'version' => '0.1.0',
                'enabled' => 1,
            ]);
            $pluginInstalled = true;
            PluginManager::resetCache();
            foreach (['extension_start' => $range, 'extension_end' => $range, 'permission_group' => $group, 'outbound_group' => 81] as $key => $value) {
                PluginManager::setSetting('clientfence-orders', $key, (string) $value);
            }
            $first = ClientFenceOrderService::process($owner, $order, 'activate', $csrf);
            $this->assertSame(['extension' => (string) $range, 'state' => 'active', 'enabled' => true, 'pending_apply' => true], $first);
            $userId = DBHelper::fetchColumn('SELECT user_id FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?', [$owner, $order]);
            $this->assertGreaterThan(0, $userId);
            $this->assertSame($first, ClientFenceOrderService::process($owner, $order, 'activate', $csrf));
            $this->assertSame(1, (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_users WHERE extension = ?', [$range]));
            PluginManager::setSetting('clientfence-orders', 'extension_start', '');

            try {
                ClientFenceOrderService::process($owner + 1, $order, 'suspend', $csrf);
                $this->fail('A second token was able to suspend this order.');
            } catch (DomainException $e) {
                $this->assertSame(404, $e->getCode());
            }
            $pairing = ClientFenceOrderService::process($owner, $order, 'pairing', $csrf);
            $this->assertSame((string) $range, $pairing['extension']);
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $pairing['qr_data_uri']);

            $suspended = ClientFenceOrderService::process($owner, $order, 'suspend', $csrf);
            $this->assertSame('suspended', $suspended['state']);
            $this->assertFalse($suspended['enabled']);
            $this->assertSame(0, (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_user_qr_tokens WHERE user_id = ?', [$userId]));
            $this->assertSame($suspended, ClientFenceOrderService::process($owner, $order, 'activate', $csrf));
            $this->assertTrue(ClientFenceOrderService::process($owner, $order, 'resume', $csrf)['enabled']);
            $cancelled = ClientFenceOrderService::process($owner, $order, 'cancel', $csrf);
            $this->assertSame('cancelled', $cancelled['state']);
            $this->assertFalse($cancelled['enabled']);
            $this->assertSame($cancelled, ClientFenceOrderService::process($owner, $order, 'cancel', $csrf));
            $neverActivated = ClientFenceOrderService::process($owner, $order + 1, 'cancel', $csrf);
            $this->assertNull($neverActivated['extension']);
            $this->assertSame($neverActivated, ClientFenceOrderService::process($owner, $order + 1, 'activate', $csrf));
        } finally {
            if ($pluginInstalled) {
                $db->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'clientfence-orders'");
                $db->exec("DELETE FROM sys_plugins WHERE slug = 'clientfence-orders'");
                PluginManager::resetCache();
            }
            foreach ($originalEnv as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");
            }
            if ($previousPending === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $previousPending;
            }
            $db->prepare('DELETE FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?')->execute([$owner, $order]);
            $db->prepare('DELETE FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?')->execute([$owner, $order + 1]);
            if ($userId) {
                $db->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ?')->execute([$userId]);
                $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$userId]);
                $db->prepare('DELETE FROM sip WHERE id = ?')->execute([$range]);
                $db->prepare("DELETE FROM sys_pending_sync WHERE entity_id = ? AND entity_type = 'extension'")->execute([$range]);
            }
            $db->prepare('DELETE FROM pbx_permission_groups WHERE id = ?')->execute([$group]);
        }
    }
}
