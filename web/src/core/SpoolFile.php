<?php

declare(strict_types=1);

/**
 * Writing a file as root into a directory a less privileged user owns (the recordings spool is
 * asterisk:asterisk), without ever acting on a name that user could swap for a symlink.
 *
 * The metadata is applied through the open descriptor (/proc/self/fd/N, which always means the
 * file that was opened, whatever happens to its name), and after the rename the final name must
 * still be that same file. chmod(), chown() and touch() on the path would follow a symlink put in
 * place of the staging file between the checks and the call, and change a file of root's choosing
 * (CWE-367 / CWE-59).
 */
final class SpoolFile
{
    /**
     * The /proc/self/fd/N path of an open file, found by device and inode: PHP has no fchmod(),
     * and a stream's resource id is not its descriptor number.
     *
     * @param resource $fh
     */
    public static function descriptorPath($fh): ?string
    {
        $st = @fstat($fh);
        if ($st === false) {
            return null;
        }
        $entries = @scandir('/proc/self/fd');
        if ($entries === false) {
            return null;
        }
        foreach ($entries as $n) {
            if (!ctype_digit($n)) {
                continue;
            }
            $path = '/proc/self/fd/' . $n;
            $s = @stat($path);   // follows the descriptor to the open file, not to a name
            if ($s !== false && $s['ino'] === $st['ino'] && $s['dev'] === $st['dev'] && is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * Device and inode of a name, without following a symlink; null when missing or a link.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function identity(string $path): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            return null;
        }
        $s = @lstat($path);
        return $s === false ? null : [(int) $s['dev'], (int) $s['ino']];
    }

    /**
     * Give the open staging file its owner, group, mode and time through the descriptor, then
     * rename it to $final. False, and $final not left pointing anywhere else, when either name was
     * swapped on the way: the caller keeps the original.
     *
     * @param resource $fh the staging file, open and fully written
     * @param ?callable $beforeRename test hook: runs between the metadata and the rename
     */
    public static function finalize($fh, string $staging, string $final, int $owner, int $group, int $mode, int $mtime, ?callable $beforeRename = null): bool
    {
        $st = @fstat($fh);
        $fd = self::descriptorPath($fh);
        if ($st === false || $fd === null) {
            return false;
        }
        $mine = [(int) $st['dev'], (int) $st['ino']];
        if (self::identity($staging) !== $mine) {
            return false;
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($fd, $owner);
            @chgrp($fd, $group);
        }
        @chmod($fd, $mode & 0666);
        @touch($fd, $mtime);

        if ($beforeRename !== null) {
            $beforeRename();
        }
        if (self::identity($staging) !== $mine || is_link($final) || !@rename($staging, $final)) {
            return false;
        }
        if (self::identity($final) !== $mine) {
            // Swapped between the check and the rename: take away whatever now has the final name
            // (unlink never follows a link) so nothing reads through it.
            @unlink($final);
            return false;
        }
        return true;
    }
}
