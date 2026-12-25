<?php

declare(strict_types=1);

require_once __DIR__ . '/../secret_box.php';
require_once __DIR__ . '/ApiTokenService.php';

/**
 * Service for Scheduled Tasks management and execution (Roadmap 2.1).
 */
class ScheduledTaskService
{
    public const SETTING_KEY = 'scheduled_tasks_enabled';
    public const ENV_MASK = '********';
    private const RESERVED_ENV_KEYS = ['PATH', 'HOME', 'USER', 'SHELL', 'IFS', 'LD_PRELOAD', 'LD_LIBRARY_PATH'];
    private const RESERVED_ENV_PREFIXES = ['AIPBX_DB_', 'AIPBX_API_', 'AIPBX_EXPORT_'];

    public const DATA_SCOPES = [
        'cdrs' => [
            'label_key' => 'scheduled_tasks.scope_cdrs',
            'view' => 'v_export_cdrs',
            'pii_view' => 'v_export_cdrs_pii',
        ],
        'queue_logs' => [
            'label_key' => 'scheduled_tasks.scope_queue_logs',
            'view' => 'v_export_queue_logs',
            'pii_view' => null,
        ],
        'extensions' => [
            'label_key' => 'scheduled_tasks.scope_extensions',
            'view' => 'v_export_extensions',
            'pii_view' => 'v_export_extensions_pii',
        ],
        'faxes' => [
            'label_key' => 'scheduled_tasks.scope_faxes',
            'view' => 'v_export_faxes',
            'pii_view' => null,
        ],
        'voicemail' => [
            'label_key' => 'scheduled_tasks.scope_voicemail',
            'view' => 'v_export_voicemail',
            'pii_view' => null,
        ],
        'phonebook' => [
            'label_key' => 'scheduled_tasks.scope_phonebook',
            'view' => null,
            'pii_view' => 'v_export_phonebook_pii',
        ],
    ];

    public const ALL_EXPORT_VIEWS = [
        'v_export_cdrs',
        'v_export_cdrs_pii',
        'v_export_queue_logs',
        'v_export_extensions',
        'v_export_extensions_pii',
        'v_export_faxes',
        'v_export_voicemail',
        'v_export_phonebook_pii',
    ];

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
        resetSystemSettingsCache();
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

        $allowPersonal = !empty($data['allow_personal_data']) ? 1 : 0;
        $rawDataScopes = self::parseRawScopeList($data['data_scopes'] ?? []);
        $unknownDataScopes = array_diff($rawDataScopes, array_keys(self::DATA_SCOPES));
        if ($unknownDataScopes !== []) {
            $errors['data_scopes'] = t('scheduled_tasks.err_data_scopes');
        } elseif (in_array('phonebook', $rawDataScopes, true) && $allowPersonal === 0) {
            $errors['data_scopes'] = t('scheduled_tasks.err_phonebook_requires_pii');
        }

        $rawApiScopes = self::parseRawScopeList($data['api_scopes'] ?? []);
        $unknownApiScopes = array_diff($rawApiScopes, ApiTokenService::TASK_ALLOWED_SCOPES);
        if ($unknownApiScopes !== []) {
            $errors['api_scopes'] = t('scheduled_tasks.err_api_scopes');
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
        $description = trim((string)($data['description'] ?? ''));
        $envVars = self::encodeEnvVars($data['env_vars'] ?? '', is_array($existing) ? (string)($existing['env_vars'] ?? '') : null);
        $dataScopes = (string)json_encode($rawDataScopes, JSON_UNESCAPED_SLASHES);
        $apiScopes = (string)json_encode($rawApiScopes, JSON_UNESCAPED_SLASHES);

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
        $task['data_scopes_list'] = self::parseDataScopes($task['data_scopes'] ?? '');
        $task['api_scopes_list'] = self::parseApiScopes($task['api_scopes'] ?? '');

        return $task;
    }

    /**
     * Parses validated data_scopes from JSON, array, or comma-separated string.
     *
     * @return list<string>
     */
    public static function parseDataScopes(mixed $raw): array
    {
        return array_values(array_intersect(array_keys(self::DATA_SCOPES), self::parseRawScopeList($raw)));
    }

    /**
     * Parses validated api_scopes from JSON, array, or comma-separated string.
     *
     * @return list<string>
     */
    public static function parseApiScopes(mixed $raw): array
    {
        return array_values(array_intersect(ApiTokenService::TASK_ALLOWED_SCOPES, self::parseRawScopeList($raw)));
    }

    /**
     * Returns the exact list of v_export_* SQL views permitted for a scheduled task.
     *
     * @return list<string>
     */
    public static function allowedViewsForTask(array $task): array
    {
        $scopes = self::parseDataScopes($task['data_scopes'] ?? '');
        $allowPii = !empty($task['allow_personal_data']);
        $views = [];

        foreach ($scopes as $scope) {
            $def = self::DATA_SCOPES[$scope] ?? null;
            if (!is_array($def)) {
                continue;
            }
            if (!empty($def['view'])) {
                $views[] = (string)$def['view'];
            }
            if ($allowPii && !empty($def['pii_view'])) {
                $views[] = (string)$def['pii_view'];
            }
        }

        return array_values(array_unique($views));
    }

    /**
     * @return list<string>
     */
    private static function parseRawScopeList(mixed $raw): array
    {
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return [];
            }
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                $items = is_array($decoded) ? $decoded : [];
            } else {
                $items = explode(',', $trimmed);
            }
        } else {
            return [];
        }

        $clean = [];
        foreach ($items as $item) {
            $val = trim((string)$item);
            if ($val !== '') {
                $clean[$val] = true;
            }
        }
        return array_keys($clean);
    }

    private static function isReservedEnvKey(string $key): bool
    {
        if (in_array($key, self::RESERVED_ENV_KEYS, true)) {
            return true;
        }
        foreach (self::RESERVED_ENV_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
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
            if (self::isReservedEnvKey($key)) {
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
            if (!preg_match('/^[A-Z_][A-Z0-9_]{0,63}$/', $k) || self::isReservedEnvKey($k)) {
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
