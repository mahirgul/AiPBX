<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/services/SsoAvatarSyncService.php';
require_once dirname(__DIR__, 2) . '/src/services/OidcAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/SamlAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/ui/LayoutThemeService.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginManager.php';

/**
 * Tests SSRF-guarded profile photo synchronization for OIDC SSO and SAML 2.0 SSO.
 */
final class SsoAvatarSyncTest extends TestCase
{
    private const TEST_USER_ID = 987654;

    private string $tmpAvatarDir = '';
    /** @var array<string, string|null> */
    private array $origOidcSettings = [];
    /** @var array<string, string|null> */
    private array $origSamlSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpAvatarDir = sys_get_temp_dir() . '/aipbx-sso-avatar-' . bin2hex(random_bytes(5));
        mkdir($this->tmpAvatarDir, 0755, true);
        LayoutThemeService::$avatarDirOverride = $this->tmpAvatarDir;
        SsoAvatarSyncService::$httpFetcherForTests = null;

        foreach (['avatar_claim_name', 'avatar_sync_mode', 'discovery_url'] as $k) {
            $this->origOidcSettings[$k] = $this->rawPluginSetting('oidc-auth', $k);
        }
        foreach (['avatar_attribute', 'avatar_sync_mode', 'idp_sso_url'] as $k) {
            $this->origSamlSettings[$k] = $this->rawPluginSetting('saml-auth', $k);
        }
    }

    protected function tearDown(): void
    {
        SsoAvatarSyncService::$httpFetcherForTests = null;
        LayoutThemeService::$avatarDirOverride = null;

        foreach ($this->origOidcSettings as $k => $v) {
            $this->restorePluginSetting('oidc-auth', $k, $v);
        }
        foreach ($this->origSamlSettings as $k => $v) {
            $this->restorePluginSetting('saml-auth', $k, $v);
        }

        if ($this->tmpAvatarDir !== '' && is_dir($this->tmpAvatarDir)) {
            foreach (glob($this->tmpAvatarDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpAvatarDir);
        }
        parent::tearDown();
    }

    private function rawPluginSetting(string $slug, string $key): ?string
    {
        $row = DBHelper::fetchOne(
            'SELECT setting_value FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?',
            [$slug, $key]
        );
        return $row ? (string) ($row['setting_value'] ?? '') : null;
    }

    private function restorePluginSetting(string $slug, string $key, ?string $val): void
    {
        if ($val === null) {
            getDB()->prepare('DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?')
                ->execute([$slug, $key]);
        } else {
            PluginManager::setSetting($slug, $key, $val);
        }
    }

    /** Generates a real valid PNG image in memory (distinct color per seed). */
    private function makePngBytes(int $r, int $g, int $b): string
    {
        $img = imagecreatetruecolor(16, 16);
        $col = imagecolorallocate($img, $r, $g, $b);
        imagefilledrectangle($img, 0, 0, 15, 15, (int) $col);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        unset($img);
        return $bytes;
    }

    public function testSsrfGuardsRejectLoopbackImdsPrivateLanAndBadSchemes(): void
    {
        $blocked = [
            'http://127.0.0.1/avatar.png',
            'https://127.0.0.2:8443/avatar.png',
            'http://[::1]/avatar.png',
            'http://[::ffff:127.0.0.1]/avatar.png',
            'http://localhost/avatar.png',
            'https://sub.localhost/avatar.png',
            'http://169.254.169.254/latest/meta-data/',
            'http://metadata.google.internal/computeMetadata/v1/',
            'http://100.100.100.200/latest/meta-data/',
            'http://10.0.0.5/avatar.png',
            'https://172.16.10.20/avatar.png',
            'https://192.168.1.50/avatar.png',
            'http://[::ffff:192.168.1.50]/avatar.png',
            'http://[fd00::1]/avatar.png',
            'http://100.64.0.1/avatar.png',
            'file:///etc/passwd',
            'ftp://example.com/avatar.png',
            'https://user:pass@93.184.216.34/avatar.png',
            "https://93.184.216.34/a\r\nX-Injected: 1",
        ];

        foreach ($blocked as $url) {
            $this->assertNull(
                SsoAvatarSyncService::validateAvatarUrl($url, false, null),
                "URL must be blocked by SSRF guard: {$url}"
            );
        }

        // Public IP is allowed
        $this->assertSame([], SsoAvatarSyncService::validateAvatarUrl('https://93.184.216.34/avatar.png', false, null));
    }

    public function testTrustedIdpOriginAllowsOwnPrivateLanOnlyAndNeverLoopback(): void
    {
        $idpOrigin = 'https://192.168.50.10:8443/realms/corp/.well-known/openid-configuration';

        // Same private host:port as configured IdP -> allowed
        $this->assertSame(
            [],
            SsoAvatarSyncService::validateAvatarUrl('https://192.168.50.10:8443/media/avatars/u1.png', false, $idpOrigin)
        );

        // Different port or different private host -> still blocked
        $this->assertNull(
            SsoAvatarSyncService::validateAvatarUrl('https://192.168.50.10:9000/admin', false, $idpOrigin)
        );
        $this->assertNull(
            SsoAvatarSyncService::validateAvatarUrl('https://192.168.50.11:8443/avatar.png', false, $idpOrigin)
        );

        // Loopback & IMDS are NEVER allowed even if passed as trustedOrigin
        $this->assertNull(
            SsoAvatarSyncService::validateAvatarUrl('http://127.0.0.1:8080/avatar.png', false, 'http://127.0.0.1:8080/idp')
        );
        $this->assertNull(
            SsoAvatarSyncService::validateAvatarUrl('http://169.254.169.254/latest', false, 'http://169.254.169.254/idp')
        );
    }

    public function testOidcDefaultPictureClaimAndMissingOnlyPreservesManualPhoto(): void
    {
        // Clear any explicit DB row so schema default ("picture" / "missing_only") applies
        getDB()->exec("DELETE FROM sys_plugin_settings WHERE plugin_slug = 'oidc-auth' AND setting_key IN ('avatar_claim_name', 'avatar_sync_mode')");

        $fetches = 0;
        $pngRed = $this->makePngBytes(220, 20, 20);
        $pngBlue = $this->makePngBytes(20, 20, 220);

        SsoAvatarSyncService::$httpFetcherForTests = static function (string $url) use (&$fetches, $pngRed, $pngBlue): string {
            $fetches++;
            return str_contains($url, 'blue') ? $pngBlue : $pngRed;
        };

        // 1. User has no photo yet -> picture claim is imported
        $ok = OidcAuthService::syncAvatarFromClaims(self::TEST_USER_ID, [
            'sub' => 'u1',
            'picture' => 'https://cdn.example.test/red.png',
        ]);
        $this->assertTrue($ok);
        $this->assertSame(1, $fetches);
        $avatarFile = LayoutThemeService::userAvatarFile(self::TEST_USER_ID);
        $this->assertFileExists($avatarFile);
        $firstBytes = (string) file_get_contents($avatarFile);

        // 2. Second sign-in under missing_only -> skips download and preserves existing photo
        $ok2 = OidcAuthService::syncAvatarFromClaims(self::TEST_USER_ID, [
            'sub' => 'u1',
            'picture' => 'https://cdn.example.test/blue.png',
        ]);
        $this->assertFalse($ok2);
        $this->assertSame(1, $fetches, 'missing_only must not even hit the network when a photo already exists');
        $this->assertSame($firstBytes, (string) file_get_contents($avatarFile));

        // 3. Switching to "always" refreshes the photo on next sign-in
        PluginManager::setSetting('oidc-auth', 'avatar_sync_mode', SsoAvatarSyncService::MODE_ALWAYS);
        $ok3 = OidcAuthService::syncAvatarFromClaims(self::TEST_USER_ID, [
            'sub' => 'u1',
            'picture' => 'https://cdn.example.test/blue.png',
        ]);
        $this->assertTrue($ok3);
        $this->assertSame(2, $fetches);
        $this->assertNotSame($firstBytes, (string) file_get_contents($avatarFile));
    }

    public function testOidcEmptyClaimNameDisablesSyncAndNestedClaimWorks(): void
    {
        $fetches = 0;
        $png = $this->makePngBytes(40, 180, 90);
        SsoAvatarSyncService::$httpFetcherForTests = static function () use (&$fetches, $png): string {
            $fetches++;
            return $png;
        };

        // Saving empty string explicitly disables the feature (must not fall back to default "picture")
        PluginManager::setSetting('oidc-auth', 'avatar_claim_name', '');
        $disabled = OidcAuthService::syncAvatarFromClaims(self::TEST_USER_ID, [
            'picture' => 'https://cdn.example.test/a.png',
        ]);
        $this->assertFalse($disabled);
        $this->assertSame(0, $fetches);
        $this->assertFileDoesNotExist(LayoutThemeService::userAvatarFile(self::TEST_USER_ID));

        // Nested custom claim path works
        PluginManager::setSetting('oidc-auth', 'avatar_claim_name', 'profile.avatar_url');
        $nested = OidcAuthService::syncAvatarFromClaims(self::TEST_USER_ID, [
            'profile' => ['avatar_url' => 'https://cdn.example.test/nested.png'],
        ]);
        $this->assertTrue($nested);
        $this->assertSame(1, $fetches);
        $this->assertFileExists(LayoutThemeService::userAvatarFile(self::TEST_USER_ID));
    }

    public function testSamlSupportsBase64ThumbnailPhotoAndUrlAttributes(): void
    {
        $png = $this->makePngBytes(90, 40, 200);
        $b64 = base64_encode($png);

        // Disabled by default when avatar_attribute is empty
        PluginManager::setSetting('saml-auth', 'avatar_attribute', '');
        $this->assertFalse(SamlAuthService::syncAvatarFromAttributes(self::TEST_USER_ID, [
            'thumbnailPhoto' => [$b64],
        ]));
        $this->assertFileDoesNotExist(LayoutThemeService::userAvatarFile(self::TEST_USER_ID));

        // Base64 thumbnailPhoto imported without any network fetch
        PluginManager::setSetting('saml-auth', 'avatar_attribute', 'thumbnailPhoto');
        PluginManager::setSetting('saml-auth', 'avatar_sync_mode', SsoAvatarSyncService::MODE_MISSING_ONLY);
        $this->assertTrue(SamlAuthService::syncAvatarFromAttributes(self::TEST_USER_ID, [
            'thumbnailPhoto' => [$b64],
        ]));
        $this->assertFileExists(LayoutThemeService::userAvatarFile(self::TEST_USER_ID));

        // Also accepts data:image/png;base64,... with mode=always
        PluginManager::setSetting('saml-auth', 'avatar_sync_mode', SsoAvatarSyncService::MODE_ALWAYS);
        $png2 = $this->makePngBytes(200, 140, 20);
        $this->assertTrue(SamlAuthService::syncAvatarFromAttributes(self::TEST_USER_ID, [
            'thumbnailPhoto' => ['data:image/png;base64,' . base64_encode($png2)],
        ]));

        // Rejects non-image SVG/HTML payload cleanly without throwing or corrupting existing avatar
        $before = (string) file_get_contents(LayoutThemeService::userAvatarFile(self::TEST_USER_ID));
        $svgB64 = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->assertFalse(SamlAuthService::syncAvatarFromAttributes(self::TEST_USER_ID, [
            'thumbnailPhoto' => [$svgB64],
        ]));
        $this->assertSame($before, (string) file_get_contents(LayoutThemeService::userAvatarFile(self::TEST_USER_ID)));
    }

    public function testSyncFailureNeverThrowsAndSsrfBlockedUrlNeverReachesFetcher(): void
    {
        $called = false;
        SsoAvatarSyncService::$httpFetcherForTests = static function () use (&$called): string {
            $called = true;
            throw new \RuntimeException('simulated network failure');
        };

        // SSRF URL must be rejected before fetcher is invoked
        $this->assertFalse(SsoAvatarSyncService::syncUserAvatar(
            self::TEST_USER_ID,
            'http://169.254.169.254/latest/meta-data/',
            SsoAvatarSyncService::MODE_ALWAYS
        ));
        $this->assertFalse($called);

        // Public URL hitting a failing fetcher must return false without throwing
        $this->assertFalse(SsoAvatarSyncService::syncUserAvatar(
            self::TEST_USER_ID,
            'https://93.184.216.34/avatar.png',
            SsoAvatarSyncService::MODE_ALWAYS
        ));
        $this->assertTrue($called);
    }
}
