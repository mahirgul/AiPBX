<?php

/**
 * Database access for the Forced password change.
 * Tables: sys_users.
 * Used by ForceResetController.
 */
class ForceResetRepository extends BaseRepository
{
    protected static string $table = 'sys_users';

    public static function findPendingResetUser(int $userId): ?array
    {
        $stmt = static::db()->prepare('SELECT id, username, email, must_reset_password, two_factor_enabled, token_epoch FROM sys_users WHERE id = ? AND is_active = 1 AND is_device = 0');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        return $user ?: null;
    }
}
