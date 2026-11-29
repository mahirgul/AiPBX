<?php
require_once __DIR__ . '/../services/PhoneProvisionService.php';

/**
 * Configuration files for desk phones (anonymous: the phone has no session).
 *
 *   /provision/<token>/<file>  per-phone URL with its random token
 *   /provision/<file>          vendor MAC-based file names (allowed networks only)
 *
 * The rules (allowed networks, rate limit, unknown MACs, logging) live in
 * PhoneProvisionService::handleRequest().
 */
class ProvisionController
{
    public static function serve(string $path): void
    {
        $parts = explode('/', trim(substr($path, strlen('/provision')), '/'));
        if (count($parts) === 2) {
            [$token, $file] = $parts;
        } elseif (count($parts) === 1 && $parts[0] !== '') {
            [$token, $file] = [null, $parts[0]];
        } else {
            http_response_code(404);
            exit;
        }

        $res = PhoneProvisionService::handleRequest(
            $token,
            rawurldecode($file),
            // The real client behind a trusted proxy: the proxy's own address could be inside the
            // allowed networks, which would open the phones' files (SIP passwords) to the internet.
            getClientIP(),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            isHttpsRequest()
        );
        http_response_code($res['status']);
        header('Content-Type: ' . $res['type']);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex');
        echo $res['body'];
        exit;
    }
}
