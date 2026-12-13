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
}
