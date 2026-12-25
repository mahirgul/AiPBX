<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/MeetingService.php';

/**
 * Public Meeting Gateway and Lobby Controller (/meet/{token}).
 * Open to anonymous guests and subscribers.
 */
class MeetingLobbyController
{
    public static function index(string $token): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            if (function_exists('emitSecurityHeaders')) {
                emitSecurityHeaders(false);
            }
            header('Cache-Control: no-store, private');
            header('Referrer-Policy: no-referrer');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Frame-Options: DENY');
        }

        $signedIn = !empty($_SESSION['user_id']);
        $sessionFullName = (string) ($_SESSION['full_name'] ?? '');
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $info = MeetingService::resolveToken($token);

        if (!$info) {
            http_response_code(404);
            require_once __DIR__ . '/../../config.php';
            renderFatalErrorPage(
                t('meetings.err_not_found_title', 'Meeting Not Found'),
                t('meetings.err_not_found_desc', 'This video meeting does not exist or has been cancelled.'),
                "Invalid meeting token: {$token}",
                404
            );
            return;
        }

        $meeting = $info['meeting'];
        $invite = $info['invite'];
        $role = $info['role'];

        if (empty($meeting['allow_guests']) && $role !== 'guest' && !$signedIn) {
            http_response_code(403);
            require_once __DIR__ . '/../../config.php';
            renderFatalErrorPage(
                t('meetings.err_guests_disabled_title'),
                t('meetings.err_guests_disabled_desc'),
                "Guest access disabled for meeting token: {$token}",
                403
            );
            return;
        }

        $joinState = MeetingService::joinState($meeting);
        if ($joinState !== 'open') {
            http_response_code(403);
            require_once __DIR__ . '/../../config.php';
            $notStarted = $joinState === 'not_started';
            renderFatalErrorPage(
                $notStarted ? t('meetings.err_not_started_title') : t('meetings.err_ended_title'),
                $notStarted
                    ? sprintf(t('meetings.err_not_started_desc'), formatDateTime((string)$meeting['scheduled_start']))
                    : t('meetings.err_ended_desc'),
                "Meeting not open for joining ({$joinState}): {$token}",
                403
            );
            return;
        }

        $joinToken = MeetingService::sipJoinToken($meeting, $token, $role, $signedIn);

        $defaultName = $invite['name'] ?? $sessionFullName;

        // Render standalone WebRTC meeting room layout
        require __DIR__ . '/../../templates/views/meetings/lobby.php';
    }
}
