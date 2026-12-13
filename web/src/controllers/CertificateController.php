<?php
require_once __DIR__ . '/../services/CertificateService.php';
require_once __DIR__ . '/../services/PqcService.php';

/**
 * /certificates — TLS certificate of the portal, TURNS and SIP-TLS (admin only).
 */
class CertificateController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $message = '';
        $error = '';
        $warning = '';
        $output = '';
        $valMethod = 'http01';
        $wildcard = false;
        $email = '';
        $probeTarget = 'web';
        $probeResult = null;

        if (static::isPost()) {
            $valMethod = (string) ($_POST['validation_method'] ?? 'http01');
            $cfToken = (string) ($_POST['cf_api_token'] ?? '');
            $wildcard = !empty($_POST['cf_wildcard']);
            $email = trim((string) ($_POST['email'] ?? ''));
            $postAction = (string) ($_POST['action'] ?? '');

            if (!static::verifyCsrf()) {
                $res = ['success' => false, 'error' => t('common.invalid_csrf')];
            } elseif ($postAction === 'tls_probe') {
                $probeTarget = (string) ($_POST['probe_target'] ?? 'web');
                $portalPort = max(1, min(65535, (int) getSystemSetting('portal_https_port', '443')));
                [$probePort, $probeAlpn] = match ($probeTarget) {
                    'turns' => [$portalPort, 'stun.turn'],
                    'coturn' => [5349, ''],
                    default => [$portalPort, 'http/1.1'],
                };
                if (!in_array($probeTarget, ['web', 'turns', 'coturn'], true)) {
                    $probeTarget = 'web';
                }
                $probeResult = PqcService::probeStatus('127.0.0.1', $probePort, $probeAlpn);
                if (!empty($probeResult['ok'])) {
                    $res = ['success' => true];
                    $message = sprintf(
                        t('pqc.msg_probe_ok'),
                        (string) ($probeResult['protocol'] ?: 'TLS'),
                        (string) ($probeResult['group'] ?: '—')
                    );
                } else {
                    $res = ['success' => false, 'error' => (string) ($probeResult['error'] ?: t('pqc.err_probe_failed'))];
                }
            } else {
                $res = match ($postAction) {
                    'le_toggle' => CertificateService::setLetsEncryptEnabled(!empty($_POST['letsencrypt_enabled'])),
                    'le_test' => CertificateService::letsEncrypt(true, $email, $valMethod, $cfToken, $wildcard),
                    'le_issue' => CertificateService::letsEncrypt(false, $email, $valMethod, $cfToken, $wildcard),
                    'renew_test' => CertificateService::renew(true),
                    'renew' => CertificateService::renew(false),
                    'selfsigned' => CertificateService::selfSigned(),
                    'names' => CertificateService::saveNames((string) ($_POST['names'] ?? '')),
                    'upload' => CertificateService::installCustom($_FILES, (string) ($_POST['password'] ?? ''), !empty($_POST['allow_mismatch'])),
                    'tls_policy' => PqcService::applyPolicies((string) ($_POST['web_tls_policy'] ?? 'hybrid'), (string) ($_POST['turns_tls_policy'] ?? 'default')),
                    default => ['success' => false, 'error' => t('certificates.action_failed')],
                };
                $done = [
                    'le_toggle' => !empty($res['enabled']) ? 'certificates.msg_le_enabled' : 'certificates.msg_le_disabled',
                    'le_test' => 'certificates.msg_le_test_ok',
                    'le_issue' => 'certificates.msg_le_ok',
                    'renew_test' => 'certificates.msg_renew_test_ok',
                    'renew' => 'certificates.msg_renew_ok',
                    'selfsigned' => 'certificates.msg_selfsigned_ok',
                    'names' => 'certificates.msg_names_ok',
                    'upload' => 'certificates.msg_upload_ok',
                    'tls_policy' => 'pqc.msg_policy_ok',
                ];
                if ($res['success']) {
                    $message = $postAction === 'le_toggle'
                        ? (!empty($res['enabled'])
                            ? t('certificates.msg_le_enabled', "Let's Encrypt enabled.")
                            : t('certificates.msg_le_disabled', "Let's Encrypt disabled."))
                        : t($done[$postAction]);
                    if (!empty($res['warnings'])) {
                        $warning = implode(' ', array_map(fn($w) => sprintf(t('certificates.issue_' . $w), CertificateService::domain()), $res['warnings']));
                    }
                }
            }
            if (!$res['success']) {
                $error = $res['error'] ?? t('certificates.action_failed');
            }
            $output = $res['output'] ?? '';
        }

        static::renderPage('certificates/index', [
            'st' => CertificateService::status(),
            'pqc' => PqcService::status(),
            'probe_target' => $probeTarget,
            'probe_result' => $probeResult,
            'output' => $output,
            'val_method' => $valMethod,
            'cf_wildcard' => $wildcard,
            'email' => $email,
            'csrf_token' => getCSRFToken(),
        ], ['title' => t('certificates.title'), 'message' => $message, 'error' => $error, 'warning' => $warning]);
    }
}
