<?php

declare(strict_types=1);

/**
 * L0 Bounded Outbound HTTP/HTTPS Client.
 *
 * Pure cURL transport primitive with zero upward dependencies. Enforces
 * TLS verification, disabled redirects, disabled environment proxies,
 * explicit protocol pinning, optional DNS CURLOPT_RESOLVE pinning, and
 * streaming response-body size limits.
 */
final class OutboundHttpClient
{
    /**
     * Executes a bounded HTTP/HTTPS request via cURL.
     *
     * Supported $options:
     * - headers: list<string>
     * - body: string|null
     * - resolve: list<string>
     * - timeout: int (default 10)
     * - connect_timeout: int (default 5)
     * - max_bytes: int (default 262144; aborts download when exceeded)
     * - max_store_bytes: int (default = max_bytes; caps stored body bytes while draining up to max_bytes)
     * - allow_http: bool (default false => CURLPROTO_HTTPS only)
     * - http_version: int|null (e.g. CURL_HTTP_VERSION_2_0)
     * - user_agent: string|null
     * - capture_headers: bool (default false; collects lowercase response headers)
     *
     * @param array<string, mixed> $options
     * @return array{ok: bool, status: int, body: string, error: string, errno: int, headers: array<string, string>}
     */
    public static function request(string $method, string $url, array $options = []): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '',
                'error' => 'Failed to initialize cURL.',
                'errno' => 1,
                'headers' => [],
            ];
        }

        $upperMethod = strtoupper($method);
        $allowHttp = !empty($options['allow_http']);
        $protocols = $allowHttp ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS;
        $maxBytes = max(1, (int) ($options['max_bytes'] ?? 262144));
        $maxStoreBytes = max(1, (int) ($options['max_store_bytes'] ?? $maxBytes));
        $timeout = max(1, (int) ($options['timeout'] ?? 10));
        $connectTimeout = max(1, (int) ($options['connect_timeout'] ?? 5));

        $responseBody = '';
        $receivedBytes = 0;
        /** @var array<string, string> $respHeaders */
        $respHeaders = [];

        $curlOpts = [
            CURLOPT_RETURNTRANSFER  => false,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROXY           => '',
            CURLOPT_PROTOCOLS       => $protocols,
            CURLOPT_REDIR_PROTOCOLS => $protocols,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_CONNECTTIMEOUT  => $connectTimeout,
            CURLOPT_WRITEFUNCTION   => static function ($handle, string $chunk) use (&$responseBody, &$receivedBytes, $maxBytes, $maxStoreBytes): int {
                $len = strlen($chunk);
                $receivedBytes += $len;
                if ($receivedBytes > $maxBytes) {
                    return 0;
                }
                $rem = $maxStoreBytes - strlen($responseBody);
                if ($rem > 0) {
                    $responseBody .= substr($chunk, 0, $rem);
                }
                return $len;
            },
        ];

        if ($upperMethod === 'GET') {
            $curlOpts[CURLOPT_HTTPGET] = true;
        } elseif ($upperMethod === 'POST') {
            $curlOpts[CURLOPT_POST] = true;
        } else {
            $curlOpts[CURLOPT_CUSTOMREQUEST] = $upperMethod;
        }

        if (array_key_exists('body', $options) && $options['body'] !== null) {
            $curlOpts[CURLOPT_POSTFIELDS] = (string) $options['body'];
        }
        if (!empty($options['headers']) && is_array($options['headers'])) {
            $curlOpts[CURLOPT_HTTPHEADER] = $options['headers'];
        }
        if (!empty($options['user_agent']) && is_string($options['user_agent'])) {
            $curlOpts[CURLOPT_USERAGENT] = $options['user_agent'];
        }
        if (isset($options['http_version']) && is_int($options['http_version'])) {
            $curlOpts[CURLOPT_HTTP_VERSION] = $options['http_version'];
        }
        if (!empty($options['resolve']) && is_array($options['resolve'])) {
            $curlOpts[CURLOPT_RESOLVE] = $options['resolve'];
        }
        if (!empty($options['capture_headers'])) {
            $curlOpts[CURLOPT_HEADERFUNCTION] = static function ($handle, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    if ($name !== '') {
                        $respHeaders[$name] = $val;
                    }
                }
                return strlen($line);
            };
        }

        curl_setopt_array($ch, $curlOpts);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);

        return [
            'ok' => $ok !== false,
            'status' => $status,
            'body' => $responseBody,
            'error' => $error,
            'errno' => $errno,
            'headers' => $respHeaders,
        ];
    }
}
