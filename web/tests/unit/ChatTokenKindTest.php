<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/MobileAuthService.php';

/** The web chat token is not a mobile token; a viewer-only account gets no SIP password on the app. */
final class ChatTokenKindTest extends TestCase
{
    private const USERNAME = 'ctk_test_user';
    private const EXT = '78942';
    private const EMAIL = 'ctk.test@example.com';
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

    public function testWebChatTokenIsNotAMobileToken(): void
    {
        $chat = MobileAuthService::generateChatToken($this->uid, 300);
        self::assertNull(MobileAuthService::validateToken($chat), 'the mobile API (refresh.php) refuses the web chat token');
        $mobile = MobileAuthService::generateToken($this->uid, 300);
        self::assertSame($this->uid, (int) (MobileAuthService::validateToken($mobile)['id'] ?? 0));
        self::assertNotSame(MobileAuthService::chatWebSecret(), MobileAuthService::tokenSecret());
    }

    public function testViewerOnlyAccountGetsNoSipPasswordOnTheApp(): void
    {
        $login = function (): string {
            $user = MobileAuthService::validateToken(MobileAuthService::generateToken($this->uid, 300));
            self::assertIsArray($user);
            return (string) json_encode(MobileAuthService::buildLoginResponse($user));
        };
        self::assertStringNotContainsString('LtcSipPw9', $login(), 'read_only_admin: no SIP password, as on the web phone');
        getDB()->prepare("UPDATE sys_users SET role = 'user' WHERE id = ?")->execute([$this->uid]);
        self::assertStringContainsString('LtcSipPw9', $login(), 'a user with the mobile mode still gets it');
    }
}
