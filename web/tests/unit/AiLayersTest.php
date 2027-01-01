<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/ai/CloudAiService.php';

/**
 * Full Axiomatic Design layer & cycle guard for ALL 30 PHP AI and TTS service modules
 * (`src/services/ai/*.php`, `src/services/*Ai*.php`, `src/services/tts/*.php`).
 *
 * Every module may only reference (via ::, new, extends, implements, instanceof, or require_once)
 * modules at a strictly lower layer — strictly lower-triangular (decoupled/uncoupled), zero cycles,
 * and zero upward coupling into `src/sync/`.
 */
final class AiLayersTest extends TestCase
{
    private const LAYERS = [
        // L0: Pure leaf manifests, exceptions, language tables, appointment DB leaf, REST TTS clients
        'AiProviderManifest' => 0,
        'CloudAiException' => 0,
        'AiLanguages' => 0,
        'AppointmentService' => 0,
        'TtsProviders' => 0,
        // L1: SSRF guard, usage meter, provider catalog, local AI HTTP client, config-driven DB lookup
        'AiEndpointGuard' => 1,
        'AiUsageMeter' => 1,
        'AiProviderCatalog' => 1,
        'LocalAiService' => 1,
        'AiAppDbLookup' => 1,
        // L2: Account store, pure instruction/HTTP-tool parser, local & OpenAI-compatible TTS providers
        'AiAccountStore' => 2,
        'AgentInstructions' => 2,
        'LocalTts' => 2,
        'OpenAiCompatTts' => 2,
        'QwenTts' => 2,
        // L3: Cloud provider HTTP client
        'AiProviderClient' => 3,
        // L4: Cloud AI facade
        'CloudAiService' => 4,
        // L5: Execution gateway, async job queue, feature model bindings
        'AiGateway' => 5,
        'AiJobService' => 5,
        'AiBindingService' => 5,
        // L6: Knowledge RAG, persistent memory, TTS Studio service
        'AiKnowledgeService' => 6,
        'AiMemoryService' => 6,
        'AiTtsService' => 6,
        // L7: Voice apps, connection tester, CDR AI, Voicemail AI
        'AiAppService' => 7,
        'AiAccountTester' => 7,
        'CdrAiService' => 7,
        'VoicemailAiService' => 7,
        // L8: Reminders, finished-call request ingestion & wake-up scheduler
        'ReminderService' => 8,
        'AiRequestIngestService' => 8,
        // L9: PBX tool catalog & executor
        'PbxToolRegistry' => 9,
        // L10: Built-in AI agent orchestrator
        'BuiltinAiAgentService' => 10,
        // L11: Unix broker resolver & app dispatcher
        'AiAppResolver' => 11,
    ];

    /** Maps extra classes declared inside multi-class files back to their owning module key. */
    private const CLASS_ALIASES = [
        'TtsException' => 'TtsProviders',
        'TtsHttp' => 'TtsProviders',
        'AwsSigV4' => 'TtsProviders',
        'TtsProvider' => 'TtsProviders',
        'GoogleTts' => 'TtsProviders',
        'PollyTts' => 'TtsProviders',
        'AzureTts' => 'TtsProviders',
        'ElevenLabsTts' => 'TtsProviders',
        'OpenAiTts' => 'TtsProviders',
        'LocalAiException' => 'LocalAiService',
        'AiGatewayException' => 'AiGateway',
    ];

    /** @return array<string, string> module key => absolute PHP path */
    private static function allModuleFiles(): array
    {
        $servicesDir = dirname(__DIR__, 2) . '/src/services';
        $paths = array_merge(
            glob($servicesDir . '/ai/*.php') ?: [],
            glob($servicesDir . '/tts/*.php') ?: [],
            glob($servicesDir . '/*Ai*.php') ?: []
        );
        $files = [];
        foreach ($paths as $path) {
            $files[basename($path, '.php')] = $path;
        }
        ksort($files);
        return $files;
    }

    /**
     * Collects all referenced AI/TTS module keys via static calls (`::`), instantiations (`new`),
     * inheritance (`extends`, `implements`), `instanceof`, and `require_once` file paths.
     *
     * @param array<string, string> $knownModules
     * @return list<string>
     */
    private static function referencedModules(string $file, string $selfKey, array $knownModules): array
    {
        $src = (string) file_get_contents($file);
        $out = [];
        $tokens = array_values(array_filter(
            token_get_all($src),
            static fn ($t) => !is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)
        ));
        $resolve = static function (string $name) use ($knownModules): ?string {
            if (isset($knownModules[$name])) {
                return $name;
            }
            return self::CLASS_ALIASES[$name] ?? null;
        };
        foreach ($tokens as $i => $t) {
            if (!is_array($t) || $t[0] !== T_STRING) {
                continue;
            }
            $prevType = is_array($tokens[$i - 1] ?? null) ? $tokens[$i - 1][0] : null;
            $nextType = is_array($tokens[$i + 1] ?? null) ? $tokens[$i + 1][0] : null;
            if ($nextType === T_DOUBLE_COLON
                || in_array($prevType, [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF], true)) {
                $mod = $resolve($t[1]);
                if ($mod !== null && $mod !== $selfKey) {
                    $out[$mod] = true;
                }
            }
        }
        // Also inspect require/require_once paths so hidden/dead upward requires are caught too.
        if (preg_match_all('/\brequire(?:_once)?\b[^;]*?[\'"]([^\'"]+\.php)[\'"]/', $src, $m)) {
            foreach ($m[1] as $reqPath) {
                $base = basename($reqPath, '.php');
                if (isset($knownModules[$base]) && $base !== $selfKey) {
                    $out[$base] = true;
                }
            }
        }
        $mods = array_keys($out);
        sort($mods);
        return $mods;
    }

    public function testEveryAiAndTtsModuleIsRegisteredAndLowerTriangular(): void
    {
        $files = self::allModuleFiles();
        $this->assertGreaterThanOrEqual(30, count($files));
        foreach ($files as $mod => $path) {
            $this->assertArrayHasKey($mod, self::LAYERS, "New AI/TTS module {$mod}.php must declare its architectural layer in AiLayersTest.php");
        }
        foreach (array_keys(self::LAYERS) as $mod) {
            $this->assertArrayHasKey($mod, $files, "Layer entry {$mod} no longer corresponds to a file");
        }

        $graph = [];
        foreach ($files as $mod => $path) {
            $deps = self::referencedModules($path, $mod, $files);
            $graph[$mod] = $deps;
            $modLayer = self::LAYERS[$mod];
            foreach ($deps as $dep) {
                $this->assertLessThan(
                    $modLayer,
                    self::LAYERS[$dep],
                    "{$mod} (layer {$modLayer}) depends on {$dep} (layer " . self::LAYERS[$dep] . ') — violates lower-triangular layering'
                );
            }
            // No AI service may directly require higher-level Asterisk sync modules.
            $src = (string) file_get_contents($path);
            $this->assertDoesNotMatchRegularExpression(
                '/\brequire(?:_once)?\b[^;]*\/sync\/Sync[A-Za-z0-9_]+\.php/',
                $src,
                "{$mod}.php must not directly require src/sync/* (use PortalHooks or pending_sync)"
            );
        }

        // Explicit DFS cycle check across the complete module graph.
        $state = [];
        $visit = static function (string $node, array $trail) use (&$visit, &$state, $graph): void {
            $st = $state[$node] ?? 0;
            if ($st === 2) {
                return;
            }
            if ($st === 1) {
                $idx = array_search($node, $trail, true);
                $cycle = array_merge(array_slice($trail, $idx === false ? 0 : $idx), [$node]);
                self::fail('Circular dependency in PHP AI services: ' . implode(' -> ', $cycle));
            }
            $state[$node] = 1;
            $trail[] = $node;
            foreach ($graph[$node] ?? [] as $dep) {
                $visit($dep, $trail);
            }
            $state[$node] = 2;
        };
        foreach (array_keys($graph) as $mod) {
            $visit($mod, []);
        }
    }

    public function testThePortalAndTheAiServiceReadTheSameProviderList(): void
    {
        $this->assertSame(realpath(dirname(__DIR__, 3) . '/ai/aipbx_ai/providers.json'), realpath(AiProviderManifest::path()));
        $this->assertSame('meta/llama-3.1-8b-instruct', AiProviderManifest::llmModel('nvidia_local'));
        $this->assertTrue(AiProviderManifest::privateOk('ollama'));
        $this->assertFalse(AiProviderManifest::privateOk('qwen'));
        $this->assertTrue(AiProviderManifest::ownAddress('qwen'));
        $this->assertSame('', AiProviderManifest::llmBase('google_ai'));
    }

    public function testTheFacadeKeepsTheAccountApi(): void
    {
        foreach (['accounts', 'config', 'configured', 'chat', 'stt', 'discoverModels', 'gatewayConfig', 'overLimit', 'count', 'language'] as $name) {
            $this->assertTrue(method_exists(CloudAiService::class, $name), $name);
        }
        $this->assertFalse(method_exists(CloudAiService::class, 'test'), 'the connection test is AiAccountTester, above the gateway');
    }
}
