<?php
/**
 * OIDC Auth Plugin - Custom Admin Guide View
 * Rendered below settings form on `/plugins/oidc-auth`.
 *
 * @var array<string, mixed> $plugin
 * @var array<string, mixed> $settings
 * @var array<string, mixed> $masked_settings
 * @var string $csrf_token
 */

require_once dirname(__DIR__, 3) . '/web/src/services/OidcAuthService.php';
$redirectUri = OidcAuthService::getRedirectUri();
$curDiscovery = $settings['discovery_url'] ?? '';

$pluginTabs = [
    'oidc-callback' => ['label' => t('oidc.redirect_uri_title', 'Callback URL'), 'icon' => 'fa-link'],
    'oidc-test' => ['label' => t('oidc.test_discovery_title', 'Test Discovery'), 'icon' => 'fa-vial'],
    'oidc-guides' => ['label' => t('oidc.setup_guides_title', 'Setup Guides'), 'icon' => 'fa-book-open'],
];
?>

<section id="oidc-callback" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo htmlspecialchars(t('oidc.redirect_uri_title', 'Authorized Redirect URI (Callback URL)')); ?></h2>
    <p class="u-muted u-fs-13">
        <?php echo htmlspecialchars(t('oidc.redirect_uri_help', 'Copy and paste this exact URL into the "Valid redirect URIs" or "Authorized redirect URIs" field in your Identity Provider (Keycloak, Azure AD, Authentik, Okta, etc.):')); ?>
    </p>
    <div class="u-flex-gap u-wrap u-ai-center">
        <input type="text" id="oidc_callback_url" class="form-control u-fs-13 u-fw-600" readonly value="<?php echo htmlspecialchars($redirectUri); ?>">
        <button type="button" class="btn btn-secondary u-nowrap" onclick="UIHelper.copyToClipboard(document.getElementById('oidc_callback_url').value)">
            <i class="fas fa-copy"></i> <span id="copy_btn_text"><?php echo htmlspecialchars(t('common.copy', 'Copy')); ?></span>
        </button>
    </div>
</section>

<section id="oidc-test" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo htmlspecialchars(t('oidc.test_discovery_title', 'Test OIDC Discovery / Connectivity')); ?></h2>
    <p class="u-muted u-fs-13">
        <?php echo htmlspecialchars(t('oidc.test_discovery_desc', 'Verify that your AiPBX server can reach your Identity Provider and retrieve the OpenID Connect discovery document before saving or testing sign-in.')); ?>
    </p>
    <form method="POST" class="u-flex-gap u-wrap u-ai-center">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
        <input type="hidden" name="test_oidc_discovery" value="1">
        <input type="text" name="test_discovery_url" class="form-control u-fs-13" placeholder="https://sso.example.com/realms/master/.well-known/openid-configuration" value="<?php echo htmlspecialchars($curDiscovery); ?>">
        <button type="submit" class="btn btn-primary u-nowrap">
            <i class="fas fa-search"></i> <?php echo htmlspecialchars(t('oidc.btn_test_discovery', 'Test Discovery')); ?>
        </button>
    </form>
</section>

<section id="oidc-guides" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo htmlspecialchars(t('oidc.setup_guides_title', 'Identity Provider Configuration Guides')); ?></h2>
    <div class="u-grid-2">
        <!-- Keycloak -->
        <div class="u-pb-16">
            <h4 class="u-m-0-0-12 u-flex-gap u-ai-center u-fs-15">
                <i class="fas fa-key u-info"></i> Keycloak
            </h4>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>Navigate to your <strong>Realm</strong> &rarr; <strong>Clients</strong> &rarr; <strong>Create client</strong>.</li>
                <li>Client type: <strong>OpenID Connect</strong>, Client ID: <code>aipbx</code>.</li>
                <li>Turn <strong>Client authentication</strong> to <strong>ON</strong>.</li>
                <li>Add <code><?php echo htmlspecialchars($redirectUri); ?></code> to <strong>Valid redirect URIs</strong>.</li>
                <li>Under the <strong>Credentials</strong> tab, copy the <strong>Client Secret</strong>.</li>
                <li>Discovery URL: <code>https://&lt;keycloak-host&gt;/realms/&lt;realm&gt;/.well-known/openid-configuration</code></li>
            </ol>
        </div>

        <!-- Microsoft Entra ID (Azure AD) -->
        <div class="u-pb-16">
            <h4 class="u-m-0-0-12 u-flex-gap u-ai-center u-fs-15">
                <i class="fab fa-microsoft u-info"></i> Microsoft Entra ID (Azure AD)
            </h4>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>Go to <strong>Microsoft Entra admin center</strong> &rarr; <strong>App registrations</strong> &rarr; <strong>New registration</strong>.</li>
                <li>Platform: <strong>Web</strong>, Redirect URI: <code><?php echo htmlspecialchars($redirectUri); ?></code>.</li>
                <li>Copy the <strong>Application (client) ID</strong> from Overview.</li>
                <li>Go to <strong>Certificates & secrets</strong> &rarr; <strong>New client secret</strong>.</li>
                <li>Discovery URL: <code>https://login.microsoftonline.com/&lt;tenant-id&gt;/v2.0/.well-known/openid-configuration</code></li>
            </ol>
        </div>

        <!-- Authentik -->
        <div class="u-pb-16">
            <h4 class="u-m-0-0-12 u-flex-gap u-ai-center u-fs-15">
                <i class="fas fa-shield-alt u-info"></i> Authentik
            </h4>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>In Authentik Admin, go to <strong>Applications</strong> &rarr; <strong>Providers</strong> &rarr; <strong>Create Provider</strong>.</li>
                <li>Select <strong>OAuth2/OpenID Provider</strong>.</li>
                <li>Client type: <strong>Confidential</strong>, Redirect URI: <code><?php echo htmlspecialchars($redirectUri); ?></code>.</li>
                <li>Under <strong>Advanced protocol settings</strong>, copy the Discovery URL: <code>https://&lt;authentik&gt;/application/o/&lt;app&gt;/.well-known/openid-configuration</code>.</li>
            </ol>
        </div>

        <!-- Okta -->
        <div class="u-pb-16">
            <h4 class="u-m-0-0-12 u-flex-gap u-ai-center u-fs-15">
                <i class="fas fa-circle-notch u-info"></i> Okta
            </h4>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>Go to <strong>Applications</strong> &rarr; <strong>Create App Integration</strong> &rarr; <strong>OIDC - OpenID Connect</strong>.</li>
                <li>Application type: <strong>Web Application</strong>.</li>
                <li>Sign-in redirect URIs: <code><?php echo htmlspecialchars($redirectUri); ?></code>.</li>
                <li>Copy Client ID and Client Secret from the General tab.</li>
                <li>Discovery URL: <code>https://&lt;okta-domain&gt;/.well-known/openid-configuration</code></li>
            </ol>
        </div>
    </div>
</section>
