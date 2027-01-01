#!/usr/bin/env php
<?php
/**
 * Triggered by the dialplan after a star code (DND/call forwarding/queue
 * login-logout) (see src/sync/SyncFeatureCodes.php). DND/CF update sys_users
 * and regenerate only the general dialplan (dispatched through www-data when
 * invoked as user asterisk); queue login/logout is ONLY live Asterisk state
 * (queue add/remove member), so it does not touch dialplan files.
 *
 * Usage: feature_code_action.php <dnd_toggle|dnd_on|dnd_off|cf_set|cf_cancel|queue_login|queue_logout|queue_pause|queue_unpause|tc_toggle> <extension> [target|queue_id]
 */
if (PHP_SAPI !== 'cli') {   // cron/dialplan tool; never over HTTP
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/asterisk_sync.php';
require_once dirname(__DIR__) . '/src/queue_helper.php';
require_once dirname(__DIR__) . '/src/services/LampService.php';
require_once dirname(__DIR__) . '/src/internal_dispatch.php';
require_once dirname(__DIR__) . '/src/audit_log.php';

$action = $argv[1] ?? '';
$ext = preg_replace('/[^0-9]/', '', $argv[2] ?? '');

if ($ext === '') {
    fwrite(STDERR, "Invalid extension\n");
    exit(1);
}

$db = getDB();
$needs_dialplan_sync = true;

switch ($action) {
    case 'dnd_toggle':
    case 'dnd_on':
    case 'dnd_off':
        // DND is evaluated live in the dialplan via Custom:DND<ext> (LampService),
        // so toggling/setting DND never needs a dialplan reload or a pending change.
        $needs_dialplan_sync = false;
        if ($action === 'dnd_on') {
            $new = 1;
        } elseif ($action === 'dnd_off') {
            $new = 0;
        } else {
            $stmt = $db->prepare("SELECT dnd_enabled FROM sys_users WHERE extension = ?");
            $stmt->execute([$ext]);
            $cur = (int) $stmt->fetchColumn();
            $new = $cur ? 0 : 1;
        }
        $db->prepare("UPDATE sys_users SET dnd_enabled = ? WHERE extension = ?")->execute([$new, $ext]);
        LampService::refreshDnd($ext, (bool) $new);
        try {
            writeAuditLog('my_phone', 'feature_code', $ext, "DND " . ($new ? 'on' : 'off') . " ({$action}): {$ext}", 'update', null);
        } catch (\Throwable $e) {
        }
        break;

    case 'cf_set':
        $target = preg_replace('/[^0-9]/', '', $argv[3] ?? '');
        if ($target === '') {
            fwrite(STDERR, "Empty target number\n");
            exit(1);
        }
        $db->prepare("UPDATE sys_users SET call_forward_number = ? WHERE extension = ?")->execute([$target, $ext]);
        break;

    case 'cf_cancel':
        $db->prepare("UPDATE sys_users SET call_forward_number = NULL WHERE extension = ?")->execute([$ext]);
        break;

    case 'queue_login':
    case 'queue_logout':
        $needs_dialplan_sync = false;
        $target = trim($argv[3] ?? '');
        $join = ($action === 'queue_login');
        $allQueues = ($target === '' || $target === 'all' || $target === '0');
        $targetQueues = [];

        if ($allQueues) {
            // No target given (*81 / *80): log in/out of ALL active queues the extension is assigned to
            $stmt = $db->query("SELECT queue_name, members_json FROM pbx_queues WHERE is_active = 1");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $q_row) {
                $mems = json_decode($q_row['members_json'] ?? '[]', true) ?: [];
                if (in_array((string)$ext, array_map('strval', $mems))) {
                    $targetQueues[] = $q_row['queue_name'];
                }
            }
            if (empty($targetQueues)) {
                fwrite(STDERR, "Extension {$ext} is not a member of any active queue\n");
                exit(1);
            }
        } else {
            // A specific queue ID, extension number or queue name was dialed (*81<no> / *80<no>)
            $target_clean = preg_replace('/[^0-9a-zA-Z_-]/', '', $target);
            $stmt = $db->prepare("SELECT queue_name, members_json FROM pbx_queues WHERE (id = ? OR internal_number = ? OR queue_name = ?) AND is_active = 1");
            $stmt->execute([$target_clean, $target_clean, $target_clean]);
            $q_row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$q_row) {
                fwrite(STDERR, "Queue not found: {$target}\n");
                exit(1);
            }
            $queue_name = $q_row['queue_name'];
            if ($join && !QueueHelper::isAssignedMember($ext, $queue_name)) {
                fwrite(STDERR, "Extension {$ext} is not a member of queue {$queue_name}\n");
                exit(1);
            }
            if (!$join && QueueHelper::isStaticMember($ext, $queue_name)) {
                fwrite(STDERR, "Extension {$ext} is a static agent in queue {$queue_name} and cannot log out\n");
                exit(1);
            }
            $targetQueues[] = $queue_name;
        }

        // On login, close any stale open pause BEFORE setMembership(..., true) so
        // QueueHelper does not immediately re-pause the newly added dynamic member.
        if ($join) {
            $stmt_close_pause = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
            $stmt_close_pause->execute([$ext]);
            LampService::refreshBreak((string) $ext);
        }

        $membershipOk = true;
        foreach ($targetQueues as $q_name) {
            if (!QueueHelper::setMembership($ext, $q_name, $join)) {
                fwrite(STDERR, "Queue membership update failed for {$ext} in {$q_name}\n");
                $membershipOk = false;
            }
        }
        if (!$membershipOk) {
            exit(1);
        }

        if (!$join) {
            // Keep open pause records when the agent is still a static member or still
            // logged into another dynamic queue (e.g. single-queue *80<id> logout).
            if (!empty(QueueHelper::staticQueuesOf($ext))) {
                break;
            }
            if (!$allQueues) {
                $stillLoggedIn = false;
                $qOut = [];
                @exec('asterisk -rx ' . escapeshellarg('queue show'), $qOut);
                $localNeedle = "Local/{$ext}@from-internal-pbx";
                $pjsipNeedle = "PJSIP/{$ext}";
                foreach ($qOut as $line) {
                    if (str_contains($line, $localNeedle) || preg_match('/\b' . preg_quote($pjsipNeedle, '/') . '\b/', $line)) {
                        $stillLoggedIn = true;
                        break;
                    }
                }
                if ($stillLoggedIn) {
                    break;
                }
            }
            $stmt_close_pause = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
            $stmt_close_pause->execute([$ext]);
            LampService::refreshBreak((string) $ext);
        }
        break;

    case 'queue_pause':
        $needs_dialplan_sync = false;
        $reason_id = trim($argv[3] ?? '');

        $reason_name = null;
        if (class_exists('PauseReasonRepository')) {
            try {
                $activeReasons = PauseReasonRepository::activeOrdered();
                if ($activeReasons) {
                    if ($reason_id !== '') {
                        foreach ($activeReasons as $ar) {
                            if ((string) ($ar['code'] ?? '') === $reason_id) {
                                $reason_name = (string) $ar['name'];
                                break;
                            }
                        }
                    }
                    if ($reason_name === null && $reason_id === '') {
                        $reason_name = (string) $activeReasons[0]['name'];
                    }
                }
            } catch (\Throwable $e) {
                $reason_name = null;
            }
        }

        if ($reason_name === null) {
            // Fallback to cc_break_reasons setting when cc_pause_reasons has no match/rows
            $stmt_reasons = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'cc_break_reasons'");
            $reasons_raw = $stmt_reasons ? ($stmt_reasons->fetchColumn() ?: '') : '';
            $reasons_list = array_values(array_filter(array_map('trim', explode(',', $reasons_raw))));

            // Map the pause ID (1, 2, 3...) to its name
            $reason_name = 'Break';
            if (is_numeric($reason_id) && intval($reason_id) >= 1 && intval($reason_id) <= count($reasons_list)) {
                $reason_name = $reasons_list[intval($reason_id) - 1];
            } elseif (!empty($reason_id) && !is_numeric($reason_id)) {
                $reason_name = $reason_id;
            } elseif (!empty($reasons_list)) {
                $reason_name = $reasons_list[0];
            }
        }

        QueueHelper::pauseMember($ext, $reason_name);
        break;

    case 'queue_unpause':
        $needs_dialplan_sync = false;
        QueueHelper::unpauseMember($ext);
        break;

    case 'tc_toggle':
        $needs_dialplan_sync = false;
        require_once dirname(__DIR__) . '/src/services/TimeConditionService.php';
        $tcId = (int) $ext;
        $requestedMode = trim((string) ($argv[3] ?? ''));
        $res = $requestedMode !== ''
            ? TimeConditionService::setOverride($tcId, $requestedMode)
            : TimeConditionService::toggleOverride($tcId);
        echo (string) ($res['mode'] ?? 'auto');
        break;

    default:
        fwrite(STDERR, "Unknown action: {$action}\n");
        exit(1);
}

if ($needs_dialplan_sync) {
    $synced = false;
    try {
        if (internalDispatchIsPortalUser()) {
            $synced = (bool) syncGeneralDialplan();
        } else {
            $resp = internalDispatchCall('sync_general_dialplan', ['ext' => $ext, 'action' => $action], 15);
            $synced = !empty($resp['ok']);
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, "general dialplan sync error: " . $e->getMessage() . "\n");
    }
    if (!$synced) {
        try {
            markPendingSync('general_dialplan', 'feature_code', $ext, "Feature code {$action}: {$ext}", 'update', null);
        } catch (\Throwable $e) {
            fwrite(STDERR, "markPendingSync error: " . $e->getMessage() . "\n");
        }
    }
}
exit(0);
