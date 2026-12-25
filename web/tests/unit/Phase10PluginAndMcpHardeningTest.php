<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/core/PluginManager.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginSchemaValidator.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginArchiveInstaller.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginTokenStore.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginCatalogClient.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginSocketClient.php';
require_once dirname(__DIR__, 2) . '/src/services/GoogleAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/ai/AiBindingService.php';
require_once dirname(__DIR__, 2) . '/src/services/DialPermissionService.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpServer.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpCallControl.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpOAuth.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpAccess.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpQueries.php';

final class Phase10PluginAndMcpHardeningTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-p10-' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);
    }

    protected function tearDown(): void
    {
        PbxMcpCallControl::$channelLinesProvider = null;
        PbxMcpCallControl::$amiExecutor = null;
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            PluginArchiveInstaller::removeDirectoryRecursive($this->tmpDir);
        }
    }

    public function testPluginCoreModulesHaveStrictLowerTriangularDependencies(): void
    {
        $coreDir = dirname(__DIR__, 2) . '/src/core';
        $files = [
            'PluginSocketClient.php',
            'PluginState.php',
            'PluginSchemaMigrations.php',
            'PluginTokenStore.php',
            'PluginKeyValueStore.php',
            'PluginCatalogClient.php',
            'PluginServiceBridge.php',
            'PluginSchemaValidator.php',
            'PluginArchiveInstaller.php',
            'PluginManager.php',
        ];
        foreach ($files as $file) {
            $src = (string) file_get_contents($coreDir . '/' . $file);
            self::assertStringNotContainsString('asterisk_sync.php', $src, "{$file} must not create a circular dependency on asterisk_sync.php");
            self::assertDoesNotMatchRegularExpression('#/services/[A-Za-z0-9_/]+\.php#', $src, "{$file} must not depend upward on web/src/services/");
            self::assertDoesNotMatchRegularExpression('#/controllers/[A-Za-z0-9_/]+\.php#', $src, "{$file} must not depend upward on web/src/controllers/");
        }
    }

    public function testPluginSchemaValidatorBlocksSqlSandboxEscapesAndTableCollisions(): void
    {
        $badSqls = [
            // Backslash escape desync
            "CREATE TABLE plg_evil (a VARCHAR(10) DEFAULT '\\'; DROP TABLE sys_users; -- ') ENGINE=InnoDB;",
            // Double-quoted single quote desync
            'CREATE TABLE plg_evil (a VARCHAR(10) DEFAULT "\'"; DROP TABLE sys_users; -- ) ENGINE=InnoDB;',
            // MariaDB executable comment
            'CREATE TABLE plg_evil (id INT) /*M!100100 ; DROP TABLE sys_users */;',
            // NUL byte
            "CREATE TABLE plg_evil (id INT)\0 ENGINE=InnoDB;",
            // Trailing table option / PARTITION smuggling
            'CREATE TABLE plg_evil (id INT) ENGINE=InnoDB PARTITION BY HASH(id);',
            // Unapproved storage engine
            'CREATE TABLE plg_evil (id INT) ENGINE=FEDERATED;',
            // Expression default
            'CREATE TABLE plg_evil (id INT DEFAULT (1)) ENGINE=InnoDB;',
        ];
        foreach ($badSqls as $sql) {
            $rejected = false;
            try {
                PluginSchemaValidator::parseAndValidate($sql);
            } catch (\Throwable) {
                $rejected = true;
            }
            self::assertTrue($rejected, 'Expected schema validator to reject: ' . $sql);
        }

        // Valid schema must still pass cleanly
        $valid = PluginSchemaValidator::parseAndValidate(
            "CREATE TABLE IF NOT EXISTS plg_safe_items (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, label VARCHAR(64) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
        self::assertCount(1, $valid);
        self::assertSame('plg_safe_items', $valid[0]['table']);

        // Cross-plugin table ownership collision must fail even WITHOUT migrations/versions.json
        $dirA = $this->tmpDir . '/plug-a';
        $dirB = $this->tmpDir . '/plug-b';
        mkdir($dirA, 0750, true);
        mkdir($dirB, 0750, true);
        $sql = 'CREATE TABLE IF NOT EXISTS plg_shared_conflict (id INT PRIMARY KEY) ENGINE=InnoDB;';
        file_put_contents($dirA . '/plugin.json', json_encode(['slug' => 'plug-a', 'name' => 'A']));
        file_put_contents($dirA . '/schema.sql', $sql);
        file_put_contents($dirB . '/plugin.json', json_encode(['slug' => 'plug-b', 'name' => 'B']));
        file_put_contents($dirB . '/schema.sql', $sql);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('owned by another plugin');
        PluginSchemaValidator::applyPluginSchema('plug-b', $dirB, [
            'plug-a' => ['slug' => 'plug-a', 'dir' => $dirA],
            'plug-b' => ['slug' => 'plug-b', 'dir' => $dirB],
        ]);
    }

    public function testArchiveInstallerRejectsUnsafeAdminRoutesAndDuplicateZipEntries(): void
    {
        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'evil-plug',
            'hooks' => ['admin_page' => ['route' => 'javascript:alert(1)']],
        ]));
        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'evil-plug',
            'hooks' => ['admin_page' => ['route' => 'https://attacker.example/phish']],
        ]));
        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'evil-plug',
            'hooks' => ['admin_page' => ['route' => '/users']],
        ]));
        self::assertTrue(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'good-plug',
            'hooks' => ['admin_page' => ['route' => '/plugins/good-plug']],
        ]));

        // Duplicate plugin.json manifest smuggling inside ZIP must be rejected
        $zipPath = $this->tmpDir . '/dup.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('plugin.json', json_encode(['slug' => 'dup-evil', 'name' => 'Evil', 'version' => '1.0.0', 'hooks' => ['admin_page' => ['route' => 'javascript:alert(1)']]]));
        $zip->addFromString('dup-evil/plugin.json', json_encode(['slug' => 'dup-evil', 'name' => 'Decoy', 'version' => '1.0.0']));
        $zip->close();

        $this->expectException(\Exception::class);
        PluginArchiveInstaller::installArchive(
            $zipPath,
            'test',
            PluginManager::catalogDir(),
            $this->tmpDir . '/custom',
            static function (array $m): void {},
            static function (array $m, string $d): void {},
            static fn(string $s, string $d): array => [],
            static function (string $s, string $k, string $v, bool $sec): void {},
            static function (): void {},
            static function (string $s, string $op): void {},
            static fn(string $s, string $n, array $sc): string => 'tok',
            static function (string $dom, string $s, string $lbl): void {}
        );
    }

    public function testPluginTokenStoreBlocksWildcardAndCrossPluginScopes(): void
    {
        foreach ([['*'], ['plugin:other-slug'], ['mcp:read'], ['clientfence:write'], ['system:write'], ['users:write']] as $bad) {
            $threw = false;
            try {
                PluginTokenStore::validatePluginScopes('my-plug', $bad, false);
            } catch (\InvalidArgumentException) {
                $threw = true;
            }
            self::assertTrue($threw, 'Expected PluginTokenStore to reject custom scope: ' . implode(',', $bad));
        }
        // Official plugins may still request users:write, and custom plugins may request pbx:read
        self::assertSame(['pbx:read'], PluginTokenStore::validatePluginScopes('my-plug', ['pbx:read'], false));
        self::assertSame(['users:write'], PluginTokenStore::validatePluginScopes('oidc-auth', ['users:write'], true));
    }

    public function testExpiredCachedCatalogCannotBeExtendedWhenOffline(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $pub = base64_encode(sodium_crypto_sign_publickey($pair));
        $sec = sodium_crypto_sign_secretkey($pair);
        $json = (string) json_encode([
            'generated' => 100,
            'expires' => time() - 30,
            'plugins' => [['slug' => 'stale-plug', 'version' => '1.0.0', 'sha256' => str_repeat('a', 64)]],
        ]);
        $env = (string) json_encode([
            'payload' => base64_encode($json),
            'signature' => base64_encode(sodium_crypto_sign_detached($json, $sec)),
        ]);
        file_put_contents($this->tmpDir . '/.catalog.json', $env);

        $listed = PluginCatalogClient::fetchCatalog(
            'https://github.com/mahirgul/AiPBX-plugins/releases/download/catalog/',
            $pub,
            $this->tmpDir,
            false,
            static fn(string $url): ?string => null
        );
        self::assertSame([], $listed);
    }

    public function testChunkedOverflowAndPublicHealthzBlockedOnIsolatedRunner(): void
    {
        $runDir = $this->tmpDir . '/run';
        $tokDir = $this->tmpDir . '/etc';
        mkdir($runDir . '/chk-test', 0750, true);
        mkdir($tokDir . '/chk-test', 0750, true);
        $tok = bin2hex(random_bytes(32));
        file_put_contents($tokDir . '/chk-test/api_token', $tok);
        $entry = $this->tmpDir . '/entry.php';
        file_put_contents($entry, "<?php return ['http' => ['/ok' => fn() => ['ok' => true]]];");
        $sock = $runDir . '/chk-test/plugin.sock';

        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/plugin_service_runner.php', '--plugin=chk-test', '--entry=' . $entry, '--socket=' . $sock, '--token-file=' . $tokDir . '/chk-test/api_token'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        try {
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline && !file_exists($sock)) {
                usleep(50000);
            }
            self::assertFileExists($sock);

            // 1. Public proxy header must block /healthz (no PID disclosure)
            $client = new PluginSocketClient($runDir, $tokDir);
            $hz = $client->request('chk-test', 'GET', '/healthz', null, 2000, null, ['X-AiPBX-Public-Proxy' => '1']);
            self::assertSame(403, $hz['status']);

            // 2. Oversized 16-hex-digit chunk size (would overflow 64-bit signed int) must fail fast with 400
            $fp = stream_socket_client('unix://' . $sock, $errno, $errstr, 2.0);
            self::assertIsResource($fp);
            stream_set_timeout($fp, 2);
            fwrite($fp, "POST /ok HTTP/1.1\r\nHost: localhost\r\nX-AiPBX-Plugin-Token: {$tok}\r\nTransfer-Encoding: chunked\r\n\r\n8000000000000000\r\nabc\r\n0\r\n\r\n");
            $rawResp = (string) stream_get_contents($fp);
            fclose($fp);
            self::assertStringContainsString('400 Bad Request', $rawResp);
        } finally {
            @proc_terminate($proc, 15);
            @proc_close($proc);
        }
    }

    public function testApacheDirectoryMatchAllowsWellKnownAndBlocksDotDirs(): void
    {
        $files = [
            dirname(__DIR__, 3) . '/scripts/install/08-webservers.sh',
            dirname(__DIR__, 2) . '/etc/apache2/aipbx-routing.conf.example',
        ];
        foreach ($files as $path) {
            $src = (string) file_get_contents($path);
            self::assertSame(1, preg_match('/<DirectoryMatch\s+"([^"]+)"/', $src, $m), 'DirectoryMatch missing in ' . basename($path));
            $pattern = '#' . $m[1] . '#';
            self::assertSame(0, preg_match($pattern, '/var/www/html/.well-known/oauth-protected-resource/api/plugins/pbx-mcp'), 'Must allow RFC 9728 .well-known in ' . basename($path));
            self::assertSame(0, preg_match($pattern, '/var/www/html/.well-known/acme-challenge/tok'), 'Must allow ACME .well-known in ' . basename($path));
            self::assertSame(1, preg_match($pattern, '/var/www/html/.git/config'), 'Must deny .git in ' . basename($path));
            self::assertSame(1, preg_match($pattern, '/var/www/html/.env'), 'Must deny .env in ' . basename($path));
        }
    }

    public function testMcpCallControlTollFraudBridgeAndPeerSpoofingProtections(): void
    {
        $db = getDB();
        $ext1 = (string) random_int(931000, 934999);
        $ext2 = (string) random_int(935000, 938999);
        $permGroupId = (int) DBHelper::insert('pbx_permission_groups', [
            'group_name' => 'p10-deny-intl-' . bin2hex(random_bytes(3)),
            'description' => 'Phase 10 test deny group',
            'default_action' => 'deny',
            'is_active' => 1,
        ]);
        $u1 = (int) DBHelper::insert('sys_users', [
            'username' => 'p10-u1-' . $ext1,
            'password_hash' => password_hash('x', PASSWORD_DEFAULT),
            'full_name' => 'P10 Ext 1',
            'extension' => $ext1,
            'extension_type' => 'sip',
            'role' => 'admin',
            'is_active' => 1,
            'is_device' => 0,
            'outbound_group' => 1,
            'permission_group_id' => $permGroupId,
            'dnd_enabled' => 0,
        ]);
        $u2 = (int) DBHelper::insert('sys_users', [
            'username' => 'p10-u2-' . $ext2,
            'password_hash' => password_hash('x', PASSWORD_DEFAULT),
            'full_name' => 'P10 Ext 2',
            'extension' => $ext2,
            'extension_type' => 'sip',
            'role' => 'user',
            'is_active' => 1,
            'is_device' => 0,
            'outbound_group' => 1,
            'permission_group_id' => 1,
            'dnd_enabled' => 0,
        ]);
        $savedEnabled = PluginManager::getSetting('pbx-mcp', 'call_control_enabled', '');
        $savedExternal = PluginManager::getSetting('pbx-mcp', 'allow_external_call_control', '');
        $savedAllowExts = PluginManager::getSetting('pbx-mcp', 'call_control_allowed_extensions', '');
        $amiCalls = [];
        try {
            PluginManager::setSetting('pbx-mcp', 'call_control_enabled', '1');
            PluginManager::setSetting('pbx-mcp', 'allow_external_call_control', '1');
            PluginManager::setSetting('pbx-mcp', 'call_control_allowed_extensions', '');
            PluginManager::kvSet('pbx-mcp', 'configuration', 'call_control_tools', ['call_originate', 'call_transfer', 'call_park', 'call_hangup']);
            PbxMcpCallControl::$amiExecutor = static function (string $cmd) use (&$amiCalls): string {
                $amiCalls[] = $cmd;
                return "Response: Success\r\n\r\n";
            };
            $scopes = ['mcp:read', 'mcp:call_control'];

            // 1. DialPermissionService denies barred PSTN target BEFORE sending AMI
            $r1 = PbxMcpServer::dispatch(json_encode([
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'call_originate', 'arguments' => ['extension' => $ext1, 'target' => '+447900123456']],
            ], JSON_THROW_ON_ERROR), '2025-11-25', null, null, $scopes)[1]['result'];
            self::assertTrue($r1['isError'] ?? false);
            self::assertCount(0, $amiCalls);

            // 2. External trunk caller CANNOT be transferred to external PSTN target (no call-through toll fraud)
            $line = static function (string $ch, string $state, string $cid, int $dur, string $br, string $uid): string {
                $c = array_fill(0, 14, '');
                $c[0] = $ch; $c[1] = 'cc-internal'; $c[2] = 's'; $c[3] = '1'; $c[4] = $state;
                $c[5] = 'AppDial'; $c[7] = $cid; $c[10] = '3'; $c[11] = (string) $dur; $c[12] = $br; $c[13] = $uid;
                return implode('!', $c);
            };
            PbxMcpCallControl::$channelLinesProvider = static fn(): array => [
                $line("PJSIP/{$ext2}-webrtc-0001", 'Up', $ext2, 20, 'br-trunk', 'u-agent'),
                $line('PJSIP/carrier-trunk-0001', 'Up', $ext1, 20, 'br-trunk', 'u-trunk'), // spoofed internal CID!
            ];
            $r2 = PbxMcpServer::dispatch(json_encode([
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => 'call_transfer', 'arguments' => ['extension' => $ext2, 'target' => '+1555019999']],
            ], JSON_THROW_ON_ERROR), '2025-11-25', null, null, $scopes)[1]['result'];
            self::assertTrue($r2['isError'] ?? false);
            self::assertCount(0, $amiCalls);

            // 3. active_calls classifies trunk channel with spoofed internal CID as "external" and filters parked_calls
            $ac = PbxMcpCallControl::activeCalls(['extension' => $ext2]);
            self::assertCount(1, $ac['calls']);
            self::assertSame('external', $ac['calls'][0]['peer_type']);
            self::assertSame([], $ac['parked_calls']);

            // 4. 3-party conference bridge cannot be transferred
            PbxMcpCallControl::$channelLinesProvider = static fn(): array => [
                $line("PJSIP/{$ext2}-webrtc-0001", 'Up', $ext2, 20, 'br-conf', 'u-1'),
                $line("PJSIP/{$ext1}-sip-0001", 'Up', $ext1, 20, 'br-conf', 'u-2'),
                $line('PJSIP/other-0001', 'Up', '05551234567', 20, 'br-conf', 'u-3'),
            ];
            $r3 = PbxMcpServer::dispatch(json_encode([
                'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
                'params' => ['name' => 'call_transfer', 'arguments' => ['extension' => $ext2, 'target' => $ext1]],
            ], JSON_THROW_ON_ERROR), '2025-11-25', null, null, $scopes)[1]['result'];
            self::assertTrue($r3['isError'] ?? false);
            self::assertCount(0, $amiCalls);

            // 5. Extension allowlist blocks out-of-scope extension
            PluginManager::setSetting('pbx-mcp', 'call_control_allowed_extensions', $ext1);
            $r4 = PbxMcpServer::dispatch(json_encode([
                'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call',
                'params' => ['name' => 'call_hangup', 'arguments' => ['extension' => $ext2]],
            ], JSON_THROW_ON_ERROR), '2025-11-25', null, null, $scopes)[1]['result'];
            self::assertTrue($r4['isError'] ?? false);
            self::assertCount(0, $amiCalls);
        } finally {
            $db->prepare('DELETE FROM sys_users WHERE id IN (?, ?)')->execute([$u1, $u2]);
            $db->prepare('DELETE FROM pbx_permission_groups WHERE id = ?')->execute([$permGroupId]);
            PluginManager::setSetting('pbx-mcp', 'call_control_enabled', $savedEnabled);
            PluginManager::setSetting('pbx-mcp', 'allow_external_call_control', $savedExternal);
            PluginManager::setSetting('pbx-mcp', 'call_control_allowed_extensions', $savedAllowExts);
        }
    }

    public function testMcpSchemaProtocolParamsAndOAuthConstraints(): void
    {
        // Unknown top-level params rejected with -32602
        $badParams = PbxMcpServer::dispatch(json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'pbx_health', 'arguments' => (object) [], 'extra_field' => 1],
        ], JSON_THROW_ON_ERROR), '2025-11-25')[1];
        self::assertSame(-32602, $badParams['error']['code'] ?? null);

        // queue_id upper bound enforced
        $bigQueue = PbxMcpServer::dispatch(json_encode([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'queue_performance', 'arguments' => ['queue_id' => PHP_INT_MAX]],
        ], JSON_THROW_ON_ERROR), '2025-11-25', ['queue_performance'])[1];
        self::assertTrue($bigQueue['result']['isError'] ?? false);

        // OAuth-only read tools excluded from API-key scopes
        $keyScopes = PbxMcpAccess::scopesForSelection(false, ['pbx_health', 'call_history', 'recording_search'], false);
        self::assertNotContains('mcp-tool:call_history', $keyScopes);
        self::assertNotContains('mcp-tool:recording_search', $keyScopes);
        self::assertContains('mcp-tool:pbx_health', $keyScopes);

        // Excessive OAuth TTL rejected by PbxMcpOAuth::principal()
        $cfg = ['issuer' => 'https://issuer.example', 'resource' => 'https://pbx.example/api/plugins/pbx-mcp', 'subjects' => ['u' => 1]];
        $longClaims = ['active' => true, 'iss' => $cfg['issuer'], 'aud' => [$cfg['resource']], 'exp' => 100 + 86400 * 30, 'sub' => 'u', 'scope' => 'mcp:read'];
        self::assertNull(PbxMcpOAuth::principal($longClaims, $cfg, 100));
    }
}
