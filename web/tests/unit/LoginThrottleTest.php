<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

/** Sign-in limits that cannot be turned against everyone (config.php checkBruteForceLockout()). */
final class LoginThrottleTest extends TestCase
{
    private const USERNAME = 'ltc_test_user';
    private const EXT = '78941';
    private const EMAIL = 'ltc.test@example.com';
    private int $uid = 0;

    protected function setUp(): void
    {
        $db = getDB();
        $db->prepare("DELETE FROM sys_login_logs WHERE username IN (?, ?, ?, 'passkey_login', 'qr_login') OR ip_address LIKE '198.51.100.%'")
            ->execute([self::USERNAME, self::EXT, self::EMAIL]);
        $db->prepare('DELETE FROM sys_users WHERE username = ?')->execute([self::USERNAME]);
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, is_active, allowed_phone_mode, sip_password)
            VALUES (?, 'x', 'LTC Test', ?, 'read_only_admin', ?, 'sip', 1, 'mobil', 'LtcSipPw9')")->execute([self::USERNAME, self::EMAIL, self::EXT]);
        $this->uid = (int) $db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->prepare("DELETE FROM sys_login_logs WHERE username IN (?, ?, ?, 'passkey_login', 'qr_login') OR ip_address LIKE '198.51.100.%'")
            ->execute([self::USERNAME, self::EXT, self::EMAIL]);
        $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$this->uid]);
    }

    /** $n failures from $n different addresses (so the per-IP limit never triggers). */
    private function failures(string $typed, int $n, int $from = 1): void
    {
        $st = getDB()->prepare("INSERT INTO sys_login_logs (ip_address, username, status, user_agent) VALUES (?, ?, 'FAILED', 'test')");
        for ($i = 0; $i < $n; $i++) {
            $st->execute(['198.51.100.' . ($from + $i), $typed]);
        }
    }

    public function testFlowKeysTypedAsUsernameDoNotLockEveryonesPasskeyOrQr(): void
    {
        $this->failures('passkey_login', 25);
        $this->failures('qr_login', 25, 30);
        self::assertFalse(checkBruteForceLockout('198.51.100.200', 'passkey_login'), 'passkey sign-in of everyone stays open');
        self::assertFalse(checkBruteForceLockout('198.51.100.200', 'QR_LOGIN'), 'QR sign-in of everyone stays open');
    }

    public function testUsernameExtensionAndEmailAddUpOnOneCounter(): void
    {
        $this->failures(self::USERNAME, 7);
        $this->failures(self::EXT, 7, 10);
        self::assertFalse(checkBruteForceLockout('198.51.100.201', self::EMAIL), '14 failures: under the limit');
        $this->failures(strtoupper(self::EMAIL), 7, 20);
        self::assertTrue(checkBruteForceLockout('198.51.100.201', self::EXT), '21 failures over the three aliases lock the account');
        self::assertTrue(checkBruteForceLockout('198.51.100.201', self::USERNAME));
    }

    public function testAPlaceTheAccountSignedInFromIsNotLockedOutByFailuresElsewhere(): void
    {
        getDB()->prepare("INSERT INTO sys_login_logs (ip_address, username, status, user_agent, created_at) VALUES ('198.51.100.250', ?, 'SUCCESS', 'test', NOW() - INTERVAL 3 DAY)")
            ->execute([self::USERNAME]);
        $this->failures(self::USERNAME, 22);
        self::assertTrue(checkBruteForceLockout('198.51.100.251', self::USERNAME), 'a new address is locked out');
        self::assertFalse(checkBruteForceLockout('198.51.100.250', self::EXT), 'the usual address still signs in');
        $st = getDB()->prepare("INSERT INTO sys_login_logs (ip_address, username, status, user_agent) VALUES ('198.51.100.250', ?, 'FAILED', 'test')");
        for ($i = 0; $i < 5; $i++) {
            $st->execute([self::USERNAME]);
        }
        self::assertTrue(checkBruteForceLockout('198.51.100.250', self::USERNAME), 'the usual address keeps its own limit of 5');
    }
}
