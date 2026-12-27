<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpServer.php';

final class PbxMcpOAuthTest extends TestCase
{
    use \ResetsSuperglobals;

    public function testIntrospectionRequiresActiveTokenForExactIssuerAndAudience(): void
    {
        $config = ['issuer' => 'https://issuer.example', 'resource' => 'https://pbx.example/api/plugins/pbx-mcp', 'subjects' => ['tester' => 42]];
        $claims = [
            'active' => true, 'iss' => $config['issuer'], 'aud' => [$config['resource']],
            'exp' => 200, 'sub' => 'tester', 'scope' => 'mcp:read mcp:propose',
        ];
        self::assertSame(42, PbxMcpOAuth::principal($claims, $config, 100)['user_id']);
        self::assertTrue(PbxMcpOAuth::principal($claims, $config, 100)['propose']);
        $multiSpace = PbxMcpOAuth::principal(array_replace($claims, ['scope' => "  mcp:read   mcp:propose\tmcp:cdr  "]), $config, 100);
        self::assertSame(['mcp:read', 'mcp:propose', 'mcp:cdr'], $multiSpace['scopes']);
        foreach ([
            ['active' => false], ['iss' => 'https://wrong.example'], ['aud' => 'https://pbx.example'],
            ['exp' => 100], ['nbf' => 101], ['sub' => 'unmapped'], ['token_type' => 'DPoP'],
        ] as $change) {
            self::assertNull(PbxMcpOAuth::principal(array_replace($claims, $change), $config, 100));
        }
    }

    public function testOnlyActiveHumanAdministratorsCanUseADelegatedSubject(): void
    {
        $name = 'mcp-auth-test-' . bin2hex(random_bytes(5));
        $id = (int) DBHelper::insert('sys_users', ['username' => $name, 'full_name' => 'MCP Authorization Test',
            'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'role' => 'user', 'is_active' => 1]);
        try {
            self::assertFalse(PbxMcpOAuth::isActiveAdmin($id));
            getDB()->prepare("INSERT INTO sys_user_roles (user_id, role_key) VALUES (?, 'admin')")->execute([$id]);
            self::assertTrue(PbxMcpOAuth::isActiveAdmin($id));
            getDB()->prepare('UPDATE sys_users SET is_device = 1 WHERE id = ?')->execute([$id]);
            self::assertFalse(PbxMcpOAuth::isActiveAdmin($id));
            getDB()->prepare('UPDATE sys_users SET is_device = 0, is_active = 0 WHERE id = ?')->execute([$id]);
            self::assertFalse(PbxMcpOAuth::isActiveAdmin($id));
        } finally {
            getDB()->prepare('DELETE FROM sys_user_roles WHERE user_id = ?')->execute([$id]);
            getDB()->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$id]);
        }
    }

    public function testCallHistoryAndRecordingSearchHaveSeparateScopes(): void
    {
        $db = getDB();
        $call = 'mcp-cdr-' . bin2hex(random_bytes(6));
        $statement = $db->prepare("INSERT INTO asteriskcdr (calldate, src, dst, clid, dcontext, channel, dstchannel, lastapp, duration, billsec, disposition, linkedid, uniqueid, userfield)
            VALUES (?, '559990101', '4001', 'Private caller', 'from-internal-pbx', 'PJSIP/4000-0001', 'PJSIP/4001-0002', 'Dial', 30, 22, 'ANSWERED', ?, ?, ?)");
        $statement->execute([date('Y-m-d H:i:s', time() - 1), $call, $call . '-recorded', 's3:recordings/private-fixture.wav']);
        $recorded = (int) $db->lastInsertId();
        $statement->execute([date('Y-m-d H:i:s', time() - 3), $call . '-other', $call . '-unrecorded', '']);
        $unrecorded = (int) $db->lastInsertId();
        $selection = ['call_history', 'recording_search'];
        $callTool = static function (string $name, ?array $principal, array $arguments = []) use ($selection): array {
            $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => (object) ($arguments + ['hours' => 1, 'limit' => 50])]]);
            return PbxMcpServer::dispatch($body, '', $selection, $principal);
        };
        $principal = ['user_id' => 1, 'propose' => false, 'scopes' => ['mcp:read', 'mcp:cdr']];
        try {
            self::assertSame(-32602, $callTool('call_history', null)[1]['error']['code']);
            self::assertSame('mcp:recordings', $callTool('recording_search', $principal)[1]['error']['data']['required_scope']);
            $history = $callTool('call_history', $principal)[1]['result']['structuredContent']['records'];
            $byId = array_column($history, null, 'id');
            self::assertArrayHasKey($unrecorded, $byId);
            self::assertArrayNotHasKey('portal_url', $byId[$recorded]);
            self::assertStringNotContainsString('559990101', json_encode($history));
            $principal['scopes'] = ['mcp:read', 'mcp:recordings'];
            self::assertSame('mcp:cdr', $callTool('call_history', $principal)[1]['error']['data']['required_scope']);
            $recordings = array_column($callTool('recording_search', $principal)[1]['result']['structuredContent']['records'], null, 'id');
            self::assertArrayNotHasKey($unrecorded, $recordings);
            self::assertStringEndsWith('/api/cc_audio.php?id=' . $recorded, $recordings[$recorded]['portal_url']);
            self::assertStringNotContainsString('s3:recordings', json_encode($recordings));
            self::assertTrue($callTool('recording_search', $principal, ['hours' => 169])[1]['result']['isError']);
        } finally {
            $db->prepare('DELETE FROM asteriskcdr WHERE id IN (?, ?)')->execute([$recorded, $unrecorded]);
        }
    }

    public function testProposalRequiresOAuthScopeAndUpdatesOnlyAfterApproval(): void
    {
        $db = getDB();
        $extension = (string) random_int(920000, 929999);
        $user = DBHelper::insert('sys_users', ['username' => 'mcp-oauth-' . $extension, 'password_hash' => '', 'full_name' => 'MCP test',
            'extension' => $extension, 'extension_type' => 'sip', 'role' => 'admin', 'is_active' => 1, 'dnd_enabled' => 0]);
        $csrfFlag = $_SESSION['pending_sync_marked'] ?? null;
        $env = [
            'AIPBX_MCP_OAUTH_ISSUER' => 'https://issuer.example/oauth', 'AIPBX_MCP_OAUTH_INTROSPECTION_URL' => 'https://issuer.example/introspect',
            'AIPBX_MCP_OAUTH_CLIENT_ID' => 'test-client', 'AIPBX_MCP_OAUTH_CLIENT_SECRET' => 'fake-secret',
            'AIPBX_MCP_OAUTH_SUBJECTS' => json_encode(['tester' => (int) $user]), 'PORTAL_DOMAIN' => 'pbx.example',
        ];
        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        $proposal = null;
        $automaticProposal = null;
        $appliedProposal = null;
        try {
            DBHelper::insert('sys_plugins', ['slug' => 'pbx-mcp', 'name' => 'PBX MCP Server', 'version' => '0.2.0', 'enabled' => 1]);
            PluginManager::resetCache();
            PluginManager::setSetting('pbx-mcp', 'allow_dnd_proposals', '1');
            $config = PbxMcpOAuth::configuration();
            self::assertNotNull($config);
            self::assertSame('https://pbx.example/api/plugins/pbx-mcp', PbxMcpOAuth::metadata($config)['resource']);
            $request = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'propose_extension_dnd', 'arguments' => ['extension' => $extension, 'enabled' => true]]]);
            $principal = ['user_id' => (int) $user, 'subject' => 'tester', 'issuer' => $config['issuer'], 'read' => true, 'propose' => false];
            self::assertSame(-32602, PbxMcpServer::dispatch($request, '')[1]['error']['code']);
            self::assertSame(403, PbxMcpServer::dispatch($request, '', null, $principal)[0]);
            $principal['propose'] = true;
            $proposal = PbxMcpServer::dispatch($request, '', null, $principal)[1]['result']['structuredContent']['proposal_id'];
            self::assertSame(0, (int) DBHelper::fetchColumn('SELECT dnd_enabled FROM sys_users WHERE id = ?', [$user]));
            PbxMcpProposals::review($proposal, true, (int) $user);
            self::assertSame(1, $_SESSION['pending_sync_marked'] ?? null);
            self::assertSame(1, (int) DBHelper::fetchColumn('SELECT dnd_enabled FROM sys_users WHERE id = ?', [$user]));
            self::assertSame('general_dialplan', DBHelper::fetchColumn('SELECT domain FROM sys_pending_sync WHERE entity_id = ? AND entity_type = ?', [$extension, 'extension']));
            PluginManager::setSetting('pbx-mcp', 'write_mode', 'automatic');
            $autoRequest = str_replace('"enabled":true', '"enabled":false', $request);
            $auto = PbxMcpServer::dispatch($autoRequest, '', null, $principal)[1]['result']['structuredContent'];
            $automaticProposal = $auto['proposal_id'];
            self::assertSame('pending_apply', $auto['status']);
            self::assertSame(0, (int) DBHelper::fetchColumn('SELECT dnd_enabled FROM sys_users WHERE id = ?', [$user]));
            self::assertSame('executed_automatically', PluginManager::kvGet('pbx-mcp', 'proposals', $automaticProposal)['value']['state']);
            self::assertSame('pending_apply', PbxMcpServer::dispatch($autoRequest, '', null, $principal)[1]['result']['structuredContent']['status']);
            $definition = $db->query('SHOW CREATE TABLE sys_pending_sync')->fetch(PDO::FETCH_NUM)[1];
            $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $definition));
            try {
                $isolated = PbxMcpServer::dispatch($request, '', null, $principal)[1]['result']['structuredContent'];
                $appliedProposal = $isolated['proposal_id'];
                self::assertSame('applied', $isolated['status']);
                self::assertSame(0, (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM sys_pending_sync'));
                self::assertStringContainsString("NoOp(DND on - {$extension})", file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf'));
            } finally {
                $db->exec('DROP TEMPORARY TABLE sys_pending_sync');
            }
            PluginManager::setSetting('pbx-mcp', 'write_mode', 'disabled');
            self::assertSame(-32602, PbxMcpServer::dispatch($request, '', null, $principal)[1]['error']['code']);

            $expiredPendingId = bin2hex(random_bytes(16));
            $resolvedId = bin2hex(random_bytes(16));
            PluginManager::kvSet('pbx-mcp', 'proposals', $expiredPendingId, ['state' => 'pending', 'expires' => time() - 60]);
            PluginManager::kvSet('pbx-mcp', 'proposals', $resolvedId, ['state' => 'approved', 'expires' => time() - 60]);
            PluginManager::setSetting('pbx-mcp', 'write_mode', 'approval');
            $fresh = PbxMcpServer::dispatch(str_replace('"enabled":true', '"enabled":false', $request), '', null, $principal);
            $freshId = $fresh[1]['result']['structuredContent']['proposal_id'];
            self::assertNull(PluginManager::kvGet('pbx-mcp', 'proposals', $expiredPendingId));
            self::assertNotNull(PluginManager::kvGet('pbx-mcp', 'proposals', $resolvedId));
            PluginManager::kvDelete('pbx-mcp', 'proposals', $resolvedId);
            PluginManager::kvDelete('pbx-mcp', 'proposals', $freshId);
            PluginManager::setSetting('pbx-mcp', 'write_mode', 'disabled');

            $this->expectException(InvalidArgumentException::class);
            PbxMcpProposals::review($proposal, true, (int) $user);
        } finally {
            if ($proposal !== null) {
                PluginManager::kvDelete('pbx-mcp', 'proposals', $proposal);
            }
            if ($automaticProposal !== null) {
                PluginManager::kvDelete('pbx-mcp', 'proposals', $automaticProposal);
            }
            if ($appliedProposal !== null) {
                PluginManager::kvDelete('pbx-mcp', 'proposals', $appliedProposal);
            }
            $db->prepare('DELETE FROM sys_pending_sync WHERE entity_id = ? AND entity_type = ?')->execute([$extension, 'extension']);
            $db->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'pbx-mcp' AND setting_key IN ('allow_dnd_proposals', 'write_mode')");
            $db->exec("DELETE FROM sys_plugins WHERE slug = 'pbx-mcp'");
            PluginManager::resetCache();
            $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$user]);
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            if ($csrfFlag === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $csrfFlag;
            }
        }
    }

    public function testDisablePreservesManualMcpKeysWhileUninstallRevokesThemAndCorruptShardSelfHeals(): void
    {
        require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpAccess.php';
        require_once dirname(__DIR__, 2) . '/src/services/ApiTokenService.php';
        require_once dirname(__DIR__, 2) . '/src/core/ApiRequestContext.php';

        $db = getDB();
        $csrf = getCSRFToken();
        $created = ApiTokenService::create([
            'name' => 'MCP Key Lifecycle Test',
            'csrf_token' => $csrf,
            'scopes' => [PbxMcpAccess::SCOPE],
        ], PbxMcpAccess::additionalScopes(), 'pbx-mcp');
        self::assertTrue($created['success']);
        $keyId = (int) $created['id'];
        $workerRaw = ApiTokenService::issuePluginToken('pbx-mcp', 'PBX MCP Server', []);
        $workerId = (int) DBHelper::fetchColumn('SELECT id FROM sys_api_tokens WHERE token_hash = ?', [hash('sha256', $workerRaw)]);
        self::assertGreaterThan(0, $workerId);

        try {
            DBHelper::insert('sys_plugins', ['slug' => 'pbx-mcp', 'name' => 'PBX MCP Server', 'version' => '0.2.0', 'enabled' => 1]);
            PluginManager::resetCache();

            self::assertTrue(PluginManager::disable('pbx-mcp', $csrf)['success']);
            self::assertSame($keyId, (int) DBHelper::fetchColumn('SELECT id FROM sys_api_tokens WHERE id = ?', [$keyId]));
            self::assertFalse(DBHelper::fetchColumn('SELECT id FROM sys_api_tokens WHERE id = ?', [$workerId]));

            self::assertTrue(PluginManager::uninstall('pbx-mcp', $csrf)['success']);
            self::assertFalse(DBHelper::fetchColumn('SELECT id FROM sys_api_tokens WHERE id = ?', [$keyId]));
        } finally {
            $db->prepare('DELETE FROM sys_api_tokens WHERE id IN (?, ?)')->execute([$keyId, $workerId]);
            $db->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'pbx-mcp'");
            $db->exec("DELETE FROM sys_plugins WHERE slug = 'pbx-mcp'");
            PluginManager::resetCache();
        }

        $dir = ApiRequestContext::rateLimitDirectory();
        $before = glob($dir . '/client-*.json') ?: [];
        $unique = 'corrupt-shard-' . bin2hex(random_bytes(8));
        ApiRequestContext::rateLimitClient($unique, 5, false, 'client');
        $after = glob($dir . '/client-*.json') ?: [];
        $touched = array_values(array_diff($after, $before));
        $shard = $touched[0] ?? null;
        if ($shard === null) {
            usort($after, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
            $shard = $after[0] ?? null;
        }
        self::assertNotNull($shard);
        file_put_contents($shard, '{corrupt');
        ApiRequestContext::rateLimitClient($unique, 5, false, 'client');
        $decoded = json_decode((string) file_get_contents($shard), true);
        self::assertIsArray($decoded);
        self::assertIsInt($decoded['window'] ?? null);
        self::assertIsArray($decoded['counts'] ?? null);
    }

    public function testIntrospectClaimsPinsValidatedDnsAndFailsClosedOnBlockedEndpoints(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/ai/AiEndpointGuard.php';

        $config = [
            'issuer' => 'https://issuer.example/oauth',
            'endpoint' => 'https://issuer.example/introspect',
            'client' => 'mcp-client',
            'secret' => 'mcp-secret',
            'resource' => 'https://pbx.example/api/plugins/pbx-mcp',
            'subjects' => ['tester' => 1],
        ];
        $prevAllowPrivate = getenv('AIPBX_MCP_OAUTH_ALLOW_PRIVATE');
        putenv('AIPBX_MCP_OAUTH_ALLOW_PRIVATE=0');

        try {
            $capturedResolve = null;
            AiEndpointGuard::$resolver = static fn(string $host): array => $host === 'issuer.example' ? ['93.184.216.34'] : [];
            PbxMcpOAuth::$introspectTransport = static function (string $url, array $resolve, array $cfg, string $tok) use (&$capturedResolve): array {
                $capturedResolve = $resolve;
                return ['status' => 200, 'body' => json_encode(['active' => true, 'sub' => 'tester']) ?: '{}'];
            };

            $ok = PbxMcpOAuth::introspectClaims('tok-1', $config);
            self::assertTrue($ok['ok']);
            self::assertSame(['issuer.example:443:93.184.216.34'], $capturedResolve);
            self::assertSame(['active' => true, 'sub' => 'tester'], $ok['claims']);

            // Blocked loopback / IMDS / unresolved targets must fail closed with 503 without calling transport.
            $transportCalled = false;
            PbxMcpOAuth::$introspectTransport = static function () use (&$transportCalled): array {
                $transportCalled = true;
                return ['status' => 200, 'body' => '{"active":true}'];
            };
            foreach ([['127.0.0.1'], ['169.254.169.254'], ['10.0.0.5'], []] as $badIps) {
                AiEndpointGuard::$resolver = static fn(string $host): array => $badIps;
                $blocked = PbxMcpOAuth::introspectClaims('tok-2', $config);
                self::assertFalse($blocked['ok']);
                self::assertSame(503, $blocked['status']);
                self::assertSame('OAUTH_UNAVAILABLE', $blocked['code']);
            }
            self::assertFalse($transportCalled);

            // Upstream non-200 response returns 503 OAUTH_UNAVAILABLE.
            AiEndpointGuard::$resolver = static fn(string $host): array => ['93.184.216.34'];
            PbxMcpOAuth::$introspectTransport = static fn(): array => ['status' => 502, 'body' => 'bad gateway'];
            $unavailable = PbxMcpOAuth::introspectClaims('tok-3', $config);
            self::assertFalse($unavailable['ok']);
            self::assertSame(503, $unavailable['status']);
            self::assertSame('OAUTH_UNAVAILABLE', $unavailable['code']);
        } finally {
            AiEndpointGuard::$resolver = null;
            PbxMcpOAuth::$introspectTransport = null;
            putenv($prevAllowPrivate === false ? 'AIPBX_MCP_OAUTH_ALLOW_PRIVATE' : 'AIPBX_MCP_OAUTH_ALLOW_PRIVATE=' . $prevAllowPrivate);
        }
    }
}
