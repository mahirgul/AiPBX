<?php
// Call actions: originate, originate_callback, own_devices, hangup, transfer, hold, pickup_call
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }

/** @param array<string, mixed> $user */
function ccHandleCallAction(string $action, PDO $db, array $user, string $user_ext): never
{
    if ($action === 'originate' || $action === 'originate_callback') {
        $callbackId = 0;
        if ($action === 'originate_callback') {
            require_once __DIR__ . '/../../src/services/QueueCallbackService.php';
            $callbackId = (int) ($_POST['callback_id'] ?? 0);
            $callbackPhone = QueueCallbackService::claim($callbackId, $user_ext);
            if ($callbackPhone === null) {
                echo json_encode(['success' => false, 'error' => t('cc_agent.callback_unavailable')]);
                exit;
            }
            $_POST['to'] = $callbackPhone;
        }
        $to = (string) preg_replace('/[^0-9+]/', '', (string) ($_POST['to'] ?? ''));
        if ($to === '' || $user_ext === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_target')]);
            exit;
        }

        // Which of the user's devices rings first ('' all, 'sip' the desk phone, 'mob' the app).
        $device = $callbackId > 0 ? '' : (string) ($_POST['device'] ?? '');
        if (!in_array($device, CALL_FROM_DEVICES, true)) {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_target')]);
            exit;
        }
        if ($device !== '' && !userAllowedCallDevice($db, (int) ($user['id'] ?? 0), $device)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
            exit;
        }

        [$outbound_context, $perm_grp] = agentDialScope($user, $db);
        $cmd = buildOriginateCommand($user_ext, $to, $outbound_context, $perm_grp, 0, 0, $device);

        $res = sendAMICommand($cmd);
        if (!$res || strpos($res, 'Response: Success') === false) {
            if ($callbackId > 0) {
                QueueCallbackService::release($callbackId, $user_ext);
            }
            echo json_encode([
                'success' => false,
                'error' => sprintf(t('api_cc.err_not_registered'), $user_ext),
            ]);
            exit;
        }

        echo json_encode(['success' => true, 'message' => sprintf(t('api_cc.calling'), $user_ext, $to)]);
        exit;
    }

    if ($action === 'own_devices') {
        require_once __DIR__ . '/../../src/asterisk_helper.php';
        $devices = $user_ext === '' ? ['web' => false, 'sip' => false, 'mob' => false]
            : ownCallDevices($db, (int) ($user['id'] ?? 0), $user_ext, AsteriskHelper::getPJSIPStatuses());
        echo json_encode(['success' => true, 'devices' => $devices]);
        exit;
    }

    if ($action === 'hangup') {
        $channels = findAgentChannels($user_ext);
        if ($channels === []) {
            echo json_encode(['success' => true, 'message' => t('api_cc.no_channel')]);
            exit;
        }
        $ok = false;
        foreach ($channels as $ch) {
            $res = sendAMICommand("Action: Hangup\r\nChannel: $ch\r\n\r\n");
            if ($res && strpos($res, 'Response: Success') !== false) {
                $ok = true;
            }
        }
        echo json_encode(['success' => $ok, 'message' => $ok ? t('api_cc.hung_up') : t('api_cc.err_hangup')]);
        exit;
    }

    if ($action === 'transfer') {
        $to = (string) preg_replace('/[^0-9+]/', '', (string) ($_POST['to'] ?? ''));
        if ($to === '' || $user_ext === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_number')]);
            exit;
        }
        $caller_channel = findCallerChannelForAgent($user_ext);
        if (empty($caller_channel)) {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_no_call')]);
            exit;
        }
        $ok = redirectAgentCaller($caller_channel, $to, $user, $db);
        echo json_encode(['success' => $ok, 'message' => $ok ? sprintf(t('api_cc.transferring'), $to) : t('api_cc.err_transfer')]);
        exit;
    }

    if ($action === 'hold') {
        echo json_encode(['success' => true, 'message' => t('api_cc.on_hold')]);
        exit;
    }

    if ($action === 'pickup_call') {
        $target_channel = (string) preg_replace('/[^A-Za-z0-9\/_.@;-]/', '', trim((string) ($_POST['channel'] ?? '')));

        if ($target_channel === '' || $user_ext === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_channel')]);
            exit;
        }

        // ALWAYS verify that $target_channel is genuinely a live waiting queue caller
        // (for ALL roles, including admin/cc_manager) so an arbitrary active channel can
        // never be hijacked via AMI Redirect.
        $qs_output = CcAsteriskSnapshot::lines('queue show');
        $found_queue = null;
        $cur_q = '';
        foreach ($qs_output as $qline) {
            $qclean = (string) preg_replace("/\x1b\[[0-9;]*[a-zA-Z]/", "", (string) $qline);
            if (preg_match('/^([a-zA-Z0-9_-]+)\s+has\s+\d+\s+calls/i', trim($qclean), $qm)) {
                $cur_q = $qm[1];
            }
            if ($cur_q !== '' && preg_match('/^\d+\.\s+(\S+)/', trim($qclean), $cm) && $cm[1] === $target_channel) {
                $found_queue = $cur_q;
                break;
            }
        }
        if ($found_queue === null) {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_not_waiting')]);
            exit;
        }

        // Non-admins may only pick up calls from queues within their mutating scope
        // (forMutation=true prevents multi-role read_only_admin from escalating scope).
        if (!userHasRole('admin')) {
            $allowed_queues = CcBoardRepository::liveVisibleQueues($user, $user_ext, true);
            if ($allowed_queues !== null && !in_array($found_queue, $allowed_queues, true)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => t('api_cc.err_not_member')]);
                exit;
            }
        }

        $res = sendAMICommand("Action: Redirect\r\nChannel: $target_channel\r\nContext: cc-internal\r\nExten: $user_ext\r\nPriority: 1\r\n\r\n");
        if (!$res || strpos($res, 'Response: Success') === false) {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_taken')]);
            exit;
        }

        echo json_encode(['success' => true, 'message' => sprintf(t('api_cc.picked_up'), $user_ext)]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    exit;
}
