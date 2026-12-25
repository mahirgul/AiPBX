<?php

declare(strict_types=1);

/**
 * Standalone HTTP/1.1-over-Unix-socket client for isolated per-plugin services.
 *
 * Intentionally has zero dependencies on PluginManager, DBHelper, or controllers
 * so the dependency graph stays strictly acyclic.
 */
final class PluginSocketClient
{
    public const DEFAULT_SOCKET_DIR = '/run/aipbx-plugins';
    public const DEFAULT_TOKEN_DIR = '/etc/aipbx/plugins';
    public const MAX_RESPONSE_BYTES = 16777216; // 16 MiB cap against OOM from misbehaving isolated plugins

    private string $socketBaseDir;
    private string $tokenBaseDir;

    public function __construct(
        string $socketBaseDir = self::DEFAULT_SOCKET_DIR,
        string $tokenBaseDir = self::DEFAULT_TOKEN_DIR
    ) {
        $this->socketBaseDir = rtrim($socketBaseDir, '/');
        $this->tokenBaseDir = rtrim($tokenBaseDir, '/');
    }

    public static function assertValidSlug(string $slug): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $slug) !== 1) {
            throw new \InvalidArgumentException("Invalid plugin slug: {$slug}");
        }
    }

    public function socketPath(string $slug): string
    {
        self::assertValidSlug($slug);
        return $this->socketBaseDir . '/' . $slug . '/plugin.sock';
    }

    public function tokenPath(string $slug): string
    {
        self::assertValidSlug($slug);
        return $this->tokenBaseDir . '/' . $slug . '/api_token';
    }

    public function socketExists(string $slug): bool
    {
        $path = $this->socketPath($slug);
        return @file_exists($path) && @filetype($path) === 'socket';
    }

    /**
     * Send an authenticated HTTP request over the plugin's dedicated Unix socket.
     *
     * @param array<string, mixed>|null $payload JSON-encoded request body when non-null
     * @param array<string, string> $extraHeaders Optional extra request headers
     * @return array{ok: bool, status: int, body: string, json: array<string, mixed>|null, headers: array<string, string>, error: string}
     */
    public function request(
        string $slug,
        string $method,
        string $path,
        ?array $payload = null,
        int $timeoutMs = 3000,
        ?string $rawBody = null,
        array $extraHeaders = []
    ): array {
        self::assertValidSlug($slug);
        $socketPath = $this->socketPath($slug);
        $tokenPath = $this->tokenPath($slug);

        if (!@file_exists($socketPath)) {
            return $this->errorResult(0, 'Plugin Unix socket is not available');
        }
        if (!@is_readable($tokenPath) || !@is_file($tokenPath)) {
            return $this->errorResult(0, 'Plugin API token is not readable');
        }
        $token = trim((string)@file_get_contents($tokenPath));
        if ($token === '') {
            return $this->errorResult(0, 'Plugin API token is empty');
        }

        $normalizedPath = '/' . ltrim($path, '/');
        $url = 'http://localhost' . $normalizedPath;
        $ch = curl_init($url);
        if ($ch === false) {
            return $this->errorResult(0, 'Failed to initialize cURL handle');
        }

        $httpMethod = strtoupper(trim($method));
        if ($httpMethod === '') {
            $httpMethod = 'GET';
        }

        $headers = [
            'X-AiPBX-Plugin-Token: ' . str_replace(["\r", "\n"], '', $token),
            'Accept: application/json',
        ];
        $hasContentType = false;
        foreach ($extraHeaders as $hk => $hv) {
            $cleanK = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$hk);
            if ($cleanK === '' || strcasecmp($cleanK, 'X-AiPBX-Plugin-Token') === 0 || strcasecmp($cleanK, 'Host') === 0) {
                continue;
            }
            if (strcasecmp($cleanK, 'Content-Type') === 0) {
                $hasContentType = true;
            }
            $headers[] = $cleanK . ': ' . str_replace(["\r", "\n", "\0"], '', (string)$hv);
        }

        $bodyToSend = null;
        if ($payload !== null) {
            $bodyToSend = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!$hasContentType) {
                $headers[] = 'Content-Type: application/json; charset=utf-8';
            }
        } elseif ($rawBody !== null) {
            $bodyToSend = $rawBody;
        }

        $timeoutMs = max(100, $timeoutMs);
        $connectMs = min($timeoutMs, 1500);
        $respHeaders = [];
        $bodyStr = '';
        $tooBig = false;
        $maxBytes = self::MAX_RESPONSE_BYTES;

        $opts = [
            CURLOPT_UNIX_SOCKET_PATH => $socketPath,
            CURLOPT_CUSTOMREQUEST    => $httpMethod,
            CURLOPT_RETURNTRANSFER   => false,
            CURLOPT_CONNECTTIMEOUT_MS => $connectMs,
            CURLOPT_TIMEOUT_MS       => $timeoutMs,
            CURLOPT_FOLLOWLOCATION   => false,
            CURLOPT_PROTOCOLS        => CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER       => $headers,
            CURLOPT_WRITEFUNCTION    => static function ($curl, string $chunk) use (&$bodyStr, &$tooBig, $maxBytes): int {
                if (strlen($bodyStr) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $bodyStr .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION   => static function ($curl, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                if (str_contains($headerLine, ':')) {
                    [$name, $value] = explode(':', $headerLine, 2);
                    $respHeaders[strtolower(trim($name))] = trim($value);
                }
                return $len;
            },
        ];

        if ($httpMethod === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        } elseif ($bodyToSend !== null) {
            $opts[CURLOPT_POSTFIELDS] = $bodyToSend;
        }

        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErr = curl_error($ch);

        if ($tooBig) {
            return $this->errorResult(502, 'Plugin response exceeded 16 MiB limit');
        }
        if ($resp === false || $curlErr !== '') {
            return [
                'ok'      => false,
                'status'  => $status,
                'body'    => '',
                'json'    => null,
                'headers' => $respHeaders,
                'error'   => $curlErr !== '' ? $curlErr : 'Unix socket request failed',
            ];
        }

        $decoded = json_decode($bodyStr, true);
        $json = is_array($decoded) ? $decoded : null;
        $ok = ($status >= 200 && $status < 300);

        return [
            'ok'      => $ok,
            'status'  => $status,
            'body'    => $bodyStr,
            'json'    => $json,
            'headers' => $respHeaders,
            'error'   => $ok ? '' : ((string)($json['error'] ?? '') !== '' ? (string)$json['error'] : ('HTTP ' . $status)),
        ];
    }

    /**
     * @return array{ok: bool, status: int, body: string, json: array<string, mixed>|null, headers: array<string, string>, error: string}
     */
    public function health(string $slug, int $timeoutMs = 1500): array
    {
        return $this->request($slug, 'GET', '/healthz', null, $timeoutMs);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, body: string, json: array<string, mixed>|null, headers: array<string, string>, error: string}
     */
    public function callHook(string $slug, string $hookName, array $payload = [], int $timeoutMs = 3000): array
    {
        $cleanHook = trim($hookName);
        if (preg_match('/^[A-Za-z0-9_.:*-]{1,64}$/', $cleanHook) !== 1) {
            throw new \InvalidArgumentException("Invalid plugin hook name: {$hookName}");
        }
        return $this->request($slug, 'POST', '/hook/' . rawurlencode($cleanHook), $payload, $timeoutMs);
    }

    /**
     * @return array{ok: false, status: int, body: string, json: null, headers: array<string, string>, error: string}
     */
    private function errorResult(int $status, string $error): array
    {
        return [
            'ok'      => false,
            'status'  => $status,
            'body'    => '',
            'json'    => null,
            'headers' => [],
            'error'   => $error,
        ];
    }
}
