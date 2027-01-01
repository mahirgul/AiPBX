<?php

declare(strict_types=1);

namespace App\Services\Push;

require_once __DIR__ . '/../../../config.php';

/**
 * Allowlist-based push payload sanitizer for Privacy Mode (push_privacy_mode = 1).
 *
 * When enabled, outbound notifications sent through external push infrastructure
 * (AiPBX Push Relay, Google FCM, Apple APNs, or browser Web Push endpoints) are
 * reduced to generic wake-up/alert metadata so caller IDs, caller names, chat
 * sender names, group titles, message previews, customer phone numbers, and
 * voicemail transcripts never leave the PBX through third-party push networks.
 *
 * Layer 0 pure helper: depends only on config.php (getSystemSetting) and has
 * no upward dependencies on providers, controllers, or repositories.
 */
final class PushPayloadSanitizer
{
    public static function isEnabled(): bool
    {
        return (string)getSystemSetting('push_privacy_mode', '0') === '1';
    }

    /**
     * Sanitize an outbound push payload when Privacy Mode is enabled.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public static function sanitize(array $payload, ?bool $privacyMode = null): array
    {
        $enabled = $privacyMode ?? self::isEnabled();
        if (!$enabled) {
            $passThrough = [];
            foreach ($payload as $k => $v) {
                if (is_string($k)) {
                    $passThrough[$k] = $v;
                }
            }
            return $passThrough;
        }

        $action = trim((string)($payload['action'] ?? ($payload['type'] ?? 'incoming_call')));
        if ($action === '') {
            $action = 'incoming_call';
        }

        $timestamp = (isset($payload['timestamp']) && is_scalar($payload['timestamp']) && trim((string)$payload['timestamp']) !== '')
            ? trim((string)$payload['timestamp'])
            : (string)time();

        $badge = self::extractBadge($payload);

        if ($action === 'test_push') {
            $out = [
                'action' => 'test_push',
                'title' => trim((string)($payload['title'] ?? '')) ?: 'AiPBX',
                'body' => trim((string)($payload['body'] ?? '')) ?: 'Test notification',
                'timestamp' => $timestamp,
                'privacy' => '1',
            ];
            if ($badge !== null) {
                $out['badge'] = $badge;
            }
            return $out;
        }

        if ($action === 'incoming_call') {
            $out = [
                'action' => 'incoming_call',
                'timestamp' => $timestamp,
                'privacy' => '1',
            ];
            $videoRaw = strtolower(trim((string)($payload['video'] ?? '')));
            if ($videoRaw === '1' || $videoRaw === 'true') {
                $out['video'] = '1';
            }
            return $out;
        }

        if ($action === 'voicemail') {
            $out = [
                'action' => 'voicemail',
                'title' => 'AiPBX',
                'body' => 'New voicemail',
                'timestamp' => $timestamp,
                'privacy' => '1',
            ];
            $newCount = self::extractNonNegativeIntString($payload['new_count'] ?? null, 99999);
            if ($newCount !== null) {
                $out['new_count'] = $newCount;
            }
            if ($badge !== null) {
                $out['badge'] = $badge;
            }
            return $out;
        }

        // External inbox threads often embed customer phone numbers/JIDs in
        // thread_id / external_thread_id / app_focus. Reduce them to a generic
        // app_notice alert so both iOS and Android display a wake-up alert
        // without leaking customer identifiers or message previews.
        if ($action === 'external_message') {
            $out = [
                'action' => 'new_message',
                'title' => 'AiPBX',
                'body' => 'New message',
                'system_event' => 'app_notice',
                'timestamp' => $timestamp,
                'privacy' => '1',
            ];
            if ($badge !== null) {
                $out['badge'] = $badge;
            }
            return $out;
        }

        if (in_array($action, ['new_message', 'group_created', 'group_member_added', 'chat_message'], true)) {
            $systemEvent = trim((string)($payload['system_event'] ?? ''));
            $isCallStarted = ($systemEvent === 'call_started');
            $hasExternalMeta = !empty($payload['external_channel'])
                || !empty($payload['external_thread_id'])
                || !empty($payload['channel'])
                || !empty($payload['thread_id'])
                || !empty($payload['app_slug'])
                || !empty($payload['app_focus']);
            $isAppNotice = ($systemEvent === 'app_notice') || $hasExternalMeta;

            $out = [
                'action' => $action === 'chat_message' ? 'new_message' : $action,
                'title' => 'AiPBX',
                'body' => $isCallStarted ? 'Incoming call' : 'New message',
                'timestamp' => $timestamp,
                'privacy' => '1',
            ];

            if ($isAppNotice) {
                $out['system_event'] = 'app_notice';
            } else {
                $convId = self::extractPositiveIntString($payload['conversation_id'] ?? null);
                if ($convId !== null) {
                    $out['conversation_id'] = $convId;
                }
                $convType = trim((string)($payload['conversation_type'] ?? ''));
                if (in_array($convType, ['direct', 'group'], true)) {
                    $out['conversation_type'] = $convType;
                }
                if ($isCallStarted) {
                    $out['system_event'] = 'call_started';
                    $callId = self::extractPositiveIntString($payload['call_id'] ?? null);
                    if ($callId !== null) {
                        $out['call_id'] = $callId;
                    }
                    $callVideo = strtolower(trim((string)($payload['call_video'] ?? '')));
                    if ($callVideo === '1' || $callVideo === 'true') {
                        $out['call_video'] = '1';
                    }
                }
            }

            if ($badge !== null) {
                $out['badge'] = $badge;
            }
            return $out;
        }

        // Fail closed for any unknown action: strip all custom fields.
        $out = [
            'action' => $action,
            'title' => 'AiPBX',
            'body' => 'New notification',
            'timestamp' => $timestamp,
            'privacy' => '1',
        ];
        if ($badge !== null) {
            $out['badge'] = $badge;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function extractBadge(array $payload): ?string
    {
        return self::extractNonNegativeIntString($payload['badge'] ?? null, 99999);
    }

    private static function extractPositiveIntString(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $str = trim((string)$raw);
        if ($str === '' || !ctype_digit($str)) {
            return null;
        }
        $val = (int)$str;
        return $val > 0 ? (string)$val : null;
    }

    private static function extractNonNegativeIntString(mixed $raw, int $max): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $str = trim((string)$raw);
        if ($str === '' || !ctype_digit($str)) {
            return null;
        }
        $val = (int)$str;
        return ($val >= 0 && $val <= $max) ? (string)$val : null;
    }
}
