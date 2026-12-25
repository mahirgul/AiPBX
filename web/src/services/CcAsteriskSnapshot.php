<?php
/**
 * What Asterisk says about the queues and the channels, for the call-center screens that ask every few seconds.
 *
 * Every agent's browser polls `queue show` and `core show channels concise` and the answer is the same for all of
 * them, but each request used to start its own `asterisk -rx` process. Here the first request in a short window
 * runs the command and writes the lines down; the others read them. Only these two commands can run through it.
 *
 * A mutating action calls invalidate() when it ends, so an agent who has just logged in or paused sees it on the
 * next refresh. AMI changes also invalidate it before the Go service wakes the browser.
 * If the folder cannot be used the command simply runs, so a broken cache never breaks a screen.
 */
final class CcAsteriskSnapshot
{
    /** Seconds an answer is reused between events. */
    public const LIFETIME = 1.5;

    /** The only commands that may run here, and the file each one is kept in. */
    private const COMMANDS = [
        'queue show' => 'queue-show',
        'core show channels concise' => 'channels-concise',
    ];

    /** For tests: where the answers are kept, and how a command is run (returns [lines, exit code]). */
    public static ?string $dir = null;
    /** @var (callable(string): array{0: list<string>, 1: int})|null */
    public static $runner = null;

    /** @return list<string> the lines the command printed (empty when Asterisk could not be asked) */
    public static function lines(string $command): array
    {
        if (!isset(self::COMMANDS[$command])) {
            throw new InvalidArgumentException('Not a snapshot command: ' . $command);
        }
        $dir = self::dir();
        if (is_link($dir)) {
            return self::run($command)[0];
        }
        $file = $dir . '/' . self::COMMANDS[$command] . '.json';
        if (is_link($file) || is_link($file . '.lock')) {
            return self::run($command)[0];
        }
        $fresh = self::read($file);
        if ($fresh !== null) {
            return $fresh;
        }

        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            return self::run($command)[0];
        }
        // One request asks Asterisk; the others wait for its answer, but not for long if it is stuck.
        $held = false;
        for ($i = 0; $i < 100 && !($held = flock($lock, LOCK_EX | LOCK_NB)); $i++) {
            usleep(20000);
            if (($fresh = self::read($file)) !== null) {
                fclose($lock);
                return $fresh;
            }
        }
        try {
            if ($held && ($fresh = self::read($file)) !== null) {
                return $fresh;
            }
            $started = microtime(true);
            [$lines, $exit] = self::run($command);
            clearstatcache(true, $file);
            if ($held && $exit === 0 && !is_link($file)) {
                $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
                if (@file_put_contents($tmp, json_encode(['t' => $started, 'lines' => $lines])) !== false) {
                    @chmod($tmp, 0660);
                    @rename($tmp, $file);
                }
            }
            return $lines;
        } finally {
            fclose($lock);
        }
    }

    /** Forget the answers: the next read asks Asterisk again. */
    public static function invalidate(): void
    {
        $dir = self::dir();
        if (is_link($dir)) {
            return;
        }
        $marker = $dir . '/invalidated';
        if (!is_link($marker)) {
            $tmp = $marker . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (@file_put_contents($tmp, sprintf('%.6F', microtime(true))) !== false) {
                @chmod($tmp, 0660);
                @rename($tmp, $marker);
            }
        }
        foreach (self::COMMANDS as $name) {
            $target = $dir . '/' . $name . '.json';
            if (!is_link($target)) {
                @unlink($target);
            }
        }
    }

    /** @return list<string>|null the kept lines, or null when there are none or they are too old */
    private static function read(string $file): ?array
    {
        if (is_link($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || !isset($data['t'], $data['lines']) || !is_array($data['lines'])) {
            return null;
        }
        $started = (float) $data['t'];
        $age = microtime(true) - $started;
        $invPath = dirname($file) . '/invalidated';
        $invalidated = is_link($invPath) ? 0.0 : (float) @file_get_contents($invPath);
        return ($started > $invalidated && $age >= 0 && $age < self::LIFETIME) ? $data['lines'] : null;
    }

    /** @return array{0: list<string>, 1: int} */
    private static function run(string $command): array
    {
        if (self::$runner !== null) {
            return (self::$runner)($command);
        }
        if (getenv('AIPBX_NO_ASTERISK')) {
            return [[], 0];
        }
        $lines = [];
        $exit = 1;
        @exec('timeout -k 2 5 asterisk -rx ' . escapeshellarg($command), $lines, $exit);
        return [$lines, $exit];
    }

    private static function dir(): string
    {
        $dir = self::$dir ?? (is_dir('/var/lib/aipbx') ? '/var/lib/aipbx/cc-snapshot' : sys_get_temp_dir() . '/aipbx_cc_snapshot');
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }
}
