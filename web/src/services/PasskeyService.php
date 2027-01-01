<?php
/**
 * PasskeyService (FIDO2 / WebAuthn service)
 * Manages passwordless or biometric security keys (Touch ID, Face ID, Windows Hello, YubiKey).
 */

if (is_file(dirname(__DIR__, 2) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
}
require_once dirname(__DIR__) . '/secret_box.php';
require_once dirname(__DIR__) . '/core/AuthReturnTo.php';

use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;

class PasskeyService
{
    /**
     * Returns the canonical WebAuthn RP ID (domain without port).
     * Never allows an untrusted Host: localhost header to downgrade a configured PORTAL_DOMAIN.
     */
    public static function getRpId(): string
    {
        require_once __DIR__ . '/ForgotPasswordService.php';
        $configuredDomain = strtolower(trim((string) portalEnv('PORTAL_DOMAIN', '')));
        if ($configuredDomain === '' && function_exists('getSystemSetting')) {
            $configuredDomain = strtolower(trim((string) getSystemSetting('portal_domain', '')));
        }
        if ($configuredDomain !== '') {
            $parsed = parse_url(str_contains($configuredDomain, '://') ? $configuredDomain : 'https://' . $configuredDomain, PHP_URL_HOST);
            if (is_string($parsed) && $parsed !== '' && $parsed !== 'localhost' && $parsed !== '127.0.0.1') {
                return $parsed;
            }
        }

        $rawHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (strpos($rawHost, ':') !== false) {
            $rawHost = explode(':', $rawHost)[0];
        }
        $cleanHost = (string) preg_replace('/[^A-Za-z0-9.-]/', '', $rawHost);
        if ($cleanHost !== '') {
            return $cleanHost;
        }

        $portal = ForgotPasswordService::portalUrl();
        $host = parse_url($portal, PHP_URL_HOST);
        return (is_string($host) && $host !== '') ? $host : 'localhost';
    }

    /**
     * Canonical expected WebAuthn origin (`scheme://host[:port]`).
     */
    public static function expectedOrigin(): string
    {
        $configuredDomain = strtolower(trim((string) portalEnv('PORTAL_DOMAIN', '')));
        if ($configuredDomain === '' && function_exists('getSystemSetting')) {
            $configuredDomain = strtolower(trim((string) getSystemSetting('portal_domain', '')));
        }
        if ($configuredDomain !== '') {
            $url = str_contains($configuredDomain, '://') ? $configuredDomain : 'https://' . $configuredDomain;
            $parts = parse_url($url);
            if (is_array($parts) && !empty($parts['host']) && $parts['host'] !== 'localhost' && $parts['host'] !== '127.0.0.1') {
                $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
                $host = strtolower((string) $parts['host']);
                $port = isset($parts['port']) ? (int) $parts['port'] : null;
                $defaultPort = ($scheme === 'https') ? 443 : 80;
                return $scheme . '://' . $host . ($port !== null && $port !== $defaultPort ? ':' . $port : '');
            }
        }
        $scheme = (function_exists('isHttpsRequest') && isHttpsRequest()) ? 'https' : 'http';
        $rawHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost')));
        $clean = (string) preg_replace('/[^a-z0-9.:-]/', '', $rawHost);
        return $scheme . '://' . ($clean !== '' ? $clean : 'localhost');
    }

    private static function verifyClientDataOrigin(string $rawClientDataJSON): bool
    {
        $decoded = json_decode($rawClientDataJSON, true);
        if (!is_array($decoded) || !is_string($decoded['origin'] ?? null)) {
            return false;
        }
        $origin = strtolower(trim($decoded['origin']));
        $expected = self::expectedOrigin();
        if (hash_equals($expected, $origin)) {
            return true;
        }
        // In local dev/test without PORTAL_DOMAIN, allow exact RP ID match on https:// (or http://localhost).
        $parts = parse_url($origin);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return false;
        }
        $rpId = strtolower(self::getRpId());
        $host = strtolower((string) $parts['host']);
        $scheme = strtolower((string) $parts['scheme']);
        if ($host !== $rpId) {
            return false;
        }
        return $scheme === 'https' || ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1'));
    }

    private const CHALLENGE_TTL_SECONDS = 120;

    /**
     * Prepares the WebAuthn server object.
     */
    public static function getWebAuthn(): WebAuthn
    {
        $rpName = function_exists('getSystemSetting') ? getSystemSetting('brand_title', 'AiPBX') : 'AiPBX';
        $rpId = self::getRpId();

        $formats = ['android-key', 'android-safetynet', 'apple', 'fido-u2f', 'none', 'packed', 'tpm'];
        return new WebAuthn($rpName, $rpId, $formats, true);
    }

    /**
     * Creates the challenge and parameters sent to the browser for a new passkey registration.
     * @return stdClass
     */
    public static function getRegisterArgs(int $userId, string $username, string $displayName): stdClass
    {
        $webAuthn = self::getWebAuthn();

        // Exclude the passkeys already registered (prevents registering the same device again)
        $existingKeys = self::getUserPasskeys($userId);
        $excludeIds = [];
        foreach ($existingKeys as $key) {
            $raw = base64_decode($key['credential_id'], true);
            if ($raw !== false) {
                $excludeIds[] = $raw;
            }
        }

        $createArgs = $webAuthn->getCreateArgs(
            (string)$userId,
            $username,
            $displayName,
            60,      // 60 second timeout
            true,    // Resident key (discoverable / username-less sign-in)
            'required',  // Biometric / PIN required: a passkey alone signs in without a password
            null,    // platform or cross-platform
            $excludeIds
        );

        // Keep the challenge in the session with a 120-second server-side TTL
        $_SESSION['webauthn_reg_challenge'] = $webAuthn->getChallenge()->getBinaryString();
        $_SESSION['webauthn_reg_user_id'] = $userId;
        $_SESSION['webauthn_reg_challenge_at'] = time();

        return $createArgs->publicKey;
    }

    /**
     * Verifies the passkey registration response from the browser and stores it in the database.
     * @return array{success:bool, error?:string, id?:int}
     */
    public static function processRegister(
        int $userId,
        string $clientDataJSON,
        string $attestationObject,
        string $deviceName = 'Passkey'
    ): array {
        if (empty($_SESSION['webauthn_reg_challenge']) || empty($_SESSION['webauthn_reg_user_id'])) {
            return ['success' => false, 'error' => t('srv_passkey.err_reg_session')];
        }

        $regUserId = (int) $_SESSION['webauthn_reg_user_id'];
        $challenge = $_SESSION['webauthn_reg_challenge'];
        $issuedAt = (int) ($_SESSION['webauthn_reg_challenge_at'] ?? 0);

        // Single-use challenge: always clear BEFORE attempting verification.
        unset($_SESSION['webauthn_reg_challenge'], $_SESSION['webauthn_reg_user_id'], $_SESSION['webauthn_reg_challenge_at']);

        if ($regUserId !== $userId) {
            return ['success' => false, 'error' => t('srv_passkey.err_user_mismatch')];
        }
        if ($issuedAt > 0 && (time() - $issuedAt) > self::CHALLENGE_TTL_SECONDS) {
            return ['success' => false, 'error' => t('srv_passkey.err_reg_session')];
        }

        try {
            // Convert the base64 data from the browser to binary/raw form
            $rawClientDataJSON = base64_decode($clientDataJSON, true);
            if ($rawClientDataJSON === false || !str_starts_with(trim($rawClientDataJSON), '{')) {
                $rawClientDataJSON = $clientDataJSON;
            }
            if (!self::verifyClientDataOrigin($rawClientDataJSON)) {
                throw new \RuntimeException('Origin mismatch');
            }

            $rawAttestationObject = base64_decode($attestationObject, true);
            if ($rawAttestationObject === false) {
                $rawAttestationObject = $attestationObject;
            }

            $webAuthn = self::getWebAuthn();
            $data = $webAuthn->processCreate(
                $rawClientDataJSON,
                $rawAttestationObject,
                $challenge,
                true,  // requireUserVerification: cannot be registered without fingerprint/PIN
                true,  // requireUserPresent
                false, // failIfRootMismatch (lenient for self-signed/local keys)
                false  // requireCtsProfileMatch
            );

            $credentialId = base64_encode($data->credentialId);
            $credentialPublicKey = $data->credentialPublicKey;
            $signCounter = (int)($data->signatureCounter ?? 0);

            $cleanDeviceName = trim($deviceName);
            if (empty($cleanDeviceName)) {
                $cleanDeviceName = 'Passkey (' . formatDateTime() . ')';
            }
            if (mb_strlen($cleanDeviceName) > 100) {
                $cleanDeviceName = mb_substr($cleanDeviceName, 0, 100);
            }

            $db = getDB();
            $stmt = $db->prepare('INSERT INTO sys_user_passkeys (user_id, credential_id, public_key, counter, device_name, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
            $stmt->execute([$userId, $credentialId, $credentialPublicKey, $signCounter, $cleanDeviceName]);
            $insertedId = (int)$db->lastInsertId();

            if (function_exists('writeAuditLog')) {
                $uStmt = $db->prepare('SELECT username FROM sys_users WHERE id = ?');
                $uStmt->execute([$userId]);
                $un = $uStmt->fetchColumn() ?: (string)$userId;
                writeAuditLog('security', 'sys_user_passkeys', (string)$insertedId, "User '{$un}' added a passkey: {$cleanDeviceName}", 'passkey_register', (int)$userId);
            }

            return ['success' => true, 'id' => $insertedId];
        } catch (\Throwable $e) {
            error_log('[PasskeyService::processRegister] ' . $e->getMessage());
            return ['success' => false, 'error' => sprintf(t('srv_passkey.err_register'), t('api.err_param'))];
        }
    }

    /**
     * Creates the request parameters sent to the browser for a passkey sign-in.
     * @return stdClass
     */
    public static function getLoginArgs(?string $username = null): stdClass
    {
        $webAuthn = self::getWebAuthn();
        $allowedCredentials = [];
        $allowedB64 = null;

        if (!empty($username)) {
            $db = getDB();
            $stmt = $db->prepare('SELECT p.credential_id FROM sys_user_passkeys p JOIN sys_users u ON p.user_id = u.id WHERE (u.username = ? OR u.extension = ?) AND u.is_active = 1 AND u.is_device = 0');
            $stmt->execute([$username, $username]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $allowedB64 = [];
            foreach ($rows as $cid) {
                $raw = base64_decode($cid, true);
                if ($raw === false) {
                    $raw = base64_decode(strtr($cid, '-_', '+/'), true);
                }
                if ($raw !== false) {
                    $allowedCredentials[] = $raw;
                    $allowedB64[] = base64_encode($raw);
                }
            }
            // A name without passkeys gets a made-up credential, the same every time:
            // an empty list would tell anyone which user names have passkeys.
            if ($allowedCredentials === []) {
                $decoy = hash_hmac('sha256', 'passkey-decoy:' . strtolower($username), SecretBox::derivedKey('passkey-decoy'), true);
                $allowedCredentials[] = $decoy;
                $allowedB64[] = base64_encode($decoy);
            }
        }

        // With empty $allowedCredentials it works in resident-key mode (the device lists the registered accounts)
        $getArgs = $webAuthn->getGetArgs(
            $allowedCredentials,
            60,          // 60 sn timeout
            true, true, true, true, true, // usb, nfc, ble, hybrid, internal
            'required'   // requireUserVerification
        );

        $_SESSION['webauthn_auth_challenge'] = $webAuthn->getChallenge()->getBinaryString();
        $_SESSION['webauthn_auth_challenge_at'] = time();
        if ($allowedB64 !== null) {
            $_SESSION['webauthn_auth_allowed_creds'] = $allowedB64;
        } else {
            unset($_SESSION['webauthn_auth_allowed_creds']);
        }
        return $getArgs->publicKey;
    }

    /**
     * Verifies the passkey sign-in response from the browser and signs the user in.
     * @return array{success:bool, error?:string, redirect?:string, code?:int}
     */
    public static function processLogin(
        string $clientDataJSON,
        string $authenticatorData,
        string $signature,
        string $credentialIdBase64,
        string $clientIp
    ): array {
        require_once __DIR__ . '/SsoOnlyService.php';
        if (SsoOnlyService::isActive()) {
            return ['success' => false, 'error' => t('sso_only.err_local_off'), 'code' => 403];
        }

        if (function_exists('checkBruteForceLockout') && checkBruteForceLockout($clientIp, 'passkey_login')) {
            unset($_SESSION['webauthn_auth_challenge'], $_SESSION['webauthn_auth_challenge_at'], $_SESSION['webauthn_auth_allowed_creds']);
            return ['success' => false, 'error' => t('mobile_api.too_many_attempts'), 'code' => 429];
        }

        if (empty($_SESSION['webauthn_auth_challenge'])) {
            return ['success' => false, 'error' => t('srv_passkey.err_timeout'), 'code' => 401];
        }

        // The challenge is single-use: it is dropped on a failed attempt too.
        $challenge = $_SESSION['webauthn_auth_challenge'];
        $issuedAt = (int) ($_SESSION['webauthn_auth_challenge_at'] ?? 0);
        $allowedCreds = is_array($_SESSION['webauthn_auth_allowed_creds'] ?? null)
            ? $_SESSION['webauthn_auth_allowed_creds']
            : null;
        unset($_SESSION['webauthn_auth_challenge'], $_SESSION['webauthn_auth_challenge_at'], $_SESSION['webauthn_auth_allowed_creds']);

        if ($issuedAt > 0 && (time() - $issuedAt) > self::CHALLENGE_TTL_SECONDS) {
            return ['success' => false, 'error' => t('srv_passkey.err_timeout'), 'code' => 401];
        }

        // Build both the standard base64 and the URL-safe base64 variants
        $stdBase64 = strtr($credentialIdBase64, '-_', '+/');
        $pad = strlen($stdBase64) % 4;
        if ($pad > 0) {
            $stdBase64 .= str_repeat('=', 4 - $pad);
        }
        $b64Url = rtrim(strtr($credentialIdBase64, '+/', '-_'), '=');

        // Enforce username-scoped allowCredentials binding when getLoginArgs($username) was used.
        if ($allowedCreds !== null && !in_array($stdBase64, $allowedCreds, true)) {
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, 'passkey_login', 'FAILED');
            }
            return ['success' => false, 'error' => t('srv_passkey.err_unknown'), 'code' => 401];
        }

        $db = getDB();
        $stmt = $db->prepare('
            SELECT p.id as passkey_id, p.user_id, p.credential_id, p.public_key, p.counter, p.device_name,
                   u.id, u.username, u.full_name, u.role, u.extension, u.theme_preference,
                   u.language_preference, u.is_active, u.is_device, u.must_reset_password, u.token_epoch
            FROM sys_user_passkeys p
            JOIN sys_users u ON p.user_id = u.id
            WHERE p.credential_id = ? OR p.credential_id = ?
        ');
        $stmt->execute([$stdBase64, $b64Url]);
        $passkey = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$passkey || (int) $passkey['is_active'] !== 1 || !empty($passkey['is_device'])) {
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $passkey['username'] ?? 'passkey_login', 'FAILED');
            }
            return ['success' => false, 'error' => t('srv_passkey.err_unknown'), 'code' => 401];
        }

        if (function_exists('checkBruteForceLockout') && checkBruteForceLockout($clientIp, (string) $passkey['username'])) {
            return ['success' => false, 'error' => t('mobile_api.too_many_attempts'), 'code' => 429];
        }

        try {
            // Convert the base64 data from the browser to binary/raw form
            $rawClientDataJSON = base64_decode($clientDataJSON, true);
            if ($rawClientDataJSON === false || !str_starts_with(trim($rawClientDataJSON), '{')) {
                $rawClientDataJSON = $clientDataJSON;
            }
            if (!self::verifyClientDataOrigin($rawClientDataJSON)) {
                throw new \RuntimeException('Origin mismatch');
            }
            $rawAuthenticatorData = base64_decode($authenticatorData, true) ?: $authenticatorData;
            $rawSignature = base64_decode($signature, true) ?: $signature;

            // Platform keys (Android, Apple, Windows Hello) return signCount = 0 when counter is 0.
            // If a counter > 0 was already recorded, enforce monotonic counter validation.
            $storedCounter = (int)$passkey['counter'];
            $prevCounter = $storedCounter;
            if ($storedCounter === 0) {
                try {
                    $authObj = new \lbuchs\WebAuthn\Attestation\AuthenticatorData($rawAuthenticatorData);
                    if ($authObj->getSignCount() === 0) {
                        $prevCounter = null;
                    }
                } catch (\Exception $e) {
                    // ignore
                }
            }

            $webAuthn = self::getWebAuthn();
            $webAuthn->processGet(
                $rawClientDataJSON,
                $rawAuthenticatorData,
                $rawSignature,
                $passkey['public_key'],
                $challenge,
                $prevCounter,
                // A passkey replaces the password and 2FA: merely having the key
                // must not be enough (a stolen security key alone must not sign in).
                true,  // requireUserVerification
                true   // requireUserPresent
            );

            // Preserve any positive high-water counter; keep 0 only for platform keys that stay at 0.
            $signCount = $webAuthn->getSignatureCounter();
            $newCounter = ($signCount !== null && $signCount > 0) ? max($storedCounter, $signCount) : $storedCounter;

            $upd = $db->prepare('UPDATE sys_user_passkeys SET counter = ?, last_used_at = NOW() WHERE id = ?');
            $upd->execute([$newCounter, $passkey['passkey_id']]);

            if (!empty($passkey['must_reset_password'])) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                $_SESSION['pending_reset_user_id'] = (int) $passkey['user_id'];
                $_SESSION['pending_reset_expires_at'] = time() + 300;
                $_SESSION['pending_reset_epoch'] = (int) ($passkey['token_epoch'] ?? 0);
                $_SESSION['pending_reset_2fa_verified'] = true;
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);
                if (function_exists('logLoginAttempt')) {
                    logLoginAttempt($clientIp, $passkey['username'], 'SUCCESS');
                }
                if (function_exists('writeAuditLog')) {
                    writeAuditLog('security', 'sys_users', (string)$passkey['user_id'], "User '{$passkey['username']}' signed in with a passkey, required to reset password.", 'passkey_login', (int)$passkey['user_id']);
                }
                return ['success' => true, 'redirect' => '/force-reset'];
            }

            // Sign-in succeeded: create the session cleanly via establishUserSession
            establishUserSession($passkey, [
                'auth_method' => 'passkey',
                'auth_time' => time(),
                'theme' => $passkey['theme_preference'] ?? null,
                'ui_language' => (defined('UI_LANGUAGES') && isset(UI_LANGUAGES[$passkey['language_preference'] ?? '']))
                    ? $passkey['language_preference']
                    : DEFAULT_UI_LANGUAGE,
            ]);
            unset($_SESSION['captcha_num1'], $_SESSION['captcha_num2']);

            // Log the successful sign-in
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $passkey['username'], 'SUCCESS');
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog('security', 'sys_users', (string)$passkey['user_id'], "User '{$passkey['username']}' signed in with a passkey ({$passkey['device_name']}).", 'passkey_login', (int)$passkey['user_id']);
            }

            $redirect = AuthReturnTo::consume(roleHomePath($passkey['role']), $passkey);

            return ['success' => true, 'redirect' => $redirect];
        } catch (\Throwable $e) {
            error_log('[PasskeyService::processLogin] ' . $e->getMessage());
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $passkey['username'] ?? 'passkey_login', 'FAILED');
            }
            return ['success' => false, 'error' => t('srv_passkey.err_unknown'), 'code' => 401];
        }
    }

    /**
     * Returns the user's registered passkeys.
     */
    public static function getUserPasskeys(int $userId): array
    {
        $db = getDB();
        $stmt = $db->prepare('SELECT id, credential_id, counter, device_name, created_at, last_used_at FROM sys_user_passkeys WHERE user_id = ? ORDER BY id DESC');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Deletes a passkey.
     */
    public static function deletePasskey(int $userId, int $passkeyId): bool
    {
        $db = getDB();
        $stmt = $db->prepare('SELECT id, device_name, user_id FROM sys_user_passkeys WHERE id = ? AND user_id = ?');
        $stmt->execute([$passkeyId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return false;
        }

        $del = $db->prepare('DELETE FROM sys_user_passkeys WHERE id = ? AND user_id = ?');
        $del->execute([$passkeyId, $userId]);

        if (function_exists('writeAuditLog')) {
            writeAuditLog('security', 'sys_user_passkeys', (string)$passkeyId, "User deleted the passkey '{$row['device_name']}'.", 'passkey_delete', (int)$userId);
        }

        return true;
    }
}
