<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/GoogleAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/OidcAuthService.php';

final class AuthReturnToTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $origServer = [];

    protected function setUp(): void
    {
        $this->origServer = $_SERVER;
        $_SESSION = [];
        $_GET = [];
        $_POST = [];
        PortalHooks::reset();
        PluginState::resetCache();
        resetAuthRequestCache();
        getRolePermissionsMap(null, true);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->origServer;
        $_SESSION = [];
        $_GET = [];
        $_POST = [];
        PortalHooks::reset();
        PluginState::resetCache();
        resetAuthRequestCache();
        getRolePermissionsMap(null, true);
    }

    public function testSanitizeAcceptsKnownPortalRoutesAndCleansQuery(): void
    {
        $this->assertSame('/extensions?page=2&search=100', AuthReturnTo::sanitize('/extensions?page=2&search=100'));
        $this->assertSame('/cdr-reports?start=2026-12-01&ext=19000', AuthReturnTo::sanitize('/cdr-reports?start=2026-12-01&ext=19000'));
        $this->assertSame('/trunks', AuthReturnTo::sanitize('/trunks/'));
        $this->assertSame('/trunks?tab=1', AuthReturnTo::sanitize('/trunks?tab=1#section2'));
        $this->assertSame('/extensions?page=3', AuthReturnTo::sanitize('/extensions?spa=1&page=3&timeout=1&return_to=%2Ffoo'));
        $this->assertSame('/plugins/whatsapp', AuthReturnTo::sanitize('/plugins/whatsapp'));
        $this->assertSame('/apps/helpdesk-bridge?ticket=42', AuthReturnTo::sanitize('/apps/helpdesk-bridge?ticket=42'));
    }

    public function testSanitizeRejectsOpenRedirectsAndMalformedUris(): void
    {
        $bad = [
            null,
            '',
            '   ',
            'https://evil.example/extensions',
            'http://evil.example/extensions',
            '//evil.example/extensions',
            '/\\evil.example/extensions',
            '/extensions\\evil',
            'javascript:alert(1)',
            'data:text/html,boom',
            "/extensions\r\nSet-Cookie: a=1",
            '/extensions%0d%0aX-Injected:1',
            '/extensions/../trunks',
            '/extensions//trunks',
            '/extensions/%2ftrunks',
            '/extensions?a=' . str_repeat('x', 520),
        ];

        foreach ($bad as $candidate) {
            $this->assertNull(AuthReturnTo::sanitize($candidate), 'Must reject: ' . var_export($candidate, true));
        }
    }

    public function testSanitizeRejectsLoopAuthApiAssetAndInvalidRoutes(): void
    {
        $excluded = [
            '/',
            '/index.php',
            '/login',
            '/login?timeout=1',
            '/login-2fa',
            '/logout',
            '/force-reset',
            '/reset-password?token=abc',
            '/forgot-password',
            '/mobile-login?token=abc',
            '/set-language?lang=en',
            '/accept-license',
            '/auth/google',
            '/auth/microsoft/callback',
            '/auth/oidc',
            '/auth/saml/acs',
            '/api/notices.php',
            '/api/session_status.php',
            '/api/v1/calls',
            '/chat/api/messages',
            '/provision/cfg.xml',
            '/widget-api/config',
            '/meet/abc123',
            '/assets/js/spa_router.js',
            '/.well-known/oauth-protected-resource',
            '/dashboard.php',
            '/does-not-exist-404',
            '/plugins/INVALID_SLUG',
            '/plugins/a',
            '/apps/a',
            '/apps/foo/bar',
        ];

        foreach ($excluded as $candidate) {
            $this->assertNull(AuthReturnTo::sanitize($candidate), 'Must exclude: ' . $candidate);
        }
    }

    public function testCurrentRequestTargetOnlyCapturesInteractiveGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/extensions?page=2';
        $_SERVER['HTTP_ACCEPT'] = 'text/html,application/xhtml+xml';
        unset($_SERVER['HTTP_X_SPA_REQUEST']);
        $this->assertSame('/extensions?page=2', AuthReturnTo::currentRequestTarget());

        // SPA GET with X-SPA-Request is still an interactive page navigation.
        $_SERVER['HTTP_X_SPA_REQUEST'] = '1';
        $_SERVER['HTTP_ACCEPT'] = '*/*';
        $this->assertSame('/extensions?page=2', AuthReturnTo::currentRequestTarget());

        // Pure JSON API callers must not receive return_to.
        unset($_SERVER['HTTP_X_SPA_REQUEST']);
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $this->assertNull(AuthReturnTo::currentRequestTarget());

        // Non-GET requests must never be captured as GET redirects.
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $this->assertNull(AuthReturnTo::currentRequestTarget(), "Must ignore {$method}");
        }
    }

    public function testLoginUrlFormattingAndSanitization(): void
    {
        $this->assertSame('/login', AuthReturnTo::loginUrl(false, null));
        $this->assertSame('/login?timeout=1', AuthReturnTo::loginUrl(true, null));
        $this->assertSame(
            '/login?return_to=%2Fextensions%3Fpage%3D2',
            AuthReturnTo::loginUrl(false, '/extensions?page=2')
        );
        $this->assertSame(
            '/login?timeout=1&return_to=%2Fcdr-reports%3Fext%3D1001',
            AuthReturnTo::loginUrl(true, '/cdr-reports?ext=1001')
        );
        // Invalid or loop-prone return_to targets are silently dropped.
        $this->assertSame('/login?timeout=1', AuthReturnTo::loginUrl(true, 'https://evil.example/x'));
        $this->assertSame('/login?timeout=1', AuthReturnTo::loginUrl(true, '/login?timeout=1'));
        $this->assertSame('/login', AuthReturnTo::loginUrl(false, '/nonexistent-page'));
    }

    public function testCaptureConsumeIsSingleUseAndEnforcesTtl(): void
    {
        $admin = ['id' => 0, 'role' => 'admin', 'extension' => '1001'];

        $this->assertSame('/trunks?tab=1', AuthReturnTo::capture('/trunks?tab=1'));
        $this->assertSame('/trunks?tab=1', AuthReturnTo::peek());

        // First consume returns target and clears session.
        $this->assertSame('/trunks?tab=1', AuthReturnTo::consume('/dashboard', $admin));
        $this->assertNull(AuthReturnTo::peek());

        // Second consume falls back to role home / fallback.
        $this->assertSame('/dashboard', AuthReturnTo::consume('/dashboard', $admin));

        // Expired capture (> MAX_TTL_SECONDS) is discarded.
        AuthReturnTo::capture('/extensions');
        $_SESSION[AuthReturnTo::SESSION_AT_KEY] = time() - (AuthReturnTo::MAX_TTL_SECONDS + 10);
        $this->assertNull(AuthReturnTo::peek());
        $this->assertSame('/dashboard', AuthReturnTo::consume('/dashboard', $admin));
    }

    public function testConsumeEnforcesRbacFallbackAcrossRoles(): void
    {
        $admin = ['id' => 0, 'role' => 'admin', 'extension' => '1001'];
        $user = ['id' => 0, 'role' => 'user', 'extension' => '1002'];
        $userNoExt = ['id' => 0, 'role' => 'user', 'extension' => ''];

        // Admin-only route is allowed for admin, but falls back to /contacts for regular user.
        AuthReturnTo::capture('/system-users');
        $this->assertSame('/contacts', AuthReturnTo::consume(roleHomePath('user'), $user));

        AuthReturnTo::capture('/system-users');
        $this->assertSame('/system-users', AuthReturnTo::consume(roleHomePath('admin'), $admin));

        // /plugins/<slug> is never allowed for non-admin users.
        AuthReturnTo::capture('/plugins/whatsapp');
        $this->assertSame('/contacts', AuthReturnTo::consume(roleHomePath('user'), $user));

        // Universal /security route is allowed for any signed-in user.
        AuthReturnTo::capture('/security');
        $this->assertSame('/security', AuthReturnTo::consume(roleHomePath('user'), $user));

        // /chat requires an extension; user without extension falls back cleanly.
        AuthReturnTo::capture('/chat');
        $this->assertSame('/contacts', AuthReturnTo::consume(roleHomePath('user'), $userNoExt));

        // /apps/<slug> with denied hook falls back cleanly.
        PortalHooks::setProvider('auth.user_app_accessible', static fn(string $slug, array $u): bool => false);
        AuthReturnTo::capture('/apps/whatsapp');
        $this->assertSame('/contacts', AuthReturnTo::consume(roleHomePath('user'), $user));
    }

    public function testGoogleAndOidcLoginConsumeReturnToWithRbacGuard(): void
    {
        $adminUser = [
            'id' => 0,
            'username' => 'admin_rt_test',
            'full_name' => 'Admin ReturnTo',
            'email' => 'admin_rt@example.com',
            'role' => 'admin',
            'extension' => '1001',
            'theme_preference' => 'light',
            'language_preference' => 'en',
            'must_reset_password' => 0,
            'token_epoch' => 0,
        ];
        $regularUser = [
            'id' => 0,
            'username' => 'user_rt_test',
            'full_name' => 'User ReturnTo',
            'email' => 'user_rt@example.com',
            'role' => 'user',
            'extension' => '1002',
            'theme_preference' => 'light',
            'language_preference' => 'en',
            'must_reset_password' => 0,
            'token_epoch' => 0,
        ];

        AuthReturnTo::capture('/queues?tab=members');
        $this->assertSame('/queues?tab=members', GoogleAuthService::loginUser($adminUser, '127.0.0.1', 'Google'));
        $this->assertNull(AuthReturnTo::peek(), 'return_to must be single-use after Google login');

        AuthReturnTo::capture('/system-users');
        $this->assertSame('/contacts', GoogleAuthService::loginUser($regularUser, '127.0.0.1', 'Microsoft'));

        AuthReturnTo::capture('/trunks');
        $this->assertSame('/trunks', OidcAuthService::loginUser($adminUser, '127.0.0.1'));
        $this->assertNull(AuthReturnTo::peek(), 'return_to must be single-use after OIDC login');
    }

    public function testSessionStatusAndNoticesApisArePassiveOnGet(): void
    {
        $sessionStatus = (string) file_get_contents(dirname(__DIR__, 2) . '/api/session_status.php');
        $this->assertStringContainsString("define('AIPBX_API_PASSIVE_SESSION', true)", $sessionStatus);
        $this->assertStringContainsString('session_abort()', $sessionStatus);
        $this->assertStringContainsString("!== 'GET'", $sessionStatus);

        $notices = (string) file_get_contents(dirname(__DIR__, 2) . '/api/notices.php');
        $this->assertStringContainsString("define('AIPBX_API_PASSIVE_SESSION'", $notices);
        $this->assertStringContainsString('session_abort()', $notices);
    }
}
