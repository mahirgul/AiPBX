<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/MeetingService.php';

/**
 * Controller for Video Meetings management (/meetings).
 */
class MeetingController extends BaseController
{
    public static function index(): void
    {
        static::requireLogin();
        static::requireModule('meetings', 'access');

        $canEdit = hasModulePermission('meetings', 'edit');
        $canDelete = hasModulePermission('meetings', 'delete');
        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $isAdmin = userHasRole('admin');
        // Someone else's meeting is treated as missing: its PINs, guest link and invitations
        // belong to its host (and to admins).
        $mine = static function (int $meetingId) use ($userId, $isAdmin): ?array {
            $m = $meetingId > 0 ? MeetingService::getMeeting($meetingId) : null;
            return ($m && MeetingService::canManage($m, $userId, $isAdmin)) ? $m : null;
        };
        $notFound = ['success' => false, 'error' => t('meetings.err_not_found')];

        if (isset($_GET['ics'])) {
            $m = $mine((int) $_GET['ics']);
            if ($m) {
                $ics = MeetingService::generateIcs($m);
                $safeRoom = (string) preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($m['room_number'] ?? '')) ?: 'room';
                header('Content-Type: text/calendar; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: no-store, private');
                header('Content-Disposition: attachment; filename="meeting-' . $safeRoom . '.ics"');
                echo $ics;
                exit;
            }
        }

        $notices = static::handlePost([
            'save_meeting' => function() use ($userId, $mine, $notFound) {
                if (!static::verifyCsrf()) {
                    return ['success' => false, 'error' => t('common.invalid_csrf')];
                }
                static::requireModule('meetings', 'edit');
                $id = (int) ($_POST['id'] ?? 0);
                if ($id > 0 && $mine($id) === null) {
                    return $notFound;
                }
                return MeetingService::saveMeeting($_POST, $userId);
            },
            'cancel_meeting' => function() use ($userId, $mine, $notFound) {
                if (!static::verifyCsrf()) {
                    return ['success' => false, 'error' => t('common.invalid_csrf')];
                }
                static::requireModule('meetings', 'delete');
                $meetingId = (int)($_POST['meeting_id'] ?? 0);
                if ($mine($meetingId) === null) {
                    return $notFound;
                }
                $ok = MeetingService::cancelMeeting($meetingId, $userId);
                return $ok ? ['success' => true, 'message' => t('meetings.msg_cancelled')] : ['success' => false, 'error' => t('meetings.err_cancel_failed')];
            },
            'add_invite' => function() use ($mine, $notFound) {
                if (!static::verifyCsrf()) {
                    return ['success' => false, 'error' => t('common.invalid_csrf')];
                }
                static::requireModule('meetings', 'edit');
                $meetingId = (int)($_POST['meeting_id'] ?? 0);
                if ($mine($meetingId) === null) {
                    return $notFound;
                }
                $email = (string)($_POST['email'] ?? '');
                $name = (string)($_POST['name'] ?? '');
                return MeetingService::addInvite($meetingId, $email, $name);
            },
        ]);

        $meetings = MeetingService::meetingsVisibleTo($userId, $isAdmin, userHasRole('read_only_admin'));
        $pageTitle = t('meetings.title');

        static::renderPage('meetings/index', [
            'meetings' => $meetings,
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
            'csrf_token' => getCSRFToken(),
        ], ['title' => $pageTitle] + $notices);
    }
}
