<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../audit_log.php';
require_once __DIR__ . '/MobileAuthService.php';

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\Output\QRGdImagePNG;

require_once __DIR__ . '/QrCodeRenderer.php';

/**
 * Mobile QR Code Quick Login Service
 * Issues a one-time, time-limited QR code on the web "My Phone" screen and
 * lets the mobile apps sign in instantly by scanning it.
 */
class QrLoginService
{
    /** Purpose of the code → lifetime (seconds). */
    const TTL = [
        'screen'   => 600,      // QR on the web "My Phone" screen
        'admin_qr' => 600,      // QR issued by an admin from System Users -> Mobile QR
        'email'    => 7 * 86400,// mobile sign-in link in the invitation email
        'google'   => 120,      // Google sign-in → code handed back to the app
    ];

    const ANDROID_PACKAGE = 'com.mhrgl.AiPBX';

    /**
     * Issues a new mobile QR pairing code and QR image for a user.
     *
     * @param int $userId user ID in sys_users
     * @param int $ttlSeconds QR code lifetime (default 600 seconds = 10 minutes)
     * @param string $purpose 'screen' (self-service My Phone) or 'admin_qr' (admin-issued onboarding QR)
     * @return array{success: bool, qr_token?: string, qr_data_uri?: string, payload?: array<string, mixed>, expires_at?: string, expires_in?: int, server_url?: string, error?: string}
     */
    public static function generateQr(int $userId, int $ttlSeconds = 600, string $purpose = 'screen'): array
    {
        $resolvedPurpose = in_array($purpose, ['screen', 'admin_qr'], true) ? $purpose : 'screen';
        $res = self::createToken($userId, $resolvedPurpose, $ttlSeconds);
        if (!$res['success']) {
            return $res;
        }
        $serverUrl = self::serverUrl();
        $payload = self::payload($serverUrl, $res['token'], $res['user'], $res['expires_ts']);

        return [
            'success' => true,
            'qr_token' => $res['token'],
            'qr_data_uri' => self::renderQr($payload),
            'payload' => $payload,
            'expires_at' => $res['expires_at'],
            'expires_in' => $ttlSeconds,
            'server_url' => $serverUrl
        ];
    }

    /** The invitation's mobile link is for accounts a password alone may open. */
    public static function emailLinkAllowed(array $user): bool
    {
        require_once __DIR__ . '/SsoOnlyService.php';
        if (!empty($user['two_factor_enabled'])) {
            return false;
        }
        $userId = (int) ($user['id'] ?? 0);
        $primaryRole = (string) ($user['role'] ?? '');
        $roles = ($userId > 0 && function_exists('loadUserRoles'))
            ? loadUserRoles($userId, $primaryRole)
            : MobileAuthService::rolesOf($user);
        if ($roles === []) {
            return SsoOnlyService::roleMayUsePassword($primaryRole);
        }
        foreach ($roles as $r) {
            if (!SsoOnlyService::roleMayUsePassword($r)) {
                return false;
            }
        }
        return true;
    }

    /**
     * One-time mobile sign-in link valid for 7 days, for the invitation email.
     * The link only opens the /mobile-login page; the code is spent when the
     * app signs in — so it survives email security scanners (Outlook Safe
     * Links etc.) opening the link beforehand. Earlier unused email codes of
     * the same user are cancelled (only the latest invitation is valid).
     *
     * @return array{success: bool, url?: string, expires_at?: string, error?: string}
     */
    public static function createEmailLink(int $userId): array
    {
        $res = self::createToken($userId, 'email', self::TTL['email'], true);
        if (!$res['success']) {
            return $res;
        }
        return [
            'success' => true,
            'url' => self::serverUrl() . '/mobile-login?token=' . $res['token'],
            'expires_at' => $res['expires_at'],
        ];
    }

    /**
     * Short-lived code handed back to the app through aipbx://auth after a
     * Google sign-in. The app exchanges it for sign-in data via
     * /api/mobile/qr_login.php; the session token and SIP password no longer
     * travel in the URL.
     */
    public static function createGoogleCode(int $userId): array
    {
        return self::createToken($userId, 'google', self::TTL['google']);
    }

    /**
     * Computes the SHA-256 storage hash of a raw QR token so a database dump
     * never exposes usable mobile pairing tokens.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', trim($token));
    }

    /**
     * READ-ONLY check for the /mobile-login page — does not spend the code.
     * Only invitation/email tokens (`purpose === 'email'`) may be inspected here.
     *
     * @return array{valid: bool, reason?: string, user?: array, server_url?: string, token?: string, payload?: array}
     */
    public static function inspectToken(string $token): array
    {
        $token = trim($token);
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return ['valid' => false, 'reason' => 'invalid'];
        }
        $stmt = getDB()->prepare(
            'SELECT q.expires_at, q.used_at, q.purpose, q.token_epoch AS issued_epoch,
                    u.id, u.username, u.full_name, u.extension, u.is_active, u.is_device, u.token_epoch AS user_epoch
             FROM sys_user_qr_tokens q JOIN sys_users u ON u.id = q.user_id
             WHERE q.token = ? LIMIT 1'
        );
        $stmt->execute([self::hashToken($token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || ($row['purpose'] ?? '') !== 'email') {
            return ['valid' => false, 'reason' => 'invalid'];
        }
        if (!empty($row['used_at'])) {
            return ['valid' => false, 'reason' => 'used'];
        }
        if (strtotime($row['expires_at']) < time() || (int) $row['issued_epoch'] !== (int) $row['user_epoch']) {
            return ['valid' => false, 'reason' => 'expired'];
        }
        if (empty($row['is_active']) || !empty($row['is_device']) || empty($row['extension'])) {
            return ['valid' => false, 'reason' => 'inactive'];
        }

        $serverUrl = self::serverUrl();
        return [
            'valid' => true,
            'user' => $row,
            'server_url' => $serverUrl,
            'token' => $token,
            'payload' => self::payload($serverUrl, $token, $row, strtotime($row['expires_at'])),
        ];
    }

    /** Link that opens the app (iOS and generic). */
    public static function appLink(string $serverUrl, string $token): string
    {
        return 'aipbx://login?server=' . rawurlencode($serverUrl) . '&token=' . rawurlencode($token);
    }

    /**
     * intent:// link for Android: if the app is not installed, Chrome goes
     * straight to the Play Store page (browser_fallback_url).
     */
    public static function androidIntentLink(string $serverUrl, string $token): string
    {
        $fallback = ANDROID_PLAY_URL;
        return 'intent://login?server=' . rawurlencode($serverUrl) . '&token=' . rawurlencode($token)
            . '#Intent;scheme=aipbx;package=' . self::ANDROID_PACKAGE
            . ';S.browser_fallback_url=' . rawurlencode($fallback) . ';end';
    }

    /** Draws the QR content as a branded SVG data URI (the JSON the app reads). */
    public static function renderQr(array $payload): string
    {
        $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return QrCodeRenderer::renderSvgDataUri($payloadJson, true);
    }

    /** Renders the QR payload as raw PNG bytes (for email attachment). */
    public static function renderQrPngBytes(array $payload): string
    {
        $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return QrCodeRenderer::renderPngBytes($payloadJson, 8, true);
    }

    /**
     * Generates a fresh mobile pairing QR PNG and emails it (with a 7-day pairing link when allowed)
     * to the chosen recipient (admin or user). Enforces emailLinkAllowed() and issues email-purpose tokens.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public static function emailQrTo(int $targetUserId, string $recipientEmail, string $lang = 'en'): array
    {
        $recipientEmail = trim($recipientEmail);
        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => t('srv_mail.err_to')];
        }
        $stmt = getDB()->prepare('SELECT id, username, full_name, extension, role, two_factor_enabled, is_active, is_device, language_preference FROM sys_users WHERE id = ? LIMIT 1');
        $stmt->execute([$targetUserId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || empty($user['is_active']) || !empty($user['is_device'])) {
            return ['success' => false, 'error' => t('srv_invite.err_not_found')];
        }
        if (!self::emailLinkAllowed($user)) {
            return ['success' => false, 'error' => t('srv_qr.err_email_link_blocked')];
        }

        // Issue email-purpose token so 2FA/SSO policy is re-checked at redemption.
        $link = self::createEmailLink($targetUserId);
        if (empty($link['success']) || empty($link['url'])) {
            return ['success' => false, 'error' => (string) ($link['error'] ?? t('system_users.qr_generate_failed'))];
        }
        parse_str((string) parse_url((string) $link['url'], PHP_URL_QUERY), $query);
        $emailedToken = (string) ($query['token'] ?? '');
        $serverUrl = self::serverUrl();
        $payload = self::payload($serverUrl, $emailedToken, $user, strtotime((string) $link['expires_at']));

        require_once __DIR__ . '/MailTemplateService.php';
        require_once __DIR__ . '/UserInvitationService.php';
        $mailLang = $lang !== '' ? $lang : ((string) ($user['language_preference'] ?? '') ?: 'en');
        $mobileBlock = MailTemplateService::inLanguage($mailLang, static fn () => [
            'html' => MailTemplateService::buttonBlock((string) $link['url'], t('srv_invite.mobile_button'))['html'],
            'text' => MailTemplateService::buttonBlock((string) $link['url'], t('srv_invite.mobile_button'))['text'],
        ]);

        $attachments = [];
        $tmpPng = null;
        $pngBytes = self::renderQrPngBytes($payload);
        if ($pngBytes !== '') {
            $tmp = tempnam(sys_get_temp_dir(), 'aipbx_qr_');
            if ($tmp !== false && file_put_contents($tmp, $pngBytes) !== false) {
                $tmpPng = $tmp;
                $attachments[] = [
                    'path' => $tmpPng,
                    'name' => 'aipbx-mobile-qr-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($user['username'] ?? 'user')) . '.png',
                    'type' => 'image/png',
                ];
            }
        }

        try {
            $brand = MailTemplateService::brand();
            $res = MailTemplateService::send('mobile_qr', $recipientEmail, $mailLang, [
                'name' => (string) ($user['full_name'] ?: $user['username']),
                'username' => (string) $user['username'],
                'extension' => (string) ($user['extension'] ?? ''),
                'brand' => (string) ($brand['title'] ?: 'AiPBX'),
            ], ['mobile_section' => $mobileBlock], $attachments);
        } finally {
            if ($tmpPng !== null && is_file($tmpPng)) {
                @unlink($tmpPng);
            }
        }

        if (empty($res['success'])) {
            if ($emailedToken !== '') {
                getDB()->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ? AND token = ? AND used_at IS NULL')
                    ->execute([$targetUserId, self::hashToken($emailedToken)]);
            }
            return ['success' => false, 'error' => (string) ($res['error'] ?? t('srv_mail.err_unknown'))];
        }
        return ['success' => true, 'message' => sprintf(t('system_users.qr_mail_sent'), $recipientEmail)];
    }

    /**
     * @return array{success: bool, token?: string, user?: array, expires_at?: string, expires_ts?: int, error?: string}
     */
    private static function createToken(int $userId, string $purpose, int $ttlSeconds, bool $revokePrevious = false): array
    {
        if ($userId <= 0) {
            return ['success' => false, 'error' => t('srv_qr.err_session')];
        }

        $db = getDB();
        $stmt = $db->prepare('SELECT id, username, full_name, extension, is_active, is_device, token_epoch FROM sys_users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || empty($user['is_active']) || !empty($user['is_device'])) {
            return ['success' => false, 'error' => t('srv_qr.err_user')];
        }

        if (empty($user['extension'])) {
            return ['success' => false, 'error' => t('srv_qr.err_no_ext')];
        }

        // Clean up old unused tokens
        $db->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ? AND (used_at IS NOT NULL OR expires_at < NOW())')->execute([$userId]);
        if ($revokePrevious) {
            $db->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ? AND purpose = ? AND used_at IS NULL')->execute([$userId, $purpose]);
        }

        // Secure 256-bit random token; store ONLY its SHA-256 hash in the DB.
        $token = bin2hex(random_bytes(32));
        $tokenHash = self::hashToken($token);
        $expTimestamp = time() + $ttlSeconds;
        $expiresAt = date('Y-m-d H:i:s', $expTimestamp);
        $clientIp = function_exists('getClientIP') ? getClientIP() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        $ins = $db->prepare('INSERT INTO sys_user_qr_tokens (user_id, token, purpose, token_epoch, expires_at, ip_address) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([$userId, $tokenHash, $purpose, (int) ($user['token_epoch'] ?? 0), $expiresAt, $clientIp]);

        return ['success' => true, 'token' => $token, 'user' => $user, 'expires_at' => $expiresAt, 'expires_ts' => $expTimestamp];
    }

    private static function serverUrl(): string
    {
        require_once __DIR__ . '/ForgotPasswordService.php';
        return ForgotPasswordService::portalUrl();
    }

    /** JSON payload the app reads from the QR (Android/iOS handleScannedQr). */
    private static function payload(string $serverUrl, string $token, array $user, int $expTs): array
    {
        return [
            'type' => 'aipbx_qr_login',
            'v' => 1,
            'server' => $serverUrl,
            'qr_token' => $token,
            'ext' => $user['extension'],
            'username' => $user['username'],
            'full_name' => $user['full_name'],
            'exp' => $expTs
        ];
    }

    /**
     * Checks whether the QR code has been scanned (for status polling on the web side).
     */
    public static function checkStatus(string $token, ?int $userId = null): array
    {
        if (empty($token)) {
            return ['used' => false, 'expired' => true];
        }

        $db = getDB();
        $tokenHash = self::hashToken($token);
        if ($userId !== null && $userId > 0) {
            $stmt = $db->prepare('SELECT used_at, expires_at, device_name FROM sys_user_qr_tokens WHERE token = ? AND user_id = ? LIMIT 1');
            $stmt->execute([$tokenHash, $userId]);
        } else {
            $stmt = $db->prepare('SELECT used_at, expires_at, device_name FROM sys_user_qr_tokens WHERE token = ? LIMIT 1');
            $stmt->execute([$tokenHash]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ['used' => false, 'expired' => true];
        }

        $expired = strtotime($row['expires_at']) < time();
        $used = !empty($row['used_at']);

        return [
            'used' => $used,
            'expired' => $expired,
            'device_name' => $row['device_name'] ?? null,
            'used_at' => $row['used_at'] ?? null
        ];
    }

    /**
     * Lets the mobile app sign in by scanning the QR code.
     * On success it answers in exactly the same LoginResponse format as login.php.
     *
     * @param string $qrToken one-time token read from the QR code
     * @param string $deviceName mobile device name (e.g. "Samsung SM-S918B" or "iPhone 15 Pro")
     * @param string $clientIp client IP address
     * @return array{success: bool, response?: array, error?: string, code?: int}
     */
    public static function authenticateMobile(string $qrToken, string $deviceName, string $clientIp): array
    {
        $qrToken = trim($qrToken);
        if (empty($qrToken)) {
            return ['success' => false, 'error' => t('mobile_api.qr_token_required'), 'code' => 400];
        }

        if (function_exists('checkBruteForceLockout') && checkBruteForceLockout($clientIp, 'qr_login')) {
            return ['success' => false, 'error' => t('mobile_api.too_many_attempts'), 'code' => 429];
        }

        $db = getDB();
        $stmt = $db->prepare(
            'SELECT q.id AS token_id, q.user_id, q.expires_at, q.used_at, q.purpose, q.token_epoch AS issued_epoch,
                    u.two_factor_enabled, u.must_reset_password, u.is_device,
                    u.id, u.username, u.full_name, u.role, u.extension,
                    u.email, u.extension_type, u.sip_password, u.allowed_phone_mode, u.is_active, u.token_epoch
             FROM sys_user_qr_tokens q
             JOIN sys_users u ON q.user_id = u.id
             WHERE q.token = ?
             LIMIT 1'
        );
        $stmt->execute([self::hashToken($qrToken)]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$record) {
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, 'qr_login', 'FAILED');
            }
            return ['success' => false, 'error' => t('srv_qr.err_invalid'), 'code' => 401];
        }

        if (!empty($record['used_at'])) {
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $record['username'], 'FAILED');
            }
            return ['success' => false, 'error' => t('srv_qr.err_used'), 'code' => 401];
        }

        if (strtotime($record['expires_at']) < time() || (int) $record['issued_epoch'] !== (int) $record['token_epoch']) {
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $record['username'], 'FAILED');
            }
            return ['success' => false, 'error' => t('srv_qr.err_expired'), 'code' => 401];
        }

        if (empty($record['is_active']) || !empty($record['is_device'])) {
            if (function_exists('logLoginAttempt')) {
                logLoginAttempt($clientIp, $record['username'], 'FAILED');
            }
            return ['success' => false, 'error' => t('mobile_api.account_disabled'), 'code' => 403];
        }

        if (empty($record['extension'])) {
            return ['success' => false, 'error' => t('mobile_api.no_extension_assigned'), 'code' => 400];
        }

        // Invitation email links and admin-issued onboarding QRs are intended for initial
        // mobile pairing even while must_reset_password=1 (no temporary web password is used),
        // whereas self-service screen/google tokens must not bypass a forced password reset.
        if (!empty($record['must_reset_password']) && !in_array(($record['purpose'] ?? ''), ['email', 'admin_qr'], true)) {
            return ['success' => false, 'error' => t('mobile_api.must_reset_password'), 'code' => 403];
        }

        // The e-mailed link proves only the mailbox: not enough where 2FA or
        // single sign-on is required (the QR on My Phone comes after them).
        if (($record['purpose'] ?? '') === 'email' && !self::emailLinkAllowed($record)) {
            return ['success' => false, 'error' => t('srv_qr.err_email_link_blocked'), 'code' => 403];
        }

        // Mark the token as used, atomically: two scans at the same moment
        // both passed the used_at check above and both got a session.
        $upd = $db->prepare('UPDATE sys_user_qr_tokens SET used_at = NOW(), device_name = ?, ip_address = ? WHERE id = ? AND used_at IS NULL');
        $upd->execute([$deviceName, $clientIp, $record['token_id']]);
        if ($upd->rowCount() !== 1) {
            return ['success' => false, 'error' => t('srv_qr.err_used'), 'code' => 401];
        }

        // Log the sign-in attempt
        if (function_exists('logLoginAttempt')) {
            logLoginAttempt($clientIp, $record['username'], 'SUCCESS');
        }

        writeAuditLog(null, 'user_account', $record['id'], "Mobile QR code sign-in: {$record['username']} ({$deviceName})", 'login', $record['id']);

        $loginResponse = MobileAuthService::buildLoginResponse($record);

        return ['success' => true, 'response' => $loginResponse];
    }
}
