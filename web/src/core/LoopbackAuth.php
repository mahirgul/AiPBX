<?php

declare(strict_types=1);

require_once __DIR__ . '/PortalSecrets.php';

/**
 * L0 strict loopback & Asterisk dialplan callback authentication helper.
 *
 * Ensures internal loopback-only HTTP endpoints reject any proxied request
 * (even when REMOTE_ADDR is 127.0.0.1 behind a reverse proxy) and require a
 * scope-bound HMAC token for Asterisk CURL() dialplan callbacks.
 */
final class LoopbackAuth
{
    /** @var list<string> */
    private const PROXY_HEADERS = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_REAL_IP',
        'HTTP_FORWARDED',
        'HTTP_VIA',
    ];

    /**
     * True only when the request arrived directly from loopback with none of
     * the standard reverse-proxy forwarding headers present.
     *
     * @param array<string, mixed>|null $server
     */
    public static function isStrictLoopback(?array $server = null): bool
    {
        $s = $server ?? $_SERVER;
        $remote = (string) ($s['REMOTE_ADDR'] ?? '');
        if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
            return false;
        }
        foreach (self::PROXY_HEADERS as $header) {
            if (empty($s[$header])) {
                continue;
            }
            // Apache's native TLS vhost (127.0.0.1:8443) may inject an internal
            // X-Forwarded-Proto: https header for proxied backends. On a direct
            // TLS loopback connection with zero forwarding address/hop headers,
            // that self-asserted header does not indicate an external proxy;
            // plain HTTP (HTTPS off), non-'https' values, and any other proxy
            // header remain strictly rejected.
            if (
                $header === 'HTTP_X_FORWARDED_PROTO'
                && in_array(strtolower((string) ($s['HTTPS'] ?? '')), ['on', '1'], true)
                && strtolower(trim((string) $s[$header])) === 'https'
            ) {
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * Scope-bound HMAC-SHA256 token embedded in Asterisk dialplan CURL() POST
     * bodies (and accepted via X-AiPBX-Internal header) for loopback callbacks.
     */
    public static function dialplanToken(string $scope): string
    {
        return hash_hmac('sha256', 'dialplan-loopback:' . $scope, PortalSecrets::mobileTokenSecret());
    }

    /**
     * Verifies both strict loopback origin and the scope-bound HMAC token.
     * Accepts the token either in the X-AiPBX-Internal header or in POST body
     * field `_k` (used by Asterisk CURL(url,_k=<hmac>) without touching
     * channel-global CURLOPT(httpheader) state). Never accepts query strings.
     *
     * @param array<string, mixed>|null $server
     * @param array<string, mixed>|null $post
     */
    public static function verifyDialplan(string $scope, ?array $server = null, ?array $post = null): bool
    {
        $s = $server ?? $_SERVER;
        $p = $post ?? $_POST;
        if (!self::isStrictLoopback($s)) {
            return false;
        }
        try {
            $expected = self::dialplanToken($scope);
        } catch (\Throwable $e) {
            return false;
        }

        $header = is_string($s['HTTP_X_AIPBX_INTERNAL'] ?? null) ? $s['HTTP_X_AIPBX_INTERNAL'] : '';
        if ($header !== '' && hash_equals($expected, $header)) {
            return true;
        }

        if (strtoupper((string) ($s['REQUEST_METHOD'] ?? '')) === 'POST') {
            $bodyToken = is_string($p['_k'] ?? null) ? $p['_k'] : '';
            if ($bodyToken !== '' && hash_equals($expected, $bodyToken)) {
                return true;
            }
        }

        return false;
    }
}
