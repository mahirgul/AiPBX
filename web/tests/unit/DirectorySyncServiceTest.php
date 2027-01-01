<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/DirectorySyncService.php';

final class DirectorySyncServiceTest extends TestCase
{
    private ?int $sourceId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $db = getDB();
        $db->exec('DELETE FROM sys_directory_links');
        $db->exec('DELETE FROM sys_directory_sources');
        $db->exec("DELETE FROM sys_users WHERE username LIKE 'dirtest_%'");
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'extension'");
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec('DELETE FROM sys_directory_links');
        $db->exec('DELETE FROM sys_directory_sources');
        $db->exec("DELETE FROM sys_users WHERE username LIKE 'dirtest_%'");
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'extension'");
        parent::tearDown();
    }

    public function testPlanSyncProtectsDeviceAccountsUnmanagedUsersAndLastAdmin(): void
    {
        $existingUsers = [
            ['id' => 1, 'username' => 'admin', 'email' => 'admin@example.com', 'full_name' => 'Admin', 'role' => 'admin', 'extension' => '1000', 'is_active' => 1, 'is_device' => 0],
            ['id' => 2, 'username' => 'lobby_phone', 'email' => '', 'full_name' => 'Lobby Device', 'role' => 'user', 'extension' => '1001', 'is_active' => 1, 'is_device' => 1],
            ['id' => 3, 'username' => 'local_only', 'email' => 'local@example.com', 'full_name' => 'Local Staff', 'role' => 'user', 'extension' => '', 'is_active' => 1, 'is_device' => 0],
            ['id' => 4, 'username' => 'linked_departed', 'email' => 'gone@example.com', 'full_name' => 'Departed', 'role' => 'user', 'extension' => '1002', 'is_active' => 1, 'is_device' => 0],
        ];
        $links = [
            ['id' => 10, 'source_id' => 1, 'external_id' => 'ext-admin', 'user_id' => 1, 'upstream_enabled' => 1, 'synced_hash' => 'old'],
            ['id' => 11, 'source_id' => 1, 'external_id' => 'ext-device', 'user_id' => 2, 'upstream_enabled' => 1, 'synced_hash' => 'old'],
            ['id' => 12, 'source_id' => 1, 'external_id' => 'ext-gone', 'user_id' => 4, 'upstream_enabled' => 1, 'synced_hash' => 'old'],
        ];
        $upstream = [
            // Attempts to disable and demote the ONLY active admin
            ['external_id' => 'ext-admin', 'username' => 'admin', 'email' => 'admin@example.com', 'full_name' => 'Admin', 'enabled' => false, 'extension' => '', 'groups' => []],
            // Attempts to disable a device-only account
            ['external_id' => 'ext-device', 'username' => 'lobby_phone', 'email' => '', 'full_name' => 'Changed', 'enabled' => false, 'extension' => '', 'groups' => []],
            // Brand-new active user mapped to cc_agent via group
            ['external_id' => 'ext-new', 'username' => 'dirtest_alice', 'email' => 'alice@example.com', 'full_name' => 'Alice', 'enabled' => true, 'extension' => '2105', 'groups' => ['Support-Agents']],
        ];

        $plan = DirectorySyncService::planSync($existingUsers, $links, $upstream, [
            'default_role' => 'user',
            'sync_extensions' => true,
            'deactivate_missing' => true,
            'group_role_map' => ['Support-Agents' => 'cc_agent'],
        ]);

        // Device account skipped, never updated or deactivated
        $skippedReasons = array_column($plan['skipped'], 'reason', 'external_id');
        $this->assertSame('device_account', $skippedReasons['ext-device'] ?? null);

        // Last active admin must stay active=1 and role='admin'
        $warningCodes = array_column($plan['warnings'], 'code');
        $this->assertContains('last_admin_protected', $warningCodes);
        $adminUpdate = null;
        foreach ($plan['update'] as $u) {
            if ((int)$u['user_id'] === 1) {
                $adminUpdate = $u;
            }
        }
        if ($adminUpdate !== null) {
            $this->assertSame(1, $adminUpdate['is_active']);
            $this->assertSame('admin', $adminUpdate['role']);
        }

        // Only linked missing user (ext-gone -> id 4) is deactivated; local_only (id 3) is untouched
        $deactivatedIds = array_column($plan['deactivate'], 'user_id');
        $this->assertSame([4], $deactivatedIds);
        $this->assertNotContains(3, $deactivatedIds);

        // New user gets group-mapped role and extension
        $this->assertCount(1, $plan['create']);
        $this->assertSame('dirtest_alice', $plan['create'][0]['username']);
        $this->assertSame('cc_agent', $plan['create'][0]['role']);
        $this->assertSame('2105', $plan['create'][0]['extension']);
    }

    public function testPlanSyncTwoAdminsAllowsDeactivatingFirstAndProtectsSecond(): void
    {
        $existingUsers = [
            ['id' => 1, 'username' => 'admin1', 'email' => 'a1@example.com', 'full_name' => 'A1', 'role' => 'admin', 'extension' => '', 'is_active' => 1, 'is_device' => 0],
            ['id' => 2, 'username' => 'admin2', 'email' => 'a2@example.com', 'full_name' => 'A2', 'role' => 'admin', 'extension' => '', 'is_active' => 1, 'is_device' => 0],
        ];
        $links = [
            ['id' => 1, 'source_id' => 1, 'external_id' => 'e1', 'user_id' => 1, 'upstream_enabled' => 1, 'synced_hash' => 'h'],
            ['id' => 2, 'source_id' => 1, 'external_id' => 'e2', 'user_id' => 2, 'upstream_enabled' => 1, 'synced_hash' => 'h'],
        ];

        $plan = DirectorySyncService::planSync($existingUsers, $links, [], ['deactivate_missing' => true]);
        $this->assertCount(1, $plan['deactivate']);
        $this->assertSame([1], array_column($plan['deactivate'], 'user_id'));
        $this->assertContains('last_admin_protected', array_column($plan['warnings'], 'code'));
    }

    /**
     * Two directories (two AD domains in trust, say) each have an "mrossi", and they are two
     * people. Syncing the second directory used to adopt the first one's user by name or address,
     * after which the two directories overwrote each other's name, address, role and extension.
     */
    public function testTwoDirectoriesNeverTakeOverEachOthersUsers(): void
    {
        $a = DirectorySyncService::saveSource($this->entraSource('Domain A', '33333333-3333-3333-3333-333333333333'), 1);
        $b = DirectorySyncService::saveSource($this->entraSource('Domain B', '44444444-4444-4444-4444-444444444444'), 1);
        $this->assertTrue($a['ok']);
        $this->assertTrue($b['ok']);

        $domainA = $this->fixedProvider([
            ['external_id' => 'a-1', 'username' => 'dirtest_mrossi', 'email' => 'mario.rossi@a.example.com', 'full_name' => 'Mario Rossi', 'enabled' => true, 'extension' => '7411', 'groups' => []],
            ['external_id' => 'a-2', 'username' => 'dirtest_lbianchi', 'email' => 'dirtest_shared@example.com', 'full_name' => 'Luca Bianchi', 'enabled' => true, 'extension' => '', 'groups' => []],
        ]);
        $domainB = $this->fixedProvider([
            ['external_id' => 'b-1', 'username' => 'dirtest_mrossi', 'email' => 'marco.rossi@b.example.com', 'full_name' => 'Marco Rossi', 'enabled' => true, 'extension' => '7412', 'groups' => []],
            ['external_id' => 'b-2', 'username' => 'dirtest_bianchil', 'email' => 'dirtest_shared@example.com', 'full_name' => 'L. Bianchi', 'enabled' => true, 'extension' => '', 'groups' => []],
        ]);

        $this->assertTrue(DirectorySyncService::runSync((int)$a['id'], false, $domainA, 1)['ok']);
        $mario = DBHelper::fetchOne("SELECT * FROM sys_users WHERE username = 'dirtest_mrossi'");
        $this->assertNotFalse($mario);

        $runB = DirectorySyncService::runSync((int)$b['id'], false, $domainB, 1);
        $this->assertTrue($runB['ok']);
        $this->assertSame(1, $runB['summary']['created'], 'Marco gets his own account');
        $this->assertSame(0, $runB['summary']['updated'], 'nothing of domain A is changed');

        $marioAfter = DBHelper::fetchOne('SELECT full_name, email, extension FROM sys_users WHERE id = ?', [(int)$mario['id']]);
        $this->assertSame(['full_name' => 'Mario Rossi', 'email' => 'mario.rossi@a.example.com', 'extension' => '7411'], $marioAfter);
        $marco = DBHelper::fetchOne("SELECT full_name, email, extension FROM sys_users WHERE username = 'dirtest_mrossi_1'");
        $this->assertSame(['full_name' => 'Marco Rossi', 'email' => 'marco.rossi@b.example.com', 'extension' => '7412'], $marco);

        // The same address in both directories: domain B's entry is left out and reported.
        $codes = array_column($runB['warnings'], 'code', 'external_id');
        $this->assertSame('linked_other_source', $codes['b-2'] ?? null);
        $this->assertFalse((bool)DBHelper::fetchColumn("SELECT id FROM sys_users WHERE username = 'dirtest_bianchil'"));

        // Every user is linked to one directory only.
        $this->assertSame(0, (int)DBHelper::fetchColumn('SELECT COUNT(*) FROM (SELECT user_id FROM sys_directory_links GROUP BY user_id HAVING COUNT(*) > 1) d'));

        // Syncing domain A again changes nothing of domain B's user either.
        $runA2 = DirectorySyncService::runSync((int)$a['id'], false, $domainA, 1);
        $this->assertSame(0, $runA2['summary']['updated']);
        $this->assertSame(0, $runA2['summary']['created']);
        $this->assertSame('Marco Rossi', DBHelper::fetchColumn("SELECT full_name FROM sys_users WHERE username = 'dirtest_mrossi_1'"));
    }

    /** @return array<string, mixed> */
    private function entraSource(string $name, string $tenant): array
    {
        return [
            'name' => $name,
            'provider' => 'entra',
            'tenant_id' => $tenant,
            'client_id' => '22222222-2222-2222-2222-222222222222',
            'secret' => 'test-secret',
            'default_role' => 'user',
            'sync_extensions' => 1,
            'deactivate_missing' => 1,
            'interval_minutes' => 60,
            'is_active' => 1,
        ];
    }

    /** @param list<array<string, mixed>> $users */
    private function fixedProvider(array $users): DirectoryProviderInterface
    {
        return new class ($users) implements DirectoryProviderInterface {
            /** @param list<array<string, mixed>> $users */
            public function __construct(private array $users)
            {
            }
            public function fetchUsers(array $config, string $secret): array
            {
                return $this->users;
            }
            public function testConnection(array $config, string $secret): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        };
    }

    public function testSaveSourceEncryptsSecretAndRunSyncProvisionsSoftDeactivatesAndQueuesPendingSync(): void
    {
        $save = DirectorySyncService::saveSource([
            'name' => 'Corp Entra',
            'provider' => 'entra',
            'tenant_id' => '11111111-1111-1111-1111-111111111111',
            'client_id' => '22222222-2222-2222-2222-222222222222',
            'secret' => 'entra-super-secret',
            'default_role' => 'user',
            'group_role_map' => "Agents=cc_agent",
            'sync_extensions' => 1,
            'deactivate_missing' => 1,
            'interval_minutes' => 30,
            'is_active' => 1,
        ], 1);

        $this->assertTrue($save['ok']);
        $this->sourceId = (int)$save['id'];

        $raw = DBHelper::fetchOne('SELECT secret_encrypted FROM sys_directory_sources WHERE id = ?', [$this->sourceId]);
        $this->assertStringStartsWith('sb1:', (string)$raw['secret_encrypted']);
        $this->assertSame('entra-super-secret', SecretBox::decrypt((string)$raw['secret_encrypted']));

        // Dry run does not write users
        $provider1 = new class implements DirectoryProviderInterface {
            public function fetchUsers(array $config, string $secret): array
            {
                return [
                    ['external_id' => 'uid-1', 'username' => 'dirtest_bob', 'email' => 'dirtest_bob@example.com', 'full_name' => 'Bob Test', 'enabled' => true, 'extension' => '7401', 'groups' => ['Agents']],
                ];
            }
            public function testConnection(array $config, string $secret): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        };

        $dry = DirectorySyncService::runSync($this->sourceId, true, $provider1, 1);
        $this->assertTrue($dry['ok']);
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(1, $dry['counts']['create']);
        $this->assertFalse((bool)DBHelper::fetchColumn("SELECT id FROM sys_users WHERE username = 'dirtest_bob'"));

        // Live sync provisions user, assigns extension, and queues pending sync
        $run1 = DirectorySyncService::runSync($this->sourceId, false, $provider1, 1);
        $this->assertTrue($run1['ok']);
        $this->assertSame(1, $run1['summary']['created']);
        $bob = DBHelper::fetchOne("SELECT * FROM sys_users WHERE username = 'dirtest_bob'");
        $this->assertNotFalse($bob);
        $this->assertSame('cc_agent', $bob['role']);
        $this->assertSame('7401', $bob['extension']);
        $this->assertSame(1, (int)$bob['is_active']);
        $epochBefore = (int)$bob['token_epoch'];

        $pending = DBHelper::fetchAll("SELECT domain FROM sys_pending_sync WHERE entity_type = 'extension' AND entity_id = '7401'");
        $domains = array_column($pending, 'domain');
        $this->assertContains('extensions', $domains);
        $this->assertContains('general_dialplan', $domains);

        // Second sync without user -> soft-deactivates and bumps token_epoch
        $provider2 = new class implements DirectoryProviderInterface {
            public function fetchUsers(array $config, string $secret): array
            {
                return [];
            }
            public function testConnection(array $config, string $secret): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        };

        $run2 = DirectorySyncService::runSync($this->sourceId, false, $provider2, 1);
        $this->assertTrue($run2['ok']);
        $this->assertSame(1, $run2['summary']['deactivated']);
        $bobAfter = DBHelper::fetchOne("SELECT is_active, token_epoch FROM sys_users WHERE id = ?", [(int)$bob['id']]);
        $this->assertSame(0, (int)$bobAfter['is_active']);
        $this->assertSame($epochBefore + 1, (int)$bobAfter['token_epoch']);
    }

    public function testEntraProviderEnforcesStrictHttpsAllowlistPaginationAndGroups(): void
    {
        EntraDirectoryProvider::assertAllowedUrl('https://graph.microsoft.com/v1.0/users', ['graph.microsoft.com']);

        // Reject untrusted nextLink host
        try {
            EntraDirectoryProvider::assertAllowedUrl('https://evil.example.com/v1.0/users', ['graph.microsoft.com']);
            $this->fail('Expected InvalidArgumentException for untrusted host');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Untrusted', $e->getMessage());
        }

        // Reject plain HTTP
        try {
            EntraDirectoryProvider::assertAllowedUrl('http://graph.microsoft.com/v1.0/users', ['graph.microsoft.com']);
            $this->fail('Expected InvalidArgumentException for HTTP');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('HTTPS', $e->getMessage());
        }

        $calls = [];
        $provider = new EntraDirectoryProvider(static function (string $method, string $url) use (&$calls): array {
            $calls[] = $url;
            if (str_contains($url, 'login.microsoftonline.com')) {
                return ['code' => 200, 'body' => json_encode(['access_token' => 'tok123'])];
            }
            if (str_contains($url, 'page=2')) {
                return ['code' => 200, 'body' => json_encode([
                    'value' => [
                        ['id' => 'u2', 'userPrincipalName' => 'u2@corp.com', 'displayName' => 'User Two', 'accountEnabled' => false, 'businessPhones' => ['3002']],
                    ],
                ])];
            }
            if (str_contains($url, '/groups/grp-agents/')) {
                return ['code' => 200, 'body' => json_encode(['value' => [['id' => 'u1']]])];
            }
            return ['code' => 200, 'body' => json_encode([
                'value' => [
                    ['id' => 'u1', 'userPrincipalName' => 'u1@corp.com', 'mail' => 'u1@corp.com', 'displayName' => 'User One', 'accountEnabled' => true, 'businessPhones' => ['3001']],
                ],
                '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users?page=2',
            ])];
        });

        $users = $provider->fetchUsers([
            'tenant_id' => '11111111-1111-1111-1111-111111111111',
            'client_id' => '22222222-2222-2222-2222-222222222222',
            'extension_attribute' => 'businessPhones',
            'group_role_map' => ['grp-agents' => 'cc_agent'],
        ], 'sec');

        $this->assertCount(2, $users);
        $this->assertSame('u1', $users[0]['external_id']);
        $this->assertSame(['grp-agents'], $users[0]['groups']);
        $this->assertSame('3001', $users[0]['extension']);
        $this->assertTrue($users[0]['enabled']);
        $this->assertFalse($users[1]['enabled']);
    }

    public function testLdapProviderNormalizesAdUacDisabledObjectGuidAndGroups(): void
    {
        $rawGuid = hex2bin('33221100554477668899aabbccddeeff');
        $this->assertIsString($rawGuid);
        $this->assertSame('00112233-4455-6677-8899-aabbccddeeff', LdapDirectoryProvider::formatObjectGuid($rawGuid));

        $entryDisabled = [
            'objectguid' => [$rawGuid],
            'samaccountname' => ['jdoe'],
            'mail' => ['jdoe@corp.local'],
            'displayname' => ['Jane Doe'],
            'useraccountcontrol' => ['514'], // 512 (NORMAL_ACCOUNT) | 2 (ACCOUNTDISABLE)
            'ipphone' => ['4105'],
            'memberof' => ['count' => 1, 0 => 'CN=CallCenter,OU=Groups,DC=corp,DC=local'],
        ];
        $norm = LdapDirectoryProvider::normalizeEntry($entryDisabled, []);
        $this->assertNotNull($norm);
        $this->assertFalse($norm['enabled']);
        $this->assertSame('jdoe', $norm['username']);
        $this->assertSame('4105', $norm['extension']);
        $this->assertContains('CallCenter', $norm['groups']);
        $this->assertContains('CN=CallCenter,OU=Groups,DC=corp,DC=local', $norm['groups']);

        $entryEnabled = ['useraccountcontrol' => ['512']] + $entryDisabled;
        $normEnabled = LdapDirectoryProvider::normalizeEntry($entryEnabled, []);
        $this->assertTrue($normEnabled['enabled']);

        $escaped = LdapDirectoryProvider::escapeFilterValue('a*(b)\\c');
        $this->assertStringNotContainsString('*', $escaped);
        $this->assertStringNotContainsString('(', $escaped);
    }
}
