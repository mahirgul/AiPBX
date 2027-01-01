<?php

declare(strict_types=1);

require_once __DIR__ . '/RecordingStorage.php';
require_once __DIR__ . '/CdrAiService.php';

final class CdrRecordingDeletion
{
    /** Coordinates storage changes with recordings_to_mp3.php across processes. */
    public const STORAGE_LOCK = RecordingStorage::STORAGE_LOCK;

    public static function enqueue(PDO $db, int $id, string $linkedId, ?int $userId): void
    {
        $db->prepare('INSERT INTO cdr_recording_deletions (cdr_id, linked_id, requested_by, next_attempt_at)
            VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE next_attempt_at = NOW()')
            ->execute([$id, $linkedId, $userId]);
    }

    /** Caller holds the recording storage lock. */
    public static function process(PDO $db, int $id): bool
    {
        $stmt = $db->prepare('SELECT * FROM cdr_recording_deletions WHERE cdr_id = ?');
        $stmt->execute([$id]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) return true;

        $linkedId = (string) $job['linked_id'];
        $scope = $linkedId !== '' ? '(id = ? OR linkedid = ? OR uniqueid = ?)' : 'id = ?';
        $args = $linkedId !== '' ? [$id, $linkedId, $linkedId] : [$id];
        $saved = $job['recordings'] === null ? [] : json_decode((string) $job['recordings'], true, 512, JSON_THROW_ON_ERROR);
        $select = $db->prepare("SELECT DISTINCT userfield FROM asteriskcdr WHERE {$scope} AND userfield <> '' AND lastapp NOT IN ('ReceiveFAX', 'SendFAX')");
        $select->execute($args);
        $paths = array_values(array_unique(array_merge($saved, array_filter(
            $select->fetchAll(PDO::FETCH_COLUMN),
            static fn(string $path): bool => str_starts_with($path, '/') || RecordingStorage::isRemote($path)
        ))));
        // Persist the reference before touching the filesystem or bucket.
        $db->prepare('UPDATE cdr_recording_deletions SET recordings = ? WHERE cdr_id = ?')
            ->execute([json_encode($paths, JSON_THROW_ON_ERROR), $id]);

        $counts = ['deleted' => 0, 'missing' => 0, 'shared' => 0];
        $other = $db->prepare("SELECT 1 FROM asteriskcdr WHERE BINARY userfield = ? AND NOT ({$scope}) LIMIT 1");
        foreach ($paths as $path) {
            $other->execute([$path, ...$args]);
            if ($other->fetchColumn() !== false) {
                ++$counts['shared'];
                continue;
            }
            if (!RecordingStorage::isRemote($path) && (!function_exists('posix_geteuid') || posix_geteuid() !== 0)) {
                clearstatcache(true, $path);
                $parent = dirname($path);
                clearstatcache(true, $parent);
                if ((is_file($path) || is_link($path)) && is_dir($parent) && !is_writable($parent)) {
                    // Unprivileged portal process (www-data) cannot unlink Asterisk spool files;
                    // leave the job immediately due without backoff so the root worker picks it up.
                    return false;
                }
            }
            $result = RecordingStorage::removeForCdr($path);
            if ($result === 'retry') {
                $db->prepare('UPDATE cdr_recording_deletions SET attempts = attempts + 1,
                    next_attempt_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE cdr_id = ?')->execute([$id]);
                if ((int) $job['attempts'] === 0) {
                    writeAuditLog(null, 'cdr', $id, 'Recording removal failed and will be retried', 'delete', $job['requested_by']);
                }
                return false;
            }
            ++$counts[$result];
        }

        $legStmt = $db->prepare("SELECT id, uniqueid, linkedid FROM asteriskcdr WHERE {$scope}");
        $legStmt->execute($args);
        $legRows = $legStmt->fetchAll(PDO::FETCH_ASSOC);
        $legIds = [$id];
        $callIds = $linkedId !== '' ? [$linkedId] : [];
        foreach ($legRows as $lr) {
            $legIds[] = (int) $lr['id'];
            if (!empty($lr['uniqueid'])) {
                $callIds[] = (string) $lr['uniqueid'];
            }
            if (!empty($lr['linkedid'])) {
                $callIds[] = (string) $lr['linkedid'];
            }
        }
        $legIds = array_values(array_unique(array_filter($legIds, static fn(int $v): bool => $v > 0)));
        $callIds = array_values(array_unique($callIds));

        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM asteriskcdr WHERE {$scope}")->execute($args);
            CdrAiService::deleteForCdr($id, $linkedId, $db, $legIds, $callIds);
            if ($callIds !== []) {
                try {
                    $in = implode(',', array_fill(0, count($callIds), '?'));
                    $db->prepare("DELETE FROM callcenter_notes WHERE call_id IN ({$in})")->execute($callIds);
                } catch (Throwable $ignore) {
                    // callcenter_notes may not exist in minimal test fixtures
                }
            }
            writeAuditLog(null, 'cdr', $id, sprintf(
                'Call record deleted (recordings removed: %d, already absent: %d, shared: %d, retry attempts: %d)',
                $counts['deleted'], $counts['missing'], $counts['shared'], $job['attempts']
            ), 'delete', $job['requested_by']);
            $db->prepare('DELETE FROM cdr_recording_deletions WHERE cdr_id = ?')->execute([$id]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return true;
    }

    /** Records an unexpected worker error and defers the job without crashing the worker run. */
    public static function deferAfterError(PDO $db, int $id, Throwable $e): void
    {
        $db->prepare('UPDATE cdr_recording_deletions SET attempts = attempts + 1, last_error = ?,
            next_attempt_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE cdr_id = ?')
            ->execute([mb_substr($e->getMessage(), 0, 255), $id]);
    }
}
