<?php

require_once __DIR__ . '/../repositories/MsTeamsRepository.php';
require_once __DIR__ . '/CertificateService.php';
require_once __DIR__ . '/../../config.php';

/**
 * Integration → Microsoft Teams: Direct Routing settings (SBC address, TLS
 * certificate check), the call notification webhook, and a PowerShell script for the
 * Microsoft 365 side generated from the user mappings.
 */
class MsTeamsService
{
    /**
     * Validates that a webhook URL is a valid HTTPS URL whose host resolves exclusively
     * to public IP addresses (rejects loopback, private, link-local, and reserved ranges).
     *
     * @param array<int, string>|null $curlResolve Populated with host:port:ip for CURLOPT_RESOLVE
     */
    public static function validatePublicWebhookUrl(string $webhookUrl, ?array &$curlResolve = null, bool $requireDnsResolution = true): bool
    {
        $curlResolve = [];
        if ($webhookUrl === '' || !str_starts_with($webhookUrl, 'https://') || !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($webhookUrl);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $rawHost = (string)($parts['host'] ?? '');
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $rawHost = substr($rawHost, 1, -1);
        }
        $host = rtrim($rawHost, '.');
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $lowerHost = strtolower($host);
        if (
            $lowerHost === 'localhost'
            || $lowerHost === 'localhost.localdomain'
            || $lowerHost === 'metadata.google.internal'
            || $lowerHost === 'metadata.goog'
            || str_ends_with($lowerHost, '.localhost')
            || str_ends_with($lowerHost, '.local')
            || str_ends_with($lowerHost, '.internal')
        ) {
            return false;
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : 443;
        if ($port < 1) {
            return false;
        }

        $isPublicIp = null;
        $isPublicIp = static function (string $ip) use (&$isPublicIp): bool {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return false;
            }
            $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
            if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
                $flags |= FILTER_FLAG_GLOBAL_RANGE;
            }
            if (strlen($bin) === 16) {
                if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                    $mapped = @inet_ntop(substr($bin, 12));
                    return is_string($mapped) && $isPublicIp($mapped);
                }
                if ($bin === str_repeat("\x00", 16) || $bin === (str_repeat("\x00", 15) . "\x01")) {
                    return false;
                }
                $b0 = ord($bin[0]);
                $b1 = ord($bin[1]);
                if (($b0 & 0xFE) === 0xFC || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) || $b0 === 0xFF) {
                    return false;
                }
                return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
            }
            $b = array_values(unpack('C4', $bin) ?: []);
            if (count($b) !== 4) {
                return false;
            }
            if (
                $b[0] === 0
                || $b[0] === 10
                || ($b[0] === 100 && ($b[1] & 0xC0) === 64)
                || $b[0] === 127
                || ($b[0] === 169 && $b[1] === 254)
                || ($b[0] === 172 && $b[1] >= 16 && $b[1] <= 31)
                || ($b[0] === 192 && $b[1] === 168)
                || $b[0] >= 224
            ) {
                return false;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
        };

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $isPublicIp($host);
        }

        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-\.]+\.[a-zA-Z]{2,}$/', $host)) {
            return false;
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip']) && is_string($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        if (empty($ips)) {
            $v4s = @gethostbynamel($host);
            if (is_array($v4s)) {
                $ips = $v4s;
            }
        }
        if (empty($ips)) {
            return !$requireDnsResolution;
        }
        foreach ($ips as $ip) {
            if (!$isPublicIp($ip)) {
                return false;
            }
        }
        $pinHost = strtolower($rawHost);
        $formattedIps = array_map(
            static fn(string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            array_values(array_unique($ips))
        );
        $curlResolve = ["{$pinHost}:{$port}:" . implode(',', $formattedIps)];
        return true;
    }

    public const ASTERISK_CERT_PATH = CertificateService::ASTERISK_CRT;
    public const ASTERISK_KEY_PATH = '/etc/asterisk/keys/privkey.pem';
    private const ALLOWED_CUSTOM_CERT_DIRS = ['/etc/asterisk/keys/', '/etc/ssl/aipbx/'];

    /**
     * Confines custom TLS certificate/key paths to the managed Asterisk/AiPBX TLS
     * directories and rejects traversal, control characters, and symlinks.
     */
    public static function isAllowedCustomCertPath(string $path): bool
    {
        if ($path === '') {
            return true;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $path) || str_contains($path, '..')) {
            return false;
        }
        $matched = false;
        foreach (self::ALLOWED_CUSTOM_CERT_DIRS as $prefix) {
            if (str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)) {
                $matched = true;
                break;
            }
        }
        if (!$matched || is_link($path)) {
            return false;
        }
        if (file_exists($path)) {
            $real = realpath($path);
            if ($real === false) {
                return false;
            }
            foreach (self::ALLOWED_CUSTOM_CERT_DIRS as $prefix) {
                $realPrefix = realpath(rtrim($prefix, '/'));
                if ($realPrefix !== false && str_starts_with($real, $realPrefix . '/')) {
                    return true;
                }
            }
            return false;
        }
        return true;
    }

    /**
     * Returns a masked display string for a stored Teams webhook URL without exposing
     * its secret path/token in rendered HTML.
     */
    public static function maskWebhookUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '••••••••';
        }
        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        $host = (string)$parts['host'];
        $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
        return "{$scheme}://{$host}{$port}/••••••••";
    }

    /**
     * Resolves the effective TLS certificate for Teams Direct Routing:
     * defaults to the active certificate managed in /certificates (synced to Asterisk),
     * or falls back to a custom path when explicitly configured.
     *
     * @param array<string, mixed> $settings
     * @return array{source: string, cert_path: string, key_path: string, system_mode: string, system_domain: string, system_extra_names: list<string>, asterisk_synced: bool, cert: array<string, mixed>}
     */
    public static function resolveTlsCert(array $settings): array
    {
        $source = (($settings['teams_tls_cert_source'] ?? 'system') === 'custom') ? 'custom' : 'system';
        $sys = CertificateService::status();

        if ($source === 'custom') {
            $certPath = trim((string)($settings['teams_tls_cert_path'] ?? ''));
            $keyPath = trim((string)($settings['teams_tls_key_path'] ?? ''));
            $cert = self::isAllowedCustomCertPath($certPath)
                ? self::inspectTlsCert($certPath)
                : [
                    'exists'  => false,
                    'message' => t('ms_teams.cert_invalid'),
                    'color'   => 'danger',
                    'details' => null,
                ];
            return [
                'source'             => 'custom',
                'cert_path'          => $certPath,
                'key_path'           => $keyPath,
                'system_mode'        => (string)($sys['mode'] ?? ''),
                'system_domain'      => (string)($sys['domain'] ?? ''),
                'system_extra_names' => is_array($sys['extra_names'] ?? null) ? $sys['extra_names'] : [],
                'asterisk_synced'    => !empty($sys['copies']['asterisk']['same']),
                'cert'               => $cert,
            ];
        }

        // Inspect /etc/ssl/aipbx/active.crt (world-readable) with fallback to Asterisk's copy.
        $inspectPath = is_readable(CertificateService::ACTIVE_CRT)
            ? CertificateService::ACTIVE_CRT
            : self::ASTERISK_CERT_PATH;

        return [
            'source'             => 'system',
            'cert_path'          => self::ASTERISK_CERT_PATH,
            'key_path'           => self::ASTERISK_KEY_PATH,
            'system_mode'        => (string)($sys['mode'] ?? ''),
            'system_domain'      => (string)($sys['domain'] ?? ''),
            'system_extra_names' => is_array($sys['extra_names'] ?? null) ? $sys['extra_names'] : [],
            'asterisk_synced'    => !empty($sys['copies']['asterisk']['same']),
            'cert'               => self::inspectTlsCert($inspectPath),
        ];
    }

    /**
     * Validates and saves the Direct Routing settings.
     */
    public static function saveDirectRoutingSettings(array $post): array
    {
        $enabled = !empty($post['teams_enabled']) ? '1' : '0';
        $domain = trim($post['teams_domain'] ?? '');
        $port = trim($post['teams_sip_port'] ?? '5061');
        $certPath = trim($post['teams_tls_cert_path'] ?? '');
        $keyPath = trim($post['teams_tls_key_path'] ?? '');
        $sbcName = trim($post['teams_sbc_name'] ?? '');

        if (array_key_exists('teams_tls_cert_source', $post)) {
            $certSource = ($post['teams_tls_cert_source'] === 'custom') ? 'custom' : 'system';
        } elseif ($certPath !== '' && $certPath !== self::ASTERISK_CERT_PATH && $certPath !== CertificateService::ACTIVE_CRT) {
            $certSource = 'custom';
        } else {
            $certSource = 'system';
        }

        if ($certSource === 'system') {
            $certPath = self::ASTERISK_CERT_PATH;
            $keyPath = self::ASTERISK_KEY_PATH;
        } else {
            foreach ([$certPath, $keyPath] as $customPath) {
                if (!self::isAllowedCustomCertPath($customPath)) {
                    return ['success' => false, 'error' => t('ms_teams.cert_invalid')];
                }
            }
        }

        if ($enabled === '1' && $domain === '') {
            return ['success' => false, 'error' => t('ms_teams.msg_err_domain_required')];
        }

        if ($domain !== '' && !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-\.]+\.[a-zA-Z]{2,}$/', $domain)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_domain')];
        }

        $portInt = (int)$port;
        if ($portInt < 1 || $portInt > 65535) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_port')];
        }

        $settings = [
            'teams_enabled'         => $enabled,
            'teams_domain'          => $domain,
            'teams_sip_port'        => (string)$portInt,
            'teams_tls_cert_source' => $certSource,
            'teams_tls_cert_path'   => $certPath,
            'teams_tls_key_path'    => $keyPath,
            'teams_sbc_name'        => $sbcName !== '' ? $sbcName : $domain,
        ];

        MsTeamsRepository::saveSettings($settings);
        writeAuditLog('ms_teams', 'settings', 0, 'MS Teams: direct routing ' . ($enabled === '1' ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);

        return [
            'success' => true,
            'message' => t('ms_teams.msg_save_dr_success'),
        ];
    }

    /**
     * Validates and saves the webhook notification settings.
     */
    public static function saveWebhookSettings(array $post): array
    {
        $enabled = !empty($post['teams_webhook_enabled']) ? '1' : '0';
        $webhookUrl = trim((string)($post['teams_webhook_url'] ?? ''));

        if ($webhookUrl === '' && empty($post['clear_teams_webhook_url'])) {
            $existingUrl = trim((string)(MsTeamsRepository::currentSettings()['teams_webhook_url'] ?? ''));
            if ($existingUrl !== '') {
                $webhookUrl = $existingUrl;
            }
        }

        if ($enabled === '1' && $webhookUrl === '') {
            return ['success' => false, 'error' => t('ms_teams.msg_err_webhook_required')];
        }

        $dummyResolve = [];
        if ($webhookUrl !== '' && !self::validatePublicWebhookUrl($webhookUrl, $dummyResolve, false)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_webhook_url')];
        }

        $settings = [
            'teams_webhook_enabled'     => $enabled,
            'teams_webhook_url'         => $webhookUrl,
            'teams_notify_missed_calls' => !empty($post['teams_notify_missed_calls']) ? '1' : '0',
            'teams_notify_voicemail'    => !empty($post['teams_notify_voicemail']) ? '1' : '0',
            'teams_notify_queue_alerts' => !empty($post['teams_notify_queue_alerts']) ? '1' : '0',
            'teams_notify_cdr_summary'  => !empty($post['teams_notify_cdr_summary']) ? '1' : '0',
            'teams_notify_fax'          => !empty($post['teams_notify_fax']) ? '1' : '0',
            'teams_mask_numbers'        => !empty($post['teams_mask_numbers']) ? '1' : '0',
        ];

        MsTeamsRepository::saveSettings($settings);
        self::syncPluginWebhookSettings($settings);
        writeAuditLog('ms_teams', 'settings', 0, 'MS Teams: notifications ' . ($enabled === '1' ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);

        return [
            'success' => true,
            'message' => t('ms_teams.msg_save_webhook_success'),
        ];
    }

    /**
     * Creates or updates a Teams user mapping with audit logging.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function saveUserMapping(array $post): array
    {
        $isUpdate = !empty($post['id']) && (int)$post['id'] > 0;
        $res = MsTeamsRepository::saveUserMapping($post);
        if (!empty($res['success'])) {
            $id = (int)($res['id'] ?? ($post['id'] ?? 0));
            $ext = trim((string)($post['extension'] ?? ''));
            writeAuditLog(
                'ms_teams',
                'teams_user_mappings',
                $id,
                'MS Teams mapping ext ' . $ext,
                $isUpdate ? 'update' : 'create',
                $_SESSION['user_id'] ?? null
            );
        }
        return $res;
    }

    /**
     * Deletes a Teams user mapping with audit logging.
     *
     * @return array{success: bool, message: string}
     */
    public static function deleteUserMapping(int $id): array
    {
        if ($id <= 0) {
            return ['success' => false, 'message' => t('ms_teams.msg_invalid_id')];
        }
        $existing = MsTeamsRepository::findUserMapping($id);
        $ok = MsTeamsRepository::deleteUserMapping($id);
        if ($ok) {
            $label = is_array($existing) ? ('MS Teams mapping ext ' . (string)($existing['extension'] ?? $id)) : ('MS Teams mapping #' . $id);
            writeAuditLog('ms_teams', 'teams_user_mappings', $id, $label, 'delete', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'message' => t('ms_teams.msg_delete_success')];
        }
        return ['success' => false, 'message' => t('ms_teams.msg_delete_error')];
    }

    /**
     * Toggles direct_routing_enabled on a Teams user mapping with audit logging.
     *
     * @return array{success: bool, message?: string, error?: string, enabled?: bool}
     */
    public static function toggleUserMapping(int $id): array
    {
        $res = MsTeamsRepository::toggleUserMapping($id);
        if (!empty($res['success'])) {
            $state = !empty($res['enabled']) ? 'on' : 'off';
            writeAuditLog('ms_teams', 'teams_user_mappings', $id, 'MS Teams mapping direct routing ' . $state, 'update', $_SESSION['user_id'] ?? null);
        }
        return $res;
    }

    /**
     * Sends a test notification to the Microsoft Teams webhook address.
     */
    public static function sendTestWebhook(string $webhookUrl): array
    {
        $curlResolve = [];
        if (!self::validatePublicWebhookUrl($webhookUrl, $curlResolve)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_webhook_url')];
        }

        $payload = [
            '@type'      => 'MessageCard',
            '@context'   => 'https://schema.org/extensions',
            'summary'    => t('srv_teams.test_summary'),
            'themeColor' => '6264A7',
            'title'      => t('srv_teams.test_title'),
            'sections'   => [
                [
                    'activityTitle'    => t('srv_teams.test_activity'),
                    'activitySubtitle' => t('srv_teams.test_subtitle'),
                    'activityImage'    => 'https://raw.githubusercontent.com/mahirgul/AiPBX/main/docs/logo.png',
                    'facts'            => [
                        ['name' => t('srv_teams.f_status'), 'value' => t('srv_teams.f_status_ok')],
                        ['name' => t('srv_teams.f_time'), 'value' => formatDateTime(null, true)],
                        ['name' => t('srv_teams.f_server'), 'value' => gethostname() ?: 'AiPBX Gateway'],
                        ['name' => t('srv_teams.f_type'), 'value' => t('srv_teams.f_type_test')],
                    ],
                    'text'             => t('srv_teams.test_text'),
                ],
            ],
            'potentialAction' => [
                [
                    '@type'   => 'OpenURI',
                    'name'    => t('ms_teams.title'),
                    'targets' => [
                        ['os' => 'default', 'uri' => portalBaseUrl() . '/ms-teams'],
                    ],
                ],
            ],
        ];

        return self::sendCard($webhookUrl, $payload);
    }

    /** @var null|callable(string, array, array): array Test transport after destination validation. */
    public static $webhookHttp = null;

    public static function notifyEvent(string $event, array $envelope): void
    {
        $flags = ['call.missed' => 'teams_notify_missed_calls', 'fax.received' => 'teams_notify_fax',
            'voicemail.created' => 'teams_notify_voicemail'];
        if (!isset($flags[$event])) { return; }
        $cfg = MsTeamsRepository::currentSettings();
        if ($cfg['teams_webhook_enabled'] !== '1' || $cfg[$flags[$event]] !== '1') { return; }
        $data = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        $facts = [];
        foreach (['src', 'dst', 'caller', 'caller_id', 'extension', 'did_number', 'pages', 'duration'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $value = (string) $data[$key];
                if (($cfg['teams_mask_numbers'] ?? '0') === '1' && !in_array($key, ['pages', 'duration'], true)) {
                    $value = preg_replace('/\d(?=(?:\D*\d){2})/', '*', $value);
                }
                $facts[] = ['name' => $key, 'value' => htmlspecialchars(mb_substr($value, 0, 200), ENT_QUOTES, 'UTF-8')];
            }
        }
        $result = self::sendCard($cfg['teams_webhook_url'], [
            '@type' => 'MessageCard', '@context' => 'https://schema.org/extensions',
            'summary' => $event, 'title' => $event, 'themeColor' => '6264A7',
            'sections' => [['facts' => $facts]],
        ]);
        if (!$result['success']) { throw new RuntimeException('Teams event delivery failed'); }
    }

    /**
     * Mirror Microsoft Teams notification settings into `sys_plugin_settings` so
     * the isolated `ms-teams` service receives them over its Unix socket without DB access.
     *
     * @param array<string, mixed>|null $settings
     */
    public static function syncPluginWebhookSettings(?array $settings = null): void
    {
        if (!is_file(dirname(__DIR__) . '/core/PluginManager.php')) {
            return;
        }
        require_once dirname(__DIR__) . '/core/PluginManager.php';
        $cfg = $settings ?? MsTeamsRepository::currentSettings();
        $keys = [
            'teams_webhook_enabled'     => false,
            'teams_webhook_url'         => true,
            'teams_notify_missed_calls' => false,
            'teams_notify_voicemail'    => false,
            'teams_notify_fax'          => false,
            'teams_mask_numbers'        => false,
        ];
        try {
            foreach ($keys as $key => $isSecret) {
                if (array_key_exists($key, $cfg)) {
                    PluginManager::setSetting('ms-teams', $key, (string)$cfg[$key], $isSecret);
                }
            }
        } catch (\Throwable $ignore) {
        }
    }

    private static function sendCard(string $webhookUrl, array $payload): array
    {
        $curlResolve = [];
        if (!self::validatePublicWebhookUrl($webhookUrl, $curlResolve)) {
            return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_webhook_url')];
        }
        if (self::$webhookHttp !== null) {
            return (self::$webhookHttp)($webhookUrl, $payload, $curlResolve);
        }
        if (is_file(dirname(__DIR__) . '/core/PluginManager.php')) {
            require_once dirname(__DIR__) . '/core/PluginManager.php';
            if (PluginManager::isServiceEnforced('ms-teams')) {
                try {
                    $res = PluginManager::callServiceHook('ms-teams', 'sendCard', [
                        'webhook_url' => $webhookUrl,
                        'card'        => $payload,
                    ], 12000);
                } catch (\Throwable $e) {
                    return ['success' => false, 'error' => rtrim(t('ms_teams.msg_err_curl'), ': ')];
                }
                if (!empty($res['ok'])) {
                    return ['success' => true, 'message' => t('ms_teams.msg_webhook_test_success')];
                }
                if (($res['error'] ?? '') === 'invalid_webhook_url') {
                    return ['success' => false, 'error' => t('ms_teams.msg_err_invalid_webhook_url')];
                }
                $httpCode = (int)($res['http_code'] ?? 0);
                $curlErrno = (int)($res['curl_errno'] ?? 0);
                if ($curlErrno !== 0 || $httpCode === 0) {
                    return ['success' => false, 'error' => rtrim(t('ms_teams.msg_err_curl'), ': ')];
                }
                return [
                    'success' => false,
                    'error'   => rtrim(t('ms_teams.msg_err_teams_response'), ': ') . " (HTTP {$httpCode})",
                ];
            }
        }
        $jsonPayload = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init($webhookUrl);
        if ($ch === false) {
            return ['success' => false, 'error' => rtrim(t('ms_teams.msg_err_curl'), ': ')];
        }
        $responseBody = '';
        $receivedBytes = 0;
        $maxStoreBytes = 65536;
        $maxTotalBytes = 262144;
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_PROXY, '');
        if (!empty($curlResolve)) {
            curl_setopt($ch, CURLOPT_RESOLVE, $curlResolve);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($jsonPayload),
        ]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$responseBody, &$receivedBytes, $maxStoreBytes, $maxTotalBytes): int {
            $len = strlen($chunk);
            $receivedBytes += $len;
            if ($receivedBytes > $maxTotalBytes) {
                return 0;
            }
            $rem = $maxStoreBytes - strlen($responseBody);
            if ($rem > 0) {
                $responseBody .= substr($chunk, 0, $rem);
            }
            return $len;
        });

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($ch);

        if ($curlErrno !== 0) {
            return ['success' => false, 'error' => rtrim(t('ms_teams.msg_err_curl'), ': ')];
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['success' => true, 'message' => t('ms_teams.msg_webhook_test_success')];
        }

        return [
            'success' => false,
            'error'   => rtrim(t('ms_teams.msg_err_teams_response'), ': ') . " (HTTP {$httpCode})",
        ];
    }

    /**
     * Checks that the TLS certificate file exists, is valid, and how many days are left.
     */
    public static function inspectTlsCert(string $certPath): array
    {
        if ($certPath === '' || !is_file($certPath)) {
            return [
                'exists'     => false,
                'message'    => t('ms_teams.cert_not_found'),
                'color'      => 'warning',
                'details'    => null,
            ];
        }

        $content = @file_get_contents($certPath);
        if (!$content) {
            return [
                'exists'     => false,
                'message'    => t('ms_teams.cert_unreadable'),
                'color'      => 'danger',
                'details'    => null,
            ];
        }

        $parsed = @openssl_x509_parse($content);
        if (!$parsed) {
            return [
                'exists'     => true,
                'message'    => t('ms_teams.cert_invalid'),
                'color'      => 'danger',
                'details'    => null,
            ];
        }

        $validToTimestamp = $parsed['validTo_time_t'] ?? 0;
        $now = time();
        $daysRemaining = (int)floor(($validToTimestamp - $now) / 86400);

        $cn = $parsed['subject']['CN'] ?? ($parsed['subject']['commonName'] ?? t('ms_teams.cert_unknown'));
        $issuer = $parsed['issuer']['O'] ?? ($parsed['issuer']['CN'] ?? t('ms_teams.cert_unknown'));

        $sans = [];
        if (!empty($parsed['extensions']['subjectAltName'])) {
            $sans = array_map('trim', explode(',', $parsed['extensions']['subjectAltName']));
        }

        $isExpired = $daysRemaining <= 0;
        $isExpiringSoon = $daysRemaining > 0 && $daysRemaining <= 30;

        return [
            'exists'         => true,
            'cn'             => $cn,
            'issuer'         => $issuer,
            'valid_from'     => formatDate($parsed['validFrom_time_t'] ?? 0),
            'valid_to'       => formatDate($validToTimestamp),
            'days_remaining' => $daysRemaining,
            'sans'           => $sans,
            'is_expired'     => $isExpired,
            'color'          => $isExpired ? 'danger' : ($isExpiringSoon ? 'warning' : 'success'),
            'message'        => $isExpired
                ? sprintf(t('srv_teams.cert_expired'), $daysRemaining)
                : ($isExpiringSoon ? sprintf(t('srv_teams.cert_soon'), $daysRemaining) : sprintf(t('srv_teams.cert_ok'), $daysRemaining)),
        ];
    }

    /**
     * Generates the Microsoft 365 PowerShell configuration script dynamically.
     */
    public static function generatePowerShellScript(array $settings, array $mappings): string
    {
        $psSingleQuote = static function (string $val): string {
            $cleaned = preg_replace('/[\x00-\x1F\x7F\p{C}\x{0085}\x{2028}\x{2029}\x{2018}\x{2019}\x{201A}\x{201B}\x{2032}\x{FF07}]+/u', '', $val);
            return str_replace("'", "''", is_string($cleaned) ? $cleaned : '');
        };
        $psComment = static function (string $val): string {
            $cleaned = preg_replace('/[\r\n\x00-\x1F\x7F\p{C}\x{0085}\x{2028}\x{2029}]+/u', ' ', $val);
            return trim(is_string($cleaned) ? $cleaned : '');
        };

        $rawDomain = !empty($settings['teams_domain']) ? (string)$settings['teams_domain'] : 'sbc.aipbx.com';
        $domain = $psSingleQuote(preg_replace('/[^a-zA-Z0-9.\-]/', '', $rawDomain) ?: 'sbc.aipbx.com');
        $portInt = !empty($settings['teams_sip_port']) ? (int)$settings['teams_sip_port'] : 5061;
        $port = (string)(($portInt >= 1 && $portInt <= 65535) ? $portInt : 5061);
        $pstnUsage = 'AiPBX-PSTN';
        $voiceRoute = 'AiPBX-DirectRoute';
        $voicePolicy = 'AiPBX-VoicePolicy';

        $output = [];
        $output[] = "# ==============================================================================";
        $output[] = "# AiPBX - Microsoft Teams Direct Routing configuration script";
        $output[] = "# Generated: " . date('Y-m-d H:i:s');
        $output[] = "# SBC FQDN: {$domain} (Port: {$port})";
        $output[] = "# ==============================================================================";
        $output[] = "";
        $output[] = "# 1. Install and connect the Microsoft Teams PowerShell module (if needed)";
        $output[] = "if (-not (Get-Module -ListAvailable -Name MicrosoftTeams)) {";
        $output[] = "    Write-Host 'Installing the MicrosoftTeams module...' -ForegroundColor Cyan";
        $output[] = "    Install-Module -Name MicrosoftTeams -Scope CurrentUser -Force -AllowClobber";
        $output[] = "}";
        $output[] = "Write-Host 'Connecting to Microsoft 365...' -ForegroundColor Cyan";
        $output[] = "Connect-MicrosoftTeams";
        $output[] = "";
        $output[] = "# 2. Define AiPBX SBC gateway";
        $output[] = "Write-Host 'Defining SBC PSTN gateway: {$domain}:{$port}' -ForegroundColor Cyan";
        $output[] = "\$existingSbc = Get-CsOnlinePSTNGateway -Identity '{$domain}' -ErrorAction SilentlyContinue";
        $output[] = "if (\$null -eq \$existingSbc) {";
        $output[] = "    New-CsOnlinePSTNGateway -Fqdn '{$domain}' `";
        $output[] = "        -SipSignalingPort {$port} `";
        $output[] = "        -MaxConcurrentSessions 100 `";
        $output[] = "        -Enabled \$true `";
        $output[] = "        -ForwardCallHistory \$false `";
        $output[] = "        -ForwardPai \$true";
        $output[] = "} else {";
        $output[] = "    Set-CsOnlinePSTNGateway -Identity '{$domain}' `";
        $output[] = "        -SipSignalingPort {$port} `";
        $output[] = "        -Enabled \$true";
        $output[] = "}";
        $output[] = "";
        $output[] = "# 3. PSTN usage and voice routing policies";
        $output[] = "Write-Host 'Creating the voice routing policy...' -ForegroundColor Cyan";
        $output[] = "Set-CsOnlinePstnUsage -Identity Global -Usage @{Add='{$pstnUsage}'} -ErrorAction SilentlyContinue";
        $output[] = "";
        $output[] = "\$existingRoute = Get-CsOnlineVoiceRoute -Identity '{$voiceRoute}' -ErrorAction SilentlyContinue";
        $output[] = "if (\$null -eq \$existingRoute) {";
        $output[] = "    New-CsOnlineVoiceRoute -Identity '{$voiceRoute}' `";
        $output[] = "        -Priority 1 `";
        $output[] = "        -NumberPattern '.*' `";
        $output[] = "        -OnlinePstnGatewayList '{$domain}' `";
        $output[] = "        -OnlinePstnUsages '{$pstnUsage}'";
        $output[] = "}";
        $output[] = "";
        $output[] = "\$existingPolicy = Get-CsOnlineVoiceRoutingPolicy -Identity '{$voicePolicy}' -ErrorAction SilentlyContinue";
        $output[] = "if (\$null -eq \$existingPolicy) {";
        $output[] = "    New-CsOnlineVoiceRoutingPolicy -Identity '{$voicePolicy}' `";
        $output[] = "        -OnlinePstnUsages '{$pstnUsage}' `";
        $output[] = "        -Description 'AiPBX Direct Routing PBX Policy'";
        $output[] = "}";
        $output[] = "";
        $output[] = "# 4. User and extension mappings";

        if (empty($mappings)) {
            $output[] = "# No user mapping has been set up in the portal yet.";
            $output[] = "# Example user assignment command:";
            $output[] = "# Grant-CsOnlineVoiceRoutingPolicy -Identity 'user@yourdomain.com' -PolicyName '{$voicePolicy}'";
            $output[] = "# Set-CsPhoneNumberAssignment -Identity 'user@yourdomain.com' -PhoneNumber '+90212XXXXXXX' -PhoneNumberType DirectRouting";
        } else {
            foreach ($mappings as $m) {
                if (empty($m['direct_routing_enabled'])) continue;
                $upn = $psSingleQuote((string)($m['teams_upn'] ?? ''));
                $ext = $psSingleQuote(preg_replace('/[^0-9]/', '', (string)($m['extension'] ?? '')) ?? '');
                $rawPhone = !empty($m['phone_number']) ? (string)$m['phone_number'] : "+{$ext}";
                $phone = $psSingleQuote(preg_replace('/[^0-9+]/', '', $rawPhone) ?? '');
                $displayName = $psComment((string)($m['display_name'] ?? $m['full_name'] ?? ''));
                if ($displayName !== '') {
                    $output[] = "# {$displayName} (Extension: {$ext})";
                }

                $output[] = "Write-Host 'Assigning user: {$upn} (extension: {$ext})' -ForegroundColor Green";
                $output[] = "Grant-CsOnlineVoiceRoutingPolicy -Identity '{$upn}' -PolicyName '{$voicePolicy}'";
                $output[] = "Set-CsPhoneNumberAssignment -Identity '{$upn}' -PhoneNumber '{$phone}' -PhoneNumberType DirectRouting";
            }
        }

        $output[] = "";
        $output[] = "# 5. Status check";
        $output[] = "Write-Host '--- SBC Gateway Status ---' -ForegroundColor Yellow";
        $output[] = "Get-CsOnlinePSTNGateway -Identity '{$domain}' | Format-List Fqdn, SipSignalingPort, Enabled, Status";
        $output[] = "Write-Host 'Done! Your AiPBX - Teams Direct Routing connection is ready.' -ForegroundColor Green";

        return implode("\n", $output);
    }
}
