#!/usr/bin/env php
<?php
/**
 * Synchronize Asterisk queue_log (ODBC → asteriskqueue) into the portal's cc_queue_logs table.
 *
 * Source: `asteriskqueue` — written LIVE by Asterisk (extconfig: queue_log => odbc,asterisk,asteriskqueue).
 * Native columns: time (datetime string), callid, queuename, agent, event, data1..data5.
 * Target: `cc_queue_logs` — the table the portal reports read: time_id (epoch int), call_id, queue_name, ...
 */
if (PHP_SAPI !== 'cli') {   // cron/dialplan tool; never over HTTP
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/queue_helper.php';
require_once dirname(__DIR__) . '/src/core/BaseRepository.php';
require_once dirname(__DIR__) . '/src/repositories/PauseReasonRepository.php';
require_once dirname(__DIR__) . '/src/repositories/QueueLogRepository.php';
require_once dirname(__DIR__) . '/src/services/PauseReasonService.php';
require_once dirname(__DIR__) . '/src/services/QueueLogSyncService.php';

$appendLog = static function (string $path, string $line): void {
    $dir = dirname($path);
    if (is_link($path) || is_link($dir)) {
        error_log('[sync_queue_logs] refusing symlink log path: ' . $path);
        return;
    }
    $writable = file_exists($path) ? is_writable($path) : is_writable($dir);
    if ($writable) {
        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    } else {
        error_log('[sync_queue_logs] ' . trim($line));
    }
};

try {
    $db = getDB();

    try {
        PauseReasonService::enforceAutoUnpause();
    } catch (\Throwable $e) {
        $appendLog('/var/log/asterisk/sync_queue_logs_error.log', date('[Y-m-d H:i:s] ') . 'auto_unpause: ' . $e->getMessage() . "\n");
    }
    try {
        // Breaks and DND states read live by the extension dialplan (LampService BREAK & DND states).
        require_once dirname(__DIR__) . '/src/services/LampService.php';
        LampService::refreshBreaks();
        LampService::refreshDnds();
        // Working time of agents whose session ran out (browser closed): ended at their last activity.
        require_once dirname(__DIR__) . '/src/services/AgentShiftService.php';
        AgentShiftService::closeIdle($db);
    } catch (\Throwable $e) {
        $appendLog('/var/log/asterisk/sync_queue_logs_error.log', date('[Y-m-d H:i:s] ') . 'breaks/shifts: ' . $e->getMessage() . "\n");
    }

    $inserted = QueueLogSyncService::syncFromAsterisk($db);
    if ($inserted > 0) {
        $appendLog('/var/log/asterisk/sync_queue_logs.log', date('[Y-m-d H:i:s] ') . "Synced {$inserted} queue_log rows\n");
    }
} catch (\Throwable $e) {
    $appendLog('/var/log/asterisk/sync_queue_logs_error.log', date('[Y-m-d H:i:s] ') . $e->getMessage() . "\n");
    exit(1);
}
