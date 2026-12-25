<?php
declare(strict_types=1);

/**
 * Plugin-agnostic External Inbox coordinator for mobile clients (L2).
 *
 * Discovers enabled plugins that expose both `user/visible.php` (via
 * PluginManager::userPageDir) and `user/mobile_inbox.php` (declared with
 * `hooks.mobile_inbox: true`), aggregates their normalized threads, and routes
 * thread/send/attachment/action/templates calls without coupling AiPBX core to
 * any provider-specific database tables or APIs.
 */
final class MobileExternalInboxService
{
    private const ALLOWED_ICONS = ['whatsapp', 'telegram', 'messenger', 'sms', 'chat'];

    /**
     * Normalized channel descriptors visible to the signed-in mobile user.
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public static function visibleChannels(array $user): array
    {
        if (!class_exists('PluginManager')) {
            return [];
        }
        $channels = [];
        foreach (PluginManager::allPlugins() as $plugin) {
            $slug = (string) ($plugin['slug'] ?? '');
            if ($slug === '' || empty($plugin['enabled'])) {
                continue;
            }
            $hooks = is_array($plugin['hooks'] ?? null) ? $plugin['hooks'] : [];
            if (empty($hooks['mobile_inbox'])) {
                continue;
            }
            $dir = PluginManager::userPageDir($slug, $user);
            if ($dir === null || !is_file($dir . '/user/mobile_inbox.php')) {
                continue;
            }
            try {
                $res = self::invokePlugin($slug, $dir, $user, 'meta', [], null);
                $channels[] = self::normalizeChannelMeta($slug, $res, $plugin);
            } catch (\Throwable $e) {
                error_log("mobile_inbox {$slug} meta failed: " . $e->getMessage());
            }
        }
        return $channels;
    }

    /**
     * Aggregated External Inbox thread list across all visible channels (or one filtered channel).
     *
     * @param array<string, mixed> $user
     * @return array{channels: list<array<string, mixed>>, threads: list<array<string, mixed>>, total_unread: int}
     */
    public static function listThreads(array $user, ?string $channelFilter = null): array
    {
        $channels = self::visibleChannels($user);
        $filter = trim((string) ($channelFilter ?? ''));
        $threads = [];

        foreach ($channels as $ch) {
            $slug = (string) $ch['slug'];
            if ($filter !== '' && $filter !== 'all' && $slug !== $filter) {
                continue;
            }
            $dir = PluginManager::userPageDir($slug, $user);
            if ($dir === null || !is_file($dir . '/user/mobile_inbox.php')) {
                continue;
            }
            try {
                $res = self::invokePlugin($slug, $dir, $user, 'list', [], null);
                $items = is_array($res['threads'] ?? null) ? $res['threads'] : [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $threads[] = self::normalizeThread($ch, $item);
                }
            } catch (\Throwable $e) {
                error_log("mobile_inbox {$slug} list failed: " . $e->getMessage());
            }
        }

        $threads = self::sortThreads($threads);
        $totalUnread = 0;
        foreach ($threads as $t) {
            $totalUnread += max(0, (int) ($t['unread_count'] ?? 0));
        }

        return [
            'channels'     => $channels,
            'threads'      => $threads,
            'total_unread' => $totalUnread,
        ];
    }

    /**
     * Dispatch a channel-targeted operation (`thread`, `send`, `attachment`, `action`, `templates`).
     *
     * @param array<string, mixed>      $user
     * @param array<string, mixed>      $params
     * @param array<string, mixed>|null $upload
     * @return array{status: int, payload?: array<string, mixed>, binary?: array{mime: string, name: string, data: string}}
     */
    public static function dispatch(
        array $user,
        string $channel,
        string $op,
        array $params = [],
        ?array $upload = null
    ): array {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $channel)) {
            return ['status' => 400, 'payload' => ['success' => false, 'error' => 'Invalid channel.']];
        }
        if (!in_array($op, ['thread', 'send', 'attachment', 'action', 'templates'], true)) {
            return ['status' => 400, 'payload' => ['success' => false, 'error' => 'Unknown external inbox operation.']];
        }
        $plugin = class_exists('PluginManager') ? PluginManager::getPlugin($channel) : null;
        $hooks = is_array($plugin['hooks'] ?? null) ? $plugin['hooks'] : [];
        if (!$plugin || empty($plugin['enabled']) || empty($hooks['mobile_inbox'])) {
            return ['status' => 404, 'payload' => ['success' => false, 'error' => 'Channel is not available.']];
        }
        $dir = PluginManager::userPageDir($channel, $user);
        if ($dir === null || !is_file($dir . '/user/mobile_inbox.php')) {
            return ['status' => 403, 'payload' => ['success' => false, 'error' => 'No access to this channel.']];
        }

        $isReadOnly = self::isReadOnlyUser($user);
        if ($isReadOnly && in_array($op, ['send', 'action'], true)) {
            return ['status' => 403, 'payload' => ['success' => false, 'error' => 'Read-only accounts cannot send or modify conversations.']];
        }

        try {
            $res = self::invokePlugin($channel, $dir, $user, $op, $params, $upload, $isReadOnly);
            if ($op === 'attachment' && is_array($res['binary'] ?? null)) {
                $bin = $res['binary'];
                return [
                    'status' => 200,
                    'binary' => [
                        'mime' => (string) ($bin['mime'] ?? 'application/octet-stream'),
                        'name' => self::sanitizeFilename((string) ($bin['name'] ?? 'attachment')),
                        'data' => (string) ($bin['data'] ?? ''),
                    ],
                ];
            }
            $httpStatus = isset($res['_http_status']) ? (int) $res['_http_status'] : 200;
            unset($res['_http_status']);
            if (!array_key_exists('success', $res)) {
                $res = ['success' => $httpStatus >= 200 && $httpStatus < 300] + $res;
            }
            if ($op === 'thread' && !empty($res['success'])) {
                $metaRes = self::invokePlugin($channel, $dir, $user, 'meta', [], null, $isReadOnly);
                $chMeta = self::normalizeChannelMeta($channel, $metaRes, $plugin);
                $res['channel'] = $chMeta;
                if (is_array($res['thread'] ?? null)) {
                    $agents = is_array($res['thread']['agents'] ?? null) ? $res['thread']['agents'] : [];
                    $normalized = self::normalizeThread($chMeta, $res['thread']);
                    $normalized['agents'] = $agents;
                    $res['thread'] = $normalized;
                }
            }
            return ['status' => $httpStatus, 'payload' => $res];
        } catch (\Throwable $e) {
            error_log("mobile_inbox {$channel} {$op} error (" . get_class($e) . '): ' . $e->getMessage());
            return ['status' => 500, 'payload' => ['success' => false, 'error' => 'External channel action failed.']];
        }
    }

    /**
     * @param array<string, mixed>      $user
     * @param array<string, mixed>      $params
     * @param array<string, mixed>|null $upload
     * @return array<string, mixed>
     */
    private static function invokePlugin(
        string $slug,
        string $dir,
        array $user,
        string $op,
        array $params,
        ?array $upload,
        ?bool $isReadOnly = null
    ): array {
        $fn = require $dir . '/user/mobile_inbox.php';
        if (!is_callable($fn)) {
            throw new \RuntimeException("Plugin {$slug} mobile_inbox.php is not callable.");
        }
        $settings = PluginManager::getAllSettings($slug, false);
        $ro = $isReadOnly ?? self::isReadOnlyUser($user);
        $out = $fn($slug, $settings, $user, $op, $params, $upload, $ro);
        return is_array($out) ? $out : [];
    }

    /** @param array<string, mixed> $user */
    public static function isReadOnlyUser(array $user): bool
    {
        if (class_exists('MobileAuthService')) {
            return MobileAuthService::userHasRole($user, 'read_only_admin')
                && !MobileAuthService::userHasRole($user, 'admin');
        }
        $role = strtolower(trim((string) ($user['role'] ?? '')));
        return $role === 'read_only_admin';
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $plugin
     * @return array<string, mixed>
     */
    public static function normalizeChannelMeta(string $slug, array $meta, array $plugin = []): array
    {
        $label = trim((string) ($meta['label'] ?? $plugin['name'] ?? ucfirst($slug)));
        if ($label === '') {
            $label = ucfirst($slug);
        }
        $icon = strtolower(trim((string) ($meta['icon'] ?? 'chat')));
        if (!in_array($icon, self::ALLOWED_ICONS, true)) {
            $icon = 'chat';
        }
        $color = trim((string) ($meta['color'] ?? '#2563EB'));
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            $color = '#2563EB';
        }
        $caps = [];
        foreach (is_array($meta['capabilities'] ?? null) ? $meta['capabilities'] : [] as $cap) {
            if (is_string($cap) && preg_match('/^[a-z0-9_]{1,32}$/', $cap)) {
                $caps[] = $cap;
            }
        }
        $accounts = [];
        foreach (is_array($meta['accounts'] ?? null) ? $meta['accounts'] : [] as $acc) {
            if (!is_array($acc)) {
                continue;
            }
            $accounts[] = [
                'id'      => (string) ($acc['id'] ?? ''),
                'label'   => (string) ($acc['label'] ?? ''),
                'address' => (string) ($acc['address'] ?? ''),
            ];
        }
        return [
            'slug'         => $slug,
            'label'        => $label,
            'icon'         => $icon,
            'color'        => $color,
            'capabilities' => array_values(array_unique($caps)),
            'accounts'     => $accounts,
        ];
    }

    /**
     * @param array<string, mixed> $channel
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizeThread(array $channel, array $row): array
    {
        $status = strtolower(trim((string) ($row['status'] ?? 'assigned')));
        if (!in_array($status, ['unassigned', 'assigned', 'closed'], true)) {
            $status = match ($status) {
                'queued'   => 'unassigned',
                'resolved' => 'closed',
                default    => 'assigned',
            };
        }
        $assigned = isset($row['assigned_user_id']) && $row['assigned_user_id'] !== ''
            ? (int) $row['assigned_user_id']
            : null;
        return [
            'channel'          => (string) $channel['slug'],
            'channel_label'    => (string) $channel['label'],
            'channel_icon'     => (string) $channel['icon'],
            'channel_color'    => (string) $channel['color'],
            'thread_id'        => (string) ($row['thread_id'] ?? $row['id'] ?? ''),
            'account_id'       => (string) ($row['account_id'] ?? ''),
            'account_label'    => (string) ($row['account_label'] ?? ''),
            'peer_id'          => (string) ($row['peer_id'] ?? ''),
            'peer_name'        => (string) ($row['peer_name'] ?? ''),
            'status'           => $status,
            'assigned_user_id' => $assigned,
            'last_message_at'  => (string) ($row['last_message_at'] ?? ''),
            'last_preview'     => (string) ($row['last_preview'] ?? ''),
            'unread_count'     => max(0, (int) ($row['unread_count'] ?? 0)),
            'window_open'      => array_key_exists('window_open', $row) ? (bool) $row['window_open'] : true,
        ];
    }

    /**
     * @param list<array<string, mixed>> $threads
     * @return list<array<string, mixed>>
     */
    public static function sortThreads(array $threads): array
    {
        usort($threads, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($b['last_message_at'] ?? ''), (string) ($a['last_message_at'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string) ($b['thread_id'] ?? ''), (string) ($a['thread_id'] ?? ''));
        });
        return $threads;
    }

    public static function sanitizeFilename(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename(str_replace('\\', '/', $name))) ?? '';
        $clean = ltrim($clean, '.');
        return $clean !== '' ? substr($clean, 0, 140) : 'attachment';
    }
}
