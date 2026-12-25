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

        // Declarative theme.json export download
        if (($_GET['action'] ?? '') === 'export_theme') {
            $export = LayoutThemeService::exportActiveConfig();
            $slug = preg_replace('/[^a-z0-9_-]/', '', (string) ($export['theme'] ?? 'classic')) ?: 'classic';
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="aipbx-theme-' . $slug . '.json"');
            header('Cache-Control: no-store');
            echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        $notices = static::handlePost([
            'import_theme_json' => static function (): array {
                if (!static::verifyCsrf()) {
                    return ['success' => false, 'error' => t('common.invalid_csrf')];
                }
                $file = $_FILES['theme_json'] ?? null;
                if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    return ['success' => false, 'error' => t('brand_settings.err_theme_import_json', 'Please select a valid theme.json file.')];
                }
                $size = (int) ($file['size'] ?? 0);
                if ($size <= 0 || $size > LayoutThemeService::THEME_IMPORT_MAX_BYTES) {
                    return ['success' => false, 'error' => t('brand_settings.err_theme_import_size', 'Theme file is empty or exceeds the 128 KB limit.')];
                }
                $tmp = (string) ($file['tmp_name'] ?? '');
                if ($tmp === '' || !is_uploaded_file($tmp)) {
                    return ['success' => false, 'error' => t('brand_settings.err_theme_import_json', 'Invalid theme.json upload.')];
                }
                return LayoutThemeService::importThemeJson((string) @file_get_contents($tmp));
            },
            'save_brand_settings' => fn() => BrandSettingsService::saveSettings($_POST),
            'reset_brand_settings' => fn() => BrandSettingsService::resetToDefaults($_POST),
            'reset_own_appearance' => static function (): array {
                if (!static::verifyCsrf()) {
                    return ['success' => false, 'error' => t('common.invalid_csrf')];
                }
                $uid = (int) ($_SESSION['user_id'] ?? 0);
                if ($uid > 0) {
                    LayoutThemeService::resetUserPrefs($uid);
                    writeAuditLog(null, 'user_settings', 'appearance', 'Reset personal theme & layout to system defaults', 'update', $uid);
                }
                return ['success' => true, 'message' => t('brand_settings.msg_own_appearance_reset', 'Your personal theme preference was reset to follow the system theme.')];
            },
        ]);

        // Full PRG reload after resetting the current admin's personal appearance override.
        if (static::isPost() && isset($_POST['reset_own_appearance'])) {
            if (!empty($notices['error'])) {
                static::notifyError((string) $notices['error']);
            } elseif (!empty($notices['message'])) {
                static::notifySuccess((string) $notices['message']);
            }
            static::redirect('/brand-settings?tab=layout');
        }

        // Full PRG reload after theme import (preserving theme tab on both success and error).
        if (static::isPost() && isset($_POST['import_theme_json'])) {
            if (!empty($notices['error'])) {
                static::notifyError((string) $notices['error']);
            } elseif (!empty($notices['message'])) {
                static::notifySuccess((string) $notices['message']);
            }
            static::redirect('/brand-settings?tab=theme');
        }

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
