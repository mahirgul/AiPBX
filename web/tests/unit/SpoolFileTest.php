<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/core/SpoolFile.php';

/**
 * SpoolFile::finalize(): a staging file in a directory another user controls gets its metadata
 * through the open descriptor, and a name swapped for a symlink on the way never makes it touch
 * or expose another file (the recordings_to_mp3.php cron runs as root in asterisk's spool).
 */
final class SpoolFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/spoolfile-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir) || !str_starts_with($this->dir, sys_get_temp_dir() . '/spoolfile-')) {
            return;
        }
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (basename($f) !== '.' && basename($f) !== '..') {
                @unlink($f);
            }
        }
        @rmdir($this->dir);
    }

    /** @return array{0: resource, 1: string} */
    private function staging(string $content = 'MP3DATA'): array
    {
        $staging = $this->dir . '/.call.mp3.' . bin2hex(random_bytes(4)) . '.part';
        $fh = fopen($staging, 'xb');
        $this->assertIsResource($fh);
        fwrite($fh, $content);
        fflush($fh);
        return [$fh, $staging];
    }

    private function target(): string
    {
        $t = $this->dir . '/secret';
        file_put_contents($t, 'root only');
        chmod($t, 0600);
        return $t;
    }

    private function mode(string $path): int
    {
        clearstatcache(true, $path);
        return fileperms($path) & 0777;
    }

    public function testTheDescriptorPathIsTheOpenFile(): void
    {
        [$fh, $staging] = $this->staging();
        $fd = SpoolFile::descriptorPath($fh);
        $this->assertNotNull($fd);
        $this->assertStringStartsWith('/proc/self/fd/', $fd);
        $stat = stat($fd);
        $this->assertIsArray($stat);
        $this->assertSame(fileinode($staging), $stat['ino']);
        fclose($fh);
    }

    public function testAFileIsFinalizedWithItsModeAndTime(): void
    {
        [$fh, $staging] = $this->staging();
        $final = $this->dir . '/call.mp3';
        $ok = SpoolFile::finalize($fh, $staging, $final, getmyuid(), getmygid(), 0100640, 1700000000);
        fclose($fh);
        $this->assertTrue($ok);
        $this->assertFileDoesNotExist($staging);
        $this->assertSame('MP3DATA', file_get_contents($final));
        $this->assertSame(0640, $this->mode($final));
        clearstatcache(true, $final);
        $this->assertSame(1700000000, filemtime($final));
    }

    public function testAStagingNameSwappedForASymlinkIsRefusedAndTheTargetUntouched(): void
    {
        $target = $this->target();
        [$fh, $staging] = $this->staging();
        unlink($staging);
        symlink($target, $staging);   // the attacker's swap, before the metadata
        $final = $this->dir . '/call.mp3';

        $ok = SpoolFile::finalize($fh, $staging, $final, getmyuid(), getmygid(), 0100666, 1700000000);
        fclose($fh);
        $this->assertFalse($ok);
        $this->assertSame(0600, $this->mode($target), 'chmod never reaches the symlink target');
        $this->assertNotSame(1700000000, filemtime($target), 'nor touch');
        $this->assertFalse(file_exists($final) || is_link($final), 'nothing gets the final name');
    }

    public function testASwapJustBeforeTheRenameLeavesNoLinkUnderTheFinalName(): void
    {
        $target = $this->target();
        [$fh, $staging] = $this->staging();
        $final = $this->dir . '/call.mp3';
        $swap = static function () use ($staging, $target): void {
            unlink($staging);
            symlink($target, $staging);
        };

        $ok = SpoolFile::finalize($fh, $staging, $final, getmyuid(), getmygid(), 0100666, 1700000000, $swap);
        fclose($fh);
        $this->assertFalse($ok);
        $this->assertFalse(is_link($final), 'a root upload never reads the secret through the final name');
        $this->assertSame(0600, $this->mode($target));
        $this->assertSame('root only', file_get_contents($target));
    }

    public function testAFinalNameThatIsASymlinkIsRefused(): void
    {
        $target = $this->target();
        [$fh, $staging] = $this->staging();
        $final = $this->dir . '/call.mp3';
        symlink($target, $final);

        $this->assertFalse(SpoolFile::finalize($fh, $staging, $final, getmyuid(), getmygid(), 0100666, 1700000000));
        fclose($fh);
        $this->assertSame('root only', file_get_contents($target), 'the rename never replaces the target through the link');
        $this->assertSame(0600, $this->mode($target));
    }
}
