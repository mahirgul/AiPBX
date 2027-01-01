<?php
/** Shared AMI call control for authenticated phone and agent actions. */

/** The devices a click-to-call can start from: '' every device of the extension, 'sip' the desk phone, 'mob' the app. */
const CALL_FROM_DEVICES = ['', 'sip', 'mob'];

/**
 * True when the user's allowed_phone_mode permits starting a click-to-call from $device
 * ('' = extension default, 'sip' = desk phone, 'mob' = mobile app).
 */
function userAllowedCallDevice(PDO $db, int $userId, string $device): bool
{
    if ($device === '') {
        return true;
    }
    if (!in_array($device, CALL_FROM_DEVICES, true) || $userId <= 0) {
        return false;
    }
    require_once dirname(__DIR__) . '/helpers.php';
    $st = $db->prepare('SELECT allowed_phone_mode FROM sys_users WHERE id = ?');
    $st->execute([$userId]);
    $raw = $st->fetchColumn();
    if ($raw === false) {
        return false;
    }
    $modes = parsePhoneModes((string) $raw);
    return $device === 'sip' ? in_array('sip', $modes, true) : in_array('mobil', $modes, true);
}

/**
 * Which of the user's own devices can place a call now, for the web phone's "call from" icons:
 * the browser phone when the user may use it, the desk phone when it is registered, the app
 * when it is registered or push can wake it. Each needs its phone mode (My Phone, System Users).
 *
 * @param array<string, string> $statuses AsteriskHelper::getPJSIPStatuses()
 * @return array{web: bool, sip: bool, mob: bool}
 */
function ownCallDevices(PDO $db, int $userId, string $ext, array $statuses): array
{
    require_once dirname(__DIR__) . '/helpers.php';
    require_once dirname(__DIR__) . '/asterisk_helper.php';
    $st = $db->prepare('SELECT allowed_phone_mode FROM sys_users WHERE id = ?');
    $st->execute([$userId]);
    $modes = parsePhoneModes(($m = $st->fetchColumn()) === false ? null : (string) $m);
    $ep = AsteriskHelper::endpointStatuses($statuses, $ext);
    $up = static fn(?string $raw): bool => in_array(AsteriskHelper::classifyStatus($raw), ['idle', 'busy'], true);
    $mob = in_array('mobil', $modes, true) && $up($ep['mobile']);
    if (!$mob && in_array('mobil', $modes, true) && $ext !== ''
        && (string) getSystemSetting('push_enabled', '0') === '1'
        && ((string) getSystemSetting('push_provider', 'none') !== 'none' || (string) getSystemSetting('push_apns_enabled', '0') === '1')) {
        $d = $db->prepare("SELECT 1 FROM sys_mobile_devices WHERE extension = ? AND is_active = 1 AND ((fcm_token IS NOT NULL AND fcm_token <> '') OR voip_token IS NOT NULL) AND push_type <> 'none' LIMIT 1");
        $d->execute([$ext]);
        $mob = (bool) $d->fetchColumn();
    }
    return [
        'web' => in_array('web', $modes, true),
        'sip' => in_array('sip', $modes, true) && $up($ep['sip']),
        'mob' => $mob,
    ];
}

/**
 * Where a call started by this agent goes out and what it may dial: the context of
 * the agent's outbound route group and the agent's permission group. A call made
 * and a call transferred use the same pair.
 *
 * @return array{0: string, 1: int} [context, permission group]
 */
function agentDialScope(array $user, PDO $db): array
{
    $group = max(1, intval($user['outbound_group'] ?? 1));
    // getCurrentUser() does not select the column, so read it when needed.
    $perm = intval($user['permission_group_id'] ?? 0);
    if ($perm < 1 && !empty($user['id'])) {
        $st = $db->prepare('SELECT permission_group_id FROM sys_users WHERE id = ?');
        $st->execute([intval($user['id'])]);
        $perm = intval($st->fetchColumn());
    }
    return [$group > 1 ? "from-internal-web-{$group}" : 'from-internal-web', max(1, $perm)];
}

/**
 * Builds the AMI Originate command for click-to-call.
 *
 * The Local channel leg carries no endpoint variables, so the caller's
 * permission group must travel as an inheriting (__-prefixed) variable:
 * without it sub-check-dial-permission saw an empty group and let every
 * restricted extension call barred destinations through this API.
 *
 * $device chooses which of the user's own devices rings first: '' all of them (the extension,
 * as dialled from another phone), 'sip' only the desk phone, 'mob' only the mobile app, woken
 * by push when it is asleep (context cc-device, SyncGeneralDialplan).
 */
function buildOriginateCommand(string $user_ext, string $to, string $outbound_context, int $perm_group, int $automaticCallbackId = 0, int $automaticAttempt = 0, string $device = ''): string
{
    if (!in_array($device, CALL_FROM_DEVICES, true)) {
        throw new InvalidArgumentException('Unknown device for an originated call');
    }
    foreach ([$user_ext, $to, $outbound_context] as $field) {
        if (strpbrk($field, "\r\n\0") !== false) {
            throw new InvalidArgumentException('Control characters are not allowed in AMI Originate fields');
        }
    }
    $perm_group = max(1, $perm_group);
    if ($automaticCallbackId > 0) {
        require_once __DIR__ . '/QueueCallbackService.php';
        $channel = 'Local/' . $automaticCallbackId . '-' . $user_ext . '@' . QueueCallbackService::AUTO_AGENT_CONTEXT . '/n';
        $context = QueueCallbackService::AUTO_OUTBOUND_CONTEXT;
    } else {
        $channel = $device === '' ? "Local/$user_ext@cc-internal" : "Local/$device-$user_ext@cc-device";
        $context = $outbound_context;
    }
    return "Action: Originate\r\n" .
           "Channel: $channel\r\n" .
           "Context: $context\r\n" .
           "Exten: $to\r\n" .
           "Priority: 1\r\n" .
           "Async: true\r\n" .
           ($automaticCallbackId > 0 ? "Timeout: 25000\r\n" : '') .
           // One device rings up to 30 s, the app after up to 30 s of push wake-up (cc-device).
           ($automaticCallbackId === 0 && $device !== '' ? "Timeout: 65000\r\n" : '') .
           "CallerID: Agent $user_ext <$user_ext>\r\n" .
           "Variable: __SAVED_DST=$to\r\n" .
           "Variable: __PERMISSION_GROUP_ID=$perm_group\r\n" .
           ($automaticCallbackId > 0 ? "Variable: __AIPBX_AUTO_CB_ID=$automaticCallbackId\r\n" .
               "Variable: __AIPBX_AUTO_CB_ATTEMPT=$automaticAttempt\r\n" .
               "Variable: __AIPBX_AUTO_CB_CONTEXT=$outbound_context\r\n" : '') .
           "\r\n";
}

/**
 * Finds the REAL active channel names of an extension in the dual-endpoint
 * architecture. There is NO "PJSIP/<ext>" channel — the real names look like
 * PJSIP/<ext>-sip-XXXXXXXX, PJSIP/<ext>-webrtc-XXXXXXXX or Local/<ext>@....
 * Note: the AMI CoreShowChannels action is NOT in the manager user's
 * restricted privilege class (read=originate,call) (it returns "Permission
 * denied") — instead of widening the privileges, the CLI is used (through the
 * OS user; the first field, the channel name, is stable across Asterisk
 * versions).
 */
function findAgentChannels($ext, ?array $lines = null) {
    $ext = preg_replace('/[^0-9]/', '', (string) $ext);
    if ($ext === '') return [];

    if ($lines === null) {
        require_once dirname(__DIR__) . '/asterisk_helper.php';
        $res = AsteriskHelper::execCLI('core show channels concise');
        $raw = (string) ($res['output'] ?? '');
        $lines = $raw !== '' ? explode("\n", str_replace("\r\n", "\n", $raw)) : [];
    }
    $channels = [];
    $pattern = '#^(PJSIP/' . preg_quote($ext, '#') . '-(sip|webrtc|mob-webrtc)-|Local/' . preg_quote($ext, '#') . '@)#';
    foreach ($lines as $line) {
        $chan = explode('!', $line)[0];
        if ($chan !== '' && preg_match($pattern, $chan)) {
            $channels[] = $chan;
        }
    }
    return $channels;
}

/**
 * Finds the CALLER's channel for a transfer.
 *
 * The bug measured on 2026-09-15: the transfer Redirected the AGENT's
 * channel. A single-channel Redirect pulls that channel out of the bridge;
 * the caller is left alone, drops out of Queue() and hangs up in the `h`
 * extension. In the live log the caller got Hangup in the same second the
 * agent went to 8915.
 *
 * The difficulty: queue calls get a Local channel pair in between, which is
 * not optimized away (because of MixMonitor + Queue 'tT'):
 *
 *   bridge A:  PJSIP/3002-webrtc  +  Local/3002@from-internal-pbx;2
 *   bridge B:  Local/3002@from-internal-pbx;1  +  PJSIP/ccisgw   <- caller
 *
 * So the bridge chain is walked across the Local pair.
 *
 * @param string     $ext   the agent's extension
 * @param array|null $lines "core show channels concise" lines (for tests)
 * @param string|null $agentChannel when supplied, match this exact device leg in a two-party call
 * @return string|null the caller's channel name, null if not found
 */
function findCallerChannelForAgent($ext, $lines = null, ?string $agentChannel = null) {
    $ext = preg_replace('/[^0-9]/', '', $ext);
    if ($ext === '') return null;

    if ($lines === null) {
        require_once dirname(__DIR__) . '/asterisk_helper.php';
        $res = AsteriskHelper::execCLI('core show channels concise');
        $raw = (string) ($res['output'] ?? '');
        $lines = $raw !== '' ? explode("\n", str_replace("\r\n", "\n", $raw)) : [];
    }

    // "core show channels concise" has 14 columns separated by '!'
    // (see Asterisk main/cli.c CONCISE_FORMAT_STRING): [12] is the bridge id.
    $kopru = [];
    $bridgeMembers = [];
    foreach ($lines as $l) {
        $c = explode('!', $l);
        if (count($c) < 14 || $c[0] === '') continue;
        $kopru[$c[0]] = $c[12];
        if ($c[12] !== '') $bridgeMembers[$c[12]][] = $c[0];
    }

    $bridgePeer = function ($channel) use ($kopru, $bridgeMembers, $agentChannel) {
        $b = $kopru[$channel] ?? '';
        if ($b === '') return null;
        if ($agentChannel !== null && count($bridgeMembers[$b] ?? []) !== 2) return null;
        foreach ($bridgeMembers[$b] ?? [] as $k) {
            if ($k !== $channel) return $k;
        }
        return null;
    };

    $devicePattern = '#^PJSIP/' . preg_quote($ext, '#') . '-(sip|webrtc|mob-webrtc)-#';
    $ownPattern = '#^(PJSIP/' . preg_quote($ext, '#') . '-|Local/' . preg_quote($ext, '#') . '@)#';

    foreach (array_keys($kopru) as $channel) {
        if ($agentChannel !== null && $channel !== $agentChannel) continue;
        if (!preg_match($devicePattern, $channel)) continue;

        $es = $bridgePeer($channel);
        if ($es === null) continue;

        // If a Local pair sits in between, move on to the other half's bridge.
        if (preg_match('#^(Local/.*);2$#', $es, $m)) {
            $es = $bridgePeer($m[1] . ';1');
            if ($es === null) continue;
        }

        // The agent's own legs cannot be the caller.
        if (preg_match($ownPattern, $es)) continue;

        return $es;
    }

    return null;
}

function redirectAgentCaller(string $caller, string $target, array $user, PDO $db, ?callable $amiSender = null): bool
{
    if (strpbrk($caller, "\r\n\0") !== false || strpbrk($target, "\r\n\0") !== false) {
        return false;
    }
    [$context, $permissionGroup] = agentDialScope($user, $db);
    if ($context === 'from-internal-web') {
        $context = 'cc-internal';
    }
    $send = $amiSender ?? 'sendAMICommand';
    $response = $send("Action: Setvar\r\nChannel: $caller\r\nVariable: __PERMISSION_GROUP_ID\r\nValue: $permissionGroup\r\n\r\n");
    if (!$response || !str_contains($response, 'Response: Success')) {
        return false;
    }
    $response = $send("Action: Redirect\r\nChannel: $caller\r\nContext: $context\r\nExten: $target\r\nPriority: 1\r\n\r\n");
    return $response && str_contains($response, 'Response: Success');
}

function parkedSlotForChannel(string $events, string $channel): ?string
{
    foreach (preg_split('/\r?\n\r?\n/', $events) as $event) {
        if (preg_match('/^Event: ParkedCall\r?$/m', $event)
            && preg_match('/^ParkeeChannel: ' . preg_quote($channel, '/') . '\r?$/m', $event)
            && preg_match('/^ParkingSpace: ([0-9]{1,8})\r?$/m', $event, $slot)) {
            return $slot[1];
        }
    }
    return null;
}

function sendAMICommand($cmd, ?string $completionEvent = null) {
    // AMI credentials come from the config.php constants via /etc/ai-pbx.env
    $fp = @fsockopen(AMI_HOST, AMI_PORT, $errno, $errstr, 3);
    if (!$fp) return false;

    stream_set_timeout($fp, 3);
    $ami_user = AMI_USER;
    $ami_pass = AMI_PASS;

    fputs($fp, "Action: Login\r\nUsername: {$ami_user}\r\nSecret: {$ami_pass}\r\nEvents: off\r\n\r\n");

    $authenticated = false;
    $start = time();
    while (!feof($fp) && (time() - $start < 3)) {
        $line = fgets($fp, 4096);
        if ($line === false) {
            break;
        }
        if (strpos($line, 'Response: Success') !== false) {
            $authenticated = true;
        }
        if (trim($line) === '' && $authenticated) {
            break;
        }
    }

    if (!$authenticated) {
        fclose($fp);
        return false;
    }

    fputs($fp, $cmd);
    $response = "";
    $start = time();
    $saw_event = false;
    $saw_complete = false;
    while (!feof($fp) && (time() - $start < 3)) {
        $line = fgets($fp, 4096);
        if ($line === false) {
            break;
        }
        $response .= $line;
        if (stripos($line, 'Event:') === 0) {
            $saw_event = true;
            if ($completionEvent === null ? stripos($line, 'Complete') !== false : trim($line) === 'Event: ' . $completionEvent) {
                $saw_complete = true;
            }
        }
        if (trim($line) === '') {
            // Single-response actions (Originate/Hangup/Redirect etc.): stop at
            // the first empty line. Multi-event actions (CoreShowChannels etc.):
            // keep reading until the "...Complete" event is seen.
            if (!$saw_event && (str_contains($response, 'Response: Error')
                || ($completionEvent === null && str_contains($response, 'Response:')))) {
                break;
            }
            if ($saw_complete) {
                break;
            }
        }
    }

    fputs($fp, "Action: Logoff\r\n\r\n");
    fclose($fp);
    return $response;
}
