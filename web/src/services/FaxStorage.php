<?php
require_once __DIR__ . '/BucketFiles.php';

/**
 * Faxes (PDF and TIFF) in the S3 bucket (#69, docs/fax.md).
 *
 * With faxes_storage = "s3", bin/fax_to_bucket.php uploads the files of
 * finished faxes an hour after they finished (the e-mail with the PDF and a
 * quick "send again" still use the local files) and removes the local copies;
 * fax_received / fax_sent then hold "s3:faxes/<path below the fax folder>".
 */
final class FaxStorage
{
    /** Finished faxes wait this long before they move to the bucket. */
    public const MIN_AGE_SECONDS = 3600;

    /** Configured destination for faxes ('local', 's3', or 'sftp'). */
    public static function target(): string
    {
        $target = (string) getSystemSetting('faxes_storage', 'local');
        return in_array($target, ['s3', 'sftp'], true) ? $target : 'local';
    }

    public static function enabled(): bool
    {
        return match (self::target()) {
            's3' => BucketFiles::bucketInUse(),
            'sftp' => BucketFiles::sftpInUse(),
            default => false,
        };
    }

    public static function remotePrefix(): string
    {
        return BucketFiles::prefixFor(self::target());
    }

    public static function keyFor(string $localPath): string
    {
        return BucketFiles::keyBelow(FAX_STORAGE_PATH, $localPath, 'faxes');
    }

    public static function contentType(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'tif', 'tiff' => 'image/tiff',
            default => 'application/octet-stream',
        };
    }

    private const LOCK = 'aipbx.fax-storage';
    private const PATH_COLUMNS = [
        'fax_received' => 'tif_path',
        'fax_sent' => 'tif_path',
        'pbx_fax_log' => 'file_path',
    ];

    /** @return 'deleted'|'missing'|'retry' */
    public static function remove(?string $path): string
    {
        if ($path === null || $path === '') {
            return 'missing';
        }
        return BucketFiles::removeStoredFile($path, FAX_STORAGE_PATH, 'faxes');
    }

    /**
     * Coordinate deletion, archiving, and resend, which can add or move file references.
     * @template T
     * @param callable(): T $operation
     * @return T|null null when another storage mutation holds the lock
     */
    public static function withMutationLock(PDO $db, callable $operation, int $timeoutSeconds = 2): mixed
    {
        $lock = $db->prepare('SELECT GET_LOCK(?, ?)');
        $lock->bindValue(1, self::LOCK, PDO::PARAM_STR);
        $lock->bindValue(2, max(0, $timeoutSeconds), PDO::PARAM_INT);
        $lock->execute();
        if ((int) $lock->fetchColumn() !== 1) {
            return null;
        }
        try {
            return $operation();
        } finally {
            $db->prepare('DO RELEASE_LOCK(?)')->execute([self::LOCK]);
        }
    }

    /** @return 'deleted'|'busy'|'retry' */
    public static function deleteRecord(PDO $db, string $table, int $id, int $timeoutSeconds = 2): string
    {
        return self::withMutationLock($db, static function () use ($db, $table, $id): string {
            $tables = self::tables($db, true);
            $column = $tables[$table] ?? throw new InvalidArgumentException('Unknown fax table');
            $record = $db->prepare("SELECT pdf_path, {$column} FROM {$table} WHERE id = ?");
            $record->execute([$id]);
            $paths = $record->fetch(PDO::FETCH_NUM);
            if ($paths === false) {
                return 'deleted';
            }

            // Resends can share PDFs and TIFFs. The last reference owns file deletion.
            foreach (array_unique(array_filter($paths)) as $path) {
                if (!self::usedByAnotherFax($db, $tables, $table, $id, $path) && self::remove($path) === 'retry') {
                    return 'retry';
                }
            }
            $db->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
            return 'deleted';
        }, $timeoutSeconds) ?? 'busy';
    }

    /** @return array{deleted: int, pending: int} */
    public static function prune(PDO $db, int $days, bool $includeLegacy = false): array
    {
        $filters = [
            'fax_received' => "received_at < DATE_SUB(NOW(), INTERVAL ? DAY) AND status <> 'PENDING'",
            'fax_sent' => "created_at < DATE_SUB(NOW(), INTERVAL ? DAY) AND status <> 'PENDING'",
            'pbx_fax_log' => 'created_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
        ];
        return self::deleteMatching($db, $filters, [$days], $includeLegacy);
    }

    /** @return array{deleted: int, pending: int} */
    public static function eraseSubject(PDO $db, string $like): array
    {
        return self::deleteMatching($db, [
            'fax_received' => 'caller_id LIKE ? OR did_extension LIKE ?',
            'fax_sent' => 'sender_extension LIKE ? OR destination_number LIKE ?',
            'pbx_fax_log' => 'caller_id LIKE ? OR destination LIKE ?',
        ], [$like, $like], true);
    }

    /**
     * @param array<string, string> $filters
     * @param list<int|string> $args
     * @return array{deleted: int, pending: int}
     */
    private static function deleteMatching(PDO $db, array $filters, array $args, bool $includeLegacy): array
    {
        $result = ['deleted' => 0, 'pending' => 0];
        foreach (array_keys(self::tables($db, $includeLegacy)) as $table) {
            $stmt = $db->prepare("SELECT id FROM {$table} WHERE {$filters[$table]} ORDER BY id");
            $stmt->execute($args);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $done = self::deleteRecord($db, $table, (int) $id, 1) === 'deleted';
                ++$result[$done ? 'deleted' : 'pending'];
            }
        }
        return $result;
    }

    /** @return array<string, string> */
    private static function tables(PDO $db, bool $includeLegacy): array
    {
        static $legacyExists;
        if ($includeLegacy && $legacyExists === null) {
            $legacyExists = (bool) $db->query("SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pbx_fax_log'")->fetchColumn();
        }
        $tables = self::PATH_COLUMNS;
        if (!$includeLegacy || !$legacyExists) {
            unset($tables['pbx_fax_log']);
        }
        return $tables;
    }

    /** @param array<string, string> $tables */
    private static function usedByAnotherFax(PDO $db, array $tables, string $table, int $id, string $path): bool
    {
        foreach ($tables as $other => $column) {
            $exclude = $other === $table ? 'AND id <> ?' : '';
            $stmt = $db->prepare("SELECT 1 FROM {$other} WHERE (pdf_path = ? OR {$column} = ?) {$exclude} LIMIT 1");
            $stmt->execute($other === $table ? [$path, $path, $id] : [$path, $path]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * A local copy of a fax file (sending a fax again needs the TIFF on the
     * disk): the file itself, or the bucket file downloaded to its old place.
     */
    public static function local(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        if (!BucketFiles::isRemote($path)) {
            return file_exists($path) ? $path : null;
        }
        $key = BucketFiles::keyIn($path, 'faxes');
        if ($key === null) {
            return null;
        }
        $target = rtrim(FAX_STORAGE_PATH, '/') . '/' . substr($key, strlen('faxes/'));
        if (!is_dir(dirname($target))) {
            @mkdir(dirname($target), 0775, true);
        }
        if (!BucketFiles::download($path, $target)) {
            return null;
        }
        @chgrp($target, 'asterisk');
        @chmod($target, 0660);
        return $target;
    }
}
