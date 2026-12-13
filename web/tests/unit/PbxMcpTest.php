<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpServer.php';
require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpAccess.php';
require_once dirname(__DIR__, 2) . '/src/services/ApiTokenService.php';

final class PbxMcpTest extends TestCase
{
    public function testNegotiationAndToolDiscovery(): void
    {
        [$status, $response] = $this->dispatch('initialize', ['protocolVersion' => '2025-06-18']);
        self::assertSame(200, $status);
        self::assertSame('2025-06-18', $response['result']['protocolVersion']);
        self::assertSame('test-id', $response['id']);
        self::assertInstanceOf(stdClass::class, $response['result']['capabilities']['tools']);
        self::assertSame([202, null], PbxMcpServer::dispatch('{"jsonrpc":"2.0","method":"notifications/initialized"}', '2025-06-18'));

        [$status, $response] = $this->dispatch('tools/list');
        self::assertSame(200, $status);
        $tools = $response['result']['tools'];
        self::assertSame(['pbx_health', 'extension_status', 'queue_summary', 'call_statistics'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint']);
            self::assertFalse($tool['inputSchema']['additionalProperties']);
        }
    }

    public function testRejectsInvalidRequestsAndToolInputs(): void
    {
        self::assertSame(400, PbxMcpServer::dispatch('{', '')[0]);
        self::assertSame(400, PbxMcpServer::dispatch('[]', '')[0]);
        self::assertSame(400, PbxMcpServer::dispatch('{"jsonrpc":"2.0","id":null,"method":"ping"}', '')[0]);
        self::assertSame(400, PbxMcpServer::dispatch('{"jsonrpc":"2.0","id":1,"method":"ping"}', 'unsupported')[0]);
        self::assertSame(-32602, $this->dispatch('initialize', ['protocolVersion' => ''])[1]['error']['code']);
        self::assertSame(-32602, $this->dispatch('initialize', ['protocolVersion' => str_repeat('2', 33)])[1]['error']['code']);
        self::assertSame(-32601, $this->dispatch('unknown')[1]['error']['code']);
        self::assertSame(-32602, $this->dispatch('tools/call', ['name' => 'update_extension'])[1]['error']['code']);
        foreach ([
            ['name' => 'extension_status', 'arguments' => ['extension' => "100\n"]],
            ['name' => 'pbx_health', 'arguments' => ['include_details' => true]],
            ['name' => 'call_statistics', 'arguments' => ['hours' => 25]],
        ] as $params) {
            self::assertTrue($this->dispatch('tools/call', $params)[1]['result']['isError']);
        }
    }

    public function testHealthAndCallToolsReturnOnlySummaries(): void
    {
        [$status, $response] = $this->dispatch('tools/call', ['name' => 'pbx_health']);
        self::assertSame(200, $status);
        $data = $response['result']['structuredContent'];
        self::assertNotEmpty($data['checks']);
        foreach ($data['checks'] as $check) {
            self::assertSame(['check', 'status', 'checked_at'], array_keys($check));
        }
        self::assertSame($data, json_decode($response['result']['content'][0]['text'], true));

        [$status, $response] = $this->dispatch('tools/call', ['name' => 'call_statistics', 'arguments' => ['hours' => 1]]);
        self::assertSame(200, $status);
        self::assertSame(1, $response['result']['structuredContent']['hours']);
        self::assertIsInt($response['result']['structuredContent']['counts']['total']);
    }

    public function testToolSelectionAppliesToDiscoveryAndDirectCalls(): void
    {
        $selected = ['registration_summary', 'unknown'];
        self::assertSame(['registration_summary'], array_column($this->dispatch('tools/list', [], $selected)[1]['result']['tools'], 'name'));
        self::assertSame(-32602, $this->dispatch('tools/call', ['name' => 'pbx_health'], $selected)[1]['error']['code']);
        self::assertSame([], $this->dispatch('tools/list', [], [])[1]['result']['tools']);
        self::assertSame(-32602, $this->dispatch('tools/call', ['name' => 'registration_summary'])[1]['error']['code']);

        $data = $this->dispatch('tools/call', ['name' => 'registration_summary'], $selected)[1]['result']['structuredContent'];
        self::assertSame(['desk' => 0, 'web' => 0, 'mobile' => 0], $data['registered_by_device']);
        self::assertSame($data['extensions'], $data['without_registration']);
    }

    public function testKeyPolicyCanOnlyNarrowServerPermissions(): void
    {
        $scopes = PbxMcpAccess::scopesForSelection(false, ['pbx_health', 'queue_performance', '*', ['unknown']]);
        $allowed = PbxMcpAccess::additionalScopes();
        self::assertTrue(ApiRequestContext::matchesDedicatedScopes($scopes, PbxMcpAccess::SCOPE, $allowed));
        self::assertFalse(ApiRequestContext::matchesDedicatedScopes([...$scopes, 'system:read'], PbxMcpAccess::SCOPE, $allowed));
        self::assertSame(['pbx_health'], PbxMcpAccess::effectiveSelection(null, $scopes));
        self::assertSame(['queue_performance'], PbxMcpAccess::effectiveSelection(['queue_performance', 'queue_summary'], $scopes));
        self::assertSame([], PbxMcpAccess::effectiveSelection(['pbx_health'], PbxMcpAccess::scopesForSelection(false, [])));
        self::assertSame(['queue_summary'], PbxMcpAccess::effectiveSelection(['queue_summary'], [PbxMcpAccess::SCOPE]));

        $csrf = getCSRFToken();
        $dedicated = ApiTokenService::create(['csrf_token' => $csrf, 'name' => 'MCP scope fixture', 'scopes' => $scopes], $allowed);
        $unrelated = ApiTokenService::create(['csrf_token' => $csrf, 'name' => 'Non-MCP scope fixture', 'scopes' => ['system:read']]);
        try {
            self::assertTrue($dedicated['success']);
            self::assertTrue($unrelated['success']);
            $ids = array_column(ApiTokenService::all(PbxMcpAccess::SCOPE, $allowed), 'id');
            self::assertContains($dedicated['id'], array_map('intval', $ids));
            self::assertNotContains($unrelated['id'], array_map('intval', $ids));
            self::assertFalse(ApiTokenService::updateDedicatedScopes($unrelated['id'], $csrf, PbxMcpAccess::SCOPE, $scopes, $allowed)['success']);
            self::assertFalse(ApiTokenService::delete($unrelated['id'], $csrf, PbxMcpAccess::SCOPE, $allowed)['success']);
            $inherit = [PbxMcpAccess::SCOPE];
            self::assertTrue(ApiTokenService::updateDedicatedScopes($dedicated['id'], $csrf, PbxMcpAccess::SCOPE, $inherit, $allowed)['success']);
            self::assertSame($inherit, json_decode(DBHelper::fetchColumn('SELECT scopes_json FROM sys_api_tokens WHERE id = ?', [$dedicated['id']]), true));
            self::assertTrue(ApiTokenService::delete($dedicated['id'], $csrf, PbxMcpAccess::SCOPE, $allowed)['success']);
        } finally {
            getDB()->prepare('DELETE FROM sys_api_tokens WHERE id IN (?, ?)')->execute([$dedicated['id'] ?? 0, $unrelated['id'] ?? 0]);
        }
    }

    public function testNewReportsReturnAggregateData(): void
    {
        $trunks = $this->dispatch('tools/call', ['name' => 'trunk_registration_summary'], ['trunk_registration_summary'])[1]['result']['structuredContent'];
        self::assertTrue($trunks['available']);
        self::assertSame($trunks['trunks'], array_sum($trunks['states']));

        $db = getDB();
        $queue = 'mcp-' . bin2hex(random_bytes(6));
        $db->prepare("INSERT INTO pbx_queues (queue_name, title, is_active, members_json) VALUES (?, ?, 1, '[]')")->execute([$queue, $queue]);
        $id = (int) $db->lastInsertId();
        try {
            $event = $db->prepare('INSERT INTO cc_queue_logs (time_id, created_at, call_id, queue_name, agent, event, data1, data2, data3) VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?)');
            $now = time();
            $event->execute([$now - 20, $queue, $queue, 'NONE', 'ENTERQUEUE', '', '5559900011', '1']);
            $event->execute([$now - 14, $queue, $queue, '999123', 'CONNECT', '6', 'channel', '1']);
            $response = $this->dispatch('tools/call', ['name' => 'queue_performance', 'arguments' => ['queue_id' => $id]], ['queue_performance'])[1];
            $report = $response['result']['structuredContent'];
            self::assertSame(1, $report['metrics']['offered']);
            self::assertSame(1, $report['metrics']['answered']);
            self::assertSame(6, $report['metrics']['asa']);
            self::assertStringNotContainsString('5559900011', $response['result']['content'][0]['text']);
        } finally {
            $db->prepare('DELETE FROM cc_queue_logs WHERE queue_name = ?')->execute([$queue]);
            $db->prepare('DELETE FROM pbx_queues WHERE id = ?')->execute([$id]);
        }
    }

    private function dispatch(string $method, array $params = [], ?array $selection = null): array
    {
        return PbxMcpServer::dispatch(json_encode([
            'jsonrpc' => '2.0',
            'id' => 'test-id',
            'method' => $method,
            'params' => (object) $params,
        ], JSON_THROW_ON_ERROR), '2025-06-18', $selection);
    }
}
