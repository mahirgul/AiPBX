<?php

declare(strict_types=1);

namespace tests\unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/core/RequestScheme.php';

/**
 * The session cookie must be Secure only where the browser's hop is HTTPS.
 *
 * Forced on a plain-HTTP portal (a LAN address, a port forward, an installer
 * before TLS) the browser drops the cookie: every request starts a new session
 * and every CSRF check fails with "Invalid security token".
 */
final class SessionCookieSecureTest extends TestCase
{
    /** @param array<string, scalar> $server */
    private function isHttps(array $server): bool
    {
        return \aipbx_request_is_https($server);
    }

    public function testDirectHttps(): void
    {
        $this->assertTrue($this->isHttps(['HTTPS' => 'on', 'SERVER_PORT' => '8443']));
    }

    public function testTheHttpsPort(): void
    {
        $this->assertTrue($this->isHttps(['SERVER_PORT' => '443']));
    }

    public function testPlainHttp(): void
    {
        // The portal on a LAN address (or a port forward) must still be able
        // to keep a session, or signing in fails before the password is read.
        $this->assertFalse($this->isHttps(['SERVER_PORT' => '8899']));
        $this->assertFalse($this->isHttps([]));
    }

    public function testHttpsOffIsNotHttps(): void
    {
        $this->assertFalse($this->isHttps(['HTTPS' => 'off', 'SERVER_PORT' => '8080']));
    }

    public function testBehindATlsTerminatingProxy(): void
    {
        // Caddy/Traefik/Cloudflare terminate TLS and speak HTTP to the portal:
        // the browser's hop is HTTPS, so the cookie must stay Secure.
        $this->assertTrue($this->isHttps([
            'SERVER_PORT' => '80',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        $this->assertTrue($this->isHttps([
            'SERVER_PORT' => '80',
            'HTTP_X_FORWARDED_PROTO' => 'https, http',
        ]));
        $this->assertTrue($this->isHttps([
            'SERVER_PORT' => '80',
            'HTTP_X_FORWARDED_SSL' => 'on',
        ]));
    }

    public function testForwardedHeadersCannotDowngradeAnHttpsRequest(): void
    {
        $this->assertTrue($this->isHttps([
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
    }

    public function testPlainHttpIsNotPromotedByAJunkHeader(): void
    {
        $this->assertFalse($this->isHttps([
            'SERVER_PORT' => '8899',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
    }

    public function testConfigUsesThisRule(): void
    {
        // The rule is tested above; this only makes sure config.php keeps using it.
        $config = (string)file_get_contents(dirname(__DIR__, 2) . '/config.php');
        $this->assertStringContainsString('aipbx_request_is_https($_SERVER)', $config);
        $this->assertStringNotContainsString("ini_set('session.cookie_secure', '1')", $config);
    }
}
