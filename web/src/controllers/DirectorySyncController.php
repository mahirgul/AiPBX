<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/DirectorySyncService.php';
require_once __DIR__ . '/../repositories/SystemUserRepository.php';

/**
 * Controller for /directory-sync (Entra ID / Graph & LDAP / AD user lifecycle sync).
 */
class DirectorySyncController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        if (static::isPost()) {
            if (!static::verifyCsrf()) {
                if (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
                    static::json(['ok' => false, 'message' => t('common.invalid_csrf')]);
                }
                static::renderPage('directory_sync/index', self::viewData(), [
                    'title' => t('directory_sync.page_title'),
                    'error' => t('common.invalid_csrf'),
                ]);
                return;
            }

            $action = (string)($_POST['action'] ?? '');
            $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

            if ($action === 'test_source') {
                static::json(DirectorySyncService::testSource($_POST));
            }

            if ($action === 'run_sync') {
                $id = (int)($_POST['id'] ?? 0);
                $dryRun = !empty($_POST['dry_run']);
                try {
                    $res = DirectorySyncService::runSync($id, $dryRun, null, $uid);
                    static::json($res);
                } catch (\Throwable $e) {
                    static::json(['ok' => false, 'error' => $e->getMessage()]);
                }
            }

            if ($action === 'save_source') {
                $res = DirectorySyncService::saveSource($_POST, $uid);
                if (!empty($res['ok'])) {
                    static::notifySuccess(t('directory_sync.saved_successfully'));
                    static::redirect('/directory-sync');
                }
                static::renderPage('directory_sync/index', self::viewData(), [
                    'title' => t('directory_sync.page_title'),
                    'error' => implode(', ', $res['errors']),
                ]);
                return;
            }

            if ($action === 'toggle_source') {
                $id = (int)($_POST['id'] ?? 0);
                $active = !empty($_POST['is_active']);
                if ($id > 0) {
                    DirectorySyncService::toggleSource($id, $active, $uid);
                }
                static::redirect('/directory-sync');
            }

            if (isset($_POST['toggle_status']) && isset($_POST['source_id'])) {
                $id = (int)$_POST['source_id'];
                if ($id > 0) {
                    $existing = DirectorySyncService::findSource($id);
                    if ($existing) {
                        $nextActive = empty($existing['is_active']);
                        DirectorySyncService::toggleSource($id, $nextActive, $uid);
                        static::notifySuccess(t('common.status_updated', 'Status updated.'));
                    }
                }
                static::redirect('/directory-sync');
            }

            if ($action === 'delete_source') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0 && DirectorySyncService::deleteSource($id, $uid)) {
                    static::notifySuccess(t('directory_sync.deleted_successfully'));
                }
                static::redirect('/directory-sync');
            }
        }

        static::renderPage('directory_sync/index', self::viewData(), [
            'title' => t('directory_sync.page_title'),
        ]);
    }

    /** @return array<string, mixed> */
    private static function viewData(): array
    {
        return [
            'sources' => DirectorySyncService::allSources(),
            'providers' => DirectorySyncService::PROVIDERS,
            'roles' => SystemUserRepository::allRolesForDropdown(),
            'csrf' => getCSRFToken(),
        ];
    }
}
