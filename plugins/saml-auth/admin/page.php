<?php
/**
 * SAML 2.0 Auth Plugin - Custom Admin Guide View
 * Rendered below settings form on `/plugins/saml-auth`.
 *
 * @var array<string, mixed> $plugin
 * @var array<string, mixed> $settings
 * @var array<string, mixed> $masked_settings
 * @var string $csrf_token
 */

require_once dirname(__DIR__, 3) . '/web/src/services/SamlAuthService.php';

$spEntityId = SamlAuthService::getSpEntityId();
$acsUrl = SamlAuthService::getAcsUrl();
$metadataUrl = SamlAuthService::getMetadataUrl();

$pluginTabs = [
    'saml-endpoints' => ['label' => t('saml.sp_details_title', 'Service Provider'), 'icon' => 'fa-link'],
    'saml-import' => ['label' => t('saml.import_idp_title', 'Import Metadata'), 'icon' => 'fa-file-import'],
    'saml-guides' => ['label' => t('saml.guides_title', 'Setup Guides'), 'icon' => 'fa-book-open'],
];
?>

<section id="saml-endpoints" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo htmlspecialchars(t('saml.sp_details_title', 'AiPBX Service Provider (SP) Endpoints')); ?></h2>
    <p class="u-muted u-fs-13">
        <?php echo htmlspecialchars(t('saml.sp_details_desc', 'Configure these values into your Identity Provider (Microsoft Entra ID, Okta, Keycloak, Authentik, ADFS, etc.):')); ?>
    </p>

    <div class="u-d-grid u-gap-12">
        <div>
            <label class="form-label u-fw-600">
                <?php echo htmlspecialchars(t('saml.sp_entity_id_label', 'Identifier (SP Entity ID)')); ?>
            </label>
            <div class="u-flex-gap u-wrap">
                <input type="text" id="saml_sp_entity_id" class="form-control u-fs-13 u-fw-600" readonly value="<?php echo htmlspecialchars($spEntityId); ?>">
                <button type="button" class="btn btn-secondary u-nowrap" onclick="UIHelper.copyToClipboard(document.getElementById('saml_sp_entity_id').value)">
                    <i class="fas fa-copy"></i> <span><?php echo htmlspecialchars(t('common.copy', 'Copy')); ?></span>
                </button>
            </div>
        </div>

        <div>
            <label class="form-label u-fw-600">
                <?php echo htmlspecialchars(t('saml.acs_url_label', 'Reply URL (Assertion Consumer Service / ACS URL)')); ?>
            </label>
            <div class="u-flex-gap u-wrap">
                <input type="text" id="saml_acs_url" class="form-control u-fs-13 u-fw-600" readonly value="<?php echo htmlspecialchars($acsUrl); ?>">
                <button type="button" class="btn btn-secondary u-nowrap" onclick="UIHelper.copyToClipboard(document.getElementById('saml_acs_url').value)">
                    <i class="fas fa-copy"></i> <span><?php echo htmlspecialchars(t('common.copy', 'Copy')); ?></span>
                </button>
            </div>
        </div>

        <div class="u-flex-gap u-wrap u-ai-center u-mt-6">
            <a href="/auth/saml/metadata" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary u-fs-13">
                <i class="fas fa-file-code"></i> <?php echo htmlspecialchars(t('saml.btn_view_metadata', 'Download / View SP Metadata XML')); ?>
            </a>
            <span class="u-fs-12 u-muted">
                (<code><?php echo htmlspecialchars($metadataUrl); ?></code>)
            </span>
        </div>
    </div>
</section>

<section id="saml-import" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo htmlspecialchars(t('saml.import_idp_title', 'Quick Setup: Parse & Import IdP XML Metadata')); ?></h2>
    <p class="u-muted u-fs-13">
        <?= htmlspecialchars(t('saml.preview_idp_desc', 'Paste IdP metadata to preview the entity ID, sign-in URL and public certificate before updating settings.')) ?>
    </p>

    <form method="POST" action="/plugins/saml-auth#plugin-settings">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
        <input type="hidden" name="parse_saml_idp_metadata" value="1">

        <div class="u-mb-12">
            <textarea name="idp_metadata_xml" class="form-control u-fs-12" rows="5" placeholder="Paste <?xml version='1.0' ... ?> <EntityDescriptor xmlns='urn:oasis:names:tc:SAML:2.0:metadata' ... here"></textarea>
        </div>

        <button type="submit" class="btn btn-primary u-nowrap">
            <i class="fas fa-file-import"></i> <?= htmlspecialchars(t('saml.preview_metadata', 'Preview metadata')) ?>
        </button>
    </form>
    <?php
    $xml = $_POST['idp_metadata_xml'] ?? null;
    $preview = is_string($xml) && strlen($xml) <= 262144 && isset($_POST['parse_saml_idp_metadata'])
        && is_string($_POST['csrf_token'] ?? null) && verifyCSRFToken($_POST['csrf_token'])
        ? SamlAuthService::parseIdpMetadataXml($xml) : null;
    ?>
    <?php if ($preview !== null): ?>
        <dl class="u-mt-12">
            <dt>IdP Entity ID</dt><dd><code><?= htmlspecialchars($preview['entity_id']) ?></code></dd>
            <dt>Sign-in URL</dt><dd><code><?= htmlspecialchars($preview['sso_url']) ?></code></dd>
        </dl>
        <label class="form-label" for="saml-preview-cert">Public certificate</label>
        <textarea class="form-control" id="saml-preview-cert" readonly rows="4"><?= htmlspecialchars($preview['x509_cert']) ?></textarea>
    <?php endif; ?>
    <?php foreach (SamlAuthService::trustedCertificates() as $certificate): ?>
        <?php $info = @openssl_x509_parse(SamlAuthService::formatCertPem($certificate)); ?>
        <?php if (!empty($info['validTo_time_t']) && $info['validTo_time_t'] < time() + 30 * 86400): ?>
            <p class="alert alert-warning u-mt-12">A trusted IdP certificate expires on <?= htmlspecialchars(gmdate('Y-m-d', $info['validTo_time_t'])) ?> (UTC).</p>
        <?php endif; ?>
    <?php endforeach; ?>

</section>

<section id="saml-guides" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo htmlspecialchars(t('saml.guides_title', 'Identity Provider Configuration Guides')); ?></h2>
    <div class="u-grid-2">
        <!-- Microsoft Entra ID Card -->
        <div class="u-pb-16">
            <div class="u-flex-gap u-ai-center u-mb-10">
                <i class="fab fa-microsoft u-info"></i>
                <strong class="u-fs-14">Microsoft Entra ID (Azure AD)</strong>
            </div>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>Go to <strong>Microsoft Entra admin center &gt; Enterprise applications</strong>.</li>
                <li>Click <strong>New application &gt; Create your own application &gt; Integrate any other application (Non-gallery)</strong>.</li>
                <li>Open <strong>Single sign-on</strong> and choose <strong>SAML</strong>.</li>
                <li>Set <strong>Identifier (Entity ID)</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($spEntityId); ?></code></li>
                <li>Set <strong>Reply URL (ACS URL)</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($acsUrl); ?></code></li>
                <li>Download <strong>Federation Metadata XML</strong> and paste it into the parser above!</li>
            </ol>
        </div>

        <!-- Okta SAML Card -->
        <div class="u-pb-16">
            <div class="u-flex-gap u-ai-center u-mb-10">
                <i class="fas fa-shield-alt u-info"></i>
                <strong class="u-fs-14">Okta SAML 2.0</strong>
            </div>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>In Okta Admin Console, navigate to <strong>Applications &gt; Create App Integration</strong>.</li>
                <li>Select <strong>SAML 2.0</strong> and click <strong>Next</strong>.</li>
                <li>Set <strong>Single sign-on URL</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($acsUrl); ?></code></li>
                <li>Set <strong>Audience URI (SP Entity ID)</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($spEntityId); ?></code></li>
                <li>Set <strong>Name ID format</strong> to <code>EmailAddress</code>.</li>
                <li>Copy Okta <strong>Metadata URL</strong> or XML into the parser tool above.</li>
            </ol>
        </div>

        <!-- Keycloak Card -->
        <div class="u-pb-16">
            <div class="u-flex-gap u-ai-center u-mb-10">
                <i class="fas fa-key u-info"></i>
                <strong class="u-fs-14">Keycloak SAML</strong>
            </div>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>Navigate to <strong>Clients &gt; Create client</strong>.</li>
                <li>Client type: <strong>SAML</strong>. Client ID: <code class="u-word-break-break-all"><?php echo htmlspecialchars($spEntityId); ?></code></li>
                <li>Set <strong>Master SAML Processing URL</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($acsUrl); ?></code></li>
                <li>Enable <strong>Sign Assertions</strong> and <strong>Force POST Binding</strong>.</li>
                <li>Export Keycloak SAML keys/metadata into AiPBX.</li>
            </ol>
        </div>

        <!-- Authentik Card -->
        <div class="u-pb-16">
            <div class="u-flex-gap u-ai-center u-mb-10">
                <i class="fas fa-id-badge u-info"></i>
                <strong class="u-fs-14">Authentik SAML Provider</strong>
            </div>
            <ol class="u-fs-13 u-muted u-lh-1-6">
                <li>Go to <strong>Applications &gt; Providers &gt; Create Provider</strong> and choose <strong>SAML Provider</strong>.</li>
                <li>Set <strong>ACS URL</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($acsUrl); ?></code></li>
                <li>Set <strong>Audience</strong> to: <code class="u-word-break-break-all"><?php echo htmlspecialchars($spEntityId); ?></code></li>
                <li>Download provider metadata XML or copy X.509 certificate.</li>
            </ol>
        </div>
    </div>
</section>
