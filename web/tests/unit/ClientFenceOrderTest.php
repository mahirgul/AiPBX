<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/ClientFenceOrderService.php';

final class ClientFenceOrderTest extends TestCase
{
    use \ResetsSuperglobals;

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
        $pluginDirBefore = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        $pluginDir = sys_get_temp_dir() . '/clientfence-order-test-' . bin2hex(random_bytes(6));
        mkdir($pluginDir . '/clientfence-orders/admin', 0755, true);
        $providerManifest = [
            'slug' => 'clientfence-orders',
            'hooks' => ['configures' => 'clientfence_sip_orders', 'settings_validate' => true],
            'settings_schema' => array_map(static fn(string $key): array => ['key' => $key, 'type' => 'number'],
                ['extension_start', 'extension_end', 'permission_group', 'outbound_group']),
        ];
        file_put_contents($pluginDir . '/clientfence-orders/plugin.json', json_encode($providerManifest, JSON_THROW_ON_ERROR));
        file_put_contents($pluginDir . '/clientfence-orders/admin/validate-settings.php', '<?php return [ClientFenceOrderService::class, "validateSettings"];');
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $pluginDir);
        PluginManager::resetCache();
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
            putenv("AIPBX_CLIENTFENCE_PERMISSION_GROUP={$group}");
            $first = ClientFenceOrderService::process($owner, $order, 'activate', $csrf);
            $this->assertSame(['extension' => (string) $range, 'state' => 'active', 'enabled' => true, 'pending_apply' => true], $first);
            $userId = DBHelper::fetchColumn('SELECT user_id FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?', [$owner, $order]);
            $this->assertGreaterThan(0, $userId);
            $this->assertSame($first, ClientFenceOrderService::process($owner, $order, 'activate', $csrf));
            $this->assertSame(1, (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_users WHERE extension = ?', [$range]));
            $settings = ['extension_start' => $range, 'extension_end' => $range, 'permission_group' => $group, 'outbound_group' => 81];
            $this->assertTrue(PluginManager::savePluginSettings('clientfence-orders', $settings, $csrf)['success']);
            $this->assertFalse(PluginManager::savePluginSettings('clientfence-orders', ['extension_start' => $range + 1], $csrf)['success']);
            $this->assertSame((string) $range, PluginManager::getSetting('clientfence-orders', 'extension_start'));
            $db->exec("UPDATE sys_plugins SET enabled = 0 WHERE slug = 'clientfence-orders'");
            PluginManager::resetCache();
            try {
                ClientFenceOrderService::process($owner, $order, 'pairing', $csrf);
                $this->fail('A disabled order provider issued pairing credentials.');
            } catch (DomainException $e) {
                $this->assertSame(503, $e->getCode());
            }
            $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'clientfence-orders'");
            PluginManager::resetCache();

            try {
                ClientFenceOrderService::process($owner + 1, $order, 'suspend', $csrf);
                $this->fail('A second token was able to suspend this order.');
            } catch (DomainException $e) {
                $this->assertSame(404, $e->getCode());
            }
            $pairing = ClientFenceOrderService::process($owner, $order, 'pairing', $csrf);
            $this->assertSame((string) $range, $pairing['extension']);
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $pairing['qr_data_uri']);

            $previousSecret = SIPHelper::getSettingsMap($range)['secret'];
            $pending = null;
            try {
                ClientFenceOrderService::process($owner, $order, 'suspend', $csrf, static function () use ($owner, $order, $csrf, &$pending): void {
                    $pending = ClientFenceOrderService::process($owner, $order, 'status', $csrf);
                    throw new RuntimeException('Simulated Asterisk failure after commit');
                });
                $this->fail('Live SIP failure was reported as success.');
            } catch (ClientFenceLiveSipException $e) {
                $this->assertSame(503, $e->getCode());
                $this->assertSame('suspended', $e->order['state']);
                $this->assertFalse($e->order['enabled']);
                $this->assertSame('unconfirmed', $e->order['live_sip_deactivation']);
                $this->assertSame($e->order, ClientFenceOrderService::process($owner, $order, 'status', $csrf));
            }
            $this->assertSame('pending', $pending['live_sip_deactivation']);
            $this->assertSame('suspended', $pending['state']);
            $this->assertFalse($pending['enabled']);
            $suspendedSecret = SIPHelper::getSettingsMap($range)['secret'];
            $suspended = ClientFenceOrderService::process($owner, $order, 'suspend', $csrf);
            $this->assertSame('confirmed', $suspended['live_sip_deactivation']);
            $this->assertSame($suspended, ClientFenceOrderService::process($owner, $order, 'status', $csrf));
            $this->assertSame($suspendedSecret, SIPHelper::getSettingsMap($range)['secret']);
            $this->assertNotSame($previousSecret, $suspendedSecret);
            $this->assertSame($suspendedSecret, DBHelper::fetchColumn('SELECT sip_password FROM sys_users WHERE id = ?', [$userId]));
            $this->assertSame('suspended', $suspended['state']);
            $this->assertFalse($suspended['enabled']);
            $this->assertSame(0, (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_user_qr_tokens WHERE user_id = ?', [$userId]));
            $this->assertActivationRefused($owner, $order, $csrf);
            $this->assertTrue(ClientFenceOrderService::process($owner, $order, 'resume', $csrf)['enabled']);
            $this->assertNull(ClientFenceOrderService::process($owner, $order, 'status', $csrf)['live_sip_deactivation']);
            $this->assertNotSame($suspendedSecret, SIPHelper::getSettingsMap($range)['secret']);
            $cancelled = ClientFenceOrderService::process($owner, $order, 'cancel', $csrf);
            $this->assertSame('cancelled', $cancelled['state']);
            $this->assertFalse($cancelled['enabled']);
            $this->assertSame($cancelled, ClientFenceOrderService::process($owner, $order, 'cancel', $csrf));
            $neverActivated = ClientFenceOrderService::process($owner, $order + 1, 'cancel', $csrf);
            $this->assertNull($neverActivated['extension']);
            $this->assertActivationRefused($owner, $order + 1, $csrf);
            $deleted = ClientFenceOrderService::process($owner, $order, 'delete', $csrf);
            $this->assertNull($deleted['extension']);
            $this->assertNull(internalNumberOwner((string) $range));
            $this->assertSame($deleted['state'], ClientFenceOrderService::process($owner, $order, 'delete', $csrf)['state']);
        } finally {
            if ($pluginInstalled) {
                $db->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'clientfence-orders'");
                $db->exec("DELETE FROM sys_plugins WHERE slug = 'clientfence-orders'");
                PluginManager::resetCache();
            }
            putenv($pluginDirBefore === false ? 'AIPBX_CUSTOM_PLUGINS_DIR' : 'AIPBX_CUSTOM_PLUGINS_DIR=' . $pluginDirBefore);
            unlink($pluginDir . '/clientfence-orders/admin/validate-settings.php');
            unlink($pluginDir . '/clientfence-orders/plugin.json');
            rmdir($pluginDir . '/clientfence-orders/admin');
            rmdir($pluginDir . '/clientfence-orders');
            rmdir($pluginDir);
            PluginManager::resetCache();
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
    public function testRotatingDedicatedKeyKeepsTheOrderOwner(): void
    {
        $csrf = getCSRFToken();
        $token = ApiTokenService::create(['name' => 'ClientFence rotation test', 'csrf_token' => $csrf, 'scopes' => ['clientfence:write']]);
        $this->assertTrue($token['success']);
        try {
            $id = (int) $token['id'];
            $replacement = ApiTokenService::rotateClientFenceKey($id, $csrf);
            $this->assertTrue($replacement['success']);
            $this->assertNotSame($token['raw_token'], $replacement['raw_token']);
            $this->assertSame(hash('sha256', $replacement['raw_token']),
                DBHelper::fetchColumn('SELECT token_hash FROM sys_api_tokens WHERE id = ?', [$id]));
            $this->assertFalse(DBHelper::fetchColumn('SELECT id FROM sys_api_tokens WHERE token_hash = ?', [hash('sha256', $token['raw_token'])]));
        } finally {
            ApiTokenService::delete((int) $token['id'], $csrf);
        }
    }

    public function testUninstallingProviderClearsLegacySettingsAndBearerTokenAttributesAuditActor(): void
    {
        $db = getDB();
        $csrf = getCSRFToken();
        $pluginDirBefore = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        $pluginDir = sys_get_temp_dir() . '/clientfence-uninstall-test-' . bin2hex(random_bytes(6));
        mkdir($pluginDir . '/clientfence-orders', 0755, true);
        file_put_contents($pluginDir . '/clientfence-orders/plugin.json', json_encode([
            'slug' => 'clientfence-orders',
            'hooks' => ['configures' => 'clientfence_sip_orders'],
        ], JSON_THROW_ON_ERROR));
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $pluginDir);
        PluginManager::resetCache();

        $savedSettings = [];
        $legacyKeys = ['clientfence_extension_start', 'clientfence_extension_end', 'clientfence_permission_group', 'clientfence_outbound_group'];
        foreach ($legacyKeys as $k) {
            $savedSettings[$k] = DBHelper::fetchColumn('SELECT setting_value FROM sys_settings WHERE setting_key = ?', [$k]);
        }
        $token = ApiTokenService::create(['name' => 'CF Audit Test', 'csrf_token' => $csrf, 'scopes' => ['clientfence:write']]);
        $this->assertTrue($token['success']);

        try {
            DBHelper::insert('sys_plugins', [
                'slug' => 'clientfence-orders',
                'name' => 'ClientFence SIP Orders',
                'version' => '0.1.0',
                'enabled' => 1,
            ]);
            foreach ($legacyKeys as $k) {
                $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, '990100']);
            }
            PluginManager::resetCache();
            $uninstall = PluginManager::uninstall('clientfence-orders', $csrf);
            $this->assertTrue($uninstall['success']);
            foreach ($legacyKeys as $k) {
                $this->assertFalse(DBHelper::fetchColumn('SELECT setting_value FROM sys_settings WHERE setting_key = ?', [$k]));
            }

            $script = sprintf(
                'require %s; require_once %s; $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . %s; $_SERVER["REMOTE_ADDR"] = "127.0.0.1"; ApiRequestContext::authenticate("clientfence:write"); echo json_encode(["actor" => $GLOBALS["AIPBX_AUDIT_ACTOR"] ?? null, "role" => $_SESSION["user_role"] ?? null]);',
                var_export(dirname(__DIR__) . '/bootstrap.php', true),
                var_export(dirname(__DIR__, 2) . '/src/core/ApiRequestContext.php', true),
                var_export($token['raw_token'], true)
            );
            $cmd = [PHP_BINARY, '-r', $script];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($proc);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, $stderr);
            $decoded = json_decode((string) $stdout, true);
            $this->assertSame('[API: CF Audit Test]', $decoded['actor'] ?? null);
            $this->assertNull($decoded['role'] ?? null);
        } finally {
            $db->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'clientfence-orders'");
            $db->exec("DELETE FROM sys_plugins WHERE slug = 'clientfence-orders'");
            foreach ($savedSettings as $k => $v) {
                if ($v === false) {
                    $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?')->execute([$k]);
                } else {
                    $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, (string) $v]);
                }
            }
            ApiTokenService::delete((int) $token['id'], $csrf);
            putenv($pluginDirBefore === false ? 'AIPBX_CUSTOM_PLUGINS_DIR' : 'AIPBX_CUSTOM_PLUGINS_DIR=' . $pluginDirBefore);
            @unlink($pluginDir . '/clientfence-orders/plugin.json');
            @rmdir($pluginDir . '/clientfence-orders');
            @rmdir($pluginDir);
            PluginManager::resetCache();
        }
    }

    private function assertActivationRefused(int $owner, int $order, string $csrf): void
    {
        try {
            ClientFenceOrderService::process($owner, $order, 'activate', $csrf);
            $this->fail('Activate accepted an inactive order.');
        } catch (DomainException $e) {
            $this->assertSame(409, $e->getCode());
        }
    }

}
