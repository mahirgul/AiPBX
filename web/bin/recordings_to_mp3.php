#!/usr/bin/env php
<?php
/**
 * Converts finished call recordings (WAV, ~1 MB/min) to mono 16 kbps MP3
 * (~0.12 MB/min) and points the CDR at the new file. Runs from cron.
 *
 * A recording is "finished" when it has not been written to for a few minutes;
 * MixMonitor keeps touching the file while the call lasts. Header-only WAVs
 * (calls that were never bridged) are removed together with their CDR link.
 */
if (PHP_SAPI !== 'cli') {   // cron/dialplan tool; never over HTTP
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/core/SpoolFile.php';
require_once dirname(__DIR__) . '/src/services/privacy/PrivacyRecordingRemoval.php';
require_once dirname(__DIR__) . '/src/services/WebhookService.php';
if (is_file(dirname(__DIR__) . '/src/core/PluginManager.php')) {
    require_once dirname(__DIR__) . '/src/core/PluginManager.php';
}

/** recording.ready for the call records that now point at their recording's final place. */
function emitRecordingReady(PDO $db, string $finalPath): void
{
    $st = $db->prepare('SELECT id, uniqueid, linkedid FROM asteriskcdr WHERE userfield = ?');
    $st->execute([$finalPath]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        WebhookService::emit('recording.ready', [
            'recording_id' => (int) $r['id'],
            'uniqueid' => (string) $r['uniqueid'],
            'linkedid' => (string) $r['linkedid'],
            'recording_url' => '/api/v1/recordings/' . (int) $r['id'],
            'format' => strtolower(pathinfo(RecordingStorage::isRemote($finalPath) ? RecordingStorage::key($finalPath) : $finalPath, PATHINFO_EXTENSION)),
        ]);
    }
}

const MIN_AGE_SECONDS = 180;
const EMPTY_WAV_BYTES = 1024;
// Recordings uploaded to the bucket per run (every 5 minutes).
const MAX_UPLOADS_PER_RUN = 200;

$lock = @fopen('/run/aipbx-recordings-to-mp3.lock', 'c');
if (!$lock) {
    fwrite(STDERR, "recordings_to_mp3: cannot open /run/aipbx-recordings-to-mp3.lock\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$db = getDB();
if (!PrivacyRecordingRemoval::acquire($db)) {
    exit(0);
}
try {
    PrivacyRecordingRemoval::processDue($db);
    foreach ($db->query('SELECT cdr_id FROM cdr_recording_deletions WHERE next_attempt_at <= NOW()
        ORDER BY next_attempt_at, cdr_id LIMIT 50')->fetchAll(PDO::FETCH_COLUMN) as $cdrId) {
        try {
            CdrRecordingDeletion::process($db, (int) $cdrId);
        } catch (Throwable $e) {
            $db->prepare('UPDATE cdr_recording_deletions SET attempts = attempts + 1, last_error = ?,
                next_attempt_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE cdr_id = ?')
                ->execute([mb_substr($e->getMessage(), 0, 255), $cdrId]);
            error_log('CDR deletion ' . $cdrId . ': ' . $e->getMessage());
        }
    }

    if (!is_executable('/usr/bin/lame')) {
        fwrite(STDERR, "recordings_to_mp3: /usr/bin/lame is not installed\n");
        exit(1);
    }
    proc_nice(19);

    $root = rtrim(MONITOR_STORAGE_PATH, '/');
    if (!is_dir($root) || is_link($root)) {
        exit(0);
    }

    $queued = array_fill_keys($db->query('SELECT recording_path FROM privacy_recording_removals')->fetchAll(PDO::FETCH_COLUMN), true);
    foreach ($db->query('SELECT a.userfield FROM cdr_recording_deletions d JOIN asteriskcdr a ON a.id = d.cdr_id WHERE a.userfield <> ""')->fetchAll(PDO::FETCH_COLUMN) as $pendingDel) {
        $queued[(string) $pendingDel] = true;
    }
    $updateCdr = $db->prepare('UPDATE asteriskcdr SET userfield = ? WHERE BINARY userfield = ?');
    $cutoff = time() - MIN_AGE_SECONDS;
    $converted = 0;
    $failed = 0;

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink() || strtolower($f->getExtension()) !== 'wav' || $f->getMTime() > $cutoff) {
            continue;
        }
        $wav = $f->getPathname();
        if (isset($queued[$wav])) continue;
        $base = substr($wav, 0, -4);
        $mp3 = $base . '.mp3';
        if (is_link($mp3)) {
            $failed++;
            fwrite(STDERR, "recordings_to_mp3: refusing symlink target: {$mp3}\n");
            continue;
        }

        if ($f->getSize() <= EMPTY_WAV_BYTES) {
            $updateCdr->execute(['', $wav]);
            @unlink($wav);
            continue;
        }

        // Create output temp file exclusively inside a private root-owned workdir (never follow attacker symlinks in monitor dir).
        $workDir = '/run/aipbx-mp3-work';
        if (!is_dir($workDir) && !@mkdir($workDir, 0700, true)) {
            $workDir = sys_get_temp_dir();
        }
        $tmpWork = $workDir . '/mp3-' . bin2hex(random_bytes(8)) . '.mp3';
        $out = [];
        $rc = 0;
        if (!str_starts_with($wav, '/') || !str_starts_with($tmpWork, '/')) {
            $failed++;
            continue;
        }
        $cmd = sprintf('/usr/bin/lame --quiet -m m -b 16 --resample 8 %s %s 2>&1', escapeshellarg($wav), escapeshellarg($tmpWork));
        exec($cmd, $out, $rc);
        if ($rc !== 0 || is_link($tmpWork) || !is_file($tmpWork) || filesize($tmpWork) === 0) {
            @unlink($tmpWork);
            $failed++;
            fwrite(STDERR, "recordings_to_mp3: conversion failed: {$wav}\n");
            continue;
        }

        // The staging file sits next to the recording (rename must stay on one file system) in a
        // directory asterisk owns: its metadata is set through the open descriptor and the final
        // name is checked to be the same file (SpoolFile), never by name, which could be swapped
        // for a symlink while this runs as root.
        $staging = dirname($mp3) . '/.' . basename($mp3) . '.' . bin2hex(random_bytes(8)) . '.part';
        $sfh = @fopen($staging, 'xb');
        $wfh = @fopen($tmpWork, 'rb');
        $copied = ($sfh !== false && $wfh !== false && stream_copy_to_stream($wfh, $sfh) !== false && fflush($sfh));
        if (is_resource($wfh)) {
            fclose($wfh);
        }
        @unlink($tmpWork);
        $st = is_resource($sfh) ? @fstat($sfh) : false;
        if (!$copied || $st === false || $st['size'] === 0) {
            if (is_resource($sfh)) {
                fclose($sfh);
            }
            if (!is_link($staging)) {
                @unlink($staging);
            }
            $failed++;
            fwrite(STDERR, "recordings_to_mp3: staging write failed: {$wav}\n");
            continue;
        }

        $done = SpoolFile::finalize($sfh, $staging, $mp3, (int) $f->getOwner(), (int) $f->getGroup(), (int) $f->getPerms(), (int) $f->getMTime());
        fclose($sfh);
        if (!$done) {
            @unlink($staging);   // unlink never follows a link
            $failed++;
            fwrite(STDERR, "recordings_to_mp3: finalize/rename refused (preserving WAV): {$wav}\n");
            continue;
        }
        if (!$updateCdr->execute([$mp3, $wav])) {
            $failed++;
            fwrite(STDERR, "recordings_to_mp3: DB update failed (preserving WAV): {$wav}\n");
            continue;
        }
        @unlink($wav);
        $converted++;
        if (!RecordingStorage::enabled()) {
            emitRecordingReady($db, $mp3); // with the bucket on, ready once it is uploaded below
        }
    }

    // Recordings in the remote archive (S3 bucket or Managed SFTP, Admin → File storage):
    // finished MP3s are uploaded, verified, and removed locally; CDR points to "s3:..." or "sftp:...".
    $uploaded = 0;
    if (RecordingStorage::enabled()) {
        require_once dirname(__DIR__) . '/src/services/NoticeService.php';
        $target = RecordingStorage::target();
        $prefix = BucketFiles::prefixFor($target);
        // Fetch a wider candidate window ordered newest-first so stale missing-file rows cannot starve new recordings.
        $rows = $db->prepare("SELECT DISTINCT userfield FROM asteriskcdr WHERE userfield LIKE ? AND userfield LIKE '%.mp3'
            AND NOT EXISTS (SELECT 1 FROM privacy_recording_removals WHERE path_hash = SHA2(asteriskcdr.userfield, 256))
            ORDER BY id DESC LIMIT " . (MAX_UPLOADS_PER_RUN * 5));
        $rows->execute([$root . '/%']);
        $realRoot = realpath($root);
        foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $mp3) {
            if ($uploaded >= MAX_UPLOADS_PER_RUN) {
                break;
            }
            if (isset($queued[$mp3]) || is_link($mp3) || !is_file($mp3) || filemtime($mp3) > $cutoff) {
                continue;
            }
            $realMp3 = realpath($mp3);
            if ($realRoot === false || $realMp3 === false || !str_starts_with($realMp3, $realRoot . '/')) {
                continue;
            }
            $key = RecordingStorage::keyFor($mp3);
            if ($key === '') {
                continue;
            }
            if (!RecordingStorage::upload($mp3, $key, 'audio/mpeg', $target)) {
                $failed++;
                $err = BucketFiles::lastError();
                $msg = $err !== '' ? $err : 'Upload to ' . $target . ' failed';
                fwrite(STDERR, "recordings_to_mp3: {$msg}: {$mp3}\n");
                try {
                    NoticeService::raise(
                        'archive_recordings_upload',
                        'warn',
                        'Recording archive upload failed',
                        $msg,
                        '/file-storage',
                        'storage'
                    );
                } catch (Throwable $ignored) {
                }
                break; // destination unreachable or verification failed: leave local file and retry next run
            }
            $remoteRef = $prefix . $key;
            if ($updateCdr->execute([$remoteRef, $mp3])) {
                @unlink($mp3);
                $uploaded++;
                emitRecordingReady($db, $remoteRef);
            } else {
                $failed++;
                fwrite(STDERR, "recordings_to_mp3: DB update failed after upload: {$mp3}\n");
            }
        }
        if ($uploaded > 0 && $failed === 0) {
            try {
                NoticeService::resolve('archive_recordings_upload');
            } catch (Throwable $ignored) {
            }
        }
    }

    if ($converted > 0 || $failed > 0 || $uploaded > 0) {
        echo "recordings_to_mp3: converted {$converted}, uploaded {$uploaded}, failed {$failed}\n";
    }
} finally {
    PrivacyRecordingRemoval::release($db);
}
