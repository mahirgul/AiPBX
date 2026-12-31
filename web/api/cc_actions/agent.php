<?php
// Agent session actions: login, logout, pause, unpause, get_status, auto_login
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }
require_once __DIR__ . '/../../src/asterisk_helper.php';
require_once __DIR__ . '/../../src/queue_helper.php';

function signalAgentBreakChange(): void
{
    // Runs after the dispatcher's snapshot invalidation, including DB-only pauses.
    register_shutdown_function(static function (): void {
        require_once __DIR__ . '/../../src/services/CcLiveSignal.php';
        CcLiveSignal::publish('agent-edit');
    });
}

function ccHandleAgentAction(string $action, PDO $db, string $user_ext, string $user_name): never
{
    if ($action === 'login') {
        if ($user_ext === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api_cc.err_ext')]);
            exit;
        }
        $stmt = $db->query("SELECT queue_name, members_json FROM pbx_queues WHERE is_active = 1");
        $assigned = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $q_row) {
            $mems = json_decode((string) ($q_row['members_json'] ?? '[]'), true) ?: [];
            if (in_array($user_ext, array_map('strval', $mems), true)) {
                $assigned[] = (string) $q_row['queue_name'];
            }
        }

        if ($assigned === []) {
            echo json_encode(['success' => false, 'error' => sprintf(t('api_cc.err_no_queue'), $user_ext)]);
            exit;
        }

        $target_q = trim((string) ($_POST['queue_name'] ?? ''));
        $queues_to_join = ($target_q !== '' && in_array($target_q, $assigned, true)) ? [$target_q] : $assigned;

        // Close any lingering active break logs BEFORE setMembership() so newly joined dynamic queues start unpaused in Asterisk.
        withAgentPauseLock($db, $user_ext, static function () use ($db, $user_ext): void {
            $upd = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
            $upd->execute([$user_ext]);
        });

        $failedQueues = [];
        foreach ($queues_to_join as $qn) {
            if (!QueueHelper::setMembership($user_ext, $qn, true)) {
                $failedQueues[] = $qn;
            }
        }
        if ($failedQueues !== []) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
            exit;
        }
        echo json_encode(['success' => true, 'message' => t('api_cc.logged_in')]);
        exit;
    }

    if ($action === 'logout') {
        if ($user_ext === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api_cc.err_ext')]);
            exit;
        }
        $stmt = $db->query("SELECT queue_name FROM pbx_queues WHERE is_active = 1");
        $all_q = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $target_q = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) ($_POST['queue_name'] ?? '')));
        if ($target_q !== '' && !in_array($target_q, $all_q, true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => t('api_cc.err_queue_ext')]);
            exit;
        }
        $static_q = QueueHelper::staticQueuesOf($user_ext);
        if ($target_q !== '' && in_array($target_q, $static_q, true)) {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_static')]);
            exit;
        }
        $queues_to_leave = array_diff($target_q !== '' ? [$target_q] : $all_q, $static_q);

        $failedQueues = [];
        foreach ($queues_to_leave as $qn) {
            if (!QueueHelper::setMembership($user_ext, (string) $qn, false)) {
                $failedQueues[] = (string) $qn;
            }
        }
        if ($failedQueues !== []) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
            exit;
        }

        // Still a member (and maybe paused) in the queues where the agent is static or still in another dynamic queue — the pause record must stay open.
        closeAgentPauseIfNotInAnyQueue($db, $user_ext, $static_q, $target_q !== '');
        if ($static_q !== []) {
            echo json_encode(['success' => true, 'message' => t('api_cc.logged_out_dynamic')]);
            exit;
        }
        echo json_encode(['success' => true, 'message' => t('api_cc.logged_out')]);
        exit;
    }

    if ($action === 'pause') {
        if ($user_ext === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api_cc.err_ext')]);
            exit;
        }
        $reason = QueueHelper::sanitizePauseReason((string) ($_POST['reason'] ?? 'Break'), 'Break');

        // "queue pause member X reason Y" used to be sent here — Asterisk
        // does not accept a reason without a queue name, so the command was
        // rejected with "Usage" and calls kept going to the paused agent.
        QueueHelper::pauseInAsterisk($user_ext, $reason);

        withAgentPauseLock($db, $user_ext, static function () use ($db, $user_ext, $user_name, $reason): void {
            try {
                $db->beginTransaction();
                $stmt = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
                $stmt->execute([$user_ext]);

                $stmt = $db->prepare("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status) VALUES (?, ?, ?, NOW(), 'PAUSED')");
                $stmt->execute([$user_ext, $user_name, $reason]);
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        });

        require_once __DIR__ . '/../../src/services/LampService.php';
        LampService::refresh();
        try {
            require_once __DIR__ . '/../../src/services/WebhookService.php';
            WebhookService::emit('queue.member_paused', [
                'extension'  => $user_ext,
                'paused'     => true,
                'reason'     => $reason,
                'queue_name' => null,
            ]);
        } catch (\Throwable $e) {
        }
        signalAgentBreakChange();
        $reasonLabel = class_exists('PauseReasonRepository')
            ? PauseReasonRepository::displayNameForRaw($reason)
            : $reason;
        echo json_encode([
            'success' => true,
            'message' => sprintf(t('api_cc.break_started'), $reasonLabel),
            'reason' => $reason,
            'reason_label' => $reasonLabel,
        ]);
        exit;
    }

    if ($action === 'unpause') {
        if ($user_ext === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => t('api_cc.err_ext')]);
            exit;
        }
        // Asterisk: without a specific queue name, the member is unpaused in ALL queues it belongs to
        AsteriskHelper::execCLI("queue unpause member Local/{$user_ext}@from-internal-pbx/n");
        AsteriskHelper::execCLI("queue unpause member PJSIP/{$user_ext}");

        withAgentPauseLock($db, $user_ext, static function () use ($db, $user_ext): void {
            $stmt = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
            $stmt->execute([$user_ext]);
        });

        require_once __DIR__ . '/../../src/services/LampService.php';
        LampService::refresh();
        try {
            require_once __DIR__ . '/../../src/services/WebhookService.php';
            WebhookService::emit('queue.member_paused', [
                'extension'  => $user_ext,
                'paused'     => false,
                'queue_name' => null,
            ]);
        } catch (\Throwable $e) {
        }
        signalAgentBreakChange();
        echo json_encode(['success' => true, 'message' => t('api_cc.break_ended')]);
        exit;
    }

    if ($action === 'get_status') {
        $queues = parseAsteriskQueuesOutput(CcAsteriskSnapshot::lines('queue show'));
        $status = ccAgentBreakStatus($db, $user_ext, $queues);

        $stmt = $db->query("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ('cc_auto_queue_login', 'cc_break_reasons')");
        $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $auto_login = ($settings['cc_auto_queue_login'] ?? '1') === '1';
        $reasonPayload = class_exists('PauseReasonRepository')
            ? PauseReasonRepository::activeReasonPayload((string) ($settings['cc_break_reasons'] ?? ''))
            : [
                'reasons' => array_values(array_filter(array_map('trim', explode(',', (string) ($settings['cc_break_reasons'] ?? t('api_cc.default_break_reasons')))))),
                'reason_icons' => [],
                'reason_options' => [],
            ];

        echo json_encode([
            'success' => true,
            'agent_extension' => $user_ext,
            ...$status,
            'auto_login' => $auto_login,
            'reasons' => $reasonPayload['reasons'],
            'reason_icons' => $reasonPayload['reason_icons'],
            'reason_options' => $reasonPayload['reason_options'],
        ]);
        exit;
    }

    if ($action === 'auto_login') {
        $stmt = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'cc_auto_queue_login'");
        $auto = $stmt->fetchColumn() ?: '1';

        $cliFailures = 0;
        if ($auto === '1' && $user_ext !== '') {
            $decoded = json_decode((string) ($_POST['last_queues'] ?? '[]'), true);
            $last_queues = is_array($decoded) ? array_map('strval', $decoded) : [];

            $stmt = $db->query("SELECT queue_name, members_json, static_members_json FROM pbx_queues WHERE is_active = 1");
            $all_queues = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($all_queues as $q) {
                $q_name = (string) $q['queue_name'];
                $members = json_decode((string) ($q['members_json'] ?? '[]'), true) ?: [];

                $is_assigned = in_array($user_ext, array_map('strval', $members), true);
                $is_static = in_array($user_ext, QueueHelper::staticMembersOf($q), true);

                if ($is_assigned && ($is_static || $last_queues === [] || in_array($q_name, $last_queues, true))) {
                    if (!$is_static) {
                        $penalty = QueueHelper::memberLevel($user_ext, $q_name);
                        $addRes = AsteriskHelper::execCLI("queue add member Local/{$user_ext}@from-internal-pbx/n to {$q_name} penalty {$penalty} as \"Agent {$user_ext}\" state_interface hint:{$user_ext}@from-internal-pbx");
                        if (empty($addRes['success']) && stripos((string) ($addRes['output'] ?? ''), 'Already there') === false) {
                            error_log("auto_login queue add failed ({$user_ext} -> {$q_name}): " . trim((string) ($addRes['output'] ?? '')));
                            $cliFailures++;
                            continue;
                        }
                    }

                    $stmt_chk = $db->prepare("SELECT pause_reason FROM cc_pause_logs WHERE agent_extension = ? AND status = 'PAUSED' ORDER BY id DESC LIMIT 1");
                    $stmt_chk->execute([$user_ext]);
                    $active_reason = $stmt_chk->fetchColumn();
                    if ($active_reason === false) {
                        $uRes = AsteriskHelper::execCLI("queue unpause member Local/{$user_ext}@from-internal-pbx/n queue {$q_name}");
                        if (empty($uRes['success']) && stripos((string) ($uRes['output'] ?? ''), 'not paused') === false) {
                            error_log("auto_login queue unpause failed ({$user_ext} -> {$q_name}): " . trim((string) ($uRes['output'] ?? '')));
                        }
                    } else {
                        $active_reason_cli = QueueHelper::sanitizePauseReason((string) $active_reason, 'Break');
                        $pRes = AsteriskHelper::execCLI("queue pause member Local/{$user_ext}@from-internal-pbx/n queue {$q_name} reason \"{$active_reason_cli}\"");
                        if (empty($pRes['success'])) {
                            error_log("auto_login queue pause failed ({$user_ext} -> {$q_name}): " . trim((string) ($pRes['output'] ?? '')));
                            $cliFailures++;
                        }
                    }
                } elseif (!$is_static) {
                    AsteriskHelper::execCLI("queue remove member Local/{$user_ext}@from-internal-pbx/n from {$q_name}");
                    AsteriskHelper::execCLI("queue remove member PJSIP/{$user_ext} from {$q_name}");
                }
            }
            require_once __DIR__ . '/../../src/services/LampService.php';
            LampService::refresh();
        }
        if ($cliFailures > 0) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
            exit;
        }
        echo json_encode(['success' => true, 'message' => t('api_cc.auto_check_done')]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    exit;
}
