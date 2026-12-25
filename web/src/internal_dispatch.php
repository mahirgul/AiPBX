<?php
/**
 * Loopback HTTPS dispatch for CLI scripts executed under the `asterisk` user
 * (`bin/feature_code_action.php`, `bin/push_dispatcher.php`,
 * `bin/voicemail_notify.php`, `bin/ai_request.php`).
 *
 * Asterisk runs with `-G asterisk` and cannot read `www-data`-only secrets
 * (`/var/lib/aipbx/settings.key`, `/etc/aipbx/ai.token`) or write dialplan
 * files owned by `www-data`. Requests are authenticated with an HMAC derived
 * from `/etc/ai-pbx.env` (same boundary as `api/voicemail_ai.php`).
 */

declare(strict_types=1);

require_once __DIR__ . '/core/PortalSecrets.php';

/** True when the current process runs as the portal user (`www-data`) or `root`. */
function internalDispatchIsPortalUser(): bool
{
    if (!function_exists('posix_getpwuid') || !function_exists('posix_geteuid')) {
        return true;
    }
    $pw = posix_getpwuid(posix_geteuid());
    $user = is_array($pw) ? $pw['name'] : '';
    return $user === 'www-data' || $user === 'root';
}

/** Shared HMAC token for `X-AiPBX-Internal` on `/api/internal_dispatch.php`. */
function internalDispatchToken(): string
{
    return hash_hmac('sha256', 'internal:asterisk-dispatch', PortalSecrets::mobileTokenSecret());
}

/**
 * Sends one signed internal action to the local portal (`www-data`).
 *
 * @param array<string, mixed> $payload
 * @return array<string, mixed>|null Decoded JSON response, or null on transport/HTTP failure.
 */
function internalDispatchCall(string $action, array $payload, int $timeout = 10): ?array
{
    $body = json_encode(['action' => $action, 'payload' => $payload], JSON_UNESCAPED_UNICODE);
    if (!is_string($body)) {
        return null;
    }
    $rawPort = function_exists('getSystemSetting') ? (int) getSystemSetting('portal_https_port', '443') : 443;
    $portalPort = ($rawPort >= 1 && $rawPort <= 65535) ? $rawPort : 443;
    $ch = curl_init('https://127.0.0.1:' . $portalPort . '/api/internal_dispatch.php');
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-AiPBX-Internal: ' . internalDispatchToken(),
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => max(2, $timeout),
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_PROXY => '',
        // The portal certificate is issued for the external hostname, not 127.0.0.1.
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if (!is_string($raw) || $status !== 200) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}
