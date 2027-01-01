<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/ai/CloudAiService.php';
require_once __DIR__ . '/../../src/services/ai/AiAccountTester.php';
require_once __DIR__ . '/../../src/services/ai/BuiltinAiAgentService.php';
require_once __DIR__ . '/../../src/core/PluginAiProviderRegistry.php';

/**
 * AI → Cloud services: speech to text request shapes per provider (fake
 * transport), engine choices, usage counting.
 */
final class CloudAiServiceTest extends TestCase
{
    private array $calls = [];
    private array $before = [];
    private string $pluginRegistryFile = '';

    protected function setUp(): void
    {
        $this->before = getDB()->query("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key LIKE 'ai_tts.%' OR setting_key LIKE 'ai_engine.%' OR setting_key LIKE 'ai_limit.%' OR setting_key LIKE 'ai_use.%' OR setting_key = 'ai_languages' OR setting_key = 'ai_cloud_accounts' OR setting_key LIKE 'ai_cloud_cache.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $_SESSION['user_id'] = null;
        AiEndpointGuard::$resolver = static fn (string $host): array => ['93.184.216.34'];
        $this->pluginRegistryFile = sys_get_temp_dir() . '/aipbx_cloud_ai_test_plugins_' . bin2hex(random_bytes(6)) . '.json';
        putenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE=' . $this->pluginRegistryFile);
        AiProviderManifest::resetCache();
    }

    protected function tearDown(): void
    {
        TtsHttp::$transport = null;
        AiEndpointGuard::$resolver = null;
        putenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE');
        if ($this->pluginRegistryFile !== '' && is_file($this->pluginRegistryFile)) {
            @unlink($this->pluginRegistryFile);
        }
        AiProviderManifest::resetCache();
        $ref = new ReflectionProperty(LocalAiService::class, 'modelsCache');
        $ref->setValue(null, null);
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'ai_tts.%' OR setting_key LIKE 'ai_engine.%' OR setting_key LIKE 'ai_limit.%' OR setting_key LIKE 'ai_use.%' OR setting_key = 'ai_languages' OR setting_key = 'ai_cloud_accounts' OR setting_key LIKE 'ai_cloud_cache.%'");
        $st = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($this->before as $k => $v) {
            $st->execute([$k, $v]);
        }
        $db->exec("DELETE FROM ai_cloud_usage WHERE provider LIKE 'test%' OR provider IN ('deepgram', 'groq', 'openai', 'nvidia', 'qwen', 'openai_compat', 'trustedrouter', 'martllm', 'openrouter', 'mistral', 'cohere')");
    }

    private function fake(array $answer): void
    {
        TtsHttp::$transport = function (string $method, string $url, array $headers, ?string $body) use ($answer) {
            $this->calls[] = compact('method', 'url', 'headers', 'body');
            return ['status' => 200, 'body' => json_encode($answer), 'type' => 'application/json'];
        };
    }

    private static function wav(float $seconds, int $rate = 16000): string
    {
        $pcm = str_repeat("\0\0", (int) ($seconds * $rate));
        return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
    }

    public function testLanguagesComeFromTheBuiltInTable(): void
    {
        $this->assertGreaterThan(80, count(CloudAiService::languages()), 'the whole table, not three languages');
        $this->assertSame('de', CloudAiService::language('de-AT'));
        $this->assertSame('pt', CloudAiService::language('pt_BR'));
        $this->assertSame('pt-pt', CloudAiService::language('pt_PT'));
        $this->assertSame('pt-PT', CloudAiService::languageLocale('pt-PT'));
        $this->assertSame('European Portuguese', CloudAiService::languageName('pt-PT'));
        $this->assertSame('pt', AiLanguages::iso639('pt-PT'));
        $this->assertSame('nb', CloudAiService::language('no'), 'an alias');
        $this->assertSame('fil', CloudAiService::language('tl'));
        $this->assertSame(CloudAiService::language(''), CloudAiService::language('xx-unknown'), 'an unknown code is the PBX default');
        $this->assertSame('Turkish', CloudAiService::languageName('tr'));
        $this->assertSame('pt-BR', CloudAiService::languageLocale('pt'));
        foreach (AiLanguages::TABLE as $code => $l) {                         // every locale starts with its code
            $this->assertStringStartsWith($code, strtolower($l['locale']));
        }
    }

    public function testAzureSpeechToTextUsesTheLocaleOfTheLanguage(): void
    {
                CloudAiService::save('azure', ['api_key' => 'az-key-123', 'region' => 'westeurope']);
        $this->fake(['DisplayText' => 'Olá']);
        $this->assertSame('Olá', CloudAiService::stt('azure', self::wav(1), 'pt')['text']);
        $this->assertStringContainsString('language=pt-BR', $this->calls[0]['url']);
    }

    public function testWavSeconds(): void
    {
        $this->assertEqualsWithDelta(2.5, CloudAiService::wavSeconds(self::wav(2.5)), 0.001);
        $this->assertSame(0.0, CloudAiService::wavSeconds('nope'));
    }

    public function testDeepgramRequestAndUsage(): void
    {
        CloudAiService::save('deepgram', ['api_key' => 'dg-key']);
        $this->assertSame(['deepgram'], array_values(array_intersect(CloudAiService::withCap('stt'), ['deepgram'])));
        $this->fake(['results' => ['channels' => [['alternatives' => [['transcript' => 'iki havlu lütfen']]]]]]);
        $r = CloudAiService::stt('deepgram', self::wav(1.5), 'tr');
        $this->assertSame('iki havlu lütfen', $r['text']);
        $c = $this->calls[0];
        $this->assertStringStartsWith('https://api.deepgram.com/v1/listen?', $c['url']);
        $this->assertStringContainsString('language=tr', $c['url']);
        $this->assertSame('Token dg-key', $c['headers']['Authorization']);
        $this->assertSame('audio/wav', $c['headers']['Content-Type']);
        $this->assertEqualsWithDelta(1.5, CloudAiService::usageThisMonth()['deepgram']['stt_seconds'], 0.01);
    }

    public function testGroqSendsMultipartWhisper(): void
    {
        CloudAiService::save('groq', ['api_key' => 'gq']);
        $this->fake(['text' => ' Klima çalışmıyor. ']);
        $r = CloudAiService::stt('groq', self::wav(1), 'de');
        $this->assertSame('Klima çalışmıyor.', $r['text']);
        $c = $this->calls[0];
        $this->assertSame('https://api.groq.com/openai/v1/audio/transcriptions', $c['url']);
        $this->assertStringStartsWith('multipart/form-data; boundary=', $c['headers']['Content-Type']);
        $this->assertStringContainsString('name="language"' . "\r\n\r\nde", $c['body']);
        $this->assertStringContainsString('whisper-large-v3-turbo', $c['body']);
    }

    public function testProviderWithoutSttOrKeyIsRefused(): void
    {
        $this->expectException(CloudAiException::class);
        CloudAiService::stt('claude', self::wav(1), 'tr');
    }

    public function testQwenSttUsesTheNativeDashScopeApi(): void
    {
        CloudAiService::save('qwen', ['api_key' => 'sk-qwen-123', 'base_url' => 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1']);
        $this->assertContains('qwen', CloudAiService::withCap('stt'));
        $this->fake(['text' => '你好', 'usage' => ['duration' => 3]]);
        $r = CloudAiService::stt('qwen', self::wav(1), 'zh');
        $this->assertSame('你好', $r['text']);
        $c = $this->calls[0];
        $this->assertSame('https://dashscope-intl.aliyuncs.com/api/v1/services/aigc/multimodal-generation/generation', $c['url']);
        $this->assertSame('Bearer sk-qwen-123', $c['headers']['Authorization']);
        $this->assertSame('disable', $c['headers']['X-DashScope-SSE']);
        $body = json_decode($c['body'], true);
        $this->assertSame('qwen-audio-3.0-asr-flash', $body['model']);
        $this->assertSame('16000', $body['parameters']['sample_rate']);
        $data = $body['input']['messages'][0]['content'][0]['input_audio']['data'];
        $this->assertStringStartsWith('data:audio/wav;base64,', $data);
        $this->assertSame('RIFF', substr(base64_decode(substr($data, 22)), 0, 4));
    }

    public function testQwenSttResamples8kHzRecordingsTo16kHz(): void
    {
        CloudAiService::save('qwen', ['api_key' => 'sk-qwen-123']);
        $this->fake(['text' => 'ok']);
        CloudAiService::stt('qwen', self::wav(1, 8000), 'zh');
        $body = json_decode($this->calls[0]['body'], true);
        $data = $body['input']['messages'][0]['content'][0]['input_audio']['data'];
        $decoded = base64_decode(substr($data, 22));
        $rate = unpack('V', substr($decoded, strpos($decoded, 'fmt ') + 12, 4))[1];
        $this->assertSame(16000, $rate);
    }

    public function testQwenSttMainlandHost(): void
    {
        CloudAiService::save('qwen', ['api_key' => 'sk-qwen-123', 'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1']);
        $this->fake(['text' => 'ok']);
        CloudAiService::stt('qwen', self::wav(1), 'zh');
        $this->assertStringStartsWith('https://dashscope.aliyuncs.com/api/v1/', $this->calls[0]['url']);
    }

    public function testQwenSttSilenceIsAnEmptyTranscript(): void
    {
        CloudAiService::save('qwen', ['api_key' => 'sk-qwen-123']);
        TtsHttp::$transport = function (string $method, string $url, array $headers, ?string $body) {
            $this->calls[] = compact('method', 'url', 'headers', 'body');
            return ['status' => 400, 'body' => '{}', 'type' => 'application/json'];
        };
        $this->assertSame('', CloudAiService::stt('qwen', self::wav(1), 'zh')['text']);
    }

    public function testOpenAiCompatRoutesQwenAudioAsrToNativeDashScopeApi(): void
    {
        CloudAiService::save('openai_compat', [
            'api_key' => 'sk-maas-123',
            'base_url' => 'https://ws123.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'model' => 'qwen-plus',
            'stt_model' => 'qwen-audio-3.0-asr-flash',
        ]);
        $this->fake(['text' => '您好']);
        $r = CloudAiService::stt('openai_compat', self::wav(1, 8000), 'zh');
        $this->assertSame('您好', $r['text']);
        $this->assertSame(
            'https://ws123.cn-beijing.maas.aliyuncs.com/api/v1/services/aigc/multimodal-generation/generation',
            $this->calls[0]['url']
        );
        $this->assertSame('disable', $this->calls[0]['headers']['X-DashScope-SSE']);

        // Standard DashScope multimodal-generation payload nests text under output.choices[0].message.content[0].text.
        $this->fake(['output' => ['choices' => [['message' => ['content' => [['text' => '你好世界']]]]]]]);
        $r2 = CloudAiService::stt('openai_compat', self::wav(1, 16000), 'zh');
        $this->assertSame('你好世界', $r2['text']);
    }

    public function testCustomRealtimeSettingsStaySeparateFromChat(): void
    {
        require_once __DIR__ . '/../../src/services/ai/AiAppService.php';
        $db = getDB();
        $enabled = $db->query("SELECT enabled FROM sys_plugins WHERE slug = 'aicloud'")->fetchColumn();
        $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'aicloud'");
        PluginManager::resetCache();
        try {
            $id = CloudAiService::addAccount('openai_compat', 'Realtime fixture', [
                'base_url' => 'https://chat.example.test/v1',
                'model' => 'chat-model',
                'realtime_model' => 'voice-model',
                'realtime_protocol' => 'openai_ga',
                'realtime_audio_format' => 'pcm16',
                'realtime_ws_url' => 'wss://voice.example.test/realtime',
            ]);
            $app = [
                'id' => 99, 'title' => 'RT Agent', 'app_type' => 'builtin_agent', 'model_id' => 'realtime',
                'speed' => '1',
                'config' => json_encode(['mode' => 'realtime', 'conversation' => true, 'realtime_account' => 'cloud:' . $id]),
            ];
            $cfg = BuiltinAiAgentService::serviceConfig($app)['realtime_cloud'];
            $this->assertSame('voice-model', $cfg['model']);
            $this->assertSame('openai_ga', $cfg['protocol']);
            $this->assertSame('pcm16', $cfg['audio_format']);
            $this->assertSame('wss://voice.example.test/realtime', $cfg['ws_url']);
            $this->assertSame('chat-model', CloudAiService::llmSettings($id)['model']);

            foreach ([
                ['realtime_protocol' => 'unsupported'],
                ['realtime_audio_format' => 'unsupported'],
                ['realtime_ws_url' => 'https://voice.example.test/realtime'],
                ['realtime_ws_url' => 'wss://user:pass@voice.example.test/realtime'],
                ['realtime_ws_url' => 'wss://169.254.169.254/realtime'],
                ['realtime_ws_url' => 'wss://metadata.google.internal/realtime'],
            ] as $invalid) {
                try {
                    CloudAiService::save($id, $invalid + ['model' => 'unwanted-change']);
                    $this->fail('Invalid Realtime configuration was accepted');
                } catch (CloudAiException $e) {
                    $this->assertSame('chat-model', CloudAiService::config($id)['model']);
                }
            }

            CloudAiService::save($id, [
                'base_url' => 'https://chat.example.test/v1', 'model' => 'chat-model',
                'realtime_model' => '', 'realtime_protocol' => '', 'realtime_audio_format' => '', 'realtime_ws_url' => '', 'realtime_temperature' => '',
            ]);
            $cfg = BuiltinAiAgentService::serviceConfig($app)['realtime_cloud'];
            $this->assertSame('chat-model', $cfg['model']);
            $this->assertSame('', $cfg['protocol']);
            $this->assertArrayNotHasKey('audio_format', $cfg);
            $this->assertArrayNotHasKey('ws_url', $cfg);

            // Resolved broker credentials carry explicit cleared overrides so secret_refs.resolve() drops stale disk values.
            $resolved = BuiltinAiAgentService::serviceConfig($app, true)['realtime_cloud'];
            $this->assertSame('', $resolved['ws_url']);
            $this->assertSame('', $resolved['audio_format']);
            $this->assertNull($resolved['temperature']);

            // Qwen accepts workspace wss:// realtime_ws_url and rejects cleartext ws:// and private/loopback hosts.
            $qid = CloudAiService::addAccount('qwen', 'Qwen MaaS fixture', [
                'api_key' => 'sk-qwen-ws-test-1234',
                'model' => 'qwen-plus',
                'realtime_model' => 'qwen3.8-omni-flash-realtime',
                'realtime_ws_url' => 'wss://ws-abc.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime',
            ]);
            $qApp = [
                'id' => 100, 'title' => 'Qwen RT', 'app_type' => 'builtin_agent', 'model_id' => 'realtime',
                'speed' => '1',
                'config' => json_encode(['mode' => 'realtime', 'conversation' => true, 'realtime_account' => 'cloud:' . $qid]),
            ];
            $qCfg = BuiltinAiAgentService::serviceConfig($qApp)['realtime_cloud'];
            $this->assertSame('wss://ws-abc.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime', $qCfg['ws_url']);
            foreach ([
                'ws://ws-abc.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime',
                'wss://127.0.0.1/api-ws/v1/realtime',
                'wss://10.0.0.5/api-ws/v1/realtime',
                'wss://localhost/api-ws/v1/realtime',
                'wss://169.254.169.254/latest/meta-data',
            ] as $badQwenWs) {
                try {
                    CloudAiService::save($qid, ['realtime_ws_url' => $badQwenWs]);
                    $this->fail('Forbidden realtime_ws_url was accepted for Qwen: ' . $badQwenWs);
                } catch (CloudAiException $e) {
                    $this->assertSame('wss://ws-abc.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime', CloudAiService::config($qid)['realtime_ws_url']);
                }
            }
        } finally {
            if ($enabled !== false) {
                $db->prepare("UPDATE sys_plugins SET enabled = ? WHERE slug = 'aicloud'")->execute([$enabled]);
            }
            PluginManager::resetCache();
        }
    }

    public function testSeveralAccountsOfOneProvider(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'ai_tts.openai.%' OR setting_key = 'ai_cloud_accounts'");
        $first = CloudAiService::addAccount('openai', 'Sales', ['api_key' => 'sk-first-1234567890']);
        $second = CloudAiService::addAccount('openai', 'Support', ['api_key' => 'sk-second-1234567890']);
        $this->assertSame(['openai', 'openai_b'], [$first, $second], 'the first keeps the id engine choices know');
        $this->assertSame('openai', CloudAiService::typeOf($second));
        $this->assertSame('Support', CloudAiService::provider($second)['title']);
        $this->assertSame('OpenAI', CloudAiService::provider($second)['provider_title']);
        $this->assertSame('sk-second-1234567890', CloudAiService::config($second)['api_key']);
        $this->assertSame('sk-first-1234567890', CloudAiService::config($first)['api_key']);
        $this->assertContains($second, CloudAiService::withCap('llm'));
        // The AI service is told the provider, not the account.
        $this->assertSame('openai', CloudAiService::llmSettings($second)['provider']);
        $this->assertSame('OpenAiTts', (new ReflectionClass(AiTtsService::providerClass($second)))->getShortName());

        // Unsaved form fields are not an account: a failed save leaves nothing behind.
        try {
            CloudAiService::addAccount('openai_compat', 'Bad', ['base_url' => 'ftp://x', 'model' => 'm']);
            $this->fail('expected a refusal');
        } catch (CloudAiException $e) {
            $this->assertArrayNotHasKey('openai_compat', CloudAiService::accounts());
        }

        CloudAiService::setEnabled($second, false);
        $this->assertFalse(CloudAiService::configured($second), 'switched off');
        $this->assertNotContains($second, CloudAiService::withCap('llm'));
        $this->assertArrayHasKey($second, CloudAiService::accounts(), 'still listed, its settings kept');
        CloudAiService::setEnabled($second, true);
        $this->assertTrue(CloudAiService::configured($second));

        CloudAiService::deleteAccount($second);
        $this->assertArrayNotHasKey($second, CloudAiService::accounts());
        $this->assertSame('sk-first-1234567890', CloudAiService::config($first)['api_key'], 'the other account keeps its key');
        CloudAiService::deleteAccount($first);
        $this->assertArrayNotHasKey('openai', CloudAiService::accounts());
        $this->assertFalse(CloudAiService::configured('openai'));
        $this->assertSame('openai', CloudAiService::addAccount('openai', '', ['api_key' => 'sk-again-1234567890']), 'a deleted type id is free again');
        $this->assertSame('OpenAI', CloudAiService::label('openai'));
        $this->assertSame(['openai'], array_keys(array_filter(json_decode((string) getSystemSetting('ai_cloud_accounts', '{}'), true), fn($a) => $a['type'] === 'openai')), 'no mark left by a deletion');

        // Local Ollama works on its defaults alone: deleted, it must not come back by itself.
        $this->assertArrayHasKey('ollama', CloudAiService::accounts());
        CloudAiService::deleteAccount('ollama');
        $this->assertArrayNotHasKey('ollama', CloudAiService::accounts());
        $this->assertFalse(CloudAiService::configured('ollama'));
        $this->assertSame('ollama', CloudAiService::addAccount('ollama', '', []));
        $this->assertTrue(CloudAiService::configured('ollama'));
    }

    public function testAnAccountStoredBeforeTheListIsTheProvidersOwn(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key = 'ai_cloud_accounts'");
        CloudAiService::save('deepgram', ['api_key' => 'dg-old-1234567890']);
        $this->assertSame(['type' => 'deepgram', 'name' => '', 'enabled' => true], CloudAiService::accounts()['deepgram']);
        $this->assertContains('deepgram', CloudAiService::withCap('stt'));
        $this->expectException(CloudAiException::class);
        CloudAiService::typeOf('deepgram_b');
    }

    public function testSecretsAreEncryptedAndMasked(): void
    {
        CloudAiService::save('google_ai', ['api_key' => 'AIzaSyTestKey12345']);
        $raw = (string) getSystemSetting('ai_tts.google_ai.api_key', '');
        $this->assertStringNotContainsString('AIzaSyTestKey12345', $raw);
        $page = array_column(CloudAiService::forPage(), null, 'id')['google_ai'];
        $this->assertTrue($page['configured']);
        $this->assertSame('', $page['fields'][0]['value']);
        $this->assertNotSame('', $page['fields'][0]['masked']);
    }

    public function testOpenAiCompatibleChats(): void
    {
        // Qwen: the default (international) endpoint and the model typed in.
        CloudAiService::save('qwen', ['api_key' => 'sk-qwen-123', 'model' => 'qwen-turbo']);
        $this->fake(['choices' => [['message' => ['content' => ' Merhaba ']]], 'usage' => ['total_tokens' => 7]]);
        $this->assertSame('Merhaba', CloudAiService::chat('qwen', 'hi'));
        $c = end($this->calls);
        $this->assertSame(AiProviderManifest::llmBase('qwen') . '/chat/completions', $c['url']);
        $this->assertSame('Bearer sk-qwen-123', $c['headers']['Authorization']);
        $this->assertSame('qwen-turbo', json_decode($c['body'], true)['model']);

        // Own address without a key (e.g. Ollama): no Authorization header.
        CloudAiService::save('openai_compat', ['base_url' => 'http://10.0.0.5:11434/v1/', 'model' => 'qwen2.5:7b']);
        $this->assertTrue(CloudAiService::configured('openai_compat'));
        CloudAiService::chat('openai_compat', 'hi');
        $c = end($this->calls);
        $this->assertSame('http://10.0.0.5:11434/v1/chat/completions', $c['url']);
        $this->assertArrayNotHasKey('Authorization', $c['headers']);
        $this->assertEqualsCanonicalizing(['provider' => 'openai_compat', 'api_key' => '', 'model' => 'qwen2.5:7b', 'base_url' => 'http://10.0.0.5:11434/v1'],
            CloudAiService::llmSettings('openai_compat'));
    }

    public function testDeclarativePluginProvidersChatDiscoverTestAndSurviveDisable(): void
    {
        // Community router/provider plugins are not built into core by default; they appear only when enabled.
        foreach (['trustedrouter', 'martllm', 'openrouter', 'nvidia', 'mistral', 'cohere'] as $pid) {
            $this->assertArrayNotHasKey($pid, AiProviderCatalog::providers());
        }

        $tr = PluginAiProviderRegistry::normalizeProvider([
            'id'     => 'trustedrouter',
            'title'  => 'TrustedRouter',
            'url'    => 'https://trustedrouter.com/console/api-keys?utm_source=aipbx',
            'free'   => false,
            'llm'    => [
                'endpoint'   => 'https://api.trustedrouter.com/v1/chat/completions',
                'model'      => 'google/gemini-3.5-flash-lite',
                'headers'    => ['X-Title' => 'AiPBX'],
                'model_list' => 'https://api.trustedrouter.com/v1/models?output_modalities=text&view=compact',
            ],
            'models' => ['llm' => ['google/gemini-3.5-flash-lite']],
            'test'   => [
                'url'           => 'https://api.trustedrouter.com/v1/key',
                'display_field' => 'data.limit_remaining',
            ],
        ]);
        $mart = PluginAiProviderRegistry::normalizeProvider([
            'id'     => 'martllm',
            'title'  => 'MartLLM',
            'url'    => 'https://martllm.com/signup?ref=agent:aipbx&next=/dashboard/keys',
            'free'   => false,
            'llm'    => [
                'endpoint'   => 'https://api.martllm.com/v1/chat/completions',
                'model'      => 'google/gemini-3.5-flash-lite',
                'headers'    => ['X-Title' => 'AiPBX'],
                'model_list' => 'https://api.martllm.com/v1/models',
            ],
            'models' => ['llm' => ['google/gemini-3.5-flash-lite']],
            'test'   => [
                'url'              => 'https://api.martllm.com/v1/balance',
                'display_field'    => 'available_usd',
                'display_prefix'   => '$',
                'display_decimals' => 2,
            ],
        ]);
        $mistral = PluginAiProviderRegistry::normalizeProvider([
            'id'     => 'mistral',
            'title'  => 'Mistral AI',
            'url'    => 'https://console.mistral.ai/api-keys',
            'free'   => true,
            'caps'   => ['llm', 'embed'],
            'llm'    => [
                'endpoint'  => 'https://api.mistral.ai/v1/chat/completions',
                'model'     => 'mistral-small-latest',
                'json_mode' => true,
            ],
            'models' => ['llm' => ['mistral-small-latest', 'mistral-medium-latest']],
        ]);
        $this->assertNotNull($tr);
        $this->assertNotNull($mart);
        $this->assertNotNull($mistral);
        PluginAiProviderRegistry::writeRegistry(['trustedrouter' => $tr, 'martllm' => $mart, 'mistral' => $mistral]);
        AiProviderManifest::resetCache();

        // TrustedRouter chat, headers, public model list, and key test.
        CloudAiService::save('trustedrouter', ['api_key' => 'sk-tr-test-123']);
        $this->fake(['choices' => [['message' => ['content' => 'ok']]]]);
        CloudAiService::chat('trustedrouter', 'hi');
        $c = end($this->calls);
        $this->assertSame('https://api.trustedrouter.com/v1/chat/completions', $c['url']);
        $this->assertSame('Bearer sk-tr-test-123', $c['headers']['Authorization']);
        $this->assertSame('AiPBX', $c['headers']['X-Title']);
        $this->assertSame('google/gemini-3.5-flash-lite', json_decode($c['body'], true)['model']);
        $this->assertSame(['X-Title' => 'AiPBX'], CloudAiService::gatewayConfig('trustedrouter')['headers']);
        $this->assertArrayNotHasKey('headers', CloudAiService::gatewayConfig('qwen', ['api_key' => 'sk-qwen-123']));

        $this->fake(['data' => [['id' => 'z-ai/glm-5.3'], ['id' => 'anthropic/claude-haiku-5.5'], ['name' => 'no id']]]);
        $r = CloudAiService::discoverModels('trustedrouter', [], true);
        $this->assertSame(['anthropic/claude-haiku-5.5', 'z-ai/glm-5.3'], $r['models']);
        $c = end($this->calls);
        $this->assertSame('https://api.trustedrouter.com/v1/models?output_modalities=text&view=compact', $c['url']);
        $this->assertArrayNotHasKey('Authorization', $c['headers'], 'the list is public');

        $this->fake(['data' => ['limit_remaining' => 42.5]]);
        $this->assertSame(t('ai_cloud.test_ok') . ' · 42.5', AiAccountTester::test('trustedrouter'));

        // Mistral declarative caps: ['llm', 'embed'] + embedding gateway URL derivation.
        CloudAiService::save('mistral', ['api_key' => 'mis-test-123']);
        $this->assertSame(['llm', 'embed'], CloudAiService::provider('mistral')['caps']);
        $this->assertSame('https://api.mistral.ai/v1/embeddings', AiProviderClient::gatewayConfig('mistral', [], 'embed')['url']);

        // MartLLM account, chat, public model list, and formatted USD balance test.
        $martId = CloudAiService::addAccount('martllm', 'Mart Primary', ['api_key' => 'mart_test_123456']);
        $this->assertSame('martllm', $martId);
        $this->fake(['choices' => [['message' => ['content' => 'ok']]]]);
        CloudAiService::chat('martllm', 'hi');
        $c = end($this->calls);
        $this->assertSame('https://api.martllm.com/v1/chat/completions', $c['url']);
        $this->assertSame('Bearer mart_test_123456', $c['headers']['Authorization']);
        $this->assertSame('AiPBX', $c['headers']['X-Title']);
        $this->assertSame('google/gemini-3.5-flash-lite', json_decode($c['body'], true)['model']);
        $this->assertSame(['X-Title' => 'AiPBX'], CloudAiService::gatewayConfig('martllm')['headers']);

        $this->fake(['object' => 'list', 'data' => [['id' => 'z-ai/glm-5.3'], ['id' => 'google/gemini-3.5-flash-lite']]]);
        $r = CloudAiService::discoverModels('martllm', [], true);
        $this->assertSame(['google/gemini-3.5-flash-lite', 'z-ai/glm-5.3'], $r['models']);
        $c = end($this->calls);
        $this->assertSame('https://api.martllm.com/v1/models', $c['url']);
        $this->assertArrayNotHasKey('Authorization', $c['headers'], 'the list is public');

        $this->fake(['available_usd' => 12.5]);
        $this->assertSame(t('ai_cloud.test_ok') . ' · $12.50', AiAccountTester::test('martllm'));

        // Disabling the plugin hides the provider without crashing /ai-cloud or erasing saved accounts.
        PluginAiProviderRegistry::writeRegistry([]);
        AiProviderManifest::resetCache();
        $this->assertArrayNotHasKey('martllm', CloudAiService::accounts());
        CloudAiService::renameAccount('openai', 'OpenAI Primary'); // triggers saveRegistry() while martllm is disabled
        PluginAiProviderRegistry::writeRegistry(['martllm' => $mart]);
        AiProviderManifest::resetCache();
        $this->assertSame('Mart Primary', CloudAiService::label('martllm'));
    }

    public function testOpenAiSpeechModelIsNotTheLanguageModel(): void
    {
        CloudAiService::save('openai', ['api_key' => 'sk-test-1234567890', 'model' => 'gpt-4o-mini-tts']);
        $this->assertSame(['provider' => 'openai', 'api_key' => 'sk-test-1234567890'], CloudAiService::llmSettings('openai'));
        $this->fake(['choices' => [['message' => ['content' => 'ok']]]]);
        CloudAiService::chat('openai', 'hi');
        $this->assertSame('gpt-4.1-mini', json_decode(end($this->calls)['body'], true)['model']);
    }

    public function testBaseUrlAndModelChecked(): void
    {
        $this->assertSame('https://api.deepseek.com/v1', CloudAiService::validBaseUrl('https://api.deepseek.com/v1/'));
        foreach (['ftp://x/v1', 'http://user:pw@x/v1', 'https://x/v1?a=1', 'javascript:alert(1)', ''] as $bad) {
            $this->assertNull(CloudAiService::validBaseUrl($bad), $bad);
        }
        $this->expectException(CloudAiException::class);
        CloudAiService::save('openai_compat', ['base_url' => 'https://x/v1', 'model' => 'bad model']);
    }

    public function testTypedValuesReachTheTestCallBeforeBeingSaved(): void
    {
        CloudAiService::save('openai_compat', ['base_url' => 'https://saved.example/v1', 'model' => 'saved-model']);
        $c = CloudAiService::gatewayConfig('openai_compat', [
            'base_url' => 'https://typed.example/v1/', 'model' => 'typed/model-1', 'api_key' => 'typed-key-123',
        ]);
        $this->assertSame('https://typed.example/v1/chat/completions', $c['url']);
        $this->assertSame('typed-key-123', $c['api_key']);
        $this->assertSame('typed/model-1', $c['model']);
        $saved = CloudAiService::gatewayConfig('openai_compat');
        $this->assertSame('https://saved.example/v1/chat/completions', $saved['url']);
        $this->assertSame('', $saved['api_key']);
        $this->expectException(CloudAiException::class);
        CloudAiService::gatewayConfig('openai_compat', ['base_url' => 'javascript:alert(1)']);
    }

    public function testMonthlyQuotaLimitsWarningExceededAndFallback(): void
    {
        CloudAiService::save('deepgram', [
            'api_key' => 'dg-key',
            'limit_stt_min' => '1',
        ]);
        CloudAiService::save('openai', [
            'api_key' => 'sk-test-123',
            'limit_tts_chars' => '100',
            'limit_llm_tokens' => '50',
        ]);
        $this->assertSame(['stt_min' => 1, 'tts_chars' => 0, 'llm_tokens' => 0], CloudAiService::limits('deepgram'));
        $this->assertSame(['stt_min' => 0, 'tts_chars' => 100, 'llm_tokens' => 50], CloudAiService::limits('openai'));

        $warn = CloudAiService::usageStatus('openai', ['tts_chars' => 85, 'llm_tokens' => 10]);
        $this->assertSame(85, $warn['pct']);
        $this->assertTrue($warn['warn']);
        $this->assertFalse($warn['exceeded']);

        // Count 60 seconds of STT on deepgram (1 minute limit reached) and 50 LLM tokens on openai.
        CloudAiService::count('deepgram', 'stt_seconds', 60.0);
        CloudAiService::count('openai', 'llm_tokens', 50);

        $this->assertTrue(CloudAiService::overLimit('deepgram', 'stt'));
        $this->assertTrue(CloudAiService::overLimit('openai', 'llm'));
        $this->assertFalse(CloudAiService::overLimit('openai', 'tts'));

        try {
            CloudAiService::stt('deepgram', self::wav(1), 'tr');
            $this->fail('STT over limit must be refused');
        } catch (CloudAiException $e) {
            $this->assertSame(t('ai_cloud.err_quota_exceeded'), $e->getMessage());
        }

        try {
            CloudAiService::chat('openai', 'hi');
            $this->fail('LLM over limit must be refused');
        } catch (CloudAiException $e) {
            $this->assertSame(t('ai_cloud.err_quota_exceeded'), $e->getMessage());
        }

        // Clearing provider removes its limits too.
        CloudAiService::save('deepgram', ['clear' => '1']);
        $this->assertSame(['stt_min' => 0, 'tts_chars' => 0, 'llm_tokens' => 0], CloudAiService::limits('deepgram'));
    }

    public function testPrivateEndpointsAreRefusedOnPublicOwnAddressProvidersOnly(): void
    {
        CloudAiService::save('ollama', ['base_url' => 'http://127.0.0.1:11434/v1']);
        $this->assertSame('http://127.0.0.1:11434/v1', CloudAiService::config('ollama')['base_url']);

        $this->expectException(CloudAiException::class);
        CloudAiService::save('qwen', ['api_key' => 'sk-qwen-123', 'base_url' => 'http://127.0.0.1:8080/v1']);
    }
}
