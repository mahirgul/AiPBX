<?php
require_once __DIR__ . '/../services/SystemUpdateService.php';
require_once __DIR__ . '/../core/PluginManager.php';

/**
 * /system-update — installed version, latest release and updating (admin only).
 * Actions go through /api/system_update.php via JS (Apache restarts during an
 * update, so the page polls for progress).
 */
class SystemUpdateController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        static::renderPage('system_update/index', [
            'current' => SystemUpdateService::currentVersion(),
            'channel' => SystemUpdateService::channel(),
            'check' => SystemUpdateService::lastCheck(),
            'status' => SystemUpdateService::status(),
            'apt_status' => SystemUpdateService::aptStatus(),
            'apt_log_tail' => SystemUpdateService::aptLogTail(),
            'auto_status' => SystemUpdateService::autoStatus(),
            'auto_log_tail' => SystemUpdateService::autoLogTail(),
            'policy' => SystemUpdateService::policy(),
            'reboot_required' => SystemUpdateService::rebootRequired(),
            'reboot_packages' => SystemUpdateService::rebootPackages(),
            'reboot_policy' => SystemUpdateService::rebootPolicy(),
            'reboot_status' => SystemUpdateService::rebootStatus(),
            'catalog_enabled' => PluginManager::communityCatalogOn(),
            'pageTestFailedAt' => SystemUpdateService::pageTestFailedAt(),
            'log_tail' => SystemUpdateService::logTail(),
        ], ['title' => t('system_update.page_title')]);
    }
}
