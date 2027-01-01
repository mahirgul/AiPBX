<?php

declare(strict_types=1);

namespace App\Services\Push;

use PDO;
use Throwable;

require_once __DIR__ . '/PushProviderInterface.php';
require_once __DIR__ . '/WebPushCrypto.php';
require_once __DIR__ . '/PushPayloadSanitizer.php';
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
    private ?bool $privacyMode;

    public function __construct(string $publicKey = '', string $privateKey = '', string $subject = '', ?bool $privacyMode = null)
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
        $this->privacyMode = $privacyMode;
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

        require_once dirname(__DIR__, 2) . '/core/OutboundHttpClient.php';
        $ttl = isset($payload['ttl']) ? max(0, min(86400, (int)$payload['ttl'])) : 60;
        $eventType = (string)($payload['type'] ?? $payload['action'] ?? '');
        $urgency = $eventType === 'incoming_call' ? 'high' : 'normal';

        $http = \OutboundHttpClient::request('POST', $endpoint, [
            'body' => $encrypted['body'],
            'connect_timeout' => 3,
            'timeout' => 5,
            'max_bytes' => 262144,
            'max_store_bytes' => 65536,
            'resolve' => $curlResolve,
            'headers' => [
                'Authorization: ' . $vapidAuth,
                'Content-Encoding: ' . $encrypted['content_encoding'],
                'Content-Type: ' . $encrypted['content_type'],
                'TTL: ' . $ttl,
                'Urgency: ' . $urgency,
            ],
        ]);

        if (!$http['ok']) {
            return ['success' => false, 'message' => '', 'error' => $http['error'] ?: 'Web Push network error.'];
        }
        $code = $http['status'];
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

    public static function isValidEndpoint(string $endpoint, ?array &$curlResolve = null, bool $requireDns = false): bool
    {
        require_once dirname(__DIR__, 2) . '/core/OutboundUrlGuard.php';
        $curlResolve = [];
        $resolved = \OutboundUrlGuard::validateEndpoint($endpoint, [
            'schemes' => ['https'],
            'allowed_ports' => [443],
            'require_dns' => $requireDns,
        ]);
        if ($resolved === null) {
            return false;
        }
        $curlResolve = $resolved;
        return true;
    }

    /**
     * Normalize Web Push notification payload (public for unit tests).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function normalizePayload(array $payload): array
    {
        $payload = PushPayloadSanitizer::sanitize($payload, $this->privacyMode);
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
