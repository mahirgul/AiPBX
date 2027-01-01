<?php

namespace App\Services\Push;

require_once __DIR__ . '/PushProviderInterface.php';
require_once __DIR__ . '/NullPushProvider.php';
require_once __DIR__ . '/FcmPushProvider.php';
require_once __DIR__ . '/ApnsPushProvider.php';
require_once __DIR__ . '/RelayPushProvider.php';
require_once __DIR__ . '/WebPushProvider.php';
require_once __DIR__ . '/CompositePushProvider.php';
require_once __DIR__ . '/../../../config.php';

/**
 * Picks the push provider from the settings: Android (AiPBX Relay or Direct
 * FCM), iOS (AiPBX Relay or Direct APNs), and Web Push (VAPID), combined when
 * multiple channels are on, NullPushProvider otherwise.
 */
class PushService
{
    private static ?PushProviderInterface $providerInstance = null;

    /**
     * Resolve effective iOS APNs mode ('relay' | 'direct' | 'none'), honoring
     * legacy rows where push_apns_enabled=1 existed before push_apns_mode.
     */
    public static function resolvedApnsMode(): string
    {
        $enabled = (string)getSystemSetting('push_apns_enabled', '0') === '1';
        $mode = trim((string)getSystemSetting('push_apns_mode', ''));
        if (!$enabled) {
            return 'none';
        }
        if (in_array($mode, ['relay', 'direct', 'none'], true)) {
            return $mode;
        }
        $hasKey = trim((string)getSystemSetting('push_apns_key', '')) !== '';
        return $hasKey ? 'direct' : 'relay';
    }

    /**
     * Get active push provider according to system settings.
     */
    public static function getProvider(): PushProviderInterface
    {
        if (self::$providerInstance !== null) {
            return self::$providerInstance;
        }

        if (!self::isEnabled()) {
            self::$providerInstance = new NullPushProvider();
            return self::$providerInstance;
        }

        // Android (Relay or Direct FCM), iOS (Relay or Direct APNs), and Browser/PWA (Web Push) are independent channels.
        $providers = [];
        $androidProvider = (string)getSystemSetting('push_provider', 'none');
        if ($androidProvider === 'relay') {
            $providers[] = new RelayPushProvider('fcm');
        } elseif ($androidProvider === 'fcm') {
            $providers[] = new FcmPushProvider();
        }

        $apnsMode = self::resolvedApnsMode();
        if ($apnsMode === 'relay') {
            $providers[] = new RelayPushProvider('apns');
        } elseif ($apnsMode === 'direct') {
            $providers[] = new ApnsPushProvider();
        }

        if ((string)getSystemSetting('push_web_enabled', '0') === '1') {
            $providers[] = new WebPushProvider();
        }

        if ($providers === []) {
            self::$providerInstance = new NullPushProvider();
        } elseif (count($providers) === 1) {
            self::$providerInstance = $providers[0];
        } else {
            self::$providerInstance = new CompositePushProvider($providers);
        }
        return self::$providerInstance;
    }

    /**
     * The push layer is on and at least one channel (Android, iOS, or Web Push) is selected.
     * The dialplan uses it to decide whether to wake mobile devices.
     */
    public static function isEnabled(): bool
    {
        if ((string)getSystemSetting('push_enabled', '0') !== '1') {
            return false;
        }
        $androidProvider = (string)getSystemSetting('push_provider', 'none');
        return in_array($androidProvider, ['relay', 'fcm'], true)
            || self::resolvedApnsMode() !== 'none'
            || (string)getSystemSetting('push_web_enabled', '0') === '1';
    }

    /**
     * Override provider instance for unit tests.
     */
    public static function setProvider(?PushProviderInterface $provider): void
    {
        self::$providerInstance = $provider;
    }
}
