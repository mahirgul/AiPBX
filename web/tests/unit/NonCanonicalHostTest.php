<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';

/**
 * Host checks of external databases, LDAP and SFTP refuse IPv4 addresses written in forms PHP's
 * resolvers do not see (0x7f000001 connects to 127.0.0.1) and names that do not resolve.
 */
final class NonCanonicalHostTest extends TestCase
{
    private const FORMS = ['0x7f000001', '0x7f.1', '0x7f.0.0.1', '0177.1', '017700000001', '2130706433', '127.1', '0xA9FEA9FE'];
    private const UNRESOLVED = 'no-such-host.invalid';

    private static function refuses(callable $check): bool
    {
        try {
            $check();
            return false;
        } catch (InvalidArgumentException | RuntimeException $e) {
            return true;
        }
    }

    public function testExternalDatabaseHost(): void
    {
        $orig = getenv('ALLOW_LOOPBACK_EXTERNAL_DB');
        putenv('ALLOW_LOOPBACK_EXTERNAL_DB=0');
        try {
            foreach (self::FORMS as $h) {
                $this->assertTrue(self::refuses(fn () => ExternalDbService::validateTargetHost($h, false)), "$h (on save)");
                $this->assertTrue(self::refuses(fn () => ExternalDbService::validateTargetHost($h, true)), "$h (on connect)");
            }
            $this->assertTrue(self::refuses(fn () => ExternalDbService::validateTargetHost(self::UNRESOLVED, true)));
            $this->assertSame('192.0.2.10', ExternalDbService::validateTargetHost('192.0.2.10', true));
        } finally {
            $orig === false ? putenv('ALLOW_LOOPBACK_EXTERNAL_DB') : putenv('ALLOW_LOOPBACK_EXTERNAL_DB=' . $orig);
        }
    }

    public function testLdapHost(): void
    {
        foreach ([...self::FORMS, self::UNRESOLVED] as $h) {
            $this->assertTrue(self::refuses(fn () => LdapDirectoryProvider::assertSafeLdapHost($h)), $h);
        }
        LdapDirectoryProvider::assertSafeLdapHost('192.0.2.10');
    }

    public function testSftpHost(): void
    {
        foreach (self::FORMS as $h) {
            $this->assertTrue(SftpArchiveDriver::isRestrictedHost($h), $h);
        }
        $this->assertFalse(SftpArchiveDriver::isRestrictedHost('192.0.2.10'));
        $resolve = new ReflectionMethod(SftpArchiveDriver::class, 'assertHostResolvesSafely');
        $this->assertTrue(self::refuses(fn () => $resolve->invoke(null, self::UNRESOLVED)));
        $this->assertTrue(self::refuses(fn () => $resolve->invoke(null, '0x7f000001')));
    }
}
