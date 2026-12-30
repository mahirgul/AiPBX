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
        requireLogin();
        // Roles granted only 'fax_settings' (Fax Units) may still open the unified page on its Units tab.
        if (!hasModulePermission('fax_mail_settings', 'access') && hasModulePermission('fax_settings', 'access')) {
            $_SERVER['PHP_SELF'] = '/fax_settings.php';
        }
        static::requireRole('admin');
        static::renderUnified('units');
    }

    protected static function renderUnified(string $defaultTab = 'units'): void
    {
        $canFullFaxSettings = hasModulePermission('fax_mail_settings', 'access');
        $canUnitsOnly = !$canFullFaxSettings && hasModulePermission('fax_settings', 'access');
        $allowedTabs = $canUnitsOnly ? ['units'] : self::TABS;

        $postHandlers = [
            'save_did' => fn() => FaxSettingsService::saveAccount($_POST),
            'toggle_status' => fn() => FaxSettingsService::toggleAccount($_POST),
            'delete_did' => fn() => FaxSettingsService::deleteAccount($_POST),
        ];
        if (!$canUnitsOnly) {
            $postHandlers += [
                'save_fax_cover' => fn() => FaxCoverService::saveSettings($_POST),
                'save_shared_cover_template' => fn() => FaxCoverService::saveSharedTemplate($_POST),
                'delete_shared_cover_template' => fn() => FaxCoverService::deleteSharedTemplate($_POST),
                'save_fax_email_settings' => fn() => FaxMailSettingsService::saveSettings($_POST),
            ];
        }
        $notices = static::handlePost($postHandlers);

        $postTab = trim((string) ($_POST['_tab'] ?? ''));
        if ($postTab === '' && static::isPost()) {
            if (isset($_POST['save_did']) || isset($_POST['toggle_status']) || isset($_POST['delete_did'])) {
                $postTab = 'units';
            } elseif (isset($_POST['save_fax_cover']) || isset($_POST['save_shared_cover_template']) || isset($_POST['delete_shared_cover_template'])) {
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
            'can_full_fax_settings' => !$canUnitsOnly,
            'accounts' => FaxSettingsService::accounts(),
            'permissionGroups' => DialPermissionService::getGroups(),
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
