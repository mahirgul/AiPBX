<?php
/**
 * Mobile Google OAuth / ID token sign-in endpoint
 * Lets the Android and iOS apps sign in with Google without a password.
 */
require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, POST, OPTIONS');

require_once __DIR__ . '/../../src/services/GoogleAuthService.php';
require_once __DIR__ . '/../../src/services/SsoOnlyService.php';

$client_ip = function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

// This endpoint must not work while Google sign-in is off or when SSO-only mode is active.
if (!GoogleAuthService::isEnabled() || SsoOnlyService::isActive()) {
    mobileError(t('mobile_api.google_disabled'), 403);
}

$json = mobileInput();
$action = trim((string)($json['action'] ?? $_GET['action'] ?? $_POST['action'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' || $action === 'nonce') {
    $db = getDB();
    $rateStmt = $db->prepare("SELECT COUNT(*) FROM sys_login_logs WHERE ip_address = ? AND status = 'NONCE_REQ' AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
    $rateStmt->execute([$client_ip]);
    if ((int)$rateStmt->fetchColumn() >= 30) {
        mobileError(t('mobile_api.too_many_attempts'), 429);
    }
    if (function_exists('logLoginAttempt')) {
        logLoginAttempt($client_ip, 'google_nonce', 'NONCE_REQ');
    }
    $issued = GoogleAuthService::issueMobileNonce();
    mobileJson([
        'success' => true,
        'nonce' => $issued['nonce'],
        'expires_in' => $issued['expires_in'],
        'client_id' => $issued['client_id'],
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    mobileError(t('api.err_post_only'), 405);
}

if (function_exists('checkBruteForceLockout') && checkBruteForceLockout($client_ip, '')) {
    mobileError(t('mobile_api.too_many_attempts'), 429);
}

$idToken = trim((string)($json['id_token'] ?? $_POST['id_token'] ?? ''));
$code = trim((string)($json['code'] ?? $_POST['code'] ?? ''));
$nonce = trim((string)($json['nonce'] ?? $_POST['nonce'] ?? ''));
$device_name = trim((string)($json['device_name'] ?? $_POST['device_name'] ?? 'Mobile'));

if (empty($idToken) && empty($code)) {
    mobileError('Google id_token or authorization code is required.', 400);
}

$userInfo = null;
$verifiedIdToken = '';

// 1. Google ID token verification
if ($idToken !== '') {
    $userInfo = GoogleAuthService::verifyIdToken($idToken);
    if ($userInfo !== null) {
        $verifiedIdToken = $idToken;
    }
}

// 2. Or Google authorization code exchange (requires cryptographically verified id_token)
if (!$userInfo && $code !== '') {
    $tokens = GoogleAuthService::exchangeCode($code);
    if (!empty($tokens['id_token']) && is_string($tokens['id_token'])) {
        $userInfo = GoogleAuthService::verifyIdToken($tokens['id_token']);
        if ($userInfo !== null) {
            $verifiedIdToken = $tokens['id_token'];
        }
    }
}

if (!$userInfo || empty($userInfo['email'])) {
    if (function_exists('logLoginAttempt')) {
        logLoginAttempt($client_ip, 'google_mobile', 'FAILED');
    }
    mobileError(t('mobile_api.google_verify_failed'), 401);
}

if (!GoogleAuthService::verifyMobileNonce((string)($userInfo['nonce'] ?? ''), $nonce)) {
    if (function_exists('logLoginAttempt')) {
        logLoginAttempt($client_ip, (string)$userInfo['email'], 'FAILED');
    }
    mobileError(t('mobile_api.google_verify_failed'), 401);
}

if (!GoogleAuthService::consumeMobileIdToken($verifiedIdToken, (int)($userInfo['exp'] ?? 0))) {
    if (function_exists('logLoginAttempt')) {
        logLoginAttempt($client_ip, (string)$userInfo['email'], 'FAILED');
    }
    mobileError(t('mobile_api.google_verify_failed'), 401);
}

$email = (string)$userInfo['email'];

if (function_exists('checkBruteForceLockout') && checkBruteForceLockout($client_ip, $email)) {
    mobileError(t('mobile_api.too_many_attempts'), 429);
}

// 3. Match the unique active non-device user in the database by email address
$user = GoogleAuthService::findUserByEmail($email);

if (!$user) {
    if (function_exists('logLoginAttempt')) {
        logLoginAttempt($client_ip, $email, 'FAILED');
    }
    mobileError(sprintf(t('mobile_api.google_no_match'), $email), 404);
}

if (empty($user['is_active']) || !empty($user['is_device'])) {
    mobileError(t('mobile_api.account_disabled'), 403);
}

if (empty($user['extension'])) {
    mobileError(t('mobile_api.no_extension_assigned'), 400);
}

if (!empty($user['two_factor_enabled'])) {
    mobileJson([
        'success' => false,
        'otp_required' => true,
        'error' => t('mobile_api.google_otp_enabled')
    ], 401);
}

if (!empty($user['must_reset_password'])) {
    mobileError(t('mobile_api.must_reset_password'), 403);
}

// Sign-in succeeded: write the log
if (function_exists('logLoginAttempt')) {
    logLoginAttempt($client_ip, $user['username'], 'SUCCESS');
}
if (function_exists('writeAuditLog')) {
    writeAuditLog('security', 'sys_users', (string)$user['id'], "User '{$user['username']}' signed in from the mobile app with Google ({$email}).", 'google_mobile_login', (int)$user['id']);
}

// Return the standard mobile sign-in response
$response = buildMobileLoginResponse($user);
mobileJson($response);
