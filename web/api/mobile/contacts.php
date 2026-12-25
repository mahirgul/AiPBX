<?php
require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, OPTIONS');

require_once __DIR__ . '/../../src/core/BaseRepository.php';
require_once __DIR__ . '/../../src/repositories/MyPhoneRepository.php';
require_once __DIR__ . '/../../src/asterisk_helper.php';

$user = requireMobileAuth();
requireMobilePermission($user, 'my_phone', 'view');

$directory = MyPhoneRepository::getInternalDirectory();
$pjsipStatuses = AsteriskHelper::getPJSIPStatuses();

// Get the online user list from the chat service (aipbx-chat)
$chatOnline = [];
try {
    require_once __DIR__ . '/../../src/services/FileStorageService.php';
    $internalTok = FileStorageService::internalToken();
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 0.5,
            'ignore_errors' => true,
            'header' => "X-AiPBX-Internal: {$internalTok}\r\n"
        ]
    ]);
    $chatPort = filter_var(portalEnv('CHAT_PORT', '8086'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) ?: 8086;
    $chatResp = @file_get_contents("http://127.0.0.1:{$chatPort}/api/internal/presence", false, $ctx);
    if ($chatResp !== false) {
        $chatData = json_decode($chatResp, true);
        if (!empty($chatData['online']) && is_array($chatData['online'])) {
            $chatOnline = array_flip($chatData['online']);
        }
    }
} catch (\Throwable $e) {}

// Role display names: built-in roles in the app's language, custom ones as typed.
$roleNames = [];
foreach (localizeRoles(getDB()->query('SELECT role_key, role_name FROM sys_roles')->fetchAll()) as $r) {
    $roleNames[$r['role_key']] = $r['role_name'];
}

$contacts = [];
foreach ($directory as $contact) {
    $cExt = trim($contact['extension'] ?? '');
    if ($cExt === '') {
        continue;
    }

    $own = AsteriskHelper::endpointStatuses($pjsipStatuses, $cExt);
    $sipStatus = $own['sip'] ?? 'Unavailable';
    $webrtcStatus = $own['webrtc'] ?? 'Unavailable';
    $mobWebrtcStatus = $own['mobile'] ?? 'Unavailable';
    $isChatOnline = isset($chatOnline[$cExt]);

    // Status: classify all Asterisk 22 PJSIP states (including Ringing, Ring+Inuse, On Hold).
    $rawStates = [$sipStatus, $webrtcStatus, $mobWebrtcStatus];
    $classes = array_map([AsteriskHelper::class, 'classifyStatus'], $rawStates);
    $isRinging = array_filter($rawStates, static fn(string $s): bool => stripos($s, 'ringing') !== false) !== [];
    $isBusy = in_array('busy', $classes, true) || $isRinging;
    $isOnline = $isBusy || in_array('idle', $classes, true) || $isChatOnline;

    $status = 'offline';
    if ($isBusy) {
        $status = 'busy';
    } elseif ($isOnline) {
        $status = 'online';
    }

    $contacts[] = [
        'extension' => $cExt,
        'name' => $contact['full_name'] ?? $cExt,
        'role' => $contact['role'] ?? '',
        'role_name' => $roleNames[$contact['role'] ?? ''] ?? '',
        'status' => $status,
        'sip_status' => $sipStatus,
        'webrtc_status' => $webrtcStatus,
        'mob_webrtc_status' => $mobWebrtcStatus,
        'chat_status' => $isChatOnline ? 'online' : 'offline',
    ];
}

mobileJson([
    'success' => true,
    'total' => count($contacts),
    'contacts' => $contacts
]);
