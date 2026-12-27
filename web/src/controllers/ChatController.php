<?php

require_once __DIR__ . '/../services/MobileAuthService.php';
require_once __DIR__ . '/../services/ChatSettingsService.php';
require_once __DIR__ . '/../core/PluginManager.php';

/**
 * Chat page (/chat).
 * Renders templates/views/chat/index.php with assets/js/chat.js.
 * Logic: ChatSettingsService.
 * POST actions: save_chat_settings.
 * Access by role module (getModuleKeyForPage() in auth.php, Admin → Roles).
 */
class ChatController extends BaseController
{
    public static function index(): void
    {
        requireLogin();
        static::requireModule('chat', 'view');

        $user = getCurrentUser();
        $ext = trim($user['extension'] ?? '');

        if ($ext === '') {
            static::notifyError(t('chat.err_no_extension'));
            static::redirect('/dashboard');
            return;
        }

        // Chat settings: administrators only.
        $isAdmin = userHasRole('admin');
        $notices = $isAdmin
            ? static::handlePost([
                'save_chat_settings' => fn() => static::verifyCsrf()
                    ? ChatSettingsService::saveSettings($_POST)
                    : ['success' => false, 'error' => t('common.invalid_csrf')],
            ])
            : ['message' => '', 'error' => ''];

        $token = MobileAuthService::generateChatToken($user, 86400); // 24 hours, web chat only (not a mobile token)
        setcookie('chat_token', $token, [
            'expires' => time() + 86400,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => true,
        ]);
        $page_title = function_exists('t') ? t('sidebar.item_chat') : 'Sohbet';

        static::renderPage('chat/index', [
            'user' => $user,
            'ext' => $ext,
            'token' => $token,
            'page_title' => $page_title,
            'is_admin' => $isAdmin,
            'delete_window' => ChatSettingsService::deleteWindowMinutes(),
            // Plugin actions on each message (PluginManager::chatMessageActions()).
            'message_actions' => self::messageActions($user),
            'call_max_audio' => ChatSettingsService::callMaxAudio(),
            'call_max_video' => ChatSettingsService::callMaxVideo(),
        ], ['title' => $page_title] + $notices);
    }

    /** Plugin actions on chat messages; a broken plugin never takes the chat page down. */
    private static function messageActions(array $user): array
    {
        try {
            return PluginManager::chatMessageActions($user);
        } catch (\Throwable $e) {
            error_log('chat message actions: ' . $e->getMessage());
            return [];
        }
    }
}
