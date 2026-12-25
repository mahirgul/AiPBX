<?php
/**
 * Single entry point for operations that need root.
 *
 * The portal never calls a system tool (systemctl, postconf, firewall-cmd,
 * fail2ban-client) through sudo directly; everything goes through
 * `aipbx-priv`, which install.sh installs into /usr/local/sbin and which
 * validates its arguments against a whitelist (source: conf/sbin/aipbx-priv).
 * sudoers opens only this script to www-data.
 */

class PrivHelper {
    const BIN = '/usr/local/sbin/aipbx-priv';

    /** Tests only: answers in place of aipbx-priv, fn(array $args, ?string $input): array{success, output}. */
    public static ?\Closure $fake = null;

    /**
     * @param string[] $args aipbx-priv subcommand and its arguments (e.g. ['fw', 'list-all'])
     * @param ?string $input what the command reads from stdin: a secret goes this way, as a
     *                       command line can be read by every local user
     * @return array{success: bool, output: string}
     */
    public static function run(array $args, ?string $input = null): array {
        if (self::$fake !== null) {
            return (self::$fake)($args, $input);
        }
        $cleanArgs = [];
        foreach ($args as $arg) {
            $s = (string) $arg;
            if (str_contains($s, "\0")) {
                return ['success' => false, 'output' => 'Invalid argument'];
            }
            $cleanArgs[] = $s;
        }
        // In production always invoke /usr/bin/sudo by absolute path; under asterisk_test
        // CLI tests allow PATH resolution so unit-test sudo stubs can intercept cleanly.
        $sudoBin = (PHP_SAPI === 'cli' && getenv('DB_NAME') === 'asterisk_test') ? 'sudo' : '/usr/bin/sudo';
        $cmd = array_merge([$sudoBin, '-n', self::BIN], $cleanArgs);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['success' => false, 'output' => ''];
        }

        $toWrite = $input ?? '';
        $writeOffset = 0;
        $writeLen = strlen($toWrite);
        if ($writeLen === 0) {
            fclose($pipes[0]);
            $pipes[0] = null;
        } else {
            stream_set_blocking($pipes[0], false);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        while ($pipes[0] !== null || $pipes[1] !== null || $pipes[2] !== null) {
            $read = array_values(array_filter([$pipes[1], $pipes[2]], static fn($p) => is_resource($p)));
            $write = is_resource($pipes[0]) ? [$pipes[0]] : [];
            $except = null;
            if ($read === [] && $write === []) {
                break;
            }
            $ready = @stream_select($read, $write, $except, 1, 0);
            if ($ready === false) {
                break;
            }
            if ($write !== []) {
                $chunk = substr($toWrite, $writeOffset, 8192);
                $written = @fwrite($pipes[0], $chunk);
                if ($written === false) {
                    fclose($pipes[0]);
                    $pipes[0] = null;
                } else {
                    $writeOffset += $written;
                    if ($writeOffset >= $writeLen) {
                        fclose($pipes[0]);
                        $pipes[0] = null;
                    }
                }
            }
            foreach ([1 => 'stdout', 2 => 'stderr'] as $idx => $bufName) {
                if (is_resource($pipes[$idx]) && in_array($pipes[$idx], $read, true)) {
                    $data = @fread($pipes[$idx], 8192);
                    if ($data !== false && $data !== '') {
                        if ($bufName === 'stdout') {
                            $stdout .= $data;
                        } else {
                            $stderr .= $data;
                        }
                    }
                    if ($data === '' && feof($pipes[$idx])) {
                        fclose($pipes[$idx]);
                        $pipes[$idx] = null;
                    }
                }
            }
        }
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        $exit = proc_close($proc);
        $combined = $stdout . ($stderr !== '' ? ($stdout !== '' && !str_ends_with($stdout, "\n") ? "\n" : '') . $stderr : '');
        return ['success' => $exit === 0, 'output' => rtrim($combined, "\n")];
    }
}
