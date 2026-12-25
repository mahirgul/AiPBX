#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * CLI worker for due AI Reminders & Wake-Up Calls (ai_reminders).
 * Usage: php /opt/aipbx/web/bin/reminder_worker.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/ai/ReminderService.php';

$lockDir = is_dir('/var/lib/aipbx/sync-locks') && is_writable('/var/lib/aipbx/sync-locks')
    ? '/var/lib/aipbx/sync-locks'
    : sys_get_temp_dir();
$lockPath = $lockDir . '/aipbx-reminder-worker.lock';
$lockFp = null;
if (!is_link($lockPath)) {
    $fp = @fopen($lockPath, 'c+');
    if (is_resource($fp)) {
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            exit(0);
        }
        $lockFp = $fp;
    }
}

try {
    $due = ReminderService::dueReminders(20);
    $ok = 0;
    foreach ($due as $rem) {
        if (ReminderService::dispatchOne($rem)) {
            $ok++;
        }
    }
    if ($due !== []) {
        echo sprintf("[reminder_worker] processed=%d dispatched=%d\n", count($due), $ok);
    }
} finally {
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}
