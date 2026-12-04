<?php
/**
 * SAML 2.0 Auth Plugin - Admin Pre-render Action Handler
 * Handles IdP XML metadata parsing and preview without saving.
 */

return static function (string $slug, array $settings): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['parse_saml_idp_metadata'])) {
        return [];
    }

    if (!function_exists('verifyCSRFToken') || !verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        return ['error' => t('common.invalid_csrf', 'Invalid CSRF token')];
    }

    $raw = $_POST['idp_metadata_xml'] ?? '';
    $xml = is_string($raw) ? trim($raw) : '';
    if ($xml === '' || strlen($xml) > 262144) {
        return ['error' => t('saml.err_empty_metadata', 'Paste up to 256 KB of IdP metadata XML.')];
    }

    require_once dirname(__DIR__, 3) . '/web/src/services/SamlAuthService.php';

    $parsed = SamlAuthService::parseIdpMetadataXml($xml);
    if (!$parsed) {
        $lastErr = SamlAuthService::getLastError();
        return ['error' => sprintf(t('saml.err_metadata_parse_failed', 'Failed to parse IdP XML metadata: %s'), $lastErr ?: 'Invalid XML')];
    }

    return ['message' => 'Metadata preview is ready. Verify the values before updating the IdP settings.'];
};
