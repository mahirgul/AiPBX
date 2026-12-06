<?php
/** Portal-session phone preferences and extension directory for AiPBX Browser. */
declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/asterisk_helper.php';
require_once __DIR__ . '/../src/repositories/MyPhoneRepository.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
};

$user = getCurrentUser();
$userId = (int) ($user['id'] ?? 0);
$extension = (string) ($user['extension'] ?? '');
$canView = hasModulePermission('my_phone', 'view');
$canControlQueues = canOperateOwnCallCenterAgent();
if (!$userId || !preg_match('/^[0-9]{2,8}$/D', $extension) || (!$canView && !$canControlQueues)) {
    $reply(['success' => false], 403);
    return;
}

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = $_GET['action'] ?? 'status';
if ($method === 'GET') {
    $canEdit = $canView && hasModulePermission('my_phone', 'edit');
    session_abort();
    if ($action === 'directory') {
        if (!$canView) {
            $reply(['success' => false], 403);
            return;
        }
        $query = $_GET['q'] ?? '';
        if (!is_string($query)) {
            $reply(['success' => false], 400);
            return;
        }
        $query = trim(mb_substr($query, 0, 80));
        if ($query === '') {
            $reply(['success' => true, 'contacts' => []]);
            return;
        }
        $search = $db->prepare(
            "SELECT extension, full_name AS name, dnd_enabled FROM sys_users
             WHERE is_active = 1 AND extension REGEXP '^[0-9]{2,8}$'
               AND COALESCE(extension_type, 'sip') = 'sip'
               AND (LOCATE(?, extension) > 0 OR LOCATE(?, full_name) > 0)
             ORDER BY extension = ? DESC, full_name, extension LIMIT 25"
        );
        $search->execute([$query, $query, $query]);
        $rows = $search->fetchAll(PDO::FETCH_ASSOC);
        $devices = $rows === [] ? [] : AsteriskHelper::getPJSIPStatuses();
        $contacts = [];
        foreach ($rows as $item) {
            $ext = (string) $item['extension'];
            $own = AsteriskHelper::endpointStatuses($devices, $ext);
            $statuses = [$own['sip'] ?? '', $own['webrtc'] ?? '', $own['mobile'] ?? ''];
            $classified = array_map([AsteriskHelper::class, 'classifyStatus'], $statuses);
            $presence = match (true) {
                (bool) $item['dnd_enabled'] => 'dnd',
                in_array('busy', $classified, true), in_array('Busy', $statuses, true) => 'busy',
                in_array('Ringing', $statuses, true) => 'ringing',
                in_array('idle', $classified, true) => 'available',
                !$own['available'] => 'unknown',
                default => 'offline',
            };
            $contacts[] = ['extension' => $ext, 'name' => (string) $item['name'], 'presence' => $presence];
        }
        $reply(['success' => true, 'contacts' => $contacts]);
        return;
    }

    if ($action === 'status') {
        require_once __DIR__ . '/../src/services/ParkingService.php';
        $park = ParkingService::getConfig();
        $profile = $db->prepare("SELECT dnd_enabled FROM sys_users WHERE id = ? AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip'");
        $profile->execute([$userId]);
        $dnd = $profile->fetchColumn();
        $pending = $db->prepare("SELECT 1 FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_id = ? LIMIT 1");
        $pending->execute([$extension]);
        $reply([
            'success' => true,
            'dnd' => !$canView || $dnd === false ? null : (bool) $dnd,
            'canChangeDnd' => $canEdit && $dnd !== false,
            'canControlQueues' => $canControlQueues,
            'canMoveCall' => $canEdit || $canControlQueues,
            'dndPending' => $canView && (bool) $pending->fetchColumn(),
            'parkNumber' => !empty($park['is_active']) ? (string) $park['parkext'] : '',
        ]);
        return;
    }
}

if ($method === 'POST' && $action === 'dnd') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!$canView || !hasModulePermission('my_phone', 'edit') || !is_string($csrf) || !verifyCSRFToken($csrf)) {
        $reply(['success' => false], 403);
        return;
    }
    $enabled = $_POST['enabled'] ?? '';
    if (!in_array($enabled, ['0', '1'], true)) {
        $reply(['success' => false], 400);
        return;
    }
    require_once __DIR__ . '/../src/asterisk_sync.php';
    require_once __DIR__ . '/../src/sync/SyncGeneralDialplan.php';
    $pendingBefore = $_SESSION['pending_sync_marked'] ?? null;
    $row = null;
    try {
        $db->beginTransaction();
        $profile = $db->prepare("SELECT dnd_enabled FROM sys_users WHERE id = ? AND extension = ? AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip' FOR UPDATE");
        $profile->execute([$userId, $extension]);
        $dnd = $profile->fetchColumn();
        if ($dnd === false) {
            $db->rollBack();
            $reply(['success' => false], 403);
            return;
        }
        $result = MyPhoneRepository::setDnd($userId, $enabled === '1', (bool) $dnd);
        $changed = $result['changed'];
        if ($changed) {
            $queueWasEmpty = !$db->query('SELECT 1 FROM sys_pending_sync LIMIT 1')->fetchColumn();
            markPendingSync('general_dialplan', 'browser_phone_dnd', $extension, 'Browser phone DND', 'update', $userId);
            writeAuditLog('my_phone', 'user_settings', 'phone', 'Browser phone DND: ' . $enabled, 'update', $userId);
            if ($queueWasEmpty) {
                $pending = $db->prepare("SELECT id, revision FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'browser_phone_dnd' AND entity_id = ?");
                $pending->execute([$extension]);
                $row = $pending->fetch(PDO::FETCH_ASSOC);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Browser phone DND: ' . $error->getMessage());
        $reply(['success' => false], 500);
        return;
    } finally {
        if ($pendingBefore === null) {
            unset($_SESSION['pending_sync_marked']);
        } else {
            $_SESSION['pending_sync_marked'] = $pendingBefore;
        }
        session_write_close();
    }
    if ($row) {
        try {
            applyIsolatedGeneralDialplanChange((int) $row['id'], (int) $row['revision'], $userId, 'Browser phone');
        } catch (RuntimeException $error) {
            error_log('Browser phone DND: ' . $error->getMessage());
        }
    }
    $pending = $db->prepare("SELECT 1 FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_id = ? LIMIT 1");
    $pending->execute([$extension]);
    $reply(['success' => true, 'dnd' => $enabled === '1', 'dndPending' => (bool) $pending->fetchColumn()]);
    return;
}

if ($method === 'POST' && in_array($action, ['park', 'transfer'], true)) {
    $csrf = $_POST['csrf_token'] ?? '';
    if ((!$canControlQueues && !hasModulePermission('my_phone', 'edit')) || !is_string($csrf) || !verifyCSRFToken($csrf)) {
        $reply(['success' => false], 403);
        return;
    }
    $callId = $_POST['call_id'] ?? '';
    $target = $_POST['target'] ?? '';
    if (!is_string($callId) || !preg_match('/^[A-Za-z0-9.!%*_+\x60\x27~@-]{1,160}$/D', $callId)
        || ($action === 'transfer' && (!is_string($target) || !preg_match('/^\+?[0-9]{1,20}$/D', $target)))) {
        $reply(['success' => false, 'error' => t('browser_phone.invalid_destination')], 400);
        return;
    }
    session_write_close();
    if ($action === 'park') {
        require_once __DIR__ . '/../src/services/ParkingService.php';
        if (empty(ParkingService::getConfig()['is_active'])) {
            $reply(['success' => false, 'error' => t('browser_phone.parking_disabled')], 409);
            return;
        }
    }
    require_once __DIR__ . '/../src/services/AgentCallControl.php';
    $device = '';
    foreach (findAgentChannels($extension) as $candidate) {
        if (!preg_match('#^PJSIP/' . $extension . '-webrtc-[a-fA-F0-9]{8}$#D', $candidate)) {
            continue;
        }
        $result = sendAMICommand("Action: Getvar\r\nChannel: $candidate\r\nVariable: CHANNEL(pjsip,call-id)\r\n\r\n");
        if ($result && str_contains($result, 'Response: Success')
            && preg_match('/^Value: ([^\r\n]+)$/m', str_replace("\r", '', $result), $matches) && $matches[1] === $callId) {
            $device = $candidate;
            break;
        }
    }
    $caller = $device === '' ? null : findCallerChannelForAgent($extension, null, $device);
    if ($caller === null || !preg_match('#^[A-Za-z0-9_./@;-]{1,160}$#D', $caller)) {
        $reply(['success' => false, 'error' => t('browser_phone.call_unavailable')], 409);
        return;
    }
    $body = ['success' => true];
    if ($action === 'park') {
        $result = sendAMICommand("Action: Park\r\nChannel: $caller\r\nAnnounceChannel: $device\r\nTimeoutChannel: $device\r\nParkinglot: default\r\n\r\n");
        $success = $result && str_contains($result, 'Response: Success');
        for ($attempt = 0; $success && $attempt < 3; $attempt++) {
            $parked = sendAMICommand("Action: ParkedCalls\r\nParkingLot: default\r\n\r\n", 'ParkedCallsComplete');
            $slot = $parked ? parkedSlotForChannel($parked, $caller) : null;
            if ($slot !== null) {
                $body['parkingSlot'] = $slot;
                break;
            }
            if ($attempt < 2) {
                usleep(75_000);
            }
        }
    } else {
        $success = redirectAgentCaller($caller, $target, $user, $db);
    }
    $reply($success ? $body : ['success' => false, 'error' => t('browser_phone.move_failed')], $success ? 200 : 409);
    return;
}

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    $reply(['success' => false], 405);
} else {
    $reply(['success' => false], 400);
}
