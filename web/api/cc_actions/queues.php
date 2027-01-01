<?php
// Queue monitoring and control actions: get_supervisor_agents, spy_call, toggle_queue
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }
require_once __DIR__ . '/../../src/queue_helper.php';

/** @param array<string, mixed> $user */
function ccHandleQueueAction(string $action, PDO $db, array $user, string $user_ext): never
{
    if ($action === 'get_supervisor_agents') {
        $visible_queues = CcBoardRepository::boardVisibleQueues($user, $user_ext);
        if ($visible_queues !== null && $visible_queues === []) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
            exit;
        }

        $stmt = $db->query("SELECT queue_name, title, members_json FROM pbx_queues WHERE is_active = 1");
        $db_queues = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($visible_queues !== null) {
            $db_queues = array_values(array_filter($db_queues, static fn(array $q): bool => in_array((string) $q['queue_name'], $visible_queues, true)));
        }

        $parsed_queues = parseAsteriskQueuesOutput(CcAsteriskSnapshot::lines('queue show'));
        $member_statuses = [];
        foreach ($parsed_queues as $qName => $qInfo) {
            foreach ($qInfo['members'] ?? [] as $ext_found => $m) {
                if (!empty($m['is_unavailable'])) {
                    $status_key = 'OFFLINE';
                    $in_q = false;
                } elseif (!empty($m['is_busy'])) {
                    $status_key = 'BUSY';
                    $in_q = true;
                } elseif (!empty($m['is_ringing'])) {
                    $status_key = 'RINGING';
                    $in_q = true;
                } elseif (!empty($m['is_idle'])) {
                    $status_key = !empty($m['is_paused']) ? 'PAUSED' : 'READY';
                    $in_q = true;
                } else {
                    $status_key = 'OFFLINE';
                    $in_q = false;
                }
                $member_statuses[$qName][(string) $ext_found] = [
                    'status_key' => $status_key,
                    'in_queue' => $in_q,
                    'is_paused' => !empty($m['is_paused']),
                    'pause_reason' => (string) ($m['pause_reason'] ?? ''),
                    'pause_secs' => $m['pause_secs'] ?? null,
                ];
            }
        }

        $users_stmt = $db->query("SELECT extension, full_name, role FROM sys_users WHERE extension IS NOT NULL AND extension != ''");
        $users_map = [];
        foreach ($users_stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $users_map[(string) $u['extension']] = $u;
        }

        $active_pauses = [];
        try {
            $pause_stmt = $db->query("SELECT agent_extension, pause_reason, start_time FROM cc_pause_logs WHERE status = 'PAUSED' ORDER BY id ASC");
            foreach ($pause_stmt ? $pause_stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $pr) {
                $active_pauses[(string) $pr['agent_extension']] = $pr;
            }
        } catch (\Throwable $e) {
        }

        $concise_lines = CcAsteriskSnapshot::lines('core show channels concise');
        $now_ts = time();
        $pause_meta_map = class_exists('PauseReasonRepository') ? PauseReasonRepository::mapByName() : [];

        $agents_list = [];
        foreach ($db_queues as $q) {
            $q_name = (string) $q['queue_name'];
            $q_title = $q['title'] ?: $q_name;
            $members = json_decode((string) ($q['members_json'] ?? '[]'), true) ?: [];

            foreach ($members as $ext) {
                $ext_str = (string) $ext;
                if ($ext_str === '' || !isset($users_map[$ext_str])) {
                    continue;
                }

                $full_name = $users_map[$ext_str]['full_name'];
                $st_info = $member_statuses[$q_name][$ext_str] ?? ['status_key' => 'OFFLINE', 'in_queue' => false, 'is_paused' => false, 'pause_reason' => '', 'pause_secs' => null];

                $call_details = ($st_info['status_key'] === 'BUSY')
                    ? findAgentCallDetails($ext_str, $concise_lines)
                    : ['connected_number' => '', 'duration' => 0, 'duration_formatted' => '00:00'];

                $pause_reason = '';
                $pause_duration = '';
                if (!empty($st_info['is_paused'])) {
                    $pause_row = $active_pauses[$ext_str] ?? null;
                    $pause_reason = trim((string) ($pause_row['pause_reason'] ?? ''));
                    if ($pause_reason === '') {
                        $pause_reason = $st_info['pause_reason'];
                    }
                    $pause_secs = null;
                    if (!empty($pause_row['start_time'])) {
                        $start_ts = strtotime((string) $pause_row['start_time']);
                        if ($start_ts !== false) {
                            $pause_secs = max(0, $now_ts - $start_ts);
                        }
                    } elseif ($st_info['pause_secs'] !== null) {
                        $pause_secs = max(0, (int) $st_info['pause_secs']);
                    }
                    if ($pause_secs !== null) {
                        $pause_duration = $pause_secs >= 3600
                            ? sprintf('%02d:%02d:%02d', intdiv($pause_secs, 3600), intdiv($pause_secs % 3600, 60), $pause_secs % 60)
                            : sprintf('%02d:%02d', intdiv($pause_secs, 60), $pause_secs % 60);
                    }
                }

                $pause_reason_label = ($pause_reason !== '' && class_exists('PauseReasonRepository'))
                    ? PauseReasonRepository::displayNameForRaw($pause_reason, $pause_meta_map)
                    : $pause_reason;

                $agents_list[] = [
                    'extension' => $ext_str,
                    'full_name' => $full_name,
                    'queue_name' => $q_name,
                    'queue_title' => $q_title,
                    'status_key' => $st_info['status_key'],
                    'in_queue' => $st_info['in_queue'],
                    'is_paused' => (bool) $st_info['is_paused'],
                    'pause_reason' => $pause_reason,
                    'pause_reason_label' => $pause_reason_label,
                    'pause_duration' => $pause_duration,
                    'is_logged_in' => (bool) $st_info['in_queue'],
                    'is_in_call' => ($st_info['status_key'] === 'BUSY'),
                    'is_ringing' => ($st_info['status_key'] === 'RINGING'),
                    'connected_number' => $call_details['connected_number'] ?? '',
                    'duration' => $call_details['duration'] ?? 0,
                    'duration_formatted' => $call_details['duration_formatted'] ?? '00:00',
                    'queues' => [$q_name],
                ];
            }
        }

        echo json_encode([
            'success' => true,
            'agents' => $agents_list,
        ]);
        exit;
    }

    if ($action === 'spy_call') {
        $can_spy = userHasRole('admin')
            || (userHasRole('cc_manager') && hasNonReadOnlyModulePermission('queue_monitor', 'access'));
        if (!$can_spy) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
            exit;
        }

        $target_ext = (string) preg_replace('/[^0-9]/', '', (string) ($_POST['target_ext'] ?? ''));
        $mode = (string) ($_POST['mode'] ?? 'spy');
        $supervisor_ext = $user_ext;

        if ($target_ext === '' || $supervisor_ext === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_spy_ext')]);
            exit;
        }

        if (!userHasRole('admin')) {
            $visible_queues = CcBoardRepository::boardVisibleQueues($user, $supervisor_ext, true);
            $scope_queues = $visible_queues === null
                ? array_map(static fn(array $q): string => (string) $q['queue_name'], CcBoardRepository::activeQueuesForSupervisorScope())
                : $visible_queues;
            if (!in_array($target_ext, CcBoardRepository::membersOfQueues($scope_queues), true)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
                exit;
            }
        }

        $spy_flags = match ($mode) {
            'whisper' => 'qw',
            'barge' => 'qB',
            default => 'q',
        };

        $ami_action = [
            'Action' => 'Originate',
            'Channel' => "Local/{$supervisor_ext}@from-internal-pbx-ortak/n",
            'Application' => 'ChanSpy',
            'Data' => "PJSIP/{$target_ext}-,{$spy_flags}",
            'CallerID' => "SPY: {$target_ext} <*90>",
            'Async' => 'true',
        ];

        $cmd = '';
        foreach ($ami_action as $k => $v) {
            $cmd .= "{$k}: {$v}\r\n";
        }
        $raw = (string) sendAMICommand($cmd . "\r\n");
        $res = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (preg_match('/^(Response|Message):\s*(.*)$/', $line, $m) && !isset($res[$m[1]])) {
                $res[$m[1]] = trim($m[2]);
            }
        }
        if (!empty($res['Response']) && strtolower($res['Response']) === 'success') {
            $mode_labels = ['spy' => t('api_cc.mode_spy'), 'whisper' => t('api_cc.mode_whisper'), 'barge' => t('api_cc.mode_barge')];
            $label = $mode_labels[$mode] ?? t('api_cc.mode_spy');
            writeAuditLog('call_center', 'spy_call', $target_ext, "Supervisor {$supervisor_ext} started {$mode} on {$target_ext}", 'create', isset($user['id']) ? (int) $user['id'] : null);
            echo json_encode(['success' => true, 'message' => sprintf(t('api_cc.spy_ringing'), $label, $target_ext)]);
        } else {
            echo json_encode(['success' => false, 'error' => sprintf(t('api_cc.err_spy'), ($res['Message'] ?? 'Unknown error'))]);
        }
        exit;
    }

    if ($action === 'toggle_queue') {
        $q_name = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($_POST['queue_name'] ?? ''));
        $do_login = ($_POST['login'] ?? '1') === '1';

        if ($q_name === '' || $user_ext === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_queue_ext')]);
            exit;
        }

        $qCheck = $db->prepare('SELECT 1 FROM pbx_queues WHERE queue_name = ? AND is_active = 1 LIMIT 1');
        $qCheck->execute([$q_name]);
        if (!$qCheck->fetchColumn()) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => t('api_cc.err_queue_ext')]);
            exit;
        }

        if ($do_login && !QueueHelper::isAssignedMember($user_ext, $q_name)) {
            echo json_encode(['success' => false, 'error' => sprintf(t('api_cc.err_not_in_queue'), $user_ext, $q_name)]);
            exit;
        }

        if (!$do_login && QueueHelper::isStaticMember($user_ext, $q_name)) {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_static')]);
            exit;
        }

        if (!QueueHelper::setMembership($user_ext, $q_name, $do_login)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
            exit;
        }
        if (!$do_login && closeAgentPauseIfNotInAnyQueue($db, $user_ext)) {
            register_shutdown_function(static function (): void {
                require_once __DIR__ . '/../../src/services/CcLiveSignal.php';
                CcLiveSignal::publish('agent-edit');
            });
        }
        $msg = $do_login ? sprintf(t('api_cc.queue_login'), $q_name) : sprintf(t('api_cc.queue_logout'), $q_name);

        echo json_encode(['success' => true, 'message' => $msg]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    exit;
}
