#!/usr/bin/env php
<?php
/**
 * Archives heard voicemail to the S3 bucket (Admin → File storage, #69). Cron.
 *
 * Messages in a mailbox's Old folder (already heard) whose recording is older
 * than voicemail_archive_days are uploaded, listed in voicemail_archive and
 * removed from Asterisk's spool. New messages are never touched (the phones'
 * voicemail lamp and listening from a desk phone stay as they are); archived
 * ones are played and deleted in the portal and the apps only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/BucketFiles.php';
require_once dirname(__DIR__) . '/src/services/NoticeService.php';
require_once dirname(__DIR__) . '/src/services/VoicemailAiService.php';

const MAX_PER_RUN = 200;
// A mailbox Asterisk changed this recently may be in use (someone listening): next run.
const BUSY_SECONDS = 120;

$lock = @fopen('/run/aipbx-voicemail-to-bucket.lock', 'c');
if (!$lock) {
    fwrite(STDERR, "voicemail_to_bucket: cannot open /run/aipbx-voicemail-to-bucket.lock\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$days = (int) getSystemSetting('voicemail_archive_days', '0');
$target = getSystemSetting('voicemail_archive_target', 's3') === 'sftp' ? 'sftp' : 's3';
$backendReady = $target === 'sftp' ? BucketFiles::sftpInUse() : BucketFiles::bucketInUse();
if ($days <= 0 || !$backendReady) {
    exit(0);
}

$db = getDB();
$existsCheck = $db->prepare('SELECT 1 FROM voicemail_archive WHERE mailbox = ? AND object_key = ? LIMIT 1');
$insert = $db->prepare('INSERT INTO voicemail_archive (mailbox, callerid, origtime, duration, object_key, message_key) VALUES (?, ?, ?, ?, ?, ?)');
$cutoff = time() - $days * 86400;
$archived = 0;
$failed = 0;

foreach (glob('/var/spool/asterisk/voicemail/default/*/Old', GLOB_ONLYDIR) ?: [] as $old) {
    $ext = basename(dirname($old));
    if (!preg_match('/^[0-9]{1,20}$/', $ext)) {
        continue;
    }
    $recent = false;
    foreach (glob(dirname($old) . '/{INBOX,Old}/*', GLOB_BRACE) ?: [] as $f) {
        if (time() - (int) @filemtime($f) < BUSY_SECONDS) {
            $recent = true;
            break;
        }
    }
    if ($recent) {
        continue;
    }
    foreach (glob($old . '/msg[0-9][0-9][0-9][0-9].txt') ?: [] as $txt) {
        if ($archived >= MAX_PER_RUN) {
            break 2;
        }
        $info = @parse_ini_string((string) @file_get_contents($txt), false, INI_SCANNER_RAW) ?: [];
        $origtime = (int) ($info['origtime'] ?? 0);
        $base = substr($txt, 0, -4);
        $wav = is_file($base . '.wav') ? $base . '.wav' : (is_file($base . '.WAV') ? $base . '.WAV' : '');
        if ($origtime <= 0 || $origtime > $cutoff || $wav === '') {
            continue;
        }
        $messageKey = VoicemailAiService::messageKey($txt, $origtime);
        $objectId = str_starts_with($messageKey, 'legacy:') ? basename($base) : $messageKey;
        $key = 'voicemail/' . $ext . '/' . $origtime . '-' . $objectId . '.wav';
        if (!BucketFiles::upload($wav, $key, 'audio/wav', $target)) {
            $failed++;
            $err = BucketFiles::lastError();
            $msg = $err !== '' ? $err : 'Upload to ' . $target . ' failed';
            fwrite(STDERR, "voicemail_to_bucket: {$msg}: {$wav}\n");
            try {
                NoticeService::raise(
                    'archive_voicemail_upload',
                    'warn',
                    'Voicemail archive upload failed',
                    $msg,
                    '/file-storage',
                    'storage'
                );
            } catch (Throwable $ignored) {
            }
            break 2; // destination unreachable or verification failed: leave spool intact and retry next run
        }
        $storedKey = $target === 'sftp' ? BucketFiles::SFTP_PREFIX . $key : $key;
        $existsCheck->execute([$ext, $storedKey]);
        if (!$existsCheck->fetchColumn()) {
            $insert->execute([$ext, (string) ($info['callerid'] ?? ''), $origtime, (int) ($info['duration'] ?? 0), $storedKey, $messageKey]);
        }
        $unlinked = true;
        foreach (glob($base . '.*') ?: [] as $f) {
            if (!is_link($f) && !@unlink($f)) {
                $unlinked = false;
                fwrite(STDERR, "voicemail_to_bucket: could not unlink archived spool file: {$f}\n");
            }
        }
        if ($unlinked) {
            $archived++;
        }
    }
}
if ($archived > 0 && $failed === 0) {
    try {
        NoticeService::resolve('archive_voicemail_upload');
    } catch (Throwable $ignored) {
    }
}
if ($archived > 0 || $failed > 0) {
    echo "voicemail_to_bucket: archived {$archived}, failed {$failed}\n";
}
