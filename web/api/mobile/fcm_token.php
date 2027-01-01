<?php
require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, POST, DELETE, OPTIONS');

require_once __DIR__ . '/../../src/core/BaseRepository.php';
require_once __DIR__ . '/../../src/pending_sync.php';

$user = requireMobileAuth();
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'DELETE'], true)) {
    requireMobilePermission($user, 'my_phone', 'edit');
} else {
    requireMobilePermission($user, 'my_phone', 'view');
}
$userId = (int)$user['id'];
$extension = trim($user['extension'] ?? '');

$db = getDB();

$hasPushDevice = static function (PDO $db, string $ext): bool {
    if ($ext === '') {
        return false;
    }
    $st = $db->prepare("SELECT 1 FROM sys_mobile_devices WHERE extension = ? AND is_active = 1 AND ((fcm_token IS NOT NULL AND fcm_token <> '') OR voip_token IS NOT NULL) AND push_type <> 'none' LIMIT 1");
    $st->execute([$ext]);
    return (bool) $st->fetchColumn();
};

$syncPushDialplanIfTransitioned = static function (PDO $db, array $beforeStates, int $actorUserId) use ($hasPushDevice): void {
    $changedExts = [];
    foreach ($beforeStates as $ext => $hadPush) {
        if ($ext !== '' && $hasPushDevice($db, $ext) !== (bool) $hadPush) {
            $changedExts[] = $ext;
        }
    }
    if ($changedExts === []) {
        return;
    }
    try {
        $queueWasEmpty = !$db->query('SELECT 1 FROM sys_pending_sync LIMIT 1')->fetchColumn();
        $labelExt = implode(',', $changedExts);
        markPendingSync('general_dialplan', 'mobile_device', $changedExts[0], "Mobile push devices changed: {$labelExt}", 'update', $actorUserId);
        if ($queueWasEmpty) {
            $pending = $db->prepare("SELECT id, revision FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'mobile_device' AND entity_id = ?");
            $pending->execute([$changedExts[0]]);
            $row = $pending->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                require_once __DIR__ . '/../../src/asterisk_sync.php';
                applyIsolatedGeneralDialplanChange((int) $row['id'], (int) $row['revision'], $actorUserId, 'Mobile push');
            }
        }
    } catch (\Throwable $e) {
        error_log('fcm_token.php: general dialplan push sync failed: ' . $e->getMessage());
    }
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $json = mobileInput();

    $fcmTokenRaw = mb_substr(trim((string) ($json['fcm_token'] ?? $_POST['fcm_token'] ?? '')), 0, 512);
    $deviceId = mb_substr(trim((string) ($json['device_id'] ?? $_POST['device_id'] ?? '')), 0, 128);
    $deviceName = mb_substr(trim((string) ($json['device_name'] ?? $_POST['device_name'] ?? '')), 0, 128);
    $platformRaw = strtolower(trim((string) ($json['platform'] ?? $_POST['platform'] ?? 'android')));
    $platform = in_array($platformRaw, ['android', 'ios'], true) ? $platformRaw : 'android';
    $appVersion = mb_substr(trim((string) ($json['app_version'] ?? $_POST['app_version'] ?? '')), 0, 32);

    // Treat fake/test tokens or empty values as null
    $fcmToken = ($fcmTokenRaw === '' || str_starts_with($fcmTokenRaw, 'device_') || str_starts_with($fcmTokenRaw, 'test_')) ? null : $fcmTokenRaw;

    // iOS sends its APNs device token in fcm_token with push_type = 'apns',
    // plus the PushKit VoIP token (incoming calls) in voip_token.
    $tokenType = (trim($json['push_type'] ?? $_POST['push_type'] ?? '') === 'apns') ? 'apns' : 'fcm';
    $hasVoipParam = array_key_exists('voip_token', $json) || isset($_POST['voip_token']);
    $voipTokenRaw = trim((string)($json['voip_token'] ?? $_POST['voip_token'] ?? ''));
    $voipToken = preg_match('/^[0-9a-fA-F]{64}$/', $voipTokenRaw) ? strtolower($voipTokenRaw) : null;
    // A VoIP token alone is enough to wake an iPhone for a call.
    $pushType = ($fcmToken !== null || ($tokenType === 'apns' && $voipToken !== null)) ? $tokenType : 'none';
    $beforePush = [];
    if ($extension !== '') {
        $beforePush[$extension] = $hasPushDevice($db, $extension);
    }
    if ($voipToken !== null) {
        $vStmt = $db->prepare("SELECT DISTINCT extension FROM sys_mobile_devices WHERE voip_token = ? AND NOT (user_id = ? AND device_id <=> ?)");
        $vStmt->execute([$voipToken, $userId, $deviceId !== '' ? $deviceId : null]);
        foreach ($vStmt->fetchAll(PDO::FETCH_COLUMN) as $vExt) {
            $vExt = trim((string) $vExt);
            if ($vExt !== '' && !array_key_exists($vExt, $beforePush)) {
                $beforePush[$vExt] = $hasPushDevice($db, $vExt);
            }
        }
        // A VoIP token belongs to one install: drop it from any other row.
        $db->prepare("UPDATE sys_mobile_devices SET voip_token = NULL WHERE voip_token = ? AND NOT (user_id = ? AND device_id <=> ?)")
           ->execute([$voipToken, $userId, $deviceId !== '' ? $deviceId : null]);
    }

    if ($deviceId === '' && $fcmToken === null) {
        mobileError('device_id or fcm_token is required.', 400);
    }

    // Find the existing record: by device_id first, otherwise by fcm_token
    $existing = null;
    if ($deviceId !== '') {
        $stmt = $db->prepare("SELECT id, fcm_token, push_type, voip_token FROM sys_mobile_devices WHERE user_id = ? AND device_id = ? LIMIT 1");
        $stmt->execute([$userId, $deviceId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$existing && $fcmToken !== null) {
        // The same FCM token under ANOTHER user: an FCM token belongs to one app
        // install, so that phone now signs in as this user. The other row is not
        // taken over (its history stays) but switched off: otherwise the previous
        // user's calls and messages would still ring on this phone.
        $stmt = $db->prepare("SELECT id, user_id, extension, fcm_token, push_type, voip_token FROM sys_mobile_devices WHERE fcm_token = ? LIMIT 1");
        $stmt->execute([$fcmToken]);
        $foreign = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($foreign && (int) $foreign['user_id'] === (int) $userId) {
            $existing = $foreign;
        } elseif ($foreign) {
            $foreignExt = trim((string) ($foreign['extension'] ?? ''));
            if ($foreignExt !== '' && !array_key_exists($foreignExt, $beforePush)) {
                $beforePush[$foreignExt] = $hasPushDevice($db, $foreignExt);
            }
            $db->prepare("UPDATE sys_mobile_devices 
                             SET is_active = 0, 
                                 fcm_token = CONCAT('revoked:', id, ':', UNIX_TIMESTAMP()), 
                                 push_type = 'none',
                                 voip_token = NULL,
                                 updated_at = NOW() 
                           WHERE id = ?")
               ->execute([$foreign['id']]);
            error_log("fcm_token.php: token reassigned, old record deactivated (id={$foreign['id']}, old user_id={$foreign['user_id']})");
        }
    }

    if ($existing) {
        // If the new token is null and a token was registered before, keep the old token
        $tokenToSave = ($fcmToken !== null) ? $fcmToken : ($existing['fcm_token'] ?: null);
        $voipToSave = $hasVoipParam ? $voipToken : ($existing['voip_token'] ?? null);
        if ($pushType !== 'none') {
            $typeToSave = $pushType;
        } elseif ($tokenToSave !== null || $voipToSave !== null) {
            $typeToSave = (($existing['push_type'] ?? '') === 'apns' || $voipToSave !== null) ? 'apns' : 'fcm';
        } else {
            $typeToSave = 'none';
        }

        $stmt = $db->prepare("UPDATE sys_mobile_devices 
                              SET user_id = ?, extension = ?, fcm_token = ?, push_type = ?, voip_token = ?,
                                  device_id = IF(? != '', ?, device_id),
                                  device_name = IF(? != '', ?, device_name),
                                  platform = ?, app_version = ?, is_active = 1, updated_at = NOW()
                              WHERE id = ?");
        $stmt->execute([
            $userId, $extension, $tokenToSave, $typeToSave, $voipToSave,
            $deviceId, $deviceId,
            $deviceName, $deviceName,
            $platform, $appVersion,
            $existing['id']
        ]);
        $id = $existing['id'];
    } else {
        $stmt = $db->prepare("INSERT INTO sys_mobile_devices 
                              (user_id, extension, fcm_token, push_type, voip_token, device_id, device_name, platform, app_version, is_active, created_at, updated_at) 
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())");
        $stmt->execute([
            $userId, $extension, $fcmToken, $pushType, $voipToken,
            $deviceId !== '' ? $deviceId : null,
            $deviceName !== '' ? $deviceName : null,
            $platform,
            $appVersion !== '' ? $appVersion : null
        ]);
        $id = $db->lastInsertId();
    }

    // Deduplicate stale reinstall rows of the same hardware model for this user
    // (skip generic OS labels like "iPhone" so two iPhones on one extension stay separate).
    $normName = strtolower(trim($deviceName));
    $genericNames = ['', 'iphone', 'ipad', 'android', 'ios', 'mobile'];
    if (!in_array($normName, $genericNames, true)) {
        $dedupStmt = $db->prepare(
            "UPDATE sys_mobile_devices
             SET is_active = 0, voip_token = NULL, updated_at = NOW()
             WHERE user_id = ?
               AND platform = ?
               AND device_name = ?
               AND id <> ?
               AND is_active = 1
               AND (
                   push_type = 'none'
                   OR updated_at < (NOW() - INTERVAL 7 DAY)
                   OR (? <> '' AND COALESCE(app_version, '') <> ? AND updated_at < (NOW() - INTERVAL 1 DAY))
               )"
        );
        $dedupStmt->execute([$userId, $platform, $deviceName, (int) $id, $appVersion, $appVersion]);
    }

    // Prune expired device registrations (mobile tokens expire after 30 days; 45-day grace window).
    $db->prepare(
        "UPDATE sys_mobile_devices
         SET is_active = 0, voip_token = NULL
         WHERE user_id = ?
           AND id <> ?
           AND is_active = 1
           AND updated_at < (NOW() - INTERVAL 45 DAY)"
    )->execute([$userId, (int) $id]);

    $syncPushDialplanIfTransitioned($db, $beforePush, $userId);

    mobileJson([
        'success' => true,
        'message' => t('mobile_api.device_saved'),
        'device_id' => $deviceId,
        'push_type' => $existing ? $typeToSave : $pushType,
        'id' => (int)$id
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $json = mobileInput();

    $fcmToken = trim($json['fcm_token'] ?? $_GET['fcm_token'] ?? '');
    $deviceId = trim($json['device_id'] ?? $_GET['device_id'] ?? '');
    $beforePush = $extension !== '' ? [$extension => $hasPushDevice($db, $extension)] : [];

    if ($deviceId !== '') {
        $stmt = $db->prepare("UPDATE sys_mobile_devices SET is_active = 0, updated_at = NOW() WHERE user_id = ? AND device_id = ?");
        $stmt->execute([$userId, $deviceId]);
    } elseif ($fcmToken !== '') {
        $stmt = $db->prepare("UPDATE sys_mobile_devices SET is_active = 0, updated_at = NOW() WHERE user_id = ? AND fcm_token = ?");
        $stmt->execute([$userId, $fcmToken]);
    } else {
        $stmt = $db->prepare("UPDATE sys_mobile_devices SET is_active = 0, updated_at = NOW() WHERE user_id = ?");
        $stmt->execute([$userId]);
    }

    $syncPushDialplanIfTransitioned($db, $beforePush, $userId);

    mobileJson([
        'success' => true,
        'message' => t('mobile_api.device_deactivated')
    ]);
}

// GET - list the user's active devices (excluding expired >45d rows)
$stmt = $db->prepare("SELECT id, extension, device_id, device_name, platform, app_version, is_active, created_at, updated_at 
                      FROM sys_mobile_devices 
                      WHERE user_id = ? AND is_active = 1 AND updated_at >= (NOW() - INTERVAL 45 DAY)
                      ORDER BY updated_at DESC");
$stmt->execute([$userId]);
$devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

mobileJson([
    'success' => true,
    'total' => count($devices),
    'devices' => $devices
]);
