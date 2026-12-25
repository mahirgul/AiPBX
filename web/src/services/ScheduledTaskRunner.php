<?php

declare(strict_types=1);

require_once __DIR__ . '/ScheduledTaskService.php';
require_once __DIR__ . '/ApiTokenService.php';
require_once __DIR__ . '/../repositories/ScheduledTaskRepository.php';
require_once __DIR__ . '/NoticeService.php';

/**
 * Runs one scheduled task in a systemd sandbox (System -> Scheduled tasks).
 *
 * Only ever as the unprivileged user aipbx-task (created by install.sh), never
 * as root or www-data, and only from the root dispatcher: without systemd-run
 * and that user the task is not run at all — there is no unsandboxed fallback.
 * Nothing but the task's own folder is writable, home folders and devices are
 * hidden, and without "network access" no address can be reached.
 */
class ScheduledTaskRunner
{
    public const USER = 'aipbx-task';
    /**
     * Owned by root, and not under /var/lib/aipbx: that folder belongs to www-data, who could
     * swap anything in it. This runner works in here as root.
     */
    public const BASE_DIR = '/var/lib/aipbx-tasks';
    /** Scripts of running tasks. Root's alone: a task cannot plant anything for root to write through. */
    public const SCRIPT_DIR = '/run/aipbx-tasks';

    /** What no task needs: configuration with SIP passwords, recordings, the portal and its data. */
    private const HIDDEN_PATHS = [
        '/etc/asterisk', '/etc/aipbx', '/etc/letsencrypt', '/etc/ssl/aipbx', '/etc/ssl/private',
        '/etc/ai-pbx.env', '/etc/ai-pbx-migrator.env', '/etc/shadow', '/etc/gshadow',
        '/var/www', '/opt/aipbx', '/var/lib/aipbx', '/var/lib/aipbx-system', '/var/lib/asterisk',
        '/var/lib/mysql', '/var/spool/asterisk', '/var/log/asterisk', '/var/log/aipbx',
        '/run/aipbx-plugins', '/run/aipbx-ai-resolver',
    ];

    /** Null when tasks can run here, else why not (translated). */
    public static function sandboxProblem(): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_getuid') || posix_getuid() !== 0) {
            return t('scheduled_tasks.err_not_root');
        }
        if (!@exec('command -v systemd-run 2>/dev/null')) {
            return t('scheduled_tasks.err_no_systemd');
        }
        $state = (string) @exec('systemctl is-system-running 2>/dev/null');
        if (!in_array($state, ['running', 'degraded'], true)) {
            return t('scheduled_tasks.err_no_systemd');
        }
        if (posix_getpwnam(self::USER) === false) {
            return t('scheduled_tasks.err_no_user');
        }
        return null;
    }

    /**
     * @return array{ok: bool, run_id: int, exit_code: int, output: string, error?: string}
     */
    public static function run(int $taskId, string $triggeredBy = 'schedule'): array
    {
        $task = ScheduledTaskRepository::findById($taskId);
        if (!$task) {
            return ['ok' => false, 'run_id' => 0, 'exit_code' => -1, 'output' => '', 'error' => 'Task not found'];
        }
        $db = getDB();
        $lockName = 'aipbx.scheduled-task.' . $taskId;
        $gotLock = false;
        try {
            $lockStmt = $db->prepare('SELECT GET_LOCK(?, 0)');
            $lockStmt->execute([$lockName]);
            $gotLock = (int) $lockStmt->fetchColumn() === 1;
        } catch (Throwable $ignored) {
            $gotLock = false;
        }
        if (!$gotLock) {
            return ['ok' => false, 'run_id' => 0, 'exit_code' => -1, 'output' => '', 'error' => 'Task is already running'];
        }
        try {
            if (ScheduledTaskRepository::isTaskRunning($taskId)) {
                return ['ok' => false, 'run_id' => 0, 'exit_code' => -1, 'output' => '', 'error' => 'Task is already running'];
            }
            return self::runLocked($taskId, $task, $triggeredBy);
        } finally {
            try {
                $db->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
            } catch (Throwable $ignored) {
            }
        }
    }

    /**
     * @param array<string, mixed> $task
     * @return array{ok: bool, run_id: int, exit_code: int, output: string, error?: string}
     */
    private static function runLocked(int $taskId, array $task, string $triggeredBy): array
    {

        $runId = ScheduledTaskRepository::recordRunStart($taskId, $triggeredBy);
        $problem = self::sandboxProblem();
        if ($problem !== null) {
            ScheduledTaskRepository::recordRunFinish($runId, -1, '', $problem);
            self::notify($task, -1, $problem);
            return ['ok' => false, 'run_id' => $runId, 'exit_code' => -1, 'output' => '', 'error' => $problem];
        }

        $dir = self::prepareTaskDir($taskId);
        $scriptFile = $dir === null ? null : self::writeScript($task);
        if ($dir === null || $scriptFile === null) {
            $problem = 'Task folder or script could not be prepared safely';
            ScheduledTaskRepository::recordRunFinish($runId, -1, '', $problem);
            self::notify($task, -1, $problem);
            return ['ok' => false, 'run_id' => $runId, 'exit_code' => -1, 'output' => '', 'error' => $problem];
        }

        $scriptType = (string) ($task['script_type'] ?? 'shell');
        $timeoutSec = max(5, min(3600, (int) ($task['timeout_sec'] ?? 300)));
        $interpreter = self::interpreter($scriptType);

        $issuedTokenId = null;
        $exportDbUser = null;
        $envFile = null;
        $exitCode = -1;
        $output = '';

        try {
            $extraVars = [];

            $apiScopes = ScheduledTaskService::parseApiScopes($task['api_scopes'] ?? '');
            if ($apiScopes !== []) {
                $issued = ApiTokenService::issueScheduledTaskToken(
                    $taskId,
                    (string) ($task['name'] ?? 'task'),
                    $apiScopes,
                    max(60, $timeoutSec + 60)
                );
                $issuedTokenId = (int) $issued['id'];
                $extraVars['AIPBX_API_URL'] = self::localApiBaseUrl();
                $extraVars['AIPBX_API_TOKEN'] = (string) $issued['token'];
            }

            $allowedViews = ScheduledTaskService::allowedViewsForTask($task);
            if ($allowedViews !== []) {
                $grant = self::provisionExportDbUser($allowedViews);
                $exportDbUser = $grant['user'];
                $extraVars['AIPBX_EXPORT_DB_HOST'] = '127.0.0.1';
                $extraVars['AIPBX_EXPORT_DB_PORT'] = (string) $grant['port'];
                $extraVars['AIPBX_EXPORT_DB_SOCKET'] = $grant['socket'];
                $extraVars['AIPBX_EXPORT_DB_NAME'] = $grant['db'];
                $extraVars['AIPBX_EXPORT_DB_USER'] = $grant['user'];
                $extraVars['AIPBX_EXPORT_DB_PASS'] = $grant['password'];
                $extraVars['AIPBX_EXPORT_DB_VIEWS'] = implode(',', $allowedViews);
            }

            $envFile = self::prepareExternalDbEnv($task, $extraVars);
            $cmd = self::sandboxCommand($task, $runId, $dir, $scriptFile, $interpreter, 'aipbx-task-', $envFile);
            [$exitCode, $output] = self::executeWithTimeout($cmd, $dir, $timeoutSec + 10);
        } catch (Throwable $e) {
            $exitCode = -1;
            $output = '';
            $errorMessage = 'Sandbox provisioning failed: ' . $e->getMessage();
            ScheduledTaskRepository::recordRunFinish($runId, -1, '', $errorMessage);
            self::notify($task, -1, $errorMessage);
            return [
                'ok' => false,
                'run_id' => $runId,
                'exit_code' => -1,
                'output' => '',
                'error' => $errorMessage,
            ];
        } finally {
            @unlink($scriptFile);
            if ($envFile !== null) {
                @unlink($envFile);
            }
            if ($issuedTokenId !== null) {
                try {
                    ApiTokenService::revokeTokenById($issuedTokenId);
                } catch (Throwable $ignored) {
                }
            }
            if ($exportDbUser !== null) {
                self::cleanupExportDbUser($exportDbUser);
            }
        }

        $errorMessage = ($exitCode !== 0) ? ('Process exited with code ' . $exitCode) : null;
        if ($exitCode === 124 || $exitCode === 137 || $exitCode === 143) {
            $errorMessage = 'Task timed out after ' . $timeoutSec . ' seconds';
        }
        ScheduledTaskRepository::recordRunFinish($runId, $exitCode, $output, $errorMessage);
        self::notify($task, $exitCode, $output !== '' ? $output : (string) $errorMessage);

        return [
            'ok' => $exitCode === 0,
            'run_id' => $runId,
            'exit_code' => $exitCode,
            'output' => $output,
            'error' => $errorMessage ?? '',
        ];
    }

    /**
     * The task's own folder: the only writable place, owned by aipbx-task. Root works on it only
     * after checking what it is; the parent is root's, so it cannot be swapped afterwards.
     */
    private static function prepareTaskDir(int $taskId): ?string
    {
        $base = self::BASE_DIR;
        if (!is_dir($base) && !@mkdir($base, 0755, true)) {
            return null;
        }
        clearstatcache();
        $baseStat = @lstat($base);
        if ($baseStat === false || is_link($base) || $baseStat['uid'] !== 0 || ($baseStat['mode'] & 0022) !== 0) {
            return null;
        }
        $dir = $base . '/' . $taskId;
        if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
            return null;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0750)) {
            return null;
        }
        return (@chown($dir, self::USER) && @chgrp($dir, self::USER) && @chmod($dir, 0750)) ? $dir : null;
    }

    /**
     * The script, outside the folder the task can write to, under a name other tasks cannot guess.
     * Root-owned and read-only; the directory cannot be listed.
     *
     * @param array<string, mixed> $task
     */
    private static function writeScript(array $task): ?string
    {
        $dir = self::SCRIPT_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0711, true)) {
            return null;
        }
        clearstatcache();
        $stat = @lstat($dir);
        if ($stat === false || is_link($dir) || $stat['uid'] !== 0 || ($stat['mode'] & 0777) !== 0711) {
            return null;
        }
        $ext = match ((string) ($task['script_type'] ?? 'shell')) {
            'php' => 'php',
            'python' => 'py',
            default => 'sh',
        };
        $file = $dir . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        if (file_put_contents($file, (string) ($task['script_content'] ?? '')) === false) {
            return null;
        }
        @chmod($file, 0444);
        return $file;
    }

    /** Folders of deleted tasks: the portal may not touch them, so the root dispatcher removes them. */
    public static function removeDeletedTaskFolders(): void
    {
        if (!function_exists('posix_getuid') || posix_getuid() !== 0) {
            return;
        }
        $known = array_map('intval', array_column(ScheduledTaskRepository::findAll('id ASC'), 'id'));
        foreach (glob(self::BASE_DIR . '/*', GLOB_NOSORT) ?: [] as $path) {
            $name = basename($path);
            if (ctype_digit($name) && !in_array((int) $name, $known, true) && !is_link($path) && is_dir($path)) {
                exec('rm -rf --one-file-system -- ' . escapeshellarg($path));
            }
        }
    }

    /** The program that runs a script of this type (also for AGI scripts). */
    public static function interpreter(string $scriptType): string
    {
        return match ($scriptType) {
            'php' => '/usr/bin/php',
            'python' => '/usr/bin/python3',
            default => '/bin/bash',
        };
    }

    public static function localApiBaseUrl(): string
    {
        $configured = function_exists('portalEnv') ? (string) portalEnv('AIPBX_LOCAL_API_URL', '') : '';
        return $configured !== '' ? rtrim($configured, '/') : 'http://127.0.0.1/api/v1';
    }

    /**
     * Builds exact CREATE USER / GRANT SELECT SQL statements for an ephemeral export account.
     *
     * @param list<string> $views
     * @return list<string>
     */
    public static function buildExportGrantStatements(string $dbName, string $username, string $password, array $views, PDO $pdo): array
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName)) {
            throw new InvalidArgumentException('Invalid database name for export grant');
        }
        if (!preg_match('/^aipbx_exp_[0-9a-f]{10}$/', $username)) {
            throw new InvalidArgumentException('Invalid ephemeral export DB username');
        }

        $cleanViews = [];
        foreach ($views as $view) {
            $v = trim((string) $view);
            if (!in_array($v, ScheduledTaskService::ALL_EXPORT_VIEWS, true)) {
                throw new InvalidArgumentException('Disallowed export view requested: ' . $v);
            }
            $cleanViews[$v] = true;
        }
        if ($cleanViews === []) {
            throw new InvalidArgumentException('At least one export view must be granted');
        }

        $uSql = $pdo->quote($username);
        $pSql = $pdo->quote($password);
        $stmts = [
            "CREATE USER {$uSql}@'localhost' IDENTIFIED BY {$pSql} WITH MAX_USER_CONNECTIONS 5",
            "CREATE USER {$uSql}@'127.0.0.1' IDENTIFIED BY {$pSql} WITH MAX_USER_CONNECTIONS 5",
        ];
        foreach (array_keys($cleanViews) as $view) {
            $stmts[] = "GRANT SELECT ON `{$dbName}`.`{$view}` TO {$uSql}@'localhost'";
            $stmts[] = "GRANT SELECT ON `{$dbName}`.`{$view}` TO {$uSql}@'127.0.0.1'";
        }
        return $stmts;
    }

    /**
     * @return list<string>
     */
    public static function buildExportDropStatements(string $username, PDO $pdo): array
    {
        if (!preg_match('/^aipbx_exp_[0-9a-f]{10}$/', $username)) {
            return [];
        }
        $uSql = $pdo->quote($username);
        return [
            "DROP USER IF EXISTS {$uSql}@'localhost'",
            "DROP USER IF EXISTS {$uSql}@'127.0.0.1'",
        ];
    }

    private static function exportAdminPdo(): PDO
    {
        $dbName = defined('DB_NAME') ? (string) DB_NAME : 'asterisk';
        foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/var/lib/mysql/mysql.sock'] as $sock) {
            if (file_exists($sock)) {
                try {
                    return new PDO(
                        'mysql:unix_socket=' . $sock . ';dbname=' . $dbName . ';charset=utf8mb4',
                        'root',
                        '',
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                    );
                } catch (Throwable $ignored) {
                }
            }
        }
        return getDB();
    }

    private static function detectMysqlSocket(): string
    {
        foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/var/lib/mysql/mysql.sock'] as $sock) {
            if (file_exists($sock)) {
                return $sock;
            }
        }
        return '/run/mysqld/mysqld.sock';
    }

    /**
     * @param list<string> $allowedViews
     * @return array{user: string, password: string, db: string, socket: string, port: int}
     */
    private static function provisionExportDbUser(array $allowedViews): array
    {
        $pdo = self::exportAdminPdo();
        $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: (defined('DB_NAME') ? DB_NAME : 'asterisk'));
        $username = 'aipbx_exp_' . bin2hex(random_bytes(5));
        $password = bin2hex(random_bytes(24));

        $statements = self::buildExportGrantStatements($dbName, $username, $password, $allowedViews, $pdo);
        try {
            foreach ($statements as $sql) {
                $pdo->exec($sql);
            }
        } catch (Throwable $e) {
            foreach (self::buildExportDropStatements($username, $pdo) as $drop) {
                try {
                    $pdo->exec($drop);
                } catch (Throwable $ignored) {
                }
            }
            throw $e;
        }

        $port = defined('DB_PORT') ? (int) DB_PORT : 3306;
        return [
            'user' => $username,
            'password' => $password,
            'db' => $dbName,
            'socket' => self::detectMysqlSocket(),
            'port' => $port > 0 ? $port : 3306,
        ];
    }

    private static function cleanupExportDbUser(string $username): void
    {
        try {
            $pdo = self::exportAdminPdo();
            foreach (self::buildExportDropStatements($username, $pdo) as $sql) {
                $pdo->exec($sql);
            }
        } catch (Throwable $e) {
            error_log('[ScheduledTaskRunner] Failed to drop ephemeral export DB user ' . $username . ': ' . $e->getMessage());
        }
    }

    /**
     * Reaps stale ephemeral `aipbx_exp_*` MariaDB export accounts left over from
     * crashed runs whenever no scheduled tasks are actively executing.
     */
    public static function cleanupStaleExportDbUsers(?PDO $pdo = null, ?callable $hasRunningTasks = null): int
    {
        try {
            if ($hasRunningTasks !== null) {
                if ((bool) $hasRunningTasks()) {
                    return 0;
                }
            } else {
                $runningCount = (int) getDB()->query(
                    "SELECT COUNT(*) FROM pbx_scheduled_task_runs r
                     LEFT JOIN pbx_scheduled_tasks t ON t.id = r.task_id
                     WHERE r.status = 'running'
                       AND r.started_at > NOW() - INTERVAL (COALESCE(t.timeout_sec, 300) + 120) SECOND"
                )->fetchColumn();
                if ($runningCount > 0) {
                    return 0;
                }
            }

            $adminPdo = $pdo ?? self::exportAdminPdo();
            $stmt = $adminPdo->query("SELECT DISTINCT User FROM mysql.user WHERE User LIKE 'aipbx\\_exp\\_%'");
            if (!$stmt) {
                return 0;
            }

            $dropped = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $user) {
                $username = (string) $user;
                if (!preg_match('/^aipbx_exp_[0-9a-f]{10}$/', $username)) {
                    continue;
                }
                foreach (self::buildExportDropStatements($username, $adminPdo) as $dropSql) {
                    $adminPdo->exec($dropSql);
                }
                $dropped++;
            }
            return $dropped;
        } catch (Throwable $e) {
            error_log('[ScheduledTaskRunner] Failed to clean up stale export DB users: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Writes an 0400 systemd EnvironmentFile with decrypted custom env_vars, linked external DB
     * credentials, and runner-injected scoped API/export-DB variables (`$extraVars`).
     *
     * @param array<string, mixed> $task
     * @param array<string, string> $extraVars
     */
    public static function prepareExternalDbEnv(array $task, array $extraVars = []): ?string
    {
        require_once __DIR__ . '/ScheduledTaskService.php';
        $vars = ScheduledTaskService::decodeEnvVars(isset($task['env_vars']) ? (string) $task['env_vars'] : null, false);

        $dbId = (int) ($task['external_db_id'] ?? 0);
        if ($dbId > 0) {
            require_once __DIR__ . '/../repositories/ExternalDbRepository.php';
            require_once __DIR__ . '/../secret_box.php';
            $conn = ExternalDbRepository::findById($dbId);
            if ($conn && !empty($conn['is_active'])) {
                $password = !empty($conn['password_encrypted']) ? SecretBox::decrypt((string) $conn['password_encrypted']) : '';
                $vars['AIPBX_DB_DRIVER'] = (string) ($conn['driver'] ?? 'mysql');
                $vars['AIPBX_DB_HOST'] = (string) ($conn['host'] ?? '');
                $vars['AIPBX_DB_PORT'] = (string) ((int) ($conn['port'] ?? 3306));
                $vars['AIPBX_DB_NAME'] = (string) ($conn['database_name'] ?? '');
                $vars['AIPBX_DB_USER'] = (string) ($conn['username'] ?? '');
                $vars['AIPBX_DB_PASS'] = $password;
            }
        }

        // System-provisioned API / export DB variables are written last so user env cannot override them.
        foreach ($extraVars as $k => $v) {
            $key = (string) $k;
            if (preg_match('/^[A-Z_][A-Z0-9_]{0,63}$/', $key)) {
                $vars[$key] = (string) $v;
            }
        }

        if ($vars === []) {
            return null;
        }
        $lines = [];
        foreach ($vars as $k => $v) {
            $clean = str_replace(["\r", "\n", "\0"], '', (string) $v);
            $quoted = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $clean) . '"';
            $lines[] = $k . '=' . $quoted;
        }
        $dir = self::SCRIPT_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0711, true)) {
            return null;
        }
        clearstatcache();
        $stat = @lstat($dir);
        if ($stat === false || is_link($dir) || (function_exists('posix_getuid') && posix_getuid() === 0 && $stat['uid'] !== 0)) {
            return null;
        }
        $file = $dir . '/' . bin2hex(random_bytes(16)) . '.env';
        $oldUmask = umask(0077);
        try {
            $fh = @fopen($file, 'xb');
            if ($fh === false) {
                return null;
            }
            $payload = implode("\n", $lines) . "\n";
            $written = fwrite($fh, $payload);
            fclose($fh);
            if ($written !== strlen($payload)) {
                @unlink($file);
                return null;
            }
            @chmod($file, 0400);
        } finally {
            umask($oldUmask);
        }
        return $file;
    }

    /**
     * The systemd-run command line of one run (pure, so the sandbox is tested).
     * AGI scripts use it too, with their own unit name prefix.
     */
    public static function sandboxCommand(array $task, int $runId, string $dir, string $scriptFile, string $interpreter, string $unitPrefix = 'aipbx-task-', ?string $envFile = null): string
    {
        $timeoutSec = max(5, min(3600, (int) ($task['timeout_sec'] ?? 300)));
        $memoryMb = max(32, min(4096, (int) ($task['memory_limit_mb'] ?? 256)));
        $cpuPct = max(5, min(100, (int) ($task['cpu_limit_pct'] ?? 50)));
        $props = [
            'ProtectSystem=strict', 'TemporaryFileSystem=' . self::BASE_DIR, 'BindPaths=' . $dir,
            'ReadWritePaths=' . $dir, 'ProtectHome=yes', 'PrivateTmp=yes', 'ProtectProc=invisible',
            'PrivateDevices=yes', 'NoNewPrivileges=yes', 'RestrictSUIDSGID=yes', 'ProtectKernelTunables=yes',
            'ProtectKernelModules=yes', 'ProtectControlGroups=yes', 'LockPersonality=yes',
            'CapabilityBoundingSet=', 'AmbientCapabilities=', 'RestrictNamespaces=yes',
            'ProtectKernelLogs=yes', 'ProtectClock=yes', 'ProtectHostname=yes',
            'SystemCallArchitectures=native', 'UMask=0077',
            'MemoryMax=' . $memoryMb . 'M', 'CPUQuota=' . $cpuPct . '%', 'RuntimeMaxSec=' . $timeoutSec,
        ];
        foreach (self::HIDDEN_PATHS as $path) {
            $props[] = 'InaccessiblePaths=-' . $path;
        }
        // When network_access=0 and api_scopes are configured, deny all external/LAN IPs
        // while keeping loopback reachable so the task can call http://127.0.0.1/api/v1.
        // Without api_scopes, enforce a dedicated network namespace (PrivateNetwork=yes).
        if (empty($task['network_access'])) {
            require_once __DIR__ . '/ScheduledTaskService.php';
            $apiScopes = ScheduledTaskService::parseApiScopes($task['api_scopes'] ?? '');
            if ($apiScopes !== []) {
                $props[] = 'IPAddressDeny=any';
                $props[] = 'IPAddressAllow=localhost';
            } else {
                $props[] = 'PrivateNetwork=yes';
            }
        }
        if ($envFile !== null && $envFile !== '') {
            $props[] = 'EnvironmentFile=' . $envFile;
        }
        $cmd = 'systemd-run --wait --pipe --collect --quiet --unit=' . escapeshellarg($unitPrefix . (int) $task['id'] . '-' . $runId)
            . ' --uid=' . self::USER . ' --gid=' . self::USER . ' --working-directory=' . escapeshellarg($dir);
        foreach ($props as $p) {
            $cmd .= ' --property=' . escapeshellarg($p);
        }
        return $cmd . ' ' . escapeshellarg($interpreter) . ' ' . escapeshellarg($scriptFile);
    }

    /** A failed run is an alert in the bell (and the health "Other alerts" mail); a good one ends it. */
    private static function notify(array $task, int $exitCode, string $detail): void
    {
        $key = 'scheduled_task_' . (int) $task['id'];
        if ($exitCode === 0) {
            NoticeService::resolve($key);
            return;
        }
        NoticeService::raise($key, 'fail', sprintf(t('scheduled_tasks.alert_failed'), (string) $task['name']),
            mb_substr($detail, 0, 300), '/scheduled-tasks');
    }

    /**
     * Executes command with a strict timeout and captures up to 64 KB of output.
     *
     * @return array{0: int, 1: string} [exitCode, output]
     */
    public static function executeWithTimeout(string $command, string $cwd, int $timeoutSec): array
    {
        $descriptors = [
            0 => ['pipe', 'r'], // stdin
            1 => ['pipe', 'w'], // stdout
            2 => ['pipe', 'w'], // stderr
        ];

        // Wrap with timeout command if available
        $fullCmd = 'timeout ' . (int)$timeoutSec . ' ' . $command;

        $process = proc_open($fullCmd, $descriptors, $pipes, $cwd);
        if (!is_resource($process)) {
            return [-1, 'Failed to spawn process'];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $startTime = time();

        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;

            $status = proc_get_status($process);
            $changed = stream_select($read, $write, $except, 0, 100000); // 100ms

            if ($changed > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk !== false && $chunk !== '') {
                        $output .= $chunk;
                        if (strlen($output) > 65536) {
                            $output = substr($output, -65536);
                        }
                    }
                }
            }

            if (!$status['running']) {
                break;
            }

            if (time() - $startTime > ($timeoutSec + 2)) {
                // Force kill if timeout binary didn't terminate it
                proc_terminate($process, 9);
                $exitCode = 124;
                break;
            }
        }

        // What the process wrote just before it exited.
        foreach ([$pipes[1], $pipes[2]] as $stream) {
            $rest = stream_get_contents($stream);
            if (is_string($rest) && $rest !== '') {
                $output = substr($output . $rest, -65536);
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $procExit = proc_close($process);
        $exitCode = ($status['running'] ? 124 : ($status['exitcode'] !== -1 ? $status['exitcode'] : $procExit));

        return [$exitCode, $output];
    }
}
