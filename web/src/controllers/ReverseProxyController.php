<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/ReverseProxyService.php';
require_once __DIR__ . '/../services/NetworkSettingsService.php';

/**
 * Controller for /reverse-proxy — Reverse Proxy configuration, client IP detection,
 * live proxy config generator, and dynamic upstream firewall & NAT port matrix.
 */
class ReverseProxyController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $message = '';
        $error = '';

        if (static::isPost()) {
            if (!static::verifyCsrf()) {
                $error = t('common.invalid_csrf');
            } else {
                $action = (string) ($_POST['action'] ?? '');
                if ($action === 'save_settings') {
                    $userId = $_SESSION['user_id'] ?? null;
                    $input = [
                        'enabled' => !empty($_POST['proxy_enabled']),
                        'trusted_proxies' => (string) ($_POST['proxy_trusted_proxies'] ?? ''),
                        'tls_termination' => (string) ($_POST['proxy_tls_termination'] ?? 'edge'),
                        'external_fqdn' => (string) ($_POST['proxy_external_fqdn'] ?? ''),
                        'external_port' => (int) ($_POST['proxy_external_port'] ?? 443),
                        'proxy_type' => (string) ($_POST['proxy_type'] ?? 'nginx'),
                    ];
                    if (array_key_exists('proxy_portal_port', $_POST)) {
                        $input['portal_port'] = (int) $_POST['proxy_portal_port'];
                    }
                    $res = ReverseProxyService::saveSettings($input, $userId);

                    if ($res['success']) {
                        $message = t('reverse_proxy.msg_saved_ok');
                    } else {
                        $error = $res['error'] ?? t('reverse_proxy.err_save_failed');
                    }
                }

            }
        }

        $settings = ReverseProxyService::getSettings();
        $ports = ReverseProxyService::portsMatrix((int) $settings['portal_port']);
        $diagnostics = ReverseProxyService::inspectCurrentRequest($_SERVER);

        // System primary LAN IP for backend config generation
        $sysInfo = NetworkSettingsService::system();
        $primaryIp = $sysInfo['primary'] ?: '127.0.0.1';

        static::renderPage('reverse_proxy/index', [
            'settings' => $settings,
            'ports' => $ports,
            'diagnostics' => $diagnostics,
            'primary_ip' => $primaryIp,
            'csrf_token' => getCSRFToken(),
        ], [
            'title' => t('reverse_proxy.title'),
            'message' => $message,
            'error' => $error,
        ]);
    }
}
