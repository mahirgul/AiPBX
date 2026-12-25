<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/api/mobile/auth_helper.php';
require_once __DIR__ . '/../../src/services/GoogleAuthService.php';

final class GoogleAuthTest extends TestCase
{
    private static ?int $testUserId = null;
    private static string $testEmail = 'google_test_suite@aipbx.bid';

    public static function setUpBeforeClass(): void
    {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
        $stmt->execute(['google_test_user', password_hash('Secret123!', PASSWORD_BCRYPT), 'Google Tester', self::$testEmail, 'user', '8889']);
        self::$testUserId = (int)$db->lastInsertId();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$testUserId) {
            $db = getDB();
            $stmt = $db->prepare("DELETE FROM sys_users WHERE id = ?");
            $stmt->execute([self::$testUserId]);
        }
    }

    public function testFindUserByEmail(): void
    {
        // Exact match
        $user = GoogleAuthService::findUserByEmail(self::$testEmail);
        $this->assertNotNull($user);
        $this->assertSame(self::$testUserId, (int)$user['id']);

        // Case-insensitive match
        $upperEmail = strtoupper(self::$testEmail);
        $userUpper = GoogleAuthService::findUserByEmail($upperEmail);
        $this->assertNotNull($userUpper);
        $this->assertSame(self::$testUserId, (int)$userUpper['id']);

        // Trim whitespace match
        $paddedEmail = '  ' . self::$testEmail . '   ';
        $userPadded = GoogleAuthService::findUserByEmail($paddedEmail);
        $this->assertNotNull($userPadded);
        $this->assertSame(self::$testUserId, (int)$userPadded['id']);

        // Non-existent email
        $nonExistent = GoogleAuthService::findUserByEmail('does_not_exist@example.com');
        $this->assertNull($nonExistent);

        // Empty email
        $this->assertNull(GoogleAuthService::findUserByEmail(''));
    }

    public function testGenerateAndVerifyState(): void
    {
        $webState = GoogleAuthService::generateState(false);
        $this->assertNotEmpty($webState);
        $resWeb = GoogleAuthService::verifyState($webState);
        $this->assertTrue($resWeb['valid']);
        $this->assertFalse($resWeb['mobile']);

        $mobileState = GoogleAuthService::generateState(true);
        $this->assertNotEmpty($mobileState);
        $resMobile = GoogleAuthService::verifyState($mobileState);
        $this->assertTrue($resMobile['valid']);
        $this->assertTrue($resMobile['mobile']);

        // Tampered state
        $tamperedState = $webState . 'x';
        $resTampered = GoogleAuthService::verifyState($tamperedState);
        $this->assertFalse($resTampered['valid']);

        // Invalid base64
        $this->assertFalse(GoogleAuthService::verifyState('!!!invalid-state!!!')['valid']);
    }

    public function testVerifyIdTokenWithInvalidToken(): void
    {
        $this->assertNull(GoogleAuthService::verifyIdToken(''));
        $this->assertNull(GoogleAuthService::verifyIdToken('invalid.jwt.token'));
    }

    public function testBuildMobileLoginResponse(): void
    {
        $user = GoogleAuthService::findUserByEmail(self::$testEmail);
        $this->assertNotNull($user);

        $response = buildMobileLoginResponse($user);
        $this->assertTrue($response['success']);
        $this->assertNotEmpty($response['token']);
        $this->assertArrayHasKey('user', $response);
        $this->assertSame('google_test_user', $response['user']['username']);
        $this->assertSame(self::$testEmail, $response['user']['email']);
        $this->assertArrayHasKey('sip', $response);
        $this->assertArrayHasKey('push_config', $response);
    }

    /** A user without the mobile client gets no SIP password, also through Google sign-in. */
    public function testMobileLoginResponseHonoursPhoneMode(): void
    {
        $db = getDB();
        $db->prepare("UPDATE sys_users SET allowed_phone_mode = 'sip_only', sip_password = 'Secret123x' WHERE email = ?")->execute([self::$testEmail]);
        try {
            $user = GoogleAuthService::findUserByEmail(self::$testEmail);
            $this->assertSame('', buildMobileLoginResponse($user)['sip']['sip_password']);
            unset($user['allowed_phone_mode']); // a caller that did not select the column
            $this->assertSame('', buildMobileLoginResponse($user)['sip']['sip_password']);
        } finally {
            $db->prepare("UPDATE sys_users SET allowed_phone_mode = NULL WHERE email = ?")->execute([self::$testEmail]);
        }
    }

    /** #9: the settings were never saved, the query wrote a column sys_settings does not have. */
    public function testSaveSettingsStoresValues(): void
    {
        $db = getDB();
        $before = $db->query("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key LIKE 'google_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        try {
            $res = GoogleAuthService::saveSettings([
                'google_oauth_enabled' => '1',
                'google_client_id' => 'test-client.apps.googleusercontent.com',
                'google_client_secret' => 'test-secret',
            ]);
            $this->assertTrue($res['success'], $res['error'] ?? '');
            $saved = $db->query("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key LIKE 'google_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
            $this->assertSame('1', $saved['google_oauth_enabled']);
            $this->assertSame('test-client.apps.googleusercontent.com', $saved['google_client_id']);
            $this->assertStringStartsWith('sb2:', $saved['google_client_secret']);
            $this->assertSame('test-secret', GoogleAuthService::getClientSecret());
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'google_%'");
            $ins = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
            foreach ($before as $k => $v) {
                $ins->execute([$k, $v]);
            }
        }
    }
}
