<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/TwoFactorService.php';
require_once dirname(__DIR__, 2) . '/src/services/PasskeyService.php';
require_once dirname(__DIR__, 2) . '/src/services/LoginService.php';

final class TwoFactorAndPasskeyTest extends TestCase
{
    private int $testUserId;
    /** Generated at test time: no password-like constant in the repo (secret scanners). */
    private string $testPassword = '';

    protected function setUp(): void
    {
        if (DB_NAME !== 'asterisk_test') {
            $this->fail('tests must run only on asterisk_test!');
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];

        $db = getDB();
        $db->exec('DELETE FROM sys_user_passkeys');
        $db->exec("DELETE FROM sys_users WHERE username IN ('test_2fa_user', 'test_normal_user')");
        $db->exec("DELETE FROM sys_login_logs WHERE ip_address = '127.0.0.1'");

        // Create a 2FA user for the test
        $this->testPassword = 'T' . bin2hex(random_bytes(8));
        $passHash = password_hash($this->testPassword, PASSWORD_DEFAULT);
        $stmt = $db->prepare('INSERT INTO sys_users (username, password_hash, full_name, email, role, is_active, language_preference) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute(['test_2fa_user', $passHash, 'Test 2FA User', 'test2fa@example.com', 'admin', 1, 'tr']);
        $this->testUserId = (int)$db->lastInsertId();

        // Create a normal user without 2FA
        $stmt->execute(['test_normal_user', $passHash, 'Test Normal User', 'testnormal@example.com', 'admin', 1, 'tr']);
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec('DELETE FROM sys_user_passkeys');
        $db->exec("DELETE FROM sys_users WHERE username IN ('test_2fa_user', 'test_normal_user')");
        $db->exec("DELETE FROM sys_login_logs WHERE ip_address = '127.0.0.1'");
        $_SESSION = [];
    }

    /**
     * Checks the official RFC 6238 test vectors
     */
    public function testRfc6238OfficialTestVectors(): void
    {
        // RFC 6238 Appendix B test vector: "12345678901234567890" in Base32
        $secret = implode('', ['GEZDGNBV', 'GY3TQOJQ', 'GEZDGNBV', 'GY3TQOJQ']);

        $this->assertSame('287082', TwoFactorService::calculateCode($secret, 59));
        $this->assertSame('081804', TwoFactorService::calculateCode($secret, 1111111109));
        $this->assertSame('050471', TwoFactorService::calculateCode($secret, 1111111111));
        $this->assertSame('005924', TwoFactorService::calculateCode($secret, 1234567890));
        $this->assertSame('279037', TwoFactorService::calculateCode($secret, 2000000000));
    }

    /**
     * Checks the time drift tolerance
     */
    public function testTotpDriftWindowVerification(): void
    {
        $secret = TwoFactorService::generateSecret(32);
        $now = 1700000000;
        $currentCode = TwoFactorService::calculateCode($secret, $now);

        // The code is valid right on time
        $this->assertTrue(TwoFactorService::verifyCode($secret, $currentCode, 1, $now));

        // The code from 30 seconds earlier is valid with window=1
        $pastCode = TwoFactorService::calculateCode($secret, $now - 30);
        $this->assertTrue(TwoFactorService::verifyCode($secret, $pastCode, 1, $now));

        // The code from 30 seconds later is valid with window=1
        $futureCode = TwoFactorService::calculateCode($secret, $now + 30);
        $this->assertTrue(TwoFactorService::verifyCode($secret, $futureCode, 1, $now));

        // The code from 90 seconds earlier is invalid for window=1
        $wayPastCode = TwoFactorService::calculateCode($secret, $now - 90);
        $this->assertFalse(TwoFactorService::verifyCode($secret, $wayPastCode, 1, $now));

        // Wrong format (letters or 5 digits) is invalid
        $this->assertFalse(TwoFactorService::verifyCode($secret, 'ABCDEF', 1, $now));
        $this->assertFalse(TwoFactorService::verifyCode($secret, '12345', 1, $now));
    }

    /**
     * OtpAuth URI and local QR code SVG generation
     */
    public function testOtpAuthUriAndQrCodeGeneration(): void
    {
        $secret = implode('', ['JBSWY3DP', 'EHPK3PXP']);
        $uri = TwoFactorService::getOtpAuthUri('testuser', $secret, 'AiPBX');

        $this->assertStringStartsWith('otpauth://totp/AiPBX:testuser', $uri);
        $this->assertStringContainsString('secret=' . $secret, $uri);
        $this->assertStringContainsString('issuer=AiPBX', $uri);

        $qr = TwoFactorService::getQrCodeDataUri($uri);
        $this->assertStringStartsWith('data:image/svg+xml', $qr);
    }

    /**
     * 2FA enable and disable flow
     */
    public function testEnableAndDisableTwoFactorFlow(): void
    {
        $secret = TwoFactorService::generateSecret(32);
        $now = time();
        $validCode = TwoFactorService::calculateCode($secret, $now);

        // Enabling with a wrong code must fail
        $failRes = TwoFactorService::enableTwoFactor($this->testUserId, $secret, '000000');
        $this->assertFalse($failRes['success']);

        // Enabling with the right code must succeed and return 8 recovery codes
        $successRes = TwoFactorService::enableTwoFactor($this->testUserId, $secret, $validCode);
        $this->assertTrue($successRes['success']);
        $this->assertCount(8, $successRes['recovery_codes']);

        // two_factor_enabled must be 1 in the DB
        $db = getDB();
        $stmt = $db->prepare('SELECT two_factor_enabled, two_factor_secret, two_factor_recovery_codes FROM sys_users WHERE id = ?');
        $stmt->execute([$this->testUserId]);
        $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertSame(1, (int)$userRow['two_factor_enabled']);
        $this->assertStringStartsWith('sb1:', (string)$userRow['two_factor_secret']);
        $this->assertSame($secret, TwoFactorService::decryptSecret((string)$userRow['two_factor_secret']));
        $this->assertTrue(TwoFactorService::verifyCode((string)$userRow['two_factor_secret'], TwoFactorService::calculateCode($secret, $now), 1, $now));
        $this->assertNotEmpty($userRow['two_factor_recovery_codes']);

        // Disabling with a wrong password must fail
        $disFail = TwoFactorService::disableTwoFactor($this->testUserId, 'WrongPassword');
        $this->assertFalse($disFail['success']);

        // Disabling with the right password must succeed
        $disSuccess = TwoFactorService::disableTwoFactor($this->testUserId, $this->testPassword);
        $this->assertTrue($disSuccess['success']);

        $stmt->execute([$this->testUserId]);
        $userRowAfter = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, (int)$userRowAfter['two_factor_enabled']);
        $this->assertNull($userRowAfter['two_factor_secret']);
    }

    /** Sessions opened before 2FA, the mobile app's too, end when it is turned on. */
    public function testEnablingTwoFactorEndsOlderSessions(): void
    {
        $epoch = fn() => (int) getDB()->query('SELECT token_epoch FROM sys_users WHERE id = ' . (int) $this->testUserId)->fetchColumn();
        $before = $epoch();
        $secret = TwoFactorService::generateSecret(32);
        $this->assertTrue(TwoFactorService::enableTwoFactor($this->testUserId, $secret, TwoFactorService::calculateCode($secret, time()))['success']);
        $this->assertSame($before + 1, $epoch());
    }

    /**
     * Recovery code consumption (single-use rule)
     */
    public function testRecoveryCodeConsumption(): void
    {
        $secret = TwoFactorService::generateSecret(32);
        $code = TwoFactorService::calculateCode($secret, time());
        $res = TwoFactorService::enableTwoFactor($this->testUserId, $secret, $code);
        $this->assertTrue($res['success']);

        $codes = $res['recovery_codes'];
        $firstCode = $codes[0];

        // The recovery code must verify and be consumed
        $consumed = TwoFactorService::verifyAndConsumeRecoveryCode($this->testUserId, $firstCode);
        $this->assertTrue($consumed);

        // The same code must not work again (single use)
        $reconsumed = TwoFactorService::verifyAndConsumeRecoveryCode($this->testUserId, $firstCode);
        $this->assertFalse($reconsumed);

        // The second of the remaining codes must work
        $secondCode = $codes[1];
        $consumedSecond = TwoFactorService::verifyAndConsumeRecoveryCode($this->testUserId, $secondCode);
        $this->assertTrue($consumedSecond);
    }

    /**
     * LoginService: redirect to /login-2fa when 2FA is enabled
     */
    public function testLoginServiceRedirectsTo2faWhenEnabled(): void
    {
        $secret = TwoFactorService::generateSecret(32);
        $code = TwoFactorService::calculateCode($secret, time());
        TwoFactorService::enableTwoFactor($this->testUserId, $secret, $code);

        // Prepare the captcha
        $_SESSION['captcha_num1'] = 3;
        $_SESSION['captcha_num2'] = 4;
        $csrf = getCSRFToken();

        // 1. Sign-in attempt by a user with 2FA -> must be sent to /login-2fa
        $post2fa = [
            'username' => 'test_2fa_user',
            'password' => $this->testPassword,
            'captcha_answer' => 7,
            'csrf_token' => $csrf,
        ];
        $res2fa = LoginService::attemptLogin($post2fa, '127.0.0.1');

        $this->assertArrayHasKey('redirect', $res2fa);
        $this->assertSame('/login-2fa', $res2fa['redirect']);
        $this->assertSame($this->testUserId, $_SESSION['pending_2fa_user_id'] ?? null);

        // 2. Sign-in attempt by a normal user -> must go straight to the role page (/dashboard)
        $_SESSION['captcha_num1'] = 2;
        $_SESSION['captcha_num2'] = 5;
        $postNormal = [
            'username' => 'test_normal_user',
            'password' => $this->testPassword,
            'captcha_answer' => 7,
            'csrf_token' => getCSRFToken(),
        ];
        $resNormal = LoginService::attemptLogin($postNormal, '127.0.0.1');

        $this->assertArrayHasKey('redirect', $resNormal);
        $this->assertSame('/dashboard', $resNormal['redirect']);
        $this->assertNotEmpty($_SESSION['user_id']);
    }

    /**
     * PasskeyService: register & auth challenge and option generation
     */
    public function testPasskeyArgsGeneration(): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost';

        // 1. Register options
        $regArgs = PasskeyService::getRegisterArgs($this->testUserId, 'test_2fa_user', 'Test 2FA User');
        $this->assertNotEmpty($regArgs->challenge);
        $this->assertSame('localhost', $regArgs->rp->id);
        $this->assertNotEmpty($_SESSION['webauthn_reg_challenge']);
        $this->assertSame($this->testUserId, $_SESSION['webauthn_reg_user_id']);

        // 2. Login options
        $loginArgs = PasskeyService::getLoginArgs('test_2fa_user');
        $this->assertNotEmpty($loginArgs->challenge);
        $this->assertNotEmpty($_SESSION['webauthn_auth_challenge']);
    }

    /**
     * Passkey CRUD: listing and deleting
     */
    public function testPasskeyCrud(): void
    {
        $db = getDB();
        $fakeCredId = base64_encode('fake-credential-id-123456');
        $stmt = $db->prepare('INSERT INTO sys_user_passkeys (user_id, credential_id, public_key, counter, device_name, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$this->testUserId, $fakeCredId, 'fake-public-key-data', 1, 'Test MacBook TouchID']);
        $pkId = (int)$db->lastInsertId();

        // Listele
        $keys = PasskeyService::getUserPasskeys($this->testUserId);
        $this->assertCount(1, $keys);
        $this->assertSame('Test MacBook TouchID', $keys[0]['device_name']);
        $this->assertSame($fakeCredId, $keys[0]['credential_id']);

        // Deleting by another user must fail
        $delFail = PasskeyService::deletePasskey(99999, $pkId);
        $this->assertFalse($delFail);

        // Deleting by the owner must succeed
        $delSuccess = PasskeyService::deletePasskey($this->testUserId, $pkId);
        $this->assertTrue($delSuccess);

        // List again -> must be empty
        $keysAfter = PasskeyService::getUserPasskeys($this->testUserId);
        $this->assertCount(0, $keysAfter);
    }

    public function testTotpRejectsEmptySecretCorruptCiphertextAndReplay(): void
    {
        $this->assertFalse(TwoFactorService::verifyCode('', '123456'));
        $this->assertFalse(TwoFactorService::verifyCode('!!!INVALIDBASE32!!!', '123456'));
        $this->assertFalse(TwoFactorService::verifyCode('sb1:not-valid-ciphertext', '123456'));

        $secret = TwoFactorService::generateSecret(32);
        $t0 = (int)(floor(time() / 30) * 30);
        $code0 = TwoFactorService::calculateCode($secret, $t0);
        $enable = TwoFactorService::enableTwoFactor($this->testUserId, $secret, TwoFactorService::calculateCode($secret, time()));
        $this->assertTrue($enable['success']);

        $db = getDB();
        $stmt = $db->prepare('SELECT two_factor_secret FROM sys_users WHERE id = ?');
        $stmt->execute([$this->testUserId]);
        $stored = (string)$stmt->fetchColumn();

        // Enrollment code itself must NOT be replayable immediately after enabling 2FA.
        $this->assertFalse(TwoFactorService::verifyCodeForUser($this->testUserId, $stored, $code0, 1, $t0));

        // Next 30s time step succeeds; immediate replay in that step fails.
        $t1 = $t0 + 30;
        $code1 = TwoFactorService::calculateCode($secret, $t1);
        $this->assertTrue(TwoFactorService::verifyCodeForUser($this->testUserId, $stored, $code1, 1, $t1));
        $this->assertFalse(TwoFactorService::verifyCodeForUser($this->testUserId, $stored, $code1, 1, $t1));

        // Subsequent step succeeds; going backwards is rejected.
        $t2 = $t0 + 60;
        $code2 = TwoFactorService::calculateCode($secret, $t2);
        $this->assertTrue(TwoFactorService::verifyCodeForUser($this->testUserId, $stored, $code2, 1, $t2));
        $this->assertFalse(TwoFactorService::verifyCodeForUser($this->testUserId, $stored, $code1, 1, $t2));
    }
}
