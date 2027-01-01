<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/FaxMailSettingsService.php';
require_once __DIR__ . '/../services/FaxSettingsService.php';
require_once __DIR__ . '/../services/FaxCoverService.php';

/**
 * Unified Fax Settings page (/fax-mail-settings, /fax-settings).
 * Renders templates/views/fax_mail_settings/index.php with 4 tabs:
 * Fax Units, Fax Cover Page (global + shared templates), E-Mail, and Device.
 * Admins only.
 */
class FaxMailSettingsController extends BaseController
{
    public const TABS = ['units', 'cover', 'email', 'device'];

    public static function index(): void
    {
        static::renderUnified('units');
    }

    protected static function renderUnified(string $defaultTab = 'units'): void
    {
        requireLogin();
        $canViewFull = hasModulePermission('fax_mail_settings', 'access');
        $canViewUnits = hasModulePermission('fax_settings', 'access') || $canViewFull;
        if (!$canViewUnits) {
            static::requireRole('admin');
        }

        $canEditUnits = hasNonReadOnlyModulePermission('fax_settings', 'edit') || hasNonReadOnlyModulePermission('fax_mail_settings', 'edit');
        $canDeleteUnits = hasNonReadOnlyModulePermission('fax_settings', 'delete') || hasNonReadOnlyModulePermission('fax_mail_settings', 'delete');
        $canEditFull = hasNonReadOnlyModulePermission('fax_mail_settings', 'edit');
        $canDeleteFull = hasNonReadOnlyModulePermission('fax_mail_settings', 'delete');
        $allowedTabs = $canViewFull ? self::TABS : ['units'];

        // Cover-only preview from the Fax Cover Page tab (works even without fax_send access).
        if (static::isPost() && !empty($_POST['cover_preview'])) {
            if (!$canViewFull) {
                http_response_code(403);
                $notices = ['message' => '', 'error' => t('auth.no_edit_module')];
            } elseif (!static::verifyCsrf()) {
                $notices = ['message' => '', 'error' => t('common.invalid_csrf')];
            } else {
                $userId = (int) ($_SESSION['user_id'] ?? 0);
                $curUser = getCurrentUser();
                $userExt = (string) ($curUser['extension'] ?? ($_SESSION['extension'] ?? ''));
                $preview = FaxSendService::buildPreview($_POST, $_FILES, $userId, $userExt, (string) userEffectiveRole(), true);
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
        } else {
            $deny = static function (): array {
                http_response_code(403);
                return ['error' => t('auth.no_edit_module')];
            };
            $notices = static::handlePost([
                'save_did' => static fn () => $canEditUnits ? FaxSettingsService::saveAccount($_POST) : $deny(),
                'toggle_status' => static fn () => $canEditUnits ? FaxSettingsService::toggleAccount($_POST) : $deny(),
                'delete_did' => static fn () => $canDeleteUnits ? FaxSettingsService::deleteAccount($_POST) : $deny(),
                'save_fax_cover' => static fn () => $canEditFull ? FaxCoverService::saveSettings($_POST) : $deny(),
                'save_shared_cover_template' => static fn () => $canEditFull ? FaxCoverService::saveSharedTemplate($_POST) : $deny(),
                'delete_shared_cover_template' => static fn () => $canDeleteFull ? FaxCoverService::deleteSharedTemplate($_POST) : $deny(),
                'save_fax_email_settings' => static fn () => $canEditFull ? FaxMailSettingsService::saveSettings($_POST) : $deny(),
            ]);
        }

        $postTab = trim((string) ($_POST['_tab'] ?? ''));
        if ($postTab === '' && static::isPost()) {
            if (isset($_POST['save_did']) || isset($_POST['toggle_status']) || isset($_POST['delete_did'])) {
                $postTab = 'units';
            } elseif (isset($_POST['save_fax_cover']) || isset($_POST['save_shared_cover_template']) || isset($_POST['delete_shared_cover_template']) || isset($_POST['cover_preview'])) {
                $postTab = 'cover';
            } elseif (isset($_POST['save_fax_email_settings'])) {
                $sec = trim((string) ($_POST['_section'] ?? ''));
                $postTab = $sec === 'device' ? 'device' : 'email';
            }
        }
        $reqTab = $postTab !== '' ? $postTab : trim((string) ($_GET['tab'] ?? $defaultTab));
        $active_tab = in_array($reqTab, $allowedTabs, true) ? $reqTab : $allowedTabs[0];

        $sys_settings = FaxMailSettingsRepository::allSettings();

        $page_title = t('fax_mail_settings.title');
        static::renderPage('fax_mail_settings/index', [
            'active_tab' => $active_tab,
            'can_full_fax_settings' => $canViewFull,
            'can_edit_units' => $canEditUnits,
            'can_delete_units' => $canDeleteUnits,
            'can_edit_full' => $canEditFull,
            'can_delete_full' => $canDeleteFull,
            'accounts' => FaxSettingsService::accounts(),
            'permissionGroups' => DialPermissionService::getGroups(),
            'can_assign_permission_group' => DialPermissionService::canAssignPermissionGroup(),
            'can_assign_outbound_group' => DialPermissionService::canAssignOutboundGroup(),
            'can_assign_fax_role' => FaxSettingsService::canAssignCustomRole(),
            'default_permission_group_id' => DialPermissionService::defaultGroupId(),
            'faxRoles' => FaxSettingsService::faxRoles(),
            'linkableUsers' => FaxSettingsService::linkableUsers(),
            'cover' => FaxCoverService::settings(),
            'coverLogoFound' => FaxCoverService::logoPath() !== null,
            'sharedCoverTemplates' => FaxCoverService::sharedTemplates(),
            'fax_from_addr' => $sys_settings['fax_email_from_address'] ?? 'fax@example.com',
            'fax_from_name' => $sys_settings['fax_email_from_name'] ?? 'AI PBX Fax System',
            'fax_rx_enabled' => $sys_settings['fax_email_rx_enabled'] ?? 'yes',
            'fax_rx_attach' => $sys_settings['fax_email_rx_attach_pdf'] ?? 'yes',
            'fax_tx_enabled' => $sys_settings['fax_email_tx_enabled'] ?? 'yes',
            'fax_retention' => $sys_settings['fax_retention_days'] ?? '60',
            'fax_header_info' => $sys_settings['fax_header_info'] ?? 'AI PBX Fax Server',
            'fax_station_id' => $sys_settings['fax_local_station_id'] ?? 'AiPBX',
            'fax_max_retries' => $sys_settings['fax_max_retries'] ?? '3',
            'fax_retry_time' => $sys_settings['fax_retry_time'] ?? '60',
            'fax_wait_time' => $sys_settings['fax_wait_time'] ?? '30',
            'fax_send_limit_per_hour' => $sys_settings['fax_send_limit_per_hour'] ?? (string) FaxSendService::DEFAULT_LIMIT_PER_HOUR,
        ], ['title' => $page_title] + $notices);
    }
}
