<?php
/**
 * Declarative CMS Theme & 9-Slot Layout Service.
 *
 * Uncoupled presentation layer (Axiomatic Design):
 * - Themes contain ONLY declarative JSON (theme.json) and allowlisted CSS custom properties.
 * - Never executes arbitrary PHP code from theme packages.
 * - Preserves the classic AiPBX layout as the exact default.
 */

class LayoutThemeService
{
    public const SLOTS = [
        'header-top',
        'header-1',
        'header-2',
        'header-3',
        'header-bottom',
        'left-top',
        'left-mid',
        'left-bottom',
        'right-top',
        'right-mid',
        'right-bottom',
        'footer-top',
        'footer-1',
        'footer-2',
        'footer-3',
        'footer-bottom',
    ];

    public const LEGACY_SLOT_ALIASES = [
        'left-side' => 'left-mid',
        'right-side' => 'right-mid',
    ];

    public const WIDGETS = [
        'brand_logo' => 'Brand Logo',
        'nav_menu' => 'Navigation Menu',
        'phone_bar' => 'Phone & Quick Dial',
        'topbar_actions' => 'Notices & Pending Sync',
        'user_menu' => 'User Menu & Avatar',
        'footer_links' => 'Version & Links',
    ];

    public const ALLOWED_TOKEN_PREFIX = '--';

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $themesCache = null;

    public static function themesDir(): string
    {
        return dirname(__DIR__, 3) . '/themes';
    }

    public static function resetCache(): void
    {
        self::$themesCache = null;
    }

    /**
     * Discover and validate all declarative themes under web/themes/<id>/theme.json.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function availableThemes(): array
    {
        if (self::$themesCache !== null) {
            return self::$themesCache;
        }

        $themes = [];
        $dir = self::themesDir();
        if (is_dir($dir)) {
            $entries = scandir($dir) ?: [];
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || !preg_match('/^[a-z0-9_-]{1,32}$/', $entry)) {
                    continue;
                }
                $manifestPath = $dir . '/' . $entry . '/theme.json';
                if (!is_readable($manifestPath)) {
                    continue;
                }
                $raw = json_decode((string) file_get_contents($manifestPath), true);
                if (!is_array($raw)) {
                    continue;
                }
                $id = (string) ($raw['id'] ?? $entry);
                if (!preg_match('/^[a-z0-9_-]{1,32}$/', $id)) {
                    continue;
                }
                $themes[$id] = [
                    'id' => $id,
                    'name' => trim((string) ($raw['name'] ?? ucfirst($id))),
                    'description' => trim((string) ($raw['description'] ?? '')),
                    'icon_style' => (($raw['icon_style'] ?? 'color') === 'monochrome') ? 'monochrome' : 'color',
                    'menu_display' => in_array((string) ($raw['menu_display'] ?? 'both'), ['both', 'icon_only', 'text_only'], true)
                        ? (string) $raw['menu_display']
                        : 'both',
                    'tokens' => self::sanitizeTokens(is_array($raw['tokens'] ?? null) ? $raw['tokens'] : []),
                    'slots' => self::normalizeSlots(is_array($raw['slots'] ?? null) ? $raw['slots'] : []),
                ];
            }
        }

        if (!isset($themes['classic'])) {
            $themes['classic'] = self::classicFallback();
        }

        // Ensure classic is always first
        uksort($themes, static function (string $a, string $b): int {
            if ($a === 'classic') return -1;
            if ($b === 'classic') return 1;
            return strcmp($a, $b);
        });

        self::$themesCache = $themes;
        return $themes;
    }

    /**
     * @return array<string, mixed>
     */
    public static function classicFallback(): array
    {
        return [
            'id' => 'classic',
            'name' => 'Classic (Default)',
            'description' => 'Original AiPBX layout.',
            'icon_style' => 'color',
            'menu_display' => 'both',
            'tokens' => [],
            'slots' => [
                'header-top' => [],
                'header-1' => ['brand_logo'],
                'header-2' => ['phone_bar'],
                'header-3' => ['topbar_actions'],
                'header-bottom' => [],
                'left-top' => [],
                'left-mid' => ['nav_menu'],
                'left-bottom' => [],
                'right-top' => [],
                'right-mid' => [],
                'right-bottom' => [],
                'footer-top' => [],
                'footer-1' => ['footer_links'],
                'footer-2' => [],
                'footer-3' => ['user_menu'],
                'footer-bottom' => [],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function activeTheme(): array
    {
        $themes = self::availableThemes();
        $selected = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_theme', 'classic'))
            : 'classic';
        return $themes[$selected] ?? $themes['classic'];
    }

    public static function activeThemeId(): string
    {
        return (string) self::activeTheme()['id'];
    }

    public static function activeIconStyle(): string
    {
        $override = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_icon_style', 'theme'))
            : 'theme';
        if ($override === 'color' || $override === 'monochrome') {
            return $override;
        }
        return (string) (self::activeTheme()['icon_style'] ?? 'color');
    }

    public static function activeMenuDisplay(): string
    {
        $override = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_menu_display', 'theme'))
            : 'theme';
        if (in_array($override, ['both', 'icon_only', 'text_only'], true)) {
            return $override;
        }
        $themeVal = (string) (self::activeTheme()['menu_display'] ?? 'both');
        return in_array($themeVal, ['both', 'icon_only', 'text_only'], true) ? $themeVal : 'both';
    }

    public static function activeAvatarMode(): string
    {
        $mode = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_avatar_mode', 'initials'))
            : 'initials';
        return in_array($mode, ['initials', 'gravatar', 'icon'], true) ? $mode : 'initials';
    }

    /**
     * Returns the effective 8-slot widget assignment (theme defaults + optional custom overrides).
     *
     * @return array<string, list<string>>
     */
    public static function resolvedSlots(): array
    {
        $theme = self::activeTheme();
        $rawOverride = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_slots_json', ''))
            : '';
        if ($rawOverride !== '') {
            $decoded = json_decode($rawOverride, true);
            if (is_array($decoded)) {
                $normalized = self::normalizeSlots($decoded);
                // Ensure nav_menu is always reachable somewhere
                if (self::findWidgetSlot($normalized, 'nav_menu') !== null) {
                    return $normalized;
                }
            }
        }
        return $theme['slots'];
    }

    /**
     * Build a normalized slot map from a widget => slot assignment (from Appearance form).
     *
     * @param array<string, string> $widgetToSlot
     * @return array<string, list<string>>
     */
    public static function slotsFromWidgetMap(array $widgetToSlot): array
    {
        $slots = [];
        foreach (self::SLOTS as $s) {
            $slots[$s] = [];
        }
        foreach (array_keys(self::WIDGETS) as $widget) {
            $target = trim((string) ($widgetToSlot[$widget] ?? ''));
            if ($target === 'hidden' && $widget !== 'nav_menu') {
                continue;
            }
            if (!in_array($target, self::SLOTS, true)) {
                // Keep nav_menu in left-mid if invalid
                if ($widget === 'nav_menu') {
                    $slots['left-mid'][] = $widget;
                }
                continue;
            }
            $slots[$target][] = $widget;
        }
        return self::normalizeSlots($slots);
    }

    /**
     * @param array<string, list<string>> $slots
     */
    public static function findWidgetSlot(array $slots, string $widget): ?string
    {
        foreach (self::SLOTS as $slot) {
            if (in_array($widget, $slots[$slot] ?? [], true)) {
                return $slot;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $rawSlots
     * @return array<string, list<string>>
     */
    public static function normalizeSlots(array $rawSlots): array
    {
        $out = [];
        $seen = [];
        foreach (self::SLOTS as $slot) {
            $out[$slot] = [];
        }
        foreach ($rawSlots as $slotKey => $items) {
            $slot = self::LEGACY_SLOT_ALIASES[$slotKey] ?? $slotKey;
            if (!array_key_exists($slot, $out) || !is_array($items)) {
                continue;
            }
            foreach ($items as $w) {
                $w = trim((string) $w);
                if (!isset(self::WIDGETS[$w]) || isset($seen[$w])) {
                    continue;
                }
                $seen[$w] = true;
                $out[$slot][] = $w;
            }
        }
        return $out;
    }

    /**
     * Sanitize declarative CSS custom properties from theme.json.
     *
     * @param array<string, mixed> $tokens
     * @return array<string, string>
     */
    public static function sanitizeTokens(array $tokens): array
    {
        $clean = [];
        foreach ($tokens as $k => $v) {
            $key = trim((string) $k);
            $val = trim((string) $v);
            if (!preg_match('/^--[a-z0-9-]{2,48}$/', $key)) {
                continue;
            }
            if ($val === '' || strlen($val) > 120) {
                continue;
            }
            // Reject CSS injection primitives (including braces/newlines that could escape :root {})
            if (preg_match('/(url\s*\(|expression\s*\(|@import|[<>;"\'{}\r\n\\\\])/i', $val)) {
                continue;
            }
            $clean[$key] = $val;
        }
        return $clean;
    }

    public static function renderThemeTokensCss(): string
    {
        $tokens = self::activeTheme()['tokens'] ?? [];
        if (empty($tokens)) {
            return '';
        }
        $lines = [];
        foreach ($tokens as $k => $v) {
            $lines[] = "    {$k}: {$v};";
        }
        return "<style id=\"aipbx-theme-tokens\">:root {\n" . implode("\n", $lines) . "\n}</style>\n";
    }

    /**
     * Render a safe user avatar (initials, optional Gravatar with initials fallback, or classic icon).
     *
     * @param array<string, mixed> $user
     */
    public static function renderUserAvatarHtml(array $user): string
    {
        $mode = self::activeAvatarMode();
        if ($mode === 'icon') {
            return '<i class="fas fa-user-circle user-badge-icon"></i>';
        }

        $name = trim((string) ($user['full_name'] ?? $user['username'] ?? 'U'));
        $parts = preg_split('/\s+/u', $name) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $p) {
            if ($p !== '') {
                $initials .= mb_strtoupper(mb_substr($p, 0, 1, 'UTF-8'), 'UTF-8');
            }
        }
        if ($initials === '') {
            $initials = 'U';
        }

        $palette = ['#0284c7', '#2563eb', '#4f46e5', '#0d9488', '#059669', '#d97706', '#dc2626', '#7c3aed'];
        $color = $palette[abs(crc32($name)) % count($palette)];
        $safeInitials = htmlspecialchars($initials, ENT_QUOTES, 'UTF-8');

        $email = strtolower(trim((string) ($user['email'] ?? '')));
        if ($mode === 'gravatar' && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $hash = md5($email);
            $url = 'https://www.gravatar.com/avatar/' . $hash . '?s=64&d=404';
            return '<span class="user-avatar-circle" style="--avatar-bg:' . $color . ';" aria-hidden="true">'
                . '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" alt="" class="user-avatar-img" loading="lazy" onerror="this.remove()">'
                . '<span class="user-avatar-initials">' . $safeInitials . '</span>'
                . '</span>';
        }

        return '<span class="user-avatar-circle" style="--avatar-bg:' . $color . ';" aria-hidden="true">'
            . '<span class="user-avatar-initials">' . $safeInitials . '</span>'
            . '</span>';
    }
}
