<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/plugins/pbx-mcp/PbxMcpServer.php';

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

    private function dispatch(string $method, array $params = []): array
    {
        return PbxMcpServer::dispatch(json_encode([
            'jsonrpc' => '2.0',
            'id' => 'test-id',
            'method' => $method,
            'params' => (object) $params,
        ], JSON_THROW_ON_ERROR), '2025-06-18');
    }
}
