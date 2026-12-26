<?php
// Shared helpers for the call-center API actions (loaded by the dispatcher)
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }
require_once __DIR__ . '/../../src/services/AgentCallControl.php';

function parseAsteriskQueuesOutput($raw_output) {
    $queues = [];
    $current_queue = null;
    if (!is_array($raw_output)) return $queues;

    foreach ($raw_output as $line) {
        $clean_line = preg_replace("/\x1b\[[0-9;]*[a-zA-Z]/", "", $line);
        $trimmed = trim($clean_line);

        if (preg_match('/^([a-zA-Z0-9_-]+)\s+has\s+(\d+)\s+calls/i', $trimmed, $m)) {
            $current_queue = $m[1];
            if (!isset($queues[$current_queue])) {
                $queues[$current_queue] = [
                    'members' => [],
                    'callers' => [],
                    'waiting_count' => (int) $m[2],
                ];
            }
            continue;
        }

        if (!$current_queue) continue;

        // Waiting-caller lines ("1. PJSIP/trunk-0000002a (wait: …") are not
        // members — they used to be counted as members and inflated the
        // "logged-in/available agent" count on the board.
        if (preg_match('/^\d+\.\s/', $trimmed)) continue;

        if (preg_match('/(?:PJSIP|Local)\/([0-9a-zA-Z_-]+)/i', $trimmed, $mm)) {
            $ext = $mm[1];
            // Asterisk 22: "(paused was 12 secs ago)" / "(paused:Lunch was 12 secs ago)"
            $pause_cli_reason = '';
            $pause_cli_secs = null;
            $is_paused = (bool) preg_match('/\(paused(?::([^)]+?))?(?:\s+was\s+(\d+)\s+secs?\s+ago)?\)/i', $trimmed, $pm);
            if ($is_paused) {
                $pause_cli_reason = trim((string) ($pm[1] ?? ''));
                $pause_cli_secs = isset($pm[2]) ? (int) $pm[2] : null;
            }
            $is_unavailable = (stripos($trimmed, '(Unavailable)') !== false || stripos($trimmed, '(Invalid)') !== false);
            // A ringing phone alone does not count as a call (separate: is_ringing).
            $is_busy = (bool) preg_match('/\((In use|Busy|Ring\+Inuse|On Hold)\)/i', $trimmed);
            $is_ringing = !$is_busy && stripos($trimmed, '(Ringing)') !== false;
            $is_idle = (stripos($trimmed, '(Not in use)') !== false);

            // MEMBERSHIP ≠ DEVICE STATE: a line in the queue member list means
            // the agent IS a member of the queue, even when the device (WebRTC/
            // SIP registration) is offline. Do not overwrite an active status with Unavailable.
            if (!isset($queues[$current_queue]['members'][$ext]) || !$is_unavailable) {
                $queues[$current_queue]['members'][$ext] = [
                    'extension' => $ext,
                    'in_queue' => true,
                    'is_paused' => $is_paused,
                    'pause_reason' => $pause_cli_reason,
                    'pause_secs' => $pause_cli_secs,
                    'is_unavailable' => $is_unavailable,
                    'is_busy' => $is_busy,
                    'is_ringing' => $is_ringing,
                    'is_idle' => $is_idle,
                    'raw_line' => $trimmed
                ];
            }
        }
    }

    return $queues;
}

/**
 * Finds the number of the party (customer) the agent in a call is connected
 * to, and the active call duration.
 */
function findAgentCallDetails($ext, $lines = null): array
{
    $ext = (string) preg_replace('/[^0-9]/', '', (string) $ext);
    if ($ext === '') {
        return ['connected_number' => '', 'duration' => 0, 'duration_formatted' => '00:00', 'caller_channel' => ''];
    }

    if ($lines === null) {
        $lines = [];
        @exec("asterisk -rx " . escapeshellarg("core show channels concise"), $lines);
    }

    $chanData = [];
    foreach ($lines as $l) {
        $c = explode('!', $l);
        if (count($c) < 14 || $c[0] === '') continue;
        $chanData[$c[0]] = [
            'callerid' => trim($c[7]),
            // 10 = amaflags (always 3), 11 = duration — 10 used to be read, so
            // every call showed "00:03" (verified with live output).
            'duration' => intval($c[11]),
        ];
    }

    $callerChan = findCallerChannelForAgent($ext, $lines);
    if (!$callerChan) {
        return ['connected_number' => '', 'duration' => 0, 'duration_formatted' => '00:00', 'caller_channel' => ''];
    }

    $info = $chanData[$callerChan] ?? [];
    $callerNum = $info['callerid'] ?? '';
    $duration = $info['duration'] ?? 0;

    // If callerid is empty in the concise output, query the Asterisk channel via AMI Getvar.
    if ($callerNum === '' && preg_match('#^[A-Za-z0-9_./@;-]{1,160}$#D', $callerChan)) {
        $amiRes = sendAMICommand("Action: Getvar\r\nChannel: {$callerChan}\r\nVariable: CALLERID(num)\r\n\r\n");
        if ($amiRes && str_contains($amiRes, 'Response: Success')
            && preg_match('/^Value:\s*([0-9+]+)\s*$/m', str_replace("\r", '', $amiRes), $m)) {
            $callerNum = $m[1];
        }
    }

    $m = floor($duration / 60);
    $s = $duration % 60;
    $durationFormatted = sprintf('%02d:%02d', $m, $s);

    return [
        'connected_number' => $callerNum,
        'duration' => $duration,
        'duration_formatted' => $durationFormatted,
        'caller_channel' => $callerChan,
    ];
}

/**
 * Guarantees ATOMIC per-agent operations on cc_pause_logs.
 * Two concurrent requests for the same agent (two tabs/devices, a double
 * click) can race on the UPDATE+INSERT pair (TOCTOU) — serialized with a
 * MySQL named lock. Afterwards the extension's break state goes to Asterisk
 * (LampService BREAK: busy for direct calls when the reason says so).
 */
function withAgentPauseLock($db, $ext, callable $fn) {
    $lock_name = 'cc_pause_' . preg_replace('/[^0-9]/', '', $ext);
    $got = $db->query("SELECT GET_LOCK(" . $db->quote($lock_name) . ", 3)")->fetchColumn();
    if ($got != 1) return false;
    try {
        return $fn();
    } finally {
        $db->query("SELECT RELEASE_LOCK(" . $db->quote($lock_name) . ")");
        require_once __DIR__ . '/../../src/services/LampService.php';
        LampService::refreshBreak((string) preg_replace('/[^0-9]/', '', (string) $ext));
    }
}

/**
 * Close any open break log for an agent once they are no longer a member of any
 * static or dynamic Asterisk queue. Shared by logout and single-queue toggle_queue.
 *
 * @param list<string>|null $staticQueues
 * @param list<string>|null $queueShowLines Optional live `queue show` lines (for tests)
 */
function closeAgentPauseIfNotInAnyQueue(PDO $db, string $userExt, ?array $staticQueues = null, bool $checkRemainingDynamic = true, ?array $queueShowLines = null): bool
{
    $userExt = preg_replace('/[^0-9]/', '', $userExt);
    if ($userExt === '') {
        return false;
    }
    require_once __DIR__ . '/../../src/queue_helper.php';
    $staticQ = $staticQueues ?? QueueHelper::staticQueuesOf($userExt);
    if (!empty($staticQ)) {
        return false;
    }
    if ($checkRemainingDynamic) {
        $lines = $queueShowLines;
        if ($lines === null) {
            $lines = [];
            if (getenv('AIPBX_NO_ASTERISK') !== '1') {
                @exec('asterisk -rx ' . escapeshellarg('queue show'), $lines);
            }
        }
        foreach ($lines as $line) {
            if (preg_match('/(?:PJSIP|Local)\/' . preg_quote($userExt, '/') . '\b/i', (string) $line)) {
                return false;
            }
        }
    }
    $closed = false;
    withAgentPauseLock($db, $userExt, static function () use ($db, $userExt, &$closed): void {
        $stmt = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
        $stmt->execute([$userExt]);
        $closed = $stmt->rowCount() > 0;
    });
    return $closed;
}

/** Read the signed-in extension's queue membership and active break. */
function ccAgentBreakStatus(PDO $db, string $extension, array $queues): array
{
    $inQueue = false;
    $paused = false;
    foreach ($queues as $queue) {
        $member = $queue['members'][$extension] ?? null;
        if (!empty($member['in_queue'])) {
            $inQueue = true;
            if (!empty($member['is_paused'])) {
                $paused = true;
                break;
            }
        }
    }
    $stmt = $db->prepare("SELECT pause_reason, start_time FROM cc_pause_logs WHERE agent_extension = ? AND status = 'PAUSED' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$extension]);
    $activeBreak = $stmt->fetch(PDO::FETCH_ASSOC);
    $rawReason = (string) ($activeBreak['pause_reason'] ?? '');
    $reasonLabel = ($rawReason !== '' && class_exists('PauseReasonRepository'))
        ? PauseReasonRepository::displayNameForRaw($rawReason)
        : $rawReason;
    return [
        'in_queue' => $inQueue,
        'is_paused' => $paused || $activeBreak !== false,
        'pause_reason' => $rawReason,
        'pause_reason_label' => $reasonLabel,
        'pause_start' => $activeBreak['start_time'] ?? null,
    ];
}
