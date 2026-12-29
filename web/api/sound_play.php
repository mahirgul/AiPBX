<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
requireLogin();
if (!userHasRole('admin')
    && !hasModulePermission('sounds', 'view')
    && !hasModulePermission('announcements', 'view')
    && !hasModulePermission('ivrs', 'view')
    && !hasModulePermission('queues', 'view')) {
    http_response_code(403);
    die('Forbidden');
}
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Music on Hold track playback / download (?moh=<class>&file=<filename>[&download=1])
$mohClass = trim((string) ($_GET['moh'] ?? ''));
if ($mohClass !== '') {
    require_once __DIR__ . '/../src/services/SoundService.php';
    $mohFile = trim((string) ($_GET['file'] ?? ''));
    $resolved = SoundService::resolveMohTrackFile($mohClass, $mohFile);
    if ($resolved === null) {
        http_response_code(404);
        die('Sound file not found');
    }
    $ext = strtolower(pathinfo($resolved, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'wav' => 'audio/wav',
        'mp3' => 'audio/mpeg',
        default => 'application/octet-stream',
    };
    $safeDownloadName = basename($resolved);
    if (isset($_GET['download']) && $_GET['download'] == 1) {
        header('Content-Disposition: attachment; filename="' . $safeDownloadName . '"');
    }
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($resolved));
    readfile($resolved);
    exit;
}

$file = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['file'] ?? '');
if (empty($file)) {
    http_response_code(400);
    die('Invalid file');
}

$customBase = realpath(SOUNDS_CUSTOM_DIR);
$fallbackBase = realpath(dirname(__DIR__, 2) . '/sounds/custom');

$path = SOUNDS_CUSTOM_DIR . "/$file.wav";
$resolved = null;
if (is_file($path) && !is_link($path) && $customBase !== false) {
    $real = realpath($path);
    if ($real !== false && str_starts_with($real, $customBase . '/')) {
        $resolved = $real;
    }
}
if ($resolved === null && $fallbackBase !== false) {
    $fallback = $fallbackBase . "/$file.wav";
    if (is_file($fallback) && !is_link($fallback)) {
        $real = realpath($fallback);
        if ($real !== false && str_starts_with($real, $fallbackBase . '/')) {
            $resolved = $real;
        }
    }
}
if ($resolved === null) {
    http_response_code(404);
    die('Sound file not found');
}

if (isset($_GET['download']) && $_GET['download'] == 1) {
    header('Content-Disposition: attachment; filename="' . $file . '.wav"');
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: audio/wav');
header('Content-Length: ' . filesize($resolved));
readfile($resolved);
exit;
