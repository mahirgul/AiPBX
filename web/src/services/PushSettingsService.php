<?php

require_once __DIR__ . '/push/PushService.php';
require_once __DIR__ . '/push/WebPushCrypto.php';
require_once __DIR__ . '/../repositories/PushSettingsRepository.php';
require_once __DIR__ . '/../pending_sync.php';
require_once __DIR__ . '/../audit_log.php';
require_once __DIR__ . '/../secret_box.php';

use App\Services\Push\PushService;
use App\Services\Push\FcmPushProvider;
use App\Services\Push\RelayPushProvider;
use App\Services\Push\WebPushCrypto;

/**
 * Admin → Push: Firebase (FCM, Android) and APNs (iOS) settings, validated and
 * stored in sys_settings (the keys encrypted), and the test push. Without a provider
 * the apps rely on their own connection (see docs/system-map.md, mobile apps).
 */
class PushSettingsService
{
    /**
     * Encrypts sensitive provider secrets at rest while leaving existing sb1: ciphertexts intact
     * so unchanged form saves do not produce spurious diffs.
     */
    private static function encryptSettingIfPlain(string $value): string
    {
        $value = trim($value);
        if ($value === '' || str_starts_with($value, 'sb1:')) {
            return $value;
        }
        return SecretBox::encrypt($value);
    }

    /**
     * Extract Firebase Android client parameters from a google-services.json payload.
     *
     * @return array{project_id: string, sender_id: string, app_id: string, api_key: string, package_name: string}|null
     */
    public static function parseGoogleServicesJson(string $raw): ?array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $projectInfo = $decoded['project_info'] ?? null;
        $clients = $decoded['client'] ?? null;
        if (!is_array($projectInfo) || !is_array($clients) || $clients === []) {
            return null;
        }

        $selected = null;
        foreach ($clients as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $pkg = (string)($entry['client_info']['android_client_info']['package_name'] ?? '');
            if ($pkg === 'com.mhrgl.AiPBX') {
                $selected = $entry;
                break;
            }
            if ($selected === null && strcasecmp($pkg, 'com.mhrgl.AiPBX') === 0) {
                $selected = $entry;
            }
        }
        if ($selected === null) {
            foreach ($clients as $entry) {
                if (is_array($entry)) {
                    $selected = $entry;
                    break;
                }
            }
        }
        if (!is_array($selected)) {
            return null;
        }

        $appId = trim((string)($selected['client_info']['mobilesdk_app_id'] ?? ''));
        $packageName = trim((string)($selected['client_info']['android_client_info']['package_name'] ?? ''));
        $apiKey = '';
        foreach (is_array($selected['api_key'] ?? null) ? $selected['api_key'] : [] as $keyEntry) {
            if (is_array($keyEntry) && trim((string)($keyEntry['current_key'] ?? '')) !== '') {
                $apiKey = trim((string)$keyEntry['current_key']);
                break;
            }
        }

        if ($appId === '' || $apiKey === '') {
            return null;
        }

        return [
            'project_id'   => trim((string)($projectInfo['project_id'] ?? '')),
            'sender_id'    => trim((string)($projectInfo['project_number'] ?? '')),
            'app_id'       => $appId,
            'api_key'      => $apiKey,
            'package_name' => $packageName,
        ];
    }

    /**
     * Validate and save push settings.
     */
    public static function saveSettings(array $post): array
    {
        $db = getDB();
        $current = PushSettingsRepository::currentSettings();

        $provider = trim($post['push_provider'] ?? 'none');
        if (!in_array($provider, ['none', 'relay', 'fcm'], true)) {
            $provider = 'none';
        }

        $enabled = isset($post['push_enabled']) && (string)$post['push_enabled'] === '1' ? '1' : '0';
        $privacyMode = array_key_exists('push_privacy_mode', $post)
            ? ((string)$post['push_privacy_mode'] === '1' ? '1' : '0')
            : ((string)($current['push_privacy_mode'] ?? '0') === '1' ? '1' : '0');
        $waitSeconds = max(3, min(30, (int)($post['push_wait_seconds'] ?? 15)));

        $rawRelayUrl = trim((string)($post['push_relay_url'] ?? ($current['push_relay_url'] ?? RelayPushProvider::DEFAULT_RELAY_URL)));
        $relayUrl = RelayPushProvider::normalizeRelayUrl($rawRelayUrl);
        if ($relayUrl === '') {
            return [
                'success' => false,
                'error' => t('srv_push.err_relay_url')
            ];
        }

        $projectId = trim($post['push_fcm_project_id'] ?? '');
        $appId = trim($post['push_fcm_app_id'] ?? '');
        $apiKey = trim($post['push_fcm_api_key'] ?? '');
        $senderId = trim($post['push_fcm_sender_id'] ?? '');

        $googleServicesRaw = trim((string)($post['push_fcm_google_services_json'] ?? ''));
        if ($googleServicesRaw !== '') {
            $parsedGs = self::parseGoogleServicesJson($googleServicesRaw);
            if ($parsedGs === null) {
                return [
                    'success' => false,
                    'error' => t('push.json_invalid')
                ];
            }
            if ($projectId === '' && $parsedGs['project_id'] !== '') {
                $projectId = $parsedGs['project_id'];
            }
            if ($appId === '') {
                $appId = $parsedGs['app_id'];
            }
            if ($apiKey === '') {
                $apiKey = $parsedGs['api_key'];
            }
            if ($senderId === '' && $parsedGs['sender_id'] !== '') {
                $senderId = $parsedGs['sender_id'];
            }
        }

        // Service Account handling: if left empty in form, retain existing
        $serviceAccountInput = trim($post['push_fcm_service_account'] ?? '');
        if ($serviceAccountInput !== '') {
            $parsed = json_decode($serviceAccountInput, true);
            if (!is_array($parsed) || empty($parsed['client_email']) || empty($parsed['private_key'])) {
                return [
                    'success' => false,
                    'error' => t('srv_push.err_json')
                ];
            }
            $serviceAccount = SecretBox::encrypt($serviceAccountInput);
            if (empty($projectId) && !empty($parsed['project_id'])) {
                $projectId = $parsed['project_id'];
            }
        } else {
            $serviceAccount = self::encryptSettingIfPlain((string)($current['push_fcm_service_account'] ?? ''));
        }

        // Apple Push Notification service (iOS app). Supports AiPBX Official Relay
        // ('relay'), direct self-signed APNs ('direct'), or disabled ('none').
        // Legacy callers/tests posting only push_apns_enabled=1 map cleanly to 'direct'.
        $apnsModeInput = trim((string)($post['push_apns_mode'] ?? ''));
        if ($apnsModeInput !== '') {
            $apnsMode = in_array($apnsModeInput, ['relay', 'direct', 'none'], true) ? $apnsModeInput : 'none';
            $apnsEnabled = ($apnsMode !== 'none') ? '1' : '0';
        } else {
            $apnsEnabled = (string)($post['push_apns_enabled'] ?? '0') === '1' ? '1' : '0';
            $apnsMode = ($apnsEnabled === '1') ? 'direct' : 'none';
        }
        $apnsKeyId = strtoupper(trim($post['push_apns_key_id'] ?? ''));
        $apnsTeamId = strtoupper(trim($post['push_apns_team_id'] ?? ''));
        $apnsBundleId = trim($post['push_apns_bundle_id'] ?? '') ?: 'mhrgl.AiPBX.bid';
        $apnsEnvironment = ($post['push_apns_environment'] ?? '') === 'sandbox' ? 'sandbox' : 'production';
        $apnsKeyInput = trim($post['push_apns_key'] ?? '');
        if ($apnsKeyInput !== '') {
            $pkey = @openssl_pkey_get_private($apnsKeyInput);
            $details = $pkey ? openssl_pkey_get_details($pkey) : false;
            if (!$details || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
                return [
                    'success' => false,
                    'error' => t('srv_push.err_apns_key')
                ];
            }
            $apnsKey = SecretBox::encrypt($apnsKeyInput);
        } else {
            $apnsKey = self::encryptSettingIfPlain((string)($current['push_apns_key'] ?? ''));
        }

        if ($enabled === '1' && $apnsMode === 'direct') {
            if (!preg_match('/^[A-Z0-9]{10}$/', $apnsKeyId) || !preg_match('/^[A-Z0-9]{10}$/', $apnsTeamId)) {
                return [
                    'success' => false,
                    'error' => t('srv_push.err_apns_ids')
                ];
            }
            if ($apnsKey === '') {
                return [
                    'success' => false,
                    'error' => t('srv_push.err_apns_key')
                ];
            }
        }

        if ($enabled === '1' && $provider === 'fcm') {
            if (empty($projectId) || !FcmPushProvider::isValidProjectId($projectId)) {
                return [
                    'success' => false,
                    'error' => t('srv_push.err_project')
                ];
            }
            if (empty($serviceAccount)) {
                return [
                    'success' => false,
                    'error' => t('srv_push.err_sa')
                ];
            }
        }

        $webEnabled = (string)($post['push_web_enabled'] ?? ($current['push_web_enabled'] ?? '0')) === '1' ? '1' : '0';
        $webSubject = trim((string)($post['push_web_vapid_subject'] ?? ($current['push_web_vapid_subject'] ?? 'mailto:admin@aipbx.local')));
        if ($webSubject === '' || (!str_starts_with($webSubject, 'mailto:') && !str_starts_with($webSubject, 'https://'))) {
            $webSubject = 'mailto:admin@aipbx.local';
        }
        $webPublic = trim((string)($current['push_web_vapid_public'] ?? ''));
        $webPrivate = trim((string)($current['push_web_vapid_private'] ?? ''));
        if ($webEnabled === '1' && ($webPublic === '' || $webPrivate === '' || !empty($post['regenerate_vapid']))) {
            $vapid = WebPushCrypto::generateVapidKeys();
            $webPublic = $vapid['public_key'];
            $webPrivate = SecretBox::encrypt($vapid['private_key']);
        } else {
            $webPrivate = self::encryptSettingIfPlain($webPrivate);
        }

        $newSettings = [
            'push_enabled' => $enabled,
            'push_provider' => $provider,
            'push_relay_url' => $relayUrl,
            'push_privacy_mode' => $privacyMode,
            'push_fcm_project_id' => $projectId,
            'push_fcm_service_account' => $serviceAccount,
            'push_fcm_app_id' => $appId,
            'push_fcm_api_key' => $apiKey,
            'push_fcm_sender_id' => $senderId,
            'push_wait_seconds' => (string)$waitSeconds,
            'push_apns_enabled' => $apnsEnabled,
            'push_apns_mode' => $apnsMode,
            'push_apns_key_id' => $apnsKeyId,
            'push_apns_team_id' => $apnsTeamId,
            'push_apns_bundle_id' => $apnsBundleId,
            'push_apns_key' => $apnsKey,
            'push_apns_environment' => $apnsEnvironment,
            'push_web_enabled' => $webEnabled,
            'push_web_vapid_public' => $webPublic,
            'push_web_vapid_private' => $webPrivate,
            'push_web_vapid_subject' => $webSubject,
        ];

        $changed = false;
        $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');

        foreach ($newSettings as $k => $v) {
            if (($current[$k] ?? '') !== $v) {
                $changed = true;
            }
            $stmt->execute([$k, $v]);
        }

        if ($changed) {
            resetSystemSettingsCache();
            RelayPushProvider::clearMemoryCache();
            PushService::setProvider(null);
            writeAuditLog('general_dialplan', 'sys_settings', 'push_settings', 'Mobile push settings', 'update', $_SESSION['user_id'] ?? null);
            // The push settings affect the extensions' dial lines
            // (buildExtensionDialLines) → the general dialplan must be
            // regenerated. The previous markPendingSync('dialplan') call used a
            // domain that does not exist and too few arguments: saving died with
            // ArgumentCountError.
            markPendingSync('general_dialplan', 'sys_settings', 'push_settings', 'Mobile push settings', 'update', $_SESSION['user_id'] ?? null);
        }

        return [
            'success' => true,
            'message' => t('srv_push.saved')
        ];
    }

    /**
     * Explicit opt-in helper for fresh installations: enables the official
     * stateless AiPBX Push Relay for both Android (FCM) and iOS (APNs + PushKit)
     * with an optional Privacy Mode toggle, while preserving any existing keys.
     */
    public static function enableOfficialRelay(bool $privacyMode = false): array
    {
        $current = PushSettingsRepository::currentSettings();
        $relayUrl = RelayPushProvider::normalizeRelayUrl((string)($current['push_relay_url'] ?? RelayPushProvider::DEFAULT_RELAY_URL));
        if ($relayUrl === '') {
            $relayUrl = RelayPushProvider::DEFAULT_RELAY_URL;
        }

        $post = [
            'push_enabled' => '1',
            'push_provider' => 'relay',
            'push_apns_mode' => 'relay',
            'push_relay_url' => $relayUrl,
            'push_privacy_mode' => $privacyMode ? '1' : '0',
            'push_wait_seconds' => (string)($current['push_wait_seconds'] ?? '15'),
            'push_fcm_project_id' => (string)($current['push_fcm_project_id'] ?? ''),
            'push_fcm_app_id' => (string)($current['push_fcm_app_id'] ?? ''),
            'push_fcm_api_key' => (string)($current['push_fcm_api_key'] ?? ''),
            'push_fcm_sender_id' => (string)($current['push_fcm_sender_id'] ?? ''),
            'push_apns_key_id' => (string)($current['push_apns_key_id'] ?? ''),
            'push_apns_team_id' => (string)($current['push_apns_team_id'] ?? ''),
            'push_apns_bundle_id' => (string)($current['push_apns_bundle_id'] ?? 'mhrgl.AiPBX.bid'),
            'push_apns_environment' => (string)($current['push_apns_environment'] ?? 'production'),
            'push_web_enabled' => (string)($current['push_web_enabled'] ?? '0'),
            'push_web_vapid_subject' => (string)($current['push_web_vapid_subject'] ?? 'mailto:admin@aipbx.local'),
        ];

        $res = self::saveSettings($post);
        if (!empty($res['success'])) {
            $res['message'] = t('srv_push.relay_enabled');
        }
        return $res;
    }

    /**
     * Send a test push notification to an extension or specific token.
     */
    public static function testPush(string $target, string $type = 'extension'): array
    {
        $provider = PushService::getProvider();
        if (!$provider->isConfigured()) {
            return [
                'success' => false,
                'message' => t('srv_push.err_not_configured')
            ];
        }

        $payload = [
            'action' => 'test_push',
            'title' => 'AI PBX Test Bildirimi',
            'body' => sprintf(t('srv_push.test_body'), formatTime(null, true)),
            'timestamp' => (string)time()
        ];

        if ($type === 'token') {
            return $provider->sendToToken($target, $payload);
        }

        $res = $provider->sendToExtension($target, $payload);
        if ($res['success']) {
            return [
                'success' => true,
                'message' => sprintf(t('srv_push.test_ok'), $res['delivered'])
            ];
        }

        $errStr = !empty($res['errors']) ? implode(', ', $res['errors']) : ($res['message'] ?? t('common.unknown_error'));
        return [
            'success' => false,
            'message' => sprintf(t('srv_push.err_send'), $errStr)
        ];
    }
}
