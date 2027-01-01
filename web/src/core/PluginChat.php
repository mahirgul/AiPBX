<?php

declare(strict_types=1);

require_once __DIR__ . '/PluginManager.php';
require_once __DIR__ . '/PortalSecrets.php';

/**
 * Chat & push notices for plugins: tell one user something ("your ticket #42 was answered").
 *
 * The manifest must ask for the scope "chat.notice". General plugins get a read-only conversation
 * with each user, titled with the plugin's user page label (or its name) and opened by the first
 * notice (leaving stops that plugin's notices). External messaging inbox plugins (those shipping
 * `user/mobile_inbox.php` with a valid focus ref) do NOT create a chat conversation at all — they
 * deliver directly via a live `external_message` WebSocket event and an `external_message` push
 * notification so the main Chat list stays uncluttered. The text is plain (at most 250 characters);
 * with a user page, the notice links to `/apps/<slug>` (with `?focus=<ref>` for a checked
 * reference), an address the core builds.
 */
final class PluginChat
{
    public const SCOPE = 'chat.notice';
    public const MAX_TEXT = 250;

    /**
     * How a notice leaves (tests replace it): function (string $url, string $json, string $token): ?array,
     * the chat service's decoded answer, or null when it did not answer.
     *
     * @internal
     * @var (\Closure(string, string, string): ?array)|null
     */
    public static ?\Closure $transport = null;

    /**
     * Sends a notice. True when it is in the user's chat; false when it could not be: an unknown or
     * inactive user, a user who left this plugin's notices, too many notices, or the chat service
     * not running. Throws when the plugin is disabled or did not ask for the scope.
     */
    public static function notice(string $slug, string $extension, string $text, string $focus = ''): bool
    {
        $plugin = PluginManager::getPlugin($slug);
        if (!$plugin || !PluginManager::isEnabled($slug) || !in_array(self::SCOPE, (array) ($plugin['scopes'] ?? []), true)) {
            throw new RuntimeException("Plugin {$slug} may not send chat notices (" . self::SCOPE . ')');
        }
        $extension = trim($extension);
        $text = trim(str_replace("\0", '', $text));
        if (preg_match('/^[0-9]{2,16}$/D', $extension) !== 1 || $text === '' || !mb_check_encoding($text, 'UTF-8')) {
            return false;
        }
        $hasPage = is_array($plugin['hooks']['user_page'] ?? null);
        if (!$hasPage || preg_match(PluginManager::FOCUS_REF_PATTERN, $focus) !== 1) {
            $focus = '';
        }
        $pluginDir = (string) (PluginManager::discoverManifests()[$slug]['dir'] ?? '');
        $hasMobileInbox = $hasPage && $focus !== '' && $pluginDir !== '' && is_file($pluginDir . '/user/mobile_inbox.php');
        $payload = json_encode([
            'extension'    => $extension,
            'app'          => $slug,
            'title'        => self::title($plugin),
            'text'         => mb_substr($text, 0, self::MAX_TEXT),
            'page'         => $hasPage,
            'focus'        => $focus,
            'mobile_inbox' => $hasMobileInbox,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return false;
        }
        $token = hash_hmac('sha256', 'chat-internal:app-notice', PortalSecrets::mobileTokenSecret());
        $port = filter_var(portalEnv('CHAT_PORT', '8086'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) ?: 8086;
        $answer = (self::$transport ?? self::post(...))("http://127.0.0.1:{$port}/api/internal/app-notice", $payload, $token);
        return is_array($answer)
            && !empty($answer['success'])
            && empty($answer['muted'])
            && (!empty($answer['conversation_id']) || !empty($answer['direct_push']));
    }

    /**
     * The conversation's title: the user page label in the portal's language, else the plugin's name.
     *
     * @param array<string, mixed> $plugin
     */
    private static function title(array $plugin): string
    {
        $name = (string) ($plugin['name'] ?? $plugin['slug'] ?? '');
        $page = $plugin['hooks']['user_page'] ?? null;
        $label = $name;
        if (is_array($page)) {
            $label = PluginManager::localizeText(
                (string) $plugin['slug'],
                'user_page.label',
                is_array($page['label_i18n'] ?? null) ? $page['label_i18n'] : null,
                is_string($page['label'] ?? null) ? $page['label'] : $name,
                function_exists('getUserLanguage') ? getUserLanguage() : 'en'
            );
        }
        $label = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label));
        return mb_substr($label !== '' ? $label : $name, 0, 60);
    }

    /** @return array<string, mixed>|null */
    private static function post(string $url, string $json, string $token): ?array
    {
        $ctx = stream_context_create(['http' => [
            'method'        => 'POST',
            'timeout'       => 3,
            'ignore_errors' => true,
            'header'        => "Content-Type: application/json\r\nX-AiPBX-Internal: {$token}\r\n",
            'content'       => $json,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $data = is_string($body) ? json_decode($body, true) : null;
        return is_array($data) ? $data : null;
    }
}
