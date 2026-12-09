<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/SftpArchiveDriver.php';

final class SftpArchiveDriverTest extends TestCase
{
    private const SAMPLE_KNOWN_HOSTS = 'archive.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockHostKeyForUnitTest';
    private const SAMPLE_KEY = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmU=\n-----END OPENSSH PRIVATE KEY-----";

    public function testValidateConfigNormalizesValidInputs(): void
    {
        $cfg = SftpArchiveDriver::validateConfig([
            'host' => ' archive.example.com ',
            'port' => '2222',
            'user' => 'pbx-archive',
            'password' => 'top-secret',
            'key' => self::SAMPLE_KEY,
            'known_hosts' => "\r\n  " . self::SAMPLE_KNOWN_HOSTS . "  \r\n",
            'base_path' => '/srv/aipbx//archive/',
            'retries' => '4',
        ]);

        $this->assertSame('archive.example.com', $cfg['host']);
        $this->assertSame(2222, $cfg['port']);
        $this->assertSame('pbx-archive', $cfg['user']);
        $this->assertSame('/srv/aipbx/archive', $cfg['base_path']);
        $this->assertSame(self::SAMPLE_KNOWN_HOSTS, $cfg['known_hosts']);
        $this->assertSame(4, $cfg['retries']);
    }

    public static function badConfigProvider(): array
    {
        $valid = [
            'host' => 'sftp.example.com',
            'port' => '22',
            'user' => 'archiver',
            'password' => 'pw123',
            'key' => '',
            'known_hosts' => self::SAMPLE_KNOWN_HOSTS,
            'base_path' => 'pbx1',
            'retries' => '3',
        ];

        return [
            'empty host' => [['host' => ''] + $valid],
            'host with space' => [['host' => 'bad host'] + $valid],
            'bad ipv6 bracket' => [['host' => '[not-ipv6]'] + $valid],
            'port zero' => [['port' => '0'] + $valid],
            'port overflow' => [['port' => '70000'] + $valid],
            'bad user' => [['user' => 'user name'] + $valid],
            'traversal ..' => [['base_path' => '../secrets'] + $valid],
            'traversal nested' => [['base_path' => 'archive/../etc'] + $valid],
            'traversal .' => [['base_path' => './archive'] + $valid],
            'backslash base_path' => [['base_path' => 'a\\b'] + $valid],
            'missing known_hosts' => [['known_hosts' => ''] + $valid],
            'unpinned arbitrary known_hosts' => [['known_hosts' => 'sftp.example.com invalid-alg ABC'] + $valid],
            'missing credentials' => [['password' => '', 'key' => ''] + $valid],
            'multiline password' => [['password' => "a\nb"] + $valid],
            'invalid ssh key format' => [['password' => '', 'key' => 'not-a-pem-key'] + $valid],
            'retries below min' => [['retries' => '0'] + $valid],
            'retries above max' => [['retries' => '6'] + $valid],
        ];
    }

    #[DataProvider('badConfigProvider')]
    public function testValidateConfigRejectsUnsafeInputs(array $raw): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SftpArchiveDriver::validateConfig($raw);
    }

    public function testRemoteLocationAndBuildRcloneConfig(): void
    {
        $driver = new SftpArchiveDriver([
            'host' => '[2001:db8::1]',
            'port' => '22',
            'user' => 'pbx',
            'password' => '',
            'key' => self::SAMPLE_KEY,
            'known_hosts' => self::SAMPLE_KNOWN_HOSTS,
            'base_path' => 'tenant1/media',
            'retries' => '2',
        ]);

        $this->assertSame('aipbx_sftp:tenant1/media/recordings/call.mp3', $driver->remoteLocation('recordings/call.mp3'));

        $ini = SftpArchiveDriver::buildRcloneConfig(
            $driver->getConfig(),
            '/tmp/known_hosts',
            '/tmp/id_sftp',
            'OBSCURED_PW'
        );
        $this->assertStringContainsString('[aipbx_sftp]', $ini);
        $this->assertStringContainsString('type = sftp', $ini);
        $this->assertStringContainsString('host = 2001:db8::1', $ini);
        $this->assertStringContainsString('known_hosts_file = /tmp/known_hosts', $ini);
        $this->assertStringContainsString('key_file = /tmp/id_sftp', $ini);
        $this->assertStringContainsString('pass = OBSCURED_PW', $ini);
        $this->assertStringContainsString('disable_hashcheck = true', $ini);
        $this->assertStringContainsString('shell_type = none', $ini);
    }

    public function testAtomicUploadUsesStdinObscureVerifiesSizeAndCleansEphemeralFiles(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'sftp-up-');
        $this->assertNotFalse($local);
        $payload = 'audio-bytes-payload-123456';
        file_put_contents($local, $payload);

        $seenCommands = [];
        $observedConfigPath = '';
        $observedPermissions = [];

        try {
            $driver = new SftpArchiveDriver([
                'host' => 'sftp.example.com',
                'port' => '22',
                'user' => 'pbx',
                'password' => 'secret-pass',
                'key' => self::SAMPLE_KEY,
                'known_hosts' => self::SAMPLE_KNOWN_HOSTS,
                'base_path' => 'archive',
                'retries' => '3',
            ], static function (array $cmd, ?string $stdin = null) use (&$seenCommands, &$observedConfigPath, &$observedPermissions, $payload): array {
                $seenCommands[] = ['cmd' => $cmd, 'stdin' => $stdin];

                if (($cmd[1] ?? '') === 'obscure') {
                    return ['exitCode' => 0, 'stdout' => "obscured_pw\n", 'stderr' => ''];
                }

                $cfgIdx = array_search('--config', $cmd, true);
                if ($cfgIdx !== false && isset($cmd[$cfgIdx + 1])) {
                    $observedConfigPath = $cmd[$cfgIdx + 1];
                    if (is_file($observedConfigPath)) {
                        $observedPermissions['conf'] = fileperms($observedConfigPath) & 0777;
                        $workDir = dirname($observedConfigPath);
                        $observedPermissions['dir'] = fileperms($workDir) & 0777;
                        $observedPermissions['known_hosts'] = fileperms($workDir . '/known_hosts') & 0777;
                        $observedPermissions['key'] = fileperms($workDir . '/id_sftp') & 0777;
                    }
                }

                if (in_array('size', $cmd, true)) {
                    return ['exitCode' => 0, 'stdout' => json_encode(['count' => 1, 'bytes' => strlen($payload)]), 'stderr' => ''];
                }
                return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
            });

            $driver->upload($local, 'recordings/2026/12/09/test.mp3');

            $this->assertSame(0600, $observedPermissions['conf'] ?? null);
            $this->assertSame(0600, $observedPermissions['known_hosts'] ?? null);
            $this->assertSame(0600, $observedPermissions['key'] ?? null);
            $this->assertSame(0700, $observedPermissions['dir'] ?? null);

            // Ephemeral config directory must be removed after upload completes.
            $this->assertFileDoesNotExist($observedConfigPath);
            $this->assertDirectoryDoesNotExist(dirname($observedConfigPath));

            // Password only transmitted via stdin to `rclone obscure -`.
            $this->assertSame('obscure', $seenCommands[0]['cmd'][1]);
            $this->assertSame('secret-pass', $seenCommands[0]['stdin']);
            foreach ($seenCommands as $entry) {
                $this->assertNotContains('secret-pass', $entry['cmd']);
            }

            // Upload stages: copyto (.partial-<hex>) -> moveto -> size --json
            $this->assertContains('copyto', $seenCommands[1]['cmd']);
            $partialTarget = end($seenCommands[1]['cmd']);
            $this->assertMatchesRegularExpression('#^aipbx_sftp:archive/recordings/2026/12/09/test\.mp3\.partial-[0-9a-f]{12}$#', (string)$partialTarget);

            $this->assertContains('moveto', $seenCommands[2]['cmd']);
            $this->assertSame('aipbx_sftp:archive/recordings/2026/12/09/test.mp3', end($seenCommands[2]['cmd']));

            $this->assertContains('size', $seenCommands[3]['cmd']);
            $this->assertContains('--json', $seenCommands[3]['cmd']);

            // Driver never deletes local source file directly.
            $this->assertFileExists($local);
        } finally {
            @unlink($local);
        }
    }

    public function testUploadRetriesOnByteSizeMismatchAndFailsCleanlyWithoutDeletingLocal(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'sftp-fail-');
        $this->assertNotFalse($local);
        file_put_contents($local, 'exact-16-bytes!!');

        $attempts = 0;
        $driver = new SftpArchiveDriver([
            'host' => 'sftp.example.com',
            'port' => '22',
            'user' => 'pbx',
            'password' => 'secret-pass',
            'known_hosts' => self::SAMPLE_KNOWN_HOSTS,
            'retries' => '2',
        ], static function (array $cmd) use (&$attempts): array {
            if (($cmd[1] ?? '') === 'obscure') {
                return ['exitCode' => 0, 'stdout' => 'OBSCURED', 'stderr' => ''];
            }
            if (in_array('copyto', $cmd, true)) {
                $attempts++;
            }
            if (in_array('size', $cmd, true)) {
                return ['exitCode' => 0, 'stdout' => '{"count":1,"bytes":3}', 'stderr' => ''];
            }
            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        });

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('2 attempt(s)');
            $driver->upload($local, 'faxes/broken.pdf');
        } finally {
            $this->assertSame(2, $attempts);
            $this->assertFileExists($local);
            @unlink($local);
        }
    }

    public function testGetDeleteAndProbeConnection(): void
    {
        $dest = sys_get_temp_dir() . '/sftp-dl-' . bin2hex(random_bytes(4)) . '.pdf';
        $payload = 'downloaded-content';
        $deletedTargets = [];
        $remoteSizes = [];

        $driver = new SftpArchiveDriver([
            'host' => 'sftp.example.com',
            'port' => '22',
            'user' => 'pbx',
            'password' => 'secret-pass',
            'known_hosts' => self::SAMPLE_KNOWN_HOSTS,
            'base_path' => 'pbx',
            'retries' => '2',
        ], static function (array $cmd) use (&$deletedTargets, &$remoteSizes, $payload): array {
            if (($cmd[1] ?? '') === 'obscure') {
                return ['exitCode' => 0, 'stdout' => 'OBSCURED', 'stderr' => ''];
            }
            if (in_array('size', $cmd, true)) {
                $target = (string) end($cmd);
                $bytes = $remoteSizes[$target] ?? strlen($payload);
                return ['exitCode' => 0, 'stdout' => json_encode(['count' => 1, 'bytes' => $bytes]), 'stderr' => ''];
            }
            if (in_array('copyto', $cmd, true)) {
                $src = (string) $cmd[count($cmd) - 2];
                $dst = (string) $cmd[count($cmd) - 1];
                if (str_starts_with($src, 'aipbx_sftp:')) {
                    file_put_contents($dst, $payload);
                } elseif (str_starts_with($dst, 'aipbx_sftp:')) {
                    $size = @filesize($src);
                    $remoteSizes[$dst] = is_int($size) ? $size : 0;
                }
                return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (in_array('moveto', $cmd, true)) {
                $src = (string) $cmd[count($cmd) - 2];
                $dst = (string) $cmd[count($cmd) - 1];
                if (isset($remoteSizes[$src])) {
                    $remoteSizes[$dst] = $remoteSizes[$src];
                    unset($remoteSizes[$src]);
                }
                return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (in_array('deletefile', $cmd, true)) {
                $deletedTargets[] = end($cmd);
                return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        });

        try {
            $this->assertTrue($driver->get('faxes/doc.pdf', $dest));
            $this->assertSame($payload, file_get_contents($dest));

            $this->assertTrue($driver->delete('faxes/doc.pdf'));
            $this->assertContains('aipbx_sftp:pbx/faxes/doc.pdf', $deletedTargets);

            $probe = $driver->testConnection();
            $this->assertTrue($probe['ok']);
            $this->assertSame('sftp.example.com', $probe['host']);
        } finally {
            @unlink($dest);
        }
    }

    public function testValidateRemoteKeyRejectsTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SftpArchiveDriver::validateRemoteKey('recordings/../secret.mp3');
    }
}
