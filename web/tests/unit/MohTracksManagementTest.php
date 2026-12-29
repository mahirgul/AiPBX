<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/SoundService.php';

/**
 * Verifies Issue #320: listing, WAV duration parsing, containment/symlink guards,
 * playback path resolution, and track deletion for Music on Hold classes.
 */
final class MohTracksManagementTest extends TestCase
{
    private const TEST_CLASS = 'zz_moh_tracks_test';
    private string $classDir = '';
    private array $sessionBackup = [];

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION;
        $_SESSION['csrf_token'] = 'moh-tracks-test-csrf';
        $_SESSION['user_id'] = null;

        if (!is_dir(MOH_BASE_DIR)) {
            @mkdir(MOH_BASE_DIR, 0775, true);
        }
        $this->classDir = MOH_BASE_DIR . '/' . self::TEST_CLASS;
        @mkdir($this->classDir, 0775, true);

        getDB()->prepare("INSERT INTO pbx_moh_classes (name, directory, mode, sort) VALUES (?, ?, 'files', 'alpha') ON DUPLICATE KEY UPDATE directory = VALUES(directory)")
            ->execute([self::TEST_CLASS, $this->classDir]);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        if ($this->classDir !== '' && is_dir($this->classDir)) {
            foreach (scandir($this->classDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $p = $this->classDir . '/' . $entry;
                if (is_link($p) || is_file($p)) {
                    @unlink($p);
                } elseif (is_dir($p)) {
                    @rmdir($p);
                }
            }
            @rmdir($this->classDir);
        }
        $db = getDB();
        $db->prepare('DELETE FROM pbx_moh_classes WHERE name = ?')->execute([self::TEST_CLASS]);
        $db->exec('DELETE FROM sys_pending_sync');
    }

    /** Generates a valid 8 kHz 16-bit mono PCM WAV of exact $seconds duration. */
    private static function makeWavBytes(float $seconds): string
    {
        $sampleRate = 8000;
        $channels = 1;
        $bitsPerSample = 16;
        $byteRate = $sampleRate * $channels * ($bitsPerSample / 8);
        $blockAlign = $channels * ($bitsPerSample / 8);
        $dataSize = (int) round($seconds * $byteRate);
        $riffSize = 36 + $dataSize;

        return 'RIFF'
            . pack('V', $riffSize)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, $channels, $sampleRate, $byteRate, $blockAlign, $bitsPerSample)
            . 'data'
            . pack('V', $dataSize)
            . str_repeat("\x00", $dataSize);
    }

    public function testListMohTracksFiltersUnsafeEntriesAndParsesWavDuration(): void
    {
        file_put_contents($this->classDir . '/track_b.mp3', 'ID3dummy');
        file_put_contents($this->classDir . '/track_a.wav', self::makeWavBytes(1.5));
        file_put_contents($this->classDir . '/track_c.gsm', 'gsmdata');
        // Disallowed or unsafe entries that must never appear:
        file_put_contents($this->classDir . '/evil.php', '<?php echo 1;');
        file_put_contents($this->classDir . '/.hidden.wav', self::makeWavBytes(0.5));
        @mkdir($this->classDir . '/subdir', 0775);
        @symlink('/etc/hostname', $this->classDir . '/escape.wav');

        $tracks = SoundService::listMohTracks(self::TEST_CLASS);
        $this->assertCount(3, $tracks);
        $this->assertSame(['track_a.wav', 'track_b.mp3', 'track_c.gsm'], array_column($tracks, 'name'));

        $wav = $tracks[0];
        $this->assertTrue($wav['playable']);
        $this->assertSame(1.5, $wav['duration']);
        $this->assertStringContainsString('moh=' . self::TEST_CLASS, $wav['play_url']);
        $this->assertStringContainsString('download=1', $wav['download_url']);

        $mp3 = $tracks[1];
        $this->assertTrue($mp3['playable']);
        $this->assertNull($mp3['duration']);

        $gsm = $tracks[2];
        $this->assertFalse($gsm['playable']);
    }

    public function testResolveMohTrackFileBlocksTraversalSymlinksAndBadExtensions(): void
    {
        file_put_contents($this->classDir . '/ok.wav', self::makeWavBytes(0.5));
        file_put_contents($this->classDir . '/script.php', '<?php');
        @symlink('/etc/hostname', $this->classDir . '/link.wav');

        $this->assertNotNull(SoundService::resolveMohTrackFile(self::TEST_CLASS, 'ok.wav'));
        $this->assertNull(SoundService::resolveMohTrackFile(self::TEST_CLASS, '../etc/passwd'));
        $this->assertNull(SoundService::resolveMohTrackFile(self::TEST_CLASS, 'sub/ok.wav'));
        $this->assertNull(SoundService::resolveMohTrackFile(self::TEST_CLASS, 'script.php'));
        $this->assertNull(SoundService::resolveMohTrackFile(self::TEST_CLASS, 'link.wav'));
        $this->assertNull(SoundService::resolveMohTrackFile(self::TEST_CLASS, '.hidden.wav'));
        $this->assertNull(SoundService::resolveMohTrackFile('nonexistent_class_xyz', 'ok.wav'));
        $this->assertNull(SoundService::resolveMohTrackFile('../etc', 'ok.wav'));
    }

    public function testDeleteMohTrackRemovesFileAndMarksPendingSync(): void
    {
        $path = $this->classDir . '/remove_me.wav';
        file_put_contents($path, self::makeWavBytes(0.5));
        $this->assertFileExists($path);

        // Wrong CSRF rejected, file untouched.
        $badCsrf = SoundService::deleteMohTrack(self::TEST_CLASS, 'remove_me.wav', 'wrong-token');
        $this->assertFalse($badCsrf['success']);
        $this->assertFileExists($path);

        // Valid CSRF deletes file and marks moh pending sync.
        $ok = SoundService::deleteMohTrack(self::TEST_CLASS, 'remove_me.wav', 'moh-tracks-test-csrf');
        $this->assertTrue($ok['success'], $ok['error'] ?? '');
        $this->assertFileDoesNotExist($path);

        $pending = getDB()->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'moh'")->fetchColumn();
        $this->assertGreaterThan(0, (int) $pending);
    }
}
