<?php
require_once __DIR__ . '/../services/FaxInboxService.php';

/**
 * Inbound Fax page (/fax-inbox).
 * Renders templates/views/fax_inbox/index.php.
 * Logic: FaxInboxRepository, FaxInboxService.
 * POST actions: delete_fax.
 * Access by role module (getModuleKeyForPage() in auth.php, Admin → Roles).
 */
class FaxInboxController extends BaseController
{
    public static function index(): void
    {
        // The session first: hasModulePermission() only reads the roles kept in it, and the POST
        // actions below run before renderPage() would check it (a signed-out, disabled or
        // demoted account could still send, delete or resend one fax).
        static::requireLogin();
        // A role an administrator made for fax users opens these pages too.
        if (!hasModulePermission('fax_inbox', 'access')) {
            static::requireRole(['admin', 'fax_user']);
        }

        $user_role = userEffectiveRole();
        $user_id = intval($_SESSION['user_id'] ?? 0);
        $cur_user = getCurrentUser();
        $user_ext = (string) ($cur_user['extension'] ?? ($_SESSION['extension'] ?? ''));

        $search = trim($_GET['search'] ?? '');
        $date_from = trim($_GET['date_from'] ?? '');
        $date_to = trim($_GET['date_to'] ?? '');

        $notices = static::handlePost([
            'delete_fax' => fn() => hasModulePermission('fax_inbox', 'delete')
                ? FaxInboxService::deleteFax($_POST['fax_id'] ?? 0, static::csrfToken(), $user_role, $user_ext, $user_id)
                : ['success' => false, 'error' => t('fax.err_no_delete')],
        ]);

        $page = max(1, intval($_GET['page'] ?? 1));
        $per_page = View::pageSize(50);
        $offset = ($page - 1) * $per_page;

        $result = FaxInboxRepository::search($user_role, $user_ext, $search, $date_from, $date_to, $per_page, $offset, $user_id);

        $page_title = t('fax_inbox.title');
        static::renderPage('fax_inbox/index', [
            'search' => $search,
            'date_from' => $date_from,
            'date_to' => $date_to,
            'page' => $page,
            'page_size' => $per_page,
            'total_rows' => $result['total_count'],
            'total_count' => $result['total_count'],
            'total_pages' => $result['total_pages'],
            'faxes' => $result['faxes'],
        ], ['title' => $page_title] + $notices);
    }
}
