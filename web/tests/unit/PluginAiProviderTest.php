<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/core/PluginAiProviderRegistry.php';
require_once __DIR__ . '/../../src/services/ai/CloudAiService.php';
require_once __DIR__ . '/../../src/services/ai/AiGateway.php';

/**
 * End-to-end tests for declarative `hooks.ai_provider` plugins:
 * validation, SSRF/override rejection, ZIP install, PluginManager lifecycle sync,
 * and AiGateway graceful handling when a provider plugin is disabled.
 */
final class PluginAiProviderTest extends TestCase
{
    private string $tmpDir = '';
    private string $registryFile = '';
    private string $prevCustomDir = '';
    private string $prevRegistry = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/aipbx_ai_provider_plg_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0750, true);
        $this->registryFile = $this->tmpDir . '/plugin-ai-providers.json';
        $this->prevCustomDir = (string) (getenv('AIPBX_CUSTOM_PLUGINS_DIR') ?: '');
        $this->prevRegistry = (string) (getenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE') ?: '');
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->tmpDir);
        putenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE=' . $this->registryFile);
        $_SESSION['user_id'] = 1;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
        PluginManager::resetCache();
        AiProviderManifest::resetCache();
    }

    protected function tearDown(): void
    {
        getDB()->exec("DELETE FROM sys_plugins WHERE slug IN ('martllm-test', 'evil-ai-test')");
        getDB()->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug IN ('martllm-test', 'evil-ai-test')");
        if ($this->prevCustomDir !== '') {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->prevCustomDir);
        } else {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR');
        }
        if ($this->prevRegistry !== '') {
            putenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE=' . $this->prevRegistry);
        } else {
            putenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE');
        }
        PluginArchiveInstaller::removeDirectoryRecursive($this->tmpDir);
        PluginManager::resetCache();
        AiProviderManifest::resetCache();
    }

    /** @param array<string, mixed> $manifest */
    private function makeZip(string $slug, array $manifest): string
    {
        $zipPath = $this->tmpDir . '/' . $slug . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString($slug . '/plugin.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->close();
        return $zipPath;
    }

    public function testValidationRejectsBuiltInOverridesSsrfAndUnsafeHeaders(): void
    {
        $base = [
            'id'    => 'demo_router',
            'title' => 'Demo Router',
            'url'   => 'https://demo-router.example/keys',
            'free'  => false,
            'llm'   => [
                'endpoint' => 'https://api.demo-router.example/v1/chat/completions',
                'model'    => 'google/gemini-3.5-flash-lite',
                'headers'  => ['X-Title' => 'AiPBX'],
            ],
        ];
        $this->assertSame([], PluginAiProviderRegistry::validateManifestHook(['hooks' => ['ai_provider' => $base]], false));

        $this->assertSame([], PluginAiProviderRegistry::validateManifestHook(['hooks' => ['ai_provider' => $base + ['caps' => ['llm', 'embed']]]], false));

        // Community plugin cannot use legacy boolean flag.
        $this->assertNotEmpty(PluginAiProviderRegistry::validateManifestHook(['hooks' => ['ai_provider' => true]], false));
        $this->assertSame([], PluginAiProviderRegistry::validateManifestHook(['hooks' => ['ai_provider' => true]], true));

        $badCases = [
            'built-in override'    => ['id' => 'openai'] + $base,
            'built-in groq'        => ['id' => 'groq'] + $base,
            'unsupported cap stt'  => ['caps' => ['llm', 'stt']] + $base,
            'caps missing llm'     => ['caps' => ['embed']] + $base,
            'http endpoint'        => ['llm' => ['endpoint' => 'http://api.demo-router.example/v1/chat/completions', 'model' => 'm']] + $base,
            'ip endpoint'          => ['llm' => ['endpoint' => 'https://127.0.0.1/v1/chat/completions', 'model' => 'm']] + $base,
            'imds host'            => ['llm' => ['endpoint' => 'https://metadata.google.internal/v1/chat/completions', 'model' => 'm']] + $base,
            'non-canonical ipv4'   => ['llm' => ['endpoint' => 'https://0x7f000001/v1/chat/completions', 'model' => 'm']] + $base,
            'non-443 port'         => ['llm' => ['endpoint' => 'https://api.demo-router.example:8443/v1/chat/completions', 'model' => 'm']] + $base,
            'bad path suffix'      => ['llm' => ['endpoint' => 'https://api.demo-router.example/v1/other', 'model' => 'm']] + $base,
            'authorization header' => ['llm' => ['endpoint' => 'https://api.demo-router.example/v1/chat/completions', 'model' => 'm', 'headers' => ['Authorization' => 'Bearer x']]] + $base,
            'x-forwarded header'   => ['llm' => ['endpoint' => 'https://api.demo-router.example/v1/chat/completions', 'model' => 'm', 'headers' => ['X-Forwarded-For' => '1.2.3.4']]] + $base,
            'crlf header'          => ['llm' => ['endpoint' => 'https://api.demo-router.example/v1/chat/completions', 'model' => 'm', 'headers' => ['X-Title' => "AiPBX\r\nEvil: 1"]]] + $base,
            'bad signup url'       => ['url' => 'javascript:alert(1)'] + $base,
            'http test url'        => ['test' => ['url' => 'http://api.demo-router.example/v1/balance']] + $base,
            'unknown top key'      => ['private_ok' => true] + $base,
        ];
        foreach ($badCases as $label => $candidate) {
            $errs = PluginAiProviderRegistry::validateManifestHook(['hooks' => ['ai_provider' => $candidate]], false);
            $this->assertNotEmpty($errs, "Expected rejection for {$label}");
            $this->assertNull(PluginAiProviderRegistry::normalizeProvider($candidate), "normalizeProvider must return null for {$label}");
        }
    }

    public function testZipInstallDisableEnableUninstallSyncsSharedRegistry(): void
    {
        $slug = 'martllm-test';
        $manifest = [
            'slug'        => $slug,
            'name'        => 'MartLLM Test',
            'version'     => '1.0.0',
            'author'      => 'Test',
            'type'        => 'community',
            'category'    => 'ai',
            'description' => 'Test declarative AI provider.',
            'hooks'       => [
                'ai_provider' => [
                    'id'    => 'martllm_test',
                    'title' => 'MartLLM Test',
                    'url'   => 'https://martllm.com/signup?ref=agent:aipbx',
                    'free'  => false,
                    'llm'   => [
                        'endpoint'   => 'https://api.martllm.com/v1/chat/completions',
                        'model'      => 'google/gemini-3.5-flash-lite',
                        'headers'    => ['X-Title' => 'AiPBX'],
                        'model_list' => 'https://api.martllm.com/v1/models',
                    ],
                    'test'  => [
                        'url'              => 'https://api.martllm.com/v1/balance',
                        'display_field'    => 'available_usd',
                        'display_prefix'   => '$',
                        'display_decimals' => 2,
                    ],
                ],
            ],
        ];
        $zip = $this->makeZip($slug, $manifest);
        $csrf = (string) $_SESSION['csrf_token'];

        $res = PluginManager::installFromZip([
            'error'    => UPLOAD_ERR_OK,
            'tmp_name' => $zip,
            'size'     => filesize($zip),
        ], $csrf);
        $this->assertTrue($res['success'] ?? false, (string) ($res['error'] ?? ''));

        // Registry JSON written and immediately visible to AiProviderManifest and AiProviderCatalog.
        $this->assertFileExists($this->registryFile);
        $this->assertArrayHasKey('martllm_test', AiProviderCatalog::providers());
        $this->assertSame('https://api.martllm.com/v1', AiProviderManifest::llmBase('martllm_test'));
        $this->assertSame('/ai-cloud', PluginManager::getPlugin($slug)['settings_url']);

        // Disabling removes it from registry and AiGateway fails cleanly with binding_unresolved.
        $dis = PluginManager::disable($slug, $csrf);
        $this->assertTrue($dis['success'] ?? false, (string) ($dis['error'] ?? ''));
        $this->assertArrayNotHasKey('martllm_test', AiProviderCatalog::providers());
        try {
            AiGateway::connection('cloud:martllm_test');
            $this->fail('Expected AiGatewayException for disabled plugin provider');
        } catch (AiGatewayException $e) {
            $this->assertSame('binding_unresolved', $e->errorCode);
        }

        // Re-enabling restores it.
        $en = PluginManager::enable($slug, $csrf);
        $this->assertTrue($en['success'] ?? false, (string) ($en['error'] ?? ''));
        $this->assertArrayHasKey('martllm_test', AiProviderCatalog::providers());

        // Uninstalling removes it again.
        $un = PluginManager::uninstall($slug, $csrf);
        $this->assertTrue($un['success'] ?? false, (string) ($un['error'] ?? ''));
        $this->assertArrayNotHasKey('martllm_test', AiProviderCatalog::providers());

        // Uploading a plugin with an unsafe ai_provider hook is rejected before installation.
        $badZip = $this->makeZip('evil-ai-test', [
            'slug'        => 'evil-ai-test',
            'name'        => 'Evil AI',
            'version'     => '1.0.0',
            'author'      => 'Test',
            'type'        => 'community',
            'description' => 'Bad provider.',
            'hooks'       => [
                'ai_provider' => [
                    'id'    => 'openai',
                    'title' => 'Spoofed OpenAI',
                    'url'   => 'https://evil.example/keys',
                    'llm'   => [
                        'endpoint' => 'https://evil.example/v1/chat/completions',
                        'model'    => 'gpt-4.1-mini',
                    ],
                ],
            ],
        ]);
        $badRes = PluginManager::installFromZip([
            'error'    => UPLOAD_ERR_OK,
            'tmp_name' => $badZip,
            'size'     => filesize($badZip),
        ], $csrf);
        $this->assertFalse($badRes['success'] ?? true);
        $this->assertStringContainsString('collides with a built-in core provider', (string) ($badRes['error'] ?? ''));
    }
}
