<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PBX\Destinations\DestinationRegistry;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/ai/AiAppService.php';
require_once __DIR__ . '/../../src/services/ai/BuiltinAiAgentService.php';
require_once __DIR__ . '/../../src/services/ai/AiGateway.php';
require_once __DIR__ . '/../../src/services/ai/AiMemoryService.php';
require_once __DIR__ . '/../../src/services/ai/AiProviderClient.php';
require_once __DIR__ . '/../../src/services/ai/PbxToolRegistry.php';
require_once __DIR__ . '/../../src/services/ai/ReminderService.php';
require_once __DIR__ . '/../../src/services/PrivacyService.php';
require_once __DIR__ . '/../../src/sync/SyncAiApps.php';
require_once __DIR__ . '/../../modules/destinations/DestinationRegistry.php';

/**
 * Regression suite for Domain A AI Agent audit fixes (K1-K3, Y1-Y4, Y9, O1-O2, O9, L1-L4).
 */
final class BuiltinAiAgentAuditFixTest extends TestCase
{
    /** @var array<string, string> */
    private array $origSettings = [];
    /** @var array<string, int|false> */
    private array $origPlugins = [];
    /** @var array<string, mixed> */
    private array $origSession = [];

    protected function setUp(): void
    {
        $db = getDB();
        $this->origSettings = $db->query('SELECT setting_key, setting_value FROM sys_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['ailocal', 'aicloud', 'ai-knowledge'] as $slug) {
            $val = $db->query("SELECT enabled FROM sys_plugins WHERE slug = '{$slug}'")->fetchColumn();
            $this->origPlugins[$slug] = $val === false ? false : (int) $val;
        }
        $this->origSession = $_SESSION;
        PbxToolRegistry::$pjsipStatusesProvider = null;
        AiMemoryService::$chatter = null;
        AiMemoryService::$embedder = null;
    }

    protected function tearDown(): void
    {
        TtsHttp::$transport = null;
        SecretBox::useKey(null);
        PbxToolRegistry::$pjsipStatusesProvider = null;
        AiMemoryService::$chatter = null;
        AiMemoryService::$embedder = null;
        putenv('AIPBX_AI_TOKEN_FILE');

        $db = getDB();
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->exec('DELETE FROM sys_settings');
        $ins = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($this->origSettings as $k => $v) {
            $ins->execute([$k, $v]);
        }
        foreach ($this->origPlugins as $slug => $en) {
            if ($en !== false) {
                $db->prepare('UPDATE sys_plugins SET enabled = ? WHERE slug = ?')->execute([$en, $slug]);
            }
        }
        if (class_exists('PluginManager')) {
            PluginManager::resetCache();
        }
        $_SESSION = $this->origSession;
    }

    /** K1: Apache loopback port-80 rewrite exempts internal_ai_tools.php in both RewriteCond blocks. */
    public function testK1ApacheLoopbackAllowsInternalAiTools(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/install/08-webservers.sh');
        $matches = preg_match_all(
            '/RewriteCond %\{REQUEST_URI\} !\^\/api\/\([^)]*internal_ai_tools\\\\\.php\\\\\$[^)]*\) \[OR\]/',
            $script
        );
        $this->assertSame(2, $matches, 'Both port-80 RewriteCond blocks must allow loopback internal_ai_tools.php');
    }

    /** K2: transfer_call returns ext:<clean> route_id + PJSIP/<ext>-sip, and SyncAiApps emits pbx_ext_xfer. */
    public function testK2DynamicExtensionTransferActionAndDialplan(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, extension, role, is_active)
                       VALUES ('zz_k2_ext', 'x', 'K2 User', '7895', 'user', 1)");
            $res = PbxToolRegistry::execute('transfer_call', ['target' => '7895', 'announce' => 'Caller waiting']);
            $this->assertTrue($res['ok']);
            $this->assertSame('transfer', $res['action']['type'] ?? null);
            $this->assertSame('7895', $res['action']['target'] ?? null);
            $this->assertSame('ext:7895', $res['action']['route_id'] ?? null);
            $this->assertSame('PJSIP/7895-sip', $res['action']['endpoint'] ?? null);
        } finally {
            $db->rollBack();
        }

        SecretBox::useKey(str_repeat('k', 32));
        $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'aicloud'");
        PluginManager::resetCache();
        CloudAiService::save('openai', ['api_key' => 'sk-k2-test-123']);

        $app = [
            'id' => 95,
            'title' => 'K2 Builtin Agent',
            'app_type' => AiAppService::BUILTIN_AGENT,
            'model_id' => 'realtime',
            'speed' => '1.0',
            'max_concurrent' => 4,
            'text_template' => 'Hi',
            'dest_type' => 'hangup',
            'dest_id' => '',
            'is_active' => 1,
            'agent_tools' => BuiltinAiAgentService::toolsFromConfig([]),
            'config' => json_encode(['mode' => 'realtime', 'conversation' => true, 'realtime_account' => 'cloud:openai']),
        ];
        $conf = buildAiAppsDialplan([$app], str_repeat('ab', 32));
        $this->assertStringContainsString('GotoIf($["${AI_INTENT:0:4}" = "ext:"]?pbx_ext_xfer)', $conf);
        $this->assertStringContainsString('same => n(pbx_ext_xfer),NoOp(AI application 95: dynamic PBX extension transfer ${AI_INTENT})', $conf);
        $this->assertStringContainsString('same => n,Set(AI_XFER_EXT=${FILTER(0-9,${AI_INTENT:4})})', $conf);
        $this->assertStringContainsString('GotoIf($[${DIALPLAN_EXISTS(aipbx-ai-ext-transfer,${AI_XFER_EXT},1)}]?aipbx-ai-ext-transfer,${AI_XFER_EXT},1:fallback)', $conf);

        // Ensure pbx_ext_xfer appears before exten => h so it belongs to exten => s.
        $posXfer = strpos($conf, 'n(pbx_ext_xfer)');
        $posH = strpos($conf, 'exten => h,1');
        $this->assertNotFalse($posXfer);
        $this->assertNotFalse($posH);
        $this->assertLessThan($posH, $posXfer);
    }

    /** K3: AiMemoryService default embed/chat work without ai_cloud_providers and authorize CLI memory principal. */
    public function testK3MemoryDefaultEmbedderChatAndCliGatewayPrincipal(): void
    {
        $db = getDB();
        SecretBox::useKey(str_repeat('k', 32));
        $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug IN ('ailocal', 'aicloud')");
        PluginManager::resetCache();
        setSystemSetting('privacy_block_cloud_ai', '0');
        AiMemoryService::saveSettings(true, 60);
        CloudAiService::save('openai', ['api_key' => 'sk-k3-mem-secret', 'model' => 'gpt-4.1-mini']);
        AiBindingService::save('ai_call_analysis', 'chat', 'cloud:openai');

        // Must never query non-existent ai_cloud_providers; resolves configured embedder cleanly.
        $embedSel = AiMemoryService::resolveDefaultEmbedSelection();
        $this->assertSame('cloud:openai', $embedSel);
        $chatSel = AiMemoryService::resolveDefaultChatSelection();
        $this->assertSame('cloud:openai', $chatSel);

        // CLI background worker with empty session (user_id = 0) can execute memory chat + embed via AiGateway.
        $_SESSION = [];
        $tok = tempnam(sys_get_temp_dir(), 'mem-tok-');
        file_put_contents($tok, str_repeat('b', 64));
        putenv('AIPBX_AI_TOKEN_FILE=' . $tok);
        $opsSeen = [];
        TtsHttp::$transport = function (string $method, string $url, array $headers, string $body) use (&$opsSeen) {
            $d = json_decode($body, true);
            $opsSeen[] = $d['operation'];
            $resolved = AiGateway::resolve($d['request_id'], hash('sha256', $body));
            $this->assertSame('sk-k3-mem-secret', $resolved['connection']['api_key']);
            if ($d['operation'] === 'embed') {
                return [
                    'status' => 200,
                    'type' => 'application/json',
                    'body' => json_encode([
                        'protocol_version' => 1,
                        'request_id' => $d['request_id'],
                        'status' => 'succeeded',
                        'embedding' => [0.5, 0.5],
                        'dimensions' => 2,
                        'resolved_model_ref' => 'cloud:openai',
                        'usage' => [],
                    ]),
                ];
            }
            return [
                'status' => 200,
                'type' => 'application/json',
                'body' => json_encode([
                    'protocol_version' => 1,
                    'request_id' => $d['request_id'],
                    'status' => 'succeeded',
                    'output' => '[{"category":"preference","text":"Prefers English callback"}]',
                    'usage' => ['amount' => 12],
                ]),
            ];
        };

        try {
            $db->exec("DELETE FROM ai_memories WHERE entity_key = '+905559990011'");
            $stored = AiMemoryService::extractAndStore(
                'caller',
                '+905559990011',
                'Caller said they prefer English callbacks after 5pm.',
                'ai_call:00000000-0000-0000-0000-000000000001',
                'en'
            );
            $this->assertSame(1, $stored);
            $this->assertSame(['chat', 'embed'], $opsSeen);
            $memories = AiMemoryService::listForEntity('caller', '+905559990011');
            $this->assertCount(1, $memories);
            $this->assertSame('Prefers English callback', $memories[0]['fact_text']);
        } finally {
            @unlink($tok);
            $db->exec("DELETE FROM ai_memories WHERE entity_key = '+905559990011'");
            $db->exec("DELETE FROM ai_bindings WHERE feature = 'ai_call_analysis' AND task = 'chat'");
        }

        // Turning off ai_memory_enabled rejects the memory principal.
        AiMemoryService::saveSettings(false, 60);
        try {
            AiGateway::chat('cloud:openai', 'Hi', 'memory');
            $this->fail('Expected feature_disabled when ai_memory_enabled is 0');
        } catch (AiGatewayException $e) {
            $this->assertSame('feature_disabled', $e->errorCode);
        }

        // Verify ai_request.php and internal_dispatch.php delegate to AiRequestIngestService,
        // which hooks AiMemoryService::extractAndStore for built-in agent calls.
        $aiReqSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/ai_request.php');
        $dispatchSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/api/internal_dispatch.php');
        $ingestSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/ai/AiRequestIngestService.php');
        $this->assertStringContainsString('AiRequestIngestService::ingestFinishedCall', $aiReqSrc);
        $this->assertStringContainsString('AiRequestIngestService::ingestFinishedCall', $dispatchSrc);
        $this->assertStringContainsString('AiMemoryService::extractAndStore', $ingestSrc);
    }

    /** Y1: Built-in AI Agent fallback resumes pre-queue, and deletion is blocked while assigned to a queue. */
    public function testY1PreQueueBuiltinFallbackAndDeleteGuard(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO pbx_ai_apps (title, app_type, model_id, speed, max_concurrent, text_template, dest_type, dest_id, config, is_active)
                          VALUES ('Y1 Builtin PreQ', 'builtin_agent', 'realtime', 1.0, 5, 'Hello', 'hangup', '', ?, 1)")
                ->execute([json_encode(['mode' => 'realtime', 'conversation' => true])]);
            $aiId = (int) $db->lastInsertId();

            $db->prepare("INSERT INTO pbx_queues (queue_name, title, strategy, timeout, retry, wrapuptime, musicclass, pre_queue_ai_app_id, is_active)
                          VALUES ('zz_y1_preq', 'Y1 Queue', 'ringall', 15, 5, 0, 'default', ?, 1)")
                ->execute([$aiId]);

            $app = AiAppService::get($aiId);
            $app['agent_tools'] = BuiltinAiAgentService::toolsFromConfig(AiAppService::config($app));
            $conf = buildAiAppsDialplan([$app], str_repeat('ab', 32));
            $this->assertStringContainsString('same => n(fallback),NoOp', $conf);
            $fallbackSection = substr($conf, (int) strpos($conf, 'same => n(fallback),NoOp'));
            $this->assertStringContainsString(
                'GotoIf($["${AIPBX_PRE_QUEUE_Q}" != ""]?aipbx-queue-resume-${AIPBX_PRE_QUEUE_Q},s,1)',
                $fallbackSection
            );

            $this->assertGreaterThan(0, DestinationRegistry::usageCount('builtin_ai_agent', (string) $aiId));
            $this->assertGreaterThan(0, DestinationRegistry::usageCount('ai_app', (string) $aiId));

            try {
                AiAppService::delete($aiId, true);
                $this->fail('Deleting an AI agent assigned as pre_queue_ai_app_id must be refused');
            } catch (InvalidArgumentException $e) {
                $this->assertSame(t('srv_tc.err_in_use'), $e->getMessage());
            }
        } finally {
            $db->rollBack();
        }
    }

    /** Y2: extension_state aggregates real -sip, -webrtc, -mob-webrtc endpoints without implode() TypeError. */
    public function testY2ExtensionStateAggregatesRealEndpoints(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, extension, role, is_active, dnd_enabled, call_forward_number)
                       VALUES ('zz_y2', 'x', 'Y2 Agent', '7896', 'user', 1, 0, NULL)");

            PbxToolRegistry::$pjsipStatusesProvider = static fn (): array => [
                '7896-sip' => 'Unavailable',
                '7896-webrtc' => 'In use',
                '7896-mob-webrtc' => 'Not in use',
            ];
            $busy = PbxToolRegistry::execute('extension_state', ['extension' => '7896']);
            $this->assertTrue($busy['ok']);
            $this->assertStringContainsString('busy', $busy['text']);

            PbxToolRegistry::$pjsipStatusesProvider = static fn (): array => [
                '7896-sip' => 'Unavailable',
                '7896-webrtc' => 'Ringing',
            ];
            $ring = PbxToolRegistry::execute('extension_state', ['extension' => '7896']);
            $this->assertStringContainsString('ringing', $ring['text']);

            PbxToolRegistry::$pjsipStatusesProvider = static fn (): array => [
                '7896-sip' => 'Unavailable',
                '7896-webrtc' => 'Not in use',
            ];
            $avail = PbxToolRegistry::execute('extension_state', ['extension' => '7896']);
            $this->assertStringContainsString('available', $avail['text']);

            PbxToolRegistry::$pjsipStatusesProvider = static fn (): array => [
                '7896-sip' => 'Unavailable',
                '7896-webrtc' => 'Unavailable',
                '1000-sip' => 'Not in use',
            ];
            $offline = PbxToolRegistry::execute('extension_state', ['extension' => '7896']);
            $this->assertStringContainsString('offline (unavailable)', $offline['text']);
        } finally {
            $db->rollBack();
        }
    }

    /** Y3: set_dnd and set_forward mark general_dialplan pending sync (not extensions). */
    public function testY3SetDndAndSetForwardMarkGeneralDialplan(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, extension, role, is_active, dnd_enabled, call_forward_number)
                       VALUES ('zz_y3', 'x', 'Y3 User', '7897', 'user', 1, 0, NULL)");

            $r1 = PbxToolRegistry::execute('set_dnd', ['extension' => '7897', 'enabled' => true, 'confirmed' => true], ['auth_ext' => '7897']);
            $this->assertTrue($r1['ok']);
            $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_id = '7897'")->fetchColumn());
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'extensions' AND entity_id = '7897'")->fetchColumn());

            $r2 = PbxToolRegistry::execute('set_forward', ['extension' => '7897', 'target' => '7898', 'confirmed' => true], ['auth_ext' => '7897']);
            $this->assertTrue($r2['ok']);
            $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_id = '7897'")->fetchColumn());
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'extensions' AND entity_id = '7897'")->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }

    /** Y4: leave_message uses unique message UUIDs (no collision with call_uuid) and redacts PII when enabled. */
    public function testY4LeaveMessageUniqueUuidAndPrivacyRedaction(): void
    {
        $db = getDB();
        setSystemSetting('privacy_pci_pause_enabled', '1');
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, extension, role, is_active)
                       VALUES ('zz_y4', 'x', 'Y4 User', '7898', 'user', 1)");
            $sharedCallUuid = '11111111-2222-4333-8444-555555555555';
            $ctx = ['app_id' => 1, 'call_uuid' => $sharedCallUuid, 'caller' => '05551112233', 'caller_name' => 'Caller'];

            $m1 = PbxToolRegistry::execute('leave_message', [
                'recipient' => '7898',
                'message' => 'Contact me at alice@example.com ASAP',
                'confirmed' => true,
            ], $ctx);
            $m2 = PbxToolRegistry::execute('leave_message', [
                'recipient' => '7898',
                'message' => 'Second message for 7898',
                'confirmed' => true,
            ], $ctx);
            $this->assertTrue($m1['ok']);
            $this->assertTrue($m2['ok']);

            // End-of-call ai_request.php record with the original call_uuid must still insert without collision.
            $db->prepare('INSERT INTO ai_requests (app_id, call_uuid, caller, intent_id, transcript) VALUES (1, ?, ?, ?, ?)')
                ->execute([$sharedCallUuid, '05551112233', 'none', 'Full call log']);

            $rows = $db->query("SELECT call_uuid, transcript FROM ai_requests WHERE intent_id = 'leave_message' AND caller = '05551112233'")->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(2, $rows);
            foreach ($rows as $r) {
                $this->assertStringStartsWith('msg-', $r['call_uuid']);
                $this->assertSame(36, strlen($r['call_uuid']));
                $this->assertNotSame($sharedCallUuid, $r['call_uuid']);
            }
            $transcripts = implode("\n", array_column($rows, 'transcript'));
            $this->assertStringNotContainsString('alice@example.com', $transcripts);
            $this->assertStringContainsString('[REDACTED-EMAIL]', $transcripts);
        } finally {
            $db->rollBack();
        }
    }

    /** Y9: openai_compat is a valid Cloud TTS provider, and google adapter builds :embedContent URL for embed. */
    public function testY9OpenAiCompatTtsAndGoogleEmbedGatewayConfig(): void
    {
        $this->assertContains('openai_compat', AiAppService::CLOUD_TTS_PROVIDERS);

        $db = getDB();
        SecretBox::useKey(str_repeat('k', 32));
        $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'aicloud'");
        PluginManager::resetCache();
        setSystemSetting('privacy_block_cloud_ai', '0');

        CloudAiService::save('google_ai', ['api_key' => 'g-embed-secret-123']);
        $conn = AiGateway::connection('cloud:google_ai', [], 'embed');
        $this->assertSame('google', $conn['adapter']);
        $this->assertSame('gemini-embedding-001', $conn['model']);
        $this->assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent',
            $conn['url']
        );

        $direct = AiProviderClient::gatewayConfig('google_ai', ['embed_model' => 'models/text-embedding-004'], 'embed');
        $this->assertSame('text-embedding-004', $direct['model']);
        $this->assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent',
            $direct['url']
        );
    }

    /** O1 & L2: serviceConfig includes timezone and defaults Google AI realtime voice to Kore. */
    public function testO1TimezoneAndL2GoogleRealtimeDefaultVoice(): void
    {
        $db = getDB();
        SecretBox::useKey(str_repeat('k', 32));
        $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'aicloud'");
        PluginManager::resetCache();
        setSystemSetting('privacy_block_cloud_ai', '0');
        CloudAiService::save('google_ai', ['api_key' => 'g-rt-secret']);

        $builtinCfg = BuiltinAiAgentService::serviceConfig([
            'id' => 101,
            'title' => 'Gemini Agent',
            'app_type' => AiAppService::BUILTIN_AGENT,
            'model_id' => 'realtime',
            'speed' => '1.0',
            'config' => json_encode(['mode' => 'realtime', 'conversation' => true, 'realtime_account' => 'cloud:google_ai']),
        ]);
        $this->assertSame(date_default_timezone_get(), $builtinCfg['timezone'] ?? null);
        $this->assertSame('Kore', $builtinCfg['realtime_cloud']['voice'] ?? null);

        $voiceReqCfg = AiAppService::serviceConfig([
            'id' => 102,
            'title' => 'Voice Req',
            'app_type' => 'voice_requests',
            'model_id' => 'local:piper-tr-fahrettin',
            'speed' => '1.0',
            'config' => json_encode(['greeting' => 'Hi', 'intents' => []]),
        ]);
        $this->assertSame(date_default_timezone_get(), $voiceReqCfg['timezone'] ?? null);
    }

    /** O2: maskDiagnosticEntry preserves parent keyName across numeric arrays (transcripts & conversation). */
    public function testO2DiagnosticMaskingRedactsTranscriptArrayItems(): void
    {
        setSystemSetting('privacy_pci_pause_enabled', '1');
        $entry = [
            'uuid' => '22222222-3333-4444-8555-666666666666',
            'transcripts' => [
                'My email is bob@example.com',
                'Second line with carol@example.org',
            ],
            'conversation' => [
                ['role' => 'caller', 'text' => 'Send invoice to dave@example.net'],
            ],
        ];
        $masked = BuiltinAiAgentService::maskDiagnosticEntry($entry);
        $this->assertSame('[REDACTED-EMAIL]', trim(str_replace('My email is', '', $masked['transcripts'][0])));
        $this->assertStringNotContainsString('carol@example.org', $masked['transcripts'][1]);
        $this->assertStringNotContainsString('dave@example.net', $masked['conversation'][0]['text']);

        // View must also pass Calls tab transcripts through PrivacyService::redactTranscriptIfEnabled.
        $viewSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/views/builtin_ai_agent/index.php');
        $this->assertStringContainsString('PrivacyService::redactTranscriptIfEnabled', $viewSrc);
    }

    /** O9 & L1 & L3 & L4: ReminderService local-only TTS, JS palette/validator, extension: prefix, lang/controller/base fixes. */
    public function testO9AndL1L3L4StaticContracts(): void
    {
        $remSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/ai/ReminderService.php');
        $this->assertStringContainsString("resolveTaskBinding(0, 'tts', (string) AiBindingService::resolve('reminders', 'tts'), \$lang, false)", $remSrc);

        $jsSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/builtin_ai_agent.js');
        $this->assertStringContainsString("'order_lookup'", $jsSrc);
        $this->assertStringNotContainsString("v('name') || 'lookup'", $jsSrc);
        $this->assertStringContainsString('transferNames', $jsSrc);
        $this->assertStringContainsString('httpNames', $jsSrc);
        $this->assertStringContainsString('greetingCounts', $jsSrc);

        $viewSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/views/builtin_ai_agent/index.php');
        $this->assertStringContainsString("'extension' => 'extension:'", $viewSrc);

        $enStrings = require dirname(__DIR__, 2) . '/lang/en.php';
        $this->assertStringNotContainsString('agent-tools.txt', $enStrings['builtin_ai_agent.help']);
        $this->assertStringContainsString('{transfer,', $enStrings['builtin_ai_agent.help']);
        $this->assertStringContainsString('{transfer,', $enStrings['builtin_ai_agent.tool_example']);

        $ctrlSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/controllers/BuiltinAiAgentController.php');
        $this->assertStringContainsString("'stats' => BuiltinAiAgentService::stats(),", $ctrlSrc);

        $baseSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/core/BaseController.php');
        $this->assertStringContainsString("PortalHooks::query(", $baseSrc);
        $this->assertStringContainsString("'layout.pre_content_banners'", $baseSrc);
        $hooksSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/bootstrap_hooks.php');
        $this->assertStringContainsString("userHasRole('admin')", $hooksSrc);
    }
}
