<?php

declare(strict_types=1);

/**
 * Managed SFTP archive driver backed by ephemeral rclone configurations.
 *
 * Security invariants:
 * - Zero shell interpolation: always executes rclone via proc_open() arg arrays.
 * - Pinned host keys: requires valid OpenSSH known_hosts lines (no auto-trust).
 * - Ephemeral credentials: password obscured via rclone stdin; SSH key,
 *   known_hosts, and rclone.conf live in a 0700 temp directory with 0600 modes
 *   and are wiped in finally blocks.
 * - Atomic verified uploads: copyto <key>.partial-<hex> -> moveto <key> ->
 *   rclone size --json byte-size verification, bounded to 1..5 retries.
 */
final class SftpArchiveDriver
{
    public const REMOTE_NAME = 'aipbx_sftp';
    public const MIN_RETRIES = 1;
    public const MAX_RETRIES = 5;
    public const DEFAULT_RETRIES = 3;

    private const KNOWN_HOSTS_REGEX = '/^[^\s#]+\s+(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521))\s+[A-Za-z0-9+\/=]+(?:\s+[^\r\n]*)?$/';
    private const HOST_REGEX = '/^(?:\[[0-9a-fA-F:]+\]|[A-Za-z0-9.-]+)$/';
    private const USER_REGEX = '/^[A-Za-z0-9_@.+-]{1,128}$/';

    private array $config;

    /** @var callable|null */
    private $runner;

    private string $lastError = '';

    /**
     * @param array         $config Validated or raw SFTP configuration
     * @param callable|null $runner Optional command runner for unit testing:
     *                              fn(array $cmd, ?string $stdin = null, ?callable $onStdout = null): array{exitCode:int, stdout:string, stderr:string}
     */
    public function __construct(array $config, ?callable $runner = null)
    {
        $this->config = self::validateConfig($config);
        $this->runner = $runner;
    }

    public static function isConfigured(?array $settings = null): bool
    {
        $get = static fn(string $key): string => $settings !== null
            ? (string)($settings[$key] ?? '')
            : (string)getSystemSetting($key, '');

        $host = trim($get('archive_sftp_host'));
        $user = trim($get('archive_sftp_user'));
        $knownHosts = trim($get('archive_sftp_known_hosts'));
        if ($host === '' || $user === '' || $knownHosts === '') {
            return false;
        }

        $passEnc = $get('archive_sftp_password');
        $keyEnc = $get('archive_sftp_key');
        return $passEnc !== '' || $keyEnc !== '';
    }

    public static function fromSettings(?callable $runner = null): self
    {
        $password = SecretBox::decrypt((string)getSystemSetting('archive_sftp_password', ''));
        $key = SecretBox::decrypt((string)getSystemSetting('archive_sftp_key', ''));

        $config = [
            'host' => (string)getSystemSetting('archive_sftp_host', ''),
            'port' => (string)getSystemSetting('archive_sftp_port', '22'),
            'user' => (string)getSystemSetting('archive_sftp_user', ''),
            'password' => $password,
            'key' => $key,
            'known_hosts' => (string)getSystemSetting('archive_sftp_known_hosts', ''),
            'base_path' => (string)getSystemSetting('archive_sftp_base_path', ''),
            'retries' => (string)getSystemSetting('archive_sftp_retries', (string)self::DEFAULT_RETRIES),
        ];

        try {
            return new self($config, $runner);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Managed SFTP archive is not configured properly: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Validates and normalizes SFTP archive destination settings.
     *
     * @throws InvalidArgumentException
     */
    public static function validateConfig(array $raw): array
    {
        $host = trim((string)($raw['host'] ?? ''));
        if ($host === '' || strlen($host) > 255 || preg_match('/[\x00-\x1F\x7F]/', $host)) {
            throw new InvalidArgumentException('Enter a valid SFTP host name or IP address.');
        }
        if (!preg_match(self::HOST_REGEX, $host)) {
            throw new InvalidArgumentException('SFTP host contains unsupported characters.');
        }
        if (str_starts_with($host, '[') && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw new InvalidArgumentException('Enter a valid bracketed IPv6 SFTP host.');
        }
        if (self::isRestrictedHost($host)) {
            throw new InvalidArgumentException('SFTP host address is not allowed.');
        }

        $portRaw = trim((string)($raw['port'] ?? '22'));
        if ($portRaw === '') {
            $portRaw = '22';
        }
        if (!ctype_digit($portRaw) || (int)$portRaw < 1 || (int)$portRaw > 65535) {
            throw new InvalidArgumentException('SFTP port must be between 1 and 65535.');
        }
        $port = (int)$portRaw;

        $user = trim((string)($raw['user'] ?? ''));
        if (!preg_match(self::USER_REGEX, $user)) {
            throw new InvalidArgumentException('Enter a valid SFTP username.');
        }

        $basePath = self::normalizeBasePath((string)($raw['base_path'] ?? ''));
        $knownHosts = self::normalizeKnownHosts((string)($raw['known_hosts'] ?? ''));

        $password = (string)($raw['password'] ?? '');
        if (strlen($password) > 4096 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            throw new InvalidArgumentException('SFTP password must be a single line without control characters.');
        }

        $key = trim(str_replace("\r\n", "\n", (string)($raw['key'] ?? '')));
        if (str_contains($key, "\r") || str_contains($key, "\0") || strlen($key) > 16384) {
            throw new InvalidArgumentException('SFTP private key format is invalid.');
        }
        if ($key !== '' && (!str_contains($key, '-----BEGIN ') || !str_contains($key, '-----END '))) {
            throw new InvalidArgumentException('SFTP private key must be in PEM or OpenSSH format.');
        }

        if ($password === '' && $key === '') {
            throw new InvalidArgumentException('Provide an SFTP password, an SSH private key, or both.');
        }

        $retriesRaw = trim((string)($raw['retries'] ?? (string)self::DEFAULT_RETRIES));
        if ($retriesRaw === '') {
            $retriesRaw = (string)self::DEFAULT_RETRIES;
        }
        if (!ctype_digit($retriesRaw) || (int)$retriesRaw < self::MIN_RETRIES || (int)$retriesRaw > self::MAX_RETRIES) {
            throw new InvalidArgumentException('SFTP upload retries must be between 1 and 5.');
        }
        $retries = (int)$retriesRaw;

        return [
            'host' => $host,
            'port' => $port,
            'user' => $user,
            'password' => $password,
            'key' => $key,
            'known_hosts' => $knownHosts,
            'base_path' => $basePath,
            'retries' => $retries,
        ];
    }

    /**
     * Normalizes an SFTP base path while blocking directory traversal and control bytes.
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeBasePath(string $raw): string
    {
        $path = trim($raw);
        if ($path === '') {
            return '';
        }
        if (strlen($path) > 512 || str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new InvalidArgumentException('SFTP base path contains invalid characters.');
        }

        $isAbsolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..' || str_contains($segment, ':')) {
                throw new InvalidArgumentException('SFTP base path cannot contain traversal segments.');
            }
            $parts[] = $segment;
        }

        $clean = implode('/', $parts);
        if ($isAbsolute) {
            return $clean === '' ? '/' : '/' . $clean;
        }
        return $clean;
    }

    /**
     * Validates pinned OpenSSH known_hosts lines.
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeKnownHosts(string $raw): string
    {
        $normalized = str_replace("\r\n", "\n", $raw);
        if (str_contains($normalized, "\r") || str_contains($normalized, "\0") || strlen($normalized) > 16384) {
            throw new InvalidArgumentException('Pinned SSH known_hosts entry contains invalid characters.');
        }

        $lines = [];
        foreach (explode("\n", $normalized) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (!preg_match(self::KNOWN_HOSTS_REGEX, $trimmed)) {
                throw new InvalidArgumentException(
                    'Pinned known_hosts lines must match "<host> <ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp*> <base64-key>".'
                );
            }
            $lines[] = $trimmed;
        }

        if ($lines === []) {
            throw new InvalidArgumentException('Enter at least one pinned SSH server host key in known_hosts format.');
        }

        return implode("\n", $lines);
    }

    /**
     * Validates a relative storage key (e.g. "recordings/2026/12/09/call.mp3").
     *
     * @throws InvalidArgumentException
     */
    public static function validateRemoteKey(string $key): string
    {
        if ($key === '' || strlen($key) > 512 || str_starts_with($key, '/') || str_contains($key, '\\')) {
            throw new InvalidArgumentException('Invalid SFTP archive object key.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $key)) {
            throw new InvalidArgumentException('SFTP archive object key contains control characters.');
        }

        $segments = explode('/', $key);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, ':')) {
                throw new InvalidArgumentException('SFTP archive object key contains invalid path segments.');
            }
        }

        return $key;
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function remoteLocation(string $key): string
    {
        $cleanKey = self::validateRemoteKey($key);
        $base = $this->config['base_path'];
        if ($base === '') {
            return self::REMOTE_NAME . ':' . $cleanKey;
        }
        if ($base === '/') {
            return self::REMOTE_NAME . ':/' . $cleanKey;
        }
        return self::REMOTE_NAME . ':' . $base . '/' . $cleanKey;
    }

    /**
     * Builds the INI section contents for the ephemeral rclone.conf.
     */
    public static function buildRcloneConfig(
        array $config,
        string $knownHostsPath,
        ?string $keyFilePath = null,
        ?string $obscuredPassword = null
    ): string {
        $lines = [
            '[' . self::REMOTE_NAME . ']',
            'type = sftp',
            'host = ' . trim((string)$config['host'], '[]'),
            'port = ' . (int)$config['port'],
            'user = ' . (string)$config['user'],
            'known_hosts_file = ' . $knownHostsPath,
            'disable_hashcheck = true',
            'shell_type = none',
        ];
        if ($obscuredPassword !== null && $obscuredPassword !== '') {
            $lines[] = 'pass = ' . $obscuredPassword;
        }
        if ($keyFilePath !== null && $keyFilePath !== '') {
            $lines[] = 'key_file = ' . $keyFilePath;
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Parses `rclone size --json` output into ['count' => int, 'bytes' => int].
     *
     * @throws RuntimeException
     */
    public static function parseRcloneSizeJson(string $stdout): array
    {
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded) || !array_key_exists('count', $decoded) || !array_key_exists('bytes', $decoded)) {
            throw new RuntimeException('Unexpected output from rclone size --json');
        }
        return [
            'count' => (int)$decoded['count'],
            'bytes' => (int)$decoded['bytes'],
        ];
    }

    /**
     * Atomically uploads $localPath to $key with bounded retries and verifies remote byte size.
     *
     * Never deletes $localPath. Throws RuntimeException if all attempts fail.
     */
    public function upload(string $localPath, string $key): void
    {
        $this->lastError = '';
        if (!is_file($localPath) || !is_readable($localPath)) {
            throw new RuntimeException('Local file is missing or unreadable: ' . $localPath);
        }
        $expectedBytes = filesize($localPath);
        if ($expectedBytes === false) {
            throw new RuntimeException('Unable to read local file size: ' . $localPath);
        }

        $cleanKey = self::validateRemoteKey($key);
        $maxAttempts = max(self::MIN_RETRIES, min(self::MAX_RETRIES, (int)$this->config['retries']));

        $this->withEphemeralConfig(function (string $configPath) use ($localPath, $cleanKey, $expectedBytes, $maxAttempts): void {
            $remoteFinal = $this->remoteLocation($cleanKey);
            $lastFailure = 'Unknown SFTP upload error';

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                $partialKey = $cleanKey . '.partial-' . bin2hex(random_bytes(6));
                $remotePartial = $this->remoteLocation($partialKey);

                try {
                    $this->runRcloneOrThrow($configPath, ['copyto', $localPath, $remotePartial], 300);
                    $this->runRcloneOrThrow($configPath, ['moveto', $remotePartial, $remoteFinal], 60);

                    $sizeResult = $this->runRcloneOrThrow($configPath, ['size', '--json', $remoteFinal], 30);
                    $sizeInfo = self::parseRcloneSizeJson($sizeResult['stdout']);

                    if ($sizeInfo['count'] < 1 || $sizeInfo['bytes'] !== $expectedBytes) {
                        $this->bestEffortDelete($configPath, $remoteFinal);
                        throw new RuntimeException(sprintf(
                            'Remote byte-size verification mismatch (expected %d bytes, got %d bytes across %d objects)',
                            $expectedBytes,
                            $sizeInfo['bytes'],
                            $sizeInfo['count']
                        ));
                    }

                    return;
                } catch (Throwable $e) {
                    $this->bestEffortDelete($configPath, $remotePartial);
                    $lastFailure = $e->getMessage();
                    error_log(sprintf(
                        '[SftpArchiveDriver] Upload attempt %d/%d failed for %s: %s',
                        $attempt,
                        $maxAttempts,
                        $cleanKey,
                        $lastFailure
                    ));
                }
            }

            $this->lastError = sprintf('SFTP upload failed after %d attempt(s): %s', $maxAttempts, $lastFailure);
            throw new RuntimeException($this->lastError);
        });
    }

    /**
     * Downloads $key into $localTarget atomically via a .part temp file.
     */
    public function get(string $key, string $localTarget): bool
    {
        $this->lastError = '';
        $cleanKey = self::validateRemoteKey($key);

        $dir = dirname($localTarget);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            $this->lastError = 'Unable to create local target directory';
            return false;
        }

        $tmp = $localTarget . '.part-' . bin2hex(random_bytes(6));
        try {
            $this->withEphemeralConfig(function (string $configPath) use ($cleanKey, $tmp): void {
                $remote = $this->remoteLocation($cleanKey);
                $sizeRes = $this->runRcloneOrThrow($configPath, ['size', '--json', $remote], 30);
                $sizeInfo = self::parseRcloneSizeJson($sizeRes['stdout']);
                if ($sizeInfo['count'] < 1) {
                    throw new RuntimeException('Remote SFTP object does not exist');
                }

                $this->runRcloneOrThrow($configPath, ['copyto', $remote, $tmp], 300);
                if (!is_file($tmp) || filesize($tmp) !== $sizeInfo['bytes']) {
                    throw new RuntimeException('Downloaded SFTP object failed byte-size check');
                }
            });

            if (!@rename($tmp, $localTarget)) {
                @unlink($tmp);
                $this->lastError = 'Failed to move downloaded SFTP file into place';
                return false;
            }
            return true;
        } catch (Throwable $e) {
            @unlink($tmp);
            $this->lastError = $e->getMessage();
            error_log('[SftpArchiveDriver] get() failed for ' . $cleanKey . ': ' . $this->lastError);
            return false;
        }
    }

    /**
     * Streams $key to HTTP output using rclone cat, emitting $headers only after remote existence is verified.
     */
    public function passthru(string $key, array $headers): bool
    {
        $this->lastError = '';
        $cleanKey = self::validateRemoteKey($key);

        try {
            return $this->withEphemeralConfig(function (string $configPath) use ($cleanKey, $headers): bool {
                $remote = $this->remoteLocation($cleanKey);
                $sizeRes = $this->runRcloneOrThrow($configPath, ['size', '--json', $remote], 30);
                $sizeInfo = self::parseRcloneSizeJson($sizeRes['stdout']);
                if ($sizeInfo['count'] < 1) {
                    return false;
                }

                $headers['Content-Length'] = (string)$sizeInfo['bytes'];
                $headersSent = false;
                $emitHeaders = static function () use (&$headersSent, $headers): void {
                    if ($headersSent) {
                        return;
                    }
                    foreach ($headers as $k => $v) {
                        if (!headers_sent()) {
                            header($k . ': ' . $v);
                        }
                    }
                    $headersSent = true;
                };

                $cmd = $this->buildRcloneCommand($configPath, ['cat', $remote]);
                $res = $this->execProcess($cmd, null, 300, static function (string $chunk) use ($emitHeaders): void {
                    $emitHeaders();
                    echo $chunk;
                });

                if ($res['exitCode'] !== 0) {
                    if (!$headersSent) {
                        throw new RuntimeException(self::summarizeStderr($res['stderr'], 'rclone cat failed'));
                    }
                    error_log('[SftpArchiveDriver] Streaming interrupted for ' . $cleanKey . ': ' . $res['stderr']);
                    return false;
                }

                if ($sizeInfo['bytes'] === 0) {
                    $emitHeaders();
                }

                return $headersSent;
            });
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            error_log('[SftpArchiveDriver] passthru() failed for ' . $cleanKey . ': ' . $this->lastError);
            return false;
        }
    }

    /**
     * Deletes a remote object cleanly.
     */
    public function delete(string $key): bool
    {
        $this->lastError = '';
        $cleanKey = self::validateRemoteKey($key);

        try {
            $this->withEphemeralConfig(function (string $configPath) use ($cleanKey): void {
                $remote = $this->remoteLocation($cleanKey);
                $this->runRcloneOrThrow($configPath, ['deletefile', $remote], 30);
            });
            return true;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            error_log('[SftpArchiveDriver] delete() failed for ' . $cleanKey . ': ' . $this->lastError);
            return false;
        }
    }

    /**
     * Performs a round-trip write, size verification, and delete probe against the remote SFTP destination.
     */
    public function testConnection(): array
    {
        $probeKey = '.aipbx-probe-' . bin2hex(random_bytes(6)) . '.txt';
        $payload = 'aipbx-sftp-probe-' . bin2hex(random_bytes(8));

        $tmpLocal = tempnam(sys_get_temp_dir(), 'aipbx-sftp-probe-');
        if ($tmpLocal === false) {
            throw new RuntimeException('Unable to create temporary local probe file');
        }

        try {
            if (file_put_contents($tmpLocal, $payload) === false) {
                throw new RuntimeException('Unable to write temporary local probe file');
            }
            $this->upload($tmpLocal, $probeKey);
            if (!$this->delete($probeKey)) {
                throw new RuntimeException('Probe uploaded and verified, but remote cleanup failed: ' . $this->lastError);
            }
        } catch (Throwable $e) {
            // Attempt remote cleanup in case upload succeeded before verification/cleanup raised.
            try {
                $this->delete($probeKey);
            } catch (Throwable $ignored) {
            }
            @unlink($tmpLocal);
            throw $e;
        }

        @unlink($tmpLocal);

        return [
            'ok' => true,
            'host' => $this->config['host'],
            'port' => $this->config['port'],
            'base_path' => $this->config['base_path'],
            'bytes' => strlen($payload),
        ];
    }

    private function withEphemeralConfig(callable $fn)
    {
        if ($this->runner === null) {
            self::assertHostResolvesSafely((string)$this->config['host']);
        }
        $workDir = sys_get_temp_dir() . '/aipbx-sftp-' . bin2hex(random_bytes(8));
        if (!@mkdir($workDir, 0700, true)) {
            throw new RuntimeException('Unable to create ephemeral SFTP work directory');
        }
        @chmod($workDir, 0700);

        $createdFiles = [];
        try {
            $knownHostsFile = $workDir . '/known_hosts';
            $this->writeSecretFile($knownHostsFile, $this->config['known_hosts'] . "\n");
            $createdFiles[] = $knownHostsFile;

            $keyFile = null;
            if ($this->config['key'] !== '') {
                $keyFile = $workDir . '/id_sftp';
                $this->writeSecretFile($keyFile, $this->config['key'] . "\n");
                $createdFiles[] = $keyFile;
            }

            $obscuredPass = null;
            if ($this->config['password'] !== '') {
                $obscureRes = $this->execProcess(
                    [$this->rcloneBinary(), 'obscure', '-'],
                    $this->config['password'],
                    15,
                    null,
                    $workDir
                );
                if ($obscureRes['exitCode'] !== 0) {
                    throw new RuntimeException('Failed to obscure SFTP password via rclone: ' . self::summarizeStderr($obscureRes['stderr'], 'rclone obscure failed'));
                }
                $obscuredPass = trim($obscureRes['stdout']);
                if ($obscuredPass === '' || preg_match('/[\r\n\0]/', $obscuredPass)) {
                    throw new RuntimeException('Unexpected output from rclone obscure');
                }
            }

            $configFile = $workDir . '/rclone.conf';
            $configBody = self::buildRcloneConfig($this->config, $knownHostsFile, $keyFile, $obscuredPass);
            $this->writeSecretFile($configFile, $configBody);
            $createdFiles[] = $configFile;

            return $fn($configFile);
        } finally {
            foreach ($createdFiles as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($workDir);
        }
    }

    private function writeSecretFile(string $path, string $content): void
    {
        $oldUmask = umask(0077);
        try {
            if (@file_put_contents($path, $content) === false) {
                throw new RuntimeException('Failed to write ephemeral SFTP credential file');
            }
            @chmod($path, 0600);
        } finally {
            umask($oldUmask);
        }
    }

    private function buildRcloneCommand(string $configPath, array $subArgs): array
    {
        return array_merge(
            [
                $this->rcloneBinary(),
                '--config',
                $configPath,
                '--ask-password=false',
                '--contimeout',
                '8s',
                '--timeout',
                '30s',
                '--retries',
                '1',
                '--low-level-retries',
                '1',
            ],
            $subArgs
        );
    }

    private function runRcloneOrThrow(string $configPath, array $subArgs, int $timeoutSec): array
    {
        $res = $this->execProcess($this->buildRcloneCommand($configPath, $subArgs), null, $timeoutSec);
        if ($res['exitCode'] !== 0) {
            throw new RuntimeException(self::summarizeStderr($res['stderr'], 'rclone ' . ($subArgs[0] ?? 'command') . ' failed'));
        }
        return $res;
    }

    private function bestEffortDelete(string $configPath, string $remoteTarget): void
    {
        try {
            $this->execProcess($this->buildRcloneCommand($configPath, ['deletefile', $remoteTarget]), null, 15);
        } catch (Throwable $ignored) {
        }
    }

    private function execProcess(
        array $cmd,
        ?string $stdin = null,
        int $timeoutSec = 60,
        ?callable $onStdout = null,
        ?string $homeDir = null
    ): array {
        if ($this->runner !== null) {
            $result = ($this->runner)($cmd, $stdin, $onStdout);
            return [
                'exitCode' => (int)($result['exitCode'] ?? 1),
                'stdout' => (string)($result['stdout'] ?? ''),
                'stderr' => (string)($result['stderr'] ?? ''),
            ];
        }

        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open() is unavailable to run rclone');
        }

        $env = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'RCLONE_ASK_PASSWORD' => 'false',
        ];
        if ($homeDir !== null) {
            $env['HOME'] = $homeDir;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $proc = @proc_open($cmd, $descriptors, $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Unable to launch rclone process');
        }

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(1, $timeoutSec);
        $exitCode = -1;

        try {
            if ($stdin !== null && $stdin !== '') {
                $written = 0;
                $len = strlen($stdin);
                while ($written < $len) {
                    $chunk = @fwrite($pipes[0], substr($stdin, $written));
                    if ($chunk === false || $chunk === 0) {
                        break;
                    }
                    $written += $chunk;
                }
            }
            @fclose($pipes[0]);
            unset($pipes[0]);

            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $openPipes = [$pipes[1], $pipes[2]];
            while ($openPipes !== []) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    @proc_terminate($proc, 9);
                    throw new RuntimeException('rclone command timed out after ' . $timeoutSec . 's');
                }

                $read = $openPipes;
                $write = null;
                $except = null;
                $sec = (int)$remaining;
                $usec = (int)(($remaining - $sec) * 1000000);
                $ready = @stream_select($read, $write, $except, min(1, max(0, $sec)), $sec > 0 ? 0 : $usec);
                if ($ready === false) {
                    break;
                }

                foreach ($read as $stream) {
                    $chunk = @fread($stream, 65536);
                    if ($chunk === false || ($chunk === '' && feof($stream))) {
                        $idx = array_search($stream, $openPipes, true);
                        if ($idx !== false) {
                            unset($openPipes[$idx]);
                        }
                        @fclose($stream);
                        continue;
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        if ($onStdout !== null) {
                            $onStdout($chunk);
                        } else {
                            $stdout .= $chunk;
                        }
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }

            $exitCode = proc_close($proc);
            $proc = null;
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            if (is_resource($proc)) {
                @proc_terminate($proc, 9);
                @proc_close($proc);
            }
        }

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    private function rcloneBinary(): string
    {
        return is_executable('/usr/bin/rclone') ? '/usr/bin/rclone' : 'rclone';
    }

    public static function isRestrictedHost(string $host): bool
    {
        $bare = rtrim(strtolower(trim(trim($host), '[]')), '.');
        if ($bare === '') {
            return true;
        }
        if (in_array($bare, ['localhost', 'localhost.localdomain', 'metadata.google.internal', 'metadata.goog', 'instance-data'], true)
            || str_ends_with($bare, '.localhost')
            || str_ends_with($bare, '.localdomain')) {
            return true;
        }
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return self::isRestrictedIp($bare);
        }
        // 0x7f000001 and the like: no address for PHP's resolvers, 127.0.0.1 for ssh.
        require_once dirname(__DIR__) . '/core/ProxyTrust.php';
        return ProxyTrust::isNonCanonicalIpv4($bare);
    }

    public static function isRestrictedIp(string $ip): bool
    {
        $bin = @inet_pton(trim($ip, '[]'));
        if ($bin === false) {
            return true;
        }
        if (strlen($bin) === 16 && substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $bin = substr($bin, 12, 4);
        }
        if (strlen($bin) === 4) {
            $n = unpack('N', $bin)[1];
            return ($n & 0xFF000000) === 0x00000000
                || ($n & 0xFF000000) === 0x7F000000
                || ($n & 0xFFC00000) === 0x64400000
                || ($n & 0xFFFF0000) === 0xA9FE0000
                || ($n & 0xF0000000) === 0xE0000000
                || ($n & 0xF0000000) === 0xF0000000;
        }
        if ($bin === str_repeat("\x00", 16) || $bin === str_repeat("\x00", 15) . "\x01") {
            return true;
        }
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        if (($b0 === 0xFE && ($b1 & 0xC0) === 0x80) || $b0 === 0xFF || substr($bin, 0, 4) === "\xfd\x00\x0e\xc2") {
            return true;
        }
        return false;
    }

    private static function assertHostResolvesSafely(string $host): void
    {
        if (self::isRestrictedHost($host)) {
            throw new RuntimeException('SFTP host address is not allowed.');
        }
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return;
        }
        $ips = [];
        $records = @dns_get_record($bare, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                $addr = $rec['ip'] ?? $rec['ipv6'] ?? null;
                if (is_string($addr) && $addr !== '') {
                    $ips[] = $addr;
                }
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($bare);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }
        // A name with no address here is not checked, so it is not connected to either.
        if ($ips === []) {
            throw new RuntimeException('SFTP host name does not resolve.');
        }
        foreach ($ips as $addr) {
            if (self::isRestrictedIp($addr)) {
                throw new RuntimeException('SFTP host resolves to a restricted address.');
            }
        }
    }

    private static function summarizeStderr(string $stderr, string $fallback): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $stderr) ?? '');
        if ($clean === '') {
            return $fallback;
        }
        $clean = preg_replace('#/(?:tmp|var|etc|home|root|usr|mnt|srv)[^\s:\'",)]*#', '<path>', $clean) ?? $clean;
        return substr($clean, 0, 320);
    }
}
