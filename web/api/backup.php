<?php
/**
 * Backup API (admin only).
 *   GET  ?action=status              list, whether a backup is running, last restore, log
 *   POST action=download&name=N&csrf_token=T   the backup as .tar.gz
 *   POST action=create|delete|keep|policy|upload_start|upload_chunk|upload_finish|restore
 *   POST action=storage-configure|storage-test|remote-list|remote-pull|snapshot-list|snapshot-pull
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/BackupService.php';

if (!userHasRole('admin')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'download') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo 'POST required';
        exit;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        http_response_code(403);
        echo 'Invalid CSRF token';
        exit;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    BackupService::download((string) ($_POST['name'] ?? ''));
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if ($action === 'status') {
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    echo json_encode([
        'success' => true,
        'backups' => array_map(static function (array $b): array {
            $b['size'] = BackupService::humanSize($b['bytes']);
            $b['date'] = formatDateTime($b['time']);
            return $b;
        }, BackupService::all()),
        'creating' => BackupService::creating(),
        'backup_summary' => BackupService::backupSummary(),
        'pull' => BackupService::pullStatus(),
        'status' => BackupService::status(),
        'log' => BackupService::logTail(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}
if (!verifyCSRFToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$recoveryKey = $_POST['recovery_key'] ?? '';
$result = match ($action) {
    'create' => BackupService::create(),
    'delete' => BackupService::delete((string) ($_POST['name'] ?? '')),
    'policy' => BackupService::savePolicy($_POST),
    'keep' => BackupService::setKeepDays((int) ($_POST['days'] ?? 0)),
    'upload_start' => BackupService::uploadStart(),
    'upload_chunk' => BackupService::uploadChunk((string) ($_POST['token'] ?? ''), (int) ($_POST['offset'] ?? -1), $_FILES['chunk'] ?? []),
    'upload_finish' => (is_string($recoveryKey)
        ? BackupService::uploadFinish((string) ($_POST['token'] ?? ''), trim($recoveryKey))
        : ['success' => false, 'error' => t('backup.storage_invalid')]),
    'storage-configure', 'storage-test', 'storage-keygen', 'remote-list', 'remote-pull', 'snapshot-list', 'snapshot-pull' => BackupService::storageAction($action, $_POST),
    'restore' => BackupService::restore($_POST, (int) ($_SESSION['user_id'] ?? 0)),
    default => null,
};
if ($result === null) {
    http_response_code(400);
    $result = ['success' => false, 'error' => 'Invalid action'];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE);
