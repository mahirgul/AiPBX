<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/priv_helper.php';
require_once dirname(__DIR__) . '/db_helper.php';
require_once __DIR__ . '/SsoOnlyService.php';

/**
 * Active/Standby High Availability orchestration service (issue #203).
 *
 * Delegates all privileged filesystem, SSH, MariaDB, AstDB, systemd fencing,
 * and Keepalived operations to /usr/local/sbin/aipbx-ha via PrivHelper.
 */
final class HighAvailabilityService
{
    public const STATUS_FILE = '/var/lib/aipbx-system/ha-status.json';
    public const JOB_FILE = '/var/lib/aipbx-system/ha-job.json';
    public const LOG_FILE = '/var/log/aipbx/ha.log';
    public const DEFAULT_SSH_PORT = 22;
    public const DEFAULT_CHECK_INTERVAL_SEC = 5;
    public const DEFAULT_FAILOVER_TIMEOUT_SEC = 20;
    public const DEFAULT_FAILBACK_STABLE_SEC = 60;
    public const SYNC_INTERVALS = [1, 5, 10, 15, 30, 60];

    private const RE_HOSTNAME = '/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D';
    private const RE_KNOWN_HOST = '/^(?:\[?[A-Za-z0-9.:_-]+\]?(?::[0-9]{1,5})?(?:,\[?[A-Za-z0-9.:_-]+\]?(?::[0-9]{1,5})?)*|\|1\|[A-Za-z0-9+\/=]+\|[A-Za-z0-9+\/=]+) (?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) ([A-Za-z0-9+\/=]+)(?: [^\r\n\x00]*)?$/D';
    private const RE_SSH_PUBKEY = '/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) ([A-Za-z0-9+\/=]{16,})(?: ([A-Za-z0-9._@:\/+\-]{1,128}))?$/D';
    private const RE_IFACE = '/^[A-Za-z0-9_.:-]{1,15}$/D';
    private const RE_AUTH_PASS = '/^[A-Za-z0-9._@%^&*+\-]{1,8}$/D';

    /**
     * Read current HA cluster status via PrivHelper (with readable state-file fallback).
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $available = false;
        $rawData = null;

        $res = PrivHelper::run(['ha', 'status']);
        if ($res['success']) {
            $decoded = json_decode($res['output'], true);
            if (is_array($decoded)) {
                $rawData = $decoded;
                $available = true;
            }
        }

        if ($rawData === null) {
            $rawData = self::readJson(self::STATUS_FILE);
            if ($rawData !== null) {
                $available = true;
            }
        }

        $job = is_array($rawData['job'] ?? null) ? $rawData['job'] : (self::readJson(self::JOB_FILE) ?? []);
        if (self::isJobAbandoned($job, time())) {
            $job['state'] = 'failed';
            $job['step'] = t('ha.job_interrupted');
        }

        $role = (string) ($rawData['role'] ?? 'standalone');
        if (!in_array($role, ['standalone', 'primary', 'standby'], true)) {
            $role = 'standalone';
        }

        $vipRaw = is_array($rawData['vip'] ?? null) ? $rawData['vip'] : [];
        $wdRaw = is_array($rawData['watchdog'] ?? null) ? $rawData['watchdog'] : [];
        $wdStateRaw = is_array($rawData['watchdog_state'] ?? null) ? $rawData['watchdog_state'] : [];
        $defaultPref = in_array($role, ['primary', 'standby'], true) ? $role : 'primary';
        $prefRole = (string) ($wdRaw['preferred_role'] ?? $defaultPref);
        if (!in_array($prefRole, ['primary', 'standby'], true)) {
            $prefRole = $defaultPref;
        }
        $wdEnabled = !empty($wdRaw['enabled']);

        $version = (string) ($rawData['version'] ?? '');
        if ($version === '' && defined('AIPBX_VERSION')) {
            $version = (string) AIPBX_VERSION;
        }

        $normalized = [
            'available' => $available,
            'role' => $role,
            'peer_host' => (string) ($rawData['peer_host'] ?? ''),
            'ssh_port' => (int) ($rawData['ssh_port'] ?? self::DEFAULT_SSH_PORT),
            'has_peer_pubkey' => !empty($rawData['has_peer_pubkey']),
            'has_known_hosts' => !empty($rawData['has_known_hosts']),
            'promoted_at' => (int) ($rawData['promoted_at'] ?? 0),
            'pubkey' => (string) ($rawData['pubkey'] ?? ''),
            'pubkey_fingerprint' => (string) ($rawData['pubkey_fingerprint'] ?? ''),
            'sync_interval_min' => max(1, (int) ($rawData['sync_interval_min'] ?? 5)),
            'sync_media' => !empty($rawData['sync_media']),
            'last_sync_at' => (int) ($rawData['last_sync_at'] ?? 0),
            'last_sync_attempt_at' => (int) ($rawData['last_sync_attempt_at'] ?? 0),
            'last_sync_status' => (string) ($rawData['last_sync_status'] ?? ''),
            'last_sync_lag_sec' => isset($rawData['last_sync_lag_sec'])
                ? (int) $rawData['last_sync_lag_sec']
                : null,
            'last_sync_bytes' => (int) ($rawData['last_sync_bytes'] ?? 0),
            'last_sync_duration_ms' => (int) ($rawData['last_sync_duration_ms'] ?? 0),
            'last_sync_error' => (string) ($rawData['last_sync_error'] ?? ''),
            'version' => $version,
            'peer_version' => (string) ($rawData['peer_version'] ?? ''),
            'peer_role' => (string) ($rawData['peer_role'] ?? ''),
            'standby_fenced' => !empty($rawData['standby_fenced']),
            'fenced_units_active' => array_values(array_map('strval', (array) ($rawData['fenced_units_active'] ?? []))),
            'vip' => [
                'enabled' => !empty($vipRaw['enabled']),
                'interface' => (string) ($vipRaw['interface'] ?? ''),
                'vip_cidr' => (string) ($vipRaw['vip_cidr'] ?? ''),
                'virtual_router_id' => (int) ($vipRaw['virtual_router_id'] ?? 51),
                'priority' => (int) ($vipRaw['priority'] ?? ($role === 'primary' ? 150 : 100)),
                'unicast_peer' => (string) ($vipRaw['unicast_peer'] ?? ''),
                'vrrp_state' => (string) ($vipRaw['vrrp_state'] ?? ''),
                'vrrp_updated_at' => (int) ($vipRaw['vrrp_updated_at'] ?? 0),
            ],
            'keepalived_installed' => !empty($rawData['keepalived_installed']),
            'tailscale_missing' => !empty($rawData['tailscale_missing']),
            'watchdog' => [
                'enabled' => $wdEnabled,
                'preferred_role' => $prefRole,
                'check_interval_sec' => max(2, (int) ($wdRaw['check_interval_sec'] ?? self::DEFAULT_CHECK_INTERVAL_SEC)),
                'failover_timeout_sec' => max(10, (int) ($wdRaw['failover_timeout_sec'] ?? self::DEFAULT_FAILOVER_TIMEOUT_SEC)),
                'auto_failback' => !empty($wdRaw['auto_failback']),
                'failback_stable_sec' => max(10, (int) ($wdRaw['failback_stable_sec'] ?? self::DEFAULT_FAILBACK_STABLE_SEC)),
                'failback_wait_idle' => !array_key_exists('failback_wait_idle', $wdRaw) || !empty($wdRaw['failback_wait_idle']),
                'quorum_host' => (string) ($wdRaw['quorum_host'] ?? ''),
                'readdress_on_failover' => !empty($wdRaw['readdress_on_failover']),
                'failover_old_ip' => (string) ($wdRaw['failover_old_ip'] ?? ''),
                'failover_new_ip' => (string) ($wdRaw['failover_new_ip'] ?? ''),
                'service_active' => !empty($wdRaw['service_active']),
            ],
            'watchdog_state' => [
                'phase' => (string) ($wdStateRaw['phase'] ?? ($wdEnabled ? 'watching' : 'disabled')),
                'peer_down_sec' => max(0, (int) ($wdStateRaw['peer_down_sec'] ?? 0)),
                'peer_stable_sec' => max(0, (int) ($wdStateRaw['peer_stable_sec'] ?? 0)),
                'last_probe_ok' => array_key_exists('last_probe_ok', $wdStateRaw) && is_bool($wdStateRaw['last_probe_ok'])
                    ? $wdStateRaw['last_probe_ok']
                    : null,
                'last_ping_ok' => array_key_exists('last_ping_ok', $wdStateRaw) && is_bool($wdStateRaw['last_ping_ok'])
                    ? $wdStateRaw['last_ping_ok']
                    : null,
                'last_probe_at' => (int) ($wdStateRaw['last_probe_at'] ?? 0),
                'last_probe_role' => (string) ($wdStateRaw['last_probe_role'] ?? ''),
                'last_probe_error' => (string) ($wdStateRaw['last_probe_error'] ?? ''),
                'quorum_ok' => array_key_exists('quorum_ok', $wdStateRaw) && is_bool($wdStateRaw['quorum_ok'])
                    ? $wdStateRaw['quorum_ok']
                    : null,
                'waiting_idle' => !empty($wdStateRaw['waiting_idle']),
                'active_calls' => max(0, (int) ($wdStateRaw['active_calls'] ?? 0)),
                'last_event' => (string) ($wdStateRaw['last_event'] ?? ''),
                'last_event_at' => (int) ($wdStateRaw['last_event_at'] ?? 0),
            ],
            'job' => [
                'state' => (string) ($job['state'] ?? 'idle'),
                'op' => (string) ($job['op'] ?? ''),
                'step' => (string) ($job['step'] ?? ''),
                'updated_at' => (string) ($job['updated_at'] ?? ''),
            ],
        ];
        if (array_key_exists('peer_reachable', (array) $rawData)) {
            $normalized['peer_reachable'] = (bool) $rawData['peer_reachable'];
        }
        return $normalized;
    }

    /**
     * Pure health status evaluator for HealthChecks integration and overview badges.
     *
     * @param array<string, mixed> $status
     * @return array{0: string, 1: string}
     */
    public static function healthEvaluation(array $status, int $now): array
    {
        $role = (string) ($status['role'] ?? 'standalone');
        if ($role === '' || $role === 'standalone') {
            return ['off', t('ha.health_off', 'HA is disabled (standalone node)')];
        }

        $activeFenced = array_values(array_filter(array_map('strval', (array) ($status['fenced_units_active'] ?? []))));
        if ($role === 'standby') {
            if ($activeFenced !== []) {
                return ['fail', sprintf(
                    t('ha.health_split_brain', 'Split-brain risk: standby node has active telephony units (%s)'),
                    implode(', ', $activeFenced)
                )];
            }
            if (empty($status['standby_fenced'])) {
                return ['fail', t('ha.health_standby_unfenced', 'Standby node is missing its active-services fence')];
            }
        }

        if ($role === 'primary' && ($status['peer_role'] ?? '') === 'primary') {
            return ['fail', t('ha.health_dual_primary', 'Split-brain detected: peer node also reports primary role')];
        }

        if (($status['last_sync_status'] ?? '') === 'failed') {
            $err = trim((string) ($status['last_sync_error'] ?? ''));
            return ['fail', $err !== ''
                ? sprintf(t('ha.health_sync_failed_err', 'Last HA replication failed: %s'), $err)
                : t('ha.health_sync_failed', 'Last HA replication failed')];
        }

        if (array_key_exists('peer_reachable', $status) && $status['peer_reachable'] === false) {
            return ['warn', t('ha.health_peer_unreachable', 'HA peer node is unreachable')];
        }

        $ver = trim((string) ($status['version'] ?? ''));
        $peerVer = trim((string) ($status['peer_version'] ?? ''));
        if ($ver !== '' && $peerVer !== '' && $ver !== $peerVer) {
            return ['warn', sprintf(t('ha.health_version_mismatch', 'AiPBX version mismatch (local %s vs peer %s)'), $ver, $peerVer)];
        }

        $intervalMin = max(1, (int) ($status['sync_interval_min'] ?? 5));
        $lastSyncAt = (int) ($status['last_sync_at'] ?? 0);
        if ($lastSyncAt <= 0) {
            return ['warn', t('ha.health_never_synced', 'Initial HA state replication has not completed yet')];
        }

        $lag = max(0, $now - $lastSyncAt);
        if ($lag > 3 * $intervalMin * 60) {
            return ['warn', sprintf(t('ha.health_sync_stale', 'HA replication is stale (%d min since last sync)'), (int) floor($lag / 60))];
        }

        $watchdog = is_array($status['watchdog'] ?? null) ? $status['watchdog'] : [];
        if (!empty($watchdog['enabled']) && array_key_exists('service_active', $watchdog) && $watchdog['service_active'] === false) {
            return ['warn', t('ha.health_watchdog_inactive', 'Automatic failover watchdog is enabled but its service is not running')];
        }

        if (!empty($status['tailscale_missing'])) {
            return ['warn', 'Tailscale is set up but not installed on this server: run "sudo aipbx-vpn ts-install"'];
        }

        return ['ok', sprintf(t('ha.health_ok', 'HA %s node healthy (last sync %d s ago)'), $role, $lag)];
    }

    /**
     * Validate primary/standby replication pairing parameters.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function validatePeerConfig(array $input, bool $isStandby): array
    {
        $peerHost = self::validateHost((string) ($input['peer_host'] ?? ''));
        $sshPort = self::validatePort($input['ssh_port'] ?? self::DEFAULT_SSH_PORT);
        $rawKnownHosts = (string) ($input['known_hosts'] ?? '');
        $knownHosts = trim($rawKnownHosts) !== '' || !$isStandby
            ? self::validateKnownHosts($rawKnownHosts)
            : '';
        $syncMedia = !empty($input['sync_media']);

        $cfg = [
            'peer_host' => $peerHost,
            'ssh_port' => $sshPort,
            'known_hosts' => $knownHosts,
            'sync_media' => $syncMedia,
        ];

        if ($isStandby) {
            $cfg['peer_pubkey'] = self::validateSshPubkey((string) ($input['peer_pubkey'] ?? ''));
        } else {
            $intervalRaw = $input['sync_interval_min'] ?? 5;
            if (is_bool($intervalRaw) || preg_match('/^[0-9]{1,4}$/D', (string) $intervalRaw) !== 1) {
                throw new \InvalidArgumentException(t('ha.err_interval'));
            }
            $interval = (int) $intervalRaw;
            if ($interval < 1 || $interval > 1440) {
                throw new \InvalidArgumentException(t('ha.err_interval'));
            }
            $cfg['sync_interval_min'] = $interval;
            $rawPeerPubkey = trim((string) ($input['peer_pubkey'] ?? ''));
            if ($rawPeerPubkey !== '') {
                $cfg['peer_pubkey'] = self::validateSshPubkey($rawPeerPubkey);
            }
        }

        return $cfg;
    }

    /**
     * Validate automatic failover & failback watchdog policy inputs.
     *
     * @param array<string, mixed> $input
     * @return array{
     *   enabled:bool,
     *   preferred_role:string,
     *   check_interval_sec:int,
     *   failover_timeout_sec:int,
     *   auto_failback:bool,
     *   failback_stable_sec:int,
     *   failback_wait_idle:bool,
     *   quorum_host:string,
     *   readdress_on_failover:bool,
     *   failover_old_ip:string,
     *   failover_new_ip:string
     * }
     */
    public static function validateWatchdogConfig(array $input): array
    {
        $enabled = self::parseBool($input['enabled'] ?? false, false);
        $prefRole = strtolower(trim((string) ($input['preferred_role'] ?? 'primary')));
        if (!in_array($prefRole, ['primary', 'standby'], true)) {
            throw new \InvalidArgumentException(t('ha.err_wd_preferred_role'));
        }

        $interval = self::parseBoundedInt(
            $input['check_interval_sec'] ?? self::DEFAULT_CHECK_INTERVAL_SEC,
            2,
            30,
            self::DEFAULT_CHECK_INTERVAL_SEC,
            t('ha.err_wd_interval')
        );
        $failoverTimeout = self::parseBoundedInt(
            $input['failover_timeout_sec'] ?? self::DEFAULT_FAILOVER_TIMEOUT_SEC,
            10,
            600,
            self::DEFAULT_FAILOVER_TIMEOUT_SEC,
            t('ha.err_wd_failover_timeout')
        );
        if ($failoverTimeout < $interval) {
            throw new \InvalidArgumentException(t('ha.err_wd_failover_timeout'));
        }

        $autoFailback = self::parseBool($input['auto_failback'] ?? false, false);
        $failbackStable = self::parseBoundedInt(
            $input['failback_stable_sec'] ?? self::DEFAULT_FAILBACK_STABLE_SEC,
            10,
            3600,
            self::DEFAULT_FAILBACK_STABLE_SEC,
            t('ha.err_wd_failback_stable')
        );
        if ($failbackStable < $interval) {
            throw new \InvalidArgumentException(t('ha.err_wd_failback_stable'));
        }

        $waitIdle = array_key_exists('failback_wait_idle', $input)
            ? self::parseBool($input['failback_wait_idle'], true)
            : true;

        $quorumHost = trim((string) ($input['quorum_host'] ?? ''));
        if ($quorumHost !== '') {
            try {
                $quorumHost = self::validateHost($quorumHost);
            } catch (\InvalidArgumentException) {
                throw new \InvalidArgumentException(t('ha.err_wd_quorum_host'));
            }
        }

        $readdress = self::parseBool($input['readdress_on_failover'] ?? false, false);
        $oldIp = trim((string) ($input['failover_old_ip'] ?? ''));
        $newIp = trim((string) ($input['failover_new_ip'] ?? ''));
        if ($readdress) {
            if (!self::isUsableIpv4($oldIp) || !self::isUsableIpv4($newIp) || $oldIp === $newIp) {
                throw new \InvalidArgumentException(t('ha.err_wd_readdress_ips'));
            }
        } else {
            $oldIp = '';
            $newIp = '';
        }

        return [
            'enabled' => $enabled,
            'preferred_role' => $prefRole,
            'check_interval_sec' => $interval,
            'failover_timeout_sec' => $failoverTimeout,
            'auto_failback' => $autoFailback,
            'failback_stable_sec' => $failbackStable,
            'failback_wait_idle' => $waitIdle,
            'quorum_host' => $quorumHost,
            'readdress_on_failover' => $readdress,
            'failover_old_ip' => $oldIp,
            'failover_new_ip' => $newIp,
        ];
    }

    private static function isUsableIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $parts = array_map('intval', explode('.', $ip));
        if ($parts[0] === 0 || $parts[0] === 127 || $parts[0] >= 224) {
            return false;
        }
        if ($parts[0] === 169 && $parts[1] === 254) {
            return false;
        }
        return $ip !== '255.255.255.255';
    }

    /**
     * Validate Keepalived VRRP Virtual IP parameters.
     *
     * @param array<string, mixed> $input
     * @return array{interface:string,vip_cidr:string,virtual_router_id:int,priority:int,unicast_peer:string,auth_pass:string}
     */
    public static function validateVipConfig(array $input): array
    {
        $iface = trim((string) ($input['interface'] ?? ''));
        if (preg_match(self::RE_IFACE, $iface) !== 1 || in_array($iface, ['lo', '.', '..'], true) || str_starts_with($iface, '-')) {
            throw new \InvalidArgumentException(t('ha.err_interface'));
        }

        $vipCidr = self::validateVipCidr((string) ($input['vip_cidr'] ?? ''));

        $vridRaw = $input['virtual_router_id'] ?? 51;
        if (is_bool($vridRaw) || preg_match('/^[0-9]{1,3}$/D', (string) $vridRaw) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_vrid'));
        }
        $vrid = (int) $vridRaw;
        if ($vrid < 1 || $vrid > 255) {
            throw new \InvalidArgumentException(t('ha.err_vrid'));
        }

        $prioRaw = $input['priority'] ?? 100;
        if (is_bool($prioRaw) || preg_match('/^[0-9]{1,3}$/D', (string) $prioRaw) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_priority'));
        }
        $priority = (int) $prioRaw;
        if ($priority < 1 || $priority > 254) {
            throw new \InvalidArgumentException(t('ha.err_priority'));
        }

        $unicastPeer = trim((string) ($input['unicast_peer'] ?? ''));
        if ($unicastPeer !== '' && filter_var($unicastPeer, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException(t('ha.err_unicast_peer'));
        }

        $authPass = trim((string) ($input['auth_pass'] ?? ''));
        if ($authPass !== '' && preg_match(self::RE_AUTH_PASS, $authPass) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_auth_pass'));
        }

        return [
            'interface' => $iface,
            'vip_cidr' => $vipCidr,
            'virtual_router_id' => $vrid,
            'priority' => $priority,
            'unicast_peer' => $unicastPeer,
            'auth_pass' => $authPass,
        ];
    }

    /** @return array<string, mixed> */
    public static function initPrimary(array $post): array
    {
        try {
            $cfg = self::validatePeerConfig($post, false);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $json = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return ['success' => false, 'error' => t('ha.err_request')];
        }

        $res = PrivHelper::run(['ha', 'init-primary'], $json);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }

        writeAuditLog('ha', 'cluster', 'primary', 'Configured node as HA primary (peer ' . $cfg['peer_host'] . ')', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_primary_configured')];
    }

    /** @return array<string, mixed> */
    public static function initStandby(array $post): array
    {
        try {
            $cfg = self::validatePeerConfig($post, true);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $json = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return ['success' => false, 'error' => t('ha.err_request')];
        }

        $res = PrivHelper::run(['ha', 'init-standby'], $json);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }

        writeAuditLog('ha', 'cluster', 'standby', 'Configured node as HA standby (peer ' . $cfg['peer_host'] . ')', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_standby_configured')];
    }

    /** @return array<string, mixed> */
    public static function syncNow(): array
    {
        $res = PrivHelper::run(['ha', 'sync']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        writeAuditLog('ha', 'sync', '', 'Manual HA replication sync started', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_sync_started')];
    }

    /** @return array<string, mixed> */
    public static function checkCluster(): array
    {
        $res = PrivHelper::run(['ha', 'check']);
        $decoded = json_decode($res['output'], true);
        if (is_array($decoded) && isset($decoded['status'])) {
            return ['success' => true, 'report' => $decoded];
        }
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        return ['success' => false, 'error' => t('ha.err_action_failed')];
    }

    /**
     * Promote standby to active primary (requires typed confirmation and password unless SSO-only).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function promote(array $post, int $userId): array
    {
        if ($err = self::verifyAdminConfirmation($post, $userId, 'PROMOTE', 'promote')) {
            return $err;
        }

        $force = !empty($post['force']);
        $switchover = !empty($post['switchover']);
        if ($force && $switchover) {
            return ['success' => false, 'error' => t('ha.err_force_and_switchover')];
        }

        $args = ['ha', 'promote'];
        if ($force) {
            $args[] = '--force';
        } elseif ($switchover) {
            $args[] = '--switchover';
        }

        $oldIp = trim((string) ($post['readdress_old'] ?? ''));
        $newIp = trim((string) ($post['readdress_new'] ?? ''));
        if ($oldIp !== '' || $newIp !== '') {
            if (!self::isUsableIpv4($oldIp) || !self::isUsableIpv4($newIp) || $oldIp === $newIp) {
                return ['success' => false, 'error' => t('ha.err_readdress_ips')];
            }
            $args[] = '--readdress';
            $args[] = $oldIp;
            $args[] = $newIp;
        }

        writeAuditLog('ha', 'cluster', 'promote', 'Standby promotion started', 'update', $userId);
        $res = PrivHelper::run($args);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        return ['success' => true, 'message' => t('ha.msg_promote_started')];
    }

    /**
     * Demote active node into a fenced standby (requires typed confirmation and password unless SSO-only).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function demote(array $post, int $userId): array
    {
        if ($err = self::verifyAdminConfirmation($post, $userId, 'DEMOTE', 'demote')) {
            return $err;
        }

        writeAuditLog('ha', 'cluster', 'demote', 'Node demotion to standby started', 'update', $userId);
        $res = PrivHelper::run(['ha', 'demote']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        return ['success' => true, 'message' => t('ha.msg_demote_started')];
    }

    /**
     * Disable HA and return node to standalone mode (requires typed confirmation and password unless SSO-only).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function disable(array $post, int $userId): array
    {
        if ($err = self::verifyAdminConfirmation($post, $userId, 'DISABLE', 'disable')) {
            return $err;
        }

        writeAuditLog('ha', 'cluster', 'disable', 'High Availability disabled (standalone mode)', 'delete', $userId);
        $res = PrivHelper::run(['ha', 'disable']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        return ['success' => true, 'message' => t('ha.msg_disabled')];
    }

    /** @return array<string, mixed> */
    public static function configureVip(array $post): array
    {
        try {
            $vip = self::validateVipConfig($post);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $json = json_encode($vip, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return ['success' => false, 'error' => t('ha.err_request')];
        }

        $res = PrivHelper::run(['ha', 'vip-configure'], $json);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }

        writeAuditLog('ha', 'vip', $vip['vip_cidr'], 'Configured Keepalived VRRP VIP ' . $vip['vip_cidr'] . ' on ' . $vip['interface'], 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_vip_saved')];
    }

    /** @return array<string, mixed> */
    public static function disableVip(): array
    {
        $res = PrivHelper::run(['ha', 'vip-disable']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        writeAuditLog('ha', 'vip', '', 'Disabled Keepalived VRRP VIP', 'delete', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_vip_disabled')];
    }

    /** @return array<string, mixed> */
    public static function ensureKey(): array
    {
        $res = PrivHelper::run(['ha', 'ensure-key']);
        $decoded = json_decode($res['output'], true);
        if (!$res['success'] || !is_array($decoded) || empty($decoded['ok']) || empty($decoded['pubkey'])) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        return [
            'success' => true,
            'message' => t('ha.msg_key_generated'),
            'pubkey' => (string) $decoded['pubkey'],
            'pubkey_fingerprint' => (string) ($decoded['pubkey_fingerprint'] ?? ''),
        ];
    }

    /**
     * Fetch and validate peer SSH host key (zero CLI ssh-keyscan).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function scanHost(array $post): array
    {
        try {
            $peerHost = self::validateHost((string) ($post['peer_host'] ?? ''));
            $sshPort = self::validatePort($post['ssh_port'] ?? self::DEFAULT_SSH_PORT);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $json = json_encode(['peer_host' => $peerHost, 'ssh_port' => $sshPort], JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return ['success' => false, 'error' => t('ha.err_request')];
        }

        $res = PrivHelper::run(['ha', 'scan-host'], $json);
        $decoded = json_decode($res['output'], true);
        if (!$res['success'] || !is_array($decoded) || empty($decoded['ok']) || empty($decoded['known_hosts'])) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }

        return [
            'success' => true,
            'message' => t('ha.msg_host_scanned'),
            'known_hosts' => (string) $decoded['known_hosts'],
            'fingerprints' => array_values(array_map('strval', (array) ($decoded['fingerprints'] ?? []))),
        ];
    }

    /** @return array<string, mixed> */
    public static function installKeepalived(): array
    {
        $res = PrivHelper::run(['ha', 'install-keepalived']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        writeAuditLog('ha', 'vip', 'keepalived', 'Started Keepalived installation for HA Floating VIP', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_keepalived_install_started')];
    }

    /**
     * Save automatic failover / failback watchdog policy.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function configureWatchdog(array $post): array
    {
        try {
            $wd = self::validateWatchdogConfig($post);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $json = json_encode($wd, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return ['success' => false, 'error' => t('ha.err_request')];
        }

        $res = PrivHelper::run(['ha', 'watchdog-configure'], $json);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }

        writeAuditLog(
            'ha',
            'watchdog',
            $wd['preferred_role'],
            sprintf(
                'Configured HA watchdog (enabled=%s, failover=%ds, auto_failback=%s, failback=%ds)',
                $wd['enabled'] ? '1' : '0',
                $wd['failover_timeout_sec'],
                $wd['auto_failback'] ? '1' : '0',
                $wd['failback_stable_sec']
            ),
            'update',
            $_SESSION['user_id'] ?? null
        );
        return ['success' => true, 'message' => t('ha.msg_wd_saved')];
    }

    /** @return array<string, mixed> */
    public static function disableWatchdog(): array
    {
        $res = PrivHelper::run(['ha', 'watchdog-disable']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('ha.err_action_failed')];
        }
        writeAuditLog('ha', 'watchdog', '', 'Disabled HA automatic failover watchdog', 'delete', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('ha.msg_wd_disabled')];
    }

    public static function logTail(int $lines = 80): string
    {
        if (!is_readable(self::LOG_FILE)) {
            return '';
        }
        $fh = fopen(self::LOG_FILE, 'rb');
        if (!$fh) {
            return '';
        }
        $size = (int) filesize(self::LOG_FILE);
        fseek($fh, max(0, $size - 64 * 1024));
        $data = (string) stream_get_contents($fh);
        fclose($fh);
        $data = (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $data);
        return implode("\n", array_slice(preg_split('/\r?\n/', rtrim($data)) ?: [], -$lines));
    }

    /** @return list<string> */
    public static function networkInterfaces(): array
    {
        $ifaces = [];
        foreach (glob('/sys/class/net/*') ?: [] as $path) {
            $name = basename($path);
            if ($name !== '' && $name !== 'lo' && preg_match(self::RE_IFACE, $name) === 1) {
                $ifaces[] = $name;
            }
        }
        sort($ifaces);
        return $ifaces;
    }

    /** @return list<string> */
    public static function localIps(): array
    {
        $raw = (string) @shell_exec('hostname -I 2>/dev/null');
        $ips = [];
        foreach (preg_split('/\s+/', trim($raw)) ?: [] as $token) {
            if ($token !== '' && filter_var($token, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $token;
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success:false,error:string,relogin?:bool}|null
     */
    private static function verifyAdminConfirmation(array $post, int $userId, string $expectedPhrase, string $auditAction): ?array
    {
        $typed = trim((string) ($post['confirm_phrase'] ?? ''));
        if (!hash_equals($expectedPhrase, $typed)) {
            return ['success' => false, 'error' => sprintf(t('ha.err_confirm_phrase'), $expectedPhrase)];
        }

        if (!SsoOnlyService::isActive()) {
            $hash = (string) DBHelper::fetchColumn('SELECT password_hash FROM sys_users WHERE id = ?', [$userId]);
            if ($hash === '' || !password_verify((string) ($post['password'] ?? ''), $hash)) {
                $_SESSION['ha_password_failures'] = (int) ($_SESSION['ha_password_failures'] ?? 0) + 1;
                writeAuditLog('ha', 'cluster', $auditAction, "HA {$auditAction} refused: wrong password", 'security', $userId);
                if ($_SESSION['ha_password_failures'] >= 5) {
                    $_SESSION = [];
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_destroy();
                    }
                    return ['success' => false, 'error' => t('ha.err_password'), 'relogin' => true];
                }
                return ['success' => false, 'error' => t('ha.err_password')];
            }
        }
        unset($_SESSION['ha_password_failures']);
        return null;
    }

    private static function validateHost(string $host): string
    {
        $cleaned = trim($host);
        if ($cleaned === '' || strlen($cleaned) > 253 || str_starts_with($cleaned, '-')
            || preg_match('/[\x00-\x1f\s@;"\'\/\\\\]/', $cleaned) === 1) {
            throw new \InvalidArgumentException(t('ha.err_peer_host'));
        }
        $candidate = (str_starts_with($cleaned, '[') && str_ends_with($cleaned, ']'))
            ? substr($cleaned, 1, -1)
            : $cleaned;
        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            $packed = @inet_pton($candidate);
            if ($packed === false) {
                throw new \InvalidArgumentException(t('ha.err_peer_host'));
            }
            if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $packed = substr($packed, 12);
            }
            if (strlen($packed) === 4) {
                $b0 = ord($packed[0]);
                $b1 = ord($packed[1]);
                if ($b0 === 0 || $b0 === 127 || ($b0 === 169 && $b1 === 254) || $b0 >= 224) {
                    throw new \InvalidArgumentException(t('ha.err_peer_host'));
                }
            } else {
                if ($packed === str_repeat("\x00", 16)
                    || $packed === str_repeat("\x00", 15) . "\x01"
                    || (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80)
                    || ord($packed[0]) === 0xFF) {
                    throw new \InvalidArgumentException(t('ha.err_peer_host'));
                }
            }
            return $candidate;
        }
        if (preg_match(self::RE_HOSTNAME, $cleaned) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_peer_host'));
        }
        $lower = strtolower(rtrim($cleaned, '.'));
        if ($lower === 'localhost' || $lower === 'localhost.localdomain' || str_ends_with($lower, '.localhost')) {
            throw new \InvalidArgumentException(t('ha.err_peer_host'));
        }
        return $cleaned;
    }

    private static function validatePort(mixed $value): int
    {
        if (is_bool($value) || preg_match('/^[0-9]{1,5}$/D', trim((string) $value)) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_ssh_port'));
        }
        $port = (int) trim((string) $value);
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException(t('ha.err_ssh_port'));
        }
        return $port;
    }

    private static function validateKnownHosts(string $text): string
    {
        if (str_contains($text, "\x00") || str_contains($text, "\r") || strlen($text) > 16384) {
            throw new \InvalidArgumentException(t('ha.err_known_hosts'));
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn(string $l): bool => $l !== ''));
        if ($lines === []) {
            throw new \InvalidArgumentException(t('ha.err_known_hosts'));
        }
        foreach ($lines as $line) {
            if (str_starts_with($line, '#') || str_starts_with($line, '@') || str_starts_with($line, '-')
                || preg_match(self::RE_KNOWN_HOST, $line, $m) !== 1) {
                throw new \InvalidArgumentException(t('ha.err_known_hosts'));
            }
            $decoded = base64_decode($m[1], true);
            if ($decoded === false || $decoded === '') {
                throw new \InvalidArgumentException(t('ha.err_known_hosts'));
            }
        }
        return implode("\n", $lines) . "\n";
    }

    private static function validateSshPubkey(string $pubkey): string
    {
        if (str_contains($pubkey, "\x00") || str_contains($pubkey, "\r") || str_contains($pubkey, "\n")) {
            throw new \InvalidArgumentException(t('ha.err_peer_pubkey'));
        }
        $cleaned = trim($pubkey);
        if ($cleaned === '' || strlen($cleaned) > 4096 || preg_match(self::RE_SSH_PUBKEY, $cleaned, $m) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_peer_pubkey'));
        }
        $decoded = base64_decode($m[2], true);
        if ($decoded === false || $decoded === '') {
            throw new \InvalidArgumentException(t('ha.err_peer_pubkey'));
        }
        return $m[1] . ' ' . $m[2] . (isset($m[3]) ? ' ' . $m[3] : '');
    }

    private static function validateVipCidr(string $vipCidr): string
    {
        $cleaned = trim($vipCidr);
        if (!str_contains($cleaned, '/')) {
            throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
        }
        [$ip, $prefixRaw] = explode('/', $cleaned, 2);
        if (preg_match('/^[0-9]{1,3}$/D', $prefixRaw) !== 1) {
            throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
        }
        $prefix = (int) $prefixRaw;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if ($prefix < 1 || $prefix > 32 || str_starts_with($ip, '127.') || $ip === '0.0.0.0') {
                throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
            }
            $ipLong = ip2long($ip);
            if ($ipLong === false) {
                throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
            }
            $firstOctet = ($ipLong >> 24) & 0xFF;
            if ($firstOctet >= 224) {
                throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
            }
            if ($prefix <= 30) {
                $mask = (-1 << (32 - $prefix)) & 0xFFFFFFFF;
                $net = $ipLong & $mask;
                $bcast = $net | (~$mask & 0xFFFFFFFF);
                if ($ipLong === $net || $ipLong === $bcast) {
                    throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
                }
            }
            return $ip . '/' . $prefix;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if ($prefix < 1 || $prefix > 128 || $ip === '::' || $ip === '::1') {
                throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
            }
            return $ip . '/' . $prefix;
        }
        throw new \InvalidArgumentException(t('ha.err_vip_cidr'));
    }

    /** @param array<string, mixed> $job */
    private static function isJobAbandoned(array $job, int $now): bool
    {
        if (($job['state'] ?? '') !== 'running') {
            return false;
        }
        $op = (string) ($job['op'] ?? '');
        if (in_array($op, ['sync', 'promote', 'demote', 'install-keepalived'], true)) {
            $unit = 'aipbx-ha-' . $op . '.service';
            exec('systemctl is-active --quiet ' . escapeshellarg($unit) . ' 2>/dev/null', $out, $rc);
            if ($rc === 0) {
                return false;
            }
        }
        $at = strtotime((string) ($job['updated_at'] ?? ''));
        return $at === false || ($now - $at) > 1800;
    }

    private static function parseBool(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            $s = strtolower(trim($value));
            if (in_array($s, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($s, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException(t('ha.err_request'));
    }

    private static function parseBoundedInt(mixed $value, int $min, int $max, int $default, string $errorMsg): int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $default;
        }
        if (is_bool($value) || preg_match('/^[0-9]{1,5}$/D', trim((string) $value)) !== 1) {
            throw new \InvalidArgumentException($errorMsg);
        }
        $num = (int) trim((string) $value);
        if ($num < $min || $num > $max) {
            throw new \InvalidArgumentException($errorMsg);
        }
        return $num;
    }

    /** @return array<string, mixed>|null */
    private static function readJson(string $file): ?array
    {
        if (!is_readable($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }
}
