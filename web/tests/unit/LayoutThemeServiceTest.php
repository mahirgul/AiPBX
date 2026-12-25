<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/ui/LayoutThemeService.php';

final class LayoutThemeServiceTest extends TestCase
{
    public function testDiscoversClassicAndMinimalThemes(): void
    {
        LayoutThemeService::resetCache();
        $themes = LayoutThemeService::availableThemes();

        $this->assertArrayHasKey('classic', $themes);
        $this->assertArrayHasKey('minimal', $themes);

        // Classic preserves original AiPBX layout with full-width header logo
        $this->assertSame('color', $themes['classic']['icon_style']);
        $this->assertSame('both', $themes['classic']['menu_display']);
        $this->assertSame([], $themes['classic']['slots']['left-top']);
        $this->assertSame(['nav_menu'], $themes['classic']['slots']['left-mid']);
        $this->assertSame(['brand_logo'], $themes['classic']['slots']['header-1']);
        $this->assertSame(['phone_bar'], $themes['classic']['slots']['header-2']);
        $this->assertSame(['topbar_actions'], $themes['classic']['slots']['header-3']);
        $this->assertSame(['footer_links'], $themes['classic']['slots']['footer-1']);
        $this->assertSame(['user_menu'], $themes['classic']['slots']['footer-3']);

        // Minimal provides monochrome topbar layout with header-top brand/nav/user and footer-1/2/3 bottom bar
        $this->assertSame('monochrome', $themes['minimal']['icon_style']);
        $this->assertSame('icon_only', $themes['minimal']['menu_display']);
        $this->assertSame([], $themes['minimal']['slots']['left-mid']);
        $this->assertSame(['brand_logo', 'nav_menu', 'user_menu'], $themes['minimal']['slots']['header-top']);
        $this->assertSame([], $themes['minimal']['slots']['header-1']);
        $this->assertSame([], $themes['minimal']['slots']['header-3']);
        $this->assertSame([], $themes['minimal']['slots']['header-bottom']);
        $this->assertSame(['phone_bar'], $themes['minimal']['slots']['footer-1']);
        $this->assertSame(['topbar_actions'], $themes['minimal']['slots']['footer-2']);
        $this->assertSame(['footer_links'], $themes['minimal']['slots']['footer-3']);
        $this->assertSame([], $themes['minimal']['slots']['footer-bottom']);
    }

    public function testNormalizeSlotsDeduplicatesAndFiltersUnknownEntries(): void
    {
        $slots = LayoutThemeService::normalizeSlots([
            'header-bottom' => ['nav_menu', 'unknown_widget'],
            'right-side' => ['nav_menu', 'user_menu'],
            'fake-slot' => ['brand_logo'],
        ]);

        $this->assertSame(['nav_menu'], $slots['header-bottom']);
        $this->assertSame(['user_menu'], $slots['right-mid']);
        $this->assertArrayNotHasKey('fake-slot', $slots);
    }

    public function testSanitizeTokensRejectsCssInjection(): void
    {
        $clean = LayoutThemeService::sanitizeTokens([
            '--primary' => '#18181b',
            '--radius-md' => '8px',
            'not-a-var' => 'red',
            '--evil-url' => 'url(https://evil.example/x)',
            '--evil-expr' => 'expression(alert(1))',
            '--evil-comment' => '/* comment */ red',
            '--evil-at' => '@charset "utf-8"',
            '--evil-array' => ['nested'],
            '--evil-tag' => '</style><script>alert(1)</script>',
        ]);

        $this->assertSame(['--primary' => '#18181b', '--radius-md' => '8px'], $clean);
    }

    public function testSlotsFromWidgetMapKeepsNavMenuReachable(): void
    {
        $slots = LayoutThemeService::slotsFromWidgetMap([
            'nav_menu' => 'hidden',
            'user_menu' => 'header-3',
            'footer_links' => 'hidden',
        ]);

        $this->assertSame('left-mid', LayoutThemeService::findWidgetSlot($slots, 'nav_menu'));
        $this->assertSame('header-3', LayoutThemeService::findWidgetSlot($slots, 'user_menu'));
        $this->assertNull(LayoutThemeService::findWidgetSlot($slots, 'footer_links'));
    }

    public function testRenderUserAvatarHtmlEscapesInitials(): void
    {
        $html = LayoutThemeService::renderUserAvatarHtml([
            'full_name' => 'Mahir Gul',
            'username' => 'mahir',
            'email' => 'mahir@example.com',
        ]);
        $this->assertStringContainsString('MG', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testThemeExportImportRoundTripAndMaliciousRejection(): void
    {
        $db = getDB();
        $keys = ['ui_theme', 'ui_icon_style', 'ui_menu_display', 'ui_avatar_mode', 'ui_slots_json', 'ui_tokens_json'];
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $st = $db->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ({$placeholders})");
        $st->execute($keys);
        $before = $st->fetchAll(PDO::FETCH_KEY_PAIR);

        try {
            // Reject invalid JSON & oversized payloads
            $this->assertFalse(LayoutThemeService::parseAndValidateThemeImport('not-json')['ok']);
            $this->assertFalse(LayoutThemeService::parseAndValidateThemeImport(str_repeat('a', LayoutThemeService::THEME_IMPORT_MAX_BYTES + 1))['ok']);

            // Reject malicious CSS tokens loudly
            $malicious = json_encode([
                'theme' => 'classic',
                'tokens' => ['--primary' => 'red; } body { background: url(https://evil.test/x)'],
            ], JSON_THROW_ON_ERROR);
            $badRes = LayoutThemeService::parseAndValidateThemeImport($malicious);
            $this->assertFalse($badRes['ok']);

            // Valid import round-trip
            $payload = json_encode([
                'format' => 'aipbx-theme-v1',
                'theme' => 'minimal',
                'icon_style' => 'monochrome',
                'menu_display' => 'icon_only',
                'avatar_mode' => 'gravatar',
                'tokens' => ['--primary' => '#2563eb', '--radius-md' => '10px'],
                'slots' => [
                    'header-top' => ['brand_logo', 'nav_menu'],
                    'footer-3' => ['user_menu'],
                ],
            ], JSON_THROW_ON_ERROR);

            $imp = LayoutThemeService::importThemeJson($payload);
            $this->assertTrue($imp['success'], (string) ($imp['error'] ?? ''));

            $exported = LayoutThemeService::exportActiveConfig();
            $this->assertSame('aipbx-theme-v1', $exported['format']);
            $this->assertSame('minimal', $exported['theme']);
            $this->assertSame('monochrome', $exported['icon_style']);
            $this->assertSame('icon_only', $exported['menu_display']);
            $this->assertSame('gravatar', $exported['avatar_mode']);
            $this->assertSame('#2563eb', $exported['tokens']['--primary'] ?? null);
            $this->assertSame(['brand_logo', 'nav_menu'], $exported['slots']['header-top']);
            $this->assertStringContainsString('--primary: #2563eb;', LayoutThemeService::renderThemeTokensCss());
        } finally {
            $del = $db->prepare("DELETE FROM sys_settings WHERE setting_key IN ({$placeholders})");
            $del->execute($keys);
            $ins = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
            foreach ($before as $k => $v) {
                $ins->execute([$k, $v]);
            }
        }
    }

    public function testUserAvatarSaveRenderAndDelete(): void
    {
        $tmpDir = sys_get_temp_dir() . '/aipbx-avatar-test-' . bin2hex(random_bytes(5));
        LayoutThemeService::$avatarDirOverride = $tmpDir;
        try {
            // Reject non-image & oversized payloads
            $this->assertFalse(LayoutThemeService::saveUserAvatarBytes(999, '<svg onload=alert(1)>')['success']);
            $this->assertFalse(LayoutThemeService::saveUserAvatarBytes(999, str_repeat('x', LayoutThemeService::AVATAR_MAX_BYTES + 1))['success']);

            // Build a valid 320x180 PNG in memory
            $img = imagecreatetruecolor(320, 180);
            $blue = imagecolorallocate($img, 37, 99, 235);
            imagefill($img, 0, 0, (int) $blue);
            ob_start();
            imagepng($img);
            $pngBytes = (string) ob_get_clean();
            unset($img);

            $saved = LayoutThemeService::saveUserAvatarBytes(999, $pngBytes);
            $this->assertTrue($saved['success'], (string) ($saved['error'] ?? ''));
            $this->assertStringContainsString('/assets/images/avatars/user_999.png?v=', (string) ($saved['url'] ?? ''));

            // Verify re-encoded 256x256 PNG on disk
            $outInfo = getimagesize(LayoutThemeService::userAvatarFile(999));
            $this->assertIsArray($outInfo);
            $this->assertSame(LayoutThemeService::AVATAR_SIZE, $outInfo[0]);
            $this->assertSame(LayoutThemeService::AVATAR_SIZE, $outInfo[1]);
            $this->assertSame('image/png', $outInfo['mime']);

            // Uploaded avatar takes priority in renderUserAvatarHtml()
            $html = LayoutThemeService::renderUserAvatarHtml(['id' => 999, 'full_name' => 'Mahir Gul']);
            $this->assertStringContainsString('/assets/images/avatars/user_999.png?v=', $html);

            // Delete falls back to initials
            $del = LayoutThemeService::deleteUserAvatar(999);
            $this->assertTrue($del['success']);
            $this->assertNull(LayoutThemeService::userAvatarUrl(999));
            $htmlAfter = LayoutThemeService::renderUserAvatarHtml(['id' => 999, 'full_name' => 'Mahir Gul']);
            $this->assertStringNotContainsString('/assets/images/avatars/user_999.png', $htmlAfter);
            $this->assertStringContainsString('MG', $htmlAfter);
        } finally {
            LayoutThemeService::$avatarDirOverride = null;
            @unlink($tmpDir . '/user_999.png');
            @rmdir($tmpDir);
        }
    }

    public function testGravatarAvatarIncludesNoReferrerAndPersonalPrefsOverrideSystemTheme(): void
    {
        $prevUid = $_SESSION['user_id'] ?? null;
        $prevPrefs = $_SESSION['ui_prefs'] ?? null;
        LayoutThemeService::resetCache();
        try {
            $_SESSION['user_id'] = 999999;

            // Non-appearance bool flags alone must NOT count as personal appearance overrides
            $_SESSION['ui_prefs'] = ['always_show_keypad' => true];
            LayoutThemeService::resetCache();
            $this->assertFalse(LayoutThemeService::hasPersonalAppearancePrefs());

            // Personal appearance prefs override system theme, avatar mode, and render Gravatar safely
            $_SESSION['ui_prefs'] = [
                'ui_theme' => 'minimal',
                'ui_icon_style' => 'theme',
                'ui_menu_display' => 'theme',
                'ui_avatar_mode' => 'gravatar',
                'ui_slots_json' => '',
            ];
            LayoutThemeService::resetCache();
            $this->assertTrue(LayoutThemeService::hasPersonalAppearancePrefs());
            $this->assertSame('minimal', LayoutThemeService::activeThemeId());
            $this->assertSame('gravatar', LayoutThemeService::activeAvatarMode());

            $html = LayoutThemeService::renderUserAvatarHtml([
                'id' => 999999,
                'full_name' => 'Mahir Gul',
                'email' => 'mahir@example.com',
            ]);
            $this->assertStringContainsString('https://www.gravatar.com/avatar/' . md5('mahir@example.com'), $html);
            $this->assertStringContainsString('referrerpolicy="no-referrer"', $html);
        } finally {
            if ($prevUid === null) {
                unset($_SESSION['user_id']);
            } else {
                $_SESSION['user_id'] = $prevUid;
            }
            if ($prevPrefs === null) {
                unset($_SESSION['ui_prefs']);
            } else {
                $_SESSION['ui_prefs'] = $prevPrefs;
            }
            LayoutThemeService::resetCache();
        }
    }
}
