#!/usr/bin/env php
<?php
/**
 * CLI dialplan helper for Phone Self-Service Wake-Up Calls (*88) and
 * interactive answered-call Acknowledge (1) / Snooze 10 min (2).
 *
 * Usage:
 *   wakeup_dialplan.php schedule <extension> <HHMM>
 *   wakeup_dialplan.php cancel <extension>
 *   wakeup_dialplan.php ack <reminder_id>
 *   wakeup_dialplan.php snooze <reminder_id> [minutes]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/ai/ReminderService.php';

$action = trim((string) ($argv[1] ?? ''));
$target = trim((string) ($argv[2] ?? ''));
$arg3 = trim((string) ($argv[3] ?? ''));

switch ($action) {
    case 'schedule':
        $res = ReminderService::scheduleWakeupFromPhone($target, $arg3);
        if (empty($res['ok'])) {
            fwrite(STDERR, (string) ($res['error'] ?? 'Failed to schedule wake-up') . "\n");
            echo 'ERR';
            exit(1);
        }
        echo !empty($res['cancelled_all']) ? 'CANCELLED' : ('OK:' . (string) ($res['remind_at'] ?? ''));
        break;

    case 'cancel':
        $res = ReminderService::cancelWakeupForExtension($target);
        if (empty($res['ok'])) {
            fwrite(STDERR, (string) ($res['error'] ?? 'Failed to cancel wake-up') . "\n");
            echo 'ERR';
            exit(1);
        }
        echo 'CANCELLED';
        break;

    case 'ack':
        $id = (int) preg_replace('/[^0-9]/', '', $target);
        if ($id <= 0 || !ReminderService::acknowledge($id)) {
            fwrite(STDERR, "Invalid or unknown reminder ID: {$target}\n");
            echo 'ERR';
            exit(1);
        }
        echo 'OK';
        break;

    case 'snooze':
        $id = (int) preg_replace('/[^0-9]/', '', $target);
        $minutes = $arg3 !== '' ? max(1, min(1440, (int) $arg3)) : 10;
        if ($id <= 0 || !ReminderService::snooze($id, $minutes, null, true)) {
            fwrite(STDERR, "Unable to snooze reminder ID: {$target}\n");
            echo 'ERR';
            exit(1);
        }
        echo 'SNOOZED';
        break;

    default:
        fwrite(STDERR, "Unknown action: {$action}\n");
        echo 'ERR';
        exit(1);
}

exit(0);
