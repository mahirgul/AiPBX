<?php
/**
 * Voicemail Service
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/pending_sync.php';
require_once dirname(__DIR__) . '/audit_log.php';

/**
 * Voicemail of a user: settings, the message list read from Asterisk's spool
 * (/var/spool/asterisk/voicemail/default/<ext>/<folder>), playing, marking heard and
 * deleting; heard messages moved to S3 storage are listed from voicemail_archive.
 */
class VoicemailService {
    public static function getUserVoicemailSettings($userId) {
        $db = getDB();
        $stmt = $db->prepare("SELECT id, extension, full_name, email, voicemail_enabled, voicemail_pin, voicemail_email, voicemail_attach_audio, vm_on_noanswer, vm_on_busy, vm_on_unavail, vm_always FROM sys_users WHERE id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public static function saveUserVoicemailSettings($userId, $data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($userId, $data) {
            $db = getDB();
            $pin = preg_replace('/[^0-9]/', '', trim($data['voicemail_pin'] ?? ''));
            $email = trim($data['voicemail_email'] ?? '');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \Exception(t('my_phone.vm_email_invalid'));
            }
            $attach = isset($data['voicemail_attach_audio']) ? intval($data['voicemail_attach_audio']) : 1;
            $vm_on_noanswer = isset($data['vm_on_noanswer']) ? intval($data['vm_on_noanswer']) : 0;
            $vm_on_busy = isset($data['vm_on_busy']) ? intval($data['vm_on_busy']) : 0;
            $vm_on_unavail = isset($data['vm_on_unavail']) ? intval($data['vm_on_unavail']) : 0;
            $vm_always = isset($data['vm_always']) ? intval($data['vm_always']) : 0;
            $voicemail_enabled = isset($data['voicemail_enabled']) ? intval($data['voicemail_enabled']) : 1;
            // A mailbox in use needs a PIN that passes the rules (PBX settings → Voicemail).
            if ($voicemail_enabled) {
                require_once __DIR__ . '/VoicemailPolicy.php';
                $ext = (string) $db->query('SELECT extension FROM sys_users WHERE id = ' . (int) $userId)->fetchColumn();
                if (($pinError = VoicemailPolicy::pinError($pin, $ext)) !== null) {
                    throw new \Exception($pinError);
                }
            }

            $stmt = $db->prepare("UPDATE sys_users SET voicemail_enabled = ?, voicemail_pin = ?, voicemail_email = ?, voicemail_attach_audio = ?, vm_on_noanswer = ?, vm_on_busy = ?, vm_on_unavail = ?, vm_always = ? WHERE id = ?");
            $stmt->execute([$voicemail_enabled, $pin, $email, $attach, $vm_on_noanswer, $vm_on_busy, $vm_on_unavail, $vm_always, $userId]);

            // Voicemail, general dialplan, and extension MWI (mailboxes=<ext>@default) need an Apply
            $uid = $_SESSION['user_id'] ?? null;
            markPendingSync('voicemail', 'voicemail', 'mailbox', "Voicemail settings (#{$userId})", 'update', $uid);
            markPendingSync('general_dialplan', 'general_dialplan', 'dialplan', "Extension dialplan (voicemail)", 'update', $uid);
            markPendingSync('extensions', 'voicemail', (string) $userId, "Extension MWI (#{$userId})", 'update', $uid);

            return t('srv_vm.saved');
        });
    }

    public static function getVoicemailMessages($ext) {
        $ext = preg_replace('/[^0-9]/', '', (string)$ext);
        if ($ext === '') return [];

        $spoolDir = "/var/spool/asterisk/voicemail/default/{$ext}";
        $folders = ['INBOX' => t('srv_vm.folder_new'), 'Old' => t('srv_vm.folder_old')];
        $messages = [];

        foreach ($folders as $folderKey => $folderName) {
            $dir = "{$spoolDir}/{$folderKey}";
            if (!is_dir($dir)) continue;

            $txtFiles = glob("{$dir}/msg*.txt");
            foreach ($txtFiles ?: [] as $txt) {
                $base = substr($txt, 0, -4);
                $msgNum = basename($base);
                $wavExists = is_file("{$base}.wav") || is_file("{$base}.WAV");

                $info = [
                    'id' => "{$folderKey}:{$msgNum}",
                    'folder' => $folderKey,
                    'folder_name' => $folderName,
                    'number' => $msgNum,
                    'callerid' => '',
                    'origdate' => '',
                    'duration' => 0,
                    'duration_formatted' => '00:00',
                    'has_audio' => $wavExists,
                    'origtime' => 0,
                ];

                $lines = @file($txt, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines ?: [] as $line) {
                    if (str_contains($line, '=')) {
                        [$k, $v] = explode('=', $line, 2);
                        $k = trim($k);
                        $v = trim($v);
                        if ($k === 'callerid') $info['callerid'] = $v;
                        if ($k === 'origdate') $info['origdate'] = $v;
                        if ($k === 'origtime') $info['origtime'] = (int) $v;
                        if ($k === 'duration') {
                            $sec = intval($v);
                            $info['duration'] = $sec;
                            $info['duration_formatted'] = sprintf('%02d:%02d', floor($sec / 60), $sec % 60);
                        }
                    }
                }
                require_once __DIR__ . '/VoicemailAiService.php';
                $info['message_key'] = VoicemailAiService::messageKey($txt, $info['origtime']);
                $messages[] = $info;
            }
        }

        // Heard messages archived to the S3 bucket (#69): listed, played and deleted like the others.
        foreach (self::archived($ext) as $row) {
            $sec = (int) $row['duration'];
            $messages[] = [
                'id' => 'Archive:' . $row['id'],
                'folder' => 'Archive',
                'folder_name' => t('srv_vm.folder_archive'),
                'number' => (string) $row['id'],
                'callerid' => (string) $row['callerid'],
                'origdate' => $row['origtime'] ? date('D M j h:i:s A T Y', (int) $row['origtime']) : '',
                'duration' => $sec,
                'duration_formatted' => sprintf('%02d:%02d', floor($sec / 60), $sec % 60),
                'has_audio' => true,
                'origtime' => (int) $row['origtime'],
                'message_key' => $row['message_key'] ?? ('legacy:' . $row['origtime']),
            ];
        }

        // Voicemail as text (VoicemailAiService), when it was made.
        try {
            $st = getDB()->prepare('SELECT COALESCE(message_key, CONCAT(\'legacy:\', origtime)) AS message_key, transcript, summary FROM voicemail_ai WHERE mailbox = ?');
            $st->execute([(string) $ext]);
            $texts = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $texts[$r['message_key']] = $r;
            }
            foreach ($messages as &$m) {
                $t = $texts[$m['message_key']] ?? null;
                unset($m['message_key']);
                $m['transcript'] = (string) ($t['transcript'] ?? '');
                $m['summary'] = (string) ($t['summary'] ?? '');
            }
            unset($m);
        } catch (\Throwable $e) {
            // table missing before the migration ran: no texts
        }

        // Newest first (origtime: seconds since 1970; origdate is text in the server's locale).
        usort($messages, fn($a, $b) => [$b['origtime'], $b['origdate']] <=> [$a['origtime'], $a['origdate']]);
        return $messages;
    }

    public static function deleteMessage($ext, $msgId, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, fn() => self::deleteFiles((string) $ext, (string) $msgId));
    }

    /** Deletes the files of one message (portal and mobile app); throws on failure. */
    public static function deleteFiles(string $ext, string $msgId, ?string $spool = null): string {
        $ext = preg_replace('/[^0-9]/', '', $ext);
        if (preg_match('/^Archive:(\d+)$/D', $msgId, $a)) {
            $key = self::archivedKey($ext, $msgId);
            if ($key === null) {
                throw new \Exception(t('srv_vm.err_not_found'));
            }
            $messageKey = '';
            try {
                $st = getDB()->prepare('SELECT origtime, message_key FROM voicemail_archive WHERE id = ? AND mailbox = ?');
                $st->execute([(int) $a[1], $ext]);
                $record = $st->fetch(PDO::FETCH_ASSOC);
                $messageKey = $record['message_key'] ?? ('legacy:' . ($record['origtime'] ?? 0));
            } catch (\Throwable $e) {
            }
            require_once __DIR__ . '/BucketFiles.php';
            if (!BucketFiles::delete($key)) {
                throw new \Exception(t('srv_vm.err_delete'));
            }
            getDB()->prepare('DELETE FROM voicemail_archive WHERE id = ? AND mailbox = ?')->execute([(int) $a[1], $ext]);
            self::deleteAiTranscript($ext, $messageKey);
            return t('srv_vm.deleted');
        }
        if ($ext === '' || !preg_match('/^(INBOX|Old):(msg[0-9]{4})$/D', $msgId, $m)) {
            throw new \Exception(t('srv_vm.err_id'));
        }
        $baseDir = $spool ?? '/var/spool/asterisk/voicemail/default';
        $files = glob("{$baseDir}/{$ext}/{$m[1]}/{$m[2]}.*") ?: [];
        if (empty($files)) {
            throw new \Exception(t('srv_vm.err_not_found'));
        }
        $origtime = 0;
        $txtFile = "{$baseDir}/{$ext}/{$m[1]}/{$m[2]}.txt";
        if (is_file($txtFile)) {
            foreach (@file($txtFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (str_starts_with($line, 'origtime=')) {
                    $origtime = (int) trim(substr($line, strlen('origtime=')));
                    break;
                }
            }
        }
        require_once __DIR__ . '/VoicemailAiService.php';
        $messageKey = VoicemailAiService::messageKey($txtFile, $origtime);
        foreach ($files as $f) {
            // The error used to be swallowed and "deleted" was reported even when it could not be deleted.
            if (!@unlink($f)) {
                throw new \Exception(t('srv_vm.err_delete'));
            }
        }
        self::deleteAiTranscript($ext, $messageKey);
        self::syncInboxCount($ext);
        return t('srv_vm.deleted');
    }

    private static function deleteAiTranscript(string $ext, string $messageKey): void
    {
        if ($ext === '' || $messageKey === '') {
            return;
        }
        try {
            getDB()->prepare('DELETE FROM voicemail_ai WHERE mailbox = ? AND message_key = ?')->execute([$ext, $messageKey]);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Path of the audio of a message ("INBOX:msg0003"), or null. Only the
     * mailbox's own INBOX/Old folders and msgNNNN names are accepted.
     */
    public static function audioPath(string $ext, string $msgId, ?string $spool = null): ?string
    {
        $ext = preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '' || !preg_match('/^(INBOX|Old):(msg[0-9]{4})$/D', $msgId, $m)) {
            return null;
        }
        $base = ($spool ?? '/var/spool/asterisk/voicemail/default') . "/{$ext}/{$m[1]}/{$m[2]}";
        foreach (['wav', 'WAV'] as $suffix) {
            if (is_file("{$base}.{$suffix}")) {
                return "{$base}.{$suffix}";
            }
        }
        return null;
    }

    /**
     * Stream audio after the caller has authorized access to the mailbox.
     *
     * @param array<string, string> $headers
     */
    public static function streamAudio(string $ext, string $msgId, array $headers = []): bool
    {
        $headers = ['Content-Type' => 'audio/wav'] + $headers;
        if (str_starts_with($msgId, 'Archive:')) {
            $key = self::archivedKey($ext, $msgId);
            require_once __DIR__ . '/BucketFiles.php';
            return $key !== null && BucketFiles::passthru($key, $headers);
        }
        $path = self::audioPath($ext, $msgId);
        if ($path === null || ($size = filesize($path)) === false) {
            return false;
        }
        header('Content-Length: ' . $size);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        return readfile($path) !== false;
    }

    /**
     * Marks a new message as heard: moves its files from INBOX to Old under
     * the next free number, as Asterisk does after listening (the phones'
     * voicemail lamp follows through pollmailboxes). Returns the new id.
     */
    public static function markHeard(string $ext, string $msgId, ?string $spool = null): string
    {
        $ext = preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '' || !preg_match('/^INBOX:(msg[0-9]{4})$/D', $msgId, $m)) {
            if (preg_match('/^(Old:msg[0-9]{4}|Archive:\d+)$/D', $msgId)) {
                return $msgId; // already heard
            }
            throw new \Exception(t('srv_vm.err_id'));
        }
        $box = ($spool ?? '/var/spool/asterisk/voicemail/default') . '/' . $ext;
        $lockFile = $box . '/.mark_heard.lock';
        $lockFh = (!is_link($lockFile) && is_dir($box)) ? @fopen($lockFile, 'c+') : false;
        if ($lockFh !== false) {
            @flock($lockFh, LOCK_EX);
        }
        try {
            $files = glob("{$box}/INBOX/{$m[1]}.*") ?: [];
            if ($files === []) {
                throw new \Exception(t('srv_vm.err_not_found'));
            }
            if (!is_dir("{$box}/Old")) {
                if (!@mkdir("{$box}/Old", 0775)) {
                    throw new \Exception(t('srv_vm.err_delete'));
                }
                // Asterisk moves messages it plays into Old too: the folder must stay
                // writable for the asterisk group (www-data is a member), as it would
                // be had Asterisk created it.
                @chgrp("{$box}/Old", 'asterisk');
                @chmod("{$box}/Old", 0775);
            }
            $next = 0;
            foreach (glob("{$box}/Old/msg[0-9][0-9][0-9][0-9].*") ?: [] as $f) {
                $next = max($next, (int) substr(basename($f), 3, 4) + 1);
            }
            $target = sprintf('msg%04d', $next);
            foreach ($files as $f) {
                $suffix = substr(basename($f), strlen($m[1]));
                if (!@rename($f, "{$box}/Old/{$target}{$suffix}")) {
                    throw new \Exception(t('srv_vm.err_delete'));
                }
            }
        } finally {
            if (is_resource($lockFh)) {
                @flock($lockFh, LOCK_UN);
                @fclose($lockFh);
            }
        }
        self::syncInboxCount($ext, $spool);
        return "Old:{$target}";
    }

    /**
     * Deletes the spool messages (INBOX, Old, Urgent of every mailbox) that $match
     * accepts, fn(string $mailbox, int $origtime, string $callerid): bool, and
     * returns how many. Retention and erasure saw only the archive tables, so
     * the messages themselves stayed in the spool for ever.
     */
    public static function purgeSpool(callable $match, ?string $spool = null): int
    {
        $base = $spool ?? '/var/spool/asterisk/voicemail/default';
        $count = 0;
        $boxes = [];
        foreach (glob("{$base}/*/{INBOX,Old,Urgent}/msg[0-9][0-9][0-9][0-9].txt", GLOB_BRACE) ?: [] as $txt) {
            $mailbox = basename(dirname($txt, 2));
            $meta = [];
            foreach (@file($txt, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
                $meta[$k] = $v;
            }
            if (!ctype_digit($mailbox) || !$match($mailbox, (int) ($meta['origtime'] ?? 0), (string) ($meta['callerid'] ?? ''))) {
                continue;
            }
            foreach (glob(substr($txt, 0, -4) . '.*') ?: [] as $f) {
                @unlink($f);
            }
            $count++;
            $boxes[$mailbox] = true;
        }
        foreach (array_keys($boxes) as $mailbox) {
            self::syncInboxCount((string) $mailbox, $spool);
        }
        return $count;
    }

    /** Updates sys_settings vm_notify_new_<mailbox> with current INBOX message count. */
    public static function syncInboxCount(string $ext, ?string $spool = null): void
    {
        $ext = preg_replace('/[^0-9]/', '', $ext);
        if ($ext === '') {
            return;
        }
        $box = ($spool ?? '/var/spool/asterisk/voicemail/default') . '/' . $ext;
        $inboxCount = count(glob("{$box}/INBOX/msg*.txt") ?: []);
        try {
            getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute(['vm_notify_new_' . $ext, (string) $inboxCount]);
            resetSystemSettingsCache();
        } catch (\Throwable $e) {
        }
    }

    /** Messages of a mailbox archived to the bucket, newest first. */
    public static function archived(string $ext): array
    {
        try {
            $stmt = getDB()->prepare('SELECT id, callerid, origtime, duration, message_key FROM voicemail_archive WHERE mailbox = ? ORDER BY origtime DESC');
            $stmt->execute([$ext]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return []; // before the migration ran
        }
    }

    /** Bucket or SFTP object reference of an archived message of this mailbox ("Archive:<id>"), or null. */
    public static function archivedKey(string $ext, string $msgId): ?string
    {
        if (!preg_match('/^Archive:(\d+)$/D', $msgId, $m)) {
            return null;
        }
        require_once __DIR__ . '/BucketFiles.php';
        $stmt = getDB()->prepare('SELECT object_key FROM voicemail_archive WHERE id = ? AND mailbox = ?');
        $stmt->execute([(int) $m[1], preg_replace('/[^0-9]/', '', $ext)]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $key = BucketFiles::key($raw);
        return str_starts_with($key, 'voicemail/') && !str_contains($key, '..') && !str_contains($key, "\0")
            ? $raw
            : null;
    }
}
