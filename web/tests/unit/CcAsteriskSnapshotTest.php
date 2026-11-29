<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/CcAsteriskSnapshot.php';

/**
 * The call-center screens poll `queue show` and `core show channels concise`. The first read in a short window
 * asks Asterisk, the others read the kept lines; a mutating action throws them away; a failure is never kept.
 */
final class CcAsteriskSnapshotTest extends TestCase
{
    private string $dir;
    /** @var list<string> commands that were really run */
    private array $ran = [];
    private int $exit = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/zz_ccsnap_' . bin2hex(random_bytes(4));
        CcAsteriskSnapshot::$dir = $this->dir;
        $this->ran = [];
        $this->exit = 0;
        CcAsteriskSnapshot::$runner = function (string $command): array {
            $this->ran[] = $command;
            return [["answer " . count($this->ran) . " for {$command}"], $this->exit];
        };
    }

    protected function tearDown(): void
    {
        CcAsteriskSnapshot::$dir = null;
        CcAsteriskSnapshot::$runner = null;
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testManyReadsInOneWindowAskAsteriskOnce(): void
    {
        $first = CcAsteriskSnapshot::lines('queue show');
        for ($i = 0; $i < 49; $i++) {
            $this->assertSame($first, CcAsteriskSnapshot::lines('queue show'));
        }
        $this->assertSame(['queue show'], $this->ran, '50 agents, one command');
        CcAsteriskSnapshot::lines('core show channels concise');
        $this->assertCount(2, $this->ran, 'each command has its own answer');
    }

    public function testInvalidateAsksAgain(): void
    {
        CcAsteriskSnapshot::lines('queue show');
        CcAsteriskSnapshot::invalidate();
        $this->assertSame(['answer 2 for queue show'], CcAsteriskSnapshot::lines('queue show'));
    }

    public function testAnAnswerStartedBeforeInvalidationIsNotReused(): void
    {
        CcAsteriskSnapshot::$runner = static function (): array {
            usleep(2_000);
            CcAsteriskSnapshot::invalidate();
            return [['stale while running'], 0];
        };
        CcAsteriskSnapshot::lines('queue show');
        CcAsteriskSnapshot::$runner = static fn () => [['up to date'], 0];
        $this->assertSame(['up to date'], CcAsteriskSnapshot::lines('queue show'));
    }

    public function testAnOldAnswerIsNotUsed(): void
    {
        CcAsteriskSnapshot::lines('queue show');
        $file = $this->dir . '/queue-show.json';
        file_put_contents($file, json_encode(['t' => microtime(true) - CcAsteriskSnapshot::LIFETIME - 1, 'lines' => ['old']]));
        $this->assertSame(['answer 2 for queue show'], CcAsteriskSnapshot::lines('queue show'));
    }

    public function testAFailedCommandIsNotKept(): void
    {
        $this->exit = 1;
        CcAsteriskSnapshot::lines('queue show');
        CcAsteriskSnapshot::lines('queue show');
        $this->assertCount(2, $this->ran, 'Asterisk down: every read asks again');
        $this->assertFileDoesNotExist($this->dir . '/queue-show.json');
    }

    public function testAFolderThatCannotBeUsedStillRunsTheCommand(): void
    {
        CcAsteriskSnapshot::$dir = '/proc/zz_no_such_folder/cc';
        $this->assertSame(['answer 1 for queue show'], CcAsteriskSnapshot::lines('queue show'));
        $this->assertSame(['answer 2 for queue show'], CcAsteriskSnapshot::lines('queue show'));
    }

    public function testOnlyTheTwoPolledCommandsCanRun(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CcAsteriskSnapshot::lines('core stop now');
    }
}
