<?php

/**
 * Chat settings an administrator can change on the chat page.
 *
 * chat_delete_window_minutes: how many minutes after sending the sender can
 * still delete a message; 0 (or missing) = always. The chat service reads it
 * on every delete (chat/message_delete.go).
 */
class ChatSettingsService
{
    public const DELETE_WINDOW_KEY = 'chat_delete_window_minutes';
    /** Upper limit of the setting: 30 days. */
    public const DELETE_WINDOW_MAX = 43200;

    public const CALL_MAX_AUDIO_KEY = 'chat_call_max_audio';
    public const CALL_MAX_VIDEO_KEY = 'chat_call_max_video';
    public const CALL_MAX_AUDIO_DEFAULT = 25;
    public const CALL_MAX_VIDEO_DEFAULT = 8;

    private static function readIntSetting(string $key, int $default, int $min, int $max): int
    {
        $stmt = getDB()->prepare('SELECT setting_value FROM sys_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        if ($v === false || !ctype_digit(trim((string) $v))) {
            return $default;
        }
        return max($min, min($max, (int) $v));
    }

    public static function deleteWindowMinutes(): int
    {
        return self::readIntSetting(self::DELETE_WINDOW_KEY, 0, 0, self::DELETE_WINDOW_MAX);
    }

    public static function callMaxAudio(): int
    {
        return self::readIntSetting(self::CALL_MAX_AUDIO_KEY, self::CALL_MAX_AUDIO_DEFAULT, 2, 100);
    }

    public static function callMaxVideo(): int
    {
        return self::readIntSetting(self::CALL_MAX_VIDEO_KEY, self::CALL_MAX_VIDEO_DEFAULT, 2, 50);
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public static function saveDeleteWindow($value): array
    {
        $value = trim((string) $value);
        if ($value === '' || !ctype_digit($value) || (int) $value > self::DELETE_WINDOW_MAX) {
            return ['success' => false, 'error' => sprintf(t('chat.settings_err_window'), self::DELETE_WINDOW_MAX)];
        }
        getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([self::DELETE_WINDOW_KEY, (string) (int) $value]);
        writeAuditLog('chat', 'settings', 0, 'Chat: delete window ' . (int) $value . ' min', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('chat.settings_saved')];
    }

    /** @return array{success: bool, message?: string, error?: string} */
    public static function saveSettings(array $post): array
    {
        $res = self::saveDeleteWindow($post[self::DELETE_WINDOW_KEY] ?? '');
        if (empty($res['success'])) {
            return $res;
        }
        $upsert = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        if (isset($post[self::CALL_MAX_AUDIO_KEY])) {
            $audio = max(2, min(100, (int) $post[self::CALL_MAX_AUDIO_KEY]));
            $upsert->execute([self::CALL_MAX_AUDIO_KEY, (string) $audio]);
        }
        if (isset($post[self::CALL_MAX_VIDEO_KEY])) {
            $video = max(2, min(50, (int) $post[self::CALL_MAX_VIDEO_KEY]));
            $upsert->execute([self::CALL_MAX_VIDEO_KEY, (string) $video]);
        }
        return $res;
    }
}
