<?php
require_once __DIR__ . '/../db_helper.php';
require_once __DIR__ . '/../priv_helper.php';
require_once __DIR__ . '/PqcService.php';
require_once __DIR__ . '/SsoOnlyService.php';

/**
 * Backup page. The backups are root's (they hold every secret of the system), so the
 * portal lists, fetches and removes them through aipbx-priv. A restore is done by
 * /usr/local/sbin/aipbx-restore in its own systemd unit: Apache restarts during it, and
 * the database under this very portal is replaced.
 */
class BackupService
{
    public const STATUS_FILE = '/var/lib/aipbx-system/restore-status.json';
    public const LOG_FILE = '/var/log/aipbx/restore.log';
    public const UPLOAD_DIR = '/var/lib/aipbx/backup-upload';
    private const POLICY_FILE = '/var/lib/aipbx-system/backup-policy.json';
    private const BACKUP_STATUS_FILE = '/var/lib/aipbx-system/backup-status.json';
    public const KEEP_FILE = '/var/lib/aipbx-system/backup-keep-days';
    public const CHUNK_BYTES = 1048576;
    public const MAX_UPLOAD_GB = 5;
    private const RE_NAME = '/^aipbx-[0-9]{8}-[0-9]{4}(-[a-z-]{1,20})?$/D';

    public static function validName(string $name): bool
    {
        return preg_match(self::RE_NAME, $name) === 1;
    }

    /** @return list<array{name:string,bytes:int,time:int,version:string,uploaded:bool,safety:bool,encrypted:bool}> */
    public static function parseList(string $output): array
    {
        $rows = [];
        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $f = explode("\t", $line);
            if (count($f) < 5 || !self::validName($f[0])) {
                continue;
            }
            $rows[] = [
                'name' => $f[0],
                'bytes' => (int) $f[1],
                'time' => (int) $f[2],
                'version' => $f[3],
                'uploaded' => $f[4] === '1',
                'encrypted' => ($f[5] ?? '') === '1',
                'safety' => str_ends_with($f[0], '-before-restore'),
            ];
        }
        usort($rows, static fn($a, $b) => $b['time'] <=> $a['time']);
        return $rows;
    }

    /** @return list<array{name:string,bytes:int,time:int,version:string,uploaded:bool,safety:bool,encrypted:bool}> */
    public static function all(): array
    {
        $res = PrivHelper::run(['backup', 'list']);
        return $res['success'] ? self::parseList($res['output']) : [];
    }

    public static function creating(): bool
    {
        return trim(PrivHelper::run(['backup', 'creating'])['output']) === 'yes';
    }

    /** @return array{success:bool,error?:string,message?:string} */
    public static function create(): array
    {
        $res = PrivHelper::run(['backup', 'create']);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output']];
        }
        writeAuditLog('backup', 'backup', '', 'Backup started by hand', 'create', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('backup.created')];
    }

    /** @return array{success:bool,error?:string,message?:string} */
    public static function delete(string $name): array
    {
        if (!self::validName($name)) {
            return ['success' => false, 'error' => t('backup.err_name')];
        }
        $res = PrivHelper::run(['backup', 'delete', $name]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output']];
        }
        writeAuditLog('backup', 'backup', $name, "Backup deleted: {$name}", 'delete', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('backup.deleted')];
    }

    public static function keepDays(): int
    {
        return self::policy()['days'];
    }

    private static function legacyKeepDays(): int
    {
        $v = is_readable(self::KEEP_FILE) ? (int) trim((string) file_get_contents(self::KEEP_FILE)) : 0;
        return $v > 0 ? $v : (int) (portalEnv('AIPBX_BACKUP_KEEP_DAYS', '14') ?: 14);
    }

    /** @return array{success:bool,error?:string,message?:string} */
    public static function setKeepDays(int $days): array
    {
        if ($days < 1 || $days > 999) {
            return ['success' => false, 'error' => t('backup.keep_invalid')];
        }
        $res = PrivHelper::run(['backup', 'keep', (string) $days]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output']];
        }
        writeAuditLog('backup', 'backup', '', "Backups are kept for {$days} days", 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('backup.keep_saved')];
    }

    /** @return array{frequency:string,hour:int,minute:int,weekday:int,monthday:int,days:int,count:int} */
    public static function policy(): array
    {
        $raw = is_readable(self::POLICY_FILE) ? file_get_contents(self::POLICY_FILE) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return self::validatePolicy(is_array($data) ? $data : []) ?? [
            'frequency' => 'daily', 'hour' => 2, 'minute' => 30, 'weekday' => 0,
            'monthday' => 1, 'days' => self::legacyKeepDays(), 'count' => 0,
        ];
    }

    /** @return array{frequency:string,hour:int,minute:int,weekday:int,monthday:int,days:int,count:int}|null */
    public static function validatePolicy(array $data): ?array
    {
        $frequency = $data['frequency'] ?? null;
        if (!is_string($frequency) || !in_array($frequency, ['daily', 'weekly', 'monthly', 'disabled'], true)) {
            return null;
        }
        $limits = ['hour' => [0, 23], 'minute' => [0, 59], 'weekday' => [0, 6],
            'monthday' => [1, 28], 'days' => [1, 999], 'count' => [0, 365]];
        $values = [];
        foreach ($limits as $key => [$min, $max]) {
            $value = $data[$key] ?? null;
            if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,3}$/D', (string) $value)
                || (int) $value < $min || (int) $value > $max) {
                return null;
            }
            $values[$key] = (int) $value;
        }
        return ['frequency' => $frequency, 'hour' => $values['hour'], 'minute' => $values['minute'],
            'weekday' => $values['weekday'], 'monthday' => $values['monthday'], 'days' => $values['days'], 'count' => $values['count']];
    }

    /** @return array{success:bool,error?:string,message?:string} */
    public static function savePolicy(array $input): array
    {
        $policy = self::validatePolicy($input);
        if ($policy === null) {
            return ['success' => false, 'error' => t('backup.policy_invalid')];
        }
        $res = PrivHelper::run(['backup', 'policy', ...array_map('strval', array_values($policy))]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['output']];
        }
        writeAuditLog('backup', 'backup', '', 'Backup schedule and retention updated', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('backup.policy_saved')];
    }

    /** @return array{state:string,last_run_at:int,last_success_at:int,finished_at:int,bytes:int,error:string,
     *   remote_status:string,last_scheduled_at:int,scheduled_state:string,last_manual_at:int,last_safety_at:int,
     *   last_remote_at:int,last_remote_target:string,remote_outcome:string,remote_outcome_target:string,
     *   snapshot_status:string,last_snapshot_ok:int} */
    public static function backupRun(): array
    {
        $raw = is_readable(self::BACKUP_STATUS_FILE) ? file_get_contents(self::BACKUP_STATUS_FILE) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $state = $data['state'] ?? '';
        $error = $data['error'] ?? '';
        return [
            'state' => in_array($state, ['running', 'success', 'failed'], true) ? $state : 'idle',
            'last_scheduled_at' => (int) ($data['last_scheduled_at'] ?? 0),
            'last_manual_at' => (int) ($data['last_manual_at'] ?? 0),
            'last_safety_at' => (int) ($data['last_safety_at'] ?? 0),
            'last_remote_at' => (int) ($data['last_remote_at'] ?? 0),
            'last_remote_target' => (string) ($data['last_remote_target'] ?? ''),
            'scheduled_state' => (string) ($data['scheduled_state'] ?? ''),
            'remote_outcome' => (string) ($data['remote_outcome'] ?? ''),
            'remote_outcome_target' => (string) ($data['remote_outcome_target'] ?? ''),
            'last_run_at' => (int) ($data['last_run_at'] ?? 0),
            'last_success_at' => (int) ($data['last_success_at'] ?? 0),
            'finished_at' => (int) ($data['finished_at'] ?? 0),
            'bytes' => (int) ($data['bytes'] ?? 0),
            'remote_status' => in_array($data['remote_status'] ?? '', ['success', 'failed'], true) ? $data['remote_status'] : '',
            'error' => in_array($error, ['destination', 'database', 'archive', 'publish', 'retention', 'copy', 'interrupted', 'encryption', 'snapshot'], true) ? $error : '',
            // The restic stage is recorded on its own; a failed snapshot does
            // not turn the local archive result into a failure.
            'snapshot_status' => in_array($data['snapshot_status'] ?? '', ['ok', 'failed'], true) ? $data['snapshot_status'] : '',
            'last_snapshot_ok' => (int) ($data['last_snapshot_ok'] ?? 0),
        ];
    }

    public static function backupSummary(): string
    {
        $run = self::backupRun();
        $summary = [t('backup.run_' . $run['state'])];
        if ($run['last_run_at'] > 0) {
            $summary[] = formatDateTime($run['last_run_at']);
        }
        if ($run['bytes'] > 0) {
            $summary[] = self::humanSize($run['bytes']);
        }
        if ($run['remote_status'] === 'success') {
            $summary[] = t('backup.remote_state_success');
        }
        if ($run['error'] !== '') {
            $summary[] = t('backup.error_' . $run['error']);
        }
        if ($run['snapshot_status'] === 'failed' && $run['error'] !== 'snapshot') {
            $summary[] = t('health.msg_backup_snapshot_failed');
        }
        if ($run['state'] === 'failed' && $run['last_success_at'] > 0) {
            $summary[] = sprintf(t('backup.last_success'), formatDateTime($run['last_success_at']));
        }
        return implode(' · ', $summary);
    }

    /** @return array<string,mixed> */
    public static function storage(): array
    {
        $result = PrivHelper::run(['backup', 'storage-settings']);
        $data = $result['success'] ? json_decode($result['output'], true) : null;
        $storage = is_array($data) ? $data : [];
        $cap = PqcService::ageCapability();
        if (!isset($storage['pq_supported'])) {
            $storage['pq_supported'] = $cap['pq_supported'];
        }
        if (!isset($storage['age_version']) || $storage['age_version'] === '') {
            $storage['age_version'] = $cap['version'];
        }
        if (!isset($storage['key_type'])) {
            $recipient = (string) ($storage['recipient'] ?? '');
            if (str_starts_with($recipient, 'age1pq1')) {
                $storage['key_type'] = 'pq';
            } elseif (str_starts_with($recipient, 'age1')) {
                $storage['key_type'] = 'x25519';
            } else {
                $storage['key_type'] = 'none';
            }
        }
        return $storage;
    }

    /** @return array<string,mixed> */
    public static function storageAction(string $action, array $input): array
    {
        $args = ['backup', $action];
        $data = null;
        if ($action === 'storage-keygen') {
            $scheme = trim((string) ($input['scheme'] ?? ''));
            if (!in_array($scheme, ['', 'pq', 'x25519'], true)) {
                return ['success' => false, 'error' => t('backup.storage_invalid')];
            }
            if ($scheme !== '') {
                $args[] = $scheme;
            }
            $result = PrivHelper::run($args);
            if (!$result['success']) {
                return ['success' => false, 'error' => $result['output'] ?: t('backup.storage_failed')];
            }
            $decoded = json_decode($result['output'], true);
            if (!is_array($decoded) || empty($decoded['secret'])) {
                return ['success' => false, 'error' => t('backup.storage_failed')];
            }
            writeAuditLog('backup', 'backup', '', 'Backup encryption key generated (' . ($decoded['key_type'] ?? 'x25519') . ')',
                'update', $_SESSION['user_id'] ?? null);
            return ['success' => true, 'key' => $decoded, 'message' => t('backup.storage_keygen_ok')];
        }
        if ($action === 'storage-configure') {
            $fields = ['type', 'mode', 'remote_keep', 'host', 'port', 'endpoint', 'region',
                'bucket', 'path', 'export', 'user', 'known_hosts', 'identity', 'secret', 'ssh_key', 'restic_password'];
            $values = array_intersect_key($input, array_flip($fields));
            foreach ($values as $value) {
                if (!is_string($value)) {
                    return ['success' => false, 'error' => t('backup.storage_invalid')];
                }
            }
            $identity = trim((string) ($values['identity'] ?? ''));
            if ($identity !== '' && !PqcService::isValidAgeIdentity($identity)) {
                return ['success' => false, 'error' => t('backup.storage_invalid')];
            }
            foreach (['encrypted', 'recordings', 'path_style'] as $option) {
                $values[$option] = ($input[$option] ?? '') === '1';
            }
            $data = json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE);
            if ($data === false || strlen($data) > 65536) {
                return ['success' => false, 'error' => t('backup.storage_invalid')];
            }
        }
        if ($action === 'remote-pull' || $action === 'snapshot-pull') {
            $name = $input['name'] ?? '';
            $valid = is_string($name) && ($action === 'remote-pull'
                ? preg_match('/^aipbx-[0-9]{8}-[0-9]{4}(?:-[a-z-]{1,20})?\.tar\.gz(?:\.age)?$/D', $name)
                : preg_match('/^[0-9a-f]{64}$/D', $name));
            if (!$valid) {
                return ['success' => false, 'error' => t('backup.err_name')];
            }
            $args[] = $name;
        }

        $result = PrivHelper::run($args, $data);
        if (!$result['success']) {
            return ['success' => false, 'error' => $result['output'] ?: t('backup.storage_failed')];
        }
        if ($action === 'remote-list' || $action === 'snapshot-list') {
            $rows = json_decode($result['output'], true);
            return ['success' => true, 'rows' => is_array($rows) ? $rows : []];
        }
        writeAuditLog('backup', 'backup', $args[2] ?? '', 'Backup storage action: ' . $action,
            'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('backup.storage_' . str_replace('-', '_', $action) . '_ok')];
    }

    /** @return array{state:string,name:string} */
    public static function pullStatus(): array
    {
        $file = '/var/lib/aipbx-system/backup-pull.json';
        $raw = is_readable($file) ? file_get_contents($file) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $state = $data['state'] ?? '';
        $name = $data['name'] ?? '';
        return ['state' => in_array($state, ['running', 'success', 'failed'], true) ? $state : '',
            'name' => is_string($name) && self::validName($name) ? $name : ''];
    }

    /** Sends the backup to the browser. It holds every secret, so the download is on record. */
    public static function download(string $name): void
    {
        if (!self::validName($name)) {
            http_response_code(400);
            return;
        }
        writeAuditLog('backup', 'backup', $name, "Backup downloaded: {$name}", 'download', $_SESSION['user_id'] ?? null);
        session_write_close();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $encrypted = in_array($name, array_column(array_filter(self::all(), static fn ($row) => $row['encrypted']), 'name'), true);
        header('Content-Type: ' . ($encrypted ? 'application/octet-stream' : 'application/gzip'));
        header('Content-Disposition: attachment; filename="' . $name . '.tar.gz' . ($encrypted ? '.age' : '') . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        passthru('sudo -n ' . PrivHelper::BIN . ' backup fetch ' . escapeshellarg($name));
    }

    // ------------------------------------------------------------ upload

    /** PHP takes 2 MB at a time by default, and a backup is larger: the page sends pieces. */
    public static function uploadStart(): array
    {
        $active = 0;
        foreach (glob(self::UPLOAD_DIR . '/*.part') ?: [] as $old) {
            if (is_link($old) || filemtime($old) < time() - 86400) {
                @unlink($old);
            } else {
                $active++;
            }
        }
        if ($active >= 10) {
            return ['success' => false, 'error' => t('backup.upload_failed')];
        }
        $token = bin2hex(random_bytes(16));
        if (file_put_contents(self::UPLOAD_DIR . "/{$token}.part", '') === false) {
            return ['success' => false, 'error' => t('backup.upload_failed')];
        }
        return ['success' => true, 'token' => $token, 'chunk_bytes' => self::CHUNK_BYTES];
    }

    /** @param array<string,mixed> $file one entry of $_FILES */
    public static function uploadChunk(string $token, int $offset, array $file): array
    {
        $path = self::partPath($token);
        if ($path === null || !is_file($path) || is_link($path)) {
            return ['success' => false, 'error' => t('backup.err_upload_state')];
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            return ['success' => false, 'error' => t('backup.upload_failed')];
        }
        $data = file_get_contents((string) $file['tmp_name']);
        if ($data === false) {
            return ['success' => false, 'error' => t('backup.upload_failed')];
        }
        $piece = strlen($data);
        if ($piece > self::CHUNK_BYTES * 2) {
            @unlink($path);
            return ['success' => false, 'error' => sprintf(t('backup.err_upload_size'), self::MAX_UPLOAD_GB)];
        }
        $fh = @fopen($path, 'c+b');
        if ($fh === false) {
            return ['success' => false, 'error' => t('backup.upload_failed')];
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return ['success' => false, 'error' => t('backup.upload_failed')];
            }
            $st = fstat($fh);
            $size = is_array($st) ? (int) $st['size'] : -1;
            if ($offset !== $size) {
                return ['success' => false, 'error' => t('backup.err_upload_state')];
            }
            if ($size + $piece > self::MAX_UPLOAD_GB * 1024 ** 3) {
                ftruncate($fh, 0);
                fclose($fh);
                $fh = null;
                @unlink($path);
                return ['success' => false, 'error' => sprintf(t('backup.err_upload_size'), self::MAX_UPLOAD_GB)];
            }
            if (fseek($fh, 0, SEEK_END) !== 0) {
                return ['success' => false, 'error' => t('backup.upload_failed')];
            }
            $written = fwrite($fh, $data);
            if ($written !== $piece || !fflush($fh)) {
                ftruncate($fh, $size);
                return ['success' => false, 'error' => t('backup.upload_failed')];
            }
            return ['success' => true, 'received' => $size + $piece];
        } finally {
            if (is_resource($fh)) {
                @flock($fh, LOCK_UN);
                @fclose($fh);
            }
        }
    }

    public static function uploadFinish(string $token, string $recoveryKey = ''): array
    {
        $path = self::partPath($token);
        if ($path === null || !is_file($path)) {
            return ['success' => false, 'error' => t('backup.err_upload_state')];
        }
        if ($recoveryKey !== '' && !PqcService::isValidAgeIdentity($recoveryKey)) {
            return ['success' => false, 'error' => t('backup.storage_invalid')];
        }
        $res = PrivHelper::run(['backup', 'import', "{$token}.part"], $recoveryKey);
        @unlink($path);
        if (!$res['success']) {
            $lines = preg_split('/\r?\n/', trim($res['output'])) ?: [];
            $why = (string) end($lines);
            writeAuditLog('backup', 'backup', '', 'Uploaded backup refused: ' . $why, 'security', $_SESSION['user_id'] ?? null);
            return ['success' => false, 'error' => sprintf(t('backup.err_refused'), $why)];
        }
        $lines = preg_split('/\r?\n/', trim($res['output'])) ?: [];
        $name = (string) end($lines);
        writeAuditLog('backup', 'backup', $name, "Backup uploaded: {$name}", 'upload', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => sprintf(t('backup.upload_done'), $name), 'name' => $name];
    }

    private static function partPath(string $token): ?string
    {
        return preg_match('/^[0-9a-f]{32}$/D', $token) === 1 ? self::UPLOAD_DIR . "/{$token}.part" : null;
    }

    // ------------------------------------------------------------ restore

    /**
     * Starts a restore. It replaces the whole system, so the administrator types the name
     * of the backup and their password (an SSO-only system has no password to ask for).
     * The token lets the page follow the progress when this session and the database under
     * it are gone: only its hash is stored.
     *
     * @return array{success:bool,error?:string,token?:string,relogin?:bool}
     */
    public static function restore(array $post, int $userId): array
    {
        $name = (string) ($post['name'] ?? '');
        if (!self::validName($name)) {
            return ['success' => false, 'error' => t('backup.err_name')];
        }
        if (!hash_equals($name, trim((string) ($post['confirm_name'] ?? '')))) {
            return ['success' => false, 'error' => t('backup.err_type')];
        }
        if (!SsoOnlyService::isActive()) {
            $hash = (string) DBHelper::fetchColumn('SELECT password_hash FROM sys_users WHERE id = ?', [$userId]);
            if ($hash === '' || !password_verify((string) ($post['password'] ?? ''), $hash)) {
                $_SESSION['backup_password_failures'] = (int) ($_SESSION['backup_password_failures'] ?? 0) + 1;
                writeAuditLog('backup', 'backup', $name, "Restore of {$name} refused: wrong password", 'security', $_SESSION['user_id'] ?? null);
                if ($_SESSION['backup_password_failures'] >= 5) {
                    $_SESSION = [];
                    session_destroy();
                    return ['success' => false, 'error' => t('backup.err_password'), 'relogin' => true];
                }
                return ['success' => false, 'error' => t('backup.err_password')];
            }
        }
        unset($_SESSION['backup_password_failures']);
        if ((self::status()['state'] ?? '') === 'running') {
            return ['success' => false, 'error' => t('backup.err_running')];
        }

        $token = bin2hex(random_bytes(32));
        $args = ['backup', 'restore', $name, hash('sha256', $token)];
        if (!empty($post['db_only'])) {
            $args[] = '--db-only';
        }
        if (!empty($post['allow_calls'])) {
            $args[] = '--allow-calls';
        }
        // Written first: once the restore runs, the audit table itself is being replaced.
        writeAuditLog('backup', 'backup', $name, "Restore of {$name} started", 'restore', $userId);
        $res = PrivHelper::run($args);
        if (!$res['success']) {
            return ['success' => false, 'error' => sprintf(t('backup.err_start'), $res['output'])];
        }
        return ['success' => true, 'token' => $token];
    }

    /** @return array<string,mixed>|null */
    public static function status(): ?array
    {
        $raw = is_readable(self::STATUS_FILE) ? file_get_contents(self::STATUS_FILE) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return null;
        }
        unset($data['token_hash']);
        return $data;
    }

    public static function logTail(int $lines = 40): string
    {
        if (!is_readable(self::LOG_FILE)) {
            return '';
        }
        $fh = fopen(self::LOG_FILE, 'rb');
        if (!$fh) {
            return '';
        }
        fseek($fh, max(0, (int) filesize(self::LOG_FILE) - 32 * 1024));
        $data = (string) stream_get_contents($fh);
        fclose($fh);
        $data = (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $data);
        return implode("\n", array_slice(preg_split('/\r?\n/', rtrim($data)) ?: [], -$lines));
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1) . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        return number_format($bytes / 1024, 0) . ' KB';
    }
}
