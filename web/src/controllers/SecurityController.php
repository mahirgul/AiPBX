<?php
require_once __DIR__ . '/../services/TwoFactorService.php';
require_once __DIR__ . '/../services/PasskeyService.php';
require_once __DIR__ . '/../services/GoogleAuthService.php';
require_once __DIR__ . '/../services/ui/LayoutThemeService.php';

/**
 * /security.
 * Renders templates/views/security/index.php with assets/js/security.js.
 * Logic: GoogleAuthService, PasskeyService, TwoFactorService.
 * Access by role module (getModuleKeyForPage() in auth.php, Admin → Roles).
 */
class SecurityController extends BaseController
{
    public static function index(): void
    {
        static::requireLogin();

        $user = getCurrentUser();
        if (!$user) {
            static::redirect('/login');
            return;
        }

        $userId = (int)$user['id'];
        $message = '';
        $error = '';
        $newRecoveryCodes = null;

        $db = getDB();
        $uStmt = $db->prepare('SELECT two_factor_enabled, two_factor_confirmed_at FROM sys_users WHERE id = ?');
        $uStmt->execute([$userId]);
        $uData = $uStmt->fetch(PDO::FETCH_ASSOC);
        $twoFactorEnabled = !empty($uData['two_factor_enabled']);

        if (static::isPost()) {
            if (!static::verifyCsrf()) {
                $error = t('login.csrf_error');
            } else {
                $action = $_POST['action'] ?? '';
                $authMethod = (string) ($_SESSION['auth_method'] ?? 'local');
                $requiresLocalPassword = ($authMethod === '' || $authMethod === 'local');

                // Shared re-authentication throttle across all sensitive security actions:
                // five wrong current passwords terminate the session immediately.
                $verifyCurrentPassword = static function (string $candidate) use ($db, $userId, $user): bool {
                    $pStmt = $db->prepare('SELECT password_hash FROM sys_users WHERE id = ?');
                    $pStmt->execute([$userId]);
                    $curHash = (string) ($pStmt->fetchColumn() ?: '');
                    if ($candidate !== '' && $curHash !== '' && verifyLoginPassword($candidate, $curHash)) {
                        unset($_SESSION['reauth_failures'], $_SESSION['password_change_failures']);
                        return true;
                    }
                    $failures = (int) ($_SESSION['reauth_failures'] ?? $_SESSION['password_change_failures'] ?? 0) + 1;
                    $_SESSION['reauth_failures'] = $failures;
                    $_SESSION['password_change_failures'] = $failures;
                    if ($failures >= 5) {
                        writeAuditLog('security', 'sys_users', (string) $userId, "User '{$user['username']}': session ended after five wrong current passwords", 'security', $userId);
                        destroySessionAndCookie();
                        header('Location: /login');
                        exit;
                    }
                    return false;
                };

                // 1. Enable 2FA (confirm the code using ONLY the server-stored setup secret)
                if ($action === 'enable_2fa') {
                    $secret = (string) ($_SESSION['pending_2fa_setup_secret'] ?? '');
                    $code = trim((string) ($_POST['verify_code'] ?? ''));
                    $curPass = (string) ($_POST['current_password'] ?? '');
                    if ($twoFactorEnabled) {
                        $error = t('common.action_failed');
                    } elseif ($secret === '' || $code === '') {
                        $error = t('security.enter_code_error');
                    } elseif ($requiresLocalPassword && !$verifyCurrentPassword($curPass)) {
                        $error = t('security.wrong_current_password');
                    } else {
                        $res = TwoFactorService::enableTwoFactor($userId, $secret, $code);
                        if ($res['success']) {
                            $twoFactorEnabled = true;
                            $newRecoveryCodes = $res['recovery_codes'];
                            unset($_SESSION['pending_2fa_setup_secret']);
                            $message = t('security.2fa_enabled_success');
                        } else {
                            $error = $res['error'] ?? t('security.err_code');
                        }
                    }
                }

                // 2. Disable 2FA
                elseif ($action === 'disable_2fa') {
                    $password = (string)($_POST['current_password'] ?? '');
                    if (!$verifyCurrentPassword($password)) {
                        $error = t('srv_2fa.err_password');
                    } else {
                        $res = TwoFactorService::disableTwoFactor($userId, $password);
                        if ($res['success']) {
                            $twoFactorEnabled = false;
                            unset($_SESSION['pending_2fa_setup_secret']);
                            $message = t('security.2fa_disabled_success');
                        } else {
                            $error = $res['error'] ?? t('common.action_failed');
                        }
                    }
                }

                // 3. Generate new recovery codes
                elseif ($action === 'regen_recovery_codes') {
                    $password = (string)($_POST['current_password'] ?? '');
                    if (!$verifyCurrentPassword($password)) {
                        $error = t('srv_2fa.err_password');
                    } else {
                        $res = TwoFactorService::regenerateRecoveryCodes($userId, $password);
                        if ($res['success']) {
                            $newRecoveryCodes = $res['recovery_codes'];
                            $message = t('security.recovery_codes_regen_success');
                        } else {
                            $error = $res['error'] ?? t('common.action_failed');
                        }
                    }
                }

                // 4. Change password
                elseif ($action === 'change_password') {
                    $curPass = (string)($_POST['current_password'] ?? '');
                    $newPass = (string)($_POST['new_password'] ?? '');
                    $confPass = (string)($_POST['confirm_password'] ?? '');

                    if (!$verifyCurrentPassword($curPass)) {
                        $error = t('security.wrong_current_password');
                    } elseif (passwordTooShort($newPass)) {
                        $error = t('security.password_min_length');
                    } elseif ($newPass !== $confPass) {
                        $error = t('security.password_mismatch');
                    } else {
                        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                        $upd = $db->prepare('UPDATE sys_users SET password_hash = ? WHERE id = ?');
                        $upd->execute([$newHash, $userId]);
                        bumpUserTokenEpoch($userId);
                        refreshOwnSessionEpoch($userId);
                        if (function_exists('writeAuditLog')) {
                            writeAuditLog('security', 'sys_users', (string)$userId, "User '{$user['username']}' changed their web password.", 'password_change', (int)$userId);
                        }
                        $message = t('security.password_changed_success');
                    }
                }

                // 5. Google sign-in settings (administrators only)
                elseif ($action === 'save_google_settings' && userHasRole('admin')) {
                    $res = GoogleAuthService::saveSettings($_POST);
                    if ($res['success']) {
                        $message = $res['message'];
                    } else {
                        $error = $res['error'];
                    }
                }

                // 6. Upload profile photo (authenticated user)
                elseif ($action === 'upload_avatar') {
                    $res = LayoutThemeService::saveUserAvatarUpload($userId, $_FILES['avatar'] ?? []);
                    if (!empty($res['success'])) {
                        if (function_exists('writeAuditLog')) {
                            writeAuditLog('security', 'sys_users', (string) $userId, "User '{$user['username']}' updated profile photo.", 'update', $userId);
                        }
                        $message = (string) ($res['message'] ?? t('security.avatar_uploaded', 'Profile photo updated.'));
                    } else {
                        $error = (string) ($res['error'] ?? t('common.action_failed'));
                    }
                }

                // 7. Remove profile photo (authenticated user)
                elseif ($action === 'remove_avatar') {
                    $res = LayoutThemeService::deleteUserAvatar($userId);
                    if (function_exists('writeAuditLog')) {
                        writeAuditLog('security', 'sys_users', (string) $userId, "User '{$user['username']}' removed profile photo.", 'update', $userId);
                    }
                    $message = (string) $res['message'];
                }
            }
        }

        // 2FA setup secret and QR code (if 2FA is not enabled yet)
        $setupSecret = '';
        $qrCodeDataUri = '';
        if (!$twoFactorEnabled) {
            if (empty($_SESSION['pending_2fa_setup_secret'])) {
                $_SESSION['pending_2fa_setup_secret'] = TwoFactorService::generateSecret(32);
            }
            $setupSecret = $_SESSION['pending_2fa_setup_secret'];
            $brandTitle = getSystemSetting('brand_title', 'AiPBX');
            $otpUri = TwoFactorService::getOtpAuthUri($user['username'], $setupSecret, $brandTitle);
            $qrCodeDataUri = TwoFactorService::getQrCodeDataUri($otpUri);
        }

        // The user's registered passkeys
        $passkeys = PasskeyService::getUserPasskeys($userId);


        $page_title = t('security.page_title');
        static::renderPage('security/index', [
            'user' => $user,
            'avatarUrl' => LayoutThemeService::userAvatarUrl($userId),
            'twoFactorEnabled' => $twoFactorEnabled,
            'setupSecret' => $setupSecret,
            'qrCodeDataUri' => $qrCodeDataUri,
            'passkeys' => $passkeys,
            'newRecoveryCodes' => $newRecoveryCodes,
            'csrf_token' => getCSRFToken(),
        ], ['title' => $page_title, 'message' => $message ?? '', 'error' => $error ?? '']);
    }
}
