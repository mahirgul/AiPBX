<?php
require_once __DIR__ . '/phones/CiscoMppWallpaper.php';

/**
 * The wallpaper window of the Phones page: upload, remove, preview (CiscoMppWallpaper does the
 * picture itself). The phones take a change at their next resync.
 */
final class PhoneWallpaperService
{
    /**
     * @param string|null $path where PHP stored the upload, null when nothing usable was sent
     */
    public static function uploadAction(?string $path, bool $oversized, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($path, $oversized) {
            if ($path === null) {
                throw new \Exception($oversized
                    ? sprintf(t('phones.wallpaper_err_size'), (string) ini_get('upload_max_filesize'))
                    : t('phones.wallpaper_err_none'));
            }
            try {
                $name = CiscoMppWallpaper::store($path);
            } catch (\InvalidArgumentException $e) {
                throw new \Exception($e->getMessage() === 'size'
                    ? sprintf(t('phones.wallpaper_err_size'), (string) round(CiscoMppWallpaper::MAX_UPLOAD_BYTES / 1048576) . ' MB')
                    : t('phones.wallpaper_err_type'));
            } catch (\RuntimeException $e) {
                throw new \Exception(t('phones.wallpaper_err_dir'));
            }
            self::setCurrent($name);
            CiscoMppWallpaper::prune($name);
            writeAuditLog('phones', 'phone_wallpaper', 0, $name, 'upload', $_SESSION['user_id'] ?? null);
            return t('phones.wallpaper_saved');
        });
    }

    public static function removeAction(string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () {
            self::setCurrent('');
            CiscoMppWallpaper::prune();
            writeAuditLog('phones', 'phone_wallpaper', 0, 'wallpaper', 'delete', $_SESSION['user_id'] ?? null);
            return t('phones.wallpaper_removed');
        });
    }

    /** The current wallpaper for the page's preview, or null. */
    public static function previewPath(): ?string
    {
        $file = CiscoMppWallpaper::current();
        return $file === '' ? null : CiscoMppWallpaper::servablePath($file);
    }

    private static function setCurrent(string $name): void
    {
        getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([CiscoMppWallpaper::SETTING, $name]);
        resetSystemSettingsCache();
    }
}
