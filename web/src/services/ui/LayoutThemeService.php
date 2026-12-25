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
    public const AVATAR_DIR_SUFFIX = '/assets/images/avatars';
    public const AVATAR_URL_PREFIX = '/assets/images/avatars';
    public const AVATAR_MAX_BYTES = 2097152; // 2 MB
    public const AVATAR_SIZE = 256;
    public const THEME_IMPORT_MAX_BYTES = 131072; // 128 KB

    public const APPEARANCE_PREF_KEYS = ['ui_theme', 'ui_icon_style', 'ui_menu_display', 'ui_avatar_mode', 'ui_slots_json'];
    public const BOOL_PREF_FLAGS = ['always_show_keypad'];

    /** @var string|null Optional override for unit tests */
    public static ?string $avatarDirOverride = null;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $themesCache = null;

    /** @var array<int, array<string, string|bool>> */
    private static array $userPrefsCache = [];

    public static function themesDir(): string
    {
        return dirname(__DIR__, 3) . '/themes';
    }

    public static function resetCache(): void
    {
        self::$themesCache = null;
        self::$userPrefsCache = [];
    }

    /**
     * Load per-user UI layout/theme overrides (stored as JSON in users.ui_prefs).
     * Returns an empty array when the user follows system defaults.
     *
     * @return array<string, string|bool>
     */
    public static function userPrefs(?int $userId = null): array
    {
        $uid = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            return [];
        }
        if (isset(self::$userPrefsCache[$uid])) {
            return self::$userPrefsCache[$uid];
        }
        if ($userId === null && isset($_SESSION['ui_prefs']) && is_array($_SESSION['ui_prefs'])) {
            self::$userPrefsCache[$uid] = $_SESSION['ui_prefs'];
            return self::$userPrefsCache[$uid];
        }
        $prefs = [];
        try {
            if (function_exists('getDB')) {
                $st = getDB()->prepare('SELECT ui_prefs FROM sys_users WHERE id = ? LIMIT 1');
                $st->execute([$uid]);
                $raw = $st->fetchColumn();
                if (is_string($raw) && trim($raw) !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        foreach (['ui_theme', 'ui_icon_style', 'ui_menu_display', 'ui_avatar_mode', 'ui_slots_json'] as $k) {
                            if (isset($decoded[$k]) && is_string($decoded[$k])) {
                                $prefs[$k] = $decoded[$k];
                            }
                        }
                        foreach (self::BOOL_PREF_FLAGS as $k) {
                            if (array_key_exists($k, $decoded) && is_bool($decoded[$k])) {
                                $prefs[$k] = $decoded[$k];
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Safe fallback if migration has not run yet or DB is unavailable
        }
        self::$userPrefsCache[$uid] = $prefs;
        if ($userId === null && isset($_SESSION)) {
            $_SESSION['ui_prefs'] = $prefs;
        }
        return $prefs;
    }

    /**
     * Validate and save per-user theme & layout preferences (never touches brand/logo/colors).
     *
     * @param array<string, mixed> $post
     * @return array<string, string|bool>
     */
    public static function saveUserPrefs(int $userId, array $post): array
    {
        $themes = self::availableThemes();
        $themeId = trim((string) ($post['ui_theme'] ?? 'classic'));
        if (!isset($themes[$themeId])) {
            $themeId = 'classic';
        }
        $iconStyle = trim((string) ($post['ui_icon_style'] ?? 'theme'));
        if (!in_array($iconStyle, ['theme', 'color', 'monochrome'], true)) {
            $iconStyle = 'theme';
        }
        $menuDisplay = trim((string) ($post['ui_menu_display'] ?? 'theme'));
        if (!in_array($menuDisplay, ['theme', 'both', 'icon_only', 'text_only'], true)) {
            $menuDisplay = 'theme';
        }
        $avatarMode = trim((string) ($post['ui_avatar_mode'] ?? 'initials'));
        if (!in_array($avatarMode, ['initials', 'gravatar', 'icon'], true)) {
            $avatarMode = 'initials';
        }

        $slotsJson = '';
        if (isset($post['ui_widget_slot']) && is_array($post['ui_widget_slot'])) {
            $normalized = self::slotsFromWidgetMap($post['ui_widget_slot']);
            $themeDefaults = $themes[$themeId]['slots'] ?? self::classicFallback()['slots'];
            if (json_encode($normalized) !== json_encode($themeDefaults)) {
                $slotsJson = (string) json_encode($normalized, JSON_UNESCAPED_SLASHES);
            }
        }

        $existing = self::userPrefs($userId);
        $prefs = array_merge($existing, [
            'ui_theme'        => $themeId,
            'ui_icon_style'   => $iconStyle,
            'ui_menu_display' => $menuDisplay,
            'ui_avatar_mode'  => $avatarMode,
            'ui_slots_json'   => $slotsJson,
        ]);

        $st = getDB()->prepare('UPDATE sys_users SET ui_prefs = ? WHERE id = ?');
        $st->execute([json_encode($prefs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $userId]);
        self::$userPrefsCache[$userId] = $prefs;
        if ((int) ($_SESSION['user_id'] ?? 0) === $userId) {
            $_SESSION['ui_prefs'] = $prefs;
        }
        return $prefs;
    }

    public static function hasPersonalAppearancePrefs(?int $userId = null): bool
    {
        $prefs = self::userPrefs($userId);
        foreach (self::APPEARANCE_PREF_KEYS as $k) {
            if (array_key_exists($k, $prefs)) {
                return true;
            }
        }
        return false;
    }

    public static function userPrefFlag(string $key, bool $default = false, ?int $userId = null): bool
    {
        $prefs = self::userPrefs($userId);
        if (!array_key_exists($key, $prefs)) {
            return $default;
        }
        return !empty($prefs[$key]);
    }

    public static function setUserPrefFlag(int $userId, string $key, bool $value): void
    {
        if ($userId <= 0) {
            return;
        }
        $prefs = self::userPrefs($userId);
        $prefs[$key] = $value;
        $st = getDB()->prepare('UPDATE sys_users SET ui_prefs = ? WHERE id = ?');
        $st->execute([json_encode($prefs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $userId]);
        self::$userPrefsCache[$userId] = $prefs;
        if ((int) ($_SESSION['user_id'] ?? 0) === $userId) {
            $_SESSION['ui_prefs'] = $prefs;
        }
    }

    /** Reset a user's personal UI overrides back to system defaults (preserving non-appearance flags). */
    public static function resetUserPrefs(int $userId): void
    {
        $existing = self::userPrefs($userId);
        $preserved = [];
        foreach (self::BOOL_PREF_FLAGS as $k) {
            if (array_key_exists($k, $existing) && is_bool($existing[$k])) {
                $preserved[$k] = $existing[$k];
            }
        }
        $st = getDB()->prepare('UPDATE sys_users SET ui_prefs = ? WHERE id = ?');
        $st->execute([
            $preserved !== [] ? json_encode($preserved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            $userId,
        ]);
        self::$userPrefsCache[$userId] = $preserved;
        if ((int) ($_SESSION['user_id'] ?? 0) === $userId) {
            $_SESSION['ui_prefs'] = $preserved;
        }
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
    public static function activeTheme(bool $ignoreUser = false): array
    {
        $themes = self::availableThemes();
        if (!$ignoreUser) {
            $up = self::userPrefs();
            if (!empty($up['ui_theme']) && is_string($up['ui_theme']) && isset($themes[$up['ui_theme']])) {
                return $themes[$up['ui_theme']];
            }
        }
        $selected = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_theme', 'classic'))
            : 'classic';
        return $themes[$selected] ?? $themes['classic'];
    }

    public static function activeThemeId(bool $ignoreUser = false): string
    {
        return (string) self::activeTheme($ignoreUser)['id'];
    }

    public static function activeIconStyle(bool $ignoreUser = false): string
    {
        $override = '';
        if (!$ignoreUser) {
            $up = self::userPrefs();
            if (isset($up['ui_icon_style']) && is_string($up['ui_icon_style']) && $up['ui_icon_style'] !== '') {
                $override = $up['ui_icon_style'];
            }
        }
        if ($override === '') {
            $override = function_exists('getSystemSetting')
                ? trim((string) getSystemSetting('ui_icon_style', 'theme'))
                : 'theme';
        }
        if ($override === 'color' || $override === 'monochrome') {
            return $override;
        }
        return (string) (self::activeTheme($ignoreUser)['icon_style'] ?? 'color');
    }

    public static function activeMenuDisplay(bool $ignoreUser = false): string
    {
        $override = '';
        if (!$ignoreUser) {
            $up = self::userPrefs();
            if (isset($up['ui_menu_display']) && is_string($up['ui_menu_display']) && $up['ui_menu_display'] !== '') {
                $override = $up['ui_menu_display'];
            }
        }
        if ($override === '') {
            $override = function_exists('getSystemSetting')
                ? trim((string) getSystemSetting('ui_menu_display', 'theme'))
                : 'theme';
        }
        if (in_array($override, ['both', 'icon_only', 'text_only'], true)) {
            return $override;
        }
        $themeVal = (string) (self::activeTheme($ignoreUser)['menu_display'] ?? 'both');
        return in_array($themeVal, ['both', 'icon_only', 'text_only'], true) ? $themeVal : 'both';
    }

    public static function activeAvatarMode(bool $ignoreUser = false): string
    {
        $mode = '';
        if (!$ignoreUser) {
            $up = self::userPrefs();
            if (!empty($up['ui_avatar_mode']) && is_string($up['ui_avatar_mode'])) {
                $mode = $up['ui_avatar_mode'];
            }
        }
        if ($mode === '') {
            $mode = function_exists('getSystemSetting')
                ? trim((string) getSystemSetting('ui_avatar_mode', 'initials'))
                : 'initials';
        }
        return in_array($mode, ['initials', 'gravatar', 'icon'], true) ? $mode : 'initials';
    }

    /**
     * Returns the effective 8-slot widget assignment (theme defaults + optional custom overrides).
     *
     * @return array<string, list<string>>
     */
    public static function resolvedSlots(bool $ignoreUser = false): array
    {
        $theme = self::activeTheme($ignoreUser);
        $rawOverride = '';
        if (!$ignoreUser) {
            $up = self::userPrefs();
            if (array_key_exists('ui_slots_json', $up)) {
                // User has saved personal layout prefs: use their custom slots (or their chosen theme's defaults if empty).
                $rawOverride = trim((string) $up['ui_slots_json']);
                if ($rawOverride === '') {
                    return $theme['slots'];
                }
            }
        }
        if ($rawOverride === '') {
            $rawOverride = function_exists('getSystemSetting')
                ? trim((string) getSystemSetting('ui_slots_json', ''))
                : '';
        }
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
     * @param array<int|string, mixed> $tokens
     * @return array<string, string>
     */
    public static function sanitizeTokens(array $tokens): array
    {
        $clean = [];
        foreach ($tokens as $k => $v) {
            if (!is_string($k) || !is_string($v)) {
                continue;
            }
            $key = trim($k);
            $val = trim($v);
            if (!preg_match('/^--[a-z0-9-]{2,48}$/', $key)) {
                continue;
            }
            if ($val === '' || strlen($val) > 120) {
                continue;
            }
            // Reject CSS injection primitives (at-rules, comments, url/expression, braces, newlines)
            if (preg_match('/(url\s*\(|expression\s*\(|@|\/\*|\*\/|[<>;"\'{}\r\n\\\\])/i', $val)) {
                continue;
            }
            $clean[$key] = $val;
        }
        return $clean;
    }

    /**
     * Effective CSS custom properties (active theme defaults + sanitized custom overrides).
     *
     * @return array<string, string>
     */
    public static function activeTokens(bool $ignoreUser = false): array
    {
        $activeTheme = self::activeTheme($ignoreUser);
        $base = $activeTheme['tokens'] ?? [];
        // Keep system-imported custom CSS tokens from leaking onto a different personal user theme.
        $systemThemeId = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_theme', 'classic'))
            : 'classic';
        $userOverridesDifferentTheme = !$ignoreUser
            && self::hasPersonalAppearancePrefs()
            && ((string) ($activeTheme['id'] ?? 'classic') !== $systemThemeId);
        if ($userOverridesDifferentTheme) {
            return $base;
        }
        $rawCustom = function_exists('getSystemSetting')
            ? trim((string) getSystemSetting('ui_tokens_json', ''))
            : '';
        if ($rawCustom !== '') {
            $decoded = json_decode($rawCustom, true);
            if (is_array($decoded)) {
                $base = array_merge($base, self::sanitizeTokens($decoded));
            }
        }
        return $base;
    }

    public static function renderThemeTokensCss(): string
    {
        $tokens = self::activeTokens();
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
     * Export the active declarative system theme configuration for theme.json download.
     *
     * @return array<string, mixed>
     */
    public static function exportActiveConfig(): array
    {
        return [
            'format' => 'aipbx-theme-v1',
            'exported_at' => gmdate('c'),
            'theme' => self::activeThemeId(true),
            'icon_style' => self::activeIconStyle(true),
            'menu_display' => self::activeMenuDisplay(true),
            'avatar_mode' => self::activeAvatarMode(true),
            'tokens' => self::activeTokens(true),
            'slots' => self::resolvedSlots(true),
        ];
    }

    /**
     * Parse and strictly validate an uploaded theme.json payload.
     * Rejects malformed JSON, oversized payloads, and CSS-injection token values.
     *
     * @return array{ok: bool, settings?: array<string, string>, error?: string}
     */
    public static function parseAndValidateThemeImport(string $rawJson): array
    {
        if ($rawJson === '' || strlen($rawJson) > self::THEME_IMPORT_MAX_BYTES) {
            return ['ok' => false, 'error' => t('brand_settings.err_theme_import_size', 'Theme file is empty or exceeds the 128 KB limit.')];
        }
        $data = json_decode($rawJson, true, 16);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => t('brand_settings.err_theme_import_json', 'Invalid theme.json format.')];
        }

        $themes = self::availableThemes();
        $rawTheme = trim((string) ($data['theme'] ?? $data['id'] ?? 'classic'));
        $themeId = isset($themes[$rawTheme]) ? $rawTheme : 'classic';

        $rawIcon = trim((string) ($data['icon_style'] ?? 'theme'));
        $iconStyle = in_array($rawIcon, ['theme', 'color', 'monochrome'], true) ? $rawIcon : 'theme';

        $rawMenu = trim((string) ($data['menu_display'] ?? 'theme'));
        $menuDisplay = in_array($rawMenu, ['theme', 'both', 'icon_only', 'text_only'], true) ? $rawMenu : 'theme';

        $rawAvatar = trim((string) ($data['avatar_mode'] ?? 'initials'));
        $avatarMode = in_array($rawAvatar, ['initials', 'gravatar', 'icon'], true) ? $rawAvatar : 'initials';

        $cleanTokens = [];
        if (array_key_exists('tokens', $data)) {
            if (!is_array($data['tokens'])) {
                return ['ok' => false, 'error' => t('brand_settings.err_theme_import_json', 'Invalid theme.json format.')];
            }
            $cleanTokens = self::sanitizeTokens($data['tokens']);
            if (count($cleanTokens) !== count($data['tokens'])) {
                return ['ok' => false, 'error' => t('brand_settings.err_theme_import_unsafe', 'Theme file contains disallowed CSS token names or values.')];
            }
        }

        $slotsJson = '';
        if (array_key_exists('slots', $data)) {
            if (!is_array($data['slots'])) {
                return ['ok' => false, 'error' => t('brand_settings.err_theme_import_json', 'Invalid theme.json format.')];
            }
            $normalized = self::normalizeSlots($data['slots']);
            if (self::findWidgetSlot($normalized, 'nav_menu') === null) {
                $normalized['left-mid'][] = 'nav_menu';
            }
            $themeDefaults = $themes[$themeId]['slots'] ?? self::classicFallback()['slots'];
            if ($normalized !== $themeDefaults) {
                $slotsJson = (string) json_encode($normalized, JSON_UNESCAPED_SLASHES);
            }
        }

        $themeBaseTokens = $themes[$themeId]['tokens'] ?? [];
        $tokensJson = ($cleanTokens !== [] && $cleanTokens !== $themeBaseTokens)
            ? (string) json_encode($cleanTokens, JSON_UNESCAPED_SLASHES)
            : '';

        return [
            'ok' => true,
            'settings' => [
                'ui_theme' => $themeId,
                'ui_icon_style' => $iconStyle,
                'ui_menu_display' => $menuDisplay,
                'ui_avatar_mode' => $avatarMode,
                'ui_slots_json' => $slotsJson,
                'ui_tokens_json' => $tokensJson,
            ],
        ];
    }

    /**
     * Validate and persist an imported theme.json payload into sys_settings.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public static function importThemeJson(string $rawJson): array
    {
        $parsed = self::parseAndValidateThemeImport($rawJson);
        if (empty($parsed['ok']) || empty($parsed['settings'])) {
            return ['success' => false, 'error' => (string) ($parsed['error'] ?? t('brand_settings.err_theme_import_json', 'Invalid theme.json format.'))];
        }
        foreach ($parsed['settings'] as $k => $v) {
            setSystemSetting((string) $k, (string) $v);
        }
        self::resetCache();
        if (function_exists('writeAuditLog')) {
            writeAuditLog(null, 'brand_settings', 'theme_import', 'Imported theme.json (' . $parsed['settings']['ui_theme'] . ')', 'update', $_SESSION['user_id'] ?? null);
        }
        return ['success' => true, 'message' => t('brand_settings.msg_theme_imported', 'Theme configuration imported.')];
    }

    public static function avatarDir(): string
    {
        return self::$avatarDirOverride ?? (dirname(__DIR__, 3) . self::AVATAR_DIR_SUFFIX);
    }

    public static function userAvatarFile(int $userId): string
    {
        return self::avatarDir() . '/user_' . $userId . '.png';
    }

    public static function userAvatarUrl(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        $file = self::userAvatarFile($userId);
        if (!is_file($file)) {
            return null;
        }
        $mtime = (int) (@filemtime($file) ?: time());
        return self::AVATAR_URL_PREFIX . '/user_' . $userId . '.png?v=' . $mtime;
    }

    /**
     * Validate, center-crop, resize (256x256), and re-encode raw image bytes as a clean PNG avatar.
     * Re-encoding via GD strips EXIF metadata and neutralizes polyglot/XSS payloads.
     *
     * @return array{success: bool, url?: string|null, message?: string, error?: string}
     */
    public static function saveUserAvatarBytes(int $userId, string $rawBytes): array
    {
        if ($userId <= 0) {
            return ['success' => false, 'error' => t('security.err_avatar_invalid', 'Invalid image file.')];
        }
        if ($rawBytes === '' || strlen($rawBytes) > self::AVATAR_MAX_BYTES) {
            return ['success' => false, 'error' => t('security.err_avatar_size', 'Profile photo must be 2 MB or smaller.')];
        }
        $info = @getimagesizefromstring($rawBytes);
        $allowedMimes = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
        if (!is_array($info) || !in_array($info['mime'], $allowedMimes, true)) {
            return ['success' => false, 'error' => t('security.err_avatar_type', 'Only PNG, JPG, GIF, or WebP images are allowed.')];
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        if ($w < 1 || $h < 1 || $w > 4096 || $h > 4096) {
            return ['success' => false, 'error' => t('security.err_avatar_invalid', 'Invalid image dimensions.')];
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            return ['success' => false, 'error' => t('security.err_avatar_gd', 'Image processing (GD) is unavailable.')];
        }
        $src = @imagecreatefromstring($rawBytes);
        if ($src === false) {
            return ['success' => false, 'error' => t('security.err_avatar_invalid', 'Invalid image file.')];
        }
        $side = min($w, $h);
        $srcX = (int) floor(($w - $side) / 2);
        $srcY = (int) floor(($h - $side) / 2);
        $dst = imagecreatetruecolor(self::AVATAR_SIZE, self::AVATAR_SIZE);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($dst, 0, 0, self::AVATAR_SIZE, self::AVATAR_SIZE, $transparent);
        }
        imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, self::AVATAR_SIZE, self::AVATAR_SIZE, $side, $side);
        unset($src);

        $dir = self::avatarDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            unset($dst);
            return ['success' => false, 'error' => t('security.err_avatar_save', 'Could not save profile photo.')];
        }
        $target = self::userAvatarFile($userId);
        $tmpTarget = $target . '.tmp.' . bin2hex(random_bytes(4));
        $ok = @imagepng($dst, $tmpTarget, 6);
        unset($dst);
        if (!$ok || !@rename($tmpTarget, $target)) {
            @unlink($tmpTarget);
            return ['success' => false, 'error' => t('security.err_avatar_save', 'Could not save profile photo.')];
        }
        @chmod($target, 0644);
        return [
            'success' => true,
            'url' => self::userAvatarUrl($userId),
            'message' => t('security.avatar_uploaded', 'Profile photo updated.'),
        ];
    }

    /**
     * Handle a $_FILES['avatar'] upload for the authenticated user.
     *
     * @param array<string, mixed> $file
     * @return array{success: bool, url?: string|null, message?: string, error?: string}
     */
    public static function saveUserAvatarUpload(int $userId, array $file): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return ['success' => false, 'error' => t('security.err_avatar_size', 'Profile photo must be 2 MB or smaller.')];
        }
        if ($err !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => t('security.err_avatar_invalid', 'Please choose a valid image file.')];
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::AVATAR_MAX_BYTES) {
            return ['success' => false, 'error' => t('security.err_avatar_size', 'Profile photo must be 2 MB or smaller.')];
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['success' => false, 'error' => t('security.err_avatar_invalid', 'Invalid image upload.')];
        }
        $raw = @file_get_contents($tmp);
        if (!is_string($raw) || $raw === '') {
            return ['success' => false, 'error' => t('security.err_avatar_invalid', 'Invalid image file.')];
        }
        return self::saveUserAvatarBytes($userId, $raw);
    }

    /**
     * Remove a user's uploaded profile photo.
     *
     * @return array{success: bool, message: string}
     */
    public static function deleteUserAvatar(int $userId): array
    {
        if ($userId > 0) {
            $file = self::userAvatarFile($userId);
            if (is_file($file)) {
                @unlink($file);
            }
        }
        return ['success' => true, 'message' => t('security.avatar_removed', 'Profile photo removed.')];
    }

    /**
     * Render a safe user avatar (uploaded profile photo if present, else initials, optional Gravatar with initials fallback, or classic icon).
     *
     * @param array<string, mixed> $user
     */
    public static function renderUserAvatarHtml(array $user): string
    {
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

        $userId = (int) ($user['id'] ?? 0);
        $uploadedUrl = $userId > 0 ? self::userAvatarUrl($userId) : null;
        if ($uploadedUrl !== null) {
            return '<span class="user-avatar-circle" style="--avatar-bg:' . $color . ';" aria-hidden="true">'
                . '<img src="' . htmlspecialchars($uploadedUrl, ENT_QUOTES, 'UTF-8') . '" alt="" class="user-avatar-img" loading="lazy" onerror="this.remove()">'
                . '<span class="user-avatar-initials">' . $safeInitials . '</span>'
                . '</span>';
        }

        $mode = self::activeAvatarMode();
        if ($mode === 'icon') {
            return '<i class="fas fa-user-circle user-badge-icon"></i>';
        }

        $email = strtolower(trim((string) ($user['email'] ?? '')));
        if ($mode === 'gravatar' && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $hash = md5($email);
            $url = 'https://www.gravatar.com/avatar/' . $hash . '?s=64&d=404';
            return '<span class="user-avatar-circle" style="--avatar-bg:' . $color . ';" aria-hidden="true">'
                . '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" alt="" class="user-avatar-img" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">'
                . '<span class="user-avatar-initials">' . $safeInitials . '</span>'
                . '</span>';
        }

        return '<span class="user-avatar-circle" style="--avatar-bg:' . $color . ';" aria-hidden="true">'
            . '<span class="user-avatar-initials">' . $safeInitials . '</span>'
            . '</span>';
    }
}
