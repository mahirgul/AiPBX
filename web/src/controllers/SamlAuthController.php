<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/BaseController.php';
require_once __DIR__ . '/../services/SamlAuthService.php';
require_once __DIR__ . '/../services/SsoOnlyService.php';

/**
 * SamlAuthController
 * SAML 2.0 Enterprise Single Sign-On Web and Mobile Authorization / ACS Handler.
 */
class SamlAuthController extends BaseController
{
    /**
     * Initiates SAML AuthnRequest and redirects user to IdP SSO URL.
     */
    public static function login(): void
    {
        if (!SamlAuthService::isEnabled() || (SsoOnlyService::isActive() && SsoOnlyService::provider() !== 'saml')) {
            notify(t('saml.err_disabled', 'SAML 2.0 Single Sign-On is not enabled on this PBX.'), 'warning');
            static::redirect('/login');
            return;
        }

        if (!isHttpsRequest()) {
            notify(t('saml.err_https_required'), 'warning');
            static::redirect('/login');
            return;
        }

        $isMobile = !empty($_GET['mobile']) || (isset($_GET['platform']) && in_array($_GET['platform'], ['android', 'ios'], true));

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $req = SamlAuthService::buildAuthnRequest($isMobile);
        if (!$req || empty($req['url'])) {
            $lastErr = SamlAuthService::getLastError();
            notify(sprintf(t('saml.err_config', 'SAML configuration error: %s'), $lastErr ?: 'IdP SSO URL is invalid'), 'danger');
            static::redirect('/login');
            return;
        }

        header('Location: ' . $req['url']);
        exit;
    }

    /**
     * Assertion Consumer Service (ACS) endpoint.
     * Receives SAMLResponse from IdP via HTTP-POST.
     */
    public static function acs(): void
    {
        // A plugin that was switched off (or superseded by another SSO-only provider) must not sign people in.
        if (!SamlAuthService::isEnabled() || (SsoOnlyService::isActive() && SsoOnlyService::provider() !== 'saml')) {
            notify(t('saml.err_disabled', 'SAML 2.0 Single Sign-On is not enabled on this PBX.'), 'warning');
            static::redirect('/login');
            return;
        }

        $postedResponse = $_POST['SAMLResponse'] ?? '';
        $samlResponse = is_string($postedResponse) ? trim($postedResponse) : '';

        if (empty($samlResponse)) {
            notify(t('saml.err_no_response', 'No SAMLResponse received from Identity Provider.'), 'danger');
            static::redirect('/login');
            return;
        }
        if (strlen($samlResponse) > 524288 || !preg_match('/^[A-Za-z0-9+\/\r\n]+=*$/D', $samlResponse)) {
            notify(sprintf(t('saml.err_auth_failed', 'SAML Single Sign-On failed: %s'), 'Malformed SAMLResponse'), 'danger');
            static::redirect('/login');
            return;
        }

        if (!isHttpsRequest()) {
            notify(t('saml.err_https_required'), 'warning');
            static::redirect('/login');
            return;
        }

        $continuation = ($_POST['saml_continue'] ?? '') === '1';
        if ($continuation) {
            $secFetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
            if (is_string($secFetchSite) && $secFetchSite !== '') {
                if ($secFetchSite !== 'same-origin') {
                    http_response_code(403);
                    return;
                }
            } else {
                // Fail closed when Sec-Fetch-Site is omitted unless Origin/Referer matches this portal's exact origin.
                $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
                $expectedBase = parse_url(SamlAuthService::getBasePortalUrl());
                $actualOrigin = $origin !== '' ? parse_url($origin) : false;
                $expScheme = is_array($expectedBase) ? strtolower((string)($expectedBase['scheme'] ?? '')) : '';
                $expHost = is_array($expectedBase) ? strtolower((string)($expectedBase['host'] ?? '')) : '';
                $expPort = is_array($expectedBase) ? (isset($expectedBase['port']) ? (int)$expectedBase['port'] : ($expScheme === 'https' ? 443 : 80)) : 0;
                $actScheme = is_array($actualOrigin) ? strtolower((string)($actualOrigin['scheme'] ?? '')) : '';
                $actHost = is_array($actualOrigin) ? strtolower((string)($actualOrigin['host'] ?? '')) : '';
                $actPort = is_array($actualOrigin) ? (isset($actualOrigin['port']) ? (int)$actualOrigin['port'] : ($actScheme === 'https' ? 443 : 80)) : -1;
                if ($expHost === '' || $actScheme !== $expScheme || $actHost !== $expHost || $actPort !== $expPort) {
                    http_response_code(403);
                    return;
                }
            }
        }
        if (!$continuation && SamlAuthService::pendingRequest()['id'] === '') {
            header('Cache-Control: no-store');
            header('Content-Type: text/html; charset=UTF-8');
            header('Referrer-Policy: no-referrer');
            header("Content-Security-Policy: default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
            require dirname(__DIR__, 2) . '/templates/views/saml_auth/continuation.php';
            return;
        }

        $result = SamlAuthService::processResponse($samlResponse, $continuation);
        $isMobile = !empty($result['is_mobile']);

        if (!$result['success'] || empty($result['user'])) {
            $err = $result['error'] ?? 'Unknown authentication error';
            if ($isMobile) {
                self::renderMobileCallback(false, t('mobile_api.login_failed', 'Login failed'), null, $err);
                return;
            }
            notify(sprintf(t('saml.err_auth_failed', 'SAML Single Sign-On failed: %s'), htmlspecialchars($err)), 'danger');
            static::redirect('/login');
            return;
        }

        $user = $result['user'];

        // Two-factor authentication check
        if (!empty($user['two_factor_enabled'])) {
            if ($isMobile) {
                self::renderMobileCallback(false, t('google.otp_title', 'Two-step verification'), null, t('google.otp_text', 'Two-step verification is required.'));
                return;
            }
            if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
                @session_start();
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            unset($_SESSION['pending_reset_user_id'], $_SESSION['pending_reset_expires_at'], $_SESSION['pending_reset_epoch'], $_SESSION['pending_reset_2fa_verified']);
            $_SESSION['pending_2fa_user_id'] = (int)$user['id'];
            $_SESSION['pending_2fa_username'] = $user['username'];
            $_SESSION['pending_2fa_full_name'] = $user['full_name'];
            $_SESSION['pending_2fa_expires_at'] = time() + 300;
            $_SESSION['pending_2fa_epoch'] = (int)($user['token_epoch'] ?? 0);
            $_SESSION['pending_2fa_auth_method'] = 'saml';
            $_SESSION['pending_2fa_saml_name_id'] = (string)($result['name_id'] ?? '');
            $_SESSION['pending_2fa_saml_session_index'] = (string)($result['session_index'] ?? '');
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            static::redirect('/login-2fa');
            return;
        }

        // Mobile app sign-in deep link
        if ($isMobile) {
            require_once dirname(__DIR__) . '/services/QrLoginService.php';
            $codeRes = QrLoginService::createGoogleCode((int)$user['id']);
            if (empty($codeRes['success'])) {
                self::renderMobileCallback(false, t('mobile_api.login_failed', 'Login failed'), null, $codeRes['error'] ?? 'Token error');
                return;
            }
            if (function_exists('writeAuditLog')) {
                writeAuditLog(null, 'user_account', (string)$user['id'], "Mobile sign-in code created via SAML 2.0: {$user['username']}", 'login', (int)$user['id']);
            }
            self::renderMobileCallback(true, t('google.login_ok', 'Signed in'), ['code' => $codeRes['token']]);
            return;
        }

        // Web login session
        $redirectUrl = SamlAuthService::loginUserSession($user);
        $_SESSION['saml_name_id'] = (string) ($result['name_id'] ?? '');
        $_SESSION['saml_session_index'] = (string) ($result['session_index'] ?? '');
        if ($redirectUrl === '/force-reset') {
            static::redirect('/force-reset');
            return;
        }

        notify(sprintf(t('saml.welcome', 'Welcome, %s! Signed in via SAML 2.0 SSO.'), htmlspecialchars((string)$user['full_name'])), 'success');

        $returnTo = '/dashboard';
        if (!empty($_SESSION['return_to'])) {
            $rawReturnTo = (string)$_SESSION['return_to'];
            unset($_SESSION['return_to']);
            $returnTo = function_exists('safeLocalRedirect') ? safeLocalRedirect($rawReturnTo, '/dashboard') : '/dashboard';
        } elseif (function_exists('roleHomePath')) {
            $returnTo = roleHomePath((string)$user['role']);
        }

        static::redirect($returnTo);
    }

    /**
     * Outputs SP EntityDescriptor Metadata XML for IdP configuration.
     */
    /** Where the identity provider returns after Single Logout. The AiPBX session already ended. */
    public static function sls(): void
    {
        static::redirect('/login?signed_out=1');
    }

    public static function metadata(): void
    {
        $xml = SamlAuthService::getSpMetadataXml();
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: inline; filename="aipbx-sp-metadata.xml"');
        echo $xml;
        exit;
    }

    /**
     * Builds the deep-link redirect screen for the mobile application.
     *
     * @param array<string, mixed>|null $data
     */
    private static function renderMobileCallback(bool $success, string $title, ?array $data = null, string $errorMessage = ''): void
    {
        $deepLink = 'aipbx://auth?success=' . ($success ? '1' : '0');
        if ($success && !empty($data['code'])) {
            $deepLink .= '&code=' . urlencode((string)$data['code']);
        } else {
            $deepLink .= '&error=' . urlencode($errorMessage);
        }

        header('Referrer-Policy: no-referrer');
        static::renderAuthPage('google_auth/mobile_callback', [
            'success'       => $success,
            'title'         => $title,
            'error_message' => $errorMessage,
            'deep_link'     => $deepLink,
        ], ['title' => $title, 'head' => '<meta name="referrer" content="no-referrer">']);
        exit;
    }
}
