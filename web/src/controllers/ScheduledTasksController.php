<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/ScheduledTaskService.php';
require_once __DIR__ . '/../services/ApiTokenService.php';
require_once __DIR__ . '/../services/ScheduledTaskRunner.php';
require_once __DIR__ . '/../services/CronScheduleHelper.php';
require_once __DIR__ . '/../repositories/ScheduledTaskRepository.php';
require_once __DIR__ . '/../repositories/ExternalDbRepository.php';

/**
 * Controller for /scheduled-tasks (Roadmap 2.1).
 * Administrators only. Sandboxed shell, PHP, and Python scripts on a cron schedule.
 */
class ScheduledTasksController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        if (static::isPost()) {
            if (!static::verifyCsrf()) {
                if (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
                    static::json(['ok' => false, 'error' => t('common.invalid_csrf')]);
                }
                static::renderPage('scheduled_tasks/index', self::getViewData(), [
                    'title' => t('scheduled_tasks.page_title'),
                    'error' => t('common.invalid_csrf'),
                ]);
                return;
            }

            $action = (string)($_POST['action'] ?? '');

            $uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

            if ($action === 'toggle_enable') {
                $enabled = !empty($_POST['enabled']);
                ScheduledTaskService::setEnabled($enabled);
                writeAuditLog('scheduled_tasks', 'settings', 0, 'Scheduled tasks: ' . ($enabled ? 'on' : 'off'), 'update', $uid);
                static::redirect('/scheduled-tasks');
            }

            if ($action === 'save_task') {
                $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
                $res = ScheduledTaskService::saveTask($_POST, $userId);
                if ($res['ok']) {
                    writeAuditLog('scheduled_tasks', 'task', $res['id'], mb_substr((string) ($_POST['name'] ?? ''), 0, 100),
                        empty($_POST['id']) ? 'create' : 'update', $uid);
                    static::notifySuccess(t('scheduled_tasks.saved_successfully'));
                    static::redirect('/scheduled-tasks');
                } else {
                    $errMsg = implode(', ', $res['errors']);
                    static::renderPage('scheduled_tasks/index', self::getViewData(), [
                        'title' => t('scheduled_tasks.page_title'),
                        'error' => $errMsg,
                    ]);
                    return;
                }
            }

            if ($action === 'delete_task') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0) {
                    $name = (string) (ScheduledTaskRepository::findById($id)['name'] ?? "#{$id}");
                    ScheduledTaskService::deleteTask($id);
                    writeAuditLog('scheduled_tasks', 'task', $id, $name, 'delete', $uid);
                    static::notifySuccess(t('scheduled_tasks.deleted_successfully'));
                }
                static::redirect('/scheduled-tasks');
            }

            if ($action === 'toggle_task') {
                $id = (int)($_POST['id'] ?? 0);
                $isActive = !empty($_POST['is_active']);
                if ($id > 0) {
                    ScheduledTaskService::toggleTask($id, $isActive);
                    writeAuditLog('scheduled_tasks', 'task', $id, 'Task ' . ($isActive ? 'on' : 'off'), 'update', $uid);
                }
                static::redirect('/scheduled-tasks');
            }

            if (isset($_POST['toggle_status']) && isset($_POST['task_id'])) {
                $id = (int)$_POST['task_id'];
                if ($id > 0) {
                    $existing = ScheduledTaskRepository::findById($id);
                    if ($existing) {
                        $nextActive = empty($existing['is_active']);
                        ScheduledTaskService::toggleTask($id, $nextActive);
                        writeAuditLog('scheduled_tasks', 'task', $id, 'Task ' . ($nextActive ? 'on' : 'off'), 'update', $uid);
                        static::notifySuccess(t('common.status_updated', 'Status updated.'));
                    }
                }
                static::redirect('/scheduled-tasks');
            }

            if ($action === 'run_now') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    static::json(['ok' => false, 'error' => 'Invalid task ID']);
                }
                // The portal (www-data) never runs a task itself: the root
                // dispatcher starts it in the sandbox within a minute.
                if (!ScheduledTaskService::isEnabled()) {
                    static::json(['ok' => false, 'error' => t('scheduled_tasks.err_disabled')]);
                }
                if (!ScheduledTaskRepository::requestRun($id)) {
                    static::json(['ok' => false, 'error' => t('scheduled_tasks.err_not_found')]);
                }
                writeAuditLog('scheduled_tasks', 'task', $id, 'Run now requested', 'update', $uid);
                static::json(['ok' => true, 'queued' => true, 'message' => t('scheduled_tasks.run_queued')]);
            }

            if ($action === 'get_details') {
                $id = (int)($_POST['id'] ?? 0);
                $details = ScheduledTaskService::getTaskDetails($id);
                static::json(['ok' => $details !== null, 'task' => $details]);
            }
        }

        static::renderPage('scheduled_tasks/index', self::getViewData(), [
            'title' => t('scheduled_tasks.page_title'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getViewData(): array
    {
        $tasks = ScheduledTaskRepository::findAll('name ASC');
        foreach ($tasks as &$task) {
            $cronExpr = (string)($task['cron_expression'] ?? '0 3 * * *');
            $task['next_runs'] = CronScheduleHelper::getNextRuns($cronExpr, 5);
            $task['is_running'] = ScheduledTaskRepository::isTaskRunning((int)$task['id']);
            $task['env_vars'] = ScheduledTaskService::formatMaskedEnvLines(isset($task['env_vars']) ? (string)$task['env_vars'] : null);
            $task['data_scopes_list'] = ScheduledTaskService::parseDataScopes($task['data_scopes'] ?? '');
            $task['api_scopes_list'] = ScheduledTaskService::parseApiScopes($task['api_scopes'] ?? '');
        }
        unset($task);

        return [
            'tasks' => $tasks,
            'isEnabled' => ScheduledTaskService::isEnabled(),
            'presets' => CronScheduleHelper::PRESETS,
            'externalDbs' => array_values(array_filter(ExternalDbRepository::findAll('name ASC'), fn (array $d): bool => !empty($d['is_active']))),
            'dataScopes' => ScheduledTaskService::DATA_SCOPES,
            'apiScopes' => ApiTokenService::TASK_ALLOWED_SCOPES,
            'apiScopeLabels' => ApiTokenService::AVAILABLE_SCOPES,
        ];
    }
}
