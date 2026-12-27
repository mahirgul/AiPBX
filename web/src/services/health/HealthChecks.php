<?php
require_once __DIR__ . '/../VpnService.php';
require_once __DIR__ . '/../RegistrationService.php';
/**
 * The checks of Admin → Health checks (docs/health.md). Each one returns
 * [status, message]:
 *   ok    working
 *   warn  needs attention soon (disk 85 %, certificate in 14 days …)
 *   fail  not working (a service is down, a trunk is unreachable …)
 *   info  worth knowing, never an alarm (a newer release)
 *   off   not used on this server (no trunks, FTP switched off …)
 *
 * They run as root from bin/aipbx_health.php (cron, `aipbx-selftest`), so they
 * may read anything; none of them changes anything.
 */
final class HealthChecks
{
    public const STATUSES = ['ok', 'warn', 'fail', 'info', 'off', 'unknown'];

    /** Key => default interval in minutes (0 = off by default). The order is the page's. */
    public const DEFAULTS = [
        'asterisk' => 5,
        'database' => 5,
        'web' => 5,
        'chat' => 5,
        'trunks' => 5,
        'desk_phones' => 5,
        'trunk_limits' => 5,
        'disk' => 60,
        'memory' => 15,
        'mail' => 60,
        'pending_changes' => 60,
        'fax_queue' => 60,
        'call_records' => 15,
        'call_quality' => 5,
        'alerts' => 5,
        'failed_registrations' => 15,
        'network_services' => 15,
        'vpn' => 15,
        'server_address' => 60,
        'local_ai' => 15,
        'certificate' => 1440,
        'tls_pqc' => 1440,
        'backup' => 1440,
        'backup_safety' => 1440,
        'backup_remote' => 1440,
        'backup_snapshot' => 1440,
        'high_availability' => 5,
        'installation' => 1440,
        'update' => 1440,
    ];

    /** Intervals offered on the page (minutes). */
    public const INTERVALS = [0, 5, 15, 60, 360, 1440];

    /** @return array{0: string, 1: string} */
    public static function run(string $key): array
    {
        try {
            return match ($key) {
                'asterisk' => self::asterisk(),
                'database' => self::database(),
                'web' => self::web(),
                'chat' => self::service('aipbx-chat'),
                'trunks' => self::trunks(),
                'desk_phones' => self::deskPhones(),
                'trunk_limits' => self::trunkLimits(),
                'disk' => self::disk(),
                'memory' => self::memory(),
                'mail' => self::mail(),
                'pending_changes' => self::pendingChanges(),
                'fax_queue' => self::faxQueue(),
                'call_records' => self::callRecords(),
                'call_quality' => self::callQuality(),
                'alerts' => self::alerts(),
                'failed_registrations' => self::failedRegistrations(),
                'network_services' => self::networkServices(),
                'vpn' => self::vpn(),
                'server_address' => self::serverAddress(),
                'local_ai' => self::localAi(),
                'certificate' => self::certificate(),
                'tls_pqc' => self::tlsPqc(),
                'backup' => self::backup(),
                'backup_safety' => self::backupSafety(),
                'backup_remote' => self::backupRemote(),
                'backup_snapshot' => self::backupSnapshot(),
                'high_availability' => self::highAvailability(),
                'installation' => self::installation(),
                'update' => self::update(),
                default => ['fail', 'unknown check'],
            };
        } catch (\Throwable $e) {
            return ['fail', mb_substr($e->getMessage(), 0, 300)];
        }
    }

    // ------------------------------------------------------------------ checks

    /**
     * Ubuntu 26.04 stock Asterisk 1:22.5.2~dfsg+~cs6.15.60671435-1 ships an older
     * Debian 2016_opus_plc.patch (Debian #1151451 / Ubuntu LP#2193661) that drops
     * translated frames after an SSRC/seqno reset (one-way audio on transcoded calls
     * and intermittent one-sided MixMonitor recordings when adaptive JITTERBUFFER
     * emits synthetic seqno=0 frames). Any Ubuntu SRU (e.g. -1ubuntu0.1) clears it.
     */
    public static function isAffectedUbuntuPlcPackage(string $dpkgVersion): bool
    {
        return trim($dpkgVersion) === '1:22.5.2~dfsg+~cs6.15.60671435-1';
    }

    /**
     * Evaluates the Asterisk health check result from parsed runtime metrics.
     *
     * @param list<string> $replacedLibs
     * @return array{0: string, 1: string}
     */
    public static function asteriskStatus(int $uptimeSec, int $activeCalls, array $replacedLibs, bool $nightRestart, string $dpkgVersion = ''): array
    {
        $msg = sprintf(t('health.msg_asterisk_ok'), self::duration($uptimeSec), $activeCalls);
        $status = 'ok';
        // needrestart leaves Asterisk alone (it dropped calls): after a library
        // update it keeps running on the replaced files until restarted. Only a
        // security fix is worth a note, and no alarm when the night restart
        // window will load it anyway: a quiet weekend is not a problem.
        if ($replacedLibs !== []) {
            $list = implode(', ', array_slice($replacedLibs, 0, 5));
            if ($nightRestart) {
                $msg .= ' ' . sprintf(t('health.msg_asterisk_libs_night'), $list);
            } else {
                $status = 'warn';
                $msg .= ' ' . sprintf(t('health.msg_asterisk_old_libs'), $list);
            }
        }
        if (self::isAffectedUbuntuPlcPackage($dpkgVersion)) {
            if ($status === 'ok') {
                $status = 'info';
            }
            $msg .= ' ' . t('health.msg_asterisk_plc_bug');
        }
        return [$status, $msg];
    }

    private static function asterisk(): array
    {
        $out = self::sh('asterisk -rx "core show uptime seconds"');
        if (!preg_match('/System uptime:\s*(\d+)/', $out, $m)) {
            return ['fail', t('health.msg_asterisk_down')];
        }
        $calls = self::sh('asterisk -rx "core show channels count"');
        $n = preg_match('/(\d+) active call/', $calls, $c) ? (int) $c[1] : 0;
        $pkgVer = trim(self::sh("dpkg-query -W -f='\${Version}' asterisk"));
        return self::asteriskStatus(
            (int) $m[1],
            $n,
            AsteriskHelper::replacedSecurityLibraries(),
            getSystemSetting('night_restart_enabled', '0') === '1',
            $pkgVer
        );
    }

    private static function database(): array
    {
        $db = getDB();
        $db->query('SELECT 1')->fetchColumn();
        $tables = (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
        return ['ok', sprintf(t('health.msg_database_ok'), $tables)];
    }

    private static function web(): array
    {
        $code = trim(self::sh('curl -sk -o /dev/null -w "%{http_code}" --max-time 10 https://127.0.0.1/login'));
        if ($code === '200') {
            return ['ok', t('health.msg_web_ok')];
        }
        return ['fail', sprintf(t('health.msg_web_fail'), $code !== '' ? $code : '—')];
    }

    private static function service(string $unit): array
    {
        $state = trim(self::sh('systemctl is-active ' . escapeshellarg($unit)));
        return $state === 'active'
            ? ['ok', sprintf(t('health.msg_service_ok'), $unit)]
            : ['fail', sprintf(t('health.msg_service_down'), $unit, $state ?: 'unknown')];
    }

    private static function trunks(): array
    {
        $trunks = getDB()->query('SELECT trunk_name FROM pbx_trunks WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN);
        if (!$trunks) {
            return ['off', t('health.msg_trunks_none')];
        }
        // Endpoints with qualify: "Unavailable" means the provider does not answer.
        $contacts = self::sh('asterisk -rx "pjsip show contacts"');
        $regs = self::sh('asterisk -rx "pjsip show registrations"');
        $answered = static fn(string $out): bool => (bool) preg_match('/^\s*(?:Objects found:\s*\d+|No objects found\.)\s*$/mi', $out);
        if (!$answered($contacts) || !$answered($regs)) {
            return ['fail', t('health.msg_asterisk_down')];
        }
        $bad = [];
        $unchecked = 0;
        foreach ($trunks as $t) {
            $q = preg_quote($t, '/');
            if (preg_match('/Contact:\s+' . $q . '\/\S+\s+\S+\s+(\S+)/', $contacts, $m)) {
                if ($m[1] === 'Unavail') {
                    $bad[] = $t . ' (' . t('health.trunk_unreachable') . ')';
                    continue;
                }
                // NonQual / Unknown: qualify off, or Asterisk has just started.
                $unchecked += $m[1] === 'Avail' ? 0 : 1;
            }
            if (preg_match('/^\s*' . $q . '(?:-reg)?\/\S+\s+\S+\s+(Rejected|Unregistered|Stopped)/mi', $regs, $m)) {
                $bad[] = $t . ' (' . strtolower($m[1]) . ')';
            }
        }
        if ($bad) {
            return ['fail', sprintf(t('health.msg_trunks_bad'), implode(', ', $bad))];
        }
        $msg = sprintf(t('health.msg_trunks_ok'), count($trunks) - $unchecked);
        return ['ok', $unchecked ? $msg . ' ' . sprintf(t('health.msg_trunks_unchecked'), $unchecked) : $msg];
    }

    /** @return list<string> Active SIP extensions selected for desk phone monitoring. */
    public static function monitoredDeskPhones(): array
    {
        $ids = json_decode((string) getSystemSetting('health_desk_phone_ids', '[]'), true);
        $ids = array_values(array_filter(is_array($ids) ? $ids : [], fn($id) => is_int($id) && $id > 0));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = getDB()->prepare("SELECT DISTINCT extension FROM sys_users WHERE id IN ($placeholders)
            AND is_active = 1 AND extension_type = 'sip' AND extension IS NOT NULL AND extension <> ''
            ORDER BY extension + 0, extension");
        $stmt->execute($ids);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function deskPhones(): array
    {
        $extensions = self::monitoredDeskPhones();
        if ($extensions === []) {
            return ['off', t('health.msg_desk_phones_none')];
        }
        if (getenv('AIPBX_NO_ASTERISK') === '1') {
            return ['info', t('health.msg_desk_phones_unread')];
        }
        return self::deskPhoneStatus($extensions, self::sh('asterisk -rx "pjsip show contacts"'));
    }

    /** @param list<string> $extensions */
    public static function deskPhoneStatus(array $extensions, string $contacts): array
    {
        if (!preg_match('/^\s*(?:Objects found:\s*\d+|No objects found\.)\s*$/mi', $contacts)) {
            return ['info', t('health.msg_desk_phones_unread')];
        }

        $states = [];
        foreach (RegistrationService::parseContactStates($contacts) as $key => $contact) {
            $states[explode('/', $key, 2)[0]][] = $contact['status'];
        }
        $offline = [];
        $pending = 0;
        foreach ($extensions as $extension) {
            $phoneStates = $states[$extension . '-sip'] ?? [];
            if (in_array('Avail', $phoneStates, true) || in_array('NonQual', $phoneStates, true)) {
                continue;
            }
            if ($phoneStates === [] || array_diff($phoneStates, ['Unavail']) === []) {
                $offline[] = $extension;
            } else {
                ++$pending;
            }
        }

        if ($offline !== []) {
            return ['fail', sprintf(t('health.msg_desk_phones_down'), count($offline), implode(', ', array_slice($offline, 0, 15)))];
        }
        if ($pending > 0) {
            return ['info', sprintf(t('health.msg_desk_phones_pending'), $pending)];
        }
        return ['ok', sprintf(t('health.msg_desk_phones_ok'), count($extensions))];
    }

    private static function disk(): array
    {
        $worst = 0;
        $parts = [];
        foreach (array_unique(['/', '/var', '/var/spool/asterisk']) as $path) {
            if (!is_dir($path)) {
                continue;
            }
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
            if (!$total) {
                continue;
            }
            $pct = (int) round(100 * ($total - $free) / $total);
            // One line per file system: /var on the root file system is not listed twice.
            $st = @stat($path);
            $dev = $st ? (string) $st['dev'] : $path;
            if (isset($parts[$dev])) {
                continue;
            }
            $parts[$dev] = sprintf('%s %d %% (%s free)', $path, $pct, self::bytes((float) $free));
            $worst = max($worst, $pct);
        }
        $msg = implode(', ', array_values($parts));
        return [$worst >= 95 ? 'fail' : ($worst >= 85 ? 'warn' : 'ok'), $msg];
    }

    private static function memory(): array
    {
        $info = @file_get_contents('/proc/meminfo') ?: '';
        if (!preg_match('/MemTotal:\s+(\d+)/', $info, $t) || !preg_match('/MemAvailable:\s+(\d+)/', $info, $a)) {
            return ['info', 'n/a'];
        }
        $pct = (int) round(100 * $a[1] / $t[1]);
        $msg = sprintf(t('health.msg_memory'), self::bytes($a[1] * 1024.0), $pct);
        return [$pct < 5 ? 'fail' : ($pct < 10 ? 'warn' : 'ok'), $msg];
    }

    private static function mail(): array
    {
        $state = trim(self::sh('systemctl is-active postfix'));
        if ($state !== 'active') {
            return ['fail', sprintf(t('health.msg_service_down'), 'postfix', $state ?: 'unknown')];
        }
        // postqueue -j: one JSON object per queued message.
        $old = 0;
        $total = 0;
        foreach (preg_split('/\R/', self::sh('postqueue -j')) ?: [] as $line) {
            $m = json_decode($line, true);
            if (!is_array($m)) {
                continue;
            }
            $total++;
            if (time() - (int) ($m['arrival_time'] ?? time()) > 3600) {
                $old++;
            }
        }
        if ($old > 0) {
            return ['warn', sprintf(t('health.msg_mail_stuck'), $old, $total)];
        }
        return ['ok', $total ? sprintf(t('health.msg_mail_queue'), $total) : t('health.msg_mail_ok')];
    }

    private static function pendingChanges(): array
    {
        $n = (int) getDB()->query('SELECT COUNT(*) FROM sys_pending_sync WHERE changed_at < NOW() - INTERVAL 1 HOUR')->fetchColumn();
        return $n > 0 ? ['warn', sprintf(t('health.msg_pending'), $n)] : ['ok', t('health.msg_pending_ok')];
    }

    /**
     * Calls Asterisk handled since it started must be in the call history. On
     * 2026-10-21 Asterisk started before MariaDB, the CDR backend found no
     * connection and wrote nothing for 11 hours.
     */
    private static function callRecords(): array
    {
        $up = self::sh('asterisk -rx "core show uptime seconds"');
        if (!preg_match('/System uptime:\s*(\d+)/', $up, $u)) {
            return ['off', t('health.msg_asterisk_down')];
        }
        $calls = self::sh('asterisk -rx "core show channels count"');
        $processed = preg_match('/(\d+) calls? processed/', $calls, $c) ? (int) $c[1] : 0;
        $st = getDB()->prepare('SELECT COUNT(*) FROM asteriskcdr WHERE calldate >= NOW() - INTERVAL ? SECOND');
        $st->execute([(int) $u[1]]);
        return self::callRecordsStatus((int) $u[1], $processed, (int) $st->fetchColumn());
    }

    /** @return array{0: string, 1: string} Pure, so the rule is tested on its own. */
    public static function callRecordsStatus(int $uptime, int $processed, int $records): array
    {
        // A few calls and 15 minutes first: a call in progress has no record yet.
        if ($uptime >= 900 && $processed >= 3 && $records === 0) {
            return ['fail', sprintf(t('health.msg_cdr_missing'), $processed, self::duration($uptime))];
        }
        return ['ok', sprintf(t('health.msg_cdr_ok'), $records, self::duration($uptime))];
    }

    /**
     * Calls a trunk refused over its channel or calls-per-minute limit in the
     * last 15 minutes (sub-trunk-limit counts them in astdb trunkblock/<trunk>).
     */
    private static function trunkLimits(): array
    {
        $limited = (int) getDB()->query('SELECT COUNT(*) FROM pbx_trunks WHERE is_active = 1 AND (max_channels > 0 OR max_calls_per_minute > 0 OR monthly_minutes_limit > 0 OR monthly_cost_limit > 0)')->fetchColumn();
        if ($limited === 0) {
            return ['off', t('health.msg_trunk_limits_none')];
        }
        return self::trunkLimitsStatus(self::sh('asterisk -rx "database show trunkblock"'), time());
    }

    /** @return array{0: string, 1: string} Pure: `database show trunkblock` output → result. */
    public static function trunkLimitsStatus(string $astdb, int $now): array
    {
        // Asterisk always answers "N results found."; nothing at all means it
        // could not be asked (the Asterisk check reports that one).
        if (!str_contains($astdb, 'results found')) {
            return ['info', t('health.msg_trunk_limits_unread')];
        }
        $refused = [];
        if (preg_match_all('#^/trunkblock/(\S+)\s*:\s*(\d+):(\d+):(channels|rate|monthly):(\d+)\s*$#m', $astdb, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $trunk, $first, $count, $reason, $last]) {
                if ($now - (int) $last < 900) {
                    $refused[] = sprintf(t('health.msg_trunk_limits_refused'), $trunk, (int) $count,
                        t('health.limit_' . $reason), formatTime((int) $first));
                }
            }
        }
        return $refused ? ['warn', implode(' ', $refused)] : ['ok', t('health.msg_trunk_limits_ok')];
    }

    /** Trunks/extensions losing audio now (CallQualityService, from RTCP). */
    private static function callQuality(): array
    {
        if (getSystemSetting('signaling_capture', '0') !== '1') {
            return ['off', t('health.msg_cq_off')];
        }
        require_once dirname(__DIR__) . '/CallQualityService.php';
        $problems = CallQualityService::problems();
        if (!$problems) {
            return ['ok', t('health.msg_cq_ok')];
        }
        $lines = array_map(fn($g) => CallQualityService::alertTitle($g) . ': ' . CallQualityService::alertMessage($g), $problems);
        return ['warn', implode(' ', $lines)];
    }

    /** Problems other parts raised in the alert bell (plugins), so they are e-mailed too. */
    private static function alerts(): array
    {
        require_once dirname(__DIR__) . '/NoticeService.php';
        $open = NoticeService::openNotices();
        if (!$open) {
            return ['ok', t('health.msg_alerts_ok')];
        }
        $fail = in_array('fail', array_column($open, 'severity'), true);
        return [$fail ? 'fail' : 'warn', implode('; ', array_map(fn($n) => $n['title'] . ($n['message'] !== '' ? ': ' . $n['message'] : ''), $open))];
    }

    /** Failure lines with an EventTV time stamp at or after $since. */
    public static function countRecentFailures(string $lines, int $since): int
    {
        $n = 0;
        foreach (explode("\n", $lines) as $line) {
            if (preg_match('/EventTV="([^"]+)"/', $line, $tv) && ($ts = strtotime($tv[1])) && $ts >= $since) {
                $n++;
            }
        }
        return $n;
    }

    public static function failedRegistrations(): array
    {
        $threshold = max(1, (int)getSystemSetting('failed_reg_threshold', '10'));
        $logFile = '/var/log/asterisk/security.log';
        if (!is_readable($logFile)) {
            return ['off', t('health.msg_failed_reg_nolog')];
        }
        // The log also holds every successful registration (hundreds a
        // minute on a busy PBX): the failures are filtered first, then the
        // last 15 minutes are counted by their own time stamp.
        $out = self::sh('tail -n 200000 ' . escapeshellarg($logFile)
            . ' | grep -E \'SecurityEvent="(InvalidAccountID|ChallengeResponseFailed|InvalidPassword|FailedACL)"\' | tail -n 5000');
        $failedCount = self::countRecentFailures((string) $out, time() - 900);
        $aclNote = '';
        if (getSystemSetting('failed_reg_acl_enabled', '0') === '1') {
            try {
                $aclCount = (int) getDB()->query(
                    "SELECT COUNT(*) FROM sys_asterisk_acl_blocks WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())"
                )->fetchColumn();
                if ($aclCount > 0) {
                    $aclNote = ' ' . sprintf(t('health.msg_failed_reg_acl_active'), $aclCount);
                }
            } catch (\Throwable $e) {
                // Pre-migration safety: ignore missing ACL table.
            }
        }
        if ($failedCount >= $threshold) {
            return ['warn', sprintf(t('health.msg_failed_reg_warn'), $failedCount, $threshold) . $aclNote];
        }

        return ['ok', sprintf(t('health.msg_failed_reg_ok'), $failedCount) . $aclNote];
    }

    /** @return array{0: string, 1: string} */
    private static function highAvailability(): array
    {
        require_once dirname(__DIR__) . '/HighAvailabilityService.php';
        return HighAvailabilityService::healthEvaluation(HighAvailabilityService::status(), time());
    }

    private static function faxQueue(): array
    {
        $db = getDB();
        $stuckOut = (int) $db->query("SELECT COUNT(*) FROM fax_sent WHERE status = 'PENDING' AND created_at < NOW() - INTERVAL 1 HOUR")->fetchColumn();
        $failedOut = (int) $db->query("SELECT COUNT(*) FROM fax_sent WHERE status = 'FAILED' AND created_at > NOW() - INTERVAL 1 DAY")->fetchColumn();
        $okIn = (int) $db->query("SELECT COUNT(*) FROM fax_received WHERE status = 'SUCCESS' AND received_at > NOW() - INTERVAL 1 DAY")->fetchColumn();
        $failedIn = (int) $db->query("SELECT COUNT(*) FROM fax_received WHERE status <> 'SUCCESS' AND received_at > NOW() - INTERVAL 1 DAY")->fetchColumn();
        return self::faxQueueStatus($stuckOut, $failedOut, $okIn, $failedIn);
    }

    /** @return array{0: string, 1: string} Pure: fax queue and 24h inbound counts -> status. */
    public static function faxQueueStatus(int $stuckOut, int $failedOut24h, int $okIn24h = 0, int $failedIn24h = 0): array
    {
        if ($stuckOut > 0) {
            return ['warn', sprintf(t('health.msg_fax_stuck'), $stuckOut)];
        }
        if ($failedIn24h >= 5 && $okIn24h === 0) {
            return ['warn', sprintf(t('health.msg_fax_rx_failing'), $failedIn24h)];
        }
        return ['ok', sprintf(t('health.msg_fax_ok'), $failedOut24h)];
    }

    private static function vpn(): array
    {
        return self::vpnStatus(VpnService::status());
    }

    /**
     * Pure evaluator for VPN server, client tunnels, and Tailscale status.
     *
     * @param array<string, mixed> $status
     * @return array{0: string, 1: string}
     */
    public static function vpnStatus(array $status, ?int $now = null): array
    {
        if (!empty($status['unavailable'])) {
            return ['fail', t('health.msg_vpn_unavailable')];
        }
        $now ??= time();
        $server = is_array($status['server'] ?? null) ? $status['server'] : [];
        $wanted = ($server['type'] ?? 'off') !== 'off';
        $down = $wanted && empty($server['active']) ? ['VPN server'] : [];
        foreach ((array) ($status['tunnels'] ?? []) as $tunnel) {
            if (!is_array($tunnel)) {
                continue;
            }
            $wanted = $wanted || !empty($tunnel['enabled']);
            if (!empty($tunnel['enabled']) && empty($tunnel['online'])) {
                $down[] = (string) ($tunnel['name'] ?? 'VPN tunnel');
            }
        }
        $ts = is_array($status['tailscale'] ?? null) ? $status['tailscale'] : [];
        if (!empty($ts['enabled'])) {
            $wanted = true;
            $keyExpiry = (int) ($ts['key_expiry'] ?? 0);
            $expired = $keyExpiry > 0 && $keyExpiry <= $now;
            if (empty($ts['active']) || empty($ts['online']) || $expired) {
                $down[] = 'Tailscale';
            }
        }
        if (!$wanted) {
            return ['off', t('health.msg_netsvc_off')];
        }
        return $down ? ['fail', sprintf(t('health.msg_netsvc_down'), implode(', ', $down))] : ['ok', t('health.msg_netsvc_ok')];
    }

    private static function networkServices(): array
    {
        $mode = (string) getSystemSetting('netsvc_mode', 'off');
        $ftp = getSystemSetting('netsvc_ftp', '0') === '1';
        $syslog = getSystemSetting('netsvc_syslog', '0') === '1';
        $ntp = getSystemSetting('netsvc_ntp_server', '0') === '1';
        if ($mode === 'off' && !$ftp && !$syslog && !$ntp) {
            return ['off', t('health.msg_netsvc_off')];
        }
        $down = [];
        if ($mode !== 'off' && trim(self::sh('systemctl is-active aipbx-dnsmasq')) !== 'active') {
            if (getSystemSetting('netsvc_tftp', '1') === '1' && trim(self::sh("ss -Hlun 'sport = :69'")) !== '') {
                return ['fail', t('health.msg_netsvc_port_busy')];
            }
            $down[] = $mode === 'dhcp' ? 'DHCP/TFTP' : 'TFTP';
        }
        if ($ftp && trim(self::sh('systemctl is-active aipbx-vsftpd')) !== 'active') {
            $down[] = 'FTP';
        }
        if ($syslog && trim(self::sh('systemctl is-active aipbx-syslog')) !== 'active') {
            $down[] = 'Syslog';
        }
        if ($ntp && trim(self::sh('systemctl is-active chrony')) !== 'active') {
            $down[] = 'NTP';
        }
        return $down ? ['fail', sprintf(t('health.msg_netsvc_down'), implode(', ', $down))] : ['ok', t('health.msg_netsvc_ok')];
    }

    /**
     * The server's address still matches the stored ones (roadmap 12). A new
     * DHCP lease, a cloned VM or a move to another network otherwise goes
     * unnoticed until TURN has no audio and phones register to the old IP.
     */
    private static function serverAddress(): array
    {
        require_once dirname(__DIR__) . '/NetworkSettingsService.php';
        $stale = NetworkSettingsService::staleAddresses();
        if ($stale === []) {
            return ['ok', t('health.msg_address_ok')];
        }
        $list = implode(', ', array_unique(array_map(fn($s) => $s['value'], $stale)));
        // The move waits on Apply, so the admin sees what it changes before it happens.
        NetworkSettingsService::queueReaddress($stale);
        return ['warn', sprintf(t('health.msg_address_stale_pending'), $list, implode(', ', NetworkSettingsService::localIps()))];
    }

    private static function localAi(): array
    {
        if (trim(self::sh('systemctl is-enabled aipbx-ai')) !== 'enabled') {
            return ['off', t('health.msg_ai_off')];
        }
        return self::service('aipbx-ai');
    }

    private static function certificate(): array
    {
        $pem = @file_get_contents('/etc/ssl/aipbx/active.crt');
        $cert = $pem ? @openssl_x509_parse($pem) : false;
        if (!$cert) {
            return ['warn', t('health.msg_cert_unreadable')];
        }
        $days = (int) floor(($cert['validTo_time_t'] - time()) / 86400);
        $msg = sprintf(t('health.msg_cert_days'), $days, date('Y-m-d', $cert['validTo_time_t']));
        return [$days < 3 ? 'fail' : ($days < 14 ? 'warn' : 'ok'), $msg];
    }

    private static function tlsPqc(): array
    {
        require_once dirname(__DIR__) . '/PqcService.php';
        return self::tlsPqcStatus(PqcService::status());
    }

    /**
     * Pure status evaluation for Post-Quantum TLS policy health.
     *
     * @param array<string, mixed> $st PqcService::status() payload
     * @return array{0: string, 1: string}
     */
    public static function tlsPqcStatus(array $st): array
    {
        if (!empty($st['turns_has_ec_curve_name'])) {
            return ['fail', t('health.msg_tls_pqc_turn_ec_curve')];
        }
        $mode = (string) ($st['web_mode'] ?? 'hybrid');
        if ($mode === 'classical') {
            return ['info', t('health.msg_tls_pqc_classical')];
        }
        if (empty($st['status_available'])) {
            return ['info', t('health.msg_tls_pqc_status_unavailable')];
        }
        if (empty($st['pq_kem_supported'])) {
            return ['warn', sprintf(t('health.msg_tls_pqc_no_kem'), (string) (($st['openssl_version'] ?? '') ?: 'unknown'))];
        }
        if (empty($st['web_policy_file_present'])) {
            return ['warn', t('health.msg_tls_pqc_missing_dropin')];
        }
        if (strpos((string) ($st['web_groups'] ?? ''), 'MLKEM') === false) {
            return ['warn', t('health.msg_tls_pqc_no_pq_group')];
        }
        $groups = implode(', ', (array) ($st['supported_pq_groups'] ?? ['X25519MLKEM768']));
        return ['ok', sprintf(t('health.msg_tls_pqc_ok'), $mode, $groups)];
    }

    private static function backup(): array
    {
        require_once dirname(__DIR__) . '/BackupService.php';
        $run = BackupService::backupRun();
        $frequency = BackupService::policy()['frequency'];
        if ($frequency === 'disabled') {
            return ['off', t('backup.frequency_disabled')];
        }
        if ($run['scheduled_state'] === 'failed') {
            return ['fail', t('health.msg_backup_scheduled_failed')];
        }
        if ($run['last_scheduled_at'] === 0) {
            return ['warn', t('health.msg_backup_scheduled_none')];
        }
        return self::backupAge($run['last_scheduled_at'], $frequency);
    }

    private static function backupSafety(): array
    {
        require_once dirname(__DIR__) . '/BackupService.php';
        $run = BackupService::backupRun();
        $newest = max($run['last_safety_at'], $run['last_manual_at']);
        $dir = portalEnv('AIPBX_BACKUP_DIR', '/var/backups/aipbx-daily');
        foreach (glob($dir . '/aipbx-*', GLOB_ONLYDIR) ?: [] as $folder) {
            if (preg_match('/-before-(?:restore|update)$/', $folder)
                && is_file($folder . '/db.sql.gz') && is_file($folder . '/config.tgz')) {
                $newest = max($newest, (int) filemtime($folder));
            }
        }
        return ['info', $newest > 0 ? formatDateTime($newest) : t('health.msg_backup_safety_none')];
    }

    private static function backupRemote(): array
    {
        require_once dirname(__DIR__) . '/BackupService.php';
        $storage = BackupService::storage();
        $target = (string) ($storage['type'] ?? '');
        if ($target === '') return ['unknown', t('health.msg_backup_target_unknown')];
        $ssh = (string) portalEnv('AIPBX_BACKUP_COPY_TO', '') !== '';
        if ($target === 'none' && !$ssh) return ['off', t('health.msg_backup_remote_off')];
        $run = BackupService::backupRun();
        $targets = $ssh ? [$target, 'ssh'] : [$target];
        if ($run['remote_outcome'] === 'failed' && in_array($run['remote_outcome_target'], $targets, true)) {
            return ['fail', t('health.msg_backup_remote_failed')];
        }
        if ($run['last_remote_at'] === 0 || $run['last_remote_target'] !== ($ssh ? 'ssh' : $target)) {
            return ['warn', t('health.msg_backup_remote_none')];
        }
        $frequency = BackupService::policy()['frequency'];
        if ($frequency === 'disabled') return ['info', formatDateTime($run['last_remote_at'])];
        return self::backupAge($run['last_remote_at'], $frequency);
    }

    private static function backupSnapshot(): array
    {
        require_once dirname(__DIR__) . '/BackupService.php';
        $storage = BackupService::storage();
        if ($storage === []) {
            return ['warn', t('health.msg_backup_target_unknown')];
        }
        // Restic is the only mode that produces a snapshot; the archive mode
        // writes local folders and an off-server copy, checked separately.
        if (($storage['mode'] ?? '') !== 'restic') {
            return ['off', t('health.msg_backup_snapshot_off')];
        }
        $run = BackupService::backupRun();
        if ($run['snapshot_status'] === 'failed') {
            return ['fail', t('health.msg_backup_snapshot_failed')];
        }
        if ($run['last_snapshot_ok'] === 0) {
            return ['warn', t('health.msg_backup_snapshot_none')];
        }
        $frequency = BackupService::policy()['frequency'];
        if ($frequency === 'disabled') return ['info', formatDateTime($run['last_snapshot_ok'])];
        return self::backupAge($run['last_snapshot_ok'], $frequency);
    }

    private static function backupAge(int $timestamp, string $frequency): array
    {
        $hours = (int) floor((time() - $timestamp) / 3600);
        $limit = match ($frequency) { 'weekly' => 170, 'monthly' => 746, default => 26 };
        $msg = sprintf(t('health.msg_backup_age'), formatDateTime($timestamp), $hours);
        return [$hours > $limit ? 'warn' : 'ok', $msg];
    }

    /** What install.sh sets up: helper, sudo rule, cron, folders and their owners, masked units. */
    private static function installation(): array
    {
        $problems = [];
        $want = [
            '/usr/local/sbin/aipbx-priv' => 'x',
            '/etc/sudoers.d/aipbx' => 'f',
            '/etc/cron.d/aipbx' => 'f',
            '/etc/systemd/system/asterisk.service.d/aipbx.conf' => 'f',
        ];
        foreach ($want as $path => $kind) {
            if ($kind === 'x' ? !is_executable($path) : !is_file($path)) {
                $problems[] = $path . ' ' . t('health.inst_missing');
            }
        }
        $tftp = '/var/lib/aipbx/tftp';
        if (is_dir($tftp) && (posix_getpwuid((int) fileowner($tftp))['name'] ?? '') !== 'www-data') {
            $problems[] = $tftp . ' ' . t('health.inst_owner_www');
        }
        if (is_file('/usr/sbin/vsftpd') && trim(self::sh('systemctl is-enabled vsftpd')) !== 'masked') {
            $problems[] = 'vsftpd.service ' . t('health.inst_not_masked');
        }
        // Voicemail folders must stay writable for the asterisk group (portal and app move/delete messages).
        foreach (glob('/var/spool/asterisk/voicemail/default/*/{INBOX,Old}', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $d) {
            $group = posix_getgrgid((int) filegroup($d))['name'] ?? '';
            if ($group !== 'asterisk' || !((int) fileperms($d) & 0020)) {
                $problems[] = $d . ' ' . t('health.inst_vm_group');
            }
        }
        return $problems
            ? ['fail', implode('; ', array_slice($problems, 0, 5)) . (count($problems) > 5 ? ' …' : '')]
            : ['ok', t('health.msg_install_ok')];
    }

    private static function update(): array
    {
        $j = json_decode((string) @file_get_contents('/var/lib/aipbx-system/update-check.json'), true);
        if (!is_array($j) || empty($j['ok'])) {
            return ['info', t('health.msg_update_unknown')];
        }
        $current = (string) ($j['current'] ?? '?');
        if (($j['channel'] ?? 'stable') === 'next' && !empty($j['current_commit'])) {
            $current .= ' (next@' . $j['current_commit'] . ')';
        }
        return !empty($j['available'])
            ? ['info', sprintf(t('health.msg_update_available'), $current, $j['latest'] ?? '?')]
            : ['ok', sprintf(t('health.msg_update_current'), $current)];
    }

    // ------------------------------------------------------------------ helpers

    private static function sh(string $cmd): string
    {
        return (string) shell_exec('timeout 15 ' . $cmd . ' 2>/dev/null');
    }

    public static function bytes(float $b): string
    {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
            if ($b < 1024 || $u === 'TB') {
                return ($u === 'B' ? (string) (int) $b : number_format($b, 1)) . ' ' . $u;
            }
            $b /= 1024;
        }
        return '';
    }

    public static function duration(int $s): string
    {
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        $m = intdiv($s % 3600, 60);
        $du = t('common.day_short', 'd');
        $hu = t('common.hour_short', 'h');
        $mu = t('common.min_short', 'min');
        return $d > 0 ? "{$d}{$du} {$h}{$hu}" : ($h > 0 ? "{$h}{$hu} {$m}{$mu}" : "{$m}{$mu}");
    }
}
