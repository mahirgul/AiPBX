<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/PagingService.php';

/**
 * Paging & Intercom page (/paging).
 * Renders templates/views/paging/index.php with assets/js/paging.js.
 * Logic: PagingService.
 * POST actions: save_paging_group, toggle_status, delete_paging_group.
 * Admins only.
 */
class PagingController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_paging_group' => fn() => PagingService::saveGroup($_POST),
            'toggle_status' => fn() => PagingService::toggleStatus((int) ($_POST['paging_id'] ?? 0), static::csrfToken()),
            'delete_paging_group' => fn() => PagingService::deleteGroup((int) ($_POST['paging_id'] ?? 0), static::csrfToken()),
        ]);

        $groups = PagingService::getGroups();
        $extensions = PagingService::getAvailableExtensions();
        $intercomCode = '*54';
        $code = DBHelper::fetchColumn("SELECT code FROM pbx_feature_codes WHERE feature_key = 'intercom' AND is_active = 1 LIMIT 1");
        if (is_string($code) && $code !== '') {
            $intercomCode = $code;
        }

        static::renderPage('paging/index', [
            'groups' => $groups,
            'extensions' => $extensions,
            'intercomCode' => $intercomCode,
        ], ['title' => t('paging.title')] + $notices);
    }
}
