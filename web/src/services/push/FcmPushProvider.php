<?php

namespace App\Services\Push;

use PDO;
use Exception;

require_once __DIR__ . '/PushProviderInterface.php';
require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/../../secret_box.php';

/**
 * Sends Firebase Cloud Messaging (HTTP v1) pushes to the Android app. The OAuth
 * token comes from the service account (signed JWT) and is cached in the temp
 * directory; a token Firebase reports as unregistered/invalid is deactivated in
 * sys_mobile_devices.
 */
class FcmPushProvider implements PushProviderInterface
{
    private string $projectId;
    private string $serviceAccountJson;
    private ?array $serviceAccountData = null;

    public function __construct(string $projectId = '', string $serviceAccountJson = '')
    {
        $this->projectId = trim($projectId ?: (string)getSystemSetting('push_fcm_project_id', ''));
        $rawServiceAccount = trim($serviceAccountJson ?: (string)getSystemSetting('push_fcm_service_account', ''));
        if (str_starts_with($rawServiceAccount, 'sb1:')) {
            $rawServiceAccount = \SecretBox::decrypt($rawServiceAccount);
        }
        $this->serviceAccountJson = $rawServiceAccount;

        if ($this->serviceAccountJson !== '') {
            $parsed = json_decode($this->serviceAccountJson, true);
            if (is_array($parsed) && !empty($parsed['client_email']) && !empty($parsed['private_key'])) {
                $this->serviceAccountData = $parsed;
                if ($this->projectId === '' && !empty($parsed['project_id'])) {
                    $this->projectId = $parsed['project_id'];
                }
            }
        }
    }

    public function getIdentifier(): string
    {
        return 'fcm';
    }

    public static function isValidProjectId(string $projectId): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9-]{4,62}$/D', $projectId);
    }

    public function isConfigured(): bool
    {
        return self::isValidProjectId($this->projectId) && !empty($this->serviceAccountData);
    }

    /**
     * Send wake-up push notification to an extension's active mobile device(s).
     */
    public function sendToExtension(string $extension, array $payload = []): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'delivered' => 0,
                'failed' => 0,
                'errors' => ['FCM provider is not fully configured (missing project ID or valid service account).']
            ];
        }

        $cleanExt = preg_replace('/[^0-9]/', '', $extension);
        if ($cleanExt === '') {
            return [
                'success' => false,
                'delivered' => 0,
                'failed' => 0,
                'errors' => ['Invalid extension number.']
            ];
        }

        $db = getDB();
        $stmt = $db->prepare("SELECT id, fcm_token, device_id, platform 
                              FROM sys_mobile_devices 
                              WHERE extension = ? AND is_active = 1 
                                AND (push_type IS NULL OR push_type <> 'apns')
                              ORDER BY updated_at DESC");
        $stmt->execute([$cleanExt]);
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($devices)) {
            return [
                'success' => true,
                'delivered' => 0,
                'failed' => 0,
                'errors' => [],
                'message' => 'No active mobile devices registered for extension ' . $cleanExt
            ];
        }

        $delivered = 0;
        $failed = 0;
        $errors = [];

        foreach ($devices as $device) {
            $token = trim($device['fcm_token'] ?? '');
            if ($token === '' || strpos($token, 'revoked:') === 0) {
                continue;
            }

            $res = $this->sendToToken($token, $payload);
            if ($res['success']) {
                $delivered++;
            } else {
                $failed++;
                $errors[] = "Device {$device['id']}: " . ($res['message'] ?? $res['error'] ?? 'Unknown error');
            }
        }

        return [
            'success' => $delivered > 0,
            'delivered' => $delivered,
            'failed' => $failed,
            'errors' => $errors
        ];
    }

    /**
     * Send direct push notification to a specific FCM registration token.
     */
    public function sendToToken(string $token, array $payload = []): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'FCM is not configured.',
                'error' => 'NOT_CONFIGURED'
            ];
        }

        try {
            $accessToken = $this->getAccessToken();
        } catch (Exception $e) {
            error_log('FcmPushProvider getAccessToken error: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Failed to obtain Google OAuth access token: ' . $e->getMessage(),
                'error' => 'OAUTH_FAILED'
            ];
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send";

        // Construct high-priority DATA payload (bypasses Android Doze/battery saving)
        $data = [
            'action' => (string)($payload['action'] ?? 'incoming_call'),
            'caller_id' => (string)($payload['caller_id'] ?? ''),
            'caller_name' => (string)($payload['caller_name'] ?? ''),
            'timestamp' => (string)time()
        ];
        if (isset($payload['title'])) $data['title'] = (string)$payload['title'];
        if (isset($payload['body'])) $data['body'] = (string)$payload['body'];
        foreach ($payload as $k => $v) {
            if (!isset($data[$k]) && is_scalar($v)) {
                $data[$k] = (string)$v;
            }
        }

        $msgBody = [
            'message' => [
                'token' => $token,
                'data' => $data,
                'android' => [
                    'priority' => 'HIGH',
                    'direct_boot_ok' => true
                ]
            ]
        ];

        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'success' => false,
                'message' => 'Failed to initialize cURL.',
                'error' => 'NETWORK_ERROR'
            ];
        }
        $response = '';
        $receivedBytes = 0;
        $maxBytes = 65536;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json; charset=UTF-8'
            ],
            CURLOPT_POSTFIELDS => json_encode($msgBody, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$receivedBytes, $maxBytes): int {
                $len = strlen($chunk);
                $receivedBytes += $len;
                if ($receivedBytes > $maxBytes) {
                    return 0;
                }
                $response .= $chunk;
                return $len;
            },
        ]);

        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($ok === false) {
            return [
                'success' => false,
                'message' => 'CURL network error: ' . $curlErr,
                'error' => 'NETWORK_ERROR'
            ];
        }

        $jsonResp = json_decode($response, true) ?: [];

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'success' => true,
                'message' => 'FCM message delivered successfully.',
                'message_id' => $jsonResp['name'] ?? null
            ];
        }

        // Check if token was unregistered / invalid, automatically clean up
        $errorCode = $jsonResp['error']['status'] ?? $jsonResp['error']['details'][0]['errorCode'] ?? 'UNKNOWN';
        $errorMsg = $jsonResp['error']['message'] ?? "HTTP {$httpCode}";

        if ($httpCode === 404 || in_array($errorCode, ['UNREGISTERED', 'NOT_FOUND', 'INVALID_ARGUMENT'], true)) {
            $this->deactivateInvalidToken($token);
        }

        return [
            'success' => false,
            'message' => "FCM error [{$errorCode}]: {$errorMsg}",
            'error' => $errorCode
        ];
    }

    /**
     * Mark an expired or revoked token inactive in DB.
     */
    private function deactivateInvalidToken(string $token): void
    {
        try {
            $db = getDB();
            $stmt = $db->prepare("UPDATE sys_mobile_devices 
                                  SET is_active = 0, updated_at = NOW() 
                                  WHERE fcm_token = ?");
            $stmt->execute([$token]);
            error_log("FcmPushProvider: Marked invalid FCM token as inactive: " . substr($token, 0, 20) . '...');
        } catch (Exception $e) {
            // Ignored
        }
    }

    /**
     * Generate or fetch cached Google OAuth2 Access Token via Service Account JWT assertion.
     */
    private function getAccessToken(): string
    {
        $clientEmail = $this->serviceAccountData['client_email'] ?? '';
        $privateKey = $this->serviceAccountData['private_key'] ?? '';

        if (empty($clientEmail) || empty($privateKey)) {
            throw new Exception('Missing client_email or private_key in Service Account');
        }

        $cacheFile = $this->oauthCacheFile($clientEmail);
        if ($cacheFile !== null) {
            $cacheData = self::readSecureCache($cacheFile);
            if (is_array($cacheData) && !empty($cacheData['access_token']) && ($cacheData['expires_at'] ?? 0) > (time() + 60)) {
                return (string)$cacheData['access_token'];
            }
        }

        // Build JWT
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'exp' => $now + 3600,
            'iat' => $now
        ];

        $encodedHeader = $this->base64UrlEncode((string)json_encode($header));
        $encodedClaims = $this->base64UrlEncode((string)json_encode($claims));
        $signatureInput = $encodedHeader . '.' . $encodedClaims;

        $privKeyResource = openssl_pkey_get_private($privateKey);
        if (!$privKeyResource) {
            throw new Exception('Invalid RSA private key in Service Account: ' . openssl_error_string());
        }

        $signature = '';
        $signed = openssl_sign($signatureInput, $signature, $privKeyResource, OPENSSL_ALGO_SHA256);
        if (!$signed) {
            throw new Exception('Failed to sign JWT with RSA private key: ' . openssl_error_string());
        }

        $jwt = $signatureInput . '.' . $this->base64UrlEncode($signature);

        // Exchange JWT for OAuth2 Access Token
        $ch = curl_init('https://oauth2.googleapis.com/token');
        if ($ch === false) {
            throw new Exception('Failed to initialize OAuth token cURL handle');
        }
        $tokenResponse = '';
        $tokenReceived = 0;
        $tokenMaxBytes = 65536;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt
            ]),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded'
            ],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$tokenResponse, &$tokenReceived, $tokenMaxBytes): int {
                $len = strlen($chunk);
                $tokenReceived += $len;
                if ($tokenReceived > $tokenMaxBytes) {
                    return 0;
                }
                $tokenResponse .= $chunk;
                return $len;
            },
        ]);

        $tokenOk = curl_exec($ch);
        $tokenHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $tokenErr = curl_error($ch);

        if ($tokenOk === false) {
            throw new Exception('OAuth token curl failed: ' . $tokenErr);
        }

        $tokenData = json_decode($tokenResponse, true) ?: [];
        if ($tokenHttpCode !== 200 || empty($tokenData['access_token'])) {
            $errDesc = $tokenData['error_description'] ?? $tokenData['error'] ?? "HTTP {$tokenHttpCode}";
            throw new Exception('Google OAuth token request failed: ' . $errDesc);
        }

        $accessToken = $tokenData['access_token'];
        $expiresIn = intval($tokenData['expires_in'] ?? 3600);

        if ($cacheFile !== null) {
            self::writeSecureCache($cacheFile, [
                'access_token' => $accessToken,
                'expires_at' => $now + $expiresIn,
            ]);
        }

        return $accessToken;
    }

    private function oauthCacheFile(string $clientEmail): ?string
    {
        $uid = function_exists('posix_geteuid') ? (int)posix_geteuid() : (function_exists('getmyuid') ? (int)getmyuid() : 0);
        $candidates = [];
        if (is_dir('/run/aipbx') && !is_link('/run/aipbx') && is_writable('/run/aipbx')) {
            $candidates[] = '/run/aipbx/push-cache-' . $uid;
        }
        $candidates[] = rtrim(sys_get_temp_dir(), '/\\') . '/aipbx-push-cache-' . $uid;

        foreach ($candidates as $dir) {
            if (is_link($dir)) {
                continue;
            }
            if (!is_dir($dir)) {
                $oldUmask = umask(0077);
                try {
                    is_dir($dir) || @mkdir($dir, 0700, true);
                } finally {
                    umask($oldUmask);
                }
            }
            $st = @lstat($dir);
            if (!is_dir($dir) || $st === false || (int)$st['uid'] !== $uid) {
                continue;
            }
            @chmod($dir, 0700);
            return $dir . '/fcm_oauth_' . hash('sha256', $clientEmail) . '.json';
        }
        return null;
    }

    private static function readSecureCache(string $file): ?array
    {
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        $uid = function_exists('posix_geteuid') ? (int)posix_geteuid() : (function_exists('getmyuid') ? (int)getmyuid() : 0);
        $st = @lstat($file);
        if ($st === false || (int)$st['uid'] !== $uid) {
            return null;
        }
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return null;
        }
        $raw = false;
        try {
            if (@flock($fh, LOCK_SH)) {
                $raw = @stream_get_contents($fh);
                @flock($fh, LOCK_UN);
            }
        } finally {
            @fclose($fh);
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    private static function writeSecureCache(string $file, array $payload): void
    {
        $dir = dirname($file);
        if (is_link($dir) || !is_dir($dir) || is_link($file)) {
            return;
        }
        $lockFile = $file . '.lock';
        if (is_link($lockFile)) {
            return;
        }
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(8));
        $oldUmask = umask(0077);
        $lockFh = @fopen($lockFile, 'c+');
        try {
            if ($lockFh !== false) {
                @chmod($lockFile, 0600);
                @flock($lockFh, LOCK_EX);
            }
            $fh = @fopen($tmp, 'xb');
            if ($fh === false) {
                return;
            }
            @fwrite($fh, (string)json_encode($payload));
            @fclose($fh);
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
            }
        } finally {
            if ($lockFh !== false) {
                @flock($lockFh, LOCK_UN);
                @fclose($lockFh);
            }
            umask($oldUmask);
        }
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
