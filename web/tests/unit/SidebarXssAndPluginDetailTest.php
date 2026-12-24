<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../src/core/BaseRepository.php';
require_once __DIR__ . '/../../src/repositories/CcBoardRepository.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/core/PluginArchiveInstaller.php';
require_once __DIR__ . '/../../src/ui_helpers.php';

/**
 * Regression tests for:
 * - [H2] Stored XSS protection for plugin labels, icons & icon_style in sidebar/topbar and manifest validation.
 * - [L6] Plugin settings_schema `select` option label localization in plugins/detail.php.
 */
final class SidebarXssAndPluginDetailTest extends TestCase
{
    use \ResetsSuperglobals;

    private string $tmpDir = '';
    private mixed $prevCustomDir = false;
    private mixed $prevLang = null;

    protected function setUp(): void
    {
        $this->prevCustomDir = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        $this->prevLang = $GLOBALS['AIPBX_REQUEST_LANGUAGE'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->prevCustomDir === false) {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR');
        } else {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->prevCustomDir);
        }
        if ($this->prevLang === null) {
            unset($GLOBALS['AIPBX_REQUEST_LANGUAGE']);
        } else {
            $GLOBALS['AIPBX_REQUEST_LANGUAGE'] = $this->prevLang;
        }
        unset($GLOBALS['AIPBX_PLUGIN_LANG_DIRS']['xss-sidebar-test']);
        PluginManager::resetCache();
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tmpDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testIconAndIconStyleSanitizersAcceptSafeValuesAndRejectInjections(): void
    {
        self::assertSame('fas fa-chart-line u-primary', PluginManager::sanitizeIcon('fas fa-chart-line u-primary'));
        self::assertSame('fas fa-puzzle-piece', PluginManager::sanitizeIcon('fas fa-bug" onmouseover="alert(1)'));
        self::assertSame('fas fa-puzzle-piece', PluginManager::sanitizeIcon('fas fa-bug><script>alert(1)</script>'));
        self::assertSame('fas fa-puzzle-piece', PluginManager::sanitizeIcon(''));

        self::assertSame('color: var(--purple);', PluginManager::sanitizeIconStyle('color: var(--purple);'));
        self::assertSame('color: #3b82f6;', PluginManager::sanitizeIconStyle('color: #3b82f6;'));
        self::assertSame('color: rgb(59, 130, 246); opacity: 0.9;', PluginManager::sanitizeIconStyle('color: rgb(59, 130, 246); opacity: 0.9'));
        self::assertSame('', PluginManager::sanitizeIconStyle('color: red" onmouseover="alert(1)'));
        self::assertSame('', PluginManager::sanitizeIconStyle('background: url(https://evil.test/x)'));
        self::assertSame('', PluginManager::sanitizeIconStyle('position: fixed; inset: 0;'));
        self::assertSame('', PluginManager::sanitizeIconStyle('color: expression(alert(1))'));
    }

    public function testArchiveInstallerPresentationValidationRejectsMaliciousIconsAndStyles(): void
    {
        self::assertTrue(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'good-plugin',
            'name' => 'Good Plugin',
            'icon' => 'fas fa-plug u-primary',
            'icon_style' => 'color: var(--purple);',
            'hooks' => ['user_page' => ['icon' => 'fas fa-star']],
        ]));

        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'bad-icon',
            'name' => 'Bad Icon',
            'icon' => 'fas fa-plug" onclick="alert(1)',
        ]));

        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'bad-user-icon',
            'name' => 'Bad User Icon',
            'hooks' => ['user_page' => ['icon' => 'fas"><img src=x onerror=alert(1)>']],
        ]));

        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'bad-style',
            'name' => 'Bad Style',
            'icon_style' => 'color: red" onmouseover="alert(1)',
        ]));

        self::assertFalse(PluginArchiveInstaller::hasSafeManifestPresentation([
            'slug' => 'bad-css-url',
            'name' => 'Bad CSS URL',
            'icon_style' => 'background-image: url(https://evil.example/x.svg)',
        ]));
    }

    public function testSidebarAndNavMenuEscapeMaliciousPluginLabelsIconsAndStyles(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-xss-sidebar-' . bin2hex(random_bytes(6));
        $pluginDir = $this->tmpDir . '/xss-sidebar-test';
        mkdir($pluginDir . '/admin', 0750, true);
        mkdir($pluginDir . '/user', 0750, true);
        file_put_contents($pluginDir . '/admin/page.php', '<?php');
        file_put_contents($pluginDir . '/user/page.php', '<?php');
        file_put_contents($pluginDir . '/plugin.json', json_encode([
            'slug' => 'xss-sidebar-test',
            'name' => 'Evil" <script>alert("name")</script>',
            'version' => '1.0.0',
            'author' => 'Test',
            'category' => 'integration',
            'icon' => 'fas fa-bug" onmouseover="alert(2)',
            'icon_style' => 'color: red" onclick="alert(3)',
            'hooks' => [
                'admin_page' => [
                    'group' => 'integrations',
                    'label' => 'Admin" <img src=x onerror=alert(4)>',
                ],
                'user_page' => [
                    'group' => 'apps',
                    'label' => 'User" <svg onload=alert(5)>',
                    'icon' => 'fas fa-user" onfocus="alert(6)',
                ],
            ],
        ], JSON_UNESCAPED_SLASHES));

        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->tmpDir);
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO sys_plugins (slug, name, version, source, enabled)
                       VALUES ('xss-sidebar-test', 'Evil', '1.0.0', 'custom', 1)
                       ON DUPLICATE KEY UPDATE enabled = 1, source = 'custom'");
            PluginManager::resetCache();

            // Verify PluginManager sanitizes icons/styles before templates even run.
            $adminItems = PluginManager::dynamicSidebarItems(true, 'integrations');
            $foundAdmin = array_values(array_filter($adminItems, fn ($i) => ($i['href'] ?? '') === '/plugins/xss-sidebar-test'));
            self::assertCount(1, $foundAdmin);
            self::assertSame('fas fa-puzzle-piece', $foundAdmin[0]['icon']);
            self::assertNull($foundAdmin[0]['icon_style']);

            $userItems = PluginManager::userSidebarItems(['id' => 1, 'role' => 'admin'], 'apps');
            $foundUser = array_values(array_filter($userItems, fn ($i) => ($i['href'] ?? '') === '/apps/xss-sidebar-test'));
            self::assertCount(1, $foundUser);
            self::assertSame('fas fa-puzzle-piece', $foundUser[0]['icon']);

            // Render nav_menu.php (vertical & horizontal) and sidebar.php directly and verify escaping.
            $_SESSION['role'] = 'admin';
            $_SESSION['user_role'] = 'admin';
            $_SESSION['user_roles'] = ['admin'];
            $_SESSION['user_id'] = 1;
            $role = 'admin';
            $user = ['id' => 1, 'role' => 'admin', 'extension' => ''];
            $active_page = 'dashboard.php';
            $request_uri = '/dashboard';
            $site_logo_wide = false;
            $site_logo_type = 'icon';
            $site_logo_image = '';
            $site_logo_image_dark = '';
            $site_logo_icon = 'fa-phone-volume';
            $brand_title = 'AiPBX';
            $brand_sub = 'PBX';

            foreach (['vertical', 'horizontal'] as $orientation) {
                $_slot_orientation = $orientation;
                ob_start();
                include dirname(__DIR__, 2) . '/templates/widgets/nav_menu.php';
                $html = (string) ob_get_clean();

                self::assertStringContainsString('/plugins/xss-sidebar-test', $html);
                self::assertStringContainsString('/apps/xss-sidebar-test', $html);
                self::assertStringNotContainsString('<script>alert("name")</script>', $html);
                self::assertStringNotContainsString('<img src=x onerror=alert(4)>', $html);
                self::assertStringNotContainsString('<svg onload=alert(5)>', $html);
                self::assertStringNotContainsString('onmouseover="alert(2)', $html);
                self::assertStringNotContainsString('onclick="alert(3)', $html);
                self::assertStringNotContainsString('onfocus="alert(6)', $html);
                self::assertStringContainsString('&lt;img src=x onerror=alert(4)&gt;', $html);
                self::assertStringContainsString('&lt;svg onload=alert(5)&gt;', $html);
            }

            ob_start();
            include dirname(__DIR__, 2) . '/templates/sidebar.php';
            $sidebarHtml = (string) ob_get_clean();

            self::assertStringContainsString('/plugins/xss-sidebar-test', $sidebarHtml);
            self::assertStringNotContainsString('<script>alert("name")</script>', $sidebarHtml);
            self::assertStringNotContainsString('<img src=x onerror=alert(4)>', $sidebarHtml);
            self::assertStringNotContainsString('<svg onload=alert(5)>', $sidebarHtml);
            self::assertStringContainsString('&lt;img src=x onerror=alert(4)&gt;', $sidebarHtml);
            self::assertStringContainsString('&lt;svg onload=alert(5)&gt;', $sidebarHtml);
        } finally {
            $db->rollBack();
        }
    }

    public function testPluginDetailSelectOptionsAreLocalized(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['oidc-auth', 'saml-auth'] as $slug) {
            registerPluginLangDir($slug, $root . '/plugins/' . $slug . '/lang');

            self::assertSame(
                'Yalnızca kullanıcının henüz fotoğrafı yoksa',
                PluginManager::localizeText($slug, 'settings.avatar_sync_mode.options.missing_only', null, 'Only when user has no photo yet', 'tr')
            );
            self::assertSame(
                'Her girişte güncelle',
                PluginManager::localizeText($slug, 'settings.avatar_sync_mode.options.always', null, 'Update on every sign-in', 'tr')
            );
            self::assertSame(
                'Nur wenn der Benutzer noch kein Foto hat',
                PluginManager::localizeText($slug, 'settings.avatar_sync_mode.options.missing_only', null, 'Only when user has no photo yet', 'de')
            );
            self::assertSame(
                'Bei jeder Anmeldung aktualisieren',
                PluginManager::localizeText($slug, 'settings.avatar_sync_mode.options.always', null, 'Update on every sign-in', 'de')
            );
            self::assertSame(
                'Only when user has no photo yet',
                PluginManager::localizeText($slug, 'settings.avatar_sync_mode.options.missing_only', null, 'Only when user has no photo yet', 'fr')
            );
        }

        // Verify plugins/detail.php wires select option labels through PluginManager::localizeText().
        $detailSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/views/plugins/detail.php');
        self::assertStringContainsString("PluginManager::localizeText(\$slug, 'settings.' . \$fKey . '.options.' . \$val", $detailSrc);
    }
}
