<?php

declare(strict_types=1);

/**
 * aipbx-agi: FastAGI service for AGI scripts written in the portal.
 *
 * Listens on 127.0.0.1:4573 only (systemd unit aipbx-agi, as root). For each
 * connection it reads the AGI environment Asterisk sends, finds the active
 * script named in the request, and runs it in the scheduled-task sandbox
 * (as aipbx-task: read-only system, no home folders, no portal or Asterisk
 * files, memory/CPU/time limits, no network unless the script has it). The
 * script talks plain AGI on stdin/stdout, like a script in agi-bin; this
 * service passes the bytes both ways until either side closes.
 *
 * Request: agi://127.0.0.1:4573/<name>[?ignored], arguments as usual.
 *
 * Only Asterisk may connect (AgiScriptService::peerIsAsterisk(), the connecting socket's owner
 * as the kernel reports it): any other local process (a compromised www-data, a plugin) is
 * closed before a child is forked, so it can neither start scripts with a forged caller ID or
 * arguments nor take the 32 slots.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/ScheduledTaskRunner.php';
require_once dirname(__DIR__) . '/src/services/AgiScriptService.php';

const AGI_RUN_DIR = '/run/aipbx-agi';
const AGI_MAX_ENV = 16384;
const AGI_ENV_TIMEOUT_SEC = 5.0;
const AGI_MAX_CHILDREN = 32;
const AGI_MAX_CMD_LINE = 8192;

function agiLog(string $msg): void
{
    fwrite(STDERR, $msg . "\n");
}

function agiSanitizeName(string $name): string
{
    return (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($name));
}

/**
 * Reliable write helper for non-blocking pipes/sockets with bounded deadline.
 *
 * @param resource $stream
 */
function agiWriteAll($stream, string $data, float $timeoutSec = 2.0): bool
{
    $len = strlen($data);
    $written = 0;
    $deadline = microtime(true) + $timeoutSec;
    while ($written < $len) {
        $n = @fwrite($stream, substr($data, $written));
        if ($n === false) {
            return false;
        }
        if ($n === 0) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            $r = null;
            $w = [$stream];
            $e = null;
            if (@stream_select($r, $w, $e, 0, 100000) === false) {
                return false;
            }
            continue;
        }
        $written += $n;
    }
    return true;
}

/** A root-owned folder of the given mode; null when it is not one (a link, someone else's). */
function agiRootDir(string $dir, int $mode): ?string
{
    if (!is_dir($dir) && !@mkdir($dir, $mode, true)) {
        return null;
    }
    clearstatcache();
    $st = @lstat($dir);
    if ($st === false || is_link($dir) || $st['uid'] !== 0 || ($st['mode'] & 0777) !== $mode) {
        return null;
    }
    return $dir;
}

/**
 * The script's own working folder, the only place it may write (kept between calls):
 * agi-<id> beside the scheduled tasks' folders, so the sandbox hides every other one.
 */
function agiWorkDir(int $id): ?string
{
    if (agiRootDir(ScheduledTaskRunner::BASE_DIR, 0755) === null) {
        return null;
    }
    $dir = ScheduledTaskRunner::BASE_DIR . '/agi-' . $id;
    if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
        return null;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0750)) {
        return null;
    }
    $u = ScheduledTaskRunner::USER;
    return (@chown($dir, $u) && @chgrp($dir, $u) && @chmod($dir, 0750)) ? $dir : null;
}

/**
 * Reads the environment block (lines up to the empty one).
 *
 * @param resource $conn
 */
function agiReadEnv($conn): ?string
{
    $env = '';
    $deadline = microtime(true) + AGI_ENV_TIMEOUT_SEC;
    stream_set_timeout($conn, (int) ceil(AGI_ENV_TIMEOUT_SEC));
    while (microtime(true) < $deadline) {
        $remaining = max(0.05, $deadline - microtime(true));
        $sec = (int) floor($remaining);
        $usec = (int) (($remaining - $sec) * 1_000_000);
        stream_set_timeout($conn, $sec, $usec);
        $line = fgets($conn, 4096);
        if ($line === false) {
            return null;
        }
        $env .= $line;
        if (strlen($env) > AGI_MAX_ENV) {
            return null;
        }
        if (rtrim($line, "\r\n") === '') {
            return $env;
        }
    }
    return null;
}

/** The script name of the request: "agi_network_script: name?x" or the request URL's path. */
function agiScriptName(string $env): string
{
    if (preg_match('/^agi_network_script:\s*([^\s?\/]+)/m', $env, $m)) {
        return strtolower($m[1]);
    }
    if (preg_match('#^agi_request:\s*agi://[^/\s]+/([^\s?/]+)#m', $env, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

/**
 * One call: runs the script in the sandbox and joins its stdio to the connection.
 *
 * @param resource $conn
 */
function agiHandle($conn, bool $isPortalTest = false): void
{
    $env = agiReadEnv($conn);
    if ($env === null) {
        return;
    }
    if ($isPortalTest) {
        if (!AgiScriptService::verifyTestAuth($env)) {
            agiLog('portal AGI test rejected: invalid or missing HMAC');
            agiWriteAll($conn, "VERBOSE \"aipbx-agi: unauthorized\" 1\n");
            return;
        }
        $env = AgiScriptService::stripTestAuthHeaders($env);
    }
    $name = agiSanitizeName(agiScriptName($env));
    $script = $name === '' ? null : AgiScriptService::findActiveByName($name);
    if (!$script) {
        agiLog("unknown or inactive script: {$name}");
        agiWriteAll($conn, "VERBOSE \"aipbx-agi: no active script {$name}\" 1\n");
        return;
    }
    $problem = ScheduledTaskRunner::sandboxProblem();
    $runDir = agiRootDir(AGI_RUN_DIR, 0711);
    $work = agiWorkDir((int) $script['id']);
    if ($problem !== null || $runDir === null || $work === null) {
        agiLog("cannot run {$name}: " . ($problem ?? 'folder'));
        return;
    }
    $ext = ['php' => 'php', 'python' => 'py'][$script['language']] ?? 'sh';
    $file = $runDir . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
    $fh = @fopen($file, 'x');
    if ($fh === false) {
        return;
    }
    $wrote = fwrite($fh, (string) $script['content']);
    fclose($fh);
    if ($wrote === false) {
        @unlink($file);
        return;
    }
    if (@chgrp($file, ScheduledTaskRunner::USER)) {
        @chmod($file, 0440);
    } else {
        @chmod($file, 0444);
    }

    $task = [
        'id' => (int) $script['id'], 'timeout_sec' => (int) $script['timeout_sec'], 'memory_limit_mb' => (int) $script['memory_mb'],
        'cpu_limit_pct' => 50, 'network_access' => (int) $script['network_access'],
    ];
    $cmd = ScheduledTaskRunner::sandboxCommand($task, getmypid() ?: random_int(1, 1 << 30), $work, $file,
        ScheduledTaskRunner::interpreter((string) $script['language']), 'aipbx-agi-');
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work);
    if (!is_resource($proc)) {
        @unlink($file);
        return;
    }

    $exit = -1;
    try {
        agiWriteAll($pipes[0], $env, 2.0);
        agiPump($conn, $pipes, (int) $script['timeout_sec'] + 5, $name);
    } finally {
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        $status = proc_get_status($proc);
        if (!empty($status['running'])) {
            @proc_terminate($proc, 15);
            usleep(100000);
            $status = proc_get_status($proc);
            if (!empty($status['running'])) {
                @proc_terminate($proc, 9);
            }
        }
        $exit = proc_close($proc);
        @unlink($file);
    }
    if ($exit !== 0) {
        agiLog("{$name} exited with {$exit}");
    }
}

/**
 * Line-buffered AGI command proxy enforcing AgiScriptService::isCommandAllowed()
 * so a sandboxed script cannot escape into Asterisk (EXEC System, GET FULL VARIABLE,
 * SET CONTEXT, DATABASE PUT, etc.).
 *
 * @param resource $conn
 * @param array<int, resource|null> $pipes
 */
function agiPump($conn, array &$pipes, int $limitSec, string $scriptName = ''): void
{
    stream_set_blocking($conn, false);
    foreach ([0, 1, 2] as $i) {
        if (isset($pipes[$i]) && is_resource($pipes[$i])) {
            stream_set_blocking($pipes[$i], false);
        }
    }
    $end = time() + $limitSec;
    $logged = 0;
    $open = [1 => true, 2 => true];
    $outBuf = '';
    while ($open[1] && time() < $end) {
        $read = [$conn];
        foreach ($open as $i => $on) {
            if ($on && isset($pipes[$i]) && is_resource($pipes[$i])) {
                $read[] = $pipes[$i];
            }
        }
        $w = $e = null;
        if (@stream_select($read, $w, $e, 1) === false) {
            return;
        }
        foreach ($read as $r) {
            $chunk = fread($r, 8192);
            if ($r === $conn) {
                if ($chunk === '' || $chunk === false) {
                    if (feof($conn)) {
                        if (is_resource($pipes[0] ?? null)) {
                            @fclose($pipes[0]);
                            $pipes[0] = null;
                        }
                        return;
                    }
                    continue;
                }
                if (is_resource($pipes[0] ?? null)) {
                    agiWriteAll($pipes[0], $chunk, 2.0);
                }
            } elseif ($r === ($pipes[1] ?? null)) {
                if ($chunk === '' || $chunk === false) {
                    $open[1] = !feof($r);
                    continue;
                }
                $outBuf .= $chunk;
                if (strlen($outBuf) > AGI_MAX_CMD_LINE * 2) {
                    agiLog("{$scriptName}: exceeded AGI command line limit; terminating");
                    return;
                }
                while (($nl = strpos($outBuf, "\n")) !== false) {
                    $line = rtrim(substr($outBuf, 0, $nl), "\r");
                    $outBuf = substr($outBuf, $nl + 1);
                    if ($line === '') {
                        continue;
                    }
                    if (!AgiScriptService::isCommandAllowed($line)) {
                        agiLog("{$scriptName}: blocked disallowed AGI command: " . substr($line, 0, 80));
                        if (is_resource($pipes[0] ?? null)) {
                            agiWriteAll($pipes[0], "510 Invalid or unknown command\n", 1.0);
                        }
                        continue;
                    }
                    if (!agiWriteAll($conn, $line . "\n", 2.0)) {
                        return;
                    }
                }
            } else {
                if ($chunk === '' || $chunk === false) {
                    $open[2] = !feof($r);
                    continue;
                }
                if ($logged < 4096) {
                    agiLog(rtrim(substr($chunk, 0, 4096 - $logged)));
                    $logged += strlen($chunk);
                }
            }
        }
    }
}

$server = @stream_socket_server('tcp://' . AgiScriptService::HOST . ':' . AgiScriptService::PORT, $errno, $errstr);
if (!$server) {
    agiLog("listen failed: {$errstr}");
    exit(1);
}
/** @var array<int, true> $children */
$children = [];
$reapChildren = static function () use (&$children): void {
    while (($done = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
        unset($children[$done]);
    }
};
pcntl_async_signals(true);
pcntl_signal(SIGCHLD, static function () use ($reapChildren): void {
    $reapChildren();
});
pcntl_signal(SIGTERM, static function () use (&$children): void {
    foreach (array_keys($children) as $childPid) {
        @posix_kill($childPid, SIGTERM);
    }
    exit(0);
});
agiLog('aipbx-agi listening on ' . AgiScriptService::HOST . ':' . AgiScriptService::PORT);

while (true) {
    $reapChildren();
    $conn = @stream_socket_accept($server, 1);
    if ($conn === false) {
        continue;
    }
    $reapChildren();
    $peer = (string) stream_socket_get_name($conn, true);
    $local = (string) stream_socket_get_name($conn, false);
    $isAsterisk = AgiScriptService::peerIsAsterisk($peer, $local);
    $isPortal = !$isAsterisk && AgiScriptService::peerIsPortal($peer, $local);
    if (!$isAsterisk && !$isPortal) {
        agiLog('connection not from ' . AgiScriptService::PEER_USER . '; closed');
        @fclose($conn);
        continue;
    }
    if (count($children) >= AGI_MAX_CHILDREN) {
        agiLog('concurrency limit reached (' . AGI_MAX_CHILDREN . '); rejecting connection');
        @fwrite($conn, "VERBOSE \"aipbx-agi: busy\" 1\n");
        @fclose($conn);
        continue;
    }
    $pid = pcntl_fork();
    if ($pid === 0) {
        fclose($server);
        pcntl_signal(SIGCHLD, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
        // Each child opens its own database connection.
        try {
            agiHandle($conn, $isPortal);
        } catch (\Throwable $e) {
            agiLog('error: ' . $e->getMessage());
        }
        @fclose($conn);
        exit(0);
    }
    if ($pid > 0) {
        $children[$pid] = true;
    }
    fclose($conn);
}
