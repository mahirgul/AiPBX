<?php
require_once __DIR__ . '/../services/ResetPasswordService.php';

/**
 * Reset-password page (/reset-password), public: sets a new password with the token of
 * the e-mailed link ("Forgot your password?").
 * Logic: ResetPasswordRepository, ResetPasswordService.
 */
class ResetPasswordController extends BaseController
{
    public static function index(): void
    {
        require_once __DIR__ . '/../services/SsoOnlyService.php';
        if (SsoOnlyService::localSignInBlocked()) {
            notify(t('sso_only.err_local_off'), 'danger');
            static::redirect('/login');
        }

        $error = '';
        $success = false;

        $token = trim($_GET['token'] ?? $_POST['token'] ?? '');
        $user = ResetPasswordRepository::lookupResetUser($token);
        if ($user && !SsoOnlyService::roleMayUsePassword((string) ($user['role'] ?? ''))) {
            $user = null;
            $error = t('sso_only.err_local_off');
        }

        if (static::isPost() && $error === '') {
            $res = ResetPasswordService::resetPassword($_POST, $user);
            $success = $res['success'];
            $error = $res['error'] ?? '';
        }

        $csrf_token = getCSRFToken();
        $site_title = getSystemSetting('site_title', 'AI PBX Portal');
        $brand_title = getSystemSetting('brand_title', 'AI PBX');
        $brand_sub = getSystemSetting('brand_sub', 'PBX & Call Center');

        static::renderAuthPage('reset_password/index', [
            'error' => $error,
            'success' => $success,
            'token' => $token,
            'user' => $user,
            'csrf_token' => $csrf_token,
            'site_title' => $site_title,
            'brand_title' => $brand_title,
            'brand_sub' => $brand_sub,
        ], ['title' => t('reset_password.page_title')]);
    }
}
