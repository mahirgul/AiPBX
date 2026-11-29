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
        $group = (int) DBHelper::fetchColumn('SELECT id FROM pbx_permission_groups WHERE is_active = 1 LIMIT 1');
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
        try {
            $first = ClientFenceOrderService::process($owner, $order, 'activate', $csrf);
            $this->assertSame(['extension' => (string) $range, 'state' => 'active', 'enabled' => true, 'pending_apply' => true], $first);
            $userId = DBHelper::fetchColumn('SELECT user_id FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?', [$owner, $order]);
            $this->assertGreaterThan(0, $userId);
            $this->assertSame($first, ClientFenceOrderService::process($owner, $order, 'activate', $csrf));
            $this->assertSame(1, (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_users WHERE extension = ?', [$range]));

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
        }
    }
}
