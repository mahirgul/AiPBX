<?php
require_once __DIR__ . '/../services/TwoFactorService.php';
require_once __DIR__ . '/../core/AuthReturnTo.php';

/**
 * Second sign-in step (/login-2fa): the TOTP code or a single-use recovery code after
 * the password, for users with two-factor authentication.
 * Logic: TwoFactorService.
 */
class TwoFactorLoginController extends BaseController
{
    public static function index(): void
    {
        $clearPending = static function (): void {
            unset(
                $_SESSION['pending_2fa_user_id'],
                $_SESSION['pending_2fa_username'],
                $_SESSION['pending_2fa_full_name'],
                $_SESSION['pending_2fa_expires_at'],
                $_SESSION['pending_2fa_epoch'],
                $_SESSION['pending_2fa_failures'],
                $_SESSION['pending_2fa_auth_method'],
                $_SESSION['pending_2fa_oidc_id_token'],
                $_SESSION['pending_2fa_saml_name_id'],
                $_SESSION['pending_2fa_saml_session_index']
            );
        };

        // Back to login if the session has no valid unexpired user waiting for 2FA
        if (empty($_SESSION['pending_2fa_user_id'])) {
            static::redirect('/login');
            return;
        }
        if (isset($_SESSION['pending_2fa_expires_at']) && time() > (int) $_SESSION['pending_2fa_expires_at']) {
            $clearPending();
            static::redirect('/login');
            return;
        }

        $userId = (int)$_SESSION['pending_2fa_user_id'];
        $db = getDB();
        $stmt = $db->prepare('SELECT id, username, full_name, role, extension, theme_preference, language_preference, two_factor_enabled, two_factor_secret, must_reset_password, token_epoch FROM sys_users WHERE id = ? AND is_active = 1 AND is_device = 0');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || (int)$user['two_factor_enabled'] !== 1
            || (isset($_SESSION['pending_2fa_epoch']) && (int) $_SESSION['pending_2fa_epoch'] !== (int) $user['token_epoch'])) {
            $clearPending();
            static::redirect('/login');
            return;
        }

        $error = '';
        $clientIp = function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        if (static::isPost()) {
            $action = $_POST['action'] ?? 'verify';

            // Brute force: failed 2FA attempts were logged but the lockout was
            // not checked — someone knowing the password could try the 6-digit
            // code without limit. The same IP/user lockout as the web login.
            if ($action !== 'cancel' && checkBruteForceLockout($clientIp, $user['username'])) {
                $clearPending();
                AuthReturnTo::clear();
                notify(t('login.too_many_attempts'), 'danger');
                static::redirect('/login');
                return;
            }
            if (!static::verifyCsrf()) {
                $error = t('login.csrf_error');
            } elseif ($action === 'cancel') {
                $clearPending();
                AuthReturnTo::clear();
                static::redirect('/login');
                return;
            } else {
                $authMode = $_POST['auth_mode'] ?? 'totp';
                $isValid = false;

                if ($authMode === 'recovery') {
                    $recoveryCode = trim($_POST['recovery_code'] ?? '');
                    if (empty($recoveryCode)) {
                        $error = t('login_2fa.enter_recovery_code');
                    } else {
                        $isValid = TwoFactorService::verifyAndConsumeRecoveryCode($userId, $recoveryCode);
                        if (!$isValid) {
                            $error = t('login_2fa.invalid_recovery_code');
                        }
                    }
                } else {
                    $totpCode = trim($_POST['totp_code'] ?? '');
                    if (empty($totpCode) || strlen($totpCode) !== 6) {
                        $error = t('login_2fa.enter_valid_totp');
                    } else {
                        $secret = (string)($user['two_factor_secret'] ?? '');
                        $isValid = TwoFactorService::verifyCodeForUser((int)$user['id'], $secret, $totpCode);
                        if (!$isValid) {
                            $error = t('login_2fa.invalid_totp_code');
                        }
                    }
                }

                if ($isValid) {
                    $pendingMethod = (string) ($_SESSION['pending_2fa_auth_method'] ?? 'local');
                    if (!in_array($pendingMethod, ['local', 'oidc', 'saml', 'google', 'microsoft'], true)) {
                        $pendingMethod = 'local';
                    }
                    $pendingOidcIdToken = (string) ($_SESSION['pending_2fa_oidc_id_token'] ?? '');
                    $pendingSamlNameId = (string) ($_SESSION['pending_2fa_saml_name_id'] ?? '');
                    $pendingSamlSessionIndex = (string) ($_SESSION['pending_2fa_saml_session_index'] ?? '');

                    $clearPending();
                    if (!empty($user['must_reset_password'])) {
                        if (session_status() === PHP_SESSION_ACTIVE) {
                            session_regenerate_id(true);
                        }
                        $_SESSION['pending_reset_user_id'] = (int) $user['id'];
                        $_SESSION['pending_reset_username'] = $user['username'];
                        $_SESSION['pending_reset_expires_at'] = time() + 300;
                        $_SESSION['pending_reset_epoch'] = (int) ($user['token_epoch'] ?? 0);
                        $_SESSION['pending_reset_2fa_verified'] = true;
                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                        if (function_exists('logLoginAttempt')) {
                            logLoginAttempt($clientIp, $user['username'], 'SUCCESS');
                        }
                        static::redirect('/force-reset');
                        return;
                    }

                    $sessionExtra = [
                        'role' => $user['role'],
                        'auth_method' => $pendingMethod,
                        'auth_time' => time(),
                        'theme' => $user['theme_preference'] ?? null,
                        'ui_language' => (defined('UI_LANGUAGES') && isset(UI_LANGUAGES[$user['language_preference'] ?? '']))
                            ? $user['language_preference']
                            : DEFAULT_UI_LANGUAGE,
                    ];
                    if ($pendingMethod === 'oidc') {
                        $sessionExtra['auth_provider'] = 'oidc';
                        if ($pendingOidcIdToken !== '') {
                            $sessionExtra['oidc_id_token'] = $pendingOidcIdToken;
                        }
                    } elseif ($pendingMethod === 'saml') {
                        $sessionExtra['auth_provider'] = 'saml';
                        if ($pendingSamlNameId !== '') {
                            $sessionExtra['saml_name_id'] = $pendingSamlNameId;
                        }
                        if ($pendingSamlSessionIndex !== '') {
                            $sessionExtra['saml_session_index'] = $pendingSamlSessionIndex;
                        }
                    }

                    establishUserSession($user, $sessionExtra);

                    if (function_exists('logLoginAttempt')) {
                        logLoginAttempt($clientIp, $user['username'], 'SUCCESS');
                    }
                    if (function_exists('writeAuditLog')) {
                        writeAuditLog('security', 'sys_users', (string)$user['id'], "User '{$user['username']}' signed in with 2FA.", 'two_factor_login', (int)$user['id']);
                    }

                    static::redirect(AuthReturnTo::consume(roleHomePath($user['role']), $user));
                    return;
                } else {
                    if (function_exists('logLoginAttempt')) {
                        logLoginAttempt($clientIp, $user['username'], 'FAILED');
                    }
                    // After 5 wrong codes in the same pending session the user
                    // has to start over with the password (that step is subject to the lockout too).
                    $_SESSION['pending_2fa_failures'] = ($_SESSION['pending_2fa_failures'] ?? 0) + 1;
                    if ($_SESSION['pending_2fa_failures'] >= 5) {
                        $clearPending();
                        AuthReturnTo::clear();
                        notify(t('login_2fa.too_many_failures'), 'danger');
                        static::redirect('/login');
                        return;
                    }
                }
            }
        }

        $csrf_token = getCSRFToken();
        $site_title = getSystemSetting('site_title', 'AiPBX');
        $brand_title = getSystemSetting('brand_title', 'AiPBX');
        $brand_sub = getSystemSetting('brand_sub', 'PBX & Call Center');
        $site_logo_type = getSystemSetting('site_logo_type', 'image');
        $site_logo_icon = getSystemSetting('site_logo_icon', 'fa-network-wired');
        $site_logo_image = getSystemSetting('site_logo_image', BRAND_DEFAULT_LOGO_URL);
        $site_logo_image_dark = getSystemSetting('site_logo_image_dark', '');
        $site_logo_wide = $site_logo_type === 'image' && !empty($site_logo_image) && getSystemSetting('site_logo_style', 'square') === 'wide';
        $site_favicon_url = getSystemSetting('site_favicon_url', '');

        static::renderAuthPage('login/two_factor', [
            'error' => $error,
            'user' => $user,
            'csrf_token' => $csrf_token,
            'site_title' => $site_title,
            'brand_title' => $brand_title,
            'brand_sub' => $brand_sub,
            'site_logo_type' => $site_logo_type,
            'site_logo_icon' => $site_logo_icon,
            'site_logo_image' => $site_logo_image,
            'site_logo_image_dark' => $site_logo_image_dark,
            'site_logo_wide' => $site_logo_wide,
            'site_favicon_url' => $site_favicon_url,
        ], ['title' => t('login_2fa.page_title')]);
    }
}
