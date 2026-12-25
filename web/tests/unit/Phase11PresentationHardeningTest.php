<?php

declare(strict_types=1);

use App\Services\Push\WebPushProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/services/push/WebPushProvider.php';
require_once __DIR__ . '/../../src/services/ai/AiBindingService.php';

/**
 * Phase 11 regression checks: presentation decoupling, Web Push / SW origin
 * hardening, safe inline JSON embedding, API security, and per-request caching.
 */
final class Phase11PresentationHardeningTest extends TestCase
{
    private const WEB_ROOT = __DIR__ . '/../..';

    public function testServiceWorkerEnforcesSameOriginAndDropsEmptyFetchHandler(): void
    {
        $sw = (string) file_get_contents(self::WEB_ROOT . '/sw.js');
        $this->assertNotSame('', $sw);
        $this->assertStringNotContainsString("addEventListener('fetch'", $sw, 'sw.js must not register an empty fetch listener');
        $this->assertStringNotContainsString('addEventListener("fetch"', $sw, 'sw.js must not register an empty fetch listener');
        $this->assertStringContainsString('self.location.origin', $sw, 'sw.js must verify notification click URLs against self.location.origin');
        $this->assertMatchesRegularExpression('/https?:|protocol/', $sw, 'sw.js must guard URL protocol');
    }

    public function testWebPushNormalizePayloadBlocksUnsafeAndCrossOriginUrls(): void
    {
        $provider = new WebPushProvider('pub', 'priv', 'mailto:test@example.com');
        $ref = new ReflectionMethod(WebPushProvider::class, 'normalizePayload');

        $safe = $ref->invoke($provider, ['type' => 'chat_message', 'url' => '/chat?room=42']);
        $this->assertSame('/chat?room=42', $safe['url']);

        foreach ([
            'https://evil.example/phish',
            '//evil.example/phish',
            'javascript:alert(1)',
            "/chat\r\nX-Header: 1",
            '/\\evil.example',
        ] as $badUrl) {
            $res = $ref->invoke($provider, ['type' => 'chat_message', 'url' => $badUrl]);
            $this->assertSame('/chat', $res['url'], "Unsafe push URL must fall back to default: {$badUrl}");
        }
    }

    public function testHeaderAndMyPhoneViewContainZeroDirectDatabaseCalls(): void
    {
        $header = (string) file_get_contents(self::WEB_ROOT . '/templates/layouts/app_header.php');
        $myPhone = (string) file_get_contents(self::WEB_ROOT . '/templates/views/my_phone/index.php');

        $this->assertDoesNotMatchRegularExpression('/\bgetDB\s*\(/', $header, 'app_header.php must not call getDB() directly');
        $this->assertStringNotContainsString('asterisk_sync.php', $header, 'app_header.php must use leaf pending_sync.php instead of asterisk_sync.php');
        $this->assertStringNotContainsString('FROM sys_users', $header, 'app_header.php must not dump sys_users into every HTML page');
        $this->assertStringContainsString('window.SYSTEM_EXTENSIONS = []', $header);

        $this->assertDoesNotMatchRegularExpression('/\bgetDB\s*\(/', $myPhone, 'my_phone/index.php must not call getDB() directly');
    }

    public function testBuiltinAiAgentViewDoesNotRunServiceQueriesInTemplate(): void
    {
        $view = (string) file_get_contents(self::WEB_ROOT . '/templates/views/builtin_ai_agent/index.php');
        $this->assertDoesNotMatchRegularExpression(
            '/\b(?:CloudAiService::(?:accounts|configured|withCap|provider|config)|BuiltinAiAgentService::(?:all|find|stats|agentStats|isReady|instructionSources|recentCalls|realtimeAccounts|targets|brokenTransfers)|AiBindingService::(?:models|options|resolve|isConfigured))\s*\(/',
            $view,
            'builtin_ai_agent/index.php must render controller-prepared data without DB service calls'
        );
    }

    public function testViewsUseSafeJsonHelpersInsteadOfRawJsonEncodeInScripts(): void
    {
        foreach ([
            '/templates/views/time_conditions/index.php',
            '/templates/views/privacy/index.php',
            '/templates/views/brand_settings/index.php',
            '/templates/layouts/app_header.php',
        ] as $rel) {
            $src = (string) file_get_contents(self::WEB_ROOT . $rel);
            $this->assertDoesNotMatchRegularExpression('/json_encode\s*\(/', $src, "{$rel} should use jsValue()/jsArg() instead of raw json_encode()");
        }
    }

    public function testLayoutThemeImportUsesSetSystemSettingAndCacheReset(): void
    {
        $src = (string) file_get_contents(self::WEB_ROOT . '/src/services/ui/LayoutThemeService.php');
        $start = strpos($src, 'function importThemeJson');
        $this->assertNotFalse($start);
        $chunk = substr($src, $start, 2500);
        $this->assertStringContainsString('setSystemSetting(', $chunk);
        $this->assertStringContainsString('self::resetCache()', $chunk);
        $this->assertDoesNotMatchRegularExpression('/INSERT\s+INTO\s+system_settings/i', $chunk);
    }

    public function testExtensionsLookupApiIsStatelessPermissionScopedAndExcludesSecrets(): void
    {
        $api = (string) file_get_contents(self::WEB_ROOT . '/api/extensions_lookup.php');
        $this->assertStringContainsString("define('AIPBX_API_PASSIVE_SESSION', true)", $api);
        $this->assertStringContainsString('hasModulePermission(', $api);
        $this->assertStringContainsString('session_abort()', $api);
        $this->assertStringNotContainsString('password', strtolower($api));
        $this->assertStringNotContainsString('secret', strtolower($api));
    }

    public function testBackupDownloadRequiresPostAndCsrf(): void
    {
        $api = (string) file_get_contents(self::WEB_ROOT . '/api/backup.php');
        $pos = strpos($api, "\$action === 'download'");
        $this->assertNotFalse($pos);
        $chunk = substr($api, $pos, 800);
        $this->assertStringContainsString("!== 'POST'", $chunk, 'backup download must require POST');
        $this->assertStringContainsString('verifyCSRFToken($_POST[', $chunk, 'backup download must validate CSRF via POST/header, not query string');
        $this->assertStringNotContainsString('$_GET[\'csrf_token\']', $chunk);
    }

    public function testAiBindingServiceExposesModelsCacheAndReset(): void
    {
        $this->assertTrue(method_exists(AiBindingService::class, 'resetCache'));
        $cacheProp = new ReflectionProperty(AiBindingService::class, 'modelsCache');
        $keyProp = new ReflectionProperty(AiBindingService::class, 'modelsCacheKey');
        $this->assertTrue($cacheProp->isStatic());

        AiBindingService::resetCache();
        $first = AiBindingService::models();
        $this->assertIsArray($first);
        $this->assertNotNull($cacheProp->getValue());
        $this->assertNotSame('', $keyProp->getValue());

        // Second call hits cache with identical key; resetCache clears both.
        $this->assertSame($first, AiBindingService::models());
        AiBindingService::resetCache();
        $this->assertNull($cacheProp->getValue());
        $this->assertSame('', $keyProp->getValue());
    }
}
