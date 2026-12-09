<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/FileStorageService.php';

/**
 * Admin → File storage (roadmap item 3): form validation, the secret key
 * handling and what the chat service is sent. The bucket itself is tested in
 * chat/storage_test.go.
 */
final class FileStorageTest extends TestCase
{
    private function s3Form(array $over = []): array
    {
        return $over + [
            'storage_backend' => 's3',
            'storage_s3_endpoint' => 'https://minio.example.com:9000/',
            'storage_s3_region' => 'EU-Central-1',
            'storage_s3_bucket' => 'aipbx-chat',
            'storage_s3_prefix' => '/pbx1/',
            'storage_s3_access_key' => 'AKIAIOSFODNN7EXAMPLE',
            'storage_s3_secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'storage_s3_path_style' => '1',
        ];
    }

    public function testLocalNeedsNothingAndKeepsBucketSettings(): void
    {
        $this->assertSame(['storage_backend' => 'local', 'recordings_storage' => 'local', 'faxes_storage' => 'local', 'voicemail_archive_days' => '0'], FileStorageService::validate(['storage_backend' => 'local'], ''));
    }

    public function testUnknownBackendIsRefused(): void
    {
        $this->expectException(\Exception::class);
        FileStorageService::validate(['storage_backend' => 'ftp'], '');
    }

    public function testS3FormIsNormalised(): void
    {
        $v = FileStorageService::validate($this->s3Form(), '');
        $this->assertSame('https://minio.example.com:9000', $v['storage_s3_endpoint']);
        $this->assertSame('eu-central-1', $v['storage_s3_region']);
        $this->assertSame('pbx1', $v['storage_s3_prefix']);
        $this->assertSame('1', $v['storage_s3_path_style']);
        $this->assertSame([
            'endpoint' => 'https://minio.example.com:9000', 'region' => 'eu-central-1', 'bucket' => 'aipbx-chat',
            'prefix' => 'pbx1', 'access_key' => 'AKIAIOSFODNN7EXAMPLE',
            'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'path_style' => true,
        ], FileStorageService::testPayload($v));

        // AWS: no endpoint, default region, virtual-host addresses.
        $aws = FileStorageService::validate($this->s3Form(['storage_s3_endpoint' => '', 'storage_s3_region' => '', 'storage_s3_path_style' => '']), '');
        $this->assertSame(['', 'us-east-1', '0'], [$aws['storage_s3_endpoint'], $aws['storage_s3_region'], $aws['storage_s3_path_style']]);
    }

    public function testEmptySecretKeepsTheStoredOne(): void
    {
        $v = FileStorageService::validate($this->s3Form(['storage_s3_secret_key' => '']), 'stored-secret');
        $this->assertSame('stored-secret', $v['storage_s3_secret_key']);
        $this->expectException(\Exception::class);
        FileStorageService::validate($this->s3Form(['storage_s3_secret_key' => '']), '');
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function badS3Forms(): array
    {
        return [
            'endpoint with a path' => [['storage_s3_endpoint' => 'https://minio.example.com/bucket']],
            'endpoint with credentials' => [['storage_s3_endpoint' => 'https://user:pass@minio.example.com']],
            'endpoint not http' => [['storage_s3_endpoint' => 'file:///etc/passwd']],
            'bucket too short' => [['storage_s3_bucket' => 'ab']],
            'bucket upper case' => [['storage_s3_bucket' => 'AiPBX']],
            'bucket as an IP' => [['storage_s3_bucket' => '192.168.1.1']],
            'bucket with ..' => [['storage_s3_bucket' => 'a..b']],
            'region' => [['storage_s3_region' => 'eu central']],
            'prefix with ..' => [['storage_s3_prefix' => 'a/../b']],
            'prefix with spaces' => [['storage_s3_prefix' => 'my files']],
            'access key' => [['storage_s3_access_key' => "AK\nIA"]],
            'secret with a newline' => [['storage_s3_secret_key' => "abc\ndef"]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badS3Forms')]
    public function testBadS3FormsAreRefused(array $over): void
    {
        $this->expectException(\Exception::class);
        FileStorageService::validate($this->s3Form($over), '');
    }

    public function testInternalTokenMatchesTheChatService(): void
    {
        // chat/storage_admin.go: hex(HMAC-SHA256(chat secret, "chat-internal:storage")).
        $this->assertSame(hash_hmac('sha256', 'chat-internal:storage', getMobileTokenSecret()), FileStorageService::internalToken());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', FileStorageService::internalToken());
    }

    public function testSaveLocalAndDefaults(): void
    {
        $db = getDB();
        $keys = array_keys(FileStorageService::DEFAULTS);
        $in = implode(',', array_fill(0, count($keys), '?'));
        $backup = $db->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ($in)");
        $backup->execute($keys);
        $saved = $backup->fetchAll(PDO::FETCH_KEY_PAIR);
        $_SESSION['csrf_token'] = 'test-token';
        try {
            $db->prepare("DELETE FROM sys_settings WHERE setting_key IN ($in)")->execute($keys);
            $this->assertSame(FileStorageService::DEFAULTS, FileStorageService::settings());
            $this->assertSame('', FileStorageService::maskedSecret(FileStorageService::settings()));

            $res = FileStorageService::save(['csrf_token' => 'test-token', 'storage_backend' => 'local']);
            $this->assertTrue($res['success'], $res['error'] ?? '');
            $this->assertSame('local', FileStorageService::settings()['storage_backend']);

            $this->assertFalse(FileStorageService::save(['csrf_token' => 'wrong', 'storage_backend' => 'local'])['success']);
        } finally {
            $db->prepare("DELETE FROM sys_settings WHERE setting_key IN ($in)")->execute($keys);
            $ins = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
            foreach ($saved as $k => $v) {
                $ins->execute([$k, $v]);
            }
        }
    }

    public function testMaskedSecretNeverShowsTheSecret(): void
    {
        SecretBox::useKey(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        try {
            $stored = SecretBox::encrypt('wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
            $masked = FileStorageService::maskedSecret(['storage_s3_secret_key' => $stored]);
            $this->assertSame('••••EKEY', $masked);
        } finally {
            SecretBox::useKey(null);
        }
    }

    public function testBucketFilesSchemeDispatchAndPrefixHandling(): void
    {
        require_once __DIR__ . '/../../src/services/BucketFiles.php';

        $this->assertTrue(BucketFiles::isRemote('s3:recordings/a.mp3'));
        $this->assertTrue(BucketFiles::isRemote('sftp:recordings/a.mp3'));
        $this->assertFalse(BucketFiles::isRemote('/var/spool/asterisk/monitor/a.mp3'));

        $this->assertSame('s3', BucketFiles::scheme('s3:recordings/a.mp3'));
        $this->assertSame('s3', BucketFiles::scheme('voicemail/1001/123.wav'));
        $this->assertSame('sftp', BucketFiles::scheme('sftp:recordings/a.mp3'));

        $this->assertSame('recordings/a.mp3', BucketFiles::key('s3:recordings/a.mp3'));
        $this->assertSame('recordings/a.mp3', BucketFiles::key('sftp:recordings/a.mp3'));
        $this->assertSame('voicemail/1001/123.wav', BucketFiles::key('voicemail/1001/123.wav'));
        $this->assertSame('faxes/doc.pdf', BucketFiles::keyIn('sftp:faxes/doc.pdf', 'faxes'));
        $this->assertSame('sftp:', BucketFiles::prefixFor('sftp'));
        $this->assertSame('s3:', BucketFiles::prefixFor('s3'));

        $calls = [];
        $fakeDriver = new SftpArchiveDriver([
            'host' => 'sftp.example.com',
            'port' => '22',
            'user' => 'pbx',
            'password' => 'pw',
            'known_hosts' => 'sftp.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKey',
            'base_path' => 'pbx',
            'retries' => '2',
        ], static function (array $cmd) use (&$calls): array {
            $calls[] = $cmd;
            if (($cmd[1] ?? '') === 'obscure') {
                return ['exitCode' => 0, 'stdout' => 'OBSCURED', 'stderr' => ''];
            }
            if (in_array('size', $cmd, true)) {
                return ['exitCode' => 0, 'stdout' => '{"count":1,"bytes":5}', 'stderr' => ''];
            }
            if (in_array('copyto', $cmd, true) && str_starts_with((string)$cmd[count($cmd) - 2], 'aipbx_sftp:')) {
                file_put_contents($cmd[count($cmd) - 1], 'hello');
            }
            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $localSrc = tempnam(sys_get_temp_dir(), 'bfsftp-');
        $localDst = sys_get_temp_dir() . '/bfsftp-out-' . bin2hex(random_bytes(4)) . '.mp3';
        file_put_contents($localSrc, 'hello');
        BucketFiles::setSftpDriverFactory(static fn() => $fakeDriver);
        try {
            $this->assertTrue(BucketFiles::upload($localSrc, 'recordings/test.mp3', 'audio/mpeg', 'sftp'));
            $this->assertTrue(BucketFiles::download('sftp:recordings/test.mp3', $localDst));
            $this->assertSame('hello', file_get_contents($localDst));
            $this->assertSame('deleted', BucketFiles::removeStoredFile('sftp:recordings/test.mp3', '/tmp', 'recordings'));
            $this->assertNotEmpty($calls);
        } finally {
            BucketFiles::setSftpDriverFactory(null);
            @unlink($localSrc);
            @unlink($localDst);
        }
    }

    public function testValidateSftpSecretsRetentionAndSavePreservation(): void
    {
        $res = FileStorageService::validateSftp(
            [
                'archive_sftp_host' => 'sftp.example.com',
                'archive_sftp_port' => '22',
                'archive_sftp_user' => 'archiver',
                'archive_sftp_password' => '',
                'archive_sftp_key' => '',
                'archive_sftp_known_hosts' => 'sftp.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKey',
                'archive_sftp_base_path' => 'pbx1',
                'archive_sftp_retries' => '3',
                'recordings_storage' => 'sftp',
                'faxes_storage' => 'local',
                'voicemail_archive_target' => 'sftp',
                'voicemail_archive_days' => '45',
            ],
            ['password' => 'retained-secret', 'key' => ''],
            ['storage_backend' => 'local']
        );
        $this->assertSame('retained-secret', $res['config']['password']);
        $this->assertSame('sftp', $res['settings']['recordings_storage']);
        $this->assertSame('45', $res['settings']['voicemail_archive_days']);

        $this->expectException(\Exception::class);
        FileStorageService::validateSftp(
            [
                'archive_sftp_host' => 'sftp.example.com',
                'archive_sftp_port' => '22',
                'archive_sftp_user' => 'archiver',
                'archive_sftp_password' => 'pw',
                'archive_sftp_known_hosts' => 'sftp.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKey',
                'recordings_storage' => 's3',
            ],
            [],
            ['storage_backend' => 'local']
        );
    }

    public function testSaveLocalPreservesConfiguredSftpTargets(): void
    {
        $db = getDB();
        $keys = array_keys(FileStorageService::DEFAULTS);
        $in = implode(',', array_fill(0, count($keys), '?'));
        $backup = $db->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ($in)");
        $backup->execute($keys);
        $saved = $backup->fetchAll(PDO::FETCH_KEY_PAIR);
        $_SESSION['csrf_token'] = 'sftp-preserve-token';
        try {
            $ins = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $ins->execute(['recordings_storage', 'sftp']);
            $ins->execute(['faxes_storage', 'sftp']);
            $ins->execute(['voicemail_archive_target', 'sftp']);
            $ins->execute(['voicemail_archive_days', '30']);

            $res = FileStorageService::save(['csrf_token' => 'sftp-preserve-token', 'storage_backend' => 'local']);
            $this->assertTrue($res['success'], $res['error'] ?? '');

            $after = FileStorageService::settings();
            $this->assertSame('sftp', $after['recordings_storage']);
            $this->assertSame('sftp', $after['faxes_storage']);
            $this->assertSame('30', $after['voicemail_archive_days']);
        } finally {
            $db->prepare("DELETE FROM sys_settings WHERE setting_key IN ($in)")->execute($keys);
            $ins = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
            foreach ($saved as $k => $v) {
                $ins->execute([$k, $v]);
            }
        }
    }
}
