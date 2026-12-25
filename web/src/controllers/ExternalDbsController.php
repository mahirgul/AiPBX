<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/ExternalDbService.php';
require_once __DIR__ . '/../repositories/ExternalDbRepository.php';
require_once __DIR__ . '/../services/ExternalDbQueryService.php';

/**
 * Controller for /external-dbs (Roadmap 2.2).
 * Administrators only. Manage external MySQL/MariaDB and PostgreSQL connections.
 */
class ExternalDbsController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        if (static::isPost()) {
            if (!static::verifyCsrf()) {
                if (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
                    static::json(['ok' => false, 'message' => t('common.invalid_csrf')]);
                }
                static::renderPage('external_dbs/index', self::getViewData(), [
                    'title' => t('external_dbs.page_title'),
                    'error' => t('common.invalid_csrf'),
                ]);
                return;
            }

            $action = (string)($_POST['action'] ?? '');

            if ($action === 'save_query') {
                try {
                    $id = ExternalDbQueryService::save($_POST);
                    writeAuditLog('external_dbs', 'query', $id, t('external_dbs.query_saved'), empty($_POST['id']) ? 'create' : 'update', $_SESSION['user_id'] ?? null);
                    static::notifySuccess(t('external_dbs.query_saved'));
                    static::redirect('/external-dbs?tab=queries');
                } catch (InvalidArgumentException $e) {
                    static::renderPage('external_dbs/index', self::getViewData($_POST), [
                        'title' => t('external_dbs.page_title'), 'error' => $e->getMessage(),
                    ]);
                    return;
                }
            }

            if ($action === 'test_connection') {
                $res = ExternalDbService::testConnection($_POST);
                static::json($res);
            }

            if ($action === 'save_connection') {
                $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
                $res = ExternalDbService::saveConnection($_POST, $userId);
                if ($res['ok']) {
                    // The password itself is never logged.
                    writeAuditLog('external_dbs', 'connection', $res['id'], mb_substr((string) ($_POST['name'] ?? ''), 0, 100),
                        empty($_POST['id']) ? 'create' : 'update', $userId);
                    static::notifySuccess(t('external_dbs.saved_successfully'));
                    static::redirect('/external-dbs');
                } else {
                    $errMsg = implode(', ', $res['errors']);
                    static::renderPage('external_dbs/index', self::getViewData(), [
                        'title' => t('external_dbs.page_title'),
                        'error' => $errMsg,
                    ]);
                    return;
                }
            }

            if ($action === 'delete_connection') {
                $id = (int)($_POST['id'] ?? 0);
                if (DBHelper::fetchColumn('SELECT 1 FROM pbx_external_db_queries WHERE external_db_id = ? LIMIT 1', [$id])) {
                    static::notifyError(t('external_dbs.query_connection_in_use'));
                    static::redirect('/external-dbs');
                }
                $inUse = (int) DBHelper::fetchColumn('SELECT COUNT(*) FROM pbx_ivr_data_steps WHERE external_db_id = ?', [$id]);
                if ($inUse > 0) {
                    static::notifyError(sprintf(t('external_dbs.err_in_use'), $inUse));
                    static::redirect('/external-dbs');
                }
                if ($id > 0) {
                    $name = (string) (ExternalDbRepository::findById($id)['name'] ?? "#{$id}");
                    try {
                        ExternalDbService::deleteConnection($id);
                    } catch (PDOException $e) {
                        if (($e->errorInfo[1] ?? 0) !== 1451) {
                            throw $e;
                        }
                        static::notifyError(t('external_dbs.query_connection_in_use'));
                        static::redirect('/external-dbs');
                    }
                    writeAuditLog('external_dbs', 'connection', $id, $name, 'delete', $_SESSION['user_id'] ?? null);
                    static::notifySuccess(t('external_dbs.deleted_successfully'));
                }
                static::redirect('/external-dbs');
            }

            if ($action === 'toggle_active') {
                $id = (int)($_POST['id'] ?? 0);
                $isActive = !empty($_POST['is_active']);
                if ($id > 0) {
                    ExternalDbService::toggleActive($id, $isActive);
                    writeAuditLog('external_dbs', 'connection', $id, 'Connection ' . ($isActive ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);
                }
                static::redirect('/external-dbs');
            }

            if (isset($_POST['toggle_status']) && isset($_POST['connection_id'])) {
                $id = (int)$_POST['connection_id'];
                if ($id > 0) {
                    $existing = ExternalDbRepository::findById($id);
                    if ($existing) {
                        $nextActive = empty($existing['is_active']);
                        ExternalDbService::toggleActive($id, $nextActive);
                        writeAuditLog('external_dbs', 'connection', $id, 'Connection ' . ($nextActive ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);
                        static::notifySuccess(t('common.status_updated', 'Status updated.'));
                    }
                }
                static::redirect('/external-dbs');
            }

            if (isset($_POST['toggle_query_status']) && isset($_POST['query_id'])) {
                $id = (int)$_POST['query_id'];
                if ($id > 0) {
                    $nextActive = ExternalDbQueryService::toggleActive($id);
                    if ($nextActive !== null) {
                        writeAuditLog('external_dbs', 'query', $id, 'Query ' . ($nextActive ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);
                        static::notifySuccess(t('common.status_updated', 'Status updated.'));
                    }
                }
                static::redirect('/external-dbs?tab=queries');
            }
        }

        static::renderPage('external_dbs/index', self::getViewData(), [
            'title' => t('external_dbs.page_title'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getViewData(?array $queryDraft = null): array
    {
        $queryTab = $queryDraft !== null || ($_GET['tab'] ?? '') === 'queries';
        $connections = array_map(static function (array $c): array {
            $c['has_password'] = !empty($c['password_encrypted']);
            unset($c['password_encrypted']);
            return $c;
        }, ExternalDbRepository::findAll('name ASC'));
        return [
            'connections' => $connections,
            'drivers' => ExternalDbService::SUPPORTED_DRIVERS,
            'query_tab' => $queryTab,
            'queries' => $queryTab ? ExternalDbQueryService::all() : [],
            'query_edit' => $queryTab ? ($queryDraft ?? (isset($_GET['new_query']) ? [] : ExternalDbQueryService::find((int) ($_GET['edit_query'] ?? 0)))) : null,
        ];
    }
}
