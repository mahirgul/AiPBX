<?php

declare(strict_types=1);

require_once __DIR__ . '/../secret_box.php';

/**
 * Service for Scheduled Tasks management and execution (Roadmap 2.1).
 */
class ScheduledTaskService
{
    public const SETTING_KEY = 'scheduled_tasks_enabled';
    public const ENV_MASK = '********';
    private const RESERVED_ENV_KEYS = ['PATH', 'HOME', 'USER', 'SHELL', 'IFS', 'LD_PRELOAD', 'LD_LIBRARY_PATH'];

    public static function isEnabled(): bool
    {
        $db = getDB();
        $stmt = $db->prepare('SELECT setting_value FROM sys_settings WHERE setting_key = ?');
        $stmt->execute([self::SETTING_KEY]);
        $val = $stmt->fetchColumn();
        return $val === '1' || $val === 'true' || $val === 'on';
    }

    public static function setEnabled(bool $enabled): void
    {
        $db = getDB();
        $stmt = $db->prepare(
            'INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute([self::SETTING_KEY, $enabled ? '1' : '0']);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{ok: bool, id?: int, errors: array<string, string>}
     */
    public static function saveTask(array $data, ?int $userId = null): array
    {
        $errors = [];
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' || strlen($name) > 100) {
            $errors['name'] = t('scheduled_tasks.err_name');
        }

        $cronExpr = trim((string)($data['cron_expression'] ?? '0 3 * * *'));
        if (!CronScheduleHelper::isValid($cronExpr)) {
            $errors['cron_expression'] = t('scheduled_tasks.err_cron');
        }

        $scriptType = (string)($data['script_type'] ?? 'shell');
        if (!in_array($scriptType, ['shell', 'php', 'python'], true)) {
            $errors['script_type'] = t('scheduled_tasks.err_type');
        }

        $scriptContent = trim((string)($data['script_content'] ?? ''));
        if ($scriptContent === '') {
            $errors['script_content'] = t('scheduled_tasks.err_script');
        }

        $timeout = (int)($data['timeout_sec'] ?? 300);
        if ($timeout < 5 || $timeout > 3600) {
            $errors['timeout_sec'] = t('scheduled_tasks.err_timeout');
        }

        $memory = (int)($data['memory_limit_mb'] ?? 256);
        if ($memory < 32 || $memory > 4096) {
            $errors['memory_limit_mb'] = t('scheduled_tasks.err_memory');
        }

        $cpu = (int)($data['cpu_limit_pct'] ?? 50);
        if ($cpu < 5 || $cpu > 100) {
            $errors['cpu_limit_pct'] = t('scheduled_tasks.err_cpu');
        }

        $externalDbId = !empty($data['external_db_id']) ? (int)$data['external_db_id'] : null;
        if ($externalDbId !== null) {
            require_once __DIR__ . '/../repositories/ExternalDbRepository.php';
            if (!ExternalDbRepository::findById($externalDbId)) {
                $errors['external_db_id'] = t('scheduled_tasks.err_external_db');
            }
        }

        if (!empty($errors)) {
            return ['ok' => false, 'errors' => $errors];
        }

        $db = getDB();
        $id = !empty($data['id']) ? (int)$data['id'] : null;
        $existing = $id !== null ? ScheduledTaskRepository::findById($id) : null;
        if ($id !== null && !$existing) {
            return ['ok' => false, 'errors' => ['id' => t('scheduled_tasks.err_not_found')]];
        }
        $isActive = !empty($data['is_active']) ? 1 : 0;
        $networkAccess = !empty($data['network_access']) ? 1 : 0;
        $allowPersonal = !empty($data['allow_personal_data']) ? 1 : 0;
        $description = trim((string)($data['description'] ?? ''));
        $envVars = self::encodeEnvVars($data['env_vars'] ?? '', is_array($existing) ? (string)($existing['env_vars'] ?? '') : null);
        $dataScopes = is_array($data['data_scopes'] ?? null) ? json_encode($data['data_scopes']) : (string)($data['data_scopes'] ?? '');
        $apiScopes = is_array($data['api_scopes'] ?? null) ? json_encode($data['api_scopes']) : (string)($data['api_scopes'] ?? '');

        if ($id !== null) {
            $stmt = $db->prepare(
                'UPDATE pbx_scheduled_tasks
                 SET name = ?, description = ?, is_active = ?, cron_expression = ?, script_type = ?,
                     script_content = ?, timeout_sec = ?, memory_limit_mb = ?, cpu_limit_pct = ?,
                     network_access = ?, external_db_id = ?, env_vars = ?, data_scopes = ?, allow_personal_data = ?,
                     api_scopes = ?, updated_at = NOW()
                 WHERE id = ?'
            );
            $stmt->execute([
                $name, $description, $isActive, $cronExpr, $scriptType,
                $scriptContent, $timeout, $memory, $cpu,
                $networkAccess, $externalDbId, $envVars, $dataScopes, $allowPersonal,
                $apiScopes, $id
            ]);

            // If script content changed, record a new version
            if ($existing['script_content'] !== $scriptContent) {
                ScheduledTaskRepository::recordVersion($id, $scriptContent, $userId);
            }

            return ['ok' => true, 'id' => $id, 'errors' => []];
        }

        $stmt = $db->prepare(
            'INSERT INTO pbx_scheduled_tasks
             (name, description, is_active, cron_expression, script_type, script_content,
              timeout_sec, memory_limit_mb, cpu_limit_pct, network_access, external_db_id, env_vars,
              data_scopes, allow_personal_data, api_scopes, created_at, updated_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?)'
        );
        $stmt->execute([
            $name, $description, $isActive, $cronExpr, $scriptType, $scriptContent,
            $timeout, $memory, $cpu, $networkAccess, $externalDbId, $envVars,
            $dataScopes, $allowPersonal, $apiScopes, $userId
        ]);
        $newId = (int)$db->lastInsertId();

        // Initial version
        ScheduledTaskRepository::recordVersion($newId, $scriptContent, $userId);

        return ['ok' => true, 'id' => $newId, 'errors' => []];
    }

    public static function deleteTask(int $taskId): bool
    {
        $db = getDB();
        $db->prepare('DELETE FROM pbx_scheduled_task_versions WHERE task_id = ?')->execute([$taskId]);
        $db->prepare('DELETE FROM pbx_scheduled_task_runs WHERE task_id = ?')->execute([$taskId]);
        $stmt = $db->prepare('DELETE FROM pbx_scheduled_tasks WHERE id = ?');
        $stmt->execute([$taskId]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            require_once __DIR__ . '/NoticeService.php';
            NoticeService::resolve('scheduled_task_' . $taskId);
            // Its folder is root's to remove: ScheduledTaskRunner::removeDeletedTaskFolders().
        }
        return $deleted;
    }

    public static function toggleTask(int $taskId, bool $isActive): bool
    {
        $db = getDB();
        $stmt = $db->prepare('UPDATE pbx_scheduled_tasks SET is_active = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$isActive ? 1 : 0, $taskId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getTaskDetails(int $taskId): ?array
    {
        $task = ScheduledTaskRepository::findById($taskId);
        if (!$task) {
            return null;
        }

        $task['runs'] = ScheduledTaskRepository::getRunsForTask($taskId, 20);
        $task['versions'] = ScheduledTaskRepository::getVersions($taskId);
        $task['next_runs'] = CronScheduleHelper::getNextRuns((string)$task['cron_expression'], 5);
        $task['is_running'] = ScheduledTaskRepository::isTaskRunning($taskId);
        $task['env_vars'] = self::formatMaskedEnvLines(isset($task['env_vars']) ? (string)$task['env_vars'] : null);

        return $task;
    }

    /**
     * Parses KEY=VALUE lines or an associative array and encrypts every value with SecretBox.
     * Existing encrypted values are preserved when the submitted value matches ENV_MASK.
     */
    public static function encodeEnvVars(mixed $input, ?string $existingJson = null): string
    {
        $pairs = [];
        if (is_array($input)) {
            foreach ($input as $k => $v) {
                $pairs[(string)$k] = (string)$v;
            }
        } else {
            $text = str_replace(["\r\n", "\r"], "\n", (string)$input);
            foreach (explode("\n", $text) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $trimmed, 2);
                $pairs[trim($k)] = $v;
            }
        }
        if ($pairs === []) {
            return '';
        }

        $prevRaw = [];
        if ($existingJson !== null && $existingJson !== '') {
            $decoded = json_decode($existingJson, true);
            if (is_array($decoded)) {
                $prevRaw = $decoded;
            }
        }

        $out = [];
        foreach ($pairs as $key => $val) {
            if (!preg_match('/^[A-Z_][A-Z0-9_]{0,63}$/', $key)) {
                continue;
            }
            if (in_array($key, self::RESERVED_ENV_KEYS, true) || str_starts_with($key, 'AIPBX_DB_')) {
                continue;
            }
            $cleanVal = str_replace(["\r", "\n", "\0"], '', $val);
            if ($cleanVal === self::ENV_MASK && isset($prevRaw[$key]) && is_string($prevRaw[$key])) {
                $out[$key] = $prevRaw[$key];
                continue;
            }
            $out[$key] = SecretBox::encrypt($cleanVal);
        }

        return $out === [] ? '' : (string)json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Decodes stored environment variables (masked for UI/API or decrypted for the sandbox runner).
     *
     * @return array<string, string>
     */
    public static function decodeEnvVars(?string $raw, bool $maskSecrets = true): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $val) {
            $k = (string)$key;
            if (!preg_match('/^[A-Z_][A-Z0-9_]{0,63}$/', $k) || in_array($k, self::RESERVED_ENV_KEYS, true)) {
                continue;
            }
            if ($maskSecrets) {
                $out[$k] = self::ENV_MASK;
            } else {
                $out[$k] = SecretBox::decrypt((string)$val);
            }
        }
        return $out;
    }

    public static function formatMaskedEnvLines(?string $raw): string
    {
        $lines = [];
        foreach (self::decodeEnvVars($raw, true) as $k => $masked) {
            $lines[] = $k . '=' . $masked;
        }
        return implode("\n", $lines);
    }
}
