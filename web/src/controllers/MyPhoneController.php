<?php

require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/../asterisk_helper.php';

/**
 * My Phone page (/my-phone).
 * Renders templates/views/my_phone/index.php with assets/js/my_phone.js.
 * Logic: MyPhoneRepository, VoicemailService.
 * Access by role module (getModuleKeyForPage() in auth.php, Admin → Roles).
 */
class MyPhoneController extends BaseController
{
    public static function index(): void
    {
        requireLogin();
        static::requireModule('my_phone', 'view');

        $user = getCurrentUser();
        $userId = (int)($user['id'] ?? 0);

        if (static::isPost() && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            static::notifyError(t('security.err_avatar_size', 'Profile photo must be 2 MB or smaller.'));
            static::redirect('/my-phone?tab=appearance');
            return;
        }

        if (static::isPost() && isset($_POST['action']) && $_POST['action'] === 'save_settings') {
            if (!static::verifyCsrf()) {
                static::notifyError(t('my_phone.msg_csrf_error'));
            } elseif (!hasModulePermission('my_phone', 'edit')) {
                static::notifyError(t('roles.read_only_badge'));
            } else {
                $dnd = isset($_POST['dnd_enabled']) ? 1 : 0;
                $callScreening = isset($_POST['call_screening_enabled']) ? 1 : 0;
                $rawAutoMode = trim((string) ($_POST['auto_answer_mode'] ?? 'off'));
                $autoAnswerMode = in_array($rawAutoMode, ['off', 'audio', 'video'], true) ? $rawAutoMode : 'off';
                $autoAnswerAllowed = substr((string) preg_replace('/[^0-9,+*# ]/', '', trim((string) ($_POST['auto_answer_allowed'] ?? ''))), 0, 255);
                $forwardAlways = preg_replace('/[^0-9+*#]/', '', trim($_POST['call_forward_number'] ?? ''));
                $forwardBusy = preg_replace('/[^0-9+*#]/', '', trim($_POST['cf_busy_number'] ?? ''));
                $forwardNoAnswer = preg_replace('/[^0-9+*#]/', '', trim($_POST['cf_noanswer_number'] ?? ''));
                $noAnswerTimeout = max(5, min(120, intval($_POST['cf_noanswer_timeout'] ?? 20)));

                $currentExtDetails = MyPhoneRepository::getUserExtensionDetails($userId) ?: [];
                $mode = $currentExtDetails['allowed_phone_mode'] ?? ($user['allowed_phone_mode'] ?? 'web');
                if (userHasRole('admin')) {
                    if (isset($_POST['phone_modes']) && is_array($_POST['phone_modes'])) {
                        $mode = formatPhoneModes($_POST['phone_modes']);
                    } elseif (isset($_POST['allowed_phone_modes']) && is_array($_POST['allowed_phone_modes'])) {
                        $mode = formatPhoneModes($_POST['allowed_phone_modes']);
                    } elseif (isset($_POST['allowed_phone_mode'])) {
                        $mode = formatPhoneModes(parsePhoneModes($_POST['allowed_phone_mode']));
                    }
                }

                $dndChanged = ((int) ($currentExtDetails['dnd_enabled'] ?? 0) !== $dnd);
                $changed = MyPhoneRepository::phoneSettingsChanged(
                    $currentExtDetails,
                    null,
                    $forwardAlways,
                    $mode,
                    $forwardBusy,
                    $forwardNoAnswer,
                    $noAnswerTimeout,
                    $callScreening
                );
                MyPhoneRepository::updatePhoneSettings(
                    $userId,
                    $dnd,
                    $forwardAlways,
                    $mode,
                    $forwardBusy,
                    $forwardNoAnswer,
                    $noAnswerTimeout,
                    $callScreening,
                    $autoAnswerMode,
                    $autoAnswerAllowed
                );
                try {
                    require_once dirname(__DIR__) . '/services/ExtensionService.php';
                    $followMeCols = ExtensionService::followMeColumns($_POST);
                    if (MyPhoneRepository::followMeChanged($currentExtDetails, $followMeCols)) {
                        $changed = true;
                    }
                    MyPhoneRepository::updateFollowMe($userId, $followMeCols);
                } catch (\Exception $e) {
                    static::notifyError($e->getMessage());
                }

                // Update session state for current user
                $_SESSION['allowed_phone_mode'] = $mode;
                require_once dirname(__DIR__) . '/services/ui/LayoutThemeService.php';
                LayoutThemeService::setUserPrefFlag($userId, 'always_show_keypad', isset($_POST['always_show_keypad']));

                if ($dndChanged) {
                    $userExt = trim((string) ($currentExtDetails['extension'] ?? ($user['extension'] ?? '')));
                    if ($userExt !== '') {
                        require_once dirname(__DIR__) . '/services/LampService.php';
                        LampService::refreshDnd($userExt, (bool) $dnd);
                    }
                }

                $applied = true;
                if ($changed) {
                    $applied = false;
                    try {
                        $dialplanApplied = syncGeneralDialplan();
                        $voicemailApplied = syncVoicemail();
                        $applied = $dialplanApplied && $voicemailApplied;
                    } catch (\Throwable $e) {
                        error_log('My Phone call settings sync: ' . $e->getMessage());
                    }
                }

                $logDetail = "DND: {$dnd}, CFA: {$forwardAlways}, CFB: {$forwardBusy}, CFNA: {$forwardNoAnswer} ({$noAnswerTimeout}s), Mode: {$mode}";
                writeAuditLog(null, 'user_settings', 'phone', $logDetail, 'update', $userId);
                if ($applied) {
                    static::notifySuccess(t('my_phone.msg_settings_saved'));
                } else {
                    static::notifyError(t('my_phone.msg_settings_saved_apply_failed'));
                }
            }
            static::redirect('/my-phone?tab=calls');
            return;
        }

        if (static::isPost() && ($_POST['action'] ?? '') === 'save_voicemail') {
            if (!static::verifyCsrf()) {
                static::notifyError(t('my_phone.msg_csrf_error'));
            } elseif (!hasModulePermission('my_phone', 'edit')) {
                static::notifyError(t('roles.read_only_badge'));
            } else {
                $vm = ['voicemail_pin' => $_POST['voicemail_pin'] ?? '', 'voicemail_email' => $_POST['voicemail_email'] ?? ''];
                foreach (['voicemail_enabled', 'voicemail_email_notify', 'voicemail_attach_audio', 'vm_on_noanswer', 'vm_on_busy', 'vm_on_unavail', 'vm_always'] as $k) {
                    $vm[$k] = isset($_POST[$k]) ? 1 : 0;
                }
                try {
                    $prevVm = MyPhoneRepository::getUserExtensionDetails($userId) ?: [];
                    $prevEnabled = (int) ($prevVm['voicemail_enabled'] ?? 0);
                    MyPhoneRepository::updateVoicemailSettings($userId, $vm);
                    if ($prevEnabled !== (int) $vm['voicemail_enabled']) {
                        markPendingSync('extensions', 'voicemail', (string) $userId, "Extension MWI (#{$userId})", 'update', $userId);
                    }
                    try {
                        require_once dirname(__DIR__) . '/sync/SyncGeneralDialplan.php';
                        syncGeneralDialplan();
                        require_once dirname(__DIR__) . '/sync/SyncVoicemail.php';
                        syncVoicemail();
                    } catch (\Throwable $e) {
                        // Non-fatal if reload fails; pending sync will catch it
                    }
                    writeAuditLog(null, 'user_settings', 'voicemail',
                        "Voicemail: {$vm['voicemail_enabled']}, mail: {$vm['voicemail_email_notify']}, attach: {$vm['voicemail_attach_audio']}", 'update', $userId);
                    static::notifySuccess(t('my_phone.msg_settings_saved'));
                } catch (\InvalidArgumentException $e) {
                    static::notifyError($e->getMessage());
                }
            }
            static::redirect('/my-phone?tab=settings');
            return;
        }

        if (static::isPost() && ($_POST['action'] ?? '') === 'remove_mobile_device') {
            if (!static::verifyCsrf()) {
                static::notifyError(t('my_phone.msg_csrf_error'));
            } elseif (!hasModulePermission('my_phone', 'edit')) {
                static::notifyError(t('roles.read_only_badge'));
            } else {
                $deviceRowId = (int) ($_POST['device_id'] ?? 0);
                if (MyPhoneRepository::deactivateMobileDevice($userId, $deviceRowId)) {
                    markPendingSync('general_dialplan', 'mobile_device', (string) $deviceRowId, 'Removed mobile device registration', 'delete', $userId);
                    try {
                        require_once dirname(__DIR__) . '/sync/SyncGeneralDialplan.php';
                        syncGeneralDialplan();
                    } catch (\Throwable $e) {
                        // Pending sync marker remains set if immediate dialplan apply fails.
                    }
                    writeAuditLog('general_dialplan', 'mobile_device', (string) $deviceRowId, 'Removed mobile device registration', 'delete', $userId);
                    static::notifySuccess(t('mobile_api.device_deactivated'));
                } else {
                    static::notifyError(t('common.action_failed'));
                }
            }
            static::redirect('/my-phone?tab=settings');
            return;
        }

        if (static::isPost() && in_array($_POST['action'] ?? '', ['save_appearance', 'reset_appearance', 'upload_avatar', 'remove_avatar'], true)) {
            if (!static::verifyCsrf()) {
                static::notifyError(t('my_phone.msg_csrf_error'));
            } else {
                require_once dirname(__DIR__) . '/services/ui/LayoutThemeService.php';
                $act = (string) ($_POST['action'] ?? '');
                if ($act === 'reset_appearance') {
                    LayoutThemeService::resetUserPrefs($userId);
                    writeAuditLog(null, 'user_settings', 'appearance', 'Reset personal theme & layout to system defaults', 'update', $userId);
                    static::notifySuccess(t('my_phone.msg_settings_saved'));
                } elseif ($act === 'upload_avatar') {
                    $res = LayoutThemeService::saveUserAvatarUpload($userId, $_FILES['avatar'] ?? []);
                    if (!empty($res['success'])) {
                        writeAuditLog('security', 'sys_users', (string) $userId, "User '{$user['username']}' updated profile photo.", 'update', $userId);
                        static::notifySuccess((string) ($res['message'] ?? t('security.avatar_uploaded', 'Profile photo updated.')));
                    } else {
                        static::notifyError((string) ($res['error'] ?? t('common.action_failed')));
                    }
                } elseif ($act === 'remove_avatar') {
                    $res = LayoutThemeService::deleteUserAvatar($userId);
                    writeAuditLog('security', 'sys_users', (string) $userId, "User '{$user['username']}' removed profile photo.", 'update', $userId);
                    static::notifySuccess($res['message']);
                } else {
                    $savedPrefs = LayoutThemeService::saveUserPrefs($userId, $_POST);
                    writeAuditLog(null, 'user_settings', 'appearance', 'Theme: ' . ($savedPrefs['ui_theme'] ?? 'classic'), 'update', $userId);
                    static::notifySuccess(t('my_phone.msg_settings_saved'));
                }
            }
            static::redirect('/my-phone?tab=appearance');
            return;
        }

        $extDetails = MyPhoneRepository::getUserExtensionDetails($userId);
        $ext = trim($extDetails['extension'] ?? '');

        require_once dirname(__DIR__) . '/services/VoicemailService.php';
        $voicemailMessages = VoicemailService::getVoicemailMessages($ext);

        $tab = trim($_GET['tab'] ?? 'history');
        if (!in_array($tab, ['history', 'calls', 'settings', 'appearance', 'voicemail'], true)) {
            $tab = 'history';
        }

        $filter = trim($_GET['filter'] ?? 'all');
        if (!in_array($filter, ['all', 'in', 'out', 'missed'], true)) {
            $filter = 'all';
        }

        $search = trim($_GET['q'] ?? '');

        $stats = MyPhoneRepository::getCallStats($ext, $userId);
        $calls = MyPhoneRepository::getRecentCalls($ext, $filter === 'all' ? null : $filter, $search, 100, $userId);
        $directory = MyPhoneRepository::getInternalDirectory();

        $pjsipStatuses = AsteriskHelper::getPJSIPStatuses();
        $ownStatuses = AsteriskHelper::endpointStatuses($pjsipStatuses, $ext);
        $sipStatus = $ownStatuses['sip'];
        $webrtcStatus = $ownStatuses['webrtc'];
        $mobileStatus = $ownStatuses['mobile'];

        $rawSipHost = trim((string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1'));
        $parsedSipHost = $rawSipHost !== '' ? parse_url('https://' . $rawSipHost, PHP_URL_HOST) : null;
        $displaySipHost = (is_string($parsedSipHost) && $parsedSipHost !== '') ? trim($parsedSipHost, '[]') : '127.0.0.1';
        $displaySipPort = MyPhoneRepository::getSipDisplayPort();

        $page_title = t('my_phone.title');
        static::renderPage('my_phone/index', [
            'user' => $user,
            'extDetails' => $extDetails,
            'ext' => $ext,
            'stats' => $stats,
            'calls' => $calls,
            'directory' => $directory,
            'filter' => $filter,
            'search' => $search,
            'tab' => $tab,
            'sipIdle' => AsteriskHelper::isEndpointIdle($sipStatus),
            'webrtcIdle' => AsteriskHelper::isEndpointIdle($webrtcStatus),
            'mobileIdle' => AsteriskHelper::isEndpointIdle($mobileStatus),
            'mobileDevices' => MyPhoneRepository::getUserMobileDevices($userId),
            'voicemailMessages' => $voicemailMessages,
            'displaySipHost' => $displaySipHost,
            'displaySipPort' => $displaySipPort,
        ], ['title' => $page_title]);
    }
}
