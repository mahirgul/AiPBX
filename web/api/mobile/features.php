<?php
require_once __DIR__ . '/../../src/services/ChatSettingsService.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/services/MobileExternalInboxService.php';
require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, POST, OPTIONS');

require_once __DIR__ . '/../../src/core/BaseRepository.php';
require_once __DIR__ . '/../../src/repositories/MyPhoneRepository.php';
require_once __DIR__ . '/../../src/helpers.php';
require_once __DIR__ . '/../../src/asterisk_sync.php';

$user = requireMobileAuth();
requireMobilePermission($user, 'my_phone', $_SERVER['REQUEST_METHOD'] === 'POST' ? 'edit' : 'view');
$userId = (int)$user['id'];

function mobileConferenceRooms(): array {
    $prefix = getConferencePrefix();
    $rows = getDB()->query("SELECT id, room_number, title, user_pin, video_mode FROM pbx_conferences WHERE is_active = 1 ORDER BY room_number ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $rooms = [];
    foreach ($rows as $r) {
        $num = (string)($r['room_number'] ?? '');
        $rooms[] = [
            'id' => (int)$r['id'],
            'room_number' => $num,
            'dial_number' => $prefix . $num,
            'title' => (string)($r['title'] ?? ''),
            'has_pin' => !empty($r['user_pin']),
            'video_mode' => (string)($r['video_mode'] ?? 'none'),
        ];
    }
    return $rooms;
}

function mobileExternalChannels(array $user): array {
    try {
        return MobileExternalInboxService::visibleChannels($user);
    } catch (\Throwable $e) {
        error_log('mobile/features.php external channels error: ' . $e->getMessage());
        return [];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $json = mobileInput();

    $currentDetails = MyPhoneRepository::getUserExtensionDetails($userId) ?: [];

    $dnd = isset($json['dnd_enabled'])
        ? ($json['dnd_enabled'] ? 1 : 0)
        : (isset($_POST['dnd_enabled']) ? ((int)$_POST['dnd_enabled'] ? 1 : 0) : null);

    $callScreening = isset($json['call_screening_enabled'])
        ? ($json['call_screening_enabled'] ? 1 : 0)
        : (isset($_POST['call_screening_enabled']) ? ((int)$_POST['call_screening_enabled'] ? 1 : 0) : null);

    $forward = isset($json['call_forward_number'])
        ? preg_replace('/[^0-9+*#]/', '', trim((string)$json['call_forward_number']))
        : (isset($_POST['call_forward_number'])
            ? preg_replace('/[^0-9+*#]/', '', trim((string)$_POST['call_forward_number']))
            : ($currentDetails['call_forward_number'] ?? ''));

    $forwardBusy = isset($json['cf_busy_number'])
        ? preg_replace('/[^0-9+*#]/', '', trim((string)$json['cf_busy_number']))
        : (isset($_POST['cf_busy_number'])
            ? preg_replace('/[^0-9+*#]/', '', trim((string)$_POST['cf_busy_number']))
            : ($currentDetails['cf_busy_number'] ?? ''));

    $forwardNoAnswer = isset($json['cf_noanswer_number'])
        ? preg_replace('/[^0-9+*#]/', '', trim((string)$json['cf_noanswer_number']))
        : (isset($_POST['cf_noanswer_number'])
            ? preg_replace('/[^0-9+*#]/', '', trim((string)$_POST['cf_noanswer_number']))
            : ($currentDetails['cf_noanswer_number'] ?? ''));

    $noAnswerTimeout = isset($json['cf_noanswer_timeout'])
        ? max(5, min(120, (int)$json['cf_noanswer_timeout']))
        : (isset($_POST['cf_noanswer_timeout'])
            ? max(5, min(120, (int)$_POST['cf_noanswer_timeout']))
            : (int)($currentDetails['cf_noanswer_timeout'] ?? 20));

    $mode = $currentDetails['allowed_phone_mode'] ?? 'web,mobil,sip,video';
    if (mobileUserHasRole($user, 'admin')) {
        if (isset($json['phone_modes']) && is_array($json['phone_modes'])) {
            $mode = formatPhoneModes($json['phone_modes']);
        } elseif (isset($json['allowed_phone_mode'])) {
            $mode = formatPhoneModes(parsePhoneModes($json['allowed_phone_mode']));
        } elseif (isset($_POST['allowed_phone_mode'])) {
            $mode = formatPhoneModes(parsePhoneModes($_POST['allowed_phone_mode']));
        }
    }

    $changed = MyPhoneRepository::phoneSettingsChanged($currentDetails, $dnd, $forward, $mode, $forwardBusy, $forwardNoAnswer, $noAnswerTimeout, $callScreening);
    MyPhoneRepository::updatePhoneSettings($userId, $dnd, $forward, $mode, $forwardBusy, $forwardNoAnswer, $noAnswerTimeout, $callScreening);

    // Asterisk is updated after the database write. Report both outcomes so
    // older clients can still consume the stored settings on a reload failure.
    $applied = true;
    $dialplanStatus = 'unchanged';
    if ($changed) {
        $applied = false;
        try {
            $applied = (bool) syncGeneralDialplan();
        } catch (\Throwable $e) {
            error_log('mobile/features.php dialplan sync error: ' . $e->getMessage());
        }
        $dialplanStatus = $applied ? 'applied' : 'apply_failed';
    }

    $updated = MyPhoneRepository::getUserExtensionDetails($userId);
    $dnd ??= (int) ($updated['dnd_enabled'] ?? 0);
    if (function_exists('writeAuditLog')) {
        writeAuditLog(null, 'mobile_settings', 'phone', "DND: {$dnd}, CFA: {$forward}, CFB: {$forwardBusy}, CFNA: {$forwardNoAnswer} ({$noAnswerTimeout}s), Mode: {$mode}", 'update', $userId);
    }

    mobileJson([
        'success' => true,
        'message' => t($applied ? 'mobile_api.settings_updated' : 'my_phone.msg_settings_saved_apply_failed'),
        'dialplan_applied' => $applied,
        'dialplan_status' => $dialplanStatus,
        'features' => [
            'extension' => $updated['extension'] ?? '',
            'dnd_enabled' => (bool)($updated['dnd_enabled'] ?? false),
            'call_screening_enabled' => (bool)($updated['call_screening_enabled'] ?? false),
            'call_forward_number' => $updated['call_forward_number'] ?? '',
            'cf_busy_number' => $updated['cf_busy_number'] ?? '',
            'cf_noanswer_number' => $updated['cf_noanswer_number'] ?? '',
            'cf_noanswer_timeout' => (int)($updated['cf_noanswer_timeout'] ?? 20),
            'allowed_phone_mode' => $updated['allowed_phone_mode'] ?? 'both',
            'video' => mobileVideoSettings($updated['allowed_phone_mode'] ?? 'both'),
            'conference_prefix' => getConferencePrefix(),
            'chat_calls' => true, // conferences started from a group chat (POST /chat/api/conversations/call)
            'chat_delete_window_minutes' => ChatSettingsService::deleteWindowMinutes(),
            'conference_rooms' => mobileConferenceRooms(),
            'external_channels' => mobileExternalChannels($user)
        ]
    ]);
}

// GET method - return the current state
$details = MyPhoneRepository::getUserExtensionDetails($userId);

mobileJson([
    'success' => true,
    'features' => [
        'extension' => $details['extension'] ?? '',
        'dnd_enabled' => (bool)($details['dnd_enabled'] ?? false),
        'call_screening_enabled' => (bool)($details['call_screening_enabled'] ?? false),
        'call_forward_number' => $details['call_forward_number'] ?? '',
        'cf_busy_number' => $details['cf_busy_number'] ?? '',
        'cf_noanswer_number' => $details['cf_noanswer_number'] ?? '',
        'cf_noanswer_timeout' => (int)($details['cf_noanswer_timeout'] ?? 20),
        'allowed_phone_mode' => $details['allowed_phone_mode'] ?? 'both',
        'video' => mobileVideoSettings($details['allowed_phone_mode'] ?? 'both'),
        'conference_prefix' => getConferencePrefix(),
        'chat_calls' => true, // conferences started from a group chat (POST /chat/api/conversations/call)
        'chat_delete_window_minutes' => ChatSettingsService::deleteWindowMinutes(),
        'conference_rooms' => mobileConferenceRooms(),
        'external_channels' => mobileExternalChannels($user)
    ]
]);
