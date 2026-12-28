<?php

namespace App\Services\Push;

use PDO;

require_once __DIR__ . '/PushProviderInterface.php';
require_once __DIR__ . '/ApnsPushProvider.php';
require_once __DIR__ . '/WebPushProvider.php';
require_once __DIR__ . '/../../../config.php';

/**
 * Stateless Push Relay provider for self-hosted AiPBX servers delivering
 * notifications to the official App Store / TestFlight iOS app (APNs + VoIP
 * PushKit) and official Google Play Android app (FCM HTTP v1) without needing
 * private Apple .p8 or Firebase Service Account keys on each PBX.
 *
 * Each instance represents one channel ('apns' or 'fcm') so
 * CompositePushProvider routes tokens by shape automatically.
 */
class RelayPushProvider implements PushProviderInterface
{
    public const DEFAULT_RELAY_URL = 'https://push.aipbx.bid';
    private const CONFIG_CACHE_TTL = 21600; // 6 hours
    private const CONFIG_CACHE_KEY = 'push_relay_fcm_cache';

    private string $channel;
    private string $relayUrl;

    /** @var array<string, array{project_id: string, app_id: string, api_key: string, sender_id: string, fetched_at: int}> */
    private static array $memoryConfigCache = [];

    public function __construct(string $channel = 'apns', string $relayUrl = '')
    {
        $this->channel = $channel === 'fcm' ? 'fcm' : 'apns';
        $rawUrl = trim($relayUrl !== '' ? $relayUrl : (string)getSystemSetting('push_relay_url', self::DEFAULT_RELAY_URL));
        $this->relayUrl = self::normalizeRelayUrl($rawUrl);
    }

    public function getIdentifier(): string
    {
        return $this->channel;
    }

    public function getRelayUrl(): string
    {
        return $this->relayUrl;
    }

    public static function normalizeRelayUrl(string $url): string
    {
        $clean = rtrim(trim($url), '/');
        if ($clean === '') {
            return self::DEFAULT_RELAY_URL;
        }
        $resolve = [];
        if (!WebPushProvider::isValidEndpoint($clean, $resolve, false)) {
            return '';
        }
        $parts = parse_url($clean);
        if (!is_array($parts) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        return $clean;
    }

    public function isConfigured(): bool
    {
        return $this->relayUrl !== '';
    }

    public function sendToExtension(string $extension, array $payload = []): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'delivered' => 0,
                'failed' => 0,
                'errors' => ['Push relay URL is invalid or not configured.'],
            ];
        }

        $cleanExt = preg_replace('/[^0-9]/', '', $extension);
        if ($cleanExt === '') {
            return ['success' => false, 'delivered' => 0, 'failed' => 0, 'errors' => ['Invalid extension number.']];
        }

        $db = getDB();
        if ($this->channel === 'apns') {
            $stmt = $db->prepare("SELECT id, fcm_token, voip_token
                                  FROM sys_mobile_devices
                                  WHERE extension = ? AND is_active = 1 AND push_type = 'apns'
                                  ORDER BY updated_at DESC");
            $stmt->execute([$cleanExt]);
            $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $delivered = 0;
            $failed = 0;
            $errors = [];
            $action = (string)($payload['action'] ?? 'incoming_call');
            foreach ($devices as $device) {
                $voipToken = trim((string)($device['voip_token'] ?? ''));
                $alertToken = trim((string)($device['fcm_token'] ?? ''));
                if ($action === 'incoming_call' && ApnsPushProvider::looksLikeApnsToken($voipToken)) {
                    $res = $this->sendViaRelay($voipToken, $payload, true);
                } elseif (ApnsPushProvider::looksLikeApnsToken($alertToken)) {
                    $res = $this->sendViaRelay($alertToken, $payload, false);
                } else {
                    continue;
                }
                if ($res['success']) {
                    $delivered++;
                } else {
                    $failed++;
                    $errors[] = "Device {$device['id']}: " . ($res['message'] ?? $res['error'] ?? 'Unknown error');
                }
            }
            return [
                'success' => $delivered > 0 || ($failed === 0),
                'delivered' => $delivered,
                'failed' => $failed,
                'errors' => $errors,
            ];
        }

        $stmt = $db->prepare("SELECT id, fcm_token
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
                'message' => 'No active mobile devices registered for extension ' . $cleanExt,
            ];
        }

        $delivered = 0;
        $failed = 0;
        $errors = [];
        foreach ($devices as $device) {
            $token = trim((string)($device['fcm_token'] ?? ''));
            if ($token === '' || str_starts_with($token, 'revoked:')) {
                continue;
            }
            $res = $this->sendViaRelay($token, $payload, false);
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
            'errors' => $errors,
        ];
    }

    public function sendToToken(string $token, array $payload = []): array
    {
        return $this->sendViaRelay(trim($token), $payload, false);
    }

    /**
     * Build the relay JSON request body. Kept public for unit tests.
     *
     * @return array{platform: string, voip: bool, token: string, payload: array<string, string>}
     */
    public function buildRelayBody(string $token, array $payload, bool $voip): array
    {
        $cleanPayload = [];
        foreach ($payload as $k => $v) {
            if ($k !== 'aps' && is_string($k) && is_scalar($v)) {
                $cleanPayload[$k] = (string)$v;
            }
        }
        if (!isset($cleanPayload['action']) || $cleanPayload['action'] === '') {
            $cleanPayload['action'] = 'incoming_call';
        }
        if (!isset($cleanPayload['timestamp'])) {
            $cleanPayload['timestamp'] = (string)time();
        }
        return [
            'platform' => $this->channel,
            'voip' => $this->channel === 'apns' && $voip,
            'token' => $token,
            'payload' => $cleanPayload,
        ];
    }

    private function sendViaRelay(string $token, array $payload, bool $voip): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Push relay is not configured.', 'error' => 'NOT_CONFIGURED'];
        }
        if ($token === '') {
            return ['success' => false, 'message' => 'Empty device token.', 'error' => 'INVALID_TOKEN'];
        }
        if ($this->channel === 'apns' && !ApnsPushProvider::looksLikeApnsToken($token)) {
            return ['success' => false, 'message' => 'Not an APNs device token.', 'error' => 'BadDeviceToken'];
        }

        $endpoint = $this->relayUrl . '/v1/push';
        $resolve = [];
        if (!WebPushProvider::isValidEndpoint($endpoint, $resolve, true)) {
            return ['success' => false, 'message' => 'Push relay endpoint blocked or unresolvable.', 'error' => 'INVALID_ENDPOINT'];
        }

        $body = $this->buildRelayBody($token, $payload, $voip);
        $ch = curl_init($endpoint);
        if ($ch === false) {
            return ['success' => false, 'message' => 'Failed to initialize cURL.', 'error' => 'NETWORK_ERROR'];
        }

        $response = '';
        $receivedBytes = 0;
        $maxBytes = 16384;
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=UTF-8',
                'Accept: application/json',
                'User-Agent: AiPBX-PushClient/1.0',
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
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
        ];
        if ($resolve !== []) {
            $opts[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($ok === false) {
            return ['success' => false, 'message' => 'Push relay network error: ' . $curlErr, 'error' => 'NETWORK_ERROR'];
        }

        $json = json_decode((string)$response, true);
        if (!is_array($json)) {
            return ['success' => false, 'message' => "Push relay HTTP {$httpCode}", 'error' => "HTTP_{$httpCode}"];
        }

        if ($httpCode === 200 && !empty($json['success'])) {
            return ['success' => true, 'message' => (string)($json['message'] ?? 'Push delivered via relay.')];
        }

        if (!empty($json['unregistered'])) {
            $this->forgetToken($token, $voip);
        }

        $err = (string)($json['error'] ?? "HTTP_{$httpCode}");
        return [
            'success' => false,
            'message' => (string)($json['message'] ?? "Relay push error [{$err}]"),
            'error' => $err,
        ];
    }

    private function forgetToken(string $token, bool $voip): void
    {
        try {
            $db = getDB();
            if ($this->channel === 'apns') {
                if ($voip) {
                    $db->prepare("UPDATE sys_mobile_devices SET voip_token = NULL, updated_at = NOW() WHERE voip_token = ?")
                       ->execute([$token]);
                } else {
                    $db->prepare("UPDATE sys_mobile_devices SET is_active = 0, updated_at = NOW() WHERE fcm_token = ? AND push_type = 'apns'")
                       ->execute([$token]);
                }
            } else {
                $db->prepare("UPDATE sys_mobile_devices SET is_active = 0, updated_at = NOW() WHERE fcm_token = ? AND (push_type IS NULL OR push_type <> 'apns')")
                   ->execute([$token]);
            }
        } catch (\Throwable $e) {
            // Ignored
        }
    }

    /**
     * Fetches the public Firebase client parameters from the push relay (/v1/config)
     * and caches them in memory + sys_settings (6h TTL). Contains zero secrets:
     * only the public client identifiers Android needs to initialize FirebaseMessaging.
     *
     * @return array{project_id: string, app_id: string, api_key: string, sender_id: string}|null
     */
    public static function fetchFcmClientConfig(?string $relayUrl = null, bool $forceRefresh = false): ?array
    {
        $rawUrl = trim($relayUrl ?? (string)getSystemSetting('push_relay_url', self::DEFAULT_RELAY_URL));
        $base = self::normalizeRelayUrl($rawUrl);
        if ($base === '') {
            return null;
        }

        $now = time();
        if (!$forceRefresh && isset(self::$memoryConfigCache[$base])) {
            $mem = self::$memoryConfigCache[$base];
            if (($now - $mem['fetched_at']) < self::CONFIG_CACHE_TTL) {
                return [
                    'project_id' => $mem['project_id'],
                    'app_id' => $mem['app_id'],
                    'api_key' => $mem['api_key'],
                    'sender_id' => $mem['sender_id'],
                ];
            }
        }

        $dbCached = null;
        $rawCache = (string)getSystemSetting(self::CONFIG_CACHE_KEY, '');
        if ($rawCache !== '') {
            $decoded = json_decode($rawCache, true);
            if (
                is_array($decoded)
                && ($decoded['relay_url'] ?? '') === $base
                && !empty($decoded['project_id'])
                && !empty($decoded['app_id'])
                && !empty($decoded['api_key'])
            ) {
                $dbCached = [
                    'project_id' => (string)$decoded['project_id'],
                    'app_id' => (string)$decoded['app_id'],
                    'api_key' => (string)$decoded['api_key'],
                    'sender_id' => (string)($decoded['sender_id'] ?? ''),
                    'fetched_at' => (int)($decoded['fetched_at'] ?? 0),
                ];
                if (!$forceRefresh && ($now - $dbCached['fetched_at']) < self::CONFIG_CACHE_TTL) {
                    self::$memoryConfigCache[$base] = $dbCached;
                    return [
                        'project_id' => $dbCached['project_id'],
                        'app_id' => $dbCached['app_id'],
                        'api_key' => $dbCached['api_key'],
                        'sender_id' => $dbCached['sender_id'],
                    ];
                }
            }
        }

        $endpoint = $base . '/v1/config';
        $resolve = [];
        if (!WebPushProvider::isValidEndpoint($endpoint, $resolve, true)) {
            return $dbCached !== null ? [
                'project_id' => $dbCached['project_id'],
                'app_id' => $dbCached['app_id'],
                'api_key' => $dbCached['api_key'],
                'sender_id' => $dbCached['sender_id'],
            ] : null;
        }

        $ch = curl_init($endpoint);
        if ($ch === false) {
            return $dbCached !== null ? [
                'project_id' => $dbCached['project_id'],
                'app_id' => $dbCached['app_id'],
                'api_key' => $dbCached['api_key'],
                'sender_id' => $dbCached['sender_id'],
            ] : null;
        }

        $response = '';
        $receivedBytes = 0;
        $maxBytes = 16384;
        $opts = [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: AiPBX-PushClient/1.0'],
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$receivedBytes, $maxBytes): int {
                $len = strlen($chunk);
                $receivedBytes += $len;
                if ($receivedBytes > $maxBytes) {
                    return 0;
                }
                $response .= $chunk;
                return $len;
            },
        ];
        if ($resolve !== []) {
            $opts[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($ok !== false && $httpCode === 200) {
            $json = json_decode($response, true);
            $fcm = is_array($json['fcm'] ?? null) ? $json['fcm'] : null;
            if (
                $fcm !== null
                && !empty($fcm['enabled'])
                && !empty($fcm['project_id'])
                && !empty($fcm['app_id'])
                && !empty($fcm['api_key'])
            ) {
                $fresh = [
                    'project_id' => trim((string)$fcm['project_id']),
                    'app_id' => trim((string)$fcm['app_id']),
                    'api_key' => trim((string)$fcm['api_key']),
                    'sender_id' => trim((string)($fcm['sender_id'] ?? '')),
                    'fetched_at' => $now,
                ];
                self::$memoryConfigCache[$base] = $fresh;
                try {
                    $toStore = json_encode($fresh + ['relay_url' => $base], JSON_UNESCAPED_SLASHES);
                    if (is_string($toStore)) {
                        getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                            ->execute([self::CONFIG_CACHE_KEY, $toStore]);
                    }
                } catch (\Throwable $e) {
                    // Cache write failure is non-fatal
                }
                return [
                    'project_id' => $fresh['project_id'],
                    'app_id' => $fresh['app_id'],
                    'api_key' => $fresh['api_key'],
                    'sender_id' => $fresh['sender_id'],
                ];
            }
        }

        return $dbCached !== null ? [
            'project_id' => $dbCached['project_id'],
            'app_id' => $dbCached['app_id'],
            'api_key' => $dbCached['api_key'],
            'sender_id' => $dbCached['sender_id'],
        ] : null;
    }

    public static function clearMemoryCache(): void
    {
        self::$memoryConfigCache = [];
    }
}
