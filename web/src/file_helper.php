<?php
/**
 * File & Storage Helper for PBX Portal
 * Safe atomic file writing, permission management (asterisk:asterisk), and directory creation.
 */

class FileHelper {
    /**
     * Safely write a file with automatic directory creation and ownership/permission enforcement.
     */
    public static function writeFile($filepath, $content, $owner = 'asterisk', $group = 'asterisk', $mode = 0664) {
        $dir = dirname($filepath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
            if ($owner) @chown($dir, $owner);
            if ($group) @chgrp($dir, $group);
            @chmod($dir, 0775);
        }

        // When writing protected configuration files in /etc/asterisk (which is 0755 root:asterisk),
        // unprivileged processes (www-data) cannot create temp files in /etc/asterisk.
        // Delegate to the privilege broker if available.
        $baseName = basename($filepath);
        if (!is_writable($dir) && $dir === '/etc/asterisk' && in_array($baseName, ['rtp.conf', 'udptl.conf', 'voicemail.conf', 'codecs.conf'], true)) {
            $isRoot = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : false;
            if (!$isRoot) {
                require_once __DIR__ . '/priv_helper.php';
                $res = PrivHelper::run(['asterisk-conf', 'write', $baseName], (string) $content);
                if ($res['success']) {
                    return true;
                }
            }
            // If the broker is not available or fails, return false to preserve original file atomically.
            return false;
        }

        // Writing the target file directly with file_put_contents() is NOT
        // atomic — if two concurrent requests (two PHP-FPM workers) write the
        // same master .conf file (e.g. pjsip_endpoints.conf) and an Asterisk
        // reload is triggered right after, Asterisk can read a half/mixed file
        // (found in the 2026-08-21 audit). Writing to a temp file in the same
        // directory and moving it with rename() is atomic on POSIX — the reader
        // sees either the old or the new COMPLETE file, never half of it.
        // Create temp file exclusively (O_CREAT|O_EXCL via 'xb') under restrictive umask
        // with CSPRNG suffix so concurrent workers or symlink races cannot collide or leak
        // secrets between creation and chmod/rename.
        $tmp_path = $dir . '/.' . $baseName . '.tmp.' . bin2hex(random_bytes(8));
        $oldUmask = umask(0077);
        $fp = @fopen($tmp_path, 'xb');
        umask($oldUmask);
        if ($fp === false) {
            return false;
        }
        $data = (string) $content;
        $written = fwrite($fp, $data);
        $flushed = ($written === strlen($data)) && fflush($fp);
        if ($flushed && function_exists('fsync')) {
            @fsync($fp);
        }
        fclose($fp);
        if (!$flushed) {
            @unlink($tmp_path);
            return false;
        }

        // Only root can give a file to another user; only a user or group this system has
        // (a test or CI machine has no asterisk user).
        if ($owner && function_exists('posix_geteuid') && posix_geteuid() === 0
            && (is_int($owner) || posix_getpwnam($owner))) {
            @chown($tmp_path, $owner);
        }
        if ($group) {
            $targetGid = is_int($group)
                ? $group
                : (function_exists('posix_getgrnam') ? (posix_getgrnam($group)['gid'] ?? null) : null);
            $canChgrp = $targetGid !== null && (
                (function_exists('posix_geteuid') && posix_geteuid() === 0)
                || (function_exists('posix_getgroups') && in_array($targetGid, posix_getgroups(), true))
            );
            if ($canChgrp) {
                @chgrp($tmp_path, $targetGid);
            }
        }
        if ($mode) @chmod($tmp_path, $mode);

        if (!@rename($tmp_path, $filepath)) {
            @unlink($tmp_path);
            return false;
        }
        return true;
    }

    /**
     * Safely delete a file if it exists.
     */
    public static function deleteFile($filepath) {
        if (file_exists($filepath) && is_file($filepath)) {
            return @unlink($filepath);
        }
        return false;
    }

    /**
     * Sanitize audio file path for Asterisk dialplan playback (removes extensions like .wav, .gsm, .mp3)
     */
    public static function sanitizeAudioPath($path) {
        $clean = preg_replace('/[^a-zA-Z0-9_.\/-]/', '', trim((string)$path));
        while (str_contains($clean, '..')) {
            $clean = str_replace('..', '', $clean);
        }
        $clean = ltrim((string)preg_replace('#/+#', '/', $clean), '/');
        return preg_replace('/\.(wav|gsm|mp3|sln)$/i', '', $clean);
    }
}
