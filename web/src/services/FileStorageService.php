<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../secret_box.php';
require_once __DIR__ . '/../core/PortalSecrets.php';

/**
 * Admin → File storage: where the chat service keeps chat attachments,
 * thumbnails and group pictures (roadmap item 3).
 *
 * "local" (the default) is the server's disk, /var/lib/aipbx/chat_files.
 * "s3" is an S3-compatible bucket (AWS S3, MinIO, Wasabi, Backblaze B2 …).
 * The settings live in sys_settings (storage_*), the secret key encrypted
 * with SecretBox; the chat service reads them every few seconds
 * (chat/storage.go), so no restart is needed. Downloads keep going through
 * /chat/media with the same access check.
 *
 * The connection test and the one-time move of the existing files run in the
 * chat service, through its internal endpoints (chat/storage_admin.go).
 */
class FileStorageService
{
    public const BACKENDS = ['local', 's3'];
    public const ARCHIVE_TARGETS = ['local', 's3', 'sftp'];
    public const VOICEMAIL_TARGETS = ['s3', 'sftp'];

    /** sys_settings keys and their defaults. */
    public const DEFAULTS = [
        'storage_backend' => 'local',
        'storage_s3_endpoint' => '',
        'storage_s3_region' => 'us-east-1',
        'storage_s3_bucket' => '',
        'storage_s3_prefix' => '',
        'storage_s3_access_key' => '',
        'storage_s3_secret_key' => '',
        'storage_s3_path_style' => '1',
        // Call recordings storage backend ('local', 's3', or 'sftp').
        'recordings_storage' => 'local',
        // Faxes storage backend ('local', 's3', or 'sftp').
        'faxes_storage' => 'local',
        // Heard voicemail older than this many days is archived (0 = never).
        'voicemail_archive_days' => '0',
        // Destination for aged voicemail archive ('s3' or 'sftp').
        'voicemail_archive_target' => 's3',
        // Managed SFTP archive destination settings.
        'archive_sftp_host' => '',
        'archive_sftp_port' => '22',
        'archive_sftp_user' => '',
        'archive_sftp_password' => '',
        'archive_sftp_key' => '',
        'archive_sftp_known_hosts' => '',
        'archive_sftp_base_path' => '',
        'archive_sftp_retries' => '3',
    ];

    /** @return array<string, string> stored values (the secret still encrypted) */
    public static function settings(): array
    {
        $out = self::DEFAULTS;
        $keys = array_keys(self::DEFAULTS);
        $stmt = getDB()->prepare('SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
        $stmt->execute($keys);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
            $out[$k] = (string) $v;
        }
        return $out;
    }

    /** What the page shows for the stored secret ("••••1234", or ''). */
    public static function maskedSecret(array $settings): string
    {
        return SecretBox::mask(SecretBox::decrypt($settings['storage_s3_secret_key'] ?? ''));
    }

    /**
     * Masked indicators for stored SFTP password and SSH private key.
     *
     * @return array{password: string, key: string, key_configured: bool}
     */
    public static function maskedSftpSecrets(array $settings): array
    {
        $password = SecretBox::decrypt($settings['archive_sftp_password'] ?? '');
        $key = SecretBox::decrypt($settings['archive_sftp_key'] ?? '');
        return [
            'password' => SecretBox::mask($password),
            'key' => $key !== '' ? '••••' : '',
            'key_configured' => $key !== '',
        ];
    }

    public static function sftpConfigured(?array $settings = null): bool
    {
        return SftpArchiveDriver::isConfigured($settings);
    }

    /**
     * Checks the form. An empty secret keeps the stored one.
     *
     * @return array<string, string> the values to store, the secret in plain text
     */
    public static function validate(array $data, string $storedSecretPlain): array
    {
        $backend = (string) ($data['storage_backend'] ?? 'local');
        if (!in_array($backend, self::BACKENDS, true)) {
            throw new \Exception(t('storage.err_backend'));
        }
        $recRaw = (string) ($data['recordings_storage'] ?? '');
        $faxRaw = (string) ($data['faxes_storage'] ?? '');
        $vmTarget = (string) ($data['voicemail_archive_target'] ?? 's3');

        $v = [
            'storage_backend' => $backend,
            'recordings_storage' => $recRaw === 'sftp'
                ? 'sftp'
                : ($backend === 's3' && !empty($data['recordings_storage']) ? 's3' : 'local'),
            'faxes_storage' => $faxRaw === 'sftp'
                ? 'sftp'
                : ($backend === 's3' && !empty($data['faxes_storage']) ? 's3' : 'local'),
            'voicemail_archive_days' => ($backend === 's3' || $vmTarget === 'sftp')
                ? (string) max(0, min(3650, (int) ($data['voicemail_archive_days'] ?? 0)))
                : '0',
        ];
        if ($backend === 'local') {
            return $v;
        }

        $endpoint = rtrim(trim((string) ($data['storage_s3_endpoint'] ?? '')), '/');
        if ($endpoint !== '' && !self::validEndpoint($endpoint)) {
            throw new \Exception(t('storage.err_endpoint'));
        }
        $region = strtolower(trim((string) ($data['storage_s3_region'] ?? '')));
        if ($region === '') {
            $region = 'us-east-1';
        }
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $region)) {
            throw new \Exception(t('storage.err_region'));
        }
        $bucket = trim((string) ($data['storage_s3_bucket'] ?? ''));
        if (!self::validBucket($bucket)) {
            throw new \Exception(t('storage.err_bucket'));
        }
        $prefix = trim(trim((string) ($data['storage_s3_prefix'] ?? '')), '/');
        if ($prefix !== '' && (!preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $prefix) || str_contains($prefix, '..') || str_contains($prefix, '//'))) {
            throw new \Exception(t('storage.err_prefix'));
        }
        $access = trim((string) ($data['storage_s3_access_key'] ?? ''));
        if (!preg_match('#^[A-Za-z0-9/+=._-]{3,128}$#', $access)) {
            throw new \Exception(t('storage.err_access_key'));
        }
        $secret = (string) ($data['storage_s3_secret_key'] ?? '');
        if ($secret === '') {
            $secret = $storedSecretPlain;
        }
        if ($secret === '' || strlen($secret) > 256 || preg_match('/[\x00-\x1f\x7f]/', $secret)) {
            throw new \Exception(t('storage.err_secret_key'));
        }

        return $v + [
            'storage_s3_endpoint' => $endpoint,
            'storage_s3_region' => $region,
            'storage_s3_bucket' => $bucket,
            'storage_s3_prefix' => $prefix,
            'storage_s3_access_key' => $access,
            'storage_s3_secret_key' => $secret,
            'storage_s3_path_style' => !empty($data['storage_s3_path_style']) ? '1' : '0',
        ];
    }

    /** http(s)://host[:port] with no path, query, credentials, or loopback/link-local/IMDS targets. */
    public static function validEndpoint(string $url): bool
    {
        $p = parse_url($url);
        if ($p === false || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
            return false;
        }
        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || (($p['path'] ?? '') !== '' && $p['path'] !== '/')) {
            return false;
        }
        if (!preg_match('/^[A-Za-z0-9.-]+$|^\[[0-9A-Fa-f:.]+\]$/D', $p['host'])) {
            return false;
        }
        return !self::isRestrictedStorageHost($p['host']);
    }

    /**
     * Blocks loopback, unspecified, link-local / cloud metadata (IMDS), CGNAT,
     * multicast, reserved ranges, and localhost aliases while permitting LAN RFC 1918 hosts.
     */
    public static function isRestrictedStorageHost(string $host): bool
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
            return self::isRestrictedStorageIp($bare);
        }
        return false;
    }

    public static function isRestrictedStorageIp(string $ip): bool
    {
        $bin = @inet_pton(trim($ip, '[]'));
        if ($bin === false) {
            return true;
        }
        // Unmap IPv4-mapped IPv6 (::ffff:a.b.c.d) before checking IPv4 ranges.
        if (strlen($bin) === 16 && substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $bin = substr($bin, 12, 4);
        }
        if (strlen($bin) === 4) {
            $n = unpack('N', $bin)[1];
            return ($n & 0xFF000000) === 0x00000000   // 0.0.0.0/8
                || ($n & 0xFF000000) === 0x7F000000   // 127.0.0.0/8
                || ($n & 0xFFC00000) === 0x64400000   // 100.64.0.0/10 (CGNAT / Alibaba IMDS)
                || ($n & 0xFFFF0000) === 0xA9FE0000   // 169.254.0.0/16 (link-local / cloud IMDS)
                || ($n & 0xF0000000) === 0xE0000000   // 224.0.0.0/4 (multicast)
                || ($n & 0xF0000000) === 0xF0000000;  // 240.0.0.0/4 (reserved / broadcast)
        }
        if ($bin === str_repeat("\x00", 16) || $bin === str_repeat("\x00", 15) . "\x01") {
            return true; // :: or ::1
        }
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
            return true; // fe80::/10 link-local
        }
        if ($b0 === 0xFF) {
            return true; // ff00::/8 multicast
        }
        if (substr($bin, 0, 4) === "\xfd\x00\x0e\xc2") {
            return true; // fd00:ec2::/32 AWS IPv6 IMDS
        }
        return false;
    }

    /** S3 bucket naming rules: 3–63 of a-z 0-9 . -, starting and ending with a letter or digit. */
    public static function validBucket(string $bucket): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket)
            && !str_contains($bucket, '..')
            && !filter_var($bucket, FILTER_VALIDATE_IP);
    }

    /** The JSON the chat service's connection test takes. */
    public static function testPayload(array $v): array
    {
        return [
            'endpoint' => $v['storage_s3_endpoint'],
            'region' => $v['storage_s3_region'],
            'bucket' => $v['storage_s3_bucket'],
            'prefix' => $v['storage_s3_prefix'],
            'access_key' => $v['storage_s3_access_key'],
            'secret_key' => $v['storage_s3_secret_key'],
            'path_style' => $v['storage_s3_path_style'] === '1',
        ];
    }

    public static function save(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $stored = self::settings();
            $v = self::validate($data, SecretBox::decrypt($stored['storage_s3_secret_key']));
            // Preserve SFTP archive assignments configured in the SFTP card when the S3 card is saved without changing them.
            if (($stored['recordings_storage'] ?? 'local') === 'sftp' && empty($data['recordings_storage'])) {
                $v['recordings_storage'] = 'sftp';
            }
            if (($stored['faxes_storage'] ?? 'local') === 'sftp' && empty($data['faxes_storage'])) {
                $v['faxes_storage'] = 'sftp';
            }
            if ($v['storage_backend'] === 'local' && ($stored['voicemail_archive_target'] ?? 's3') === 'sftp') {
                $v['voicemail_archive_days'] = (string) max(0, min(3650, (int) ($stored['voicemail_archive_days'] ?? '0')));
            }
            if ($v['storage_backend'] === 's3') {
                // Never switch to a bucket the PBX cannot write to: chat uploads would fail.
                $res = self::callChat('POST', 'test', self::testPayload($v));
                if (empty($res['success'])) {
                    throw new \Exception(sprintf(t('storage.err_test'), $res['error'] ?? t('storage.err_chat_down')));
                }
                $v['storage_s3_secret_key'] = SecretBox::encrypt($v['storage_s3_secret_key']);
            }
            $stmt = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach ($v as $k => $val) {
                $stmt->execute([$k, $val]);
            }
            resetSystemSettingsCache();
            $label = $v['storage_backend'] === 's3' ? 'S3 bucket ' . $v['storage_s3_bucket'] : 'local disk';
            writeAuditLog('file_storage', 'settings', 0, 'File storage: ' . $label, 'update', $_SESSION['user_id'] ?? null);
            return t('storage.saved_' . $v['storage_backend']);
        });
    }

    /**
     * Validates Managed SFTP archive configuration and optional target routing.
     *
     * @param array $storedPlainSecrets ['password' => string, 'key' => string]
     * @return array{config: array, settings: array<string, string>}
     */
    public static function validateSftp(array $data, array $storedPlainSecrets = [], array $currentSettings = []): array
    {
        $password = (string) ($data['archive_sftp_password'] ?? '');
        if (!empty($data['sftp_clear_password'])) {
            $password = '';
        } elseif ($password === '') {
            $password = (string) ($storedPlainSecrets['password'] ?? '');
        }

        $key = (string) ($data['archive_sftp_key'] ?? '');
        if (!empty($data['sftp_clear_key'])) {
            $key = '';
        } elseif (trim($key) === '') {
            $key = (string) ($storedPlainSecrets['key'] ?? '');
        }

        try {
            $config = SftpArchiveDriver::validateConfig([
                'host' => $data['archive_sftp_host'] ?? '',
                'port' => $data['archive_sftp_port'] ?? '22',
                'user' => $data['archive_sftp_user'] ?? '',
                'password' => $password,
                'key' => $key,
                'known_hosts' => $data['archive_sftp_known_hosts'] ?? '',
                'base_path' => $data['archive_sftp_base_path'] ?? '',
                'retries' => $data['archive_sftp_retries'] ?? (string) SftpArchiveDriver::DEFAULT_RETRIES,
            ]);
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }

        $s3Enabled = ($currentSettings['storage_backend'] ?? self::DEFAULTS['storage_backend']) === 's3';
        $recTarget = (string) ($data['recordings_storage'] ?? ($currentSettings['recordings_storage'] ?? 'local'));
        $faxTarget = (string) ($data['faxes_storage'] ?? ($currentSettings['faxes_storage'] ?? 'local'));
        $vmTarget = (string) ($data['voicemail_archive_target'] ?? ($currentSettings['voicemail_archive_target'] ?? 's3'));
        $vmDays = (string) max(0, min(3650, (int) ($data['voicemail_archive_days'] ?? ($currentSettings['voicemail_archive_days'] ?? '0'))));

        if (!in_array($recTarget, self::ARCHIVE_TARGETS, true)) {
            throw new \Exception(t('storage.err_sftp_target'));
        }
        if (!in_array($faxTarget, self::ARCHIVE_TARGETS, true)) {
            throw new \Exception(t('storage.err_sftp_target'));
        }
        if (!in_array($vmTarget, self::VOICEMAIL_TARGETS, true)) {
            throw new \Exception(t('storage.err_sftp_target'));
        }
        if (!$s3Enabled && ($recTarget === 's3' || $faxTarget === 's3' || ($vmTarget === 's3' && (int) $vmDays > 0))) {
            throw new \Exception(t('storage.err_sftp_s3_inactive'));
        }

        return [
            'config' => $config,
            'settings' => [
                'archive_sftp_host' => $config['host'],
                'archive_sftp_port' => (string) $config['port'],
                'archive_sftp_user' => $config['user'],
                'archive_sftp_password' => $config['password'],
                'archive_sftp_key' => $config['key'],
                'archive_sftp_known_hosts' => $config['known_hosts'],
                'archive_sftp_base_path' => $config['base_path'],
                'archive_sftp_retries' => (string) $config['retries'],
                'recordings_storage' => $recTarget,
                'faxes_storage' => $faxTarget,
                'voicemail_archive_target' => $vmTarget,
                'voicemail_archive_days' => ($s3Enabled || $vmTarget === 'sftp') ? $vmDays : '0',
            ],
        ];
    }

    /** Saves and verifies the Managed SFTP archive configuration. */
    public static function saveSftp(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $stored = self::settings();
            $secrets = [
                'password' => SecretBox::decrypt($stored['archive_sftp_password']),
                'key' => SecretBox::decrypt($stored['archive_sftp_key']),
            ];
            $validated = self::validateSftp($data, $secrets, $stored);
            $config = $validated['config'];

            try {
                (new SftpArchiveDriver($config))->testConnection();
            } catch (\Throwable $e) {
                throw new \Exception(sprintf(t('storage.err_sftp_test'), $e->getMessage()), 0, $e);
            }

            $toSave = $validated['settings'];
            $toSave['archive_sftp_password'] = $toSave['archive_sftp_password'] !== ''
                ? SecretBox::encrypt($toSave['archive_sftp_password'])
                : '';
            $toSave['archive_sftp_key'] = $toSave['archive_sftp_key'] !== ''
                ? SecretBox::encrypt($toSave['archive_sftp_key'])
                : '';

            $stmt = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach ($toSave as $k => $val) {
                $stmt->execute([$k, $val]);
            }
            resetSystemSettingsCache();
            writeAuditLog(
                'file_storage',
                'settings',
                0,
                'File storage: SFTP archive ' . $config['user'] . '@' . $config['host'] . ':' . $config['port'],
                'update',
                $_SESSION['user_id'] ?? null
            );
            return t('storage.sftp_saved');
        });
    }

    /** Tests Managed SFTP archive credentials with a round-trip probe (nothing is saved). */
    public static function testSftp(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $stored = self::settings();
            $secrets = [
                'password' => SecretBox::decrypt($stored['archive_sftp_password']),
                'key' => SecretBox::decrypt($stored['archive_sftp_key']),
            ];
            $validated = self::validateSftp($data, $secrets, $stored);
            try {
                (new SftpArchiveDriver($validated['config']))->testConnection();
            } catch (\Throwable $e) {
                throw new \Exception(sprintf(t('storage.err_sftp_test'), $e->getMessage()), 0, $e);
            }
            return sprintf(t('storage.sftp_test_ok'), $validated['config']['host']);
        });
    }

    /** Connection test with the values in the form (nothing is saved). */
    public static function test(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $stored = self::settings();
            $v = self::validate(['storage_backend' => 's3'] + $data, SecretBox::decrypt($stored['storage_s3_secret_key']));
            $res = self::callChat('POST', 'test', self::testPayload($v));
            if (empty($res['success'])) {
                throw new \Exception(sprintf(t('storage.err_test'), $res['error'] ?? t('storage.err_chat_down')));
            }
            return t('storage.test_ok');
        });
    }

    /** Starts moving the files on the disk into the bucket. */
    public static function migrate(string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () {
            $res = self::callChat('POST', 'migrate');
            if (empty($res['success'])) {
                throw new \Exception($res['error'] ?? t('storage.err_chat_down'));
            }
            writeAuditLog('file_storage', 'settings', 0, 'File storage: moving local chat files to S3', 'update', $_SESSION['user_id'] ?? null);
            return t('storage.migrate_started');
        });
    }

    /**
     * The chat service's view: backend in use, files left on the disk, the move.
     *
     * @return array{reachable: bool, backend?: string, local_files?: int, migration?: array}
     */
    public static function status(): array
    {
        $res = self::callChat('GET', 'status');
        return empty($res['success']) ? ['reachable' => false] : ['reachable' => true] + $res;
    }

    /** Calls /api/internal/storage/<action> on the chat service (direct, local). */
    private static function callChat(string $method, string $action, ?array $body = null): array
    {
        $port = (string) portalEnv('CHAT_PORT', '8086');
        if (!ctype_digit($port)) {
            $port = '8086';
        }
        // curl, not file_get_contents: a stopped chat service must not raise a PHP warning.
        $ch = curl_init('http://127.0.0.1:' . $port . '/api/internal/storage/' . $action);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['X-AiPBX-Internal: ' . self::internalToken(), 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROXY => '',
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        $resp = curl_exec($ch);
        $json = is_string($resp) ? json_decode($resp, true) : null;
        if (!is_array($json)) {
            return ['success' => false, 'error' => t('storage.err_chat_down')];
        }
        return $json;
    }

    /** Same as chat/storage_admin.go internalToken(): HMAC of the chat secret. */
    public static function internalToken(): string
    {
        return hash_hmac('sha256', 'chat-internal:storage', PortalSecrets::mobileTokenSecret());
    }
}
