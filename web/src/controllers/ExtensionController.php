<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/DialPermissionService.php';
require_once __DIR__ . '/../services/BossSecretaryService.php';
require_once __DIR__ . '/../services/ExtensionImportExportService.php';

/**
 * Extensions page (/extensions).
 * Renders templates/views/extensions/index.php with assets/js/extensions.js.
 * Logic: BossSecretaryService, DialPermissionService, ExtensionImportExportService,
 * ExtensionRepository, ExtensionService.
 * POST actions: csv_import, csv_preview, remove_extension, save_extension, sync_all_extensions, toggle_status.
 * Admins only.
 */
class ExtensionController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $download = (string) ($_GET['download'] ?? '');
        if ($download === 'extension_import_template') {
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="extension_import_template.csv"');
            header('Cache-Control: no-store');
            echo ExtensionImportExportService::templateCsv();
            exit;
        }
        if ($download === 'extensions_export') {
            $exportRows = ExtensionRepository::allWithExtension();
            $exportSip = ExtensionSipOptions::allStored();
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="aipbx_extensions_' . date('Ymd') . '.csv"');
            header('Cache-Control: no-store');
            echo ExtensionImportExportService::exportCsv($exportRows, $exportSip);
            exit;
        }

        $message = '';
        $error = '';
        $import_preview = null;
        $import_result = null;

        if (static::isPost()) {
            if (!static::verifyCsrf()) {
                $error = t('login.csrf_error');
            } elseif (isset($_POST['csv_preview'])) {
                if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
                    $error = t('system_users.err_choose_csv');
                } else {
                    $parsed = ExtensionImportExportService::parse((string) file_get_contents($_FILES['csv_file']['tmp_name']));
                    if (!$parsed['success']) {
                        $error = (string) ($parsed['error'] ?? t('common.unknown_error'));
                    } else {
                        $updateExisting = !empty($_POST['update_existing']);
                        $checked = ExtensionImportExportService::validate($parsed['rows'], $updateExisting);
                        $valid = [];
                        foreach ($checked as $line => $item) {
                            if ($item['errors'] === []) {
                                $valid[$line] = $item['row'];
                            }
                        }
                        $key = bin2hex(random_bytes(16));
                        $_SESSION['extension_import'] = [
                            'key' => $key,
                            'rows' => $valid,
                            'update_existing' => $updateExisting,
                        ];
                        $import_preview = [
                            'key' => $key,
                            'items' => $checked,
                            'valid_count' => count($valid),
                            'update_existing' => $updateExisting,
                            'file_name' => basename((string) ($_FILES['csv_file']['name'] ?? '')),
                        ];
                    }
                }
            } elseif (isset($_POST['csv_import'])) {
                $pending = $_SESSION['extension_import'] ?? null;
                unset($_SESSION['extension_import']);
                if (!$pending || !hash_equals((string) ($pending['key'] ?? ''), (string) ($_POST['import_key'] ?? ''))) {
                    $error = t('system_users.err_import_session');
                } else {
                    $import_result = ExtensionImportExportService::import(
                        (array) $pending['rows'],
                        !empty($pending['update_existing']),
                        static::csrfToken()
                    );
                }
            } else {
                ['message' => $message, 'error' => $error] = static::handlePost([
                    'save_extension' => fn() => ExtensionService::saveExtension($_POST),
                    'toggle_status' => fn() => PBXHelper::toggleStatus('sys_users', $_POST['user_id'] ?? 0, static::csrfToken()),
                    'remove_extension' => fn() => ExtensionService::removeExtension($_POST['user_id'] ?? 0, static::csrfToken()),
                    'sync_all_extensions' => fn() => ExtensionService::syncAll(static::csrfToken()),
                ]);
            }
        }

        $extensions = ExtensionRepository::allWithExtension();
        $sipOptions = ExtensionSipOptions::allStored();
        $callerIsAdmin = ExtensionService::callerIsAdminOrSystem();
        $canEditExtensions = hasNonReadOnlyModulePermission('extensions', 'edit');
        $adminIds = [];
        try {
            $db = getDB();
            foreach ($db->query("SELECT id FROM sys_users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
                $adminIds[(int) $aid] = true;
            }
            foreach ($db->query("SELECT DISTINCT user_id FROM sys_user_roles WHERE role_key = 'admin'")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
                $adminIds[(int) $aid] = true;
            }
        } catch (\Throwable $e) {
        }
        foreach ($extensions as &$extensionRow) {
            $extensionRow['sip_options'] = $sipOptions[(string) ($extensionRow['extension'] ?? '')] ?? [];
            $isAdminRow = isset($adminIds[(int) ($extensionRow['id'] ?? 0)]);
            $canManageRow = $canEditExtensions && (!$isAdminRow || $callerIsAdmin);
            $extensionRow['is_admin_account'] = $isAdminRow;
            $extensionRow['can_manage_row'] = $canManageRow;
            if (!$canManageRow) {
                // Never expose plaintext SIP secrets or voicemail PINs to read-only viewers
                // or to non-admin editors viewing an administrator's extension.
                $extensionRow['sip_password'] = '';
                $extensionRow['voicemail_pin'] = '';
            }
        }
        unset($extensionRow);
        $pjsip_statuses = ExtensionRepository::livePjsipStatuses();
        $permission_groups = DialPermissionService::getGroups();
        $boss_secretary_groups = BossSecretaryService::getGroups();

        $page_title = t('extensions.title');
        require_once __DIR__ . '/../internal_numbers.php';
        static::renderPage('extensions/index', [
            'extensions' => $extensions,
            'caller_is_admin' => $callerIsAdmin,
            'next_extension' => nextFreeExtension(),
            'pjsip_statuses' => $pjsip_statuses,
            'permission_groups' => $permission_groups,
            'can_assign_permission_group' => DialPermissionService::canAssignPermissionGroup(),
            'can_assign_outbound_group' => DialPermissionService::canAssignOutboundGroup(),
            'default_permission_group_id' => DialPermissionService::defaultGroupId(),
            'boss_secretary_groups' => $boss_secretary_groups,
            'import_preview' => $import_preview,
            'import_result' => $import_result,
        ], ['title' => $page_title, 'message' => $message, 'error' => $error]);
    }
}
