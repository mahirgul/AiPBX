<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/VoicemailBlastService.php';

/**
 * Voicemail Blast page (/voicemail-blast).
 * Renders templates/views/voicemail_blast/index.php with assets/js/voicemail_blast.js.
 * Logic: VoicemailBlastService.
 * POST actions: save_vmblast_group, toggle_status, delete_vmblast_group.
 * Admins only.
 */
class VoicemailBlastController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_vmblast_group' => fn() => VoicemailBlastService::saveGroup($_POST),
            'toggle_status' => fn() => VoicemailBlastService::toggleStatus((int) ($_POST['vmblast_id'] ?? 0), static::csrfToken()),
            'delete_vmblast_group' => fn() => VoicemailBlastService::deleteGroup((int) ($_POST['vmblast_id'] ?? 0), static::csrfToken()),
        ]);

        $groups = VoicemailBlastService::getGroups();
        $extensions = VoicemailBlastService::getVoicemailExtensions();
        $announcements = VoicemailBlastService::getAnnouncements();

        static::renderPage('voicemail_blast/index', [
            'groups' => $groups,
            'extensions' => $extensions,
            'announcements' => $announcements,
        ], ['title' => t('vmblast.title')] + $notices);
    }
}
