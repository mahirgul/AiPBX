<?php
// Agent polling and its individual read actions share the same data builders.
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }
require_once __DIR__ . '/../../src/queue_helper.php';
require_once __DIR__ . '/../../src/services/QueueCallbackService.php';

function ccAgentQueues(PDO $db, string $user_ext, array $parsed_queues): array
{
    // Fetch all active queues from database
    $stmt = $db->query("SELECT id, queue_name, title, members_json, static_members_json FROM pbx_queues WHERE is_active = 1 ORDER BY queue_name ASC");
    $db_queues = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $queues = [];
    foreach ($db_queues as $q) {
        $q_name = $q['queue_name'];
        $q_title = $q['title'] ?: $q_name;

        $members = json_decode($q['members_json'] ?? '[]', true) ?: [];
        $is_assigned = in_array((string)$user_ext, array_map('strval', $members));
        $is_static = in_array((string)$user_ext, QueueHelper::staticMembersOf($q), true);

        $in_queue = false;
        $is_paused = false;
        $device_offline = false;

        if (isset($parsed_queues[$q_name]['members'][$user_ext])) {
            $m_info = $parsed_queues[$q_name]['members'][$user_ext];
            $in_queue = $m_info['in_queue'];
            $is_paused = $m_info['is_paused'];
            $device_offline = $m_info['is_unavailable'];
        }

        $queues[] = [
            'id' => $q['id'],
            'queue_name' => $q_name,
            'title' => $q_title,
            'assigned' => $is_assigned,
            'is_static' => $is_static,
            'in_queue' => $in_queue,
            'is_paused' => $is_paused,
            'device_offline' => $device_offline
        ];
    }

    return ['success' => true, 'queues' => $queues, 'agent_extension' => $user_ext];
}

/**
 * @param list<string>|null $allowedQueues     null = all queues; list = only waiting calls in those queues
 * @param list<string>|null $allowedActiveExts null = all active calls; list = only active calls involving those extensions
 */
function ccLiveCalls(PDO $db, array $q_output, array $chan_output, ?array $allowedQueues = null, ?array $allowedActiveExts = null): array
{
    // Build title map from DB queues
    $stmt_q = $db->query("SELECT queue_name, title FROM pbx_queues");
    $q_title_map = [];
    if ($stmt_q) {
        foreach ($stmt_q->fetchAll(PDO::FETCH_ASSOC) as $row_q) {
            $q_title_map[$row_q['queue_name']] = $row_q['title'] ?: $row_q['queue_name'];
        }
    }

    $waiting_calls = [];
    $active_calls = [];

    // Parse Queue Callers waiting
    $current_queue = '';
    foreach ($q_output as $line) {
        $clean = preg_replace("/\x1b\[[0-9;]*[a-zA-Z]/", "", $line);
        if (preg_match('/^([a-zA-Z0-9_-]+)\s+has\s+(\d+)\s+calls/i', trim($clean), $m)) {
            $current_queue = $m[1];
        }
        // Match callers line: 1. PJSIP/trunk_sip-00000001 (wait: 01:23, pri: 0)
        if (preg_match('/^\s*\d+\.\s+([^\s]+)\s+\(wait:\s*([0-9:]+)/i', $clean, $cm)) {
            if ($allowedQueues !== null && !in_array($current_queue, $allowedQueues, true)) {
                continue;
            }
            $chan = trim($cm[1]);
            $wait_time = trim($cm[2]);

            // Try to extract caller ID and uniqueid from channels output
            // NOTE: "core show channels concise" fields are separated by '!', not ':'
            // (see Asterisk main/cli.c CONCISE_FORMAT_STRING).
            $caller_num = t('js.common.unknown');
            $call_id = '';
            foreach ($chan_output as $ch_line) {
                $cols = explode('!', $ch_line);
                if (strpos($cols[0], $chan) !== false) {
                    if (!empty($cols[7])) $caller_num = $cols[7];
                    if (!empty($cols[13])) $call_id = $cols[13];
                    break;
                }
            }

            $waiting_calls[] = [
                'channel' => $chan,
                'call_id' => $call_id,
                'queue' => $current_queue,
                'queue_name' => $current_queue,
                'queue_title' => $q_title_map[$current_queue] ?? $current_queue,
                'caller' => $caller_num,
                'caller_num' => $caller_num,
                'wait_time' => $wait_time
            ];
        }
    }

    // Parse Active Channels
    // NOTE: "core show channels concise" fields are separated by '!', not ':'
    // (see Asterisk main/cli.c CONCISE_FORMAT_STRING). Field order:
    // 0 Channel,1 Context,2 Exten,3 Priority,4 State,5 Application,6 Data,
    // 7 CallerIDnum,8 Accountcode,9 PeerAccount,10 Amaflags,11 Duration,12 BridgeID,13 Uniqueid
    foreach ($chan_output as $line) {
        $cols = explode('!', $line);
        if (count($cols) >= 14) {
            $chan_name = $cols[0];
            $exten = $cols[2];
            $state = $cols[4];
            $caller_id = $cols[7];
            $duration = $cols[11];
            $call_id = $cols[13];

            if (strpos($chan_name, 'PJSIP/') !== false && !empty($caller_id)) {
                if ($allowedActiveExts !== null) {
                    $chanExt = preg_match('#^PJSIP/([0-9]+)(?:-|$)#', $chan_name, $em) ? $em[1] : '';
                    if (($chanExt === '' || !in_array($chanExt, $allowedActiveExts, true))
                        && !in_array($exten, $allowedActiveExts, true)) {
                        continue;
                    }
                }
                $active_calls[] = [
                    'channel' => $chan_name,
                    'call_id' => $call_id,
                    'caller' => $caller_id,
                    'caller_num' => $caller_id,
                    'exten' => $exten,
                    'state' => $state,
                    'duration' => $duration
                ];
            }
        }
    }

    return [
        'success' => true,
        'calls' => $waiting_calls,
        'waiting_calls' => $waiting_calls,
        'active_calls' => $active_calls
    ];
}

/** @param array<string, mixed>|null $user */
function ccSendAgentState(string $action, PDO $db, string $user_ext, int $userId, ?array $user = null): void
{
    $allowedQueues = null;
    $allowedActiveExts = null;
    if ($user !== null) {
        $boardQueues = CcBoardRepository::boardVisibleQueues($user, $user_ext);
        $allowedQueues = CcBoardRepository::liveVisibleQueues($user, $user_ext);
        if ($boardQueues !== null && empty($user['can_view_all_cdrs'])) {
            $allowedActiveExts = CcBoardRepository::membersOfQueues($boardQueues);
            if ($user_ext !== '' && !in_array($user_ext, $allowedActiveExts, true)) {
                $allowedActiveExts[] = $user_ext;
            }
        }
    }

    if ($action !== 'agent_state') {
        $payload = match ($action) {
            'get_callbacks' => ['success' => true, 'callbacks' => QueueCallbackService::pending($user_ext)],
            'get_queues' => ccAgentQueues($db, $user_ext, parseAsteriskQueuesOutput(CcAsteriskSnapshot::lines('queue show'))),
            'break_status' => ['success' => true] + ccAgentBreakStatus($db, $user_ext, parseAsteriskQueuesOutput(CcAsteriskSnapshot::lines('queue show'))),
            'get_live_calls' => ccLiveCalls(
                $db,
                CcAsteriskSnapshot::lines('queue show'),
                CcAsteriskSnapshot::lines('core show channels concise'),
                $allowedQueues,
                $allowedActiveExts
            ),
            default => throw new InvalidArgumentException('Unknown agent state action'),
        };
        echo json_encode($payload);
        exit;
    }

    $queueLines = CcAsteriskSnapshot::lines('queue show');
    $queues = parseAsteriskQueuesOutput($queueLines);
    $payload = ccAgentQueues($db, $user_ext, $queues)
        + ccLiveCalls($db, $queueLines, CcAsteriskSnapshot::lines('core show channels concise'), $allowedQueues, $allowedActiveExts)
        + ['callbacks' => QueueCallbackService::pending($user_ext), 'break_status' => ccAgentBreakStatus($db, $user_ext, $queues)];

    $body = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $etag = '"' . hash('sha256', $userId . ':' . $body) . '"';
    // The client retains only the validator in memory. The response contains live call data.
    header('Cache-Control: private, no-store');
    header('ETag: ' . $etag);
    if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        foreach (explode(',', $_SERVER['HTTP_IF_NONE_MATCH'] ?? '') as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
                http_response_code(304);
                exit;
            }
        }
    }
    echo $body;
}
