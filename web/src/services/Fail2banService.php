<?php
require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/../priv_helper.php';

/**
 * fail2ban management service
 * Runs `fail2ban-client` as root through PrivHelper (the aipbx-priv `f2b`
 * subcommands) — no direct sudo call. jail.local is NOT touched for
 * persistence — a separate override file (OVERRIDE_FILE) is used, which is
 * installed from a validated stdin snapshot by aipbx-priv.
 */
class Fail2banService {

    /**
     * These IPs can never be removed from the ignoreip list — localhost must
     * always stay safe. "127.0.0.0/8", NOT "127.0.0.1/8" — fail2ban-client
     * normalizes the value to the network address and returns it that way
     * (verified live); that is the value shown/removable in the UI, so the
     * protection has to match it.
     */
    const PROTECTED_IGNOREIPS = ['127.0.0.0/8', '::1'];

    const OVERRIDE_FILE = '/etc/fail2ban/jail.d/zz-ai-pbx.local';

    /**
     * jail.d belongs to root (a jail file can define a command to run, so the
     * web user cannot write there). The panel sends the content on stdin and
     * `aipbx-priv f2b install-override` validates it line by line and installs it.
     */

    private static function run(string ...$args): array {
        return PrivHelper::run(array_merge(['f2b'], $args));
    }

    private static function get(string $jail, string $key): string {
        return self::run('get', $jail, $key)['output'];
    }

    public static function listJails(): array {
        return self::parseJailList(self::run('status')['output']);
    }

    /**
     * Live state of a jail (banned IPs, counters) + its settings (bantime/
     * findtime/maxretry) — all read live from fail2ban-client (instead of
     * parsing files); the running service is the single source of truth.
     */
    public static function jailDetail(string $jail): ?array {
        $jails = self::listJails();
        if (!in_array($jail, $jails, true)) return null;

        return self::buildJailDetail(
            $jail,
            self::run('status', $jail)['output'],
            self::get($jail, 'bantime'),
            self::get($jail, 'findtime'),
            self::get($jail, 'maxretry')
        );
    }

    public static function getIgnoreIps(): array {
        $jails = self::listJails();
        if (empty($jails)) return [];
        return self::parseIgnoreIps(self::get($jails[0], 'ignoreip'));
    }

    /**
     * Everything the Fail2ban page shows: every jail's detail and the ignoreip list.
     *
     * `aipbx-priv f2b overview` answers it with two fail2ban-client processes. Read
     * one value at a time, the page needed five per jail plus three more (23 with four
     * jails), and each one costs about 0.13 s. When the helper cannot answer, the
     * values are read one by one as before.
     *
     * @return array{jails: list<array<string, mixed>>, ignoreips: list<string>}
     */
    public static function overview(): array {
        $res = self::run('overview');
        $sections = $res['success'] ? self::splitOverview($res['output']) : [];
        if (!isset($sections['status'])) {
            $jails = [];
            foreach (self::listJails() as $name) {
                $detail = self::jailDetail($name);
                if ($detail) $jails[] = $detail;
            }
            return ['jails' => $jails, 'ignoreips' => self::getIgnoreIps()];
        }

        $names = self::parseJailList($sections['status']);
        $jails = [];
        foreach ($names as $name) {
            if (!isset($sections["status $name"])) continue;
            $jails[] = self::buildJailDetail(
                $name,
                $sections["status $name"],
                $sections["get $name bantime"] ?? '',
                $sections["get $name findtime"] ?? '',
                $sections["get $name maxretry"] ?? ''
            );
        }
        $ignoreips = $names ? self::parseIgnoreIps($sections["get {$names[0]} ignoreip"] ?? '') : [];
        return ['jails' => $jails, 'ignoreips' => $ignoreips];
    }

    /**
     * Splits the output of `aipbx-priv f2b overview` into command => reply.
     *
     * @return array<string, string>
     */
    public static function splitOverview(string $out): array {
        $sections = [];
        $current = null;
        foreach (explode("\n", $out) as $line) {
            if (str_starts_with($line, '### ')) {
                $current = substr($line, 4);
                $sections[$current] = [];
            } elseif ($current !== null) {
                $sections[$current][] = $line;
            }
        }
        return array_map(static fn(array $lines): string => implode("\n", $lines), $sections);
    }

    /** @return list<string> */
    private static function parseJailList(string $status): array {
        if (!preg_match('/Jail list:\s*(.*)$/m', $status, $m)) return [];
        return array_values(array_filter(array_map('trim', explode(',', $m[1]))));
    }

    /** @return array<string, mixed> */
    private static function buildJailDetail(string $jail, string $status, string $bantime, string $findtime, string $maxretry): array {
        $banned_ips = [];
        if (preg_match('/Banned IP list:\s*(.*)$/m', $status, $m)) {
            $banned_ips = array_values(array_filter(preg_split('/\s+/', trim($m[1]))));
        }
        $currently_banned = 0;
        if (preg_match('/Currently banned:\s*(\d+)/', $status, $m)) $currently_banned = (int) $m[1];
        $total_banned = 0;
        if (preg_match('/Total banned:\s*(\d+)/', $status, $m)) $total_banned = (int) $m[1];

        return [
            'name' => $jail,
            'currently_banned' => $currently_banned,
            'total_banned' => $total_banned,
            'banned_ips' => $banned_ips,
            'bantime' => (int) trim($bantime),
            'findtime' => (int) trim($findtime),
            'maxretry' => (int) trim($maxretry),
        ];
    }

    /** @return list<string> */
    private static function parseIgnoreIps(string $out): array {
        $ips = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/^\s*[|`]-\s*(.+)$/', $line, $m)) {
                $ips[] = trim($m[1]);
            }
        }
        return $ips;
    }

    /**
     * Validates an IP or CIDR block; returns the message on error, null if valid.
     *
     * Why (found in the 2026-08-31 audit): the old check only passed the part
     * BEFORE "/" to `filter_var()`, so the CIDR suffix was never validated —
     * entering "0.0.0.0/0" whitelisted THE WHOLE INTERNET and effectively
     * disabled fail2ban. FirewallService already had full-format validation;
     * the fail2ban side had fallen behind.
     *
     * The widest accepted block is /8 (so legitimate private networks such as
     * "10.0.0.0/8" keep working); anything wider risks disabling it by accident.
     */
    private static function validateIpOrCidr(string $value): ?string {
        $parts = explode('/', $value, 2);
        $addr = $parts[0];
        $is_v6 = strpos($addr, ':') !== false;

        $flag = $is_v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
        if (filter_var($addr, FILTER_VALIDATE_IP, $flag) === false) {
            return t('srv_f2b.err_ip');
        }
        if (!isset($parts[1])) return null; // plain IP, no suffix

        if (!preg_match('/^\d{1,3}$/', $parts[1])) {
            return t('srv_f2b.err_cidr');
        }
        $prefix = (int) $parts[1];
        $max = $is_v6 ? 128 : 32;
        $min = $is_v6 ? 32 : 8;
        if ($prefix > $max) {
            return sprintf(t('srv_f2b.err_cidr_max'), $max);
        }
        if ($prefix < $min) {
            return sprintf(t('srv_f2b.err_too_wide'), $prefix, $min);
        }
        return null;
    }

    public static function unbanIp(string $jail, string $ip, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $jail = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($jail));
        $ip = trim($ip);
        if (!in_array($jail, self::listJails(), true) || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['success' => false, 'error' => t('srv_f2b.err_jail_ip')];
        }
        $res = self::run('set', $jail, 'unbanip', $ip);
        if (!$res['success']) {
            return ['success' => false, 'error' => sprintf(t('srv_f2b.err_unban'), trim($res['output']))];
        }
        writeAuditLog(null, 'fail2ban', $jail, "IP unbanned ({$jail}): {$ip}", 'unban', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => sprintf(t('srv_f2b.unbanned'), $ip)];
    }

    /**
     * Writes a jail's bantime/findtime/maxretry both live (effective at once,
     * fail2ban-client set) and to the override file (so it survives a
     * fail2ban restart).
     */
    public static function updateJailConfig(string $jail, int $bantime, int $findtime, int $maxretry, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $jail = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($jail));
        if (!in_array($jail, self::listJails(), true)) {
            return ['success' => false, 'error' => t('srv_f2b.err_jail')];
        }
        if ($bantime < 60 || $findtime < 60 || $maxretry < 1) {
            return ['success' => false, 'error' => t('srv_f2b.err_values')];
        }

        $r1 = self::run('set', $jail, 'bantime', (string) $bantime);
        $r2 = self::run('set', $jail, 'findtime', (string) $findtime);
        $r3 = self::run('set', $jail, 'maxretry', (string) $maxretry);
        if (!$r1['success'] || !$r2['success'] || !$r3['success']) {
            return ['success' => false, 'error' => sprintf(t('srv_f2b.err_apply'), trim($r1['output'] . ' ' . $r2['output'] . ' ' . $r3['output']))];
        }

        $state = self::readOverrideState();
        $state['jails'][$jail] = ['bantime' => $bantime, 'findtime' => $findtime, 'maxretry' => $maxretry];
        $persist_err = self::writeOverrideState($state);

        writeAuditLog(null, 'fail2ban', $jail, "Jail settings updated ({$jail}): bantime={$bantime} findtime={$findtime} maxretry={$maxretry}", 'update', $_SESSION['user_id'] ?? null);
        if ($persist_err !== null) return self::persistFailure(sprintf(t('srv_f2b.what_jail'), $jail), $persist_err);
        return ['success' => true, 'message' => sprintf(t('srv_f2b.jail_updated'), $jail)];
    }

    public static function addIgnoreIp(string $ip, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $ip = trim($ip);
        if (($err = self::validateIpOrCidr($ip)) !== null) {
            return ['success' => false, 'error' => $err];
        }
        foreach (self::listJails() as $jail) {
            self::run('set', $jail, 'addignoreip', $ip);
        }
        $state = self::readOverrideState();
        if (!in_array($ip, $state['ignoreip'], true)) $state['ignoreip'][] = $ip;
        $persist_err = self::writeOverrideState($state);

        writeAuditLog(null, 'fail2ban', 'ignoreip', "IP added to the whitelist: {$ip}", 'create', $_SESSION['user_id'] ?? null);
        if ($persist_err !== null) return self::persistFailure(sprintf(t('srv_f2b.wl_added'), $ip), $persist_err);
        return ['success' => true, 'message' => sprintf(t('srv_f2b.wl_added'), $ip)];
    }

    public static function removeIgnoreIp(string $ip, string $csrfToken): array {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $ip = trim($ip);
        if (in_array($ip, self::PROTECTED_IGNOREIPS, true)) {
            return ['success' => false, 'error' => sprintf(t('srv_f2b.err_localhost'), $ip)];
        }
        foreach (self::listJails() as $jail) {
            self::run('set', $jail, 'delignoreip', $ip);
        }
        $state = self::readOverrideState();
        $state['ignoreip'] = array_values(array_diff($state['ignoreip'], [$ip]));
        $persist_err = self::writeOverrideState($state);

        writeAuditLog(null, 'fail2ban', 'ignoreip', "IP removed from the whitelist: {$ip}", 'delete', $_SESSION['user_id'] ?? null);
        if ($persist_err !== null) return self::persistFailure(sprintf(t('srv_f2b.wl_removed'), $ip), $persist_err);
        return ['success' => true, 'message' => sprintf(t('srv_f2b.wl_removed'), $ip)];
    }

    /**
     * The change was applied LIVE but could not be written to the persistent
     * file — never show this half-success as "success"; the admin must know
     * the change will be lost when fail2ban restarts. The detailed reason also
     * goes to the audit log (see the project's reload/rollback error pattern:
     * entity_label carries the error text, not just the name).
     */
    private static function persistFailure(string $what, string $reason): array {
        writeAuditLog(null, 'fail2ban', 'persist_failed', mb_substr("PERSIST FAILED ({$what}): {$reason}", 0, 255), 'error', $_SESSION['user_id'] ?? null);
        return [
            'success' => false,
            'error' => sprintf(t('srv_f2b.err_persist'), $what, $reason),
        ];
    }

    private static function readOverrideState(): array {
        $state = ['ignoreip' => self::getIgnoreIps(), 'jails' => []];
        if (is_file(self::OVERRIDE_FILE)) {
            $parsed = @parse_ini_file(self::OVERRIDE_FILE, true, INI_SCANNER_RAW);
            if (is_array($parsed)) {
                foreach ($parsed as $section => $kv) {
                    if ($section === 'DEFAULT') continue;
                    $state['jails'][$section] = [
                        'bantime' => (int) ($kv['bantime'] ?? 0),
                        'findtime' => (int) ($kv['findtime'] ?? 0),
                        'maxretry' => (int) ($kv['maxretry'] ?? 0),
                    ];
                }
            }
        }
        return $state;
    }

    /**
     * Writes the override file. Returns null on success, the REASON on
     * failure — callers MUST show it to the user.
     *
     * Why there is a return value (found in the 2026-08-31 audit): the old
     * version never checked the result of `file_put_contents()` and the file
     * had stayed root:root 644 (created by a CLI test run as root for the
     * first time) — PHP-FPM runs as the 'asterisk' user, so the write failed
     * SILENTLY: the jail setting/whitelist change was applied live but was not
     * persistent, while the admin was shown "success". The change was lost
     * when fail2ban restarted.
     */
    private static function writeOverrideState(array $state): ?string {
        // SAFETY LOCK (found in the 2026-08-31 audit): if the ignoreip list
        // came in empty (e.g. reading fail2ban-client failed for some reason)
        // this file would write `[DEFAULT] ignoreip =` (EMPTY) and override the
        // real whitelist in jail.local — after a fail2ban restart localhost and
        // the admin IP would be unprotected. NEVER write with an empty list; the
        // protected IPs are forced into the list in every case.
        $ignoreip = array_values(array_unique(array_merge(self::PROTECTED_IGNOREIPS, array_filter($state['ignoreip']))));
        if (empty($state['ignoreip'])) {
            // read failed → leave the existing file alone (do not break it silently)
            return t('srv_f2b.err_read_wl');
        }

        $lines = [];
        $lines[] = '# Managed by the AI PBX portal (generated, do not edit by hand)';
        $lines[] = '[DEFAULT]';
        $lines[] = 'ignoreip = ' . implode(' ', $ignoreip);
        $lines[] = '';
        foreach ($state['jails'] as $jail => $cfg) {
            $lines[] = "[{$jail}]";
            $lines[] = 'bantime = ' . intval($cfg['bantime']);
            $lines[] = 'findtime = ' . intval($cfg['findtime']);
            $lines[] = 'maxretry = ' . intval($cfg['maxretry']);
            $lines[] = '';
        }

        $res = PrivHelper::run(['f2b', 'install-override'], implode("\n", $lines) . "\n");
        if (!$res['success']) {
            return sprintf(t('srv_f2b.err_install'), self::OVERRIDE_FILE, trim($res['output']));
        }
        return null;
    }
}

/**
 * Is the fail2ban service really active (read-only, no sudo needed).
 */
function fail2ban_is_active(): bool {
    $out = shell_exec('systemctl is-active fail2ban 2>&1');
    return trim((string) $out) === 'active';
}
