<?php
/**
 * Brand & Appearance Service
 */
require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/ui/LayoutThemeService.php';

/**
 * Admin → Appearance: portal name, logos and colours (sys_settings).
 * Uploaded logos are checked by extension and size and stored under uploadDir(),
 * which the web server serves; resetToDefaults() goes back to the AiPBX look.
 */
class BrandSettingsService {
    const UPLOAD_DIR_SUFFIX = '/assets/images/brand';
    const UPLOAD_URL = '/assets/images/brand';

    public static function defaults(): array
    {
        return [
            'site_title' => 'AiPBX',
            'brand_title' => 'AiPBX',
            'brand_sub' => 'PBX & Call Center',
            // Empty site_logo_image = the AiPBX default logo (BRAND_DEFAULT_LOGO_URL).
            'site_logo_type' => 'image',
            'site_logo_icon' => 'fa-network-wired',
            'site_logo_image' => '',
            // Optional logo for the dark theme (light text/lines); empty = the normal logo everywhere.
            'site_logo_image_dark' => '',
            // square: the logo in the small box next to the brand name; wide: the whole (wide) logo, without the name.
            'site_logo_style' => 'square',
            'site_favicon_url' => '',
            'brand_color_primary' => '',
            'brand_color_secondary' => '',
            // Shown on the sign-in page when filled (#13): whom to contact.
            'support_name' => '',
            'support_email' => '',
            'support_phone' => '',
            // E-mails: which logo goes on the coloured header, and whether the
            // brand name is printed under it (off when the logo already contains it).
            'mail_logo_variant' => 'light',
            'mail_show_brand_title' => '1',
            'theme_default' => 'light',
            'theme_locked' => '0',
            'sidebar_layout' => 'split',
            'ui_theme' => 'classic',
            'ui_icon_style' => 'theme',
            'ui_menu_display' => 'theme',
            'ui_avatar_mode' => 'initials',
            'ui_slots_json' => '',
            'ui_tokens_json' => '',
        ];
    }

    public static function uploadDir(): string
    {
        return dirname(__DIR__, 2) . self::UPLOAD_DIR_SUFFIX;
    }

    /**
     * Validates a logo/favicon file and stores it under uploadDir().
     * Removes older files with the same $baseName and another extension (so no orphan files pile up).
     * Returns null when there is no new file (the current setting is kept).
     */
    public static function saveBrandUpload($fileKey, $baseName, array $allowedExt, $maxBytes)
    {
        if (!isset($_FILES[$fileKey]) || $_FILES[$fileKey]['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) {
            throw new \Exception(sprintf(t('srv_brand.err_upload'), $_FILES[$fileKey]['error']));
        }
        if ($_FILES[$fileKey]['size'] > $maxBytes) {
            throw new \Exception(sprintf(t('srv_brand.err_too_big'), round($maxBytes / 1024 / 1024, 1)));
        }
        $ext = strtolower(pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            throw new \Exception(sprintf(t('srv_brand.err_type'), htmlspecialchars($ext), implode(', ', $allowedExt)));
        }
        $uploadDir = self::uploadDir();
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }
        foreach (glob($uploadDir . '/' . $baseName . '.*') as $old) {
            @unlink($old);
        }
        $target = $uploadDir . '/' . $baseName . '.' . $ext;
        if (!move_uploaded_file($_FILES[$fileKey]['tmp_name'], $target)) {
            throw new \Exception(sprintf(t('srv_brand.err_write'), $uploadDir));
        }
        @chmod($target, 0644);

        // A <script>/event handler (onload= etc.) embedded in an SVG can run
        // when the browser opens the file DIRECTLY (not through an <img>) —
        // the logo is used everywhere via <img src="...">, so normal use does
        // not trigger this path, but going to the file's URL directly (e.g.
        // opening it in a new tab) was a risk (found in the 2026-08-21 audit).
        // A simple but effective cleanup: remove script blocks, on*= event
        // handlers and javascript: URIs.
        if ($ext === 'svg') {
            $svg = @file_get_contents($target);
            if ($svg !== false) {
                $svg = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $svg);
                $svg = preg_replace('/\son[a-z]+\s*=\s*(".*?"|\'.*?\'|[^\s>]+)/is', '', $svg);
                $svg = preg_replace('/(href|xlink:href)\s*=\s*(["\'])\s*javascript:.*?\2/is', '$1=$2#$2', $svg);
                file_put_contents($target, $svg);
            }
        }
        return self::UPLOAD_URL . '/' . $baseName . '.' . $ext . '?v=' . time();
    }

    /**
     * Resets all brand settings (titles, logo, favicon, colours) to the AiPBX
     * defaults and deletes the uploaded logo/favicon files.
     * @return array{success:bool, message?:string, error?:string}
     */
    public static function resetToDefaults(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        try {
            foreach (array_merge(glob(self::uploadDir() . '/logo.*') ?: [], glob(self::uploadDir() . '/logo_dark.*') ?: [], glob(self::uploadDir() . '/favicon.*') ?: []) as $old) {
                @unlink($old);
            }
            $stmt = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach (self::defaults() as $k => $v) {
                $stmt->execute([$k, $v]);
            }
            writeAuditLog(null, 'brand_settings', 'general', 'Branding & appearance settings reset to defaults', 'update', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'message' => t('srv_brand.reset')];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function isValidHexColor($v)
    {
        return $v === '' || preg_match('/^#[0-9A-Fa-f]{6}$/', $v);
    }

    private static function validateUiTheme(string $themeId): string
    {
        $themes = LayoutThemeService::availableThemes();
        return isset($themes[$themeId]) ? $themeId : 'classic';
    }

    private static function resolveSubmittedSlotsJson(array $post, string $themeId): string
    {
        if (!empty($post['ui_slots_use_theme_default'])) {
            return '';
        }
        $widgetSlots = $post['ui_widget_slot'] ?? null;
        if (!is_array($widgetSlots) || empty($widgetSlots)) {
            return '';
        }
        $normalized = LayoutThemeService::slotsFromWidgetMap($widgetSlots);
        $themes = LayoutThemeService::availableThemes();
        $themeDefaults = $themes[self::validateUiTheme($themeId)]['slots'] ?? LayoutThemeService::classicFallback()['slots'];
        // If custom slot map matches the selected theme's defaults, keep override empty so switching themes stays clean.
        if ($normalized === $themeDefaults) {
            return '';
        }
        return (string) json_encode($normalized, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{success:bool, message?:string, error?:string}
     */
    public static function saveSettings(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }

        $defaults = self::defaults();
        $uploadDir = self::uploadDir();

        try {
            $db = getDB();
            $current = array_merge($defaults, $db->query("SELECT setting_key, setting_value FROM sys_settings")->fetchAll(PDO::FETCH_KEY_PAIR));

            $primary = trim($post['brand_color_primary'] ?? '');
            $secondary = trim($post['brand_color_secondary'] ?? '');
            if (!self::isValidHexColor($primary) || !self::isValidHexColor($secondary)) {
                throw new \Exception(t('srv_brand.err_color'));
            }

            $new_settings = [
                'site_title' => trim($post['site_title'] ?? $defaults['site_title']) ?: $defaults['site_title'],
                'brand_title' => trim($post['brand_title'] ?? $defaults['brand_title']) ?: $defaults['brand_title'],
                'brand_sub' => trim($post['brand_sub'] ?? $defaults['brand_sub']) ?: $defaults['brand_sub'],
                'site_logo_type' => (($post['site_logo_type'] ?? 'image') === 'icon') ? 'icon' : 'image',
                'site_logo_icon' => trim($post['site_logo_icon'] ?? $defaults['site_logo_icon']) ?: $defaults['site_logo_icon'],
                'site_logo_image' => $current['site_logo_image'],
                'site_logo_image_dark' => $current['site_logo_image_dark'],
                'site_logo_style' => (($post['site_logo_style'] ?? '') === 'wide') ? 'wide' : 'square',
                'site_favicon_url' => $current['site_favicon_url'],
                'brand_color_primary' => $primary,
                'brand_color_secondary' => $secondary,
                'support_name' => mb_substr(trim((string) ($post['support_name'] ?? '')), 0, 80),
                'support_email' => filter_var(trim((string) ($post['support_email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: '',
                'support_phone' => mb_substr(preg_replace('/[^0-9+()\/ .-]/', '', (string) ($post['support_phone'] ?? '')), 0, 40),
                'mail_logo_variant' => (($post['mail_logo_variant'] ?? '') === 'dark') ? 'dark' : 'light',
                'mail_show_brand_title' => empty($post['mail_show_brand_title']) ? '0' : '1',
                'theme_default' => (($post['theme_default'] ?? '') === 'dark') ? 'dark' : 'light',
                'theme_locked' => empty($post['theme_locked']) ? '0' : '1',
                'sidebar_layout' => ($post['sidebar_layout'] ?? $current['sidebar_layout']) === 'single' ? 'single' : 'split',
                'ui_theme' => self::validateUiTheme((string) ($post['ui_theme'] ?? $current['ui_theme'])),
                'ui_icon_style' => in_array((string) ($post['ui_icon_style'] ?? $current['ui_icon_style']), ['theme', 'color', 'monochrome'], true)
                    ? (string) ($post['ui_icon_style'] ?? $current['ui_icon_style'])
                    : 'theme',
                'ui_menu_display' => in_array((string) ($post['ui_menu_display'] ?? $current['ui_menu_display']), ['theme', 'both', 'icon_only', 'text_only'], true)
                    ? (string) ($post['ui_menu_display'] ?? $current['ui_menu_display'])
                    : 'theme',
                'ui_avatar_mode' => in_array((string) ($post['ui_avatar_mode'] ?? $current['ui_avatar_mode']), ['initials', 'gravatar', 'icon'], true)
                    ? (string) ($post['ui_avatar_mode'] ?? $current['ui_avatar_mode'])
                    : 'initials',
                'ui_slots_json' => self::resolveSubmittedSlotsJson($post, (string) ($post['ui_theme'] ?? $current['ui_theme'])),
            ];

            if (!empty($post['remove_logo_image'])) {
                foreach (glob($uploadDir . '/logo.*') as $old) { @unlink($old); }
                $new_settings['site_logo_image'] = '';
            }
            if (!empty($post['remove_logo_image_dark'])) {
                foreach (glob($uploadDir . '/logo_dark.*') as $old) { @unlink($old); }
                $new_settings['site_logo_image_dark'] = '';
            }
            if (!empty($post['remove_favicon'])) {
                foreach (glob($uploadDir . '/favicon.*') as $old) { @unlink($old); }
                $new_settings['site_favicon_url'] = '';
            }

            $uploaded_logo = self::saveBrandUpload('logo_file', 'logo', ['png', 'jpg', 'jpeg', 'svg', 'webp'], 2 * 1024 * 1024);
            if ($uploaded_logo !== null) {
                $new_settings['site_logo_image'] = $uploaded_logo;
                $new_settings['site_logo_type'] = 'image';
            }

            $uploaded_logo_dark = self::saveBrandUpload('logo_dark_file', 'logo_dark', ['png', 'jpg', 'jpeg', 'svg', 'webp'], 2 * 1024 * 1024);
            if ($uploaded_logo_dark !== null) {
                $new_settings['site_logo_image_dark'] = $uploaded_logo_dark;
            }

            $uploaded_favicon = self::saveBrandUpload('favicon_file', 'favicon', ['ico', 'png'], 512 * 1024);
            if ($uploaded_favicon !== null) {
                $new_settings['site_favicon_url'] = $uploaded_favicon;
            }

            $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach ($new_settings as $k => $v) {
                $stmt->execute([$k, $v]);
            }

            writeAuditLog(null, 'brand_settings', 'general', 'Branding & appearance settings updated', 'update', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'message' => t('srv_brand.saved')];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
