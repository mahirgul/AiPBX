<?php
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/VoicemailService.php';

$user = getCurrentUser();
$userExt = trim($user['extension'] ?? '');

$action = $_GET['action'] ?? ($_POST['action'] ?? 'list');
// Digits only: the number becomes part of a spool path below (admins may name any).
$targetExt = preg_replace('/[^0-9]/', '', (string) ($_GET['ext'] ?? ($_POST['ext'] ?? $userExt)));

if (!hasModulePermission('my_phone', 'view')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
    exit;
}

// Only the own extension can be listened to/managed, unless admin (full) or read_only_admin (read-only list/play).
$isAdmin = userHasRole('admin');
$isReadOnlyAdmin = userHasRole('read_only_admin');
if ($action === 'delete') {
    if (array_diff(userRoles(), ['read_only_admin']) === [] || !hasModulePermission('my_phone', 'delete')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }
    if (!$isAdmin && ($targetExt === '' || $targetExt !== $userExt)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_vm_access')]);
        exit;
    }
} elseif (!$isAdmin && !$isReadOnlyAdmin && ($targetExt === '' || $targetExt !== $userExt)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_vm_access')]);
    exit;
}

if ($action === 'play') {
    session_write_close();
    $folder = is_string($_GET['folder'] ?? null) ? $_GET['folder'] : 'INBOX';
    $msg = is_string($_GET['msg'] ?? null) ? $_GET['msg'] : '';
    if ($folder !== 'Archive' && ($targetExt === '' || $msg === '')) {
        http_response_code(400);
        die(t('api.err_param'));
    }
    $headers = [];
    if (!empty($_GET['download']) && $_GET['download'] == 1) {
        $filename = ($folder === 'Archive' ? 'voicemail_' : '') . $msg . '.wav';
        // Only a valid message ID can reach the streaming headers.
        $headers['Content-Disposition'] = 'attachment; filename="' . $filename . '"';
    }
    if (!VoicemailService::streamAudio($targetExt, $folder . ':' . $msg, $headers)) {
        http_response_code(404);
        die(t('api.err_audio_not_found'));
    }
    exit;
}

if ($action === 'delete') {
    $csrf = $_POST['csrf_token'] ?? '';
    $msgId = $_POST['msg_id'] ?? '';
    $res = VoicemailService::deleteMessage($targetExt, $msgId, $csrf);
    echo json_encode($res);
    exit;
}

if ($action === 'list') {
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $messages = VoicemailService::getVoicemailMessages($targetExt);
    echo json_encode(['success' => true, 'messages' => $messages]);
    exit;
}

echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
