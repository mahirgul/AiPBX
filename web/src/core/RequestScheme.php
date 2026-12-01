<?php

declare(strict_types=1);

/**
 * Whether the browser's hop is HTTPS, decided from $_SERVER alone.
 *
 * Dependency-free on purpose: config.php needs this answer before the service layer can be
 * loaded, and isHttpsRequest() reaches auth.php through it.
 *
 * The forwarded headers can only promote the answer to HTTPS, never strip it. A forged header
 * therefore cannot downgrade a real HTTPS request; the worst it does is mark the cookie Secure
 * on a connection that is not, which breaks only the sender's own session. The trusted-proxy
 * check in isHttpsRequest() is what the rest of the application uses once it is loaded.
 *
 * @param array<string, mixed> $server
 */
function aipbx_request_is_https(array $server): bool
{
    $https = $server['HTTPS'] ?? '';
    if ($https !== '' && strtolower((string)$https) !== 'off') {
        return true;
    }
    if (isset($server['SERVER_PORT']) && (int)$server['SERVER_PORT'] === 443) {
        return true;
    }
    // "X-Forwarded-Proto: https, http" is a proxy chain; the first value is the browser's hop.
    $forwarded = strtolower(trim(explode(',', (string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($forwarded === 'https') {
        return true;
    }
    return strtolower(trim((string)($server['HTTP_X_FORWARDED_SSL'] ?? ''))) === 'on';
}
