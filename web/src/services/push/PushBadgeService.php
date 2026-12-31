<?php

declare(strict_types=1);

namespace App\Services\Push;

use PDO;

/**
 * Computes the server-side iOS app icon badge count (`aps.badge`) for alert pushes
 * so iOS updates the Home Screen badge immediately while the app is suspended or
 * terminated in the background.
 *
 * Formula mirrors `AppState.syncAppBadge()` in AiPBX-ios:
 *   internal chat unread + external inbox unread (plugins) + new voicemail count.
 */
final class PushBadgeService
{
    public const MAX_BADGE = 99999;

    private const ALERT_BADGE_ACTIONS = [
        'new_message',
        'external_message',
        'group_created',
        'group_member_added',
        'voicemail',
    ];

    /**
     * Returns whether the extension currently has at least one active APNs device.
     */
    public static function hasActiveApnsDevice(string $extension, ?PDO $db = null): bool
    {
        $cleanExt = (string) preg_replace('/[^0-9]/', '', $extension);
        if ($cleanExt === '') {
            return false;
        }
        try {
            $pdo = $db ?? getDB();
            $stmt = $pdo->prepare(
                "SELECT 1 FROM sys_mobile_devices WHERE extension = ? AND is_active = 1 AND push_type = 'apns' LIMIT 1"
            );
            $stmt->execute([$cleanExt]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Total unread internal chat messages across all active non-deleted conversations
     * for the extension (same predicate as `chat/db.go` `GetConversations`).
     */
    public static function internalChatUnread(string $extension, ?PDO $db = null): int
    {
        $cleanExt = (string) preg_replace('/[^0-9]/', '', $extension);
        if ($cleanExt === '') {
            return 0;
        }
        try {
            $pdo = $db ?? getDB();
            $stmt = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM chat_participants p
                 JOIN chat_conversations c ON c.id = p.conversation_id AND c.is_deleted = 0
                 JOIN chat_messages m ON m.conversation_id = c.id
                   AND m.id > p.last_read_message_id
                   AND m.sender_ext <> p.extension
                   AND m.is_deleted = 0
                 WHERE p.extension = ? AND p.left_at IS NULL'
            );
            $stmt->execute([$cleanExt]);
            return max(0, (int) $stmt->fetchColumn());
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Total unread messages across all enabled external inbox plugins visible to the user.
     *
     * @param array<string, mixed> $user
     */
    public static function externalInboxUnread(array $user): int
    {
        try {
            $pluginManagerPath = dirname(__DIR__, 2) . '/core/PluginManager.php';
            $externalInboxPath = dirname(__DIR__) . '/MobileExternalInboxService.php';
            if (!is_file($pluginManagerPath) || !is_file($externalInboxPath)) {
                return 0;
            }
            require_once $pluginManagerPath;
            require_once $externalInboxPath;
            $data = \MobileExternalInboxService::listThreads($user);
            return max(0, $data['total_unread']);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Number of unheard voicemail messages currently in Asterisk's INBOX spool for the extension.
     */
    public static function voicemailUnread(string $extension, ?int $hintCount = null): int
    {
        $cleanExt = (string) preg_replace('/[^0-9]/', '', $extension);
        if ($cleanExt === '') {
            return 0;
        }
        $globCount = 0;
        try {
            $files = glob("/var/spool/asterisk/voicemail/default/{$cleanExt}/INBOX/msg*.txt");
            if (is_array($files)) {
                $globCount = count($files);
            }
        } catch (\Throwable) {
            $globCount = 0;
        }
        $hint = $hintCount !== null ? max(0, $hintCount) : 0;
        return max($globCount, $hint);
    }

    /**
     * Aggregated unread badge total for an extension across internal chat, external inbox
     * plugins, and new voicemails.
     */
    public static function unreadTotalForExtension(string $extension, ?PDO $db = null, ?int $voicemailHint = null): int
    {
        $cleanExt = (string) preg_replace('/[^0-9]/', '', $extension);
        if ($cleanExt === '') {
            return 0;
        }
        $pdo = $db ?? getDB();
        $total = self::internalChatUnread($cleanExt, $pdo);

        try {
            $stmt = $pdo->prepare(
                "SELECT id, username, full_name, role, extension, is_active
                 FROM sys_users
                 WHERE extension = ? AND is_active = 1 AND is_device = 0
                 ORDER BY id ASC LIMIT 1"
            );
            $stmt->execute([$cleanExt]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($user)) {
                $roles = [];
                $primaryRole = trim((string) ($user['role'] ?? ''));
                if ($primaryRole !== '') {
                    $roles[] = $primaryRole;
                }
                try {
                    $rStmt = $pdo->prepare('SELECT role_key FROM sys_user_roles WHERE user_id = ? ORDER BY role_key');
                    $rStmt->execute([(int) $user['id']]);
                    foreach ($rStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sr) {
                        $srStr = trim((string) $sr);
                        if ($srStr !== '' && !in_array($srStr, $roles, true)) {
                            $roles[] = $srStr;
                        }
                    }
                } catch (\Throwable) {
                    // Minimal schema fallback when sys_user_roles is absent.
                }
                $user['roles'] = $roles;
                $total += self::externalInboxUnread($user);
            }
        } catch (\Throwable) {
            // Non-fatal: still include internal chat and voicemail counts.
        }

        $total += self::voicemailUnread($cleanExt, $voicemailHint);
        return min(self::MAX_BADGE, max(0, $total));
    }

    /**
     * Computes the `aps.badge` count to attach to an outbound push notification,
     * or null when the action does not carry an app badge (e.g. `incoming_call`).
     *
     * @param array<string, mixed> $data
     */
    public static function badgeForAlertAction(string $extension, string $pushAction, array $data = [], ?PDO $db = null): ?int
    {
        if (!in_array($pushAction, self::ALERT_BADGE_ACTIONS, true)) {
            return null;
        }
        $vmHint = null;
        if ($pushAction === 'voicemail' && isset($data['new_count']) && is_scalar($data['new_count']) && ctype_digit(trim((string) $data['new_count']))) {
            $vmHint = (int) $data['new_count'];
        }
        $total = self::unreadTotalForExtension($extension, $db, $vmHint);
        return min(self::MAX_BADGE, max(1, $total));
    }

    /**
     * Enriches an APNs push payload with a computed `badge` field when the caller did not
     * already provide one and the action carries an app icon badge.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function enrichApnsPayload(string $extension, array $payload, ?PDO $db = null): array
    {
        if (isset($payload['badge'])) {
            return $payload;
        }
        $action = trim((string) ($payload['action'] ?? ''));
        $badge = self::badgeForAlertAction($extension, $action, $payload, $db);
        if ($badge !== null) {
            $payload['badge'] = (string) $badge;
        }
        return $payload;
    }
}
