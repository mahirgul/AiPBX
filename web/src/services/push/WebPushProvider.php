<?php

declare(strict_types=1);

namespace App\Services\Push;

use PDO;
use Throwable;

require_once __DIR__ . '/PushProviderInterface.php';
require_once __DIR__ . '/WebPushCrypto.php';
require_once __DIR__ . '/../../../config.php';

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
        $this->privateKey = trim($privateKey ?: (string)getSystemSetting('push_web_vapid_private', ''));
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
                'SELECT id, endpoint, p256dh, auth FROM web_push_subscriptions WHERE extension = ?'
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

        foreach ($rows as $row) {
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
        if (!self::isValidEndpoint($endpoint)) {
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
        $urgency = ($payload['type'] ?? '') === 'incoming_call' ? 'high' : 'normal';

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $encrypted['body'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $vapidAuth,
                'Content-Encoding: ' . $encrypted['content_encoding'],
                'Content-Type: ' . $encrypted['content_type'],
                'TTL: ' . $ttl,
                'Urgency: ' . $urgency,
            ],
        ]);

        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($response === false) {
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

    public static function isValidEndpoint(string $endpoint): bool
    {
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string)parse_url($endpoint, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return $host !== 'localhost' && !str_ends_with($host, '.local');
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePayload(array $payload): array
    {
        $type = (string)($payload['type'] ?? 'notification');
        $caller = (string)($payload['caller_name'] ?? $payload['caller_number'] ?? '');
        $title = (string)($payload['title'] ?? match ($type) {
            'incoming_call' => $caller !== '' ? 'Incoming call: ' . $caller : 'Incoming call',
            'chat_message'  => (string)($payload['sender_name'] ?? 'New message'),
            'voicemail'     => 'New voicemail',
            default         => 'AiPBX',
        });
        $body = (string)($payload['body'] ?? match ($type) {
            'incoming_call' => (string)($payload['caller_number'] ?? 'Tap to answer in AiPBX'),
            'chat_message'  => (string)($payload['preview'] ?? 'New chat message'),
            'voicemail'     => (string)($payload['caller_id'] ?? 'New voicemail message'),
            default         => (string)($payload['message'] ?? ''),
        });

        return [
            'type'  => $type,
            'title' => $title,
            'body'  => $body,
            'tag'   => (string)($payload['tag'] ?? $type),
            'url'   => (string)($payload['url'] ?? match ($type) {
                'chat_message' => '/chat',
                'voicemail'    => '/my-phone',
                default        => '/my-phone',
            }),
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
