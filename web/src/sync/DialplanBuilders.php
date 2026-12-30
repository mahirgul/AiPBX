<?php
/**
 * Dialplan generation helpers (shared "builder" functions)
 *
 * Line-generating functions SHARED by the inbound/outbound/general dialplan
 * generators and SyncIVRs/SyncTimeConditions.
 *
 * Sub-modules:
 * - DialplanExtensionBuilder.php: DND, call forwarding, mobile push wait & extension dialing
 * - DialplanDestinationBuilder.php: Destination routing & call center fallback lines
 */

require_once __DIR__ . '/../file_helper.php';
require_once __DIR__ . '/../asterisk_helper.php';
require_once __DIR__ . '/DialplanLines.php';
require_once __DIR__ . '/DialplanExtensionBuilder.php';
require_once __DIR__ . '/DialplanDestinationBuilder.php';

/**
 * Catch-all patterns used instead of '_.'.
 *
 * Asterisk warns about '_.' on every reload: it also matches the special
 * extensions (h, i, t, ...), so a hangup could run a catch-all block. These
 * two match every number '_.' was meant for: anything starting with a digit,
 * '+', '*' or '#' (a DID like +4930..., a dialled 0090..., a *code), with
 * one character ('.' needs at least one more, hence the first pattern) or more.
 */
const CATCH_ALL_EXTEN_PATTERNS = ['_[0-9+*#]', '_[0-9+*#].'];

/**
 * One catch-all block per pattern in CATCH_ALL_EXTEN_PATTERNS.
 *
 * @param string $first     application of priority 1, e.g. "NoOp(...)"
 * @param string $sameLines further " same => n,..." lines (newline-terminated)
 */
function buildCatchAllExtensions(string $first, string $sameLines = ''): string {
    $out = '';
    foreach (CATCH_ALL_EXTEN_PATTERNS as $pattern) {
        $out .= "exten => {$pattern},1,{$first}\n" . $sameLines;
    }
    return $out;
}

/**
 * Trunk outbound dialed number normalization (Roadmap 2.4):
 * Transforms the destination number to the carrier's required format.
 * E.g., strip '+90' and add '0': +905321234567 -> 05321234567.
 * Or prepend carrier prefix: 532... -> 0532...
 * With a country ('e164' => ['cc', 'trunk', 'intl']) the result then goes through [sub-e164].
 */
function buildTrunkCarrierDialLine(?array $carrierNorm): string {
    if (!$carrierNorm) {
        return " same => n,Set(AIPBX_TRUNK_DIAL=\${AIPBX_DIAL_TARGET})\n";
    }
    $strip = preg_replace('/[^0-9+*#]/', '', (string)($carrierNorm['strip'] ?? ''));
    $add = preg_replace('/[^0-9+*#]/', '', (string)($carrierNorm['add'] ?? ''));
    $e164 = $carrierNorm['e164'] ?? null;
    $e164Lines = is_array($e164)
        ? " same => n,Gosub(sub-e164,s,1(\${AIPBX_TRUNK_DIAL},{$e164['cc']},{$e164['trunk']},{$e164['intl']}))\n"
          . " same => n,Set(AIPBX_TRUNK_DIAL=\${GOSUB_RETVAL})\n"
        : '';

    if ($strip === '' && $add === '') {
        return " same => n,Set(AIPBX_TRUNK_DIAL=\${AIPBX_DIAL_TARGET})\n" . $e164Lines;
    }

    $lines = " same => n,Set(AIPBX_TRUNK_DIAL=\${AIPBX_DIAL_TARGET})\n";
    if ($strip !== '') {
        $len = strlen($strip);
        $lines .= " same => n,ExecIf(\$[\"\${AIPBX_TRUNK_DIAL:0:{$len}}\" = \"{$strip}\"]?Set(AIPBX_TRUNK_DIAL={$add}\${AIPBX_TRUNK_DIAL:{$len}}))\n";
    } elseif ($add !== '') {
        $lines .= " same => n,Set(AIPBX_TRUNK_DIAL={$add}\${AIPBX_TRUNK_DIAL})\n";
    }
    return $lines . $e164Lines;
}

/**
 * What buildTrunkCarrierDialLine() needs for a trunk's E.164 country; null for none or an unknown
 * code. The digit filter keeps a value edited in the database out of the dialplan.
 *
 * @return array{cc: string, trunk: string, intl: string}|null
 */
function trunkE164Plan(string $country): ?array {
    $cc = (string)preg_replace('/[^0-9]/', '', $country);
    if ($cc === '') {
        return null;
    }
    require_once dirname(__DIR__) . '/services/DialplanRuleService.php';
    $plan = DialplanRuleService::getDialPlan($cc);
    if ($plan === null) {
        return null;
    }
    return [
        'cc' => $cc,
        'trunk' => (string)preg_replace('/[^0-9]/', '', $plan['trunk']),
        'intl' => (string)preg_replace('/[^0-9]/', '', $plan['intl']),
    ];
}

/**
 * The number as [sub-e164] sends it. Kept beside the dialplan that does the same, and
 * assets/js/trunks.js previews it with the same steps.
 *
 * Short numbers (emergency, services) and anything that is not plain digits stay as they are. A
 * number starting with the country code counts as complete, which is a guess for a national number
 * that happens to start with those digits and is dialled without its national prefix.
 */
function e164DialNumber(string $number, string $cc, string $trunk, string $intl): string {
    if (strlen($number) < 7 || !ctype_digit($number)) {
        return $number;
    }
    if ($intl !== '' && str_starts_with($number, $intl)) {
        return '+' . substr($number, strlen($intl));
    }
    if ($trunk !== '' && str_starts_with($number, $trunk)) {
        return "+{$cc}" . substr($number, strlen($trunk));
    }
    return str_starts_with($number, $cc) ? "+{$number}" : "+{$cc}{$number}";
}

/** The subroutine behind e164DialNumber(): ARG1 number, ARG2 country code, ARG3 national prefix, ARG4 international prefix. */
function buildE164Subroutine(): string {
    return "; ---- E.164 for trunks that want it ----\n"
        . "[sub-e164]\n"
        . "exten => s,1,Set(LOCAL(n)=\${ARG1})\n"
        . " same => n,GotoIf(\$[\${LEN(\${n})} < 7]?done)\n"
        . " same => n,GotoIf(\${REGEX(\"^[0-9]+\$\" \${n})}?:done)\n"
        . " same => n,GotoIf(\$[\"\${ARG4}\" != \"\" & \"\${n:0:\${LEN(\${ARG4})}}\" = \"\${ARG4}\"]?intl)\n"
        . " same => n,GotoIf(\$[\"\${ARG3}\" != \"\" & \"\${n:0:\${LEN(\${ARG3})}}\" = \"\${ARG3}\"]?national)\n"
        . " same => n,GotoIf(\$[\"\${n:0:\${LEN(\${ARG2})}}\" = \"\${ARG2}\"]?complete)\n"
        . " same => n,Set(LOCAL(n)=+\${ARG2}\${n})\n"
        . " same => n,Goto(done)\n"
        . " same => n(intl),Set(LOCAL(n)=+\${n:\${LEN(\${ARG4})}})\n"
        . " same => n,Goto(done)\n"
        . " same => n(national),Set(LOCAL(n)=+\${ARG2}\${n:\${LEN(\${ARG3})}})\n"
        . " same => n,Goto(done)\n"
        . " same => n(complete),Set(LOCAL(n)=+\${n})\n"
        . " same => n(done),Return(\${n})\n\n";
}

/**
 * Trunk outbound caller ID normalization: keep the last N digits, then prepend.
 * E.g. keep 4 + prepend 90370418: 7840 → 903704187840.
 */
function buildTrunkCidNormalizeLine($norm) {
    $keep = intval($norm['keep_last'] ?? 0);
    $prepend = preg_replace('/[^0-9+]/', '', (string)($norm['prepend'] ?? ''));
    if ($keep <= 0 && $prepend === '') {
        return '';
    }
    static $cidNormSeq = 0;
    $skip = 'cid_norm_skip_' . (++$cidNormSeq);
    $core = $keep > 0 ? "\${CALLERID(num):-{$keep}}" : "\${CALLERID(num)}";
    return " same => n,GotoIf(\$[\${LEN(\${CALLERID(num)})} = 0]?{$skip})\n"
        . " same => n,Set(CALLERID(num)={$prepend}{$core})\n"
        . " same => n({$skip}),NoOp()\n";
}

/**
 * Generates the CALLERID(num) line for one outbound route attempt (trunk entry).
 * The route's override for this trunk wins if set; otherwise the calling
 * extension's own internal/external CID preference is used (PJSIP endpoint set_var: CID_INTERNAL/CID_EXTERNAL,
 * see SyncExtensions.php). If both are empty the current CALLERID(num) stays.
 *
 * Display name (CALLERID(name)): when pbx_trunks.send_caller_name is off
 * (trunk settings, user request 2026-08-31) it is explicitly cleared on calls
 * leaving through this route/trunk — normally the name inherited from the
 * calling extension's own SIP client/endpoint identity went all the way to the
 * trunk; this line cuts that. When on, nothing is touched (the old behaviour
 * stays). NOTE: fax calls (FaxSendService::submitCallFile()) NEVER look at this
 * setting and are always nameless — a separate origination path outside the
 * scope of this function.
 */
function buildTrunkCallerIdLine($trunk_entry, $is_internal) {
    $lines = '';
    // A carrier may want the leading + (A1, Twilio).
    $override = cleanRoutePrefix((string) ($trunk_entry['callerid_override'] ?? ''));
    $trunk_name = trim($trunk_entry['trunk_name'] ?? '');

    $trunk_cid = '';
    $send_name = 1;
    if ($trunk_name !== '') {
        $t_stmt = getDB()->prepare("SELECT outbound_caller_id, send_caller_name, from_user FROM pbx_trunks WHERE trunk_name = ?");
        $t_stmt->execute([$trunk_name]);
        $t_row = $t_stmt->fetch(PDO::FETCH_ASSOC);
        if ($t_row) {
            $trunk_cid = cleanRoutePrefix((string) ($t_row['outbound_caller_id'] ?? ''));
            if ($trunk_cid === '' && !empty($t_row['from_user'])) {
                $trunk_cid = cleanRoutePrefix((string) ($t_row['from_user'] ?? ''));
            }
            $send_name = intval($t_row['send_caller_name'] ?? 1);
        }
    }

    if ($is_internal) {
        if (!empty($override)) {
            $lines .= " same => n,Set(CALLERID(num)={$override})\n";
        } else {
            $lines .= " same => n,Set(CALLERID(num)=\${IF(\$[\"\${CID_INTERNAL}\" != \"\"]?\${CID_INTERNAL}:\${CALLERID(num)})})\n";
        }
    } else {
        // External call. The route's override means what it says: it beats the user's
        // number and the trunk's. Without one, the user's sys_users.cid_external
        // (CID_EXTERNAL), then the trunk's number. On transit calls (a call coming in
        // from another trunk) the caller's number is kept in every case.
        $transit_check = "\$[\"\${CDR(inbound_trunk)}\" = \"\"]";
        if (!empty($override)) {
            $lines .= " same => n,ExecIf({$transit_check}?Set(CALLERID(num)={$override}))\n";
        } elseif (!empty($trunk_cid)) {
            $lines .= " same => n,ExecIf({$transit_check}?Set(CALLERID(num)=\${IF(\$[\"\${CID_EXTERNAL}\" != \"\"]?\${CID_EXTERNAL}:{$trunk_cid})}))\n";
        } else {
            $lines .= " same => n,ExecIf(\$[\"\${CID_EXTERNAL}\" != \"\"]?Set(CALLERID(num)=\${CID_EXTERNAL}))\n";
        }
    }

    if (!$send_name) {
        $lines .= " same => n,Set(CALLERID(name)=)\n";
    }

    return $lines;
}

/**
 * Dial permission check at the top of every outbound route. A dialled number
 * that is not only 0-9 * # + is refused first: `&` in it added a second
 * channel to Dial() and `,` shifted the Gosub arguments, both past the
 * permission rules. The comparison is on lengths, so no character of the
 * number ever lands inside the expression.
 */
function dialPermissionCheckLines(): string
{
    return " same => n,GotoIf(\$[\${LEN(\${FILTER(0-9*#+,\${EXTEN})})} != \${LEN(\${EXTEN})}]?sub-permission-denied,s,1)\n"
        . " same => n,Gosub(sub-check-dial-permission,s,1(\${EXTEN}))\n";
}

/**
 * [cc-device]: the first leg of a click-to-call that rings one device of the user's own
 * extension (buildOriginateCommand with $device): sip-<ext> only the desk phone, mob-<ext> only
 * the mobile app. An app that is not registered is woken by push first and given the same wait
 * as an incoming call (push_wait_seconds), when push is on and some app can receive it. The
 * device shows the number about to be called.
 */
function buildCallFromDeviceContext(PDO $db): string
{
    $c = "; Click-to-call from one device of the user's own extension\n";
    $c .= "[cc-device]\n";
    $c .= "exten => _sip-X.,1,NoOp(Click-to-call from the desk phone of \${EXTEN:4})\n";
    $c .= " same => n,ExecIf(\$[\"\${SAVED_DST}\" != \"\"]?Set(CALLERID(all)=\${FILTER(0-9+*#,\${SAVED_DST})} <\${FILTER(0-9+*#,\${SAVED_DST})}>))\n";
    $c .= " same => n,Set(C_DEV=\${PJSIP_DIAL_CONTACTS(\${EXTEN:4}-sip)})\n";
    $c .= " same => n,GotoIf(\$[\"\${C_DEV}\" = \"\"]?none)\n";
    $c .= " same => n,Dial(\${C_DEV},30)\n";
    $c .= " same => n(none),Hangup()\n";
    $c .= "exten => _mob-X.,1,NoOp(Click-to-call from the mobile app of \${EXTEN:4})\n";
    $c .= " same => n,ExecIf(\$[\"\${SAVED_DST}\" != \"\"]?Set(CALLERID(all)=\${FILTER(0-9+*#,\${SAVED_DST})} <\${FILTER(0-9+*#,\${SAVED_DST})}>))\n";
    $c .= " same => n,Set(C_DEV=\${PJSIP_DIAL_CONTACTS(\${EXTEN:4}-mob-webrtc)})\n";
    $pushOn = (string) getSystemSetting('push_enabled', '0') === '1'
        && ((string) getSystemSetting('push_provider', 'none') !== 'none' || (string) getSystemSetting('push_apns_enabled', '0') === '1');
    if ($pushOn) {
        $pushOn = (bool) $db->query("SELECT 1 FROM sys_mobile_devices WHERE is_active = 1 AND ((fcm_token IS NOT NULL AND fcm_token <> '') OR voip_token IS NOT NULL) AND push_type <> 'none' LIMIT 1")->fetchColumn();
    }
    if ($pushOn) {
        $wait = max(3, min(30, intval(getSystemSetting('push_wait_seconds', '15'))));
        $waitSteps = $wait * 2;
        $c .= " same => n,GotoIf(\$[\"\${C_DEV}\" != \"\"]?dial)\n";
        $c .= " same => n,System(/usr/local/bin/push_dispatcher.php \${FILTER(0-9,\${EXTEN:4})} \"\${FILTER(0-9+,\${CALLERID(num)})}\" \"\${FILTER(a-zA-Z0-9 ._+-,\${CALLERID(name)})}\" &)\n";
        $c .= " same => n,Set(PUSH_WAIT={$waitSteps})\n";
        $c .= " same => n(wait),GotoIf(\$[0\${PUSH_WAIT} <= 0]?dial)\n";
        $c .= " same => n,Wait(0.5)\n";
        $c .= " same => n,Set(C_DEV=\${PJSIP_DIAL_CONTACTS(\${EXTEN:4}-mob-webrtc)})\n";
        $c .= " same => n,GotoIf(\$[\"\${C_DEV}\" != \"\"]?dial)\n";
        $c .= " same => n,Set(PUSH_WAIT=\$[0\${PUSH_WAIT} - 1])\n";
        $c .= " same => n,Goto(wait)\n";
    }
    $c .= " same => n(dial),GotoIf(\$[\"\${C_DEV}\" = \"\"]?none)\n";
    $c .= " same => n,Dial(\${C_DEV},30)\n";
    $c .= " same => n(none),Hangup()\n\n";
    return $c;
}

/**
 * [sub-mob-push-wake]: parallel Local leg used when an extension has online desk/web phones
 * AND an offline push-enabled mobile app. Desk/web phones ring immediately while this leg
 * polls for the mobile contact every 0.5s after push_dispatcher.php fires and dials it as
 * soon as the iOS/Android app wakes and registers.
 */
function buildMobilePushWakeContext(): string
{
    $wait = max(3, min(30, intval(getSystemSetting('push_wait_seconds', '15'))));
    $waitSteps = $wait * 2;
    $c = "; Parallel mobile push-wake dial leg (multi-device extensions)\n";
    $c .= "[sub-mob-push-wake]\n";
    $c .= "exten => _X.,1,NoOp(Parallel mobile push wake for \${EXTEN})\n";
    $c .= " same => n,Set(W_EXT=\${FILTER(0-9,\${EXTEN})})\n";
    $c .= " same => n,GotoIf(\$[\"\${W_EXT}\" = \"\"]?done)\n";
    $c .= " same => n,Set(C_MOB=\${PJSIP_DIAL_CONTACTS(\${W_EXT}-mob-webrtc)})\n";
    $c .= " same => n,GotoIf(\$[\"\${C_MOB}\" != \"\"]?dial)\n";
    $c .= " same => n,Set(PUSH_WAIT={$waitSteps})\n";
    $c .= " same => n(loop),GotoIf(\$[0\${PUSH_WAIT} <= 0]?done)\n";
    $c .= " same => n,Wait(0.5)\n";
    $c .= " same => n,Set(C_MOB=\${PJSIP_DIAL_CONTACTS(\${W_EXT}-mob-webrtc)})\n";
    $c .= " same => n,GotoIf(\$[\"\${C_MOB}\" != \"\"]?dial)\n";
    $c .= " same => n,Set(PUSH_WAIT=\$[0\${PUSH_WAIT} - 1])\n";
    $c .= " same => n,Goto(loop)\n";
    $c .= " same => n(dial),Dial(\${C_MOB},30,tTb(sub-callee-jb^s^1))\n";
    $c .= " same => n(done),Hangup()\n\n";
    return $c;
}
