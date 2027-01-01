<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../src/services/RecordingStorage.php';
requireLogin();

$user = getCurrentUser();
$role = userEffectiveRole();

if ($role !== 'admin'
    && !hasModulePermission('cdr_reports', 'view')
    && !hasModulePermission('queue_reports', 'view')
    && !hasModulePermission('queue_logs', 'view')
    && !hasModulePermission('my_phone', 'view')) {
    http_response_code(403);
    die('Access denied');
}

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    die('Invalid ID');
}

$db = getDB();
$stmt = $db->prepare('SELECT recording_path, agent_extension, caller_num FROM cdrs WHERE id = ?');
$stmt->execute([$id]);
$cdr = $stmt->fetch();

if (!$cdr) {
    http_response_code(404);
    die('Record not found');
}

$user_ext = (string) ($user['extension'] ?? '');
// agent_extension can now also show the CALLED side on calls not routed
// through a queue (see the cdrs view update) — caller_num is checked
// separately too, so the "own call" check covers both caller and callee.
$is_own_call = ($user_ext !== '' && ($cdr['agent_extension'] === $user_ext || $cdr['caller_num'] === $user_ext));
$can_listen_global = ($role === 'admin')
    || (!empty($user['can_listen_recordings']) && !empty($user['can_view_all_cdrs']));
$can_listen_supervised = false;
if (!$can_listen_global && !$is_own_call && !empty($user['can_listen_recordings']) && userHasRole('cc_manager')) {
    $supervisedExts = CcBoardRepository::supervisedMemberExtensions($user, $user_ext);
    $can_listen_supervised = $supervisedExts === null
        || in_array((string) ($cdr['agent_extension'] ?? ''), $supervisedExts, true)
        || in_array((string) ($cdr['caller_num'] ?? ''), $supervisedExts, true);
}

if (!$can_listen_global && !$can_listen_supervised && !$is_own_call) {
    http_response_code(403);
    die('Access denied');
}

$isDownload = !empty($_GET['download']);
if (!empty($cdr['recording_path'])) {
    writeAuditLog(
        null,
        'cdr',
        $id,
        'Recording ' . ($isDownload ? 'downloaded' : 'played') . ': cdr #' . $id,
        $isDownload ? 'download' : 'view',
        $user['id'] ?? null
    );
}

session_write_close();

// From the bucket (#69) or the monitor folder; RecordingStorage refuses paths outside it.
if (!RecordingStorage::send($cdr['recording_path'], $isDownload ? 'cagri_kaydi_' . $id : '')) {
    http_response_code(404);
    die('Audio file not found');
}
exit;
