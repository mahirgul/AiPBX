<?php
/**
 * WebAuthn passkey API endpoint
 * Handles the registration and sign-in WebAuthn ceremony requests.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../src/bootstrap_hooks.php';
require_once __DIR__ . '/../src/services/PasskeyService.php';
require_once __DIR__ . '/../src/services/SsoOnlyService.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$clientIp = function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

// Read the JSON body (if any), bounded to 64 KiB
$rawInput = (string) file_get_contents('php://input', false, null, 0, 65537);
if (strlen($rawInput) > 65536) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
    exit;
}
$inputData = json_decode($rawInput, true);
if (!is_array($inputData)) {
    $inputData = $_POST;
}

if (empty($action) && isset($inputData['action']) && is_string($inputData['action'])) {
    $action = $inputData['action'];
}

switch ($action) {
    // -------------------------------------------------------------
    // SIGN-IN: get the auth options (creates the challenge)
    // -------------------------------------------------------------
    case 'auth-options':
        if (SsoOnlyService::isActive()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('sso_only.err_local_off')]);
            exit;
        }
        $username = trim((string) ($inputData['username'] ?? $_GET['username'] ?? ''));
        if (checkBruteForceLockout($clientIp, $username !== '' ? $username : 'passkey_login')) {
            http_response_code(429);
            echo json_encode(['success' => false, 'error' => t('mobile_api.too_many_attempts')]);
            exit;
        }
        try {
            $args = PasskeyService::getLoginArgs($username !== '' ? $username : null);
            echo json_encode(['success' => true, 'options' => $args]);
        } catch (\Throwable $e) {
            error_log('[passkey auth-options] ' . $e->getMessage());
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
        }
        exit;

    // -------------------------------------------------------------
    // SIGN-IN: verify the browser response and sign in
    // -------------------------------------------------------------
    case 'auth-verify':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
            exit;
        }
        if (SsoOnlyService::isActive()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('sso_only.err_local_off')]);
            exit;
        }
        $clientDataJSON = (string) ($inputData['clientDataJSON'] ?? '');
        $authenticatorData = (string) ($inputData['authenticatorData'] ?? '');
        $signature = (string) ($inputData['signature'] ?? '');
        $credentialId = (string) ($inputData['id'] ?? '');

        if ($clientDataJSON === '' || $authenticatorData === '' || $signature === '' || $credentialId === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api.err_auth_params')]);
            exit;
        }

        $res = PasskeyService::processLogin($clientDataJSON, $authenticatorData, $signature, $credentialId, $clientIp);
        if (!empty($res['success'])) {
            echo json_encode($res);
        } else {
            http_response_code((int) ($res['code'] ?? 401));
            echo json_encode(['success' => false, 'error' => (string) ($res['error'] ?? t('srv_passkey.err_unknown'))]);
        }
        exit;

    // -------------------------------------------------------------
    // REGISTRATION: get the register options (must be signed in)
    // -------------------------------------------------------------
    case 'register-options':
        requireApiLogin();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
            exit;
        }
        $csrf = (string) ($inputData['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!verifyCSRFToken($csrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
            exit;
        }

        $user = getCurrentUser();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => t('srv_2fa.err_user')]);
            exit;
        }

        try {
            $args = PasskeyService::getRegisterArgs((int)$user['id'], $user['username'], $user['full_name']);
            echo json_encode(['success' => true, 'options' => $args]);
        } catch (\Throwable $e) {
            error_log('[passkey register-options] ' . $e->getMessage());
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
        }
        exit;

    // -------------------------------------------------------------
    // REGISTRATION: verify and store the browser's passkey creation response
    // -------------------------------------------------------------
    case 'register-verify':
        requireApiLogin();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
            exit;
        }
        $csrf = $inputData['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!verifyCSRFToken($csrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
            exit;
        }

        // Require recent authentication (<= 10 min) for ALL auth methods; local
        // sessions may confirm with current_password, while SSO/passkey/QR sessions
        // must re-authenticate freshly before enrolling a new passkey.
        $authTime = (int) ($_SESSION['auth_time'] ?? 0);
        $authMethod = (string) ($_SESSION['auth_method'] ?? 'local');
        if ($authTime === 0 || (time() - $authTime) > 600) {
            if ($authMethod === '' || $authMethod === 'local') {
                $curPass = (string) ($inputData['current_password'] ?? '');
                $pStmt = getDB()->prepare('SELECT password_hash FROM sys_users WHERE id = ?');
                $pStmt->execute([(int) $_SESSION['user_id']]);
                $curHash = (string) ($pStmt->fetchColumn() ?: '');
                if ($curPass === '' || $curHash === '' || !verifyLoginPassword($curPass, $curHash)) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'error' => t('security.wrong_current_password'), 'reauth_required' => true]);
                    exit;
                }
                $_SESSION['auth_time'] = time();
            } else {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => t('mobile_api.session_expired'), 'reauth_required' => true]);
                exit;
            }
        }

        $clientDataJSON = (string) ($inputData['clientDataJSON'] ?? '');
        $attestationObject = (string) ($inputData['attestationObject'] ?? '');
        $deviceName = (string) ($inputData['deviceName'] ?? 'Passkey');

        if ($clientDataJSON === '' || $attestationObject === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api.err_reg_params')]);
            exit;
        }

        $res = PasskeyService::processRegister((int)$_SESSION['user_id'], $clientDataJSON, $attestationObject, $deviceName);
        if (!empty($res['success'])) {
            echo json_encode($res);
        } else {
            http_response_code(400);
            echo json_encode($res);
        }
        exit;

    // -------------------------------------------------------------
    // DELETE: delete a registered passkey
    // -------------------------------------------------------------
    case 'delete':
        requireApiLogin();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
            exit;
        }

        $csrf = $inputData['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!verifyCSRFToken($csrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
            exit;
        }

        $passkeyId = (int)($inputData['passkey_id'] ?? 0);
        if ($passkeyId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api.err_passkey_id')]);
            exit;
        }

        $deleted = PasskeyService::deletePasskey((int)$_SESSION['user_id'], $passkeyId);
        echo json_encode(['success' => $deleted, 'message' => $deleted ? t('api.passkey_deleted') : t('api.passkey_not_deleted')]);
        exit;

    default:
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
        exit;
}
