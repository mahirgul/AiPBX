<?php
require_once __DIR__ . '/../repositories/FaxInboxRepository.php';
require_once __DIR__ . '/../repositories/FaxSettingsRepository.php';
require_once __DIR__ . '/../services/FaxSendService.php';

class FaxSendController extends BaseController
{
    public static function index(): void
    {
        // The session first: hasModulePermission() only reads the roles kept in it, and the POST
        // actions below run before renderPage() would check it (a signed-out, disabled or
        // demoted account could still send, delete or resend one fax).
        static::requireLogin();
        // A role an administrator made for fax users opens these pages too.
        if (!hasModulePermission('fax_send', 'access')) {
            static::requireRole(['admin', 'fax_user']);
        }

        $user_id = (int) ($_SESSION['user_id'] ?? 0);
        $cur_user = getCurrentUser();
        $user_ext = (string) ($cur_user['extension'] ?? ($_SESSION['extension'] ?? ''));
        $user_role = userEffectiveRole();
        $canEdit = hasModulePermission('fax_send', 'edit') && (array_diff(userRoles(), ['read_only_admin']) !== []);
        $canDelete = hasModulePermission('fax_send', 'delete') && (array_diff(userRoles(), ['read_only_admin']) !== []);

        $notices = null;
        if (static::isPost() && !empty($_POST['cover_preview'])) {
            if (!static::verifyCsrf()) {
                $notices = ['message' => '', 'error' => t('common.invalid_csrf')];
            } else {
                $preview = FaxSendService::buildPreview($_POST, $_FILES, $user_id, $user_ext, (string) $user_role);
                if (!empty($preview['success'])) {
                    header('Content-Type: ' . $preview['content_type']);
                    header('Content-Disposition: inline; filename="' . $preview['filename'] . '"');
                    header('X-Content-Type-Options: nosniff');
                    header('Cache-Control: private, no-store');
                    header('Content-Length: ' . strlen($preview['bytes']));
                    echo $preview['bytes'];
                    exit;
                }
                http_response_code(422);
                $notices = ['message' => '', 'error' => $preview['error'] !== '' ? $preview['error'] : t('fax_cover.err_read')];
            }
        } elseif (static::isPost()) {
            if (!empty($_POST['save_cover_template'])) {
                $notices = $canEdit
                    ? static::notices(FaxCoverService::saveTemplate($_POST, $user_id))
                    : ['message' => '', 'error' => t('api.err_no_permission')];
            } elseif (!empty($_POST['delete_cover_template'])) {
                $notices = ($canEdit || $canDelete)
                    ? static::notices(FaxCoverService::deleteTemplate($_POST, $user_id))
                    : ['message' => '', 'error' => t('api.err_no_permission')];
            } else {
                $notices = $canEdit
                    ? static::notices(FaxSendService::sendFax($_POST, $_FILES, $user_id, $user_ext))
                    : ['message' => '', 'error' => t('api.err_no_permission')];
            }
        }
        $notices ??= ['message' => '', 'error' => ''];

        $csrf_token = getCSRFToken();

        // A dropdown so the admin can send ON BEHALF of a fax unit instead of
        // their own SIP extension (e.g. 19000) — queried only for admin; a
        // regular fax user always uses their own extension anyway (2026-08-31,
        // user request).
        $fax_users = ($user_role === 'admin') ? FaxSettingsRepository::faxNumbersForDropdown() : [];
        // A fax user with several numbers chooses which one to send from.
        $own_numbers = ($user_role === 'admin') ? [] : FaxInboxRepository::sendableNumbers((int) ($_SESSION['user_id'] ?? 0));
        $sendableNumbers = $user_role === 'admin'
            ? array_values(array_filter(array_merge(array_column($fax_users, 'extension'), [$user_ext])))
            : $own_numbers;
        $unit_covers = FaxCoverService::unitCoverMap($sendableNumbers);
        $default_sender = $user_role === 'admin'
            ? (!empty($fax_users) ? '' : $user_ext)
            : (in_array($user_ext, $own_numbers, true) ? $user_ext : ($own_numbers[0] ?? ''));
        $globalCover = FaxCoverService::settings();
        $initial_cover_policy = $default_sender !== '' && isset($unit_covers[$default_sender])
            ? $unit_covers[$default_sender]
            : ['mode' => $globalCover['mode'], 'template_id' => 0];

        $page_title = t('fax_send.title');
        static::renderPage('fax_send/index', [
            'user_ext' => $user_ext,
            'user_role' => $user_role,
            'fax_users' => $fax_users,
            'own_numbers' => $own_numbers,
            'shared_templates' => FaxCoverService::sharedTemplates(),
            'unit_covers' => $unit_covers,
            'initial_cover_policy' => $initial_cover_policy,
            'csrf_token' => $csrf_token,
            'cover' => $globalCover,
        ], ['title' => $page_title] + $notices);
    }
}
