<?php
use PHPUnit\Framework\TestCase;

/**
 * The session cookie must be Secure only where the browser's hop is HTTPS.
 *
 * Forced on a plain-HTTP portal (a LAN address, a port forward, an installer
 * before TLS) the browser drops the cookie: every request starts a new
 * session and every CSRF check fails with "Invalid security token".
 */
final class SessionCookieSecureTest extends TestCase
{
    /**
     * Run config.php in its own PHP process, with the given $_SERVER values,
     * and return the value it set for session.cookie_secure.
     *
     * @param array<string, string> $server
     */
    private function cookieSecureWith(array $server): string
    {
        $config = realpath(__DIR__ . '/../../config.php');
        $this->assertNotFalse($config);

        $env = $server + [
            'PATH' => (string) getenv('PATH'),
            // A value the test bootstrap already proved safe; the database
            // itself is not needed to decide the scheme.
            'DB_NAME' => 'asterisk_test',
        ];

        $cmd = [
            PHP_BINARY,
            '-r',
            '$_SERVER = array_merge($_SERVER, ' . var_export($server, true) . ');'
                . ' require ' . var_export($config, true) . '; echo ini_get("session.cookie_secure");',
        ];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $this->assertSame(0, $code, 'config.php failed: ' . $err);
        return trim($out);
    }

    public function testCookieIsSecureOverDirectHttps(): void
    {
        $this->assertSame('1', $this->cookieSecureWith(['HTTPS' => 'on', 'SERVER_PORT' => '8443']));
    }

    public function testCookieIsSecureOnTheHttpsPort(): void
    {
        $this->assertSame('1', $this->cookieSecureWith(['SERVER_PORT' => '443']));
    }

    public function testCookieIsNotSecureOnPlainHttp(): void
    {
        // The portal on a LAN address (or a port forward) must still be able
        // to keep a session, or signing in fails before the password is read.
        $this->assertSame('0', $this->cookieSecureWith(['SERVER_PORT' => '8899']));
    }

    public function testCookieIsNotSecureWhenHttpsIsOff(): void
    {
        $this->assertSame('0', $this->cookieSecureWith(['HTTPS' => 'off', 'SERVER_PORT' => '8080']));
    }

    public function testCookieIsSecureBehindATlsTerminatingProxy(): void
    {
        // Caddy/Traefik/Cloudflare terminate TLS and speak HTTP to the portal:
        // the browser's hop is HTTPS, so the cookie must stay Secure.
        $this->assertSame('1', $this->cookieSecureWith([
            'SERVER_PORT' => '80',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        $this->assertSame('1', $this->cookieSecureWith([
            'SERVER_PORT' => '80',
            'HTTP_X_FORWARDED_SSL' => 'on',
        ]));
    }

    public function testForwardedHeadersCannotDowngradeAnHttpsRequest(): void
    {
        $this->assertSame('1', $this->cookieSecureWith([
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
    }
}
