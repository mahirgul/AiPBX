<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The portal's CSP lets pages connect only to their own host (no WebSocket to anywhere). */
final class CspConnectSrcTest extends TestCase
{
    public function testInstallerCspConnectsOnlyToTheOwnHost(): void
    {
        $sh = (string) file_get_contents(__DIR__ . '/../../../scripts/install/08-webservers.sh');
        $this->assertSame(1, preg_match('/Header setifempty Content-Security-Policy "([^"]+)"/', $sh, $m));
        $this->assertSame(1, preg_match("/connect-src ([^;]*);/", $m[1], $c));
        $this->assertSame("'self'", trim($c[1]), 'connect-src must not allow ws:/wss: to any host');
    }

    public function testThePortalOpensItsWebSocketsOnItsOwnHost(): void
    {
        foreach (glob(__DIR__ . '/../../assets/js/*.js') ?: [] as $f) {
            if (str_ends_with($f, '.min.js')) {
                continue;
            }
            $js = (string) file_get_contents($f);
            // Any absolute ws(s):// URL to another host would be blocked by connect-src 'self'.
            $this->assertSame(0, preg_match('#["\'`]wss?://(?!\$\{)[a-z0-9]#i', $js), basename($f) . ' opens a WebSocket to a fixed host');
        }
    }
}
