#!/usr/bin/env php
<?php
/**
 * Faxes into the S3 bucket (Admin → File storage, #69). Runs from cron.
 *
 *   fax_to_bucket.php                 upload the files of faxes finished more than an hour ago
 *   fax_to_bucket.php --prune DAYS   remove expired fax records and their unshared files
 *
 * A file is moved only when no fax that uses it is still pending or younger
 * than an hour (a fax sent again reuses the same TIFF and PDF).
 */
if (PHP_SAPI !== 'cli') {   // cron/dialplan tool; never over HTTP
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/FaxStorage.php';
require_once dirname(__DIR__) . '/src/services/NoticeService.php';

const MAX_UPLOADS_PER_RUN = 200;

$args = $_SERVER['argv'] ?? [];
if (($args[1] ?? '') === '--prune') {
    $days = filter_var($args[2] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($days === false) {
        fwrite(STDERR, "fax retention requires a positive number of days\n");
        exit(1);
    }
    $result = FaxStorage::prune(getDB(), $days);
    printf("Fax archive: %d deleted, %d pending\n", $result['deleted'], $result['pending']);
    exit($result['pending'] > 0 ? 1 : 0);
}
if (($args[1] ?? '') === '--delete') {
    $failed = false;
    foreach (array_slice($args, 2) as $key) {
        $path = BucketFiles::isRemote($key) ? $key : BucketFiles::PREFIX . $key;
        if (FaxStorage::remove($path) === 'retry') {
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
}

$lock = @fopen('/run/aipbx-fax-to-bucket.lock', 'c');
if (!$lock) {
    fwrite(STDERR, "fax_to_bucket: cannot open /run/aipbx-fax-to-bucket.lock\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB) || !FaxStorage::enabled()) {
    exit(0);
}

$db = getDB();
$root = rtrim(FAX_STORAGE_PATH, '/');
$age = FaxStorage::MIN_AGE_SECONDS;

// Local files of finished faxes, oldest first.
$candidates = [];
$queries = [
    "SELECT pdf_path AS p, received_at AS ts FROM fax_received WHERE pdf_path LIKE :r1 AND received_at < NOW() - INTERVAL $age SECOND
     UNION SELECT tif_path, received_at FROM fax_received WHERE tif_path LIKE :r2 AND received_at < NOW() - INTERVAL $age SECOND
     ORDER BY ts ASC",
    "SELECT pdf_path AS p, COALESCE(completed_at, created_at) AS ts FROM fax_sent WHERE pdf_path LIKE :r1 AND status <> 'PENDING' AND COALESCE(completed_at, created_at) < NOW() - INTERVAL $age SECOND
     UNION SELECT tif_path, COALESCE(completed_at, created_at) FROM fax_sent WHERE tif_path LIKE :r2 AND status <> 'PENDING' AND COALESCE(completed_at, created_at) < NOW() - INTERVAL $age SECOND
     ORDER BY ts ASC",
];
foreach ($queries as $sql) {
    $stmt = $db->prepare($sql);
    $stmt->execute(['r1' => $root . '/%', 'r2' => $root . '/%']);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN, 0) as $p) {
        $candidates[$p] = true;
    }
}

// Still in use: a pending fax or one that finished less than an hour ago uses it.
$busy = $db->prepare("SELECT COUNT(*) FROM fax_sent WHERE (pdf_path = :p1 OR tif_path = :p2)
    AND (status = 'PENDING' OR COALESCE(completed_at, created_at) >= NOW() - INTERVAL $age SECOND)");
$setReceived = [$db->prepare('UPDATE fax_received SET pdf_path = ? WHERE pdf_path = ?'), $db->prepare('UPDATE fax_received SET tif_path = ? WHERE tif_path = ?')];
$setSent = [$db->prepare('UPDATE fax_sent SET pdf_path = ? WHERE pdf_path = ?'), $db->prepare('UPDATE fax_sent SET tif_path = ? WHERE tif_path = ?')];

$referenced = $db->prepare('SELECT 1 FROM fax_received WHERE pdf_path = ? OR tif_path = ?
    UNION ALL SELECT 1 FROM fax_sent WHERE pdf_path = ? OR tif_path = ? LIMIT 1');
$updates = array_merge($setReceived, $setSent);
$target = FaxStorage::target();
$prefix = BucketFiles::prefixFor($target);
$uploaded = 0;
$failed = 0;
foreach (array_slice(array_keys($candidates), 0, MAX_UPLOADS_PER_RUN) as $path) {
    $result = FaxStorage::withMutationLock($db, static function () use ($path, $busy, $referenced, $updates, $db, $target, $prefix): string {
        $busy->execute(['p1' => $path, 'p2' => $path]);
        if ((int) $busy->fetchColumn() > 0) {
            return 'skip';
        }
        // A deletion may have removed the references since candidate selection.
        $referenced->execute([$path, $path, $path, $path]);
        if ($referenced->fetchColumn() === false || is_link($path) || !is_file($path) || !is_readable($path)) {
            return 'skip';
        }
        $key = FaxStorage::keyFor($path);
        if ($key === '') {
            return 'skip';
        }
        if (!BucketFiles::upload($path, $key, FaxStorage::contentType($path), $target)) {
            return 'failed';
        }
        $remoteRef = $prefix . $key;
        $db->beginTransaction();
        try {
            foreach ($updates as $stmt) {
                $stmt->execute([$remoteRef, $path]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        unlink($path);
        return 'uploaded';
    }, 0);
    if ($result === 'failed') {
        $failed++;
        $err = BucketFiles::lastError();
        $msg = $err !== '' ? $err : 'Upload to ' . $target . ' failed';
        fwrite(STDERR, "fax_to_bucket: {$msg}: {$path}\n");
        try {
            NoticeService::raise(
                'archive_faxes_upload',
                'warn',
                'Fax archive upload failed',
                $msg,
                '/file-storage',
                'storage'
            );
        } catch (Throwable $ignored) {
        }
        break; // destination unreachable or verification failed: leave local file and retry next run
    }
    if ($result === 'uploaded') {
        $uploaded++;
    }
}
if ($uploaded > 0 && $failed === 0) {
    try {
        NoticeService::resolve('archive_faxes_upload');
    } catch (Throwable $ignored) {
    }
}
if ($uploaded > 0 || $failed > 0) {
    echo "fax_to_bucket: uploaded {$uploaded}, failed {$failed}\n";
}
