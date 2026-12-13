<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpServer.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpAccess.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpAdmin.php';
require_once dirname(__DIR__, 2) . '/src/services/ApiTokenService.php';

final class PbxMcpCallControlTest extends TestCase
{
    use \ResetsSuperglobals;

    private PDO $db;
    /** @var list<int> */
    private array $userIds = [];
    /** @var list<int> */
    private array $queueIds = [];
    /** @var array<string, mixed> */
    private array $savedSettings = [];
    private mixed $savedToolsKv = null;
    private bool $hadToolsKv = false;
    private bool $tempParking = false;

    protected function setUp(): void
    {
        $this->db = getDB();
        PbxMcpCallControl::$channelLinesProvider = null;
        PbxMcpCallControl::$amiExecutor = null;

        foreach (['call_control_enabled', 'allow_external_call_control'] as $key) {
            $val = DBHelper::fetchColumn(
                'SELECT setting_value FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?',
                ['pbx-mcp', $key]
            );
            $this->savedSettings[$key] = $val;
        }
        $kv = PluginManager::kvGet('pbx-mcp', 'configuration', 'call_control_tools');
        if ($kv !== null) {
            $this->hadToolsKv = true;
            $this->savedToolsKv = $kv['value'];
        }
        PluginManager::resetCache();
    }

    protected function tearDown(): void
    {
        PbxMcpCallControl::$channelLinesProvider = null;
        PbxMcpCallControl::$amiExecutor = null;

        if ($this->tempParking) {
            try {
                $this->db->exec('DROP TEMPORARY TABLE IF EXISTS pbx_parking');
            } catch (Throwable) {
            }
            $this->tempParking = false;
        }
        foreach ($this->queueIds as $qId) {
            $this->db->prepare('DELETE FROM pbx_queues WHERE id = ?')->execute([$qId]);
        }
        foreach ($this->userIds as $uId) {
            $this->db->prepare('DELETE FROM sys_user_roles WHERE user_id = ?')->execute([$uId]);
            $this->db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$uId]);
        }
        foreach ($this->savedSettings as $key => $val) {
            if ($val === false) {
                $this->db->prepare('DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?')
                    ->execute(['pbx-mcp', $key]);
            } else {
                PluginManager::setSetting('pbx-mcp', $key, (string) $val);
            }
        }
        if ($this->hadToolsKv) {
            PluginManager::kvSet('pbx-mcp', 'configuration', 'call_control_tools', $this->savedToolsKv);
        } else {
            PluginManager::kvDelete('pbx-mcp', 'configuration', 'call_control_tools');
        }
        PluginManager::resetCache();
    }

    public function testDefaultDenyAndScopedDiscoveryForApiKeysAndOAuth(): void
    {
        $adminId = $this->createSipUser('918001', 'admin');
        PluginManager::setSetting('pbx-mcp', 'call_control_enabled', '0');

        $apiScopes = PbxMcpAccess::scopesForSelection(true, [], true);
        self::assertTrue(ApiRequestContext::matchesDedicatedScopes($apiScopes, PbxMcpAccess::SCOPE, PbxMcpAccess::additionalScopes()));
        self::assertSame([PbxMcpAccess::SCOPE], PbxMcpAccess::scopesForSelection(true, [], false));

        $oauthPrincipal = [
            'user_id' => $adminId,
            'subject' => 'tester',
            'issuer' => 'https://issuer.example',
            'read' => true,
            'propose' => false,
            'scopes' => ['mcp:read', 'mcp:call_control'],
        ];

        // Server toggle off: neither API keys nor OAuth see call-control tools.
        $apiListOff = array_column($this->dispatch('tools/list', [], null, null, $apiScopes)[1]['result']['tools'], 'name');
        $oauthListOff = array_column($this->dispatch('tools/list', [], null, $oauthPrincipal, $oauthPrincipal['scopes'])[1]['result']['tools'], 'name');
        self::assertNotContains('call_originate', $apiListOff);
        self::assertNotContains('call_originate', $oauthListOff);
        self::assertSame(-32602, $this->dispatch('tools/call', ['name' => 'call_hangup', 'arguments' => ['extension' => '918001']], null, $oauthPrincipal, $oauthPrincipal['scopes'])[1]['error']['code']);

        // Enable server toggle.
        PluginManager::setSetting('pbx-mcp', 'call_control_enabled', '1');
        PluginManager::kvSet('pbx-mcp', 'configuration', 'call_control_tools', ['call_originate', 'call_transfer', 'call_park', 'call_hangup']);

        // Legacy mcp:read key still never receives call-control tools.
        $legacyList = array_column($this->dispatch('tools/list', [], null, null, ['mcp:read'])[1]['result']['tools'], 'name');
        self::assertNotContains('call_originate', $legacyList);
        self::assertSame(-32602, $this->dispatch('tools/call', ['name' => 'call_hangup', 'arguments' => ['extension' => '918001']], null, null, ['mcp:read'])[1]['error']['code']);

        // Explicit opt-in API key sees all enabled call-control tools.
        $apiListOn = array_column($this->dispatch('tools/list', [], null, null, $apiScopes)[1]['result']['tools'], 'name');
        foreach (['call_originate', 'call_transfer', 'call_park', 'call_hangup'] as $toolName) {
            self::assertContains($toolName, $apiListOn);
        }

        // Restricted API key sees only its selected call-control tool.
        $restrictedScopes = PbxMcpAccess::scopesForSelection(false, ['active_calls', 'call_hangup'], true);
        $restrictedSelection = PbxMcpAccess::effectiveSelection(['active_calls'], $restrictedScopes);
        $restrictedList = array_column($this->dispatch('tools/list', [], $restrictedSelection, null, $restrictedScopes)[1]['result']['tools'], 'name');
        self::assertSame(['active_calls', 'call_hangup'], $restrictedList);
        self::assertSame(-32602, $this->dispatch('tools/call', ['name' => 'call_originate', 'arguments' => ['extension' => '918001', 'target' => '918002']], $restrictedSelection, null, $restrictedScopes)[1]['error']['code']);

        // OAuth missing mcp:call_control gets 403 challenge; with scope sees securitySchemes.
        $oauthNoScope = array_replace($oauthPrincipal, ['scopes' => ['mcp:read']]);
        [$denyStatus, $denyResp] = $this->dispatch('tools/call', ['name' => 'call_hangup', 'arguments' => ['extension' => '918001']], null, $oauthNoScope, $oauthNoScope['scopes']);
        self::assertSame(403, $denyStatus);
        self::assertSame('mcp:call_control', $denyResp['error']['data']['required_scope']);

        $oauthTools = array_column($this->dispatch('tools/list', [], null, $oauthPrincipal, $oauthPrincipal['scopes'])[1]['result']['tools'], null, 'name');
        self::assertSame(['mcp:read', 'mcp:call_control'], $oauthTools['call_originate']['securitySchemes'][0]['scopes']);
    }

    public function testActiveCallsMasksExternalCallerAndOmitsRawChannels(): void
    {
        $this->createSipUser('918001', 'admin');
        $this->createSipUser('918002', 'user');
        $this->withTemporaryParking(true);

        $lines = [
            $this->conciseLine('PJSIP/918001-webrtc-00000114', 's', 'Up', '918001', 42, 'bridge-a', 'uid-agent-1'),
            $this->conciseLine('Local/918001@from-internal-pbx-00000012;2', 's', 'Up', '', 42, 'bridge-a', 'uid-loc-2'),
            $this->conciseLine('Local/918001@from-internal-pbx-00000012;1', 's', 'Up', '', 42, 'bridge-b', 'uid-loc-1'),
            $this->conciseLine('PJSIP/trunk-00000113', 's', 'Up', '05379902352', 42, 'bridge-b', 'uid-ext-1'),
            $this->conciseLine('PJSIP/918002-sip-00000201', '918001', 'Ring', '918002', 5, '', 'uid-ring-1'),
        ];
        PbxMcpCallControl::$channelLinesProvider = static fn(): array => $lines;
        PbxMcpCallControl::$amiExecutor = static fn(string $cmd): string => str_contains($cmd, 'Action: ParkedCalls')
            ? "Response: Success\r\nEventList: start\r\n\r\n"
                . "Event: ParkedCall\r\nParkingSpace: 701\r\nParkeeChannel: PJSIP/trunk-00000333\r\nParkeeCallerIDNum: +905324445566\r\nParkingDuration: 19\r\n\r\n"
                . "Event: ParkedCallsComplete\r\n"
            : "Response: Error\r\n";

        [$status, $resp] = $this->dispatch('tools/call', ['name' => 'active_calls'], ['active_calls'], null, ['mcp:read']);
        self::assertSame(200, $status);
        $data = $resp['result']['structuredContent'];
        self::assertCount(2, $data['calls']);

        $byExt = array_column($data['calls'], null, 'extension');
        self::assertSame('web', $byExt['918001']['device']);
        self::assertSame('up', $byExt['918001']['state']);
        self::assertSame(42, $byExt['918001']['duration_seconds']);
        self::assertSame('external', $byExt['918001']['peer_type']);
        self::assertSame('***2352', $byExt['918001']['peer']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $byExt['918001']['call_id']);

        self::assertSame('desk', $byExt['918002']['device']);
        self::assertSame('internal', $byExt['918002']['peer_type']);
        self::assertSame('918001', $byExt['918002']['peer']);

        self::assertCount(1, $data['parked_calls']);
        self::assertSame('701', $data['parked_calls'][0]['slot']);
        self::assertSame('***5566', $data['parked_calls'][0]['peer']);

        $json = json_encode($resp);
        self::assertStringNotContainsString('PJSIP/', $json);
        self::assertStringNotContainsString('05379902352', $json);
        self::assertStringNotContainsString('905324445566', $json);

        $filtered = $this->dispatch('tools/call', ['name' => 'active_calls', 'arguments' => ['extension' => '918002']], ['active_calls'])[1]['result']['structuredContent'];
        self::assertCount(1, $filtered['calls']);
        self::assertSame('918002', $filtered['calls'][0]['extension']);
    }

    public function testOriginateEnforcesInternalPolicyDialScopeAndRejectsFeatureCodes(): void
    {
        $this->createSipUser('918001', 'admin', 2, 5);
        $this->createSipUser('918002', 'user');
        $qId = (int) DBHelper::insert('pbx_queues', [
            'queue_name' => 'mcp-q-' . bin2hex(random_bytes(4)),
            'title' => 'MCP Queue',
            'internal_number' => '779100',
            'is_active' => 1,
            'members_json' => '[]',
        ]);
        $this->queueIds[] = $qId;

        PluginManager::setSetting('pbx-mcp', 'call_control_enabled', '1');
        PluginManager::setSetting('pbx-mcp', 'allow_external_call_control', '0');
        PluginManager::kvSet('pbx-mcp', 'configuration', 'call_control_tools', ['call_originate']);
        $scopes = ['mcp:read', 'mcp:call_control'];

        $commands = [];
        PbxMcpCallControl::$amiExecutor = static function (string $cmd) use (&$commands): string {
            $commands[] = $cmd;
            return "Response: Success\r\nMessage: Originate successfully queued\r\n\r\n";
        };

        // Feature codes, self, inactive extensions, and PSTN targets blocked while external policy is off.
        foreach ([
            ['extension' => '918001', 'target' => '*90'],
            ['extension' => '918001', 'target' => '918001'],
            ['extension' => '999888', 'target' => '918002'],
            ['extension' => '918001', 'target' => '05379902352'],
        ] as $args) {
            self::assertTrue($this->dispatch('tools/call', ['name' => 'call_originate', 'arguments' => $args], null, null, $scopes)[1]['result']['isError']);
        }
        self::assertCount(0, $commands);

        // Internal SIP extension and active queue internal_number allowed.
        $intResp = $this->dispatch('tools/call', ['name' => 'call_originate', 'arguments' => ['extension' => '918001', 'target' => '918002']], null, null, $scopes)[1]['result'];
        self::assertFalse($intResp['isError'] ?? false);
        self::assertSame('internal', $intResp['structuredContent']['target_type']);
        self::assertSame('918002', $intResp['structuredContent']['target']);
        self::assertStringContainsString('Channel: Local/918001@cc-internal', $commands[0]);
        self::assertStringContainsString('Context: from-internal-web-2', $commands[0]);
        self::assertStringContainsString('Exten: 918002', $commands[0]);
        self::assertStringContainsString('Variable: __PERMISSION_GROUP_ID=5', $commands[0]);

        $qResp = $this->dispatch('tools/call', ['name' => 'call_originate', 'arguments' => ['extension' => '918001', 'target' => '779100']], null, null, $scopes)[1]['result'];
        self::assertSame('internal', $qResp['structuredContent']['target_type']);

        // Enable external PSTN policy: PSTN allowed with dial scope + masked response.
        PluginManager::setSetting('pbx-mcp', 'allow_external_call_control', '1');
        $extResp = $this->dispatch('tools/call', ['name' => 'call_originate', 'arguments' => ['extension' => '918001', 'target' => '05379902352']], null, null, $scopes)[1]['result'];
        self::assertFalse($extResp['isError'] ?? false);
        self::assertSame('external', $extResp['structuredContent']['target_type']);
        self::assertSame('***2352', $extResp['structuredContent']['target']);
        self::assertStringContainsString('Exten: 05379902352', $commands[2]);
        self::assertStringContainsString('Variable: __PERMISSION_GROUP_ID=5', $commands[2]);
    }

    public function testTransferParkAndHangupUseCallerBridgeAndReturnExpectedState(): void
    {
        $this->createSipUser('918001', 'admin', 2, 5);
        $this->createSipUser('918002', 'user');
        PluginManager::setSetting('pbx-mcp', 'call_control_enabled', '1');
        PluginManager::setSetting('pbx-mcp', 'allow_external_call_control', '0');
        PluginManager::kvSet('pbx-mcp', 'configuration', 'call_control_tools', ['call_transfer', 'call_park', 'call_hangup']);
        $scopes = ['mcp:read', 'mcp:call_control'];

        $lines = [
            $this->conciseLine('PJSIP/918001-webrtc-00000114', 's', 'Up', '918001', 30, 'br1', 'u1'),
            $this->conciseLine('Local/918001@from-internal-pbx-00000012;2', 's', 'Up', '', 30, 'br1', 'u2'),
            $this->conciseLine('Local/918001@from-internal-pbx-00000012;1', 's', 'Up', '', 30, 'br2', 'u3'),
            $this->conciseLine('PJSIP/ccisgw-00000113', 's', 'Up', '05379902352', 30, 'br2', 'u4'),
        ];
        $commands = [];
        PbxMcpCallControl::$channelLinesProvider = static fn(): array => $lines;
        PbxMcpCallControl::$amiExecutor = static function (string $cmd) use (&$commands): string {
            $commands[] = $cmd;
            if (str_contains($cmd, 'Action: ParkedCalls')) {
                return "Response: Success\r\nEventList: start\r\n\r\n"
                    . "Event: ParkedCall\r\nParkeeChannel: PJSIP/ccisgw-00000113\r\nParkingSpace: 702\r\n\r\n"
                    . "Event: ParkedCallsComplete\r\n";
            }
            return "Response: Success\r\n\r\n";
        };

        // Transfer rejects external when policy off without touching AMI.
        self::assertTrue($this->dispatch('tools/call', ['name' => 'call_transfer', 'arguments' => ['extension' => '918001', 'target' => '05379902352']], null, null, $scopes)[1]['result']['isError']);
        self::assertCount(0, $commands);

        // Internal transfer redirects caller channel (ccisgw), not agent leg.
        $trResp = $this->dispatch('tools/call', ['name' => 'call_transfer', 'arguments' => ['extension' => '918001', 'target' => '918002']], null, null, $scopes)[1]['result']['structuredContent'];
        self::assertSame('transferred', $trResp['status']);
        self::assertStringContainsString('Action: Setvar', $commands[0]);
        self::assertStringContainsString('Channel: PJSIP/ccisgw-00000113', $commands[0]);
        self::assertStringContainsString('Value: 5', $commands[0]);
        self::assertStringContainsString('Action: Redirect', $commands[1]);
        self::assertStringContainsString('Channel: PJSIP/ccisgw-00000113', $commands[1]);
        self::assertStringContainsString('Context: from-internal-web-2', $commands[1]);
        self::assertStringContainsString('Exten: 918002', $commands[1]);

        // Park disabled -> error; enabled -> parks caller and resolves slot 702.
        $this->withTemporaryParking(false);
        self::assertTrue($this->dispatch('tools/call', ['name' => 'call_park', 'arguments' => ['extension' => '918001']], null, null, $scopes)[1]['result']['isError']);

        $this->withTemporaryParking(true);
        $commands = [];
        $parkResp = $this->dispatch('tools/call', ['name' => 'call_park', 'arguments' => ['extension' => '918001']], null, null, $scopes)[1]['result']['structuredContent'];
        self::assertSame('parked', $parkResp['status']);
        self::assertSame('702', $parkResp['parking_slot']);
        self::assertStringContainsString('Action: Park', $commands[0]);
        self::assertStringContainsString('Channel: PJSIP/ccisgw-00000113', $commands[0]);
        self::assertStringContainsString('AnnounceChannel: PJSIP/918001-webrtc-00000114', $commands[0]);

        // Hangup active vs idle.
        $commands = [];
        $hangResp = $this->dispatch('tools/call', ['name' => 'call_hangup', 'arguments' => ['extension' => '918001']], null, null, $scopes)[1]['result']['structuredContent'];
        self::assertSame('hung_up', $hangResp['status']);
        self::assertSame(3, $hangResp['hung_up_channels']);
        self::assertCount(3, $commands);

        PbxMcpCallControl::$channelLinesProvider = static fn(): array => [];
        $idleResp = $this->dispatch('tools/call', ['name' => 'call_hangup', 'arguments' => ['extension' => '918001']], null, null, $scopes)[1]['result']['structuredContent'];
        self::assertSame('no_active_call', $idleResp['status']);
        self::assertSame(0, $idleResp['hung_up_channels']);
    }

    private function createSipUser(string $ext, string $role, int $outboundGroup = 1, int $permGroup = 1): int
    {
        $id = (int) DBHelper::insert('sys_users', [
            'username' => 'mcp-cc-' . $ext . '-' . bin2hex(random_bytes(3)),
            'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
            'full_name' => 'MCP Call Test ' . $ext,
            'extension' => $ext,
            'extension_type' => 'sip',
            'role' => $role,
            'is_active' => 1,
            'is_device' => 0,
            'outbound_group' => $outboundGroup,
            'permission_group_id' => $permGroup,
        ]);
        if ($role === 'admin') {
            $this->db->prepare("INSERT INTO sys_user_roles (user_id, role_key) VALUES (?, 'admin')")->execute([$id]);
        }
        $this->userIds[] = $id;
        return $id;
    }

    private function withTemporaryParking(bool $active): void
    {
        if (!$this->tempParking) {
            $def = $this->db->query('SHOW CREATE TABLE pbx_parking')->fetch(PDO::FETCH_NUM)[1];
            $this->db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $def));
            $this->tempParking = true;
        }
        $this->db->exec('DELETE FROM pbx_parking');
        $this->db->prepare('INSERT INTO pbx_parking (id, is_active, parkext, slot_start, slot_end) VALUES (1, ?, ?, ?, ?)')
            ->execute([$active ? 1 : 0, '700', 701, 710]);
    }

    private function conciseLine(string $channel, string $exten, string $state, string $cid, int $duration, string $bridge, string $uid): string
    {
        $c = array_fill(0, 14, '');
        $c[0] = $channel;
        $c[1] = 'cc-internal';
        $c[2] = $exten;
        $c[3] = '1';
        $c[4] = $state;
        $c[5] = 'AppDial';
        $c[7] = $cid;
        $c[10] = '3';
        $c[11] = (string) $duration;
        $c[12] = $bridge;
        $c[13] = $uid;
        return implode('!', $c);
    }

    private function dispatch(string $method, array $params = [], ?array $selection = null, ?array $principal = null, ?array $scopes = null): array
    {
        return PbxMcpServer::dispatch(json_encode([
            'jsonrpc' => '2.0',
            'id' => 'test-cc-id',
            'method' => $method,
            'params' => (object) $params,
        ], JSON_THROW_ON_ERROR), '2025-11-25', $selection, $principal, $scopes);
    }
}
