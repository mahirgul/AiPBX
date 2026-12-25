<?php
require_once __DIR__ . '/auth_helper.php';
mobileApiStart('POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    mobileError(t('api.err_post_only'), 405);
}

$client_ip = function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

$json = mobileInput();

$username = trim($json['username'] ?? $_POST['username'] ?? '');
$password = (string) ($json['password'] ?? $_POST['password'] ?? '');
$device_name = trim($json['device_name'] ?? $_POST['device_name'] ?? 'Android');

if (empty($username) || empty($password)) {
    mobileError(t('mobile_api.credentials_required'), 400);
}

require_once dirname(__DIR__, 2) . '/src/services/SsoOnlyService.php';
if (SsoOnlyService::isActive()) {
    mobileError(t('sso_only.err_local_off'), 403);
}

// 1. Brute-force lockout check (5 failed attempts -> 15 minute lock)
if (checkBruteForceLockout($client_ip, $username)) {
    mobileError(t('mobile_api.too_many_attempts'), 429);
}

$user = findLoginUser($username, 'id, username, password_hash, full_name, email, role, extension, extension_type, sip_password, allowed_phone_mode, is_active, two_factor_enabled, two_factor_secret, must_reset_password');

if (!$user) {
    password_verify($password, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234');
    logLoginAttempt($client_ip, $username, 'FAILED');
    mobileError(t('mobile_api.invalid_credentials'), 401);
}
if (!verifyLoginPassword($password, (string) $user['password_hash'])) {
    logLoginAttempt($client_ip, $username, 'FAILED');
    mobileError(t('mobile_api.invalid_credentials'), 401);
}

if (empty($user['is_active'])) {
    logLoginAttempt($client_ip, $username, 'FAILED');
    mobileError(t('mobile_api.account_disabled'), 403);
}

if (empty($user['extension'])) {
    mobileError(t('mobile_api.no_extension_assigned'), 400);
}

// On an account with two-step verification check 2FA BEFORE must_reset_password
// so account status cannot be probed before the second factor.
if (!empty($user['two_factor_enabled'])) {
    require_once __DIR__ . '/../../src/services/TwoFactorService.php';
    $otp = trim((string)($json['otp'] ?? $_POST['otp'] ?? ''));
    if ($otp === '' || !TwoFactorService::verifyCodeForUser((int)$user['id'], (string)($user['two_factor_secret'] ?? ''), $otp)) {
        if ($otp !== '') {
            logLoginAttempt($client_ip, $username, 'FAILED');
        }
        mobileJson([
            'success' => false,
            'otp_required' => true,
            'error' => $otp === ''
                ? t('mobile_api.otp_required')
                : t('mobile_api.otp_invalid')
        ], 401);
    }
}

// A password the administrator handed out must be changed on the web first:
// the mobile app has no screen for it, so it stayed in use for good.
if (!empty($user['must_reset_password'])) {
    mobileError(t('mobile_api.must_reset_password'), 403);
}

if (!in_array('mobil', parsePhoneModes($user['allowed_phone_mode'] ?? null), true)) {
    $user['sip_password'] = '';
}

// Sign-in succeeded: log the attempt
logLoginAttempt($client_ip, $username, 'SUCCESS');

mobileJson(buildMobileLoginResponse($user));
