<?php

declare(strict_types=1);

/**
 * Pure L0 storage path scheme helpers shared across repositories and services
 * without pulling higher-level storage services into repositories.
 */
final class StoragePath
{
    public const PREFIX = 's3:';
    public const SFTP_PREFIX = 'sftp:';

    /** @var list<string> */
    public const SCHEMES = ['s3', 'sftp'];

    public static function isRemote(?string $path): bool
    {
        if ($path === null || $path === '') {
            return false;
        }
        return str_starts_with($path, self::PREFIX) || str_starts_with($path, self::SFTP_PREFIX);
    }
}
