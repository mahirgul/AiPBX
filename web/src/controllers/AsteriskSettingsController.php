<?php
require_once __DIR__ . '/../services/AsteriskSettingsService.php';
require_once __DIR__ . '/../services/AsteriskAclService.php';
require_once __DIR__ . '/../services/VoicemailPolicy.php';
require_once __DIR__ . '/../services/RegionSettingsService.php';
require_once __DIR__ . '/../services/NetworkSettingsService.php';
require_once __DIR__ . '/../services/TransportService.php';

/**
 * PBX Settings page (/asterisk-settings).
 * Renders templates/views/asterisk_settings/index.php.
 * Logic: AsteriskSettingsRepository, AsteriskSettingsService.
 * POST actions: save_asterisk_settings.
 * Admins only.
 */
class AsteriskSettingsController extends BaseController
{
    public const ALLOWED_TABS = ['pjsip', 'rtp', 't38', 'video', 'lang', 'amd', 'voicemail', 'tuning'];

    public static function resolveActiveTab(string $rawTab): string
    {
        $tab = trim($rawTab);
        return in_array($tab, self::ALLOWED_TABS, true) ? $tab : 'pjsip';
    }

    /**
     * Unified save for /asterisk-settings: persists Asterisk settings and, when
     * region fields (timezone, tones, date/time format) are submitted in the same
     * form, persists those via RegionSettingsService as well.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function saveUnifiedSettings(array $post): array
    {
        $res = AsteriskSettingsService::saveSettings($post);
        if (empty($res['success'])) {
            return $res;
        }
        if (
            isset($post['system_timezone'])
            || isset($post['tone_country'])
            || isset($post['date_format'])
            || isset($post['time_format'])
        ) {
            $regionRes = RegionSettingsService::save($post);
            if (empty($regionRes['success'])) {
                return $regionRes;
            }
            if (($regionRes['message'] ?? '') === t('region.timezone_saved')) {
                $res['message'] = trim((string) ($res['message'] ?? '') . ' ' . $regionRes['message']);
            }
        }
        return $res;
    }

    public static function index(): void
    {
        static::requireRole('admin');

        if (!static::isPost() && trim((string) ($_GET['tab'] ?? '')) === 'ring') {
            static::redirect('/sounds?tab=ring');
        }

        $adminOnly = static fn(callable $fn): array => !userHasRole('admin')
            ? ['success' => false, 'error' => t('api.err_no_permission')]
            : $fn();

        $notices = static::handlePost([
            'save_asterisk_settings' => fn() => (
                (isset($_POST['system_timezone']) && !userHasRole('admin'))
                    ? ['success' => false, 'error' => t('api.err_no_permission')]
                    : self::saveUnifiedSettings($_POST)
            ),
            'save_region' => fn() => $adminOnly(static fn() => RegionSettingsService::save($_POST)),
            'save_server' => fn() => $adminOnly(static fn() => NetworkSettingsService::saveServer($_POST)),
            'enable_sip_debug' => fn() => $adminOnly(static fn() => !static::verifyCsrf()
                ? ['success' => false, 'error' => t('common.invalid_csrf')]
                : AsteriskSettingsService::enableSipDebug(600)),
            'disable_sip_debug' => fn() => $adminOnly(static fn() => !static::verifyCsrf()
                ? ['success' => false, 'error' => t('common.invalid_csrf')]
                : AsteriskSettingsService::disableSipDebug()),
            'rotate_logs' => fn() => $adminOnly(static fn() => !static::verifyCsrf()
                ? ['success' => false, 'error' => t('common.invalid_csrf')]
                : AsteriskSettingsService::rotateLogs()),
            'add_acl_block' => fn() => $adminOnly(static fn() => AsteriskAclService::addManualBlockAction($_POST)),
            'unblock_acl' => fn() => $adminOnly(static fn() => AsteriskAclService::unblockAction((int) ($_POST['acl_block_id'] ?? 0), static::csrfToken())),
        ]);

        $active_tab = self::resolveActiveTab((string) ($_POST['active_tab'] ?? $_GET['tab'] ?? 'pjsip'));
        if (static::isPost() && ($notices['message'] !== '' || $notices['error'] !== '')) {
            if ($notices['error'] !== '') {
                static::notifyError($notices['error']);
            } elseif ($notices['message'] !== '') {
                static::notifySuccess($notices['message']);
            }
            static::redirect('/asterisk-settings?tab=' . rawurlencode($active_tab));
        }

        $defaults = AsteriskSettingsService::defaults();
        $current_db_settings = AsteriskSettingsRepository::currentSettings();
        $s = array_merge($defaults, $current_db_settings);

        $ring_sound_options = AsteriskSettingsRepository::activeRingSoundOptions();

        $active_codecs = CodecPriority::audioOnly((string) $s['pjsip_codecs'], ['opus']);
        $active_wired_codecs = CodecPriority::audioOnly((string) $s['pjsip_wired_codecs'], ['g722', 'alaw', 'ulaw', 'g729']);
        $ordered_webrtc_codecs = CodecPriority::displayOrder($active_codecs, CodecPriority::WEBRTC_UI_CODECS);
        $ordered_wired_codecs = CodecPriority::displayOrder($active_wired_codecs, CodecPriority::WIRED_AUDIO_CODECS);

        $page_title = t('asterisk_settings.title');
        static::renderPage('asterisk_settings/index', [
            's' => $s,
            'active_tab' => $active_tab,
            'ring_sound_options' => $ring_sound_options,
            'active_codecs' => $active_codecs,
            'active_wired_codecs' => $active_wired_codecs,
            'ordered_webrtc_codecs' => $ordered_webrtc_codecs,
            'ordered_wired_codecs' => $ordered_wired_codecs,
            'vm_settings' => VoicemailPolicy::settings(),
            'vm_weak_pins' => VoicemailPolicy::weakPinCount(),
            'system_timezone' => RegionSettingsService::systemTimezone(),
            'portal_timezone' => RegionSettingsService::portalTimezone(),
            'tone_country' => RegionSettingsService::toneCountry(),
            'date_format' => getDateFormatSetting(),
            'time_format' => getTimeFormatSetting(),
            // The addresses Asterisk uses (NetworkSettingsService keeps them; Network settings moves them).
            'netset' => NetworkSettingsService::settings(),
            'netPrimary' => NetworkSettingsService::system()['primary'],
            'localIps' => NetworkSettingsService::localIps(),
            // Read-only SIP listening ports summary; System -> Transports is the single writer.
            'builtinTransports' => TransportService::builtin(),
            'customTransports' => TransportService::custom(),
        ], ['title' => $page_title] + $notices);
    }
}
