<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/PluginManager.php';

/**
 * /plugins and /plugins/<slug> — Official Plugin Catalog, Custom .zip Upload,
 * and Plugin Configuration Controller (admin only).
 */
class PluginsController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');
        $message = '';
        $error = '';
        $newToken = '';

        if (static::isPost()) {
            if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                $csrfValid = false;
                $error = t('plugins.err_zip_too_large', 'Plugin archive exceeds the server upload limit.');
            } elseif (!static::verifyCsrf()) {
                $error = t('common.invalid_csrf');
            } else {
                $csrf = static::csrfToken();
                $res = [];
                if (isset($_POST['enable_plugin'])) {
                    $res = PluginManager::enable(trim((string)$_POST['enable_plugin']), $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                } elseif (isset($_POST['disable_plugin'])) {
                    $res = PluginManager::disable(trim((string)$_POST['disable_plugin']), $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                } elseif (isset($_POST['toggle_status']) && isset($_POST['plugin_slug'])) {
                    $slug = trim((string)$_POST['plugin_slug']);
                    $existing = PluginManager::getPlugin($slug);
                    $res = !empty($existing['enabled'])
                        ? PluginManager::disable($slug, $csrf)
                        : PluginManager::enable($slug, $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                } elseif (isset($_POST['uninstall_plugin'])) {
                    $res = PluginManager::uninstall(trim((string)$_POST['uninstall_plugin']), $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                } elseif (isset($_POST['upload_plugin_zip']) && isset($_FILES['plugin_zip'])) {
                    $res = PluginManager::installFromZip($_FILES['plugin_zip'], $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                } elseif (isset($_POST['install_catalog_plugin'])) {
                    $res = PluginManager::installFromCatalog(trim((string)$_POST['install_catalog_plugin']), $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                } elseif (isset($_POST['update_all_catalog_plugins'])) {
                    $res = PluginManager::updateAllFromCatalog($csrf);
                    $message = (string)($res['message'] ?? '');
                    $error = (string)($res['error'] ?? '');
                } elseif (isset($_POST['community_catalog'])) {
                    $res = PluginManager::setCommunityCatalog(!empty($_POST['catalog_on']), $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                }
                PluginManager::$menuChanged = !empty($res['success'] ?? false) || !empty($res['result']['updated'] ?? []);
            }
        }

        static::renderPage('plugins/index', [
            // Every visit asks for the current catalog; the cached list is the fallback when GitHub is unreachable.
            'plugins'         => PluginManager::withCatalog(PluginManager::allPlugins(), true),
            'catalog_on'      => PluginManager::communityCatalogOn(),
            'catalog_channel' => PluginManager::catalogChannel(),
            'csrf_token'      => getCSRFToken(),
            'new_token'  => $newToken,
        ], [
            'title'   => t('plugins.title', 'Plugin Catalog & Manager'),
            'message' => $message,
            'error'   => $error,
        ]);
    }

    /**
     * Render `/plugins/<slug>` settings / custom admin view for an enabled plugin.
     */
    public static function detail(string $slug): void
    {
        static::requireRole('admin');
        $plugin = PluginManager::getPlugin($slug);
        if (!$plugin) {
            http_response_code(404);
            static::renderPage('errors/404', [], ['title' => '404']);
            return;
        }

        $message = '';
        $error = '';

        $manifests = PluginManager::discoverManifests();
        $manifest = $manifests[$slug] ?? [];
        $isServicePlugin = !empty($plugin['is_isolated']);
        $adminRoute = (string)($manifest['hooks']['admin_page']['route'] ?? '');
        if ($adminRoute !== '' && $adminRoute !== '/plugins/' . $slug && !$isServicePlugin && empty($manifest['settings_schema']) && (empty($manifest['dir']) || !is_file($manifest['dir'] . '/admin/page.php'))) {
            $safeTarget = function_exists('safeLocalRedirect') ? safeLocalRedirect($adminRoute, '/plugins') : '/plugins';
            header('Location: ' . $safeTarget);
            exit;
        }
        if (!empty($plugin['enabled']) && !empty($manifest['dir'])) {
            try {
                PluginManager::applyPluginSchema($slug, (string)$manifest['dir']);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }

        $csrfValid = true;
        $prevSidebarGroup = PluginManager::resolveAdminSidebarGroup($plugin);
        $isJsonBody = str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');
        if (static::isPost()) {
            $submittedCsrf = static::csrfToken();
            if ($isJsonBody && $submittedCsrf === '') {
                $headerCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
                if (is_string($headerCsrf) && $headerCsrf !== '') {
                    $submittedCsrf = $headerCsrf;
                } else {
                    $rawJson = file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024 + 1);
                    if (is_string($rawJson) && strlen($rawJson) <= 2 * 1024 * 1024) {
                        $decodedJson = json_decode($rawJson, true);
                        if (is_array($decodedJson) && is_string($decodedJson['csrf_token'] ?? null)) {
                            $submittedCsrf = $decodedJson['csrf_token'];
                        }
                    }
                }
            }
            if (!$isJsonBody && $_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                $csrfValid = false;
                $error = t('plugins.err_zip_too_large', 'Plugin archive exceeds the server upload limit.');
            } elseif (!verifyCSRFToken($submittedCsrf)) {
                $csrfValid = false;
                $error = t('common.invalid_csrf');
            } else {
                $csrf = $submittedCsrf;
                if (isset($_POST['save_plugin_settings'])) {
                    $res = PluginManager::savePluginSettings($slug, $_POST, $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                    $plugin = PluginManager::getPlugin($slug) ?? $plugin;
                    if (!empty($res['success']) && PluginManager::resolveAdminSidebarGroup($plugin) !== $prevSidebarGroup) {
                        PluginManager::$menuChanged = true;
                        $prevSidebarGroup = PluginManager::resolveAdminSidebarGroup($plugin);
                    }
                } elseif (isset($_POST['restart_plugin_service'])) {
                    $res = PluginManager::restartService($slug, $csrf);
                    ['message' => $message, 'error' => $error] = static::notices($res);
                }
            }
        }

        $wantsJson = $isJsonBody || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if (static::isPost() && !$csrfValid && $wantsJson) {
            static::json(['success' => false, 'error' => $error ?: t('common.invalid_csrf')], 403);
        }

        if (static::isPost() && $csrfValid && !empty($plugin['enabled']) && !empty($manifest['dir']) && is_file($manifest['dir'] . '/admin/action.php')) {
            try {
                $actionFn = require $manifest['dir'] . '/admin/action.php';
                if (is_callable($actionFn)) {
                    $actionRes = $actionFn($slug, PluginManager::getAllSettings($slug, false));
                    if (is_array($actionRes)) {
                        if (array_key_exists('json', $actionRes)) {
                            static::json((array) $actionRes['json']);
                        }
                        if (!empty($actionRes['message'])) {
                            $message = (string)$actionRes['message'];
                        }
                        if (!empty($actionRes['error'])) {
                            $error = (string)$actionRes['error'];
                        }
                    }
                }
                if ($wantsJson) {
                    static::json([
                        'success' => $error === '',
                        'message' => $message !== '' ? $message : null,
                        'error'   => $error !== '' ? $error : null,
                    ], $error !== '' ? 400 : 200);
                }
                if (PluginManager::resolveAdminSidebarGroup($plugin) !== $prevSidebarGroup) {
                    PluginManager::$menuChanged = true;
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                if ($wantsJson) {
                    static::json(['success' => false, 'error' => $error], 400);
                }
            }
        }

        $customViewPath = null;
        if (!empty($manifest['dir']) && is_file($manifest['dir'] . '/admin/page.php')) {
            $customViewPath = $manifest['dir'] . '/admin/page.php';
        }

        $serviceStatus = PluginManager::serviceStatus($slug);
        $extraJs = !empty($serviceStatus['isolated'])
            ? '<script src="' . asset('/assets/js/plugin_isolation.js') . '" defer></script>'
            : '';

        static::renderPage('plugins/detail', [
            'plugin'           => $plugin,
            'settings'         => PluginManager::getAllSettings($slug, false),
            'masked_settings'  => PluginManager::getAllSettings($slug, true),
            'custom_view_path' => $customViewPath,
            'service_status'   => $serviceStatus,
            'csrf_token'       => getCSRFToken(),
        ], [
            'title'    => $plugin['name'],
            'message'  => $message,
            'error'    => $error,
            'extra_js' => $extraJs,
        ]);
    }

    /**
     * /apps/<slug>: a plugin's page for signed-in users (`user_page` hook). On POST, after the
     * CSRF check, `user/action.php` runs as fn(string $slug, array $settings, array $user): array;
     * ['json' => ...] answers a script, ['message' => ...] or ['error' => ...] a form.
     */
    public static function userPage(string $slug): void
    {
        static::requireLogin();
        $user = (array) getCurrentUser();
        $dir = PluginManager::userPageDir($slug, $user);
        if ($dir === null) {
            http_response_code(404);
            static::renderPage('errors/404', [], ['title' => '404']);
            return;
        }
        if (!static::isPost() && ($_GET['summary'] ?? '') === '1') {
            // The plugin's card on Call Center → Operator (PluginManager::operatorSummary()).
            try {
                $summary = PluginManager::operatorSummary($slug, $user);
            } catch (\Throwable $e) {
                error_log("plugin {$slug} user/summary.php: " . $e->getMessage());
                $summary = null;
            }
            if ($summary === null) {
                static::json(['success' => false], 404);
            }
            static::json(['success' => true] + $summary);
        }
        $settings = PluginManager::getAllSettings($slug, false);
        $message = $error = '';
        if (static::isPost() && is_file($dir . '/user/action.php')) {
            $csrfOk = static::verifyCsrf();
            $res = ['error' => t('common.invalid_csrf')];
            if ($csrfOk) {
                try {
                    $fn = require $dir . '/user/action.php';
                    $res = is_callable($fn) ? (array) $fn($slug, $settings, $user) : [];
                } catch (\Throwable $e) {
                    $res = ['error' => $e->getMessage()];
                }
            }
            if (array_key_exists('json', $res)) {
                static::json((array) $res['json']);
            }
            if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                // A script asked and the action gave no JSON (a refused token, an error): answer in JSON too.
                static::json(
                    ['success' => !isset($res['error']), 'error' => $res['error'] ?? null, 'message' => $res['message'] ?? null],
                    $csrfOk ? 200 : 403
                );
            }
            $message = (string) ($res['message'] ?? '');
            $error = (string) ($res['error'] ?? '');
        }
        $plugin = PluginManager::getPlugin($slug);
        $userPageTitle = PluginManager::localizeText(
            $slug,
            'user_page.label',
            is_array($plugin['hooks']['user_page']['label_i18n'] ?? null) ? $plugin['hooks']['user_page']['label_i18n'] : null,
            (string) ($plugin['hooks']['user_page']['label'] ?? $plugin['name'] ?? $slug)
        );
        static::renderPage('plugins/user_page', [
            'page_path'  => $dir . '/user/page.php',
            'slug'       => $slug,
            'settings'   => $settings,
            'user'       => $user,
            'csrf_token' => getCSRFToken(),
        ], [
            'title'   => $userPageTitle,
            'message' => $message,
            'error'   => $error,
        ]);
    }
}
