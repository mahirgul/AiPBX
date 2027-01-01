<?php
require_once __DIR__ . '/../internal_numbers.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
/**
 * Announcements & MOH Sound Service
 */

class SoundService {
    /** Whitelisted audio extensions allowed inside Music on Hold class directories. */
    public const MOH_ALLOWED_EXTENSIONS = ['wav', 'mp3', 'gsm', 'alaw', 'ulaw'];

    /**
     * Sync domains whose generators copy an announcement, and the destination
     * after it, into their own dialplan (buildDestinationLines('announcement')).
     */
    public const POST_DEST_DOMAINS = [
        'inbound_dialplan', 'ivrs', 'time_conditions', 'ring_groups',
        'widgets', 'parking', 'ai_apps', 'general_dialplan', 'internal_numbers',
        'voicemail',
    ];

    /**
     * Where the call goes when the announcement ends, from the form or the API:
     * [type, id], or null when the caller did not send it (the stored one is kept).
     * The type is whitelisted (sanitizeDestType: unknown -> hangup); an
     * announcement may not go on to itself.
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string}|null
     */
    public static function postDestination(array $data, int $ancId, string $audioFile = ''): ?array
    {
        if (!array_key_exists('post_dest_type', $data)) {
            return null;
        }
        $rawType = $data['post_dest_type'];
        $type = (is_string($rawType) || is_int($rawType)) ? sanitizeDestType((string) $rawType) : 'hangup';
        $rawId = $data['post_dest_id'] ?? '';
        $id = (is_string($rawId) || is_int($rawId)) ? mb_substr(trim((string) $rawId), 0, 100) : '';
        if ($type === 'hangup' && $id === '') {
            $id = 'hangup';
        }
        if ($type === 'announcement' && $ancId > 0) {
            $sameId = is_numeric($id) && (int) $id === $ancId;
            $sameAudio = $audioFile !== '' && $id === $audioFile;
            if ($sameId || $sameAudio) {
                throw new \Exception(t('srv_sound.err_post_self'));
            }
        }
        return [$type, $id];
    }

    /** After a destination change: rebuild every dialplan that copies the announcement. */
    private static function markPostDestChanged($ancId, string $title, string $action = 'update'): void
    {
        $uid = $_SESSION['user_id'] ?? null;
        foreach (self::POST_DEST_DOMAINS as $domain) {
            markPendingSync($domain, 'announcement', $ancId, "Announcement: {$title}", $action, $uid);
        }
    }

    /**
     * Converts the uploaded sound file (whatever its format/sample rate/
     * channels) to the 8kHz, 16-bit, mono PCM WAV Asterisk expects.
     * There used to be NO conversion — the file was just saved as is with a
     * .wav extension, so incompatible files such as stereo/44.1kHz/µ-law did
     * not play in Asterisk or played broken/at the wrong speed.
     */
    public static function convertToAsteriskWav($srcPath, $destPath) {
        if (is_link($srcPath) || is_link($destPath)) {
            throw new \Exception(sprintf(t('srv_sound.err_convert'), 'Symlinks are not permitted'));
        }
        $tmpDest = dirname($destPath) . '/.wav_' . bin2hex(random_bytes(8)) . '.wav';
        $cmd = 'sox -- ' . escapeshellarg($srcPath) . ' -t wav -r 8000 -c 1 -b 16 ' . escapeshellarg($tmpDest) . ' 2>&1';
        exec($cmd, $out, $ret);
        if ($ret !== 0 || !is_file($tmpDest) || is_link($tmpDest) || filesize($tmpDest) === 0) {
            @unlink($tmpDest);
            error_log('[SoundService] sox conversion failed: ' . implode(' ', $out));
            throw new \Exception(sprintf(t('srv_sound.err_convert'), 'Audio conversion failed'));
        }
        if (!@rename($tmpDest, $destPath)) {
            @unlink($tmpDest);
            throw new \Exception(sprintf(t('srv_sound.err_convert'), 'Could not store converted audio'));
        }
    }

    /**
     * The uploaded file of $field, null when none was chosen. Any other upload
     * error is said out loud: a file over PHP's limit used to be dropped with
     * no message at all, so "nothing happened" (issue #164).
     */
    private static function uploadedFile($files, string $field): ?array
    {
        $f = $files[$field] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new \Exception(sprintf(t('srv_sound.err_too_big'), ini_get('upload_max_filesize')));
        }
        if ($f['error'] !== UPLOAD_ERR_OK) {
            throw new \Exception(t('srv_sound.err_upload') . ' (' . (int) $f['error'] . ')');
        }
        return $f;
    }

    public static function uploadAnnouncement($data, $files) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data, $files) {
            $sound_name = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['sound_name'] ?? ''));
            $custom_dir = SOUNDS_CUSTOM_DIR;

            if (self::uploadedFile($files, 'audio_file') === null || empty($sound_name)) {
                throw new \Exception(t('srv_sound.err_file_name'));
            }

            $audio_file = 'custom/' . $sound_name;
            $existing = DBHelper::fetchOne(
                "SELECT id, post_dest_type, post_dest_id FROM pbx_announcements WHERE audio_file = ?",
                [$audio_file]
            ) ?: null;
            $existing_id = $existing ? (int) $existing['id'] : 0;
            $post = self::postDestination($data, $existing_id, $audio_file);

            $tmp_path = $files['audio_file']['tmp_name'];
            $target_file = $custom_dir . '/' . $sound_name . '.wav';
            $raw_upload = $custom_dir . '/.raw_' . uniqid() . '_' . $sound_name;

            if (move_uploaded_file($tmp_path, $raw_upload)) {
                try {
                    self::convertToAsteriskWav($raw_upload, $target_file);
                } finally {
                    @unlink($raw_upload);
                }
                @chown($target_file, 'asterisk');
                @chgrp($target_file, 'asterisk');
                @chmod($target_file, 0664);

                $title = trim($data['title'] ?? $sound_name);
                $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;
                if ($post !== null) {
                    [$post_type, $post_id] = $post;
                } elseif ($existing !== null) {
                    $post_type = (string) ($existing['post_dest_type'] ?? 'hangup');
                    $post_id = (string) ($existing['post_dest_id'] ?? '');
                } else {
                    [$post_type, $post_id] = ['hangup', 'hangup'];
                }
                $post_changed = $existing !== null && [
                    (string) ($existing['post_dest_type'] ?? ''),
                    (string) ($existing['post_dest_id'] ?? ''),
                ] !== [$post_type, $post_id];

                $db = getDB();
                $stmt = $db->prepare("INSERT INTO pbx_announcements (title, audio_file, post_dest_type, post_dest_id, is_active) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE title = VALUES(title), post_dest_type = VALUES(post_dest_type), post_dest_id = VALUES(post_dest_id), is_active = VALUES(is_active)");
                $stmt->execute([$title, $audio_file, $post_type, $post_id, $is_active]);

                // Announcements are inlined via buildDestinationLines('announcement'),
                // pbx_hangup_actions, and voicemail blast greetings across all routing domains.
                $entityId = $existing_id > 0 ? $existing_id : $sound_name;
                self::markPostDestChanged($entityId, $title, $existing_id > 0 ? 'update' : 'create');

                return sprintf(t('srv_sound.uploaded'), $sound_name);
            } else {
                throw new \Exception(t('srv_sound.err_upload'));
            }
        });
    }

    public static function saveAnnouncement($data, $files = []) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data, $files) {
            $anc_id = intval($data['anc_id'] ?? 0);
            $title = trim($data['title'] ?? '');
            $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;
            $custom_dir = SOUNDS_CUSTOM_DIR;

            if ($anc_id <= 0 || empty($title)) {
                throw new \Exception(t('srv_sound.err_title'));
            }

            $internal_number = internalNumberSanitize($data['internal_number'] ?? '');
            $existing = DBHelper::fetchOne(
                "SELECT internal_number, audio_file, post_dest_type, post_dest_id FROM pbx_announcements WHERE id = ?",
                [$anc_id]
            ) ?: [];
            $old_number = (string) ($existing['internal_number'] ?? '');
            $audio_file = (string) ($existing['audio_file'] ?? '');
            assertInternalNumberAvailable($internal_number, 'announcement', $anc_id);

            $fields = [
                'title' => $title,
                'is_active' => $is_active,
                'internal_number' => $internal_number !== '' ? $internal_number : null,
            ];
            $post = self::postDestination($data, $anc_id, $audio_file);
            $post_changed = false;
            if ($post !== null) {
                $post_changed = [
                    (string) ($existing['post_dest_type'] ?? ''),
                    (string) ($existing['post_dest_id'] ?? ''),
                ] !== $post;
                $fields['post_dest_type'] = $post[0];
                $fields['post_dest_id'] = $post[1];
            }
            DBHelper::update('pbx_announcements', $fields, 'id', $anc_id);
            self::markPostDestChanged($anc_id, $title, 'update');
            $msg = sprintf(t('srv_sound.title_updated'), $title);

            if (self::uploadedFile($files, 'audio_file') !== null) {
                $anc = DBHelper::fetchOne("SELECT audio_file FROM pbx_announcements WHERE id = ?", [$anc_id]);
                if ($anc) {
                    $sound_name = basename(str_replace('custom/', '', (string) $anc['audio_file']));
                    if (!preg_match('/^[A-Za-z0-9._-]+$/D', $sound_name) || str_contains($sound_name, '..')) {
                        throw new \Exception(t('srv_sound.err_not_found'));
                    }
                    $target_file = $custom_dir . '/' . $sound_name . '.wav';
                    $raw_upload = $custom_dir . '/.raw_' . bin2hex(random_bytes(8)) . '_' . $sound_name;
                    if (move_uploaded_file($files['audio_file']['tmp_name'], $raw_upload)) {
                        try {
                            self::convertToAsteriskWav($raw_upload, $target_file);
                        } finally {
                            @unlink($raw_upload);
                        }
                        @chown($target_file, 'asterisk');
                        @chgrp($target_file, 'asterisk');
                        @chmod($target_file, 0664);
                        $msg = t('srv_sound.updated');
                    }
                }
            }
            return $msg;
        });
    }

    public static function deleteAnnouncement($anc_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($anc_id) {
            $anc_id = intval($anc_id);
            $custom_dir = SOUNDS_CUSTOM_DIR;
            $anc = DBHelper::fetchOne("SELECT audio_file, internal_number FROM pbx_announcements WHERE id = ?", [$anc_id]);
            $removed_number = (string) ($anc['internal_number'] ?? '');

            if ($anc) {
                $sid = (string) $anc_id;
                $afile = (string) ($anc['audio_file'] ?? '');
                $ids = $afile !== '' ? [$sid, $afile] : [$sid];
                // Destinations (by id or by file), and the places that play it without a destination.
                $refs = \PBX\Destinations\DestinationRegistry::usageCount('announcement', $ids, ['pbx_announcements' => ['id', $anc_id]])
                    + (int) DBHelper::fetchColumn(
                    "SELECT COUNT(*) FROM (
                        SELECT id FROM pbx_ivrs WHERE prompt_file = ?
                        UNION ALL
                        SELECT id FROM pbx_ivr_data_steps WHERE prompt_file = ?
                        UNION ALL
                        SELECT id FROM pbx_queues WHERE periodic_announce = ? OR callback_announce = ? OR join_announce = ? OR agent_announce = ? OR survey_announce = ?
                        UNION ALL
                        SELECT id FROM pbx_hangup_actions WHERE announcement_id = ?
                        UNION ALL
                        SELECT id FROM pbx_voicemail_blast_groups WHERE announcement_id = ?
                        UNION ALL
                        SELECT 1 AS id FROM sys_settings WHERE setting_key = 'privacy_notice_sound_id' AND setting_value = ?
                    ) refs",
                    [$afile, $afile, $afile, $afile, $afile, $afile, $afile, $anc_id, $anc_id, $sid]
                );
                if ($refs === 0 && $afile !== '') {
                    require_once __DIR__ . '/AudioSelectionHelper.php';
                    $queueAudioRows = DBHelper::fetchAll(
                        'SELECT periodic_announce, fallback_announcements_json FROM pbx_queues WHERE periodic_announce IS NOT NULL OR fallback_announcements_json IS NOT NULL'
                    );
                    foreach ($queueAudioRows as $qRow) {
                        if (
                            AudioSelectionHelper::containsFile($qRow['periodic_announce'] ?? '', $afile)
                            || AudioSelectionHelper::containsFile($qRow['fallback_announcements_json'] ?? null, $afile)
                        ) {
                            $refs++;
                            break;
                        }
                    }
                }
                if ($refs > 0) {
                    throw new \Exception(t('srv_tc.err_in_use'));
                }
                $sound_name = basename(str_replace('custom/', '', (string) $anc['audio_file']));
                if (preg_match('/^[A-Za-z0-9._-]+$/D', $sound_name) && !str_contains($sound_name, '..')) {
                    $file_path = $custom_dir . '/' . $sound_name . '.wav';
                    FileHelper::deleteFile($file_path);
                }
                DBHelper::delete('pbx_announcements', 'id', $anc_id);
                self::markPostDestChanged($anc_id, (string) ($anc['audio_file'] ?? $anc_id) . ' (deleted)', 'delete');
                return t('srv_sound.deleted');
            }
            throw new \Exception(t('srv_sound.err_not_found'));
        });
    }

    public static function saveMOHClass($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $class_name = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['class_name'] ?? ''));
            if (empty($class_name)) {
                throw new \Exception(t('srv_sound.err_moh_name'));
            }
            $target_dir = MOH_BASE_DIR . '/' . $class_name;
            self::mohDir($target_dir);

            $db = getDB();
            $stmt = $db->prepare("INSERT INTO pbx_moh_classes (name, directory, mode, sort) VALUES (?, ?, 'files', 'alpha') ON DUPLICATE KEY UPDATE directory = VALUES(directory)");
            $stmt->execute([$class_name, $target_dir]);

            markPendingSync('moh', 'moh_class', $class_name, "MOH class: {$class_name}", 'create', $_SESSION['user_id'] ?? null);
            return sprintf(t('srv_sound.moh_created'), $class_name);
        });
    }

    public static function deleteMOHClass($moh_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($moh_id) {
            $moh_id = intval($moh_id);
            if ($moh_id <= 0) throw new \Exception(t('srv_sound.err_moh_id'));

            $db = getDB();
            $stmt = $db->prepare("SELECT name FROM pbx_moh_classes WHERE id = ? AND name != 'default'");
            $stmt->execute([$moh_id]);
            $class_name = $stmt->fetchColumn();

            if ($class_name) {
                $class_name = (string) $class_name;
                if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $class_name)) {
                    throw new \Exception(t('srv_sound.err_moh_name'));
                }
                $dir = MOH_BASE_DIR . '/' . $class_name;
                $stmt = $db->prepare("DELETE FROM pbx_moh_classes WHERE id = ?");
                $stmt->execute([$moh_id]);
                if (is_dir($dir) && !is_link($dir)) {
                    $entries = @scandir($dir) ?: [];
                    foreach ($entries as $entry) {
                        if ($entry === '.' || $entry === '..') {
                            continue;
                        }
                        $f = $dir . '/' . $entry;
                        if (is_file($f) && !is_link($f)) {
                            @unlink($f);
                        }
                    }
                    @rmdir($dir);
                }
                markPendingSync('moh', 'moh_class', $class_name, "MOH class: {$class_name} (deleted)", 'delete', $_SESSION['user_id'] ?? null);
                return sprintf(t('srv_sound.moh_deleted'), $class_name);
            }
            throw new \Exception(t('srv_sound.err_moh_default'));
        });
    }

    /**
     * Uploads a custom hold music file to a MOH class. It used to be
     * embedded in sounds.php (an exception outside the service layer);
     * moved here during the MVC migration (2026-08-22), logic UNCHANGED.
     */
    public static function uploadMOHFile($data, $files, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($data, $files) {
            $moh_class = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['moh_class'] ?? 'default'));
            $target_dir = ($moh_class === 'default') ? MOH_BASE_DIR : MOH_BASE_DIR . '/' . $moh_class;

            self::mohDir($target_dir);

            if (self::uploadedFile($files, 'moh_audio') === null) {
                throw new \Exception(t('srv_sound.err_moh_upload'));
            }

            $base_name = preg_replace('/[^a-zA-Z0-9_-]/', '', pathinfo($files['moh_audio']['name'], PATHINFO_FILENAME));
            if ($base_name === '' || $base_name === null) {
                throw new \Exception(t('srv_sound.err_moh_upload'));
            }
            $file_name = $base_name . '.wav';
            $target_path = $target_dir . '/' . $file_name;
            $raw_upload = $target_dir . '/.raw_' . bin2hex(random_bytes(8)) . '_' . $base_name;

            if (move_uploaded_file($files['moh_audio']['tmp_name'], $raw_upload)) {
                try {
                    self::convertToAsteriskWav($raw_upload, $target_path);
                    @chown($target_path, 'asterisk');
                    @chgrp($target_path, 'asterisk');
                    @chmod($target_path, 0664);

                    markPendingSync('moh', 'moh_class', $moh_class, "MOH class: {$moh_class} (new file: {$file_name})", 'update', $_SESSION['user_id'] ?? null);
                    return sprintf(t('srv_sound.moh_uploaded'), $file_name, $moh_class);
                } catch (\Exception $e) {
                    throw new \Exception(sprintf(t('srv_sound.err_moh_convert'), $e->getMessage()));
                } finally {
                    @unlink($raw_upload);
                }
            }
            throw new \Exception(sprintf(t('srv_sound.err_moh_dir'), $target_dir));
        });
    }

    /**
     * Converts any local audio file (such as a TTS/music MP3) to 8 kHz mono WAV
     * and installs it into the requested Music on Hold class directory.
     *
     * @return array{class: string, file: string, path: string}
     */
    public static function installMohAudioFile(string $srcPath, string $mohClass, string $baseName): array
    {
        $mohClass = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($mohClass)) ?: 'default';
        if ($mohClass !== 'default') {
            $stmt = getDB()->prepare('SELECT 1 FROM pbx_moh_classes WHERE name = ? LIMIT 1');
            $stmt->execute([$mohClass]);
            if (!$stmt->fetchColumn()) {
                throw new \RuntimeException(t('srv_sound.err_moh_name'));
            }
        }
        $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($baseName)) ?? '';
        if ($baseName === '' || strlen($baseName) > 60) {
            throw new \RuntimeException(t('ai_tts.err_sound_name'));
        }

        $targetDir = ($mohClass === 'default') ? MOH_BASE_DIR : MOH_BASE_DIR . '/' . $mohClass;
        self::mohDir($targetDir);

        $fileName = $baseName . '.wav';
        $targetPath = $targetDir . '/' . $fileName;
        self::convertToAsteriskWav($srcPath, $targetPath);
        @chown($targetPath, 'asterisk');
        @chgrp($targetPath, 'asterisk');
        @chmod($targetPath, 0664);

        markPendingSync('moh', 'moh_class', $mohClass, "MOH class: {$mohClass} (new file: {$fileName})", 'update', $_SESSION['user_id'] ?? null);
        return ['class' => $mohClass, 'file' => $fileName, 'path' => $targetPath];
    }

    /**
     * Resolves a Music on Hold class name to its canonical on-disk directory strictly inside
     * MOH_BASE_DIR (refusing symlinks and path traversal). Returns null when the directory
     * does not exist on disk yet; throws \InvalidArgumentException for an unknown/invalid class.
     */
    public static function resolveMohClassDir(string $className): ?string
    {
        $className = trim($className);
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $className) !== 1) {
            throw new \InvalidArgumentException(t('srv_sound.err_moh_name'));
        }
        $dbDir = null;
        if ($className !== 'default') {
            $row = DBHelper::fetchOne('SELECT directory FROM pbx_moh_classes WHERE name = ? LIMIT 1', [$className]);
            if (!$row) {
                throw new \InvalidArgumentException(t('srv_sound.err_moh_name'));
            }
            $dbDir = trim((string) ($row['directory'] ?? ''));
        } else {
            $row = DBHelper::fetchOne("SELECT directory FROM pbx_moh_classes WHERE name = 'default' LIMIT 1");
            if ($row && !empty($row['directory'])) {
                $dbDir = trim((string) $row['directory']);
            }
        }

        $mohBaseReal = realpath(MOH_BASE_DIR);
        if ($mohBaseReal === false) {
            return null;
        }

        $candidate = ($className === 'default') ? $mohBaseReal : ($mohBaseReal . '/' . $className);
        if ($dbDir !== null && $dbDir !== '' && !is_link($dbDir)) {
            $realDbDir = realpath($dbDir);
            if ($realDbDir !== false) {
                $isContained = ($className === 'default' && $realDbDir === $mohBaseReal)
                    || ($className !== 'default' && str_starts_with($realDbDir, $mohBaseReal . '/'));
                if ($isContained) {
                    $candidate = $realDbDir;
                }
            }
        }

        if (is_link($candidate) || !is_dir($candidate)) {
            return null;
        }
        $realDir = realpath($candidate);
        if ($realDir === false) {
            return null;
        }
        $allowed = ($className === 'default' && $realDir === $mohBaseReal)
            || ($className !== 'default' && str_starts_with($realDir, $mohBaseReal . '/'));
        return $allowed ? $realDir : null;
    }

    /**
     * Parses duration in seconds from a PCM/RIFF WAV header without spawning external processes.
     * Returns null for non-WAV files or malformed headers.
     */
    public static function audioDurationSeconds(string $filePath): ?float
    {
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            $header = fread($fh, 12);
            if (!is_string($header) || strlen($header) < 12) {
                return null;
            }
            if (substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WAVE') {
                return null;
            }
            $byteRate = 0;
            $dataSize = 0;
            for ($i = 0; $i < 64 && !feof($fh); $i++) {
                $chunkHdr = fread($fh, 8);
                if (!is_string($chunkHdr) || strlen($chunkHdr) < 8) {
                    break;
                }
                $chunkId = substr($chunkHdr, 0, 4);
                $unpacked = unpack('Vsize', substr($chunkHdr, 4, 4));
                $chunkSize = (int) ($unpacked['size'] ?? 0);
                if ($chunkSize < 0) {
                    break;
                }
                if ($chunkId === 'fmt ' && $chunkSize >= 16) {
                    $fmt = fread($fh, 16);
                    if (is_string($fmt) && strlen($fmt) === 16) {
                        $fmtData = unpack('vformat/vchannels/VsampleRate/VbyteRate', $fmt);
                        $byteRate = (int) ($fmtData['byteRate'] ?? 0);
                    }
                    $remaining = $chunkSize - 16 + ($chunkSize % 2);
                    if ($remaining > 0) {
                        fseek($fh, $remaining, SEEK_CUR);
                    }
                } elseif ($chunkId === 'data') {
                    $dataSize = $chunkSize;
                    break;
                } else {
                    $skip = $chunkSize + ($chunkSize % 2);
                    if ($skip > 0) {
                        fseek($fh, $skip, SEEK_CUR);
                    }
                }
            }
            if ($byteRate > 0 && $dataSize > 0) {
                return round($dataSize / $byteRate, 1);
            }
            return null;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Lists regular audio files inside a Music on Hold class directory.
     * Refuses symlinks, dotfiles, subdirectories, and non-whitelisted extensions.
     *
     * @return list<array{name: string, ext: string, playable: bool, size: int, duration: ?float, mtime: int, play_url: string, download_url: string}>
     */
    public static function listMohTracks(string $className): array
    {
        $realDir = self::resolveMohClassDir($className);
        if ($realDir === null) {
            return [];
        }
        $entries = @scandir($realDir);
        if (!is_array($entries)) {
            return [];
        }
        $tracks = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9._-]{1,120}$/D', $entry) !== 1 || str_contains($entry, '..')) {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($ext, self::MOH_ALLOWED_EXTENSIONS, true)) {
                continue;
            }
            $fullPath = $realDir . '/' . $entry;
            if (is_link($fullPath) || !is_file($fullPath)) {
                continue;
            }
            $realFile = realpath($fullPath);
            if ($realFile === false || dirname($realFile) !== $realDir) {
                continue;
            }
            $size = (int) (@filesize($realFile) ?: 0);
            $mtime = (int) (@filemtime($realFile) ?: 0);
            $playUrl = '/api/sound_play.php?moh=' . rawurlencode($className) . '&file=' . rawurlencode($entry);
            $tracks[] = [
                'name' => $entry,
                'ext' => $ext,
                'playable' => in_array($ext, ['wav', 'mp3'], true),
                'size' => $size,
                'duration' => $ext === 'wav' ? self::audioDurationSeconds($realFile) : null,
                'mtime' => $mtime,
                'play_url' => $playUrl,
                'download_url' => $playUrl . '&download=1',
            ];
        }
        usort($tracks, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $tracks;
    }

    /**
     * Resolves a single audio file inside a valid Music on Hold class directory.
     * Returns canonical realpath, or null when invalid, symlinked, or outside the class dir.
     */
    public static function resolveMohTrackFile(string $className, string $fileName): ?string
    {
        $fileName = trim($fileName);
        if (
            $fileName === ''
            || str_starts_with($fileName, '.')
            || str_contains($fileName, '..')
            || preg_match('/^[A-Za-z0-9._-]{1,120}$/D', $fileName) !== 1
        ) {
            return null;
        }
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (!in_array($ext, self::MOH_ALLOWED_EXTENSIONS, true)) {
            return null;
        }
        try {
            $realDir = self::resolveMohClassDir($className);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        if ($realDir === null) {
            return null;
        }
        $candidate = $realDir . '/' . $fileName;
        if (is_link($candidate) || !is_file($candidate)) {
            return null;
        }
        $realFile = realpath($candidate);
        if ($realFile === false || dirname($realFile) !== $realDir) {
            return null;
        }
        return $realFile;
    }

    /**
     * Deletes a single audio track from a Music on Hold class directory and marks MOH pending sync.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public static function deleteMohTrack(string $className, string $fileName, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($className, $fileName) {
            $realFile = self::resolveMohTrackFile($className, $fileName);
            if ($realFile === null) {
                throw new \Exception(t('srv_sound.err_not_found'));
            }
            if (!@unlink($realFile)) {
                throw new \Exception(t('srv_sound.err_moh_delete_file'));
            }
            markPendingSync('moh', 'moh_class', $className, "MOH class: {$className} (deleted file: {$fileName})", 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('srv_sound.moh_file_deleted'), $fileName, $className);
        });
    }

    /**
     * A hold-music folder the portal can write into: group-writable, group
     * asterisk (www-data is a member). The setgid bit comes from the MOH folder
     * (install sets 2775): Apache runs with RestrictSUIDSGID, so asking for it
     * here fails with "Operation not permitted". Refuses with the folder's name
     * when it cannot write, instead of a bare upload error.
     */
    private static function mohDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \Exception(sprintf(t('srv_sound.err_moh_dir'), $dir));
        }
        if (!is_writable($dir)) {
            throw new \Exception(sprintf(t('srv_sound.err_moh_dir'), $dir));
        }
    }

    /**
     * Saves softphone ring/ringback tone choices and call status prompt mode
     * (busy / noanswer / unavail) from the /sounds?tab=ring tab.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public static function saveRingSettings(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }

        $new = [
            'webrtc_ring_incoming'   => (string) preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) ($post['webrtc_ring_incoming'] ?? ''))),
            'webrtc_ring_outgoing'   => (string) preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) ($post['webrtc_ring_outgoing'] ?? ''))),
            'status_prompt_busy'     => (($post['status_prompt_busy'] ?? '0') === '1') ? '1' : '0',
            'status_prompt_noanswer' => (($post['status_prompt_noanswer'] ?? '0') === '1') ? '1' : '0',
            'status_prompt_unavail'  => (($post['status_prompt_unavail'] ?? '0') === '1') ? '1' : '0',
        ];

        $ringChanged = false;
        foreach (['webrtc_ring_incoming', 'webrtc_ring_outgoing'] as $k) {
            if (getSystemSetting($k, '') !== $new[$k]) {
                $ringChanged = true;
                break;
            }
        }
        $promptChanged = false;
        foreach (['status_prompt_busy', 'status_prompt_noanswer', 'status_prompt_unavail'] as $k) {
            if (getSystemSetting($k, '0') !== $new[$k]) {
                $promptChanged = true;
                break;
            }
        }

        $db = getDB();
        $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($new as $k => $v) {
            $stmt->execute([$k, $v]);
        }
        resetSystemSettingsCache();

        if ($promptChanged) {
            // The prompts are in the extensions' dialplan (general_dialplan). 'dialplan' is no
            // pending-sync domain: markPendingSync() threw after the settings were stored, the page
            // showed an error and Apply had nothing to apply.
            markPendingSync('general_dialplan', 'settings', 'status_prompts', 'Call status prompts updated', 'update', $_SESSION['user_id'] ?? null);
        } elseif ($ringChanged && function_exists('writeAuditLog')) {
            writeAuditLog('sounds', 'ring_settings', 'webrtc_ring', 'WebRTC ring tones updated', 'update', $_SESSION['user_id'] ?? null);
        }

        return ['success' => true, 'message' => t('srv_asterisk.saved')];
    }
}
