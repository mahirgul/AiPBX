#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Scheduled Tasks Dispatcher (Roadmap 2.1).
 * Run every minute by system cron or systemd timer.
 * Checks due tasks and triggers sandboxed execution.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$lockPath = is_dir('/run') && is_writable('/run')
    ? '/run/aipbx-task-dispatcher.lock'
    : sys_get_temp_dir() . '/aipbx-task-dispatcher.lock';
if (is_link($lockPath)) {
    fwrite(STDERR, "[task_dispatcher] Refusing symlink lock path: {$lockPath}\n");
    exit(1);
}
$lockHandle = @fopen($lockPath, 'c+');
if (!$lockHandle) {
    fwrite(STDERR, "[task_dispatcher] Cannot open lock file: {$lockPath}\n");
    exit(1);
}
if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    exit(0);
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/sync/SyncTimeConditions.php';
require_once dirname(__DIR__) . '/src/services/ScheduledTaskService.php';
require_once dirname(__DIR__) . '/src/services/ScheduledTaskRunner.php';
require_once dirname(__DIR__) . '/src/services/CronScheduleHelper.php';
require_once dirname(__DIR__) . '/src/services/AsteriskSettingsService.php';
require_once dirname(__DIR__) . '/src/services/NightRestartService.php';
require_once dirname(__DIR__) . '/src/repositories/ScheduledTaskRepository.php';

// PBX Maintenance checks: SIP debug expiry and safe night restart
try {
    AsteriskSettingsService::checkSipDebugExpiry();
    NightRestartService::executeRestart();
} catch (\Throwable $e) {
    // Non-fatal
}
// Holiday calendars with an .ics address: read again once a day.
try {
    require_once dirname(__DIR__) . '/src/services/HolidayCalendarService.php';
    if (HolidayCalendarService::refreshDue()) {
        try {
            syncAllTimeConditions();
        } catch (\Throwable $e) {
            error_log('[holidays] time condition sync failed: ' . $e->getMessage());
            markPendingSync('time_conditions', 'holiday_calendar', 0, 'Holidays (refreshed)', 'update', null);
        }
    }
} catch (\Throwable $e) {
    // Non-fatal
}
// Trunk monthly minutes / cost limits: the flag the dialplan reads, and the bell.
try {
    require_once dirname(__DIR__) . '/src/services/TrunkUsageService.php';
    TrunkUsageService::refresh();
} catch (\Throwable $e) {
    // Non-fatal
}

ScheduledTaskRunner::removeDeletedTaskFolders();

if (!ScheduledTaskService::isEnabled()) {
    // Feature switched off: no task runs, a pending "run now" is dropped.
    ScheduledTaskRepository::takeRunRequests();
    ScheduledTaskRunner::cleanupStaleExportDbUsers();
    exit(0);
}

$now = new DateTimeImmutable();
$due = [];
// "Run now" from the portal (it may not start a task itself).
foreach (ScheduledTaskRepository::takeRunRequests() as $task) {
    $due[(int) $task['id']] = [$task, 'manual'];
}
foreach (ScheduledTaskRepository::findActive() as $task) {
    if (!isset($due[(int) $task['id']]) && CronScheduleHelper::isDue((string) $task['cron_expression'], $now)) {
        $due[(int) $task['id']] = [$task, 'schedule'];
    }
}

if ($due === []) {
    ScheduledTaskRunner::cleanupStaleExportDbUsers();
}

foreach ($due as $taskId => [$task, $trigger]) {
    if (ScheduledTaskRepository::isTaskRunning($taskId)) {
        continue;   // no overlapping runs of one task
    }
    // In the background, so one long task does not hold up the others.
    exec('php ' . escapeshellarg(dirname(__DIR__) . '/bin/run_task.php') . ' ' . escapeshellarg((string) $taskId) . ' ' . escapeshellarg((string) $trigger) . ' >/dev/null 2>&1 &');
}

exit(0);
