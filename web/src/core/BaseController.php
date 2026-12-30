<?php
/**
 * Shared controller helpers: access checks, CSRF verification, view
 * rendering, redirects and POST action dispatch. It WRAPS the existing
 * requireRole()/requireModulePermission()/verifyCSRFToken() functions in
 * auth.php instead of reimplementing them — the RBAC/CSRF logic stays there.
 *
 * Used through static methods, never instantiated, to match the rest of the
 * project (see BaseRepository).
 */
abstract class BaseController
{
    protected static function requireModule(string $moduleKey, string $action = 'view'): void
    {
        requireModulePermission($moduleKey, $action);
    }

    protected static function requireRole($allowedRoles): void
    {
        requireRole($allowedRoles);
    }

    protected static function requireLogin(): void
    {
        requireLogin();
    }

    protected static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    protected static function verifyCsrf(): bool
    {
        return verifyCSRFToken(static::csrfToken());
    }

    /** CSRF token submitted with the current form (empty when missing). */
    protected static function csrfToken(): string
    {
        $token = $_POST['csrf_token'] ?? '';
        return is_string($token) ? $token : '';
    }

    /**
     * Runs the action whose submit-button name is present in $_POST (checked
     * in array order) and turns its service result into layout notices.
     * Non-POST requests and unknown buttons produce no notice.
     *
     * @param array<string, callable(): array> $actions POST field => action returning a service result
     * @return array{message: string, error: string}
     */
    protected static function handlePost(array $actions): array
    {
        if (static::isPost()) {
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                $limit = (string) ini_get('post_max_size');
                error_log(sprintf(
                    '[AI PBX Web] POST body dropped (CONTENT_LENGTH=%d exceeds post_max_size=%s) on %s',
                    (int) ($_SERVER['CONTENT_LENGTH'] ?? 0),
                    $limit,
                    (string) ($_SERVER['REQUEST_URI'] ?? '')
                ));
                return ['message' => '', 'error' => sprintf(t('srv_sound.err_too_big'), $limit)];
            }
            foreach ($actions as $field => $action) {
                if (isset($_POST[$field])) {
                    if (isset($_SESSION['user_id'], $_SESSION['user_role'])
                        && function_exists('hasModulePermission')
                        && function_exists('getModuleKeyForPage')
                        && !empty($_SERVER['PHP_SELF'])
                        && str_ends_with((string) $_SERVER['PHP_SELF'], '.php')) {
                        $module = getModuleKeyForPage();
                        if ($module !== '' && !in_array($module, ['security', 'login', 'login_2fa', 'force_reset', 'reset_password', 'forgot_password', 'mobile_login', 'plugin_apps', 'logout'], true)) {
                            $isDeleteField = str_starts_with($field, 'delete_')
                                || str_starts_with($field, 'remove_')
                                || str_starts_with($field, 'cancel_')
                                || $field === 'delete';
                            $requiredAction = $isDeleteField ? 'delete' : 'edit';
                            $moduleConfigured = hasModulePermission($module, 'access') || (userRoles() === ['read_only_admin']);
                            if ($moduleConfigured && !hasModulePermission($module, $requiredAction)) {
                                return [
                                    'message' => '',
                                    'error' => t($isDeleteField ? 'auth.no_delete_module' : 'auth.no_edit_module'),
                                ];
                            }
                        }
                    }
                    return static::notices($action());
                }
            }
        }
        return ['message' => '', 'error' => ''];
    }

    /**
     * Maps a service result (['success' => bool, 'message' | 'error' => string])
     * to the layout's message/error notices.
     *
     * @return array{message: string, error: string}
     */
    protected static function notices(array $res): array
    {
        return !empty($res['success'])
            ? ['message' => (string) ($res['message'] ?? ''), 'error' => '']
            : ['message' => '', 'error' => (string) ($res['error'] ?? '')];
    }

    /** Sends a JSON response and ends the request. */
    protected static function json(array $payload, int $httpCode = 200): never
    {
        http_response_code($httpCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /**
     * Guard for in-page AJAX actions: answers with a JSON error and ends the
     * request unless the user has $permission on $moduleKey and sent a valid
     * CSRF token (form field or X-CSRF-Token header).
     */
    protected static function requireAjaxAccess(string $moduleKey, string $permission, string $deniedMessage, string $csrfMessage): void
    {
        if (!hasModulePermission($moduleKey, $permission)) {
            static::json(['success' => false, 'message' => $deniedMessage], 403);
        }
        if (!verifyCSRFToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            static::json(['success' => false, 'message' => $csrfMessage], 403);
        }
    }

    protected static function render(string $view, array $data = []): void
    {
        View::render($view, $data);
    }

    /**
     * Renders a view inside the shared application layout (head, sidebar,
     * topbar, footer). Every page that needs a session uses this.
     *
     * The session and module permission checks live here, and layout
     * variables are passed explicitly through $page; message/error/warning/
     * info are shown by the footer as notifications, so views must not
     * print them again.
     *
     * @param array{title?: string, message?: string, error?: string, warning?: string, info?: string, extra_js?: string} $page
     */
    protected static function renderPage(string $view, array $data = [], array $page = []): void
    {
        require_once dirname(__DIR__, 2) . '/auth.php';
        require_once dirname(__DIR__) . '/ui_helpers.php';
        emitSecurityHeaders(false);
        // Second line of defence: on top of the controller's own
        // requireRole/requireModule check, the page's module permission
        // (RBAC matrix).
        requireLogin();
        $module = getModuleKeyForPage();
        if ($module === 'plugin_apps' || $module === 'security') {
            // plugin_apps: every signed-in user may reach /apps/<slug>; the plugin's user/visible.php decides.
            // security: every signed-in user manages their own password, 2FA, and passkeys on /security.
        } elseif ($module === 'queue_reports' || $module === 'queue_logs') {
            if (!hasModulePermission('queue_reports', 'view') && !hasModulePermission('queue_logs', 'view')) {
                requireModulePermission($module, 'view');
            }
        } else {
            requireModulePermission($module, 'view');
        }

        // Names the layout templates expect.
        $page_title = $page['title'] ?? '';
        $message = $page['message'] ?? '';
        $error = $page['error'] ?? '';
        $warning = $page['warning'] ?? '';
        $info = $page['info'] ?? '';
        if (isset($page['extra_js'])) {
            $extra_js = $page['extra_js'];
        }

        $layouts = dirname(__DIR__, 2) . '/templates/layouts';
        require $layouts . '/app_header.php';
        PortalHooks::query(
            'layout.pre_content_banners',
            (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)
        );
        View::render($view, $data);
        require $layouts . '/app_footer.php';
    }

    /**
     * Shared layout for pages without a session (login, 2FA, password reset,
     * mobile login).
     *
     * @param array{title?: string, head?: string, inline_lang_switch?: bool} $page head: extra raw HTML for <head>;
     *        inline_lang_switch: the page prints the EN/TR switch itself (templates/auth_lang_switch.php)
     */
    protected static function renderAuthPage(string $view, array $data = [], array $page = []): void
    {
        require_once dirname(__DIR__) . '/ui_helpers.php';
        emitSecurityHeaders(true);
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }
        $auth_title = $page['title'] ?? '';
        $auth_head = $page['head'] ?? '';
        $auth_lang_switch_inline = !empty($page['inline_lang_switch']);
        $layouts = dirname(__DIR__, 2) . '/templates/layouts';
        require $layouts . '/auth_header.php';
        View::render($view, $data);
        require $layouts . '/auth_footer.php';
    }

    protected static function redirect(string $path): void
    {
        header('Location: ' . $path);
        exit;
    }

    protected static function notifySuccess(string $message): void
    {
        notify($message, 'success');
    }

    protected static function notifyError(string $message): void
    {
        notify($message, 'danger');
    }
}
