<?php
require_once __DIR__ . '/LoginCaptchaService.php';
require_once __DIR__ . '/SsoOnlyService.php';
require_once dirname(__DIR__) . '/core/AuthReturnTo.php';

/**
 * Login service
 */
class LoginService {
    /**
     * @return array{redirect?:string, error?:string}
     */
    public static function attemptLogin(array $post, string $clientIp): array
    {
        $username = trim($post['username'] ?? '');
        $password = (string) ($post['password'] ?? '');
        $csrf_token = $post['csrf_token'] ?? '';

        $correct_captcha = ($_SESSION['captcha_num1'] ?? 0) + ($_SESSION['captcha_num2'] ?? 0);

        // Check 1: CSRF Token
        if (!verifyCSRFToken($csrf_token)) {
            return ['error' => t('common.invalid_csrf')];
        }
        if (SsoOnlyService::localSignInBlocked()) {
            return ['error' => t('sso_only.err_local_off')];
        }
        // Check 2: Brute force lockout check (5 failures in 15 mins)
        if (checkBruteForceLockout($clientIp, $username)) {
            return ['error' => t('mobile_api.too_many_attempts')];
        }
        // Check 3: Math Captcha
        if (!LoginCaptchaService::passes($post, $clientIp, (int) $correct_captcha)) {
            logLoginAttempt($clientIp, $username, 'FAILED');
            return ['error' => LoginCaptchaService::errorMessage()];
        }
        // Check 4: User authentication
        if (empty($username) || empty($password)) {
            return ['error' => t('srv_login.err_fields')];
        }

        $user = findLoginUser($username, 'id, username, password_hash, full_name, role, extension, theme_preference, language_preference, is_active, must_reset_password, two_factor_enabled, two_factor_secret, token_epoch');

        $is_authenticated = false;
        if ($user && $user['is_active'] == 1) {
            if (verifyLoginPassword($password, (string) $user['password_hash'])) {
                $is_authenticated = true;
            }
        } else {
            // Constant-work dummy hash verification to reduce user-enumeration timing oracle.
            password_verify($password, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234');
        }

        if ($is_authenticated && !SsoOnlyService::roleMayUsePassword((string) $user['role'])) {
            logLoginAttempt($clientIp, $username, 'FAILED');
            return ['error' => t('sso_only.err_local_off')];
        }

        if ($is_authenticated) {
            // Always verify 2FA BEFORE mandatory password reset so must_reset_password
            // can never be abused to bypass two-factor authentication.
            if (!empty($user['two_factor_enabled'])) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                unset($_SESSION['pending_reset_user_id'], $_SESSION['pending_reset_expires_at'], $_SESSION['pending_reset_epoch'], $_SESSION['pending_reset_2fa_verified']);
                $_SESSION['pending_2fa_user_id'] = (int) $user['id'];
                $_SESSION['pending_2fa_username'] = $user['username'];
                $_SESSION['pending_2fa_full_name'] = $user['full_name'];
                $_SESSION['pending_2fa_expires_at'] = time() + 300;
                $_SESSION['pending_2fa_epoch'] = (int) ($user['token_epoch'] ?? 0);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);
                return ['redirect' => '/login-2fa'];
            }

            if (!empty($user['must_reset_password'])) {
                // Account flagged for a mandatory password reset: no normal session
                // is opened, only a time-bounded mark that allows entering /force-reset.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                $_SESSION['pending_reset_user_id'] = (int) $user['id'];
                $_SESSION['pending_reset_expires_at'] = time() + 300;
                $_SESSION['pending_reset_epoch'] = (int) ($user['token_epoch'] ?? 0);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                logLoginAttempt($clientIp, $username, 'SUCCESS');
                unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);
                return ['redirect' => '/force-reset'];
            }

            // Regenerate session ID, stamp session_epoch, rotate CSRF, clear stale flow state
            establishUserSession($user, [
                'auth_method' => 'local',
                'auth_time' => time(),
                'theme' => $user['theme_preference'] ?? null,
                'ui_language' => isset(UI_LANGUAGES[$user['language_preference'] ?? '']) ? $user['language_preference'] : DEFAULT_UI_LANGUAGE,
            ]);

            // Log Successful Login
            logLoginAttempt($clientIp, $username, 'SUCCESS');

            // Reset captcha
            unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);

            $candidateReturnTo = is_string($post['return_to'] ?? null) ? $post['return_to'] : null;
            return ['redirect' => AuthReturnTo::consume(roleHomePath($user['role']), $user, $candidateReturnTo)];
        }

        logLoginAttempt($clientIp, $username, 'FAILED');
        return ['error' => t('srv_login.err_credentials')];
    }
}
