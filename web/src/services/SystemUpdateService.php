<?php
require_once __DIR__ . '/../priv_helper.php';

/**
 * System Update page.
 *
 * The update itself is done as root by /usr/local/sbin/aipbx-update (see
 * conf/sbin/aipbx-update); the portal only starts it through aipbx-priv and
 * reads progress from the status files aipbx-update writes. Apache restarts
 * during an update, so it runs in its own systemd unit, not inside a request.
 */
class SystemUpdateService
{
    public const CHECK_FILE = '/var/lib/aipbx-system/update-check.json';
    public const STATUS_FILE = '/var/lib/aipbx-system/update-status.json';
    public const CHANNEL_FILE = '/var/lib/aipbx-system/update-channel';
    public const APT_STATUS_FILE = '/var/lib/aipbx-system/apt-upgrade-status.json';
    public const POLICY_FILE = '/var/lib/aipbx-system/update-policy.json';
    public const AUTO_STATUS_FILE = '/var/lib/aipbx-system/auto-update-status.json';
    public const REBOOT_REQUIRED_FILE = '/var/run/reboot-required';
    public const REBOOT_PKGS_FILE = '/var/run/reboot-required.pkgs';
    public const REBOOT_POLICY_FILE = '/var/lib/aipbx-system/reboot-policy.json';
    public const REBOOT_STATUS_FILE = '/var/lib/aipbx-system/reboot-status.json';
    private const PAGE_TEST_FAILED = '/var/lib/aipbx-system/update-page-test-failed';
    public const LOG_FILE = '/var/log/aipbx/update.log';
    public const APT_LOG_FILE = '/var/log/aipbx/apt-upgrade.log';
    public const AUTO_LOG_FILE = '/var/log/aipbx/auto-update.log';

    public static function currentVersion(): string
    {
        return AIPBX_VERSION;
    }

    /** Active release channel: 'stable' (default) or 'next' (nightly). */
    public static function channel(?string $file = null): string
    {
        $path = $file ?? self::CHANNEL_FILE;
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            return 'stable';
        }
        $val = trim((string) @file_get_contents($path));
        return $val === 'next' ? 'next' : 'stable';
    }

    /** Validate a requested update channel. */
    public static function validateChannel(mixed $channel): ?string
    {
        if (!is_string($channel)) {
            return null;
        }
        $c = trim($channel);
        return ($c === 'stable' || $c === 'next') ? $c : null;
    }

    /** Switch the release channel ('stable' | 'next') via aipbx-priv and refresh check state. */
    public static function setChannel(string $channel): array
    {
        $valid = self::validateChannel($channel);
        if ($valid === null) {
            return ['success' => false, 'error' => t('system_update.channel_invalid')];
        }
        if (self::isRunning() || self::isAptRunning() || self::isAutoRunning() || self::isRebootActive()) {
            return ['success' => false, 'error' => t('system_update.already_running')];
        }
        $res = PrivHelper::run(['update', 'channel', $valid]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.channel_invalid')];
        }
        writeAuditLog(null, 'system', 'update_channel', 'Update channel changed to ' . $valid, 'update', $_SESSION['user_id'] ?? null);
        $checkRes = self::check();
        return [
            'success' => true,
            'channel' => $valid,
            'message' => t('system_update.channel_saved'),
            'check'   => $checkRes['check'] ?? self::lastCheck(),
            'check_warning' => $checkRes['success'] ? '' : (string) ($checkRes['error'] ?? ''),
        ];
    }

    /** Result of the last version check (daily cron or "Check for updates"). */
    public static function lastCheck(): ?array
    {
        return self::readJson(self::CHECK_FILE);
    }

    /** State of the last / running update. */
    public static function status(): ?array
    {
        $status = self::readJson(self::STATUS_FILE);
        if ($status !== null && self::isAbandoned($status, time(), self::unitActive())) {
            $status['state'] = 'failed';
            $status['step'] = t('system_update.interrupted');
            $status['waiting_calls'] = 0;
        }
        return $status;
    }

    /**
     * "running" left behind by an update that died, for instance in a reboot, would refuse
     * every later one. A wait writes its status every few seconds; other steps can be quiet
     * for a long time, so those get an hour, and never while the update's unit is alive.
     */
    public static function isAbandoned(array $status, int $now, bool $unitActive): bool
    {
        if (($status['state'] ?? '') !== 'running' || $unitActive) {
            return false;
        }
        $at = strtotime((string) ($status['updated_at'] ?? ''));
        if ($at === false) {
            return true;
        }
        return $now - $at > ((int) ($status['waiting_calls'] ?? 0) > 0 ? 120 : 3600);
    }

    private static function unitActive(string $unit = 'aipbx-update.service'): bool
    {
        exec('systemctl is-active --quiet ' . escapeshellarg($unit) . ' 2>/dev/null', $out, $rc);
        return $rc === 0;
    }

    public static function isRunning(): bool
    {
        $st = self::status();
        return $st !== null && ($st['state'] ?? '') === 'running';
    }

    /** State of the last / running OS package upgrade (apt update && apt upgrade). */
    public static function aptStatus(): ?array
    {
        $status = self::readJson(self::APT_STATUS_FILE);
        if ($status !== null && self::isAbandoned($status, time(), self::unitActive('aipbx-apt-upgrade.service'))) {
            $status['state'] = 'failed';
            $status['step'] = t('system_update.interrupted');
        }
        return $status;
    }

    public static function isAptRunning(): bool
    {
        $st = self::aptStatus();
        return $st !== null && ($st['state'] ?? '') === 'running';
    }

    /** @return array{frequency:string,hour:int,minute:int,weekday:int,monthday:int,update_os:int,update_aipbx:int,update_plugins:int,calls_policy:string,auto_reload:int} */
    public static function defaultPolicy(): array
    {
        return [
            'frequency'      => 'disabled',
            'hour'           => 3,
            'minute'         => 30,
            'weekday'        => 0,
            'monthday'       => 1,
            'update_os'      => 0,
            'update_aipbx'   => 0,
            'update_plugins' => 0,
            'calls_policy'   => 'skip',
            'auto_reload'    => 1,
        ];
    }

    /** @return array{frequency:string,hour:int,minute:int,weekday:int,monthday:int,update_os:int,update_aipbx:int,update_plugins:int,calls_policy:string,auto_reload:int} */
    public static function policy(?string $file = null): array
    {
        $data = self::readJson($file ?? self::POLICY_FILE);
        return self::validatePolicy(is_array($data) ? $data : []) ?? self::defaultPolicy();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{frequency:string,hour:int,minute:int,weekday:int,monthday:int,update_os:int,update_aipbx:int,update_plugins:int,calls_policy:string,auto_reload:int}|null
     */
    public static function validatePolicy(array $data): ?array
    {
        $frequency = $data['frequency'] ?? null;
        if (!is_string($frequency) || !in_array($frequency, ['disabled', 'daily', 'weekly', 'monthly'], true)) {
            return null;
        }
        $callsPolicy = $data['calls_policy'] ?? 'skip';
        if (!is_string($callsPolicy) || !in_array($callsPolicy, ['skip', 'wait'], true)) {
            return null;
        }

        if ((!isset($data['hour']) || !isset($data['minute'])) && isset($data['time'])) {
            if (!is_string($data['time']) || preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/D', trim($data['time']), $m) !== 1) {
                return null;
            }
            $data['hour'] = (int) $m[1];
            $data['minute'] = (int) $m[2];
        }

        $limits = ['hour' => [0, 23], 'minute' => [0, 59], 'weekday' => [0, 6], 'monthday' => [1, 28]];
        $values = [];
        foreach ($limits as $key => [$min, $max]) {
            $value = $data[$key] ?? null;
            if ((!is_int($value) && !is_string($value)) || preg_match('/^[0-9]{1,2}$/D', (string) $value) !== 1
                || (int) $value < $min || (int) $value > $max) {
                return null;
            }
            $values[$key] = (int) $value;
        }

        $flags = [];
        foreach (['update_os', 'update_aipbx', 'update_plugins', 'auto_reload'] as $flagKey) {
            $raw = $data[$flagKey] ?? 0;
            if (is_bool($raw)) {
                $flags[$flagKey] = $raw ? 1 : 0;
            } elseif (is_int($raw) && ($raw === 0 || $raw === 1)) {
                $flags[$flagKey] = $raw;
            } elseif (is_string($raw) && in_array($raw, ['0', '1'], true)) {
                $flags[$flagKey] = (int) $raw;
            } else {
                return null;
            }
        }

        return [
            'frequency'      => $frequency,
            'hour'           => $values['hour'],
            'minute'         => $values['minute'],
            'weekday'        => $values['weekday'],
            'monthday'       => $values['monthday'],
            'update_os'      => $flags['update_os'],
            'update_aipbx'   => $flags['update_aipbx'],
            'update_plugins' => $flags['update_plugins'],
            'calls_policy'   => $callsPolicy,
            'auto_reload'    => $flags['auto_reload'],
        ];
    }

    /**
     * Save scheduled automatic update policy via aipbx-priv.
     *
     * @param array<string, mixed> $input
     * @return array{success:bool,error?:string,message?:string,policy?:array<string,mixed>}
     */
    public static function savePolicy(array $input): array
    {
        $valid = self::validatePolicy($input);
        if ($valid === null) {
            return ['success' => false, 'error' => t('system_update.auto_policy_invalid')];
        }
        $args = [
            'update',
            'policy',
            $valid['frequency'],
            (string) $valid['hour'],
            (string) $valid['minute'],
            (string) $valid['weekday'],
            (string) $valid['monthday'],
            (string) $valid['update_os'],
            (string) $valid['update_aipbx'],
            (string) $valid['update_plugins'],
            $valid['calls_policy'],
            (string) $valid['auto_reload'],
        ];
        $res = PrivHelper::run($args);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.auto_policy_invalid')];
        }
        writeAuditLog(null, 'system', 'update_policy', 'Scheduled automatic update policy updated (' . $valid['frequency'] . ')', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('system_update.auto_policy_saved'), 'policy' => $valid];
    }

    /** State of the last / running scheduled update. */
    public static function autoStatus(): ?array
    {
        $status = self::readJson(self::AUTO_STATUS_FILE);
        if ($status !== null && self::isAbandoned($status, time(), self::unitActive('aipbx-auto-update.service'))) {
            $status['state'] = 'failed';
            $status['step'] = t('system_update.interrupted');
        }
        return $status;
    }

    public static function isAutoRunning(): bool
    {
        $st = self::autoStatus();
        return $st !== null && ($st['state'] ?? '') === 'running';
    }

    /** Does the OS currently require a server reboot (/var/run/reboot-required)? */
    public static function rebootRequired(?string $file = null): bool
    {
        $path = $file ?? self::REBOOT_REQUIRED_FILE;
        return is_file($path) && !is_link($path);
    }

    /**
     * Packages that triggered /var/run/reboot-required (bounded, sanitized list).
     *
     * @return list<string>
     */
    public static function rebootPackages(?string $file = null): array
    {
        $path = $file ?? self::REBOOT_PKGS_FILE;
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            return [];
        }
        $raw = (string) @file_get_contents($path, false, null, 0, 8192);
        $pkgs = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $name = trim($line);
            if ($name !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9.+:~-]{0,127}$/D', $name) === 1) {
                $pkgs[$name] = true;
                if (count($pkgs) >= 10) {
                    break;
                }
            }
        }
        return array_keys($pkgs);
    }

    /** @return array{mode:string,hour:int,minute:int,weekday:int,calls_policy:string} */
    public static function defaultRebootPolicy(): array
    {
        return [
            'mode'         => 'disabled',
            'hour'         => 4,
            'minute'       => 0,
            'weekday'      => 0,
            'calls_policy' => 'skip',
        ];
    }

    /** @return array{mode:string,hour:int,minute:int,weekday:int,calls_policy:string} */
    public static function rebootPolicy(?string $file = null): array
    {
        $data = self::readJson($file ?? self::REBOOT_POLICY_FILE);
        return self::validateRebootPolicy(is_array($data) ? $data : []) ?? self::defaultRebootPolicy();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{mode:string,hour:int,minute:int,weekday:int,calls_policy:string}|null
     */
    public static function validateRebootPolicy(array $data): ?array
    {
        $mode = $data['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, ['disabled', 'once', 'daily', 'weekly'], true)) {
            return null;
        }
        $callsPolicy = $data['calls_policy'] ?? 'skip';
        if (!is_string($callsPolicy) || !in_array($callsPolicy, ['skip', 'wait'], true)) {
            return null;
        }

        if ((!isset($data['hour']) || !isset($data['minute'])) && isset($data['time'])) {
            if (!is_string($data['time']) || preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/D', trim($data['time']), $m) !== 1) {
                return null;
            }
            $data['hour'] = (int) $m[1];
            $data['minute'] = (int) $m[2];
        }

        $limits = ['hour' => [0, 23], 'minute' => [0, 59], 'weekday' => [0, 6]];
        $values = [];
        foreach ($limits as $key => [$min, $max]) {
            $value = $data[$key] ?? null;
            if ((!is_int($value) && !is_string($value)) || preg_match('/^[0-9]{1,2}$/D', (string) $value) !== 1
                || (int) $value < $min || (int) $value > $max) {
                return null;
            }
            $values[$key] = (int) $value;
        }

        return [
            'mode'         => $mode,
            'hour'         => $values['hour'],
            'minute'       => $values['minute'],
            'weekday'      => $values['weekday'],
            'calls_policy' => $callsPolicy,
        ];
    }

    /**
     * Save scheduled automatic reboot policy via aipbx-priv.
     *
     * @param array<string, mixed> $input
     * @return array{success:bool,error?:string,message?:string,reboot_policy?:array<string,mixed>}
     */
    public static function saveRebootPolicy(array $input): array
    {
        $valid = self::validateRebootPolicy($input);
        if ($valid === null) {
            return ['success' => false, 'error' => t('system_update.reboot_policy_invalid')];
        }
        $args = [
            'update',
            'reboot-policy',
            $valid['mode'],
            (string) $valid['hour'],
            (string) $valid['minute'],
            (string) $valid['weekday'],
            $valid['calls_policy'],
        ];
        $res = PrivHelper::run($args);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.reboot_policy_invalid')];
        }
        writeAuditLog(null, 'system', 'reboot_policy', 'Scheduled server reboot policy updated (' . $valid['mode'] . ')', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('system_update.reboot_policy_saved'), 'reboot_policy' => $valid];
    }

    /** Status of the last/active server reboot request (ignores stale pre-boot entries). */
    public static function rebootStatus(?string $file = null, ?int $bootEpoch = null): ?array
    {
        $status = self::readJson($file ?? self::REBOOT_STATUS_FILE);
        if ($status === null) {
            return null;
        }
        $updatedAt = strtotime((string) ($status['updated_at'] ?? ''));
        if ($bootEpoch === null && is_readable('/proc/uptime')) {
            $upRaw = trim((string) @file_get_contents('/proc/uptime'));
            $upSec = (int) floor((float) explode(' ', $upRaw)[0]);
            if ($upSec > 0) {
                $bootEpoch = time() - $upSec;
            }
        }
        if ($updatedAt !== false && $bootEpoch !== null && $updatedAt < $bootEpoch) {
            return null;
        }
        return $status;
    }

    /** Whether a scheduled or manual server reboot is currently waiting for calls or executing. */
    public static function isRebootActive(?string $rebootStatusFile = null): bool
    {
        $st = self::rebootStatus($rebootStatusFile);
        return is_array($st) && in_array((string) ($st['state'] ?? ''), ['waiting', 'rebooting'], true);
    }

    /** Trigger an immediate server reboot when /var/run/reboot-required is present. */
    public static function rebootNow(?string $rebootFile = null): array
    {
        if (!self::rebootRequired($rebootFile)) {
            return ['success' => false, 'error' => t('system_update.reboot_not_required')];
        }
        if (self::isRunning() || self::isAptRunning() || self::isAutoRunning() || self::isRebootActive()) {
            return ['success' => false, 'error' => t('system_update.already_running')];
        }
        $res = PrivHelper::run(['update', 'reboot']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.reboot_failed')];
        }
        writeAuditLog(null, 'system', 'server_reboot', 'Server reboot initiated from System Update', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('system_update.reboot_started')];
    }

    /** Last lines of the scheduled update log. */
    public static function autoLogTail(int $lines = 80): string
    {
        return self::readLogTail(self::AUTO_LOG_FILE, $lines);
    }

    /** Last lines of the update log (progress in the UI). */
    public static function logTail(int $lines = 60): string
    {
        return self::readLogTail(self::LOG_FILE, $lines);
    }

    /** Last lines of the OS package upgrade log. */
    public static function aptLogTail(int $lines = 120): string
    {
        return self::readLogTail(self::APT_LOG_FILE, $lines);
    }

    private static function readLogTail(string $file, int $lines): string
    {
        if (!is_readable($file)) {
            return '';
        }
        $size = filesize($file);
        $fh = fopen($file, 'rb');
        if (!$fh) {
            return '';
        }
        fseek($fh, max(0, $size - 64 * 1024));
        $data = (string) stream_get_contents($fh);
        fclose($fh);
        // install.sh prints colours; terminal escape codes look like garbage on the page.
        $data = (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $data);
        $all = preg_split('/\r?\n/', rtrim($data));
        return implode("\n", array_slice($all, -$lines));
    }

    /** Is a newer release available on GitHub (aipbx-update --check)? */
    public static function check(): array
    {
        $res = PrivHelper::run(['update', 'check']);
        $check = self::lastCheck();
        if (!$res['success'] || empty($check['ok'])) {
            return ['success' => false, 'error' => $check['error'] ?? ($res['output'] ?: t('system_update.unreachable'))];
        }
        return ['success' => true, 'check' => $check];
    }

    /** Starts the update in the background. */
    public static function start(string $calls = 'wait'): array
    {
        if (self::isRunning() || self::isAptRunning() || self::isAutoRunning() || self::isRebootActive()) {
            return ['success' => false, 'error' => t('system_update.already_running')];
        }
        $args = ['update', 'start'];
        $args[] = $calls === 'end' ? '--allow-calls' : '--wait-calls';
        $res = PrivHelper::run($args);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.start_failed')];
        }
        writeAuditLog(null, 'system', 'update', 'System update started (from ' . AIPBX_VERSION . ')', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true];
    }

    /** Starts OS package upgrade (apt-get update && apt-get upgrade) in the background. */
    public static function startAptUpgrade(): array
    {
        if (self::isRunning() || self::isAptRunning() || self::isAutoRunning() || self::isRebootActive()) {
            return ['success' => false, 'error' => t('system_update.already_running')];
        }
        $res = PrivHelper::run(['update', 'apt-upgrade']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.start_failed')];
        }
        writeAuditLog(null, 'system', 'apt_upgrade', 'OS package upgrade started (apt update && apt upgrade)', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true];
    }

    /** Starts configured scheduled updates immediately in the background. */
    public static function startAutoRun(): array
    {
        if (self::isRunning() || self::isAptRunning() || self::isAutoRunning() || self::isRebootActive()) {
            return ['success' => false, 'error' => t('system_update.already_running')];
        }
        $res = PrivHelper::run(['update', 'auto-run']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.start_failed')];
        }
        writeAuditLog(null, 'system', 'auto_update', 'Scheduled automatic update run started manually', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('system_update.auto_started')];
    }

    /** While the update waits for calls: stop waiting and end them, or give the update up. */
    public static function whileWaiting(string $what): array
    {
        if ((int) (self::status()['waiting_calls'] ?? 0) < 1) {
            return ['success' => false, 'error' => t('system_update.not_waiting')];
        }
        $res = PrivHelper::run(['update', $what === 'end' ? 'end-calls' : 'cancel']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output'] ?: t('system_update.not_waiting')];
        }
        writeAuditLog(null, 'system', 'update', $what === 'end' ? 'Update: calls ended instead of waiting' : 'Update cancelled while waiting for calls', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true];
    }

    private static function readJson(string $file): ?array
    {
        if (!is_readable($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /** When the page test after the last update found a problem, or null. It runs after the update ends. */
    public static function pageTestFailedAt(): ?string
    {
        return is_readable(self::PAGE_TEST_FAILED) ? trim((string) file_get_contents(self::PAGE_TEST_FAILED)) : null;
    }
}
