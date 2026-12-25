<?php

declare(strict_types=1);

/**
 * L1 read-only probe for sys_pending_sync row count.
 *
 * Used by ApiResponse::success() without loading asterisk_sync.php (25 sync modules).
 */
final class PendingSyncCounter
{
    public static function count(): int
    {
        try {
            $val = getDB()->query('SELECT COUNT(*) FROM sys_pending_sync')->fetchColumn();
            return $val !== false ? (int) $val : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
