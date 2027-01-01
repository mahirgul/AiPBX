<?php
/**
 * Music on Hold (MOH) track listing and file deletion JSON API.
 *   GET  /api/moh_tracks.php?class=<name>        -> list audio files in the MOH class
 *   POST /api/moh_tracks.php (action=delete)     -> delete a single file from the MOH class (CSRF required)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/services/SoundService.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

requireApiLogin();
if (!userHasRole('admin') && !hasModulePermission('sounds', 'view')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $className = trim((string) ($_GET['class'] ?? ''));
    if ($className === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t('srv_sound.err_moh_name')]);
        exit;
    }
    try {
        $tracks = SoundService::listMohTracks($className);
    } catch (\InvalidArgumentException $e) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
    echo json_encode([
        'success' => true,
        'class' => $className,
        'count' => count($tracks),
        'tracks' => $tracks,
    ]);
    exit;
}

if ($method === 'POST') {
    if (!userHasRole('admin') && !hasModulePermission('sounds', 'delete')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }
    $action = trim((string) ($_POST['action'] ?? ''));
    if ($action !== 'delete') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
        exit;
    }
    $className = trim((string) ($_POST['moh_class'] ?? ''));
    $fileName = trim((string) ($_POST['file'] ?? ''));
    $csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $res = SoundService::deleteMohTrack($className, $fileName, $csrf);
    if (empty($res['success'])) {
        http_response_code(400);
        echo json_encode($res);
        exit;
    }
    try {
        $tracks = SoundService::listMohTracks($className);
    } catch (\Throwable $e) {
        $tracks = [];
    }
    echo json_encode([
        'success' => true,
        'message' => $res['message'] ?? '',
        'class' => $className,
        'count' => count($tracks),
        'tracks' => $tracks,
    ]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
exit;
