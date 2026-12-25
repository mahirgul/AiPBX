<?php
require_once __DIR__ . '/../core/StoragePath.php';
require_once __DIR__ . '/FileStorageService.php';
require_once __DIR__ . '/SftpArchiveDriver.php';

/**
 * PBX files (call recordings, faxes, archived voicemail) in either the S3
 * bucket (via chat service /api/internal/files) or a Managed SFTP archive
 * destination (via SftpArchiveDriver). Stored database references are prefixed
 * with "s3:<key>" or "sftp:<key>" (legacy voicemail_archive S3 entries may be
 * unprefixed "voicemail/...").
 */
final class BucketFiles
{
    public const PREFIX = StoragePath::PREFIX;
    public const SFTP_PREFIX = StoragePath::SFTP_PREFIX;
    public const SCHEMES = StoragePath::SCHEMES;

    private static string $lastError = '';

    /** @var callable|null Optional test hook returning SftpArchiveDriver */
    private static $sftpFactory = null;

    public static function setSftpDriverFactory(?callable $factory): void
    {
        self::$sftpFactory = $factory;
    }

    public static function lastError(): string
    {
        return self::$lastError;
    }

    public static function prefixFor(string $scheme): string
    {
        return $scheme === 'sftp' ? self::SFTP_PREFIX : self::PREFIX;
    }

    public static function isRemote(?string $path): bool
    {
        return StoragePath::isRemote($path);
    }

    /** Returns 'sftp' for "sftp:..." refs, 's3' for "s3:..." or legacy unprefixed keys. */
    public static function scheme(string $path): string
    {
        return str_starts_with($path, self::SFTP_PREFIX) ? 'sftp' : 's3';
    }

    /** "s3:recordings/…" or "sftp:recordings/…" → "recordings/…" (leaves unprefixed keys intact). */
    public static function key(string $path): string
    {
        if (str_starts_with($path, self::SFTP_PREFIX)) {
            return substr($path, strlen(self::SFTP_PREFIX));
        }
        if (str_starts_with($path, self::PREFIX)) {
            return substr($path, strlen(self::PREFIX));
        }
        return $path;
    }

    /** Returns the key only if the stored reference belongs to this media namespace. */
    public static function keyIn(string $path, string $namespace): ?string
    {
        if (!self::isRemote($path)) {
            return null;
        }
        $key = self::key($path);
        return str_starts_with($key, $namespace . '/') && !str_contains($key, '..')
            && !str_contains($key, '\\') && !str_contains($key, "\0") ? $key : null;
    }

    /** @return 'deleted'|'missing'|'retry' */
    public static function removeStoredFile(string $path, string $root, string $namespace): string
    {
        if (self::isRemote($path)) {
            $key = self::keyIn($path, $namespace);
            if ($key === null) {
                return 'retry';
            }
            // Dispatch with full scheme prefix so sftp: deletes from SFTP and s3: deletes from S3.
            return self::delete($path) ? 'deleted' : 'retry';
        }

        $root = rtrim($root, '/');
        $allowed = realpath($root);
        if (!$allowed || !str_starts_with($path, $root . '/')
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)|\x00~', $path)) {
            return 'retry';
        }
        clearstatcache(true, $path);
        if (is_link($path)) {
            return 'retry';
        }
        $file = realpath($path);
        if ($file === false) {
            $parent = realpath(dirname($path));
            return $parent !== false && ($parent === $allowed || str_starts_with($parent, $allowed . '/'))
                && is_readable($parent) && is_executable($parent) ? 'missing' : 'retry';
        }
        if (!str_starts_with($file, $allowed . '/') || !is_file($file)) {
            return 'retry';
        }
        return @unlink($file) ? 'deleted' : 'retry';
    }

    /**
     * Bucket key of a file below $root: <dir>/<path below root>, or '' when the
     * file is outside it or its name has characters keys do not allow.
     */
    public static function keyBelow(string $root, string $localPath, string $dir): string
    {
        $root = rtrim((string) realpath($root), '/');
        $file = (string) realpath($localPath);
        if ($root === '' || $file === '' || !str_starts_with($file, $root . '/')) {
            return '';
        }
        $rel = substr($file, strlen($root) + 1);
        return preg_match('#^[A-Za-z0-9_@+-][A-Za-z0-9._@+/-]*$#', $rel) && !str_contains($rel, '..') ? $dir . '/' . $rel : '';
    }

    /** The bucket of File storage is in use (chat files there too). */
    public static function bucketInUse(): bool
    {
        return getSystemSetting('storage_backend', 'local') === 's3'
            && trim((string) getSystemSetting('storage_s3_bucket', '')) !== '';
    }

    /** Managed SFTP archive destination has valid credentials configured. */
    public static function sftpInUse(): bool
    {
        return SftpArchiveDriver::isConfigured();
    }

    /** Uploads a local file to S3 ('s3') or Managed SFTP ('sftp'); true on verified upload. */
    public static function upload(string $localPath, string $key, string $contentType = 'audio/mpeg', string $scheme = 's3'): bool
    {
        self::$lastError = '';
        $cleanKey = self::key($key);
        if ($scheme === 'sftp') {
            try {
                self::createSftpDriver()->upload($localPath, $cleanKey);
                return true;
            } catch (\Throwable $e) {
                self::$lastError = $e->getMessage();
                error_log('[BucketFiles] SFTP upload failed for ' . $cleanKey . ': ' . self::$lastError);
                return false;
            }
        }

        $fh = @fopen($localPath, 'rb');
        if (!$fh) {
            self::$lastError = 'Local file unreadable: ' . $localPath;
            return false;
        }
        $ch = self::curl('PUT', $cleanKey);
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => (int) filesize($localPath),
            CURLOPT_HTTPHEADER => array_merge(self::headers(), ['Content-Type: ' . $contentType]),
            CURLOPT_TIMEOUT => 300,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        fclose($fh);
        $json = is_string($resp) ? json_decode($resp, true) : null;
        if ($code === 200 && !empty($json['success'])) {
            return true;
        }
        self::$lastError = is_array($json) && !empty($json['error'])
            ? (string) $json['error']
            : 'S3 upload failed (HTTP ' . $code . ')';
        return false;
    }

    /**
     * Sends the file to the browser (headers first, then the content as it
     * arrives). False when it cannot be read; nothing is sent then.
     */
    public static function passthru(string $keyOrRef, array $headers): bool
    {
        self::$lastError = '';
        [$scheme, $cleanKey, $allowS3Fallback] = self::resolveTarget($keyOrRef);
        if ($scheme === 'sftp') {
            try {
                if (self::createSftpDriver()->passthru($cleanKey, $headers)) {
                    return true;
                }
            } catch (\Throwable $e) {
                self::$lastError = $e->getMessage();
                error_log('[BucketFiles] SFTP passthru failed for ' . $cleanKey . ': ' . self::$lastError);
            }
            if (!$allowS3Fallback) {
                return false;
            }
        }

        return self::passthruS3($cleanKey, $headers);
    }

    private static function passthruS3(string $key, array $headers): bool
    {
        $ch = self::curl('GET', $key);
        $started = false;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers) {
                if (preg_match('/^Content-Length:\s*(\d+)/i', $line, $m)) {
                    $headers['Content-Length'] = $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$started, &$headers) {
                if (!$started) {
                    if ((int) curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
                        return 0; // abort: an error body is not the recording
                    }
                    foreach ($headers as $k => $v) {
                        header($k . ': ' . $v);
                    }
                    $started = true;
                }
                echo $data;
                return strlen($data);
            },
        ]);
        curl_exec($ch);
        return $started;
    }

    public static function delete(string $keyOrRef): bool
    {
        self::$lastError = '';
        $scheme = self::scheme($keyOrRef);
        $cleanKey = self::key($keyOrRef);
        if ($scheme === 'sftp') {
            try {
                return self::createSftpDriver()->delete($cleanKey);
            } catch (\Throwable $e) {
                self::$lastError = $e->getMessage();
                error_log('[BucketFiles] SFTP delete failed for ' . $cleanKey . ': ' . self::$lastError);
                return false;
            }
        }

        $ch = self::curl('DELETE', $cleanKey);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_exec($ch);
        return (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    }

    private static function headers(): array
    {
        return ['X-AiPBX-Internal: ' . FileStorageService::internalToken()];
    }

    /** @return \CurlHandle */
    private static function curl(string $method, string $key)
    {
        $port = (string) portalEnv('CHAT_PORT', '8086');
        $ch = curl_init('http://127.0.0.1:' . (ctype_digit($port) ? $port : '8086') . '/api/internal/files?key=' . rawurlencode($key));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => self::headers(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROXY => '',
        ]);
        return $ch;
    }

    /** Downloads a remote object (s3: or sftp:) to a local path; true on success. */
    public static function download(string $keyOrRef, string $target): bool
    {
        self::$lastError = '';
        [$scheme, $cleanKey, $allowS3Fallback] = self::resolveTarget($keyOrRef);
        if ($scheme === 'sftp') {
            try {
                if (self::createSftpDriver()->get($cleanKey, $target)) {
                    return true;
                }
            } catch (\Throwable $e) {
                self::$lastError = $e->getMessage();
                error_log('[BucketFiles] SFTP download failed for ' . $cleanKey . ': ' . self::$lastError);
            }
            if (!$allowS3Fallback) {
                return false;
            }
        }

        $tmp = $target . '.part-' . bin2hex(random_bytes(8));
        $fh = @fopen($tmp, 'xb');
        if (!$fh) {
            return false;
        }
        $ch = self::curl('GET', $cleanKey);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => false, CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 300]);
        curl_exec($ch);
        $ok = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        fclose($fh);
        if (!$ok || !@rename($tmp, $target)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    private static function createSftpDriver(): SftpArchiveDriver
    {
        if (self::$sftpFactory !== null) {
            return (self::$sftpFactory)();
        }
        return SftpArchiveDriver::fromSettings();
    }

    /**
     * Resolves backend scheme and stripped key for a storage reference or unprefixed key.
     *
     * @return array{0: string, 1: string, 2: bool} [scheme ('s3'|'sftp'), key, allowS3Fallback]
     */
    private static function resolveTarget(string $keyOrRef): array
    {
        if (str_starts_with($keyOrRef, self::SFTP_PREFIX)) {
            return ['sftp', substr($keyOrRef, strlen(self::SFTP_PREFIX)), false];
        }
        if (str_starts_with($keyOrRef, self::PREFIX)) {
            return ['s3', substr($keyOrRef, strlen(self::PREFIX)), false];
        }
        // Unprefixed legacy calls (e.g., api/fax_download.php passing BucketFiles::keyIn()):
        // dispatch to SFTP when that namespace routes to SFTP, falling back to S3 if configured.
        if (str_starts_with($keyOrRef, 'faxes/') && getSystemSetting('faxes_storage', 'local') === 'sftp') {
            return ['sftp', $keyOrRef, self::bucketInUse()];
        }
        if (str_starts_with($keyOrRef, 'recordings/') && getSystemSetting('recordings_storage', 'local') === 'sftp') {
            return ['sftp', $keyOrRef, self::bucketInUse()];
        }
        return ['s3', $keyOrRef, false];
    }
}
