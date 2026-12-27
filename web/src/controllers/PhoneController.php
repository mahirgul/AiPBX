<?php
require_once __DIR__ . '/../services/PhoneRegionService.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/PhoneProvisionService.php';
require_once __DIR__ . '/../services/PhonebookService.php';
require_once __DIR__ . '/../services/NetworkServicesService.php';
require_once __DIR__ . '/../services/PhoneDiscoveryService.php';
require_once __DIR__ . '/../services/PhoneLocaleService.php';
require_once __DIR__ . '/../services/PhoneWallpaperService.php';

/** PBX → Phones: phone list, waiting phones, phones found on the network, provisioning settings. */
class PhoneController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        // The wallpaper's preview in the page: the provisioning URL only answers the phone networks.
        if (!static::isPost() && ($_GET['wallpaper'] ?? '') === 'preview') {
            $path = PhoneWallpaperService::previewPath();
            if ($path === null) {
                http_response_code(404);
                exit;
            }
            header('Content-Type: image/jpeg');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            header('Content-Length: ' . (string) filesize($path));
            readfile($path);
            exit;
        }

        // In-page request: the web admin password of one phone (not printed in the page).
        if (static::isPost() && ($_POST['action'] ?? '') === 'admin_password') {
            static::requireAjaxAccess('phones', 'edit', t('auth.no_edit_module'), t('common.invalid_csrf'));
            $phone = PhoneProvisionService::getPhone((int) ($_POST['phone_id'] ?? 0));
            if ($phone !== null) {
                writeAuditLog('phones', 'phone', (int) $phone['id'], PhoneModels::formatMac((string) $phone['mac']), 'show_password', $_SESSION['user_id'] ?? null);
            }
            static::json($phone === null
                ? ['success' => false, 'message' => t('phones.err_not_found')]
                : ['success' => true, 'password' => PhoneProvisionService::adminPassword($phone)]);
        }

        // In-page request: the file(s) the phone gets now, passwords hidden unless asked for.
        if (static::isPost() && ($_POST['action'] ?? '') === 'preview') {
            $reveal = !empty($_POST['reveal']);
            static::requireAjaxAccess('phones', $reveal ? 'edit' : 'view', t('auth.no_edit_module'), t('common.invalid_csrf'));
            $phone = PhoneProvisionService::getPhone((int) ($_POST['phone_id'] ?? 0));
            if ($phone === null) {
                static::json(['success' => false, 'message' => t('phones.err_not_found')]);
            }
            if ($reveal) {
                writeAuditLog('phones', 'phone', (int) $phone['id'], PhoneModels::formatMac((string) $phone['mac']), 'show_file_passwords', $_SESSION['user_id'] ?? null);
            }
            $files = PhoneProvisionService::previewFiles($phone, $reveal);
            static::json($files === null
                ? ['success' => false, 'message' => t('phones.preview_unassigned')]
                : ['success' => true, 'files' => $files, 'revealed' => $reveal]);
        }

        $csrf = static::csrfToken();
        $notices = static::handlePost([
            'save_phone' => fn() => PhoneProvisionService::savePhone($_POST),
            'delete_phone' => fn() => PhoneProvisionService::deletePhone((int) ($_POST['phone_id'] ?? 0), $csrf),
            'regenerate_token' => fn() => PhoneProvisionService::regenerateToken((int) ($_POST['phone_id'] ?? 0), $csrf),
            'resync_phone' => fn() => PhoneProvisionService::resync((int) ($_POST['phone_id'] ?? 0), false, $csrf),
            'reboot_phone' => fn() => PhoneProvisionService::resync((int) ($_POST['phone_id'] ?? 0), true, $csrf),
            'assign_waiting' => fn() => PhoneProvisionService::assignWaiting(
                (int) ($_POST['waiting_id'] ?? 0),
                (string) ($_POST['model'] ?? ''),
                (int) ($_POST['user_id'] ?? 0),
                $csrf
            ),
            'delete_waiting' => fn() => PhoneProvisionService::deleteWaiting((int) ($_POST['waiting_id'] ?? 0), $csrf),
            'import_csv' => fn() => PhoneProvisionService::importCsvAction(self::uploadedCsv(), $csrf),
            'save_settings' => fn() => PhoneProvisionService::saveSettings($_POST),
            'save_model_settings' => fn() => PhoneModelSettingsService::save($_POST),
            'upload_locales' => static function () use ($csrf): array {
                $oversized = false;
                return PhoneLocaleService::installAction(self::uploadedLocaleFiles($oversized), $csrf, $oversized);
            },
            'delete_locale' => fn() => PhoneLocaleService::deleteAction((string) ($_POST['file'] ?? ''), $csrf),
            'upload_wallpaper' => static function () use ($csrf): array {
                $oversized = false;
                return PhoneWallpaperService::uploadAction(self::uploadedWallpaper($oversized), $oversized, $csrf);
            },
            'remove_wallpaper' => fn() => PhoneWallpaperService::removeAction($csrf),
            // The discovery switches are their own form (their own modal): they
            // are read by a different service and a different process.
            'save_discovery_settings' => fn() => PhoneDiscoveryService::saveSettingsAction($_POST, $csrf),
            'approve_discovery' => fn() => PhoneDiscoveryService::approve(
                (int) ($_POST['discovery_id'] ?? 0),
                (string) ($_POST['model'] ?? ''),
                (int) ($_POST['user_id'] ?? 0),
                $csrf
            ),
            'ignore_discovery' => fn() => PhoneDiscoveryService::ignore((int) ($_POST['discovery_id'] ?? 0), $csrf),
            'restore_discovery' => fn() => PhoneDiscoveryService::restore((int) ($_POST['discovery_id'] ?? 0), $csrf),
            'delete_discovery' => fn() => PhoneDiscoveryService::delete((int) ($_POST['discovery_id'] ?? 0), $csrf),
        ]);

        // Phones that got an address from AiPBX's DHCP (Network services) wait here too.
        NetworkServicesService::syncLeasesToWaiting();

        $phones = PhoneProvisionService::listPhones();
        foreach ($phones as &$p) {
            $tpl = PhoneTemplates::forModel($p['model']);
            $file = $tpl ? $tpl->urlFile((string) $p['mac']) : '';
            $p['url'] = PhoneProvisionService::provisioningUrl($p) . $file;
            $https = PhoneProvisionService::httpsProvisioningUrl($p);
            $p['url_https'] = $https !== null ? $https . $file : '';
            $p['device_file'] = $tpl ? $tpl->deviceFile($p['mac']) : '';
            $p['can_reboot'] = $tpl !== null && $tpl->notifyReboot() !== '';
            unset($p['admin_password'], $p['token']);
        }
        unset($p);

        $settings = PhoneProvisionService::settings();
        static::renderPage('phones/index', [
            'phones' => $phones,
            'waiting' => PhoneProvisionService::listWaiting(),
            'users' => PhoneProvisionService::assignableUsers(),
            'settings' => $settings,
            'phonebookLdapOn' => PhonebookService::ldapSettings()['enabled'],
            'sipTransports' => TransportService::sipChoices(true, (string) ($settings['provision_transport'] ?? 'udp')),
            'regions' => PhoneRegionService::all(),
            'defaultRegion' => PhoneRegionService::defaultId(),
            'extraModels' => PhoneModelSettingsService::supportedModels(),
            'extraTexts' => PhoneModelSettingsService::all(),
            'localeFiles' => PhoneLocaleService::installed(),
            'wallpaper' => CiscoMppWallpaper::current(),
            'uploadLimit' => (string) ini_get('upload_max_filesize'),
            // Phones the discovery engine (cron, every 5 minutes) found on the
            // network, plus the switches that decide what may happen to them.
            'discovered' => PhoneDiscoveryService::listDiscovered(),
            'discoverySummary' => PhoneDiscoveryService::summary(),
            'discovery' => PhoneDiscoveryService::settings(),
            'discoveryPoolFree' => PhoneDiscoveryService::poolFree(),
            'discoveryEngine' => PhoneDiscoveryService::engineStatus(),
            'macBaseUrl' => portalBaseUrl() . '/provision/',
        ], ['title' => t('phones.title')] + $notices);
    }

    /**
     * The files of the language upload form: their own name and where PHP stored them.
     *
     * @return list<array{name: string, path: string}>
     */
    private static function uploadedLocaleFiles(bool &$hadOversized = false): array
    {
        $hadOversized = false;
        $f = $_FILES['locale_files'] ?? null;
        if (!is_array($f) || !is_array($f['name'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($f['name'] as $i => $name) {
            $err = (int) ($f['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $hadOversized = true;
                continue;
            }
            $tmp = (string) ($f['tmp_name'][$i] ?? '');
            if ($err === UPLOAD_ERR_OK && $tmp !== '' && is_uploaded_file($tmp)) {
                $out[] = ['name' => (string) $name, 'path' => $tmp];
            }
        }
        return $out;
    }

    /** Where PHP stored the uploaded wallpaper, or null. */
    private static function uploadedWallpaper(bool &$hadOversized = false): ?string
    {
        $f = $_FILES['wallpaper'] ?? null;
        $err = is_array($f) ? (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $hadOversized = $err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE;
        $tmp = is_array($f) ? (string) ($f['tmp_name'] ?? '') : '';
        return $err === UPLOAD_ERR_OK && $tmp !== '' && is_uploaded_file($tmp) ? $tmp : null;
    }

    /** CSV from the uploaded file, or from the text area. */
    private static function uploadedCsv(): string
    {
        $f = $_FILES['csv_file'] ?? null;
        if (is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])
            && ($f['size'] ?? 0) <= 1024 * 1024) {
            return (string) file_get_contents($f['tmp_name']);
        }
        return (string) ($_POST['csv_text'] ?? '');
    }
}
