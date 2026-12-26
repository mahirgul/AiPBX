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
    /**
     * Vendor default paths that are the same as a per-phone file: Cisco MPP fresh from the box,
     * given a URL by DHCP option 159/160, also asks for <url>/Cisco/CP-<model>-3PCC/<mac>.cfg,
     * which is its own mpp<mac>.xml. Every other path is returned unchanged.
     */
    public static function vendorPath(string $path): string
    {
        if (preg_match('#^/provision/+Cisco/CP-\d{4}[A-Z]{0,3}-3PCC/([0-9a-fA-F]{12})\.cfg$#D', $path, $m)) {
            return '/provision/mpp' . strtolower($m[1]) . '.xml';
        }
        return $path;
    }

    public static function serve(string $path): void
    {
        $path = self::vendorPath($path);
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
