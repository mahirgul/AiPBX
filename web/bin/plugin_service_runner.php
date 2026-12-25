#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Isolated per-plugin Unix-socket HTTP/1.1 runner for `runtime: "php"` plugins.
 *
 * Launched by systemd unit `aipbx-plugin-<slug>.service` (or directly in unit tests):
 *   php web/bin/plugin_service_runner.php --plugin=<slug> --entry=<path> [--socket=<path>] [--token-file=<path>]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const RUNNER_MAX_HEADER_BYTES = 65536;
const RUNNER_MAX_BODY_BYTES = 20971520;
const RUNNER_HEADER_DEADLINE_SEC = 5.0;
const RUNNER_TOTAL_DEADLINE_SEC = 15.0;

/**
 * @return array{plugin: string, entry: string, socket: string, token_file: string}
 */
function runnerParseArgs(array $argv): array
{
    $opts = [
        'plugin'     => (string)(getenv('AIPBX_PLUGIN_SLUG') ?: ''),
        'entry'      => '',
        'socket'     => (string)(getenv('AIPBX_PLUGIN_SOCKET') ?: ''),
        'token_file' => '',
    ];

    foreach (array_slice($argv, 1) as $arg) {
        if (!is_string($arg)) {
            continue;
        }
        if (str_starts_with($arg, '--plugin=')) {
            $opts['plugin'] = substr($arg, 9);
        } elseif (str_starts_with($arg, '--entry=')) {
            $opts['entry'] = substr($arg, 8);
        } elseif (str_starts_with($arg, '--socket=')) {
            $opts['socket'] = substr($arg, 9);
        } elseif (str_starts_with($arg, '--token-file=')) {
            $opts['token_file'] = substr($arg, 13);
        }
    }

    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $opts['plugin'])) {
        fwrite(STDERR, "Invalid or missing --plugin slug.\n");
        exit(64);
    }
    if ($opts['entry'] === '' || !is_file($opts['entry'])) {
        fwrite(STDERR, "Plugin entry file not found: {$opts['entry']}\n");
        exit(64);
    }
    if ($opts['socket'] === '') {
        $opts['socket'] = '/run/aipbx-plugins/' . $opts['plugin'] . '/plugin.sock';
    }
    if ($opts['token_file'] === '') {
        $credDir = getenv('CREDENTIALS_DIRECTORY');
        if (is_string($credDir) && $credDir !== '') {
            $opts['token_file'] = rtrim($credDir, '/') . '/api_token';
        }
    }

    return $opts;
}

function runnerReadToken(string $tokenFile): string
{
    if ($tokenFile === '' || !is_file($tokenFile) || !is_readable($tokenFile)) {
        fwrite(STDERR, "Plugin API token file unavailable.\n");
        exit(1);
    }
    $token = trim((string)file_get_contents($tokenFile));
    if ($token === '') {
        fwrite(STDERR, "Plugin API token is empty.\n");
        exit(1);
    }
    return $token;
}

/**
 * Convert dotted/snake/kebab event name (e.g. `call.ended`) to `onCallEnded`.
 */
function runnerCamelHook(string $name): string
{
    $parts = preg_split('/[._-]+/', $name) ?: [];
    $camel = '';
    foreach ($parts as $p) {
        if ($p !== '') {
            $camel .= ucfirst(strtolower($p));
        }
    }
    return $camel !== '' ? ('on' . $camel) : $name;
}

/**
 * Convert `onCallEnded` to `call.ended` for bidirectional lookup.
 */
function runnerDottedHook(string $name): string
{
    if (!str_starts_with($name, 'on') || strlen($name) <= 2) {
        return $name;
    }
    $rest = substr($name, 2);
    $snake = (string)preg_replace('/(?<!^)[A-Z]/', '.$0', $rest);
    return strtolower($snake);
}

function runnerHttpReason(int $status): string
{
    return match ($status) {
        200 => 'OK',
        201 => 'Created',
        204 => 'No Content',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        408 => 'Request Timeout',
        413 => 'Payload Too Large',
        431 => 'Request Header Fields Too Large',
        default => $status >= 500 ? 'Internal Server Error' : 'OK',
    };
}

/**
 * @param resource $conn
 * @param array<string, string> $headers
 */
function runnerWriteResponse($conn, int $status, string $body, array $headers = []): void
{
    $normalized = [];
    foreach ($headers as $k => $v) {
        $cleanK = str_replace(["\r", "\n"], '', (string)$k);
        $cleanV = str_replace(["\r", "\n"], '', (string)$v);
        if ($cleanK !== '') {
            $normalized[strtolower($cleanK)] = [$cleanK, $cleanV];
        }
    }
    if (!isset($normalized['content-type'])) {
        $normalized['content-type'] = ['Content-Type', 'application/json; charset=utf-8'];
    }
    $normalized['content-length'] = ['Content-Length', (string)strlen($body)];
    $normalized['connection'] = ['Connection', 'close'];

    $out = "HTTP/1.1 {$status} " . runnerHttpReason($status) . "\r\n";
    foreach ($normalized as [$name, $val]) {
        $out .= "{$name}: {$val}\r\n";
    }
    $out .= "\r\n" . $body;
    $total = strlen($out);
    $written = 0;
    $stalls = 0;
    while ($written < $total) {
        $n = @fwrite($conn, substr($out, $written, 65536));
        if ($n === false) {
            break;
        }
        if ($n === 0) {
            $meta = stream_get_meta_data($conn);
            if (!empty($meta['timed_out']) || !empty($meta['eof']) || ++$stalls >= 5) {
                break;
            }
            usleep(1000);
            continue;
        }
        $stalls = 0;
        $written += $n;
    }
}

/**
 * @param resource $conn
 * @param array<string, mixed> $payload
 * @param array<string, string> $headers
 */
function runnerWriteJson($conn, int $status, array $payload, array $headers = []): void
{
    $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $headers['Content-Type'] = 'application/json; charset=utf-8';
    runnerWriteResponse($conn, $status, $json, $headers);
}

/**
 * @param resource $conn
 * @return array{ok: bool, status?: int, error?: string, method?: string, target?: string, headers?: array<string, string>, body?: string}
 */
function runnerReadHttpRequest($conn): array
{
    $startedAt = microtime(true);
    $headerDeadline = $startedAt + RUNNER_HEADER_DEADLINE_SEC;
    $totalDeadline = $startedAt + RUNNER_TOTAL_DEADLINE_SEC;
    stream_set_timeout($conn, 5);
    $buf = '';
    $headerEnd = false;
    while (strlen($buf) < RUNNER_MAX_HEADER_BYTES) {
        $rem = $headerDeadline - microtime(true);
        if ($rem <= 0) {
            return ['ok' => false, 'status' => 408, 'error' => 'Header read timeout'];
        }
        $sec = (int)floor($rem);
        $usec = (int)(($rem - $sec) * 1000000);
        stream_set_timeout($conn, max(0, $sec), max(1000, $usec));
        $chunk = fread($conn, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $buf .= $chunk;
        $pos = strpos($buf, "\r\n\r\n");
        if ($pos !== false) {
            $headerEnd = $pos;
            break;
        }
    }
    if ($headerEnd === false) {
        if (microtime(true) >= $headerDeadline) {
            return ['ok' => false, 'status' => 408, 'error' => 'Header read timeout'];
        }
        if (strlen($buf) >= RUNNER_MAX_HEADER_BYTES) {
            return ['ok' => false, 'status' => 431, 'error' => 'Headers too large'];
        }
        return ['ok' => false, 'status' => 400, 'error' => 'Malformed HTTP request'];
    }

    $head = substr($buf, 0, $headerEnd);
    $rest = substr($buf, $headerEnd + 4);
    $lines = explode("\r\n", $head);
    $reqLine = array_shift($lines);
    if ($reqLine === '') {
        return ['ok' => false, 'status' => 400, 'error' => 'Missing request line'];
    }
    $parts = explode(' ', $reqLine, 3);
    if (count($parts) < 2) {
        return ['ok' => false, 'status' => 400, 'error' => 'Invalid request line'];
    }
    $method = strtoupper(trim($parts[0]));
    $target = trim($parts[1]);

    $headers = [];
    foreach ($lines as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$hk, $hv] = explode(':', $line, 2);
        $headers[strtolower(trim($hk))] = trim($hv);
    }

    $body = '';
    $te = strtolower($headers['transfer-encoding'] ?? '');
    if (str_contains($te, 'chunked')) {
        $raw = $rest;
        $chunks = 0;
        while (true) {
            if (++$chunks > 100000) {
                return ['ok' => false, 'status' => 400, 'error' => 'Too many chunks'];
            }
            while (!str_contains($raw, "\r\n")) {
                $rem = $totalDeadline - microtime(true);
                if ($rem <= 0) {
                    return ['ok' => false, 'status' => 408, 'error' => 'Request body timeout'];
                }
                $sec = (int)floor($rem);
                $usec = (int)(($rem - $sec) * 1000000);
                stream_set_timeout($conn, max(0, $sec), max(1000, $usec));
                $more = fread($conn, 8192);
                if ($more === false || $more === '') {
                    return ['ok' => false, 'status' => 400, 'error' => 'Incomplete chunked body'];
                }
                $raw .= $more;
                if (strlen($raw) > RUNNER_MAX_BODY_BYTES) {
                    return ['ok' => false, 'status' => 413, 'error' => 'Body too large'];
                }
            }
            $crlf = strpos($raw, "\r\n");
            if ($crlf === false) {
                return ['ok' => false, 'status' => 400, 'error' => 'Invalid chunk header'];
            }
            $sizeHex = trim(explode(';', substr($raw, 0, $crlf), 2)[0]);
            // Guard against 64-bit integer overflow (e.g. 8000000000000000 -> negative int).
            if ($sizeHex === '' || strlen($sizeHex) > 7 || !ctype_xdigit($sizeHex)) {
                return ['ok' => false, 'status' => 400, 'error' => 'Invalid chunk size'];
            }
            $chunkLen = (int)hexdec($sizeHex);
            if ($chunkLen < 0 || $chunkLen > RUNNER_MAX_BODY_BYTES) {
                return ['ok' => false, 'status' => 413, 'error' => 'Body too large'];
            }
            $raw = substr($raw, $crlf + 2);
            if ($chunkLen === 0) {
                break;
            }
            if (strlen($body) + $chunkLen > RUNNER_MAX_BODY_BYTES) {
                return ['ok' => false, 'status' => 413, 'error' => 'Body too large'];
            }
            while (strlen($raw) < $chunkLen + 2) {
                $rem = $totalDeadline - microtime(true);
                if ($rem <= 0) {
                    return ['ok' => false, 'status' => 408, 'error' => 'Request body timeout'];
                }
                $sec = (int)floor($rem);
                $usec = (int)(($rem - $sec) * 1000000);
                stream_set_timeout($conn, max(0, $sec), max(1000, $usec));
                $more = fread($conn, min(65536, ($chunkLen + 2) - strlen($raw)));
                if ($more === false || $more === '') {
                    return ['ok' => false, 'status' => 400, 'error' => 'Truncated chunk'];
                }
                $raw .= $more;
            }
            if (substr($raw, $chunkLen, 2) !== "\r\n") {
                return ['ok' => false, 'status' => 400, 'error' => 'Malformed chunk terminator'];
            }
            $body .= substr($raw, 0, $chunkLen);
            $raw = substr($raw, $chunkLen + 2);
        }
    } elseif (isset($headers['content-length'])) {
        if (!ctype_digit($headers['content-length']) || strlen($headers['content-length']) > 10) {
            return ['ok' => false, 'status' => 400, 'error' => 'Invalid Content-Length'];
        }
        $len = (int)$headers['content-length'];
        if ($len < 0 || $len > RUNNER_MAX_BODY_BYTES) {
            return ['ok' => false, 'status' => 413, 'error' => 'Body too large'];
        }
        $body = $rest;
        while (strlen($body) < $len) {
            $rem = $totalDeadline - microtime(true);
            if ($rem <= 0) {
                return ['ok' => false, 'status' => 408, 'error' => 'Request body timeout'];
            }
            $sec = (int)floor($rem);
            $usec = (int)(($rem - $sec) * 1000000);
            stream_set_timeout($conn, max(0, $sec), max(1000, $usec));
            $more = fread($conn, min(65536, $len - strlen($body)));
            if ($more === false || $more === '') {
                break;
            }
            $body .= $more;
        }
        if (strlen($body) < $len) {
            return ['ok' => false, 'status' => 400, 'error' => 'Incomplete request body'];
        }
        if (strlen($body) > $len) {
            $body = substr($body, 0, $len);
        }
    }

    return [
        'ok'      => true,
        'method'  => $method,
        'target'  => $target,
        'headers' => $headers,
        'body'    => $body,
    ];
}

/**
 * @param array<string, mixed> $hooks
 */
function runnerResolveHook(array $hooks, string $hookName): ?callable
{
    if (isset($hooks[$hookName]) && is_callable($hooks[$hookName])) {
        return $hooks[$hookName];
    }
    $camel = runnerCamelHook($hookName);
    if (isset($hooks[$camel]) && is_callable($hooks[$camel])) {
        return $hooks[$camel];
    }
    $dotted = runnerDottedHook($hookName);
    if (isset($hooks[$dotted]) && is_callable($hooks[$dotted])) {
        return $hooks[$dotted];
    }
    if (isset($hooks['*']) && is_callable($hooks['*'])) {
        return $hooks['*'];
    }
    return null;
}

$rawArgv = $_SERVER['argv'] ?? [];
$cliArgv = is_array($rawArgv) ? array_map('strval', array_values($rawArgv)) : [];
$opts = runnerParseArgs($cliArgv);
$apiToken = runnerReadToken($opts['token_file']);
$slug = $opts['plugin'];
$socketPath = $opts['socket'];
$socketDir = dirname($socketPath);
if (!is_dir($socketDir) && !mkdir($socketDir, 0750, true)) {
    fwrite(STDERR, "Could not create socket directory: {$socketDir}\n");
    exit(1);
}

// Load the isolated plugin definition once at boot
$loaded = require $opts['entry'];
$hooks = [];
$httpHandler = null;
$fallbackCallable = null;

if (is_array($loaded)) {
    if (isset($loaded['hooks']) && is_array($loaded['hooks'])) {
        foreach ($loaded['hooks'] as $hk => $fn) {
            if (is_callable($fn)) {
                $hooks[(string)$hk] = $fn;
            }
        }
    }
    if (isset($loaded['http'])) {
        $httpHandler = $loaded['http'];
    } elseif (isset($loaded['routes']) && is_array($loaded['routes'])) {
        $httpHandler = $loaded['routes'];
    }
} elseif (is_callable($loaded)) {
    $fallbackCallable = $loaded;
}

if (file_exists($socketPath) || is_link($socketPath)) {
    if (is_dir($socketPath) && !is_link($socketPath)) {
        fwrite(STDERR, "Socket path is a directory: {$socketPath}\n");
        exit(1);
    }
    @unlink($socketPath);
}

$errno = 0;
$errstr = '';
$oldUmask = umask(0117);
try {
    $server = @stream_socket_server('unix://' . $socketPath, $errno, $errstr);
} finally {
    umask($oldUmask);
}
if ($server === false) {
    fwrite(STDERR, "Failed to bind Unix socket {$socketPath}: {$errstr} ({$errno})\n");
    exit(1);
}
@chmod($socketPath, 0660);

$running = true;
$cleanup = static function () use (&$server, $socketPath): void {
    if (is_resource($server)) {
        @fclose($server);
        $server = null;
    }
    if (file_exists($socketPath) && !is_dir($socketPath)) {
        @unlink($socketPath);
    }
};
register_shutdown_function($cleanup);

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $stop = static function () use (&$running): void {
        $running = false;
    };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGINT, $stop);
}

$context = [
    'slug'      => $slug,
    'state_dir' => (string)(getenv('AIPBX_PLUGIN_STATE_DIR') ?: ''),
];

while ($running && is_resource($server)) {
    $read = [$server];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, 250000);
    if ($ready === false || $ready === 0) {
        continue;
    }
    $conn = @stream_socket_accept($server, 0);
    if (!is_resource($conn)) {
        continue;
    }

    try {
        $req = runnerReadHttpRequest($conn);
        if (!$req['ok']) {
            runnerWriteJson($conn, (int)($req['status'] ?? 400), ['ok' => false, 'error' => (string)($req['error'] ?? 'Bad Request')]);
            continue;
        }

        $headers = $req['headers'] ?? [];
        $provided = trim((string)($headers['x-aipbx-plugin-token'] ?? ''));
        if ($provided === '' || !hash_equals($apiToken, $provided)) {
            runnerWriteJson($conn, 401, ['ok' => false, 'error' => 'Unauthorized']);
            continue;
        }

        $method = (string)($req['method'] ?? 'GET');
        $target = (string)($req['target'] ?? '/');
        $urlParts = parse_url($target);
        $rawPath = is_array($urlParts) ? (string)($urlParts['path'] ?? '/') : '/';
        $path = '/' . ltrim($rawPath, '/');
        $queryString = is_array($urlParts) ? (string)($urlParts['query'] ?? '') : '';
        $query = [];
        parse_str($queryString, $query);
        $body = (string)($req['body'] ?? '');
        $decodedJson = null;
        if ($body !== '') {
            $tmpJson = json_decode($body, true);
            if (is_array($tmpJson)) {
                $decodedJson = $tmpJson;
            }
        }

        $isPublicProxy = trim((string)($headers['x-aipbx-public-proxy'] ?? '')) !== '';
        if ($isPublicProxy && preg_match('#^/(?:hook|healthz)(?:/|$)#i', $path) === 1) {
            runnerWriteJson($conn, 403, ['ok' => false, 'error' => 'Forbidden on public proxy']);
            continue;
        }

        if ($method === 'GET' && $path === '/healthz') {
            runnerWriteJson($conn, 200, ['ok' => true, 'slug' => $slug, 'pid' => getmypid()]);
            continue;
        }

        if ($method === 'POST' && preg_match('#^/hook/([A-Za-z0-9_.:*-]{1,64})$#', $path, $hm)) {
            $hookName = $hm[1];
            $payload = $decodedJson ?? [];
            $handler = runnerResolveHook($hooks, $hookName);
            if ($handler !== null) {
                $res = $handler($payload, $context);
                if (is_array($res)) {
                    runnerWriteJson($conn, 200, $res);
                } else {
                    runnerWriteJson($conn, 200, ['ok' => true, 'result' => $res]);
                }
            } elseif ($fallbackCallable !== null) {
                $res = $fallbackCallable('hook', $hookName, $payload, $context);
                runnerWriteJson($conn, 200, is_array($res) ? $res : ['ok' => true, 'result' => $res]);
            } else {
                runnerWriteJson($conn, 404, ['ok' => false, 'error' => "Unknown hook: {$hookName}"]);
            }
            continue;
        }

        $requestObj = [
            'method'       => $method,
            'path'         => $path,
            'query'        => $query,
            'query_string' => $queryString,
            'headers'      => $headers,
            'body'         => $body,
            'json'         => $decodedJson,
        ];

        $matchedRoute = null;
        if (is_callable($httpHandler)) {
            $matchedRoute = $httpHandler;
        } elseif (is_array($httpHandler)) {
            $methodPath = $method . ' ' . $path;
            if (isset($httpHandler[$methodPath]) && is_callable($httpHandler[$methodPath])) {
                $matchedRoute = $httpHandler[$methodPath];
            } elseif (isset($httpHandler[$path]) && is_callable($httpHandler[$path])) {
                $matchedRoute = $httpHandler[$path];
            } elseif (isset($httpHandler['*']) && is_callable($httpHandler['*'])) {
                $matchedRoute = $httpHandler['*'];
            }
        }

        if ($matchedRoute !== null) {
            $res = $matchedRoute($requestObj, $context);
        } elseif ($fallbackCallable !== null) {
            $res = $fallbackCallable('http', $path, $requestObj, $context);
        } else {
            runnerWriteJson($conn, 404, ['ok' => false, 'error' => 'Not found']);
            continue;
        }

        if (is_array($res) && (array_key_exists('status', $res) || array_key_exists('body', $res))) {
            $status = (int)($res['status'] ?? 200);
            $respHeaders = is_array($res['headers'] ?? null) ? $res['headers'] : [];
            $respBody = $res['body'] ?? '';
            if (is_array($respBody)) {
                runnerWriteJson($conn, $status, $respBody, $respHeaders);
            } else {
                if (!isset($respHeaders['Content-Type']) && !isset($respHeaders['content-type'])) {
                    $respHeaders['Content-Type'] = 'text/plain; charset=utf-8';
                }
                runnerWriteResponse($conn, $status, (string)$respBody, $respHeaders);
            }
        } elseif (is_array($res)) {
            runnerWriteJson($conn, 200, $res);
        } else {
            runnerWriteResponse($conn, 200, (string)$res, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
    } catch (\Throwable $e) {
        if (defined('STDERR')) {
            @fwrite(STDERR, '[' . $slug . '] Unhandled plugin error: ' . $e->getMessage() . "\n");
        }
        runnerWriteJson($conn, 500, ['ok' => false, 'error' => 'Internal plugin error']);
    } finally {
        @fclose($conn);
    }
}

$cleanup();
exit(0);
