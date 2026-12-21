<?php
require_once __DIR__ . '/../helpers.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';

/**
 * Sounds page (/sounds).
 * Renders templates/views/sounds/index.php with assets/js/sound_packs.js, sounds.js.
 * Logic: SoundPackService, SoundRepository, SoundService.
 * POST actions: delete_announcement, delete_moh_class, save_announcement, save_moh_class,
 * toggle_status, upload_moh_file, upload_sound.
 * Admins only.
 */
class SoundController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $custom_dir = SOUNDS_CUSTOM_DIR;

        $notices = static::handlePost([
            'upload_sound' => fn() => SoundService::uploadAnnouncement($_POST, $_FILES),
            'delete_announcement' => fn() => SoundService::deleteAnnouncement($_POST['anc_id'] ?? 0, static::csrfToken()),
            'toggle_status' => fn() => PBXHelper::toggleStatus('pbx_announcements', $_POST['anc_id'] ?? 0, static::csrfToken()),
            'save_announcement' => fn() => SoundService::saveAnnouncement($_POST, $_FILES),
            'save_moh_class' => fn() => SoundService::saveMOHClass($_POST),
            'delete_moh_class' => fn() => SoundService::deleteMOHClass($_POST['moh_id'] ?? 0, static::csrfToken()),
            'upload_moh_file' => fn() => SoundService::uploadMOHFile($_POST, $_FILES, static::csrfToken()),
            'save_ring_settings' => fn() => SoundService::saveRingSettings($_POST),
        ]);

        $announcements = SoundRepository::allAnnouncementsOrdered();
        $moh_classes = SoundRepository::allMohClasses();
        $ring_settings = [
            'webrtc_ring_incoming'   => (string) getSystemSetting('webrtc_ring_incoming', ''),
            'webrtc_ring_outgoing'   => (string) getSystemSetting('webrtc_ring_outgoing', ''),
            'status_prompt_busy'     => (string) getSystemSetting('status_prompt_busy', '0'),
            'status_prompt_noanswer' => (string) getSystemSetting('status_prompt_noanswer', '0'),
            'status_prompt_unavail'  => (string) getSystemSetting('status_prompt_unavail', '0'),
        ];

        $page_title = t('sounds.title');
        static::renderPage('sounds/index', [
            'announcements' => $announcements,
            'moh_classes' => $moh_classes,
            'custom_dir' => $custom_dir,
            'ring_settings' => $ring_settings,
            'dest_modules' => \PBX\Destinations\DestinationRegistry::getModuleList(),
            'sound_packs' => [
                'catalog' => SoundPackService::CATALOG,
                'formats' => SoundPackService::FORMATS,
                'installed' => SoundPackService::installed(),
                'status' => SoundPackService::status(),
                'log' => SoundPackService::logTail(),
            ],
        ], ['title' => $page_title] + $notices);
    }
}
