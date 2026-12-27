<?php
require_once __DIR__ . '/../services/BucketFiles.php';
require_once __DIR__ . '/../services/FaxSentService.php';

/**
 * Outbound Fax page (/fax-sent).
 * Renders templates/views/fax_sent/index.php.
 * Logic: FaxSentRepository, FaxSentService.
 * POST actions: delete_sent_fax, resend_sent_fax.
 * Access by role module (getModuleKeyForPage() in auth.php, Admin → Roles).
 */
class FaxSentController extends BaseController
{
    public static function index(): void
    {
        // The session first: hasModulePermission() only reads the roles kept in it, and the POST
        // actions below run before renderPage() would check it (a signed-out, disabled or
        // demoted account could still send, delete or resend one fax).
        static::requireLogin();
        // A role an administrator made for fax users opens these pages too.
        if (!hasModulePermission('fax_sent', 'access')) {
            static::requireRole(['admin', 'fax_user']);
        }

        $user_id = $_SESSION['user_id'];
        $user_role = userEffectiveRole();

        $notices = static::handlePost([
            'delete_sent_fax' => fn() => hasModulePermission('fax_sent', 'delete')
                ? FaxSentService::deleteSentFax($_POST['fax_id'] ?? 0, static::csrfToken(), $user_role, $user_id)
                : ['success' => false, 'error' => t('fax.err_no_delete')],
            'resend_sent_fax' => fn() => hasModulePermission('fax_sent', 'edit')
                ? FaxSentService::resendFax($_POST['fax_id'] ?? 0, static::csrfToken(), $user_role, $user_id)
                : ['success' => false, 'error' => t('fax.err_no_resend')],
        ]);

        $sent_faxes = FaxSentRepository::listForUser($user_role, $user_id);

        $page_title = t('fax_sent.title');
        static::renderPage('fax_sent/index', [
            'sent_faxes' => $sent_faxes,
        ], ['title' => $page_title] + $notices);
    }
}
