<?php
declare(strict_types=1);

require_once __DIR__ . '/../priv_helper.php';

/**
 * Foundational Post-Quantum Cryptography (PQC) policy, capability, and probe service.
 *
 * Lower-triangular dependency rule: PqcService depends ONLY on core config/DB helpers
 * and PrivHelper; higher-level services (ReverseProxyService, BackupService,
 * CertificateController, HealthChecks) consume PqcService.
 */
final class PqcService
{
    public const WEB_MODES = ['hybrid', 'strict_tls13', 'classical'];
    public const TURNS_MODES = ['default', 'tls13_only'];
    public const WEB_MODE_DEFAULT = 'hybrid';
    public const TURNS_MODE_DEFAULT = 'default';

    public const WEB_SETTING_KEY = 'web_tls_policy';
    public const TURNS_SETTING_KEY = 'turns_tls_policy';

    public const HYBRID_CURVES = 'X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1';
    public const STRICT_TLS13_CURVES = 'X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1';
    public const CLASSICAL_CURVES = 'X25519:prime256v1:secp384r1';

    public const AGE_CLASSICAL_RE = '/^AGE-SECRET-KEY-1[QPZRY9X8GF2TVDW0S3JN54KHCE6MUA7L]{58}$/D';
    public const AGE_PQ_RE = '/^AGE-SECRET-KEY-PQ-1[QPZRY9X8GF2TVDW0S3JN54KHCE6MUA7L]+$/D';
    public const MAX_AGE_IDENTITY_LEN = 512;

    public const ALLOWED_ALPNS = ['', 'http/1.1', 'h2,http/1.1', 'stun.turn'];

    public static function webMode(): string
    {
        $val = (string) getSystemSetting(self::WEB_SETTING_KEY, self::WEB_MODE_DEFAULT);
        return in_array($val, self::WEB_MODES, true) ? $val : self::WEB_MODE_DEFAULT;
    }

    public static function turnsMode(): string
    {
        $val = (string) getSystemSetting(self::TURNS_SETTING_KEY, self::TURNS_MODE_DEFAULT);
        return in_array($val, self::TURNS_MODES, true) ? $val : self::TURNS_MODE_DEFAULT;
    }

    public static function proxyCurves(?string $mode = null): string
    {
        $effective = ($mode !== null && in_array($mode, self::WEB_MODES, true)) ? $mode : self::webMode();
        return match ($effective) {
            'strict_tls13' => self::STRICT_TLS13_CURVES,
            'classical' => self::CLASSICAL_CURVES,
            default => self::HYBRID_CURVES,
        };
    }

    public static function proxyProtocols(?string $mode = null): string
    {
        $effective = ($mode !== null && in_array($mode, self::WEB_MODES, true)) ? $mode : self::webMode();
        return $effective === 'strict_tls13' ? 'TLSv1.3' : 'TLSv1.2 TLSv1.3';
    }

    public static function apacheProtocols(?string $mode = null): string
    {
        $effective = ($mode !== null && in_array($mode, self::WEB_MODES, true)) ? $mode : self::webMode();
        return $effective === 'strict_tls13' ? '-all +TLSv1.3' : '-all +TLSv1.2 +TLSv1.3';
    }

    /**
     * @return array<string, mixed>
     */
    public static function applyWebPolicy(string $mode): array
    {
        $mode = trim($mode);
        if (!in_array($mode, self::WEB_MODES, true)) {
            return ['success' => false, 'error' => t('pqc.err_invalid_web_mode')];
        }

        $res = PrivHelper::run(['tls-policy', 'apply-web', $mode]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] !== '' ? $res['output'] : t('pqc.err_apply_web')];
        }

        setSystemSetting(self::WEB_SETTING_KEY, $mode);
        writeAuditLog('security', 'tls_policy', 'web', "Web TLS policy: {$mode}", 'update', $_SESSION['user_id'] ?? null);

        $decoded = json_decode($res['output'], true);
        return [
            'success' => true,
            'mode' => $mode,
            'data' => is_array($decoded) ? $decoded : [],
            'message' => t('pqc.web_applied'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function applyTurnsPolicy(string $mode): array
    {
        $mode = trim($mode);
        if (!in_array($mode, self::TURNS_MODES, true)) {
            return ['success' => false, 'error' => t('pqc.err_invalid_turns_mode')];
        }

        $res = PrivHelper::run(['tls-policy', 'apply-turns', $mode]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] !== '' ? $res['output'] : t('pqc.err_apply_turns')];
        }

        setSystemSetting(self::TURNS_SETTING_KEY, $mode);
        writeAuditLog('security', 'tls_policy', 'turns', "TURNS TLS policy: {$mode}", 'update', $_SESSION['user_id'] ?? null);

        $decoded = json_decode($res['output'], true);
        return [
            'success' => true,
            'mode' => $mode,
            'data' => is_array($decoded) ? $decoded : [],
            'message' => t('pqc.turns_applied'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function applyPolicies(string $webMode, string $turnsMode): array
    {
        $webRes = self::applyWebPolicy($webMode);
        if (empty($webRes['success'])) {
            return $webRes;
        }
        $turnsRes = self::applyTurnsPolicy($turnsMode);
        if (empty($turnsRes['success'])) {
            return $turnsRes;
        }
        return [
            'success' => true,
            'web' => $webRes,
            'turns' => $turnsRes,
            'message' => t('pqc.policies_applied'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $dbWebMode = self::webMode();
        $dbTurnsMode = self::turnsMode();
        $res = PrivHelper::run(['tls-policy', 'status']);
        $decoded = $res['success'] ? json_decode($res['output'], true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $parsed = self::parseStatusPayload($decoded, $dbWebMode, $dbTurnsMode, self::ageCapability());
        if ($parsed['openssl_version'] === '' && !$parsed['status_available']) {
            $localSsl = self::localOpenSslCapability();
            $parsed['openssl_version'] = $localSsl['openssl_version'];
            $parsed['pq_kem_supported'] = $localSsl['pq_kem_supported'];
            $parsed['supported_pq_groups'] = $localSsl['supported_pq_groups'];
        }
        return $parsed;
    }

    /**
     * Pure status mapper for unit tests and live runtime use.
     *
     * @param array<string, mixed> $raw
     * @param ?array<string, mixed> $ageCap
     * @return array<string, mixed>
     */
    public static function parseStatusPayload(array $raw, string $dbWebMode, string $dbTurnsMode, ?array $ageCap = null): array
    {
        $webMode = in_array($dbWebMode, self::WEB_MODES, true) ? $dbWebMode : self::WEB_MODE_DEFAULT;
        $turnsMode = in_array($dbTurnsMode, self::TURNS_MODES, true) ? $dbTurnsMode : self::TURNS_MODE_DEFAULT;
        $groups = [];
        if (isset($raw['supported_pq_groups']) && is_array($raw['supported_pq_groups'])) {
            foreach ($raw['supported_pq_groups'] as $g) {
                if (is_string($g) && $g !== '') {
                    $groups[] = $g;
                }
            }
        }
        $available = $raw !== [];
        return [
            'status_available' => $available,
            'web_mode' => $webMode,
            'turns_mode' => $turnsMode,
            'proxy_curves' => self::proxyCurves($webMode),
            'proxy_protocols' => self::proxyProtocols($webMode),
            'apache_protocols' => self::apacheProtocols($webMode),
            'openssl_version' => is_string($raw['openssl_version'] ?? null) ? $raw['openssl_version'] : '',
            'pq_kem_supported' => !empty($raw['pq_kem_supported']) || $groups !== [],
            'supported_pq_groups' => $groups,
            'web_policy' => is_string($raw['web_policy'] ?? null) ? $raw['web_policy'] : '',
            'web_policy_file_present' => !empty($raw['web_policy_file_present']),
            'web_protocols' => is_string($raw['web_protocols'] ?? null) ? $raw['web_protocols'] : '',
            'web_groups' => is_string($raw['web_groups'] ?? null) ? $raw['web_groups'] : '',
            'nginx_preread_present' => !empty($raw['nginx_preread_present']),
            'turns_policy' => is_string($raw['turns_policy'] ?? null) ? $raw['turns_policy'] : 'default',
            'turns_config_present' => !empty($raw['turns_config_present']),
            'turns_has_ec_curve_name' => !empty($raw['turns_has_ec_curve_name']),
            'turns_tls13_supported' => !empty($raw['turns_tls13_supported']),
            'age' => $ageCap ?? ['installed' => false, 'version' => '', 'pq_supported' => false, 'scheme' => 'X25519'],
        ];
    }

    /**
     * Probe local HTTPS or TURNS endpoint TLS handshake parameters via aipbx-tls-policy.
     * Enforces loopback / configured PORTAL_DOMAIN allowlist before invoking PrivHelper.
     *
     * @return array<string, mixed>
     */
    public static function probeStatus(string $host = '127.0.0.1', int $port = 0, string $alpn = ''): array
    {
        $cleanHost = strtolower(trim($host, " \t\r\n[]"));
        if ($cleanHost === '') {
            $cleanHost = '127.0.0.1';
        }
        $domain = strtolower(trim((string) portalEnv('PORTAL_DOMAIN', '')));
        $allowedHosts = ['127.0.0.1', '::1', 'localhost'];
        if ($domain !== '') {
            $allowedHosts[] = $domain;
        }
        if (!in_array($cleanHost, $allowedHosts, true)) {
            return [
                'ok' => false, 'host' => $cleanHost, 'port' => $port,
                'protocol' => '', 'cipher' => '', 'group' => '', 'pq_negotiated' => false,
                'error' => t('pqc.err_probe_target'),
            ];
        }

        if ($port <= 0) {
            $port = (int) getSystemSetting('portal_https_port', '443');
        }
        if ($port < 1 || $port > 65535) {
            $port = 443;
        }
        $alpn = trim($alpn);
        if (!in_array($alpn, self::ALLOWED_ALPNS, true)) {
            return [
                'ok' => false, 'host' => $cleanHost, 'port' => $port,
                'protocol' => '', 'cipher' => '', 'group' => '', 'pq_negotiated' => false,
                'error' => t('pqc.err_probe_target'),
            ];
        }

        $args = ['tls-policy', 'probe', $cleanHost, (string) $port];
        if ($alpn !== '') {
            $args[] = $alpn;
        }
        $res = PrivHelper::run($args);
        if (!$res['success'] && trim($res['output']) === '') {
            return [
                'ok' => false, 'host' => $cleanHost, 'port' => $port,
                'protocol' => '', 'cipher' => '', 'group' => '', 'pq_negotiated' => false,
                'error' => t('pqc.err_probe_failed'),
            ];
        }
        $parsed = self::parseProbePayload($res['output'], $cleanHost, $port);
        if (!$res['success'] && ($parsed['error'] ?? '') === '') {
            $parsed['error'] = $res['output'];
        }
        return $parsed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function parseProbePayload(string $json, string $host, int $port): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'host' => $host,
                'port' => $port,
                'protocol' => '',
                'cipher' => '',
                'group' => '',
                'pq_negotiated' => false,
                'error' => trim($json) !== '' ? trim($json) : t('pqc.err_probe_failed'),
            ];
        }
        $group = is_string($decoded['group'] ?? null) ? $decoded['group'] : '';
        return [
            'ok' => !empty($decoded['ok']),
            'host' => is_string($decoded['host'] ?? null) ? $decoded['host'] : $host,
            'port' => (int) ($decoded['port'] ?? $port),
            'protocol' => is_string($decoded['protocol'] ?? null) ? $decoded['protocol'] : '',
            'cipher' => is_string($decoded['cipher'] ?? null) ? $decoded['cipher'] : '',
            'group' => $group,
            'pq_negotiated' => !empty($decoded['pq_negotiated']) || stripos($group, 'MLKEM') !== false,
            'error' => is_string($decoded['error'] ?? null) ? $decoded['error'] : '',
        ];
    }

    /**
     * Detect local age / age-keygen PQ encryption capability cleanly without secrets.
     *
     * @return array{installed: bool, version: string, pq_supported: bool, scheme: string}
     */
    public static function ageCapability(): array
    {
        $ageBin = self::findExecutable(['/usr/bin/age', '/usr/local/bin/age']);
        $keygenBin = self::findExecutable(['/usr/bin/age-keygen', '/usr/local/bin/age-keygen']);
        if ($ageBin === null) {
            return ['installed' => false, 'version' => '', 'pq_supported' => false, 'scheme' => 'X25519'];
        }
        $verOut = self::runReadOnlyBinary($ageBin, ['--version']);
        $helpOut = $keygenBin !== null ? self::runReadOnlyBinary($keygenBin, ['-h']) : '';
        return self::parseAgeCapability($verOut, $helpOut);
    }

    /**
     * @return array{installed: bool, version: string, pq_supported: bool, scheme: string}
     */
    public static function parseAgeCapability(string $versionOut, string $keygenHelpOut): array
    {
        $version = '';
        foreach (preg_split('/\r?\n/', trim($versionOut)) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $version = $line;
                break;
            }
        }
        $pq = preg_match('/(?:^|\s)-pq(?:\s|,|$)/m', $keygenHelpOut) === 1;
        return [
            'installed' => $version !== '' || $keygenHelpOut !== '',
            'version' => $version,
            'pq_supported' => $pq,
            'scheme' => $pq ? 'ML-KEM-768 + X25519' : 'X25519',
        ];
    }

    /**
     * @return array{openssl_version: string, pq_kem_supported: bool, supported_pq_groups: string[]}
     */
    public static function localOpenSslCapability(): array
    {
        $bin = self::findExecutable(['/usr/bin/openssl', '/usr/local/bin/openssl']);
        if ($bin === null) {
            return ['openssl_version' => '', 'pq_kem_supported' => false, 'supported_pq_groups' => []];
        }
        return self::parseOpenSslCapability(
            self::runReadOnlyBinary($bin, ['version']),
            self::runReadOnlyBinary($bin, ['list', '-kem-algorithms'])
        );
    }

    /**
     * @return array{openssl_version: string, pq_kem_supported: bool, supported_pq_groups: string[]}
     */
    public static function parseOpenSslCapability(string $versionOut, string $kemOut): array
    {
        $version = trim($versionOut);
        $supported = [];
        foreach (['X25519MLKEM768', 'SecP256r1MLKEM768'] as $group) {
            if (strpos($kemOut, $group) !== false) {
                $supported[] = $group;
            }
        }
        return [
            'openssl_version' => $version,
            'pq_kem_supported' => $supported !== [],
            'supported_pq_groups' => $supported,
        ];
    }

    public static function isValidAgeIdentity(string $key): bool
    {
        $trimmed = trim($key);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_AGE_IDENTITY_LEN) {
            return false;
        }
        return preg_match(self::AGE_CLASSICAL_RE, $trimmed) === 1
            || preg_match(self::AGE_PQ_RE, $trimmed) === 1;
    }

    public static function classifyAgeKey(string $key): string
    {
        $trimmed = trim($key);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_AGE_IDENTITY_LEN) {
            return 'none';
        }
        if (preg_match(self::AGE_PQ_RE, $trimmed) === 1) {
            return 'pq';
        }
        if (preg_match(self::AGE_CLASSICAL_RE, $trimmed) === 1) {
            return 'x25519';
        }
        return 'none';
    }

    public static function ageKeyLabel(string $keyType): string
    {
        return match ($keyType) {
            'pq' => 'ML-KEM-768 + X25519',
            'x25519' => 'X25519',
            default => '',
        };
    }

    /**
     * @param string[] $candidates
     */
    private static function findExecutable(array $candidates): ?string
    {
        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * @param string[] $args
     */
    private static function runReadOnlyBinary(string $bin, array $args): string
    {
        $cmd = escapeshellarg($bin);
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }
        $cmd .= ' 2>&1';
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
        return implode("\n", $out);
    }
}
