<?php
require_once __DIR__ . '/../services/BrandSettingsService.php';

/**
 * Appearance page (/brand-settings).
 * Renders templates/views/brand_settings/index.php with assets/js/brand_settings.js.
 * Logic: BrandSettingsRepository, BrandSettingsService.
 * POST actions: reset_brand_settings, save_brand_settings.
 * Admins only.
 */
class BrandSettingsController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_brand_settings' => fn() => BrandSettingsService::saveSettings($_POST),
            'reset_brand_settings' => fn() => BrandSettingsService::resetToDefaults($_POST),
        ]);

        // Full PRG reload after saving/resetting appearance so theme, icons, avatar, and CMS slots apply immediately.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !empty($notices['message']) && empty($notices['error'])) {
            if (function_exists('addFlashNotification')) {
                addFlashNotification((string) $notices['message'], 'success');
            }
            header('Location: /brand-settings');
            exit;
        }

        $defaults = BrandSettingsService::defaults();
        $current_db_settings = BrandSettingsRepository::currentSettings();
        $s = array_merge($defaults, $current_db_settings);

        // Strip the old ?v= cache-bust parameter from site_logo_image/site_favicon_url so it is not repeated in the preview
        $logo_preview_url = $s['site_logo_image'] ? preg_replace('/\?.*$/', '', $s['site_logo_image']) . '?v=' . time() : BRAND_DEFAULT_LOGO_URL;
        $has_custom_dark_logo = !empty($s['site_logo_image_dark']);
        $logo_dark_preview_url = $has_custom_dark_logo ? preg_replace('/\?.*$/', '', $s['site_logo_image_dark']) . '?v=' . time() : $logo_preview_url;
        $favicon_preview_url = $s['site_favicon_url'] ? preg_replace('/\?.*$/', '', $s['site_favicon_url']) . '?v=' . time() : '/assets/images/favicon.png';

        $page_title = t('brand_settings.title');
        static::renderPage('brand_settings/index', [
            's' => $s,
            'logo_preview_url' => $logo_preview_url,
            'logo_dark_preview_url' => $logo_dark_preview_url,
            'has_custom_dark_logo' => $has_custom_dark_logo,
            'favicon_preview_url' => $favicon_preview_url,
        ], ['title' => $page_title] + $notices);
    }
}
