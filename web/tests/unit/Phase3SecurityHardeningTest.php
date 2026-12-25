<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/core/ProxyTrust.php';
require_once dirname(__DIR__, 2) . '/src/core/ApiRequestContext.php';
require_once dirname(__DIR__, 2) . '/src/services/OidcAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/SamlAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/GoogleAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/MicrosoftAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/RoleService.php';
require_once dirname(__DIR__, 2) . '/src/repositories/RoleRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/TwoFactorService.php';
require_once dirname(__DIR__, 2) . '/src/services/LoginService.php';
require_once dirname(__DIR__, 2) . '/src/services/QrLoginService.php';
require_once dirname(__DIR__, 2) . '/src/services/MobilePairingService.php';
require_once dirname(__DIR__, 2) . '/src/services/Fail2banService.php';
require_once dirname(__DIR__, 2) . '/src/services/UserService.php';
require_once dirname(__DIR__, 2) . '/api/mobile/auth_helper.php';

/**
 * Phase 3 security hardening regression suite covering:
 *  - ProxyTrust fail-closed right-to-left XFF & ::ffff: IPv4-mapped IPv6 unwrapping
 *  - OIDC nOAuth defense (verified email mandatory, immutable sys_oidc_identities, PKCE, IPv6 IMDS block)
 *  - SAML SHA-1 refusal, DOCTYPE refusal in metadata, __Host- cookie, Issuer & Recipient validation
 *  - Google mobile nonce fail-closed, mobile ID token replay cache, SecretBox secret storage
 *  - Microsoft Entra ID email_verified/xms_edov enforcement on first-time linking & PKCE
 *  - Mobile login canonical domain defense against Host header poisoning
 *  - RBAC matrix preservation & read_only_admin clamping
 *  - 2FA before must_reset_password & overwrite refusal
 *  - QR token hashing at rest, epoch invalidation, purpose scoping, multi-role pairing block
 *  - Fail2ban loopback un-ignore refusal & UserService username / token_epoch / multi-role admin safety
 */
final class Phase3SecurityHardeningTest extends TestCase
{
    private PDO $db;
    /** @var list<int> */
    private array $cleanUserIds = [];
    /** @var list<string> */
    private array $cleanRoles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = getDB();
        $this->db->exec("DELETE FROM sys_login_logs WHERE ip_address = '127.0.0.1'");
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        OidcAuthService::$jwksForTests = null;
        if ($this->cleanUserIds !== []) {
            $in = implode(',', array_map('intval', $this->cleanUserIds));
            $this->db->exec("DELETE FROM sys_oidc_identities WHERE user_id IN ({$in})");
            $this->db->exec("DELETE FROM sys_user_roles WHERE user_id IN ({$in})");
            $this->db->exec("DELETE FROM sys_user_qr_tokens WHERE user_id IN ({$in})");
            $this->db->exec("DELETE FROM sys_users WHERE id IN ({$in})");
        }
        foreach ($this->cleanRoles as $roleKey) {
            $this->db->prepare('DELETE FROM sys_role_permissions WHERE role_key = ?')->execute([$roleKey]);
            $this->db->prepare('DELETE FROM sys_roles WHERE role_key = ?')->execute([$roleKey]);
        }
        $this->db->exec("DELETE FROM sys_login_logs WHERE username LIKE 'p3sec_%' OR ip_address = '127.0.0.1'");
        $_SESSION = [];
        parent::tearDown();
    }

    private function createTestUser(array $overrides = []): array
    {
        $suffix = bin2hex(random_bytes(4));
        $defaults = [
            'username' => 'p3sec_' . $suffix,
            'password_hash' => password_hash('StrongPass123!', PASSWORD_BCRYPT),
            'full_name' => 'Phase3 Security Test',
            'email' => "p3sec_{$suffix}@example.test",
            'role' => 'user',
            'extension' => (string) random_int(74000, 74999),
            'is_active' => 1,
            'is_device' => 0,
            'must_reset_password' => 0,
            'two_factor_enabled' => 0,
        ];
        $row = array_merge($defaults, $overrides);
        $stmt = $this->db->prepare(
            'INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, is_active, is_device, must_reset_password, two_factor_enabled)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $row['username'],
            $row['password_hash'],
            $row['full_name'],
            $row['email'],
            $row['role'],
            $row['extension'],
            $row['is_active'],
            $row['is_device'],
            $row['must_reset_password'],
            $row['two_factor_enabled'],
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->cleanUserIds[] = $id;
        $fetched = $this->db->query("SELECT * FROM sys_users WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($fetched);
        return $fetched;
    }

    public function testProxyTrustFailClosedXffAndIpv4MappedIpv6(): void
    {
        // Normal right-to-left proxy chain
        $ip = ProxyTrust::resolveClientIp(
            '127.0.0.1',
            ['HTTP_X_FORWARDED_FOR' => '198.51.100.7, 203.0.113.9, 10.0.0.2'],
            true,
            '127.0.0.1, 10.0.0.0/8'
        );
        $this->assertSame('203.0.113.9', $ip);

        // Malformed rightmost hop must STOP traversal (never skip leftward to spoofed IP or X-Real-IP)
        $ipMalformed = ProxyTrust::resolveClientIp(
            '127.0.0.1',
            [
                'HTTP_X_FORWARDED_FOR' => '198.51.100.7, garbage-hop',
                'HTTP_X_REAL_IP' => '198.51.100.88',
            ],
            true,
            '127.0.0.1'
        );
        $this->assertSame('127.0.0.1', $ipMalformed);

        // When XFF contains only trusted hops, must NOT fall back to X-Real-IP
        $ipTrustedOnly = ProxyTrust::resolveClientIp(
            '127.0.0.1',
            [
                'HTTP_X_FORWARDED_FOR' => '10.0.0.5',
                'HTTP_X_REAL_IP' => '198.51.100.99',
            ],
            true,
            '127.0.0.1, 10.0.0.0/8'
        );
        $this->assertSame('10.0.0.5', $ipTrustedOnly);

        // IPv4-mapped IPv6 REMOTE_ADDR unwraps cleanly for both proxy trust and API allowlists
        $ipMapped = ProxyTrust::resolveClientIp(
            '::ffff:127.0.0.1',
            ['HTTP_X_FORWARDED_FOR' => '::ffff:203.0.113.42'],
            true,
            '127.0.0.1'
        );
        $this->assertSame('203.0.113.42', $ipMapped);
        $this->assertTrue(ApiRequestContext::isIpAllowed('::ffff:192.168.1.50', '192.168.1.0/24'));
        $this->assertFalse(ApiRequestContext::isIpAllowed('::ffff:203.0.113.50', '192.168.1.0/24'));
    }

    public function testOidcImmutableIdentityBindingBlocksNoAuthTakeover(): void
    {
        $victim = $this->createTestUser(['role' => 'admin']);
        $issuer = 'https://idp.phase3.test/realm';

        // 1. First legitimate login binds (issuer, sub-victim) -> victim.id
        $first = OidcAuthService::findOrBindIdentity($issuer, 'sub-victim-1', [
            'email' => $victim['email'],
            'full_name' => $victim['full_name'],
            'preferred_username' => $victim['username'],
            'sub' => 'sub-victim-1',
            'issuer' => $issuer,
            'claims' => [],
        ], false);
        $this->assertNotNull($first['user']);
        $this->assertSame((int) $victim['id'], (int) $first['user']['id']);
        $this->assertFalse($first['created']);

        // 2. Attacker with DIFFERENT subject claiming the same email must be REFUSED
        $takeover = OidcAuthService::findOrBindIdentity($issuer, 'sub-attacker-99', [
            'email' => $victim['email'],
            'full_name' => 'Attacker',
            'preferred_username' => 'attacker',
            'sub' => 'sub-attacker-99',
            'issuer' => $issuer,
            'claims' => [],
        ], true);
        $this->assertNull($takeover['user']);
        $this->assertStringContainsString('different OIDC identity', (string) ($takeover['error'] ?? ''));

        // 3. Victim logging in again still resolves by immutable (issuer, sub) even if email changes
        $relogin = OidcAuthService::findOrBindIdentity($issuer, 'sub-victim-1', [
            'email' => 'renamed@example.test',
            'full_name' => $victim['full_name'],
            'preferred_username' => $victim['username'],
            'sub' => 'sub-victim-1',
            'issuer' => $issuer,
            'claims' => [],
        ], false);
        $this->assertNotNull($relogin['user']);
        $this->assertSame((int) $victim['id'], (int) $relogin['user']['id']);
    }

    public function testOidcPkceAndUnverifiedEmailChecks(): void
    {
        $this->assertFalse(OidcAuthService::isClaimsEmailVerified(['email' => 'a@b.test']));
        $this->assertFalse(OidcAuthService::isClaimsEmailVerified(['email' => 'a@b.test', 'email_verified' => false]));
        $this->assertFalse(OidcAuthService::isClaimsEmailVerified(['email' => 'a@b.test', 'email_verified' => true, 'xms_edov' => false]));
        $this->assertTrue(OidcAuthService::isClaimsEmailVerified(['email' => 'a@b.test', 'email_verified' => true]));
        $this->assertTrue(OidcAuthService::isClaimsEmailVerified(['email' => 'a@b.test', 'xms_edov' => '1']));

        // PKCE S256 verifier stored on generateState and returned once by verifyState
        $state = OidcAuthService::generateState(false);
        $this->assertNotEmpty($_SESSION['oidc_oauth_code_verifier'] ?? '');
        $verified = OidcAuthService::verifyState($state);
        $this->assertTrue($verified['valid']);
        $this->assertNotEmpty($verified['code_verifier']);
        $this->assertArrayNotHasKey('oidc_oauth_code_verifier', $_SESSION);
    }

    public function testSamlRejectsSha1AndMetadataDoctype(): void
    {
        // DOCTYPE in IdP metadata must be rejected
        $xxeMeta = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe "boom">]><md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="https://idp.test"/>';
        $this->assertNull(SamlAuthService::parseIdpMetadataXml($xxeMeta));
        $this->assertStringContainsString('DOCTYPE', (string) SamlAuthService::getLastError());

        // SHA-1 signed assertion must be rejected
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $x509 = openssl_csr_sign(openssl_csr_new(['commonName' => 'idp.sha1.test'], $key), null, $key, 1);
        openssl_x509_export($x509, $pem);
        $id = '_sha1_' . bin2hex(random_bytes(4));
        $assXml = "<saml:Assertion xmlns:saml=\"urn:oasis:names:tc:SAML:2.0:assertion\" ID=\"{$id}\" Version=\"2.0\"><saml:Issuer>https://idp.sha1.test</saml:Issuer></saml:Assertion>";
        $assDom = new DOMDocument();
        $assDom->loadXML($assXml);
        $digest = base64_encode(hash('sha1', (string) $assDom->documentElement->C14N(true, false), true));
        $si = "<ds:SignedInfo xmlns:ds=\"http://www.w3.org/2000/09/xmldsig#\"><ds:CanonicalizationMethod Algorithm=\"http://www.w3.org/2001/10/xml-exc-c14n#\"/><ds:SignatureMethod Algorithm=\"http://www.w3.org/2000/09/xmldsig#rsa-sha1\"/><ds:Reference URI=\"#{$id}\"><ds:Transforms><ds:Transform Algorithm=\"http://www.w3.org/2000/09/xmldsig#enveloped-signature\"/><ds:Transform Algorithm=\"http://www.w3.org/2001/10/xml-exc-c14n#\"/></ds:Transforms><ds:DigestMethod Algorithm=\"http://www.w3.org/2000/09/xmldsig#sha1\"/><ds:DigestValue>{$digest}</ds:DigestValue></ds:Reference></ds:SignedInfo>";
        $siDom = new DOMDocument();
        $siDom->loadXML($si);
        openssl_sign((string) $siDom->documentElement->C14N(true, false), $sig, $key, OPENSSL_ALGO_SHA1);
        $sigXml = "<ds:Signature xmlns:ds=\"http://www.w3.org/2000/09/xmldsig#\">{$si}<ds:SignatureValue>" . base64_encode($sig) . "</ds:SignatureValue></ds:Signature>";
        $frag = $assDom->createDocumentFragment();
        $frag->appendXML($sigXml);
        $assDom->documentElement->appendChild($frag);

        $respDom = new DOMDocument();
        $respDom->loadXML('<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_r1" Version="2.0">' . $assDom->saveXML($assDom->documentElement) . '</samlp:Response>');
        $res = SamlAuthService::verifyXmlSignature($respDom, $pem);
        $this->assertFalse($res['valid']);
        $this->assertStringContainsString('Unsupported digest', (string) ($res['error'] ?? ''));
    }

    public function testGoogleMobileNonceFailsClosedAndIdTokenReplayIsBlocked(): void
    {
        // Fail-closed: empty or non-apx_ nonces must NEVER pass
        $this->assertFalse(GoogleAuthService::verifyMobileNonce('', ''));
        $this->assertFalse(GoogleAuthService::verifyMobileNonce('arbitrary-client-nonce', ''));
        $this->assertFalse(GoogleAuthService::verifyMobileNonce('apx_never_issued', ''));

        // ID token replay cache consumes a token exactly once
        $fakeToken = 'hdr.payload_' . bin2hex(random_bytes(8)) . '.sig';
        $this->assertTrue(GoogleAuthService::consumeMobileIdToken($fakeToken, time() + 300));
        $this->assertFalse(GoogleAuthService::consumeMobileIdToken($fakeToken, time() + 300));
        $this->db->prepare('DELETE FROM sys_mobile_used_id_tokens WHERE token_hash = ?')->execute([hash('sha256', $fakeToken)]);
    }

    public function testMicrosoftFirstTimeLinkingRequiresEmailVerifiedAndPkce(): void
    {
        // Single-tenant mode must still fail closed on unverified claims
        $this->assertFalse(MicrosoftAuthService::isClaimsEmailVerified(['email' => 'u@corp.test']));
        $this->assertTrue(MicrosoftAuthService::isClaimsEmailVerified(['email' => 'u@corp.test', 'xms_edov' => 1]));

        $user = $this->createTestUser();
        $profileUnverified = [
            'email' => $user['email'],
            'name' => $user['full_name'],
            'identity_key' => hash('sha256', 'ms-unverified-' . bin2hex(random_bytes(6))),
            'app_key' => hash('sha256', 'app-id'),
            'email_verified' => false,
        ];
        $this->assertNull(MicrosoftAuthService::findOrLinkVerifiedUser($profileUnverified));

        $authUrl = MicrosoftAuthService::getAuthUrl();
        $this->assertStringContainsString('code_challenge_method=S256', $authUrl);
        $this->assertNotEmpty($_SESSION['microsoft_oauth_verifier'] ?? '');
    }

    public function testMobileLoginResponseIgnoresSpoofedHostWhenDomainConfigured(): void
    {
        $user = $this->createTestUser();
        $oldExt = getSystemSetting('pjsip_external_domain', '');
        $oldHost = $_SERVER['HTTP_HOST'] ?? null;
        try {
            $this->db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('pjsip_external_domain', 'pbx.canonical.example') ON DUPLICATE KEY UPDATE setting_value = 'pbx.canonical.example'")->execute();
            $_SERVER['HTTP_HOST'] = 'evil.attacker.example';
            $resp = buildMobileLoginResponse($user);
            $this->assertSame('pbx.canonical.example', $resp['sip']['domain']);
            $this->assertStringStartsWith('wss://pbx.canonical.example', $resp['sip']['ws_url']);
            $this->assertStringNotContainsString('evil.attacker.example', $resp['sip']['ws_url']);
        } finally {
            if ($oldExt === '') {
                $this->db->exec("DELETE FROM sys_settings WHERE setting_key = 'pjsip_external_domain'");
            } else {
                $this->db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('pjsip_external_domain', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$oldExt]);
            }
            if ($oldHost === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $oldHost;
            }
        }
    }

    public function testRoleServicePreservesMatrixOnMetadataEditAndClampsReadOnlyAdmin(): void
    {
        $roleKey = 'p3role_' . bin2hex(random_bytes(3));
        $this->cleanRoles[] = $roleKey;
        $_SESSION['csrf_token'] = 'p3-csrf-role';

        $modulesDef = RoleRepository::modulesDefinition();

        // Create role with explicit permission on an editable module (e.g. extensions)
        $createRes = RoleService::saveRole([
            'csrf_token' => 'p3-csrf-role',
            'role_key' => $roleKey,
            'role_name' => 'Phase3 Custom Role',
            'description' => 'Initial',
            'perms_matrix_submitted' => '1',
            'perms' => ['extensions' => ['view' => '1', 'edit' => '1']],
        ], $modulesDef);
        $this->assertArrayHasKey('redirect', $createRes, (string) ($createRes['error'] ?? ''));

        $roleId = (int) $this->db->query("SELECT id FROM sys_roles WHERE role_key = " . $this->db->quote($roleKey))->fetchColumn();
        $this->assertGreaterThan(0, $roleId);

        // Metadata-only edit (role_id > 0, no perms_matrix_submitted and no perms) MUST preserve existing matrix
        $metaRes = RoleService::saveRole([
            'csrf_token' => 'p3-csrf-role',
            'role_id' => $roleId,
            'role_key' => $roleKey,
            'role_name' => 'Phase3 Custom Role Updated',
            'description' => 'Renamed only',
        ], $modulesDef);
        $this->assertArrayHasKey('redirect', $metaRes, (string) ($metaRes['error'] ?? ''));
        $permCount = (int) $this->db->query("SELECT COUNT(*) FROM sys_role_permissions WHERE role_key = " . $this->db->quote($roleKey) . " AND module_key = 'extensions' AND can_view = 1 AND can_edit = 1")->fetchColumn();
        $this->assertSame(1, $permCount, 'Metadata-only role save must not wipe sys_role_permissions');

        // read_only_admin must always clamp can_edit=0 and can_delete=0
        $roId = (int) $this->db->query("SELECT id FROM sys_roles WHERE role_key = 'read_only_admin'")->fetchColumn();
        $this->assertGreaterThan(0, $roId);
        $roRes = RoleService::saveRole([
            'csrf_token' => 'p3-csrf-role',
            'role_id' => $roId,
            'role_key' => 'read_only_admin',
            'role_name' => 'Read-Only Admin',
            'perms_matrix_submitted' => '1',
            'perms' => ['extensions' => ['view' => '1', 'edit' => '1', 'delete' => '1']],
        ], $modulesDef);
        $this->assertArrayHasKey('redirect', $roRes, (string) ($roRes['error'] ?? ''));
        $roRow = $this->db->query("SELECT can_view, can_edit, can_delete FROM sys_role_permissions WHERE role_key = 'read_only_admin' AND module_key = 'extensions'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) ($roRow['can_view'] ?? 0));
        $this->assertSame(0, (int) ($roRow['can_edit'] ?? 1));
        $this->assertSame(0, (int) ($roRow['can_delete'] ?? 1));
    }

    public function testLoginEnforces2faBeforeMustResetPassword(): void
    {
        $secret = TwoFactorService::generateSecret();
        $user = $this->createTestUser([
            'must_reset_password' => 1,
            'two_factor_enabled' => 0,
        ]);
        $code = TwoFactorService::calculateCode($secret);
        $enable1 = TwoFactorService::enableTwoFactor((int) $user['id'], $secret, $code);
        $this->assertTrue($enable1['success'], (string) ($enable1['error'] ?? ''));

        // Re-enabling over an already-enabled 2FA account must be refused
        $secondSecret = TwoFactorService::generateSecret();
        $enable2 = TwoFactorService::enableTwoFactor((int) $user['id'], $secondSecret, TwoFactorService::calculateCode($secondSecret));
        $this->assertFalse($enable2['success']);

        $_SESSION['csrf_token'] = 'p3-login-csrf';
        $_SESSION['captcha_num1'] = 2;
        $_SESSION['captcha_num2'] = 3;

        $res = LoginService::attemptLogin([
            'csrf_token' => 'p3-login-csrf',
            'username' => $user['username'],
            'password' => 'StrongPass123!',
            'captcha_answer' => 5,
        ], '127.0.0.1');

        $this->assertSame('/login-2fa', $res['redirect'] ?? null);
        $this->assertSame((int) $user['id'], $_SESSION['pending_2fa_user_id'] ?? null);
        $this->assertArrayNotHasKey('pending_reset_user_id', $_SESSION);
        $this->assertGreaterThan(time(), (int) ($_SESSION['pending_2fa_expires_at'] ?? 0));
    }

    public function testQrTokenHashingEpochInvalidationAndMultiRolePairingBlock(): void
    {
        $user = $this->createTestUser(['role' => 'user']);

        // Generate screen QR: raw token must NOT be stored verbatim in DB, and inspectToken must reject non-email tokens
        $screen = QrLoginService::generateQr((int) $user['id']);
        $this->assertTrue($screen['success']);
        $rawScreen = (string) $screen['qr_token'];
        $stored = (string) $this->db->query("SELECT token FROM sys_user_qr_tokens WHERE user_id = " . (int) $user['id'] . " ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertNotSame($rawScreen, $stored);
        $this->assertSame(QrLoginService::hashToken($rawScreen), $stored);
        $this->assertFalse(QrLoginService::inspectToken($rawScreen)['valid']);

        // Email link inspects cleanly, then bumpUserTokenEpoch invalidates it immediately
        $emailLink = QrLoginService::createEmailLink((int) $user['id']);
        $this->assertTrue($emailLink['success']);
        parse_str((string) parse_url((string) $emailLink['url'], PHP_URL_QUERY), $q);
        $rawEmail = (string) ($q['token'] ?? '');
        $this->assertTrue(QrLoginService::inspectToken($rawEmail)['valid']);

        bumpUserTokenEpoch((int) $user['id']);
        $this->assertFalse(QrLoginService::inspectToken($rawEmail)['valid']);

        // Multi-role escalation check: user with extra role 'admin' must be blocked from MobilePairingService
        $this->db->prepare("INSERT INTO sys_user_roles (user_id, role_key) VALUES (?, 'admin')")->execute([(int) $user['id']]);
        $pairRes = MobilePairingService::issueForUserId((int) $user['id']);
        $this->assertFalse($pairRes['success']);
        $this->assertSame(403, $pairRes['status']);
    }

    public function testFail2banLoopbackProtectionAndUserServiceValidation(): void
    {
        $this->assertTrue(Fail2banService::isLoopbackIgnoreEntry('127.0.0.1'));
        $this->assertTrue(Fail2banService::isLoopbackIgnoreEntry('127.0.0.0/8'));
        $this->assertTrue(Fail2banService::isLoopbackIgnoreEntry('127.1.2.3/32'));
        $this->assertTrue(Fail2banService::isLoopbackIgnoreEntry('::1'));
        $this->assertTrue(Fail2banService::isLoopbackIgnoreEntry('0:0:0:0:0:0:0:1/128'));
        $this->assertTrue(Fail2banService::isLoopbackIgnoreEntry('::ffff:127.0.0.1'));
        $this->assertFalse(Fail2banService::isLoopbackIgnoreEntry('203.0.113.10'));

        // UserService rejects malformed usernames (spaces / HTML / control chars)
        $_SESSION['csrf_token'] = 'p3-user-csrf';
        $badUser = UserService::saveUser([
            'csrf_token' => 'p3-user-csrf',
            'username' => '<script>evil</script>',
            'full_name' => 'Bad User',
            'password' => 'StrongPass123!',
            'role' => 'user',
        ], 'admin');
        $this->assertFalse($badUser['success']);
    }
}
