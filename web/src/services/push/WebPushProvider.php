<?php

declare(strict_types=1);

namespace App\Services\Push;

use PDO;
use Throwable;

require_once __DIR__ . '/PushProviderInterface.php';
require_once __DIR__ . '/WebPushCrypto.php';
require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/../../secret_box.php';

/**
 * Sends encrypted Web Push (VAPID / RFC 8291) notifications to browser & PWA
 * softphone subscriptions stored in web_push_subscriptions.
 */
class WebPushProvider implements PushProviderInterface
{
    private string $publicKey;
    private string $privateKey;
    private string $subject;

    public function __construct(string $publicKey = '', string $privateKey = '', string $subject = '')
    {
        $this->publicKey = trim($publicKey ?: (string)getSystemSetting('push_web_vapid_public', ''));
        $rawPrivateKey = trim($privateKey ?: (string)getSystemSetting('push_web_vapid_private', ''));
        if (str_starts_with($rawPrivateKey, 'sb1:')) {
            $rawPrivateKey = \SecretBox::decrypt($rawPrivateKey);
        }
        $this->privateKey = $rawPrivateKey;
        $this->subject = trim($subject ?: (string)getSystemSetting('push_web_vapid_subject', 'mailto:admin@aipbx.local'));
        if ($this->subject === '') {
            $this->subject = 'mailto:admin@aipbx.local';
        }
    }

    public function getIdentifier(): string
    {
        return 'webpush';
    }

    public function isConfigured(): bool
    {
        return $this->publicKey !== '' && $this->privateKey !== '';
    }

    public function sendToExtension(string $extension, array $payload = []): array
    {
        if (!$this->isConfigured()) {
            return [
                'success'   => false,
                'delivered' => 0,
                'failed'    => 0,
                'errors'    => ['Web Push provider is not configured (missing VAPID keys).'],
            ];
        }

        $cleanExt = preg_replace('/[^0-9A-Za-z_-]/', '', $extension);
        if ($cleanExt === '') {
            return ['success' => false, 'delivered' => 0, 'failed' => 0, 'errors' => ['Invalid extension']];
        }

        try {
            $pdo = getDB();
            $stmt = $pdo->prepare(
                'SELECT id, endpoint, p256dh, auth
                 FROM web_push_subscriptions
                 WHERE extension = ?
                 ORDER BY last_seen_at DESC, id DESC
                 LIMIT 10'
            );
            $stmt->execute([$cleanExt]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['success' => false, 'delivered' => 0, 'failed' => 0, 'errors' => [$e->getMessage()]];
        }

        if ($rows === []) {
            return ['success' => true, 'delivered' => 0, 'failed' => 0, 'errors' => []];
        }

        $delivered = 0;
        $failed = 0;
        $errors = [];
        $startedAt = microtime(true);
        $budgetSeconds = 12.0;

        foreach ($rows as $row) {
            if ((microtime(true) - $startedAt) >= $budgetSeconds) {
                $errors[] = 'Web Push dispatch time budget exceeded.';
                break;
            }
            $res = $this->sendToSubscription(
                (string)$row['endpoint'],
                (string)$row['p256dh'],
                (string)$row['auth'],
                $payload
            );
            if ($res['success']) {
                $delivered++;
                $this->touchSubscription((int)$row['id'], null);
            } else {
                $failed++;
                $errors[] = (string)($res['error'] ?? 'Web Push failed');
                if (!empty($res['gone'])) {
                    $this->deleteSubscription((int)$row['id']);
                } else {
                    $this->touchSubscription((int)$row['id'], (string)($res['error'] ?? 'Send failed'));
                }
            }
        }

        return [
            'success'   => $delivered > 0 || $failed === 0,
            'delivered' => $delivered,
            'failed'    => $failed,
            'errors'    => $errors,
        ];
    }

    public function sendToToken(string $token, array $payload = []): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => '', 'error' => 'Web Push provider is not configured.'];
        }

        $decoded = json_decode($token, true);
        if (is_array($decoded) && !empty($decoded['endpoint']) && !empty($decoded['p256dh']) && !empty($decoded['auth'])) {
            return $this->sendToSubscription(
                (string)$decoded['endpoint'],
                (string)$decoded['p256dh'],
                (string)$decoded['auth'],
                $payload
            );
        }

        return ['success' => false, 'message' => '', 'error' => 'Invalid Web Push subscription payload.'];
    }

    /**
     * @return array{success: bool, message: string, error: ?string, gone?: bool}
     */
    public function sendToSubscription(string $endpoint, string $p256dh, string $auth, array $payload = []): array
    {
        $curlResolve = [];
        if (!self::isValidEndpoint($endpoint, $curlResolve, true)) {
            return ['success' => false, 'message' => '', 'error' => 'Invalid HTTPS push endpoint.', 'gone' => true];
        }

        try {
            $json = json_encode($this->normalizePayload($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return ['success' => false, 'message' => '', 'error' => 'Failed to encode push payload.'];
            }

            $encrypted = WebPushCrypto::encryptPayload($json, $p256dh, $auth);
            $vapidAuth = WebPushCrypto::buildVapidAuthHeader(
                $endpoint,
                $this->subject,
                $this->publicKey,
                $this->privateKey
            );
        } catch (Throwable $e) {
            return ['success' => false, 'message' => '', 'error' => $e->getMessage()];
        }

        $ch = curl_init($endpoint);
        if ($ch === false) {
            return ['success' => false, 'message' => '', 'error' => 'Failed to initialize cURL.'];
        }

        $ttl = isset($payload['ttl']) ? max(0, min(86400, (int)$payload['ttl'])) : 60;
        $eventType = (string)($payload['type'] ?? $payload['action'] ?? '');
        $urgency = $eventType === 'incoming_call' ? 'high' : 'normal';

        $responseBody = '';
        $receivedBytes = 0;
        $maxStoreBytes = 65536;
        $maxTotalBytes = 262144;

        $curlOpts = [
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => $encrypted['body'],
            CURLOPT_RETURNTRANSFER  => false,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROXY           => '',
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_CONNECTTIMEOUT  => 3,
            CURLOPT_TIMEOUT         => 5,
            CURLOPT_HTTPHEADER      => [
                'Authorization: ' . $vapidAuth,
                'Content-Encoding: ' . $encrypted['content_encoding'],
                'Content-Type: ' . $encrypted['content_type'],
                'TTL: ' . $ttl,
                'Urgency: ' . $urgency,
            ],
            CURLOPT_WRITEFUNCTION   => static function ($handle, string $chunk) use (&$responseBody, &$receivedBytes, $maxStoreBytes, $maxTotalBytes): int {
                $len = strlen($chunk);
                $receivedBytes += $len;
                if ($receivedBytes > $maxTotalBytes) {
                    return 0;
                }
                $rem = $maxStoreBytes - strlen($responseBody);
                if ($rem > 0) {
                    $responseBody .= substr($chunk, 0, $rem);
                }
                return $len;
            },
        ];
        if (!empty($curlResolve)) {
            $curlOpts[CURLOPT_RESOLVE] = $curlResolve;
        }
        curl_setopt_array($ch, $curlOpts);

        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($ok === false) {
            return ['success' => false, 'message' => '', 'error' => $curlErr ?: 'Web Push network error.'];
        }
        if ($code >= 200 && $code < 300) {
            return ['success' => true, 'message' => 'HTTP ' . $code, 'error' => null];
        }
        $gone = ($code === 404 || $code === 410);
        return [
            'success' => false,
            'message' => '',
            'error'   => 'Push service returned HTTP ' . $code,
            'gone'    => $gone,
        ];
    }

    private static function isPublicRoutableIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            $flags |= FILTER_FLAG_GLOBAL_RANGE;
        }
        if (strlen($bin) === 16) {
            // Unwrap IPv4-mapped IPv6 (::ffff:0:0/96)
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $mapped = @inet_ntop(substr($bin, 12));
                return is_string($mapped) && self::isPublicRoutableIp($mapped);
            }
            // Reject unspecified :: and loopback ::1
            if ($bin === str_repeat("\x00", 16) || $bin === (str_repeat("\x00", 15) . "\x01")) {
                return false;
            }
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            // Reject fc00::/7 (ULA), fe80::/10 (link-local), ff00::/8 (multicast)
            if (($b0 & 0xFE) === 0xFC || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) || $b0 === 0xFF) {
                return false;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
        }

        $b = array_values(unpack('C4', $bin) ?: []);
        if (count($b) !== 4) {
            return false;
        }
        // Reject 0.0.0.0/8, 10.0.0.0/8, 100.64.0.0/10 (CGNAT / 100.100.100.200),
        // 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16, 224.0.0.0/4+
        if (
            $b[0] === 0
            || $b[0] === 10
            || ($b[0] === 100 && ($b[1] & 0xC0) === 64)
            || $b[0] === 127
            || ($b[0] === 169 && $b[1] === 254)
            || ($b[0] === 172 && $b[1] >= 16 && $b[1] <= 31)
            || ($b[0] === 192 && $b[1] === 168)
            || $b[0] >= 224
        ) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    public static function isValidEndpoint(string $endpoint, ?array &$curlResolve = null, bool $requireDns = false): bool
    {
        $curlResolve = [];
        if (
            $endpoint === ''
            || str_contains($endpoint, "\0")
            || str_contains($endpoint, "\r")
            || str_contains($endpoint, "\n")
            || filter_var($endpoint, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $parts = parse_url($endpoint);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($scheme !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $rawHost = (string)($parts['host'] ?? '');
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $rawHost = substr($rawHost, 1, -1);
        }
        $host = rtrim(strtolower($rawHost), '.');
        if ($host === '') {
            return false;
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : 443;
        if ($port !== 443) {
            return false;
        }

        if (
            $host === 'localhost'
            || $host === 'localhost.localdomain'
            || $host === 'metadata.google.internal'
            || $host === 'metadata.goog'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicRoutableIp($host)) {
                return false;
            }
            return true;
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip']) && is_string($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        if ($ips === [] && $records === false) {
            $v4s = @gethostbynamel($host);
            if (is_array($v4s)) {
                $ips = $v4s;
            }
        }

        if ($ips === []) {
            return !$requireDns;
        }

        foreach ($ips as $ip) {
            if (!self::isPublicRoutableIp($ip)) {
                return false;
            }
        }
        $pinHost = strtolower($rawHost);
        $formattedIps = array_map(
            static fn(string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            array_values(array_unique($ips))
        );
        $curlResolve[] = "{$pinHost}:{$port}:" . implode(',', $formattedIps);
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePayload(array $payload): array
    {
        $type = (string)($payload['type'] ?? $payload['action'] ?? 'notification');
        $callerNumber = (string)($payload['caller_number'] ?? $payload['caller_id'] ?? '');
        $callerName = trim((string)($payload['caller_name'] ?? ''));
        $caller = $callerName !== '' ? $callerName : $callerNumber;
        $isChatLike = in_array($type, ['chat_message', 'new_message', 'external_message', 'group_created', 'group_member_added'], true);
        $title = (string)($payload['title'] ?? match (true) {
            $type === 'incoming_call' => $caller !== '' ? 'Incoming call: ' . $caller : 'Incoming call',
            $isChatLike               => (string)($payload['sender_name'] ?? 'New message'),
            $type === 'voicemail'     => 'New voicemail',
            default                   => 'AiPBX',
        });
        $body = (string)($payload['body'] ?? match (true) {
            $type === 'incoming_call' => $callerNumber !== '' ? $callerNumber : 'Tap to answer in AiPBX',
            $isChatLike               => (string)($payload['preview'] ?? 'New chat message'),
            $type === 'voicemail'     => $callerNumber !== '' ? $callerNumber : 'New voicemail message',
            default                   => (string)($payload['message'] ?? ''),
        });

        $appSlug = trim((string)($payload['app_slug'] ?? $payload['external_channel'] ?? ($type === 'external_message' ? ($payload['channel'] ?? '') : '')));
        $appFocus = trim((string)($payload['app_focus'] ?? $payload['external_thread_id'] ?? ($type === 'external_message' ? ($payload['thread_id'] ?? '') : '')));
        $convId = (int)($payload['conversation_id'] ?? 0);

        if ($appSlug !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/D', $appSlug) === 1) {
            $defaultUrl = '/apps/' . $appSlug;
            if ($appFocus !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $appFocus) === 1) {
                $defaultUrl .= '?focus=' . rawurlencode($appFocus);
            }
        } elseif ($isChatLike) {
            $defaultUrl = '/chat';
        } else {
            $defaultUrl = '/my-phone';
        }
        $rawUrl = trim((string)($payload['url'] ?? ''));
        $safeUrl = ($rawUrl !== '' && preg_match('#^/(?!/)[^\x00-\x1f\x7f\\\\]*$#D', $rawUrl) === 1)
            ? $rawUrl
            : $defaultUrl;

        $defaultTag = $type;
        if ($appSlug !== '' && $appFocus !== '') {
            $defaultTag = 'ext_' . preg_replace('/[^A-Za-z0-9._:-]/', '_', $appSlug . '_' . $appFocus);
        } elseif ($convId > 0) {
            $defaultTag = 'chat_' . $convId;
        }

        return [
            'type'  => $type,
            'title' => $title,
            'body'  => $body,
            'tag'   => (string)($payload['tag'] ?? $defaultTag),
            'url'   => $safeUrl,
        ];
    }

    private function touchSubscription(int $id, ?string $error): void
    {
        try {
            $pdo = getDB();
            $stmt = $pdo->prepare(
                'UPDATE web_push_subscriptions SET last_seen_at = NOW(), last_error = ? WHERE id = ?'
            );
            $stmt->execute([$error !== null ? substr($error, 0, 250) : null, $id]);
        } catch (Throwable) {
        }
    }

    private function deleteSubscription(int $id): void
    {
        try {
            $pdo = getDB();
            $pdo->prepare('DELETE FROM web_push_subscriptions WHERE id = ?')->execute([$id]);
        } catch (Throwable) {
        }
    }
}
