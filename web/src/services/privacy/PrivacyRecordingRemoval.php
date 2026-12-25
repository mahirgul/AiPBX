<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/RecordingStorage.php';
require_once dirname(__DIR__, 2) . '/secret_box.php';

final class PrivacyRecordingRemoval
{
    public static function monitorPrefix(): string
    {
        return rtrim(MONITOR_STORAGE_PATH, '/') . '/';
    }

    public static function isRecordingPath(string $path): bool
    {
        return str_starts_with($path, self::monitorPrefix())
            || str_starts_with($path, 's3:recordings/')
            || str_starts_with($path, 'sftp:recordings/');
    }

    public static function acquire(PDO $db): bool
    {
        $stmt = $db->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([RecordingStorage::STORAGE_LOCK]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public static function release(PDO $db): void
    {
        $db->prepare('DO RELEASE_LOCK(?)')->execute([RecordingStorage::STORAGE_LOCK]);
    }

    /**
     * Queue requests before anonymization can remove the subject's identifiers.
     * A subject request takes precedence over an age-based request for the same file.
     *
     * @param iterable<string> $paths
     * @return list<string>
     */
    private static function enqueue(PDO $db, iterable $paths, ?string $cutoff = null): array
    {
        $stmt = $db->prepare('INSERT INTO privacy_recording_removals
                (path_hash, recording_path, retention_cutoff, next_attempt_at) VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                next_attempt_at = IF(retention_cutoff IS NOT NULL AND VALUES(retention_cutoff) IS NULL, NOW(), next_attempt_at),
                retention_cutoff = IF(retention_cutoff IS NULL OR VALUES(retention_cutoff) IS NULL, NULL,
                    GREATEST(retention_cutoff, VALUES(retention_cutoff)))');
        $keys = [];
        foreach ($paths as $path) {
            if (!self::isRecordingPath($path)) continue;
            $key = hash('sha256', $path);
            if (isset($keys[$key])) continue;
            $stmt->execute([$key, $path, $cutoff]);
            $keys[$key] = $key;
        }
        return array_values($keys);
    }

    /** @param iterable<string> $paths @return array{deleted:int,pending:int} */
    public static function erase(PDO $db, string $digits, iterable $paths): array
    {
        $subject = hash_hmac('sha256', substr($digits, -10), SecretBox::derivedKey('privacy-recording-removals'));
        $keys = self::enqueue($db, $paths);
        $associate = $db->prepare('INSERT INTO privacy_recording_subjects (subject_key, path_hash) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE path_hash = VALUES(path_hash)');
        foreach ($keys as $key) {
            $associate->execute([$subject, $key]);
        }
        // Repeated requests find queued recordings even after their CDR was anonymized.
        $pending = $db->prepare('SELECT path_hash FROM privacy_recording_subjects WHERE subject_key = ?');
        $pending->execute([$subject]);
        return self::processLocal($db, $pending->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array{deleted:int,pending:int} */
    public static function expire(PDO $db, int $days): array
    {
        $cutoff = (string) $db->query('SELECT DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)')->fetchColumn();
        $stmt = $db->prepare("SELECT DISTINCT userfield FROM asteriskcdr
            WHERE calldate < ? AND (LOCATE(?, userfield) = 1 OR userfield LIKE 's3:recordings/%' OR userfield LIKE 'sftp:recordings/%')");
        $stmt->execute([$cutoff, self::monitorPrefix()]);
        $paths = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $cutoffTs = strtotime($cutoff);
        $monitorRoot = rtrim(self::monitorPrefix(), '/');
        if ($cutoffTs !== false && is_dir($monitorRoot) && !is_link($monitorRoot)) {
            $allowedExt = ['wav', 'mp3', 'ogg', 'gsm', 'ulaw', 'alaw', 'sln', 'g722'];
            try {
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($monitorRoot, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($it as $entry) {
                    if (!$entry instanceof SplFileInfo || $entry->isLink() || !$entry->isFile()) {
                        continue;
                    }
                    $ext = strtolower($entry->getExtension());
                    if (!in_array($ext, $allowedExt, true)) {
                        continue;
                    }
                    $path = $entry->getPathname();
                    $mtime = @filemtime($path);
                    if ($mtime !== false && $mtime < $cutoffTs) {
                        $paths[] = $path;
                    }
                }
            } catch (Throwable $e) {
                // Non-fatal if monitor dir is temporarily unreadable
            }
        }
        return self::processLocal($db, self::enqueue($db, $paths, $cutoff));
    }

    /** @param list<string> $keys @return array{deleted:int,pending:int} */
    private static function processLocal(PDO $db, array $keys): array
    {
        $deleted = 0;
        $pending = 0;
        foreach ($keys as $index => $key) {
            // HTTP and nightly retention requests do bounded local work.
            // Remote calls and remaining files go through the five-minute worker.
            $result = $index < 50 ? self::process($db, $key, true) : 'pending';
            $deleted += (int) ($result === 'deleted');
            $pending += (int) ($result === 'pending');
        }
        return ['deleted' => $deleted, 'pending' => $pending];
    }

    /** Caller holds the recording storage lock. */
    public static function processDue(PDO $db): void
    {
        $deadline = microtime(true) + 10;
        $keys = $db->query('SELECT path_hash FROM privacy_recording_removals WHERE next_attempt_at <= NOW()
            ORDER BY next_attempt_at, path_hash LIMIT 20')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($keys as $key) {
            if (microtime(true) >= $deadline) break;
            try {
                self::process($db, $key);
            } catch (Throwable $e) {
                self::defer($db, $key);
                error_log('Privacy recording removal failed while processing a queued item');
            }
        }
    }

    /** @return 'deleted'|'missing'|'kept'|'pending' */
    private static function process(PDO $db, string $key, bool $localOnly = false): string
    {
        $stmt = $db->prepare('SELECT recording_path, retention_cutoff, attempts, next_attempt_at <= NOW() AS due
            FROM privacy_recording_removals WHERE path_hash = ?');
        $stmt->execute([$key]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) return 'missing';

        $path = (string) $job['recording_path'];
        if (!(bool) $job['due'] || ($localOnly && RecordingStorage::isRemote($path))) return 'pending';
        if ($job['retention_cutoff'] !== null) {
            $newer = $db->prepare('SELECT 1 FROM asteriskcdr WHERE userfield = ? AND BINARY userfield = ? AND calldate >= ? LIMIT 1');
            $newer->execute([$path, $path, $job['retention_cutoff']]);
            if ($newer->fetchColumn() !== false) {
                $db->prepare('DELETE FROM privacy_recording_removals WHERE path_hash = ?')->execute([$key]);
                return 'kept';
            }
        }

        $result = RecordingStorage::removeForCdr($path);
        if ($result === 'retry') {
            self::defer($db, $key);
            if ((int) $job['attempts'] === 0) {
                writeAuditLog('privacy', 'recording_removal', '', 'A recording could not be removed and will be retried', 'delete');
            }
            return 'pending';
        }

        // If a DB operation fails, the request remains durable and storage removal is safe to retry.
        $db->prepare("UPDATE asteriskcdr SET userfield = '' WHERE userfield = ? AND BINARY userfield = ?")->execute([$path, $path]);
        $db->prepare('DELETE FROM privacy_recording_removals WHERE path_hash = ?')->execute([$key]);
        if (!$localOnly) {
            writeAuditLog('privacy', 'recording_removal', '', 'A queued recording removal was confirmed', 'delete');
        }
        return $result;
    }

    private static function defer(PDO $db, string $key): void
    {
        $db->prepare('UPDATE privacy_recording_removals SET attempts = attempts + 1,
            next_attempt_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE path_hash = ?')->execute([$key]);
    }
}
