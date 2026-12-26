<?php
require_once __DIR__ . '/DialplanRecording.php';
require_once __DIR__ . '/ConfWriter.php';

require_once dirname(__DIR__) . '/secret_box.php';
require_once dirname(__DIR__) . '/services/TrunkService.php';
require_once dirname(__DIR__) . '/services/PrivacyService.php';
require_once dirname(__DIR__) . '/services/TrunkUsageService.php';
/**
 * Sync Outbound Routes Dialplan (/etc/asterisk/pbx/extensions_outbound.conf)
 */
/*
 * The `b` option of MixMonitor is NOT USED.
 *
 * `b` starts writing only after the call is bridged; announcements, ringing
 * and keypresses are not recorded. It does not even do what one expects: if
 * the call is never bridged the file is still created, just EMPTY (44 bytes,
 * a bare WAV header — seen in outbound call recordings on 2026-09-01). So it
 * does not prevent empty files from piling up either.
 */
function syncOutboundDialplan() {
    return withSyncLock('outbound_dialplan', '__syncOutboundDialplanBody');
}

/** Forwarding can return through a trunk, but an ordinary transit call cannot. */
function outboundTrunkHairpinLine(string $trunk, string $refused): string
{
    $cleanTrunk = preg_replace('/[^a-zA-Z0-9_-]/', '', $trunk) ?? '';
    $hp = (string) preg_replace('/([.^$*+?()|{\[\\\\])/', '\\\\$1', $cleanTrunk);
    return " same => n,GotoIf(\$[\"\${CF_HOPS}\" = \"\" & \${REGEX(\"^PJSIP/{$hp}-[0-9a-f]+\$\" \${CHANNEL(name)})}]?{$refused})\n";
}

/** Use the same channel, rate and monthly limit syntax for routed and fallback calls. */
function outboundTrunkLimitLines(string $trunk, int $limit, int $rate, bool $monthly, string $refused): string
{
    if ($limit <= 0 && $rate <= 0 && !$monthly) {
        return '';
    }
    $lines = " same => n,Gosub(sub-trunk-limit,s,1({$trunk},{$limit},{$rate},trunk" . ($monthly ? ',1' : '') . "))\n";
    return $lines . " same => n,GotoIf(\$[\"\${TRUNK_LIMIT}\" != \"\"]?{$refused})\n";
}

/**
 * Pure helper decoding encrypted route PIN codes (supports SecretBox JSON or newline format).
 *
 * @return list<string>
 */
/**
 * [sub-callee-name] (ARG1 = the number called): the address book name of an outside number
 * (Dashboard -> Address Book, the same lookup as an inbound caller's name, api/phonebook_name.php)
 * goes to the caller's phone as the connected line: desk phones show it while the call rings
 * and once it is answered. Fail-open: no answer within a second leaves the display as it was.
 */
function outboundCalleeNameSub(): string
{
    require_once dirname(__DIR__) . '/core/LoopbackAuth.php';
    $key = LoopbackAuth::dialplanToken('phonebook_name');
    $c = "; ---- Address book name of the number called, on the caller's display ----\n";
    $c .= "[sub-callee-name]\n";
    $c .= "exten => s,1,Set(AIPBX_CL_KEEP=)\n";
    $c .= ' same => n,GotoIf($[${LEN(${FILTER(0-9,${ARG1})})} < 5]?done)' . "\n";
    $c .= " same => n,Set(CURLOPT(conntimeout)=1)\n";
    $c .= " same => n,Set(CURLOPT(httptimeout)=1)\n";
    $c .= ' same => n,Set(PB_ANSWER=${CURL(http://127.0.0.1/api/phonebook_name.php?num=${URIENCODE(${FILTER(0-9+,${ARG1})})},_k=' . $key . ')})' . "\n";
    // The prefix is required: an HTTP error page must never reach a display.
    $c .= ' same => n,GotoIf($["${FILTER(A-Z:,${PB_ANSWER:0:5})}" != "NAME:"]?done)' . "\n";
    $c .= ' same => n,Set(CONNECTEDLINE(num,i)=${FILTER(0-9+*#,${ARG1})})' . "\n";
    $c .= ' same => n,Set(CONNECTEDLINE(name)=${PB_ANSWER:5})' . "\n";
    $c .= " same => n,Set(AIPBX_CL_KEEP=I)\n";
    $c .= " same => n(done),Set(CURLOPT(conntimeout)=5)\n";
    $c .= " same => n,Set(CURLOPT(httptimeout)=5)\n";
    $c .= " same => n,Return()\n\n";
    return $c;
}

function decryptOutboundRoutePins(?string $encrypted): array
{
    $encrypted = trim((string) $encrypted);
    if ($encrypted === '') {
        return [];
    }
    $plain = SecretBox::decrypt($encrypted);
    if ($plain === '') {
        return [];
    }
    $decoded = json_decode($plain, true);
    $candidates = is_array($decoded) ? $decoded : (preg_split('/[\r\n,]+/', $plain) ?: []);
    $out = [];
    foreach ($candidates as $c) {
        $pin = trim((string) $c);
        if (preg_match('/^\d{4,12}$/', $pin)) {
            $out[$pin] = $pin;
        }
    }
    return array_values($out);
}

/**
 * Pure helper emitting outbound route PIN Authenticate() dialplan lines with fax bypass.
 *
 * @param list<string> $pins
 */
function outboundRoutePinLines(int $routeId, string $pinFilePath, array $pins): string
{
    $maxDigits = 4;
    foreach ($pins as $pin) {
        $len = strlen($pin);
        if ($len > $maxDigits) {
            $maxDigits = min(12, $len);
        }
    }
    $lines = " same => n,GotoIf(\$[\"\${AIPBX_FAX}\" = \"1\"]?pinok_{$routeId})\n";
    $lines .= " same => n,Answer()\n";
    $lines .= " same => n,Authenticate({$pinFilePath},,{$maxDigits})\n";
    $lines .= " same => n(pinok_{$routeId}),NoOp(Outbound Route {$routeId} PIN verified)\n";
    return $lines;
}

function __syncOutboundDialplanBody() {
    $record_outbound = PrivacyService::settings()['record_outbound'];
    // Trunk channel limits. The route's trunks_json does not have them; the
    // limit is kept on the trunk's own record (pbx_trunks.max_channels).
    $trunk_limits = [];
    $trunk_rates = [];
    $trunk_cid_norm = [];
    $trunk_carrier_norm = [];
    $trunk_headers = [];
    $trunk_monthly = [];
    foreach (getDB()->query("SELECT * FROM pbx_trunks")->fetchAll(PDO::FETCH_ASSOC) as $tm) {
        $tName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($tm['trunk_name'] ?? '')) ?? '';
        if ($tName === '') continue;
        // Monthly limit that refuses calls (TrunkUsageService sets astdb trunkmonth/<trunk>).
        $trunk_monthly[$tName] = TrunkUsageService::limited($tm) && !empty($tm['monthly_block']);
    }
    foreach (getDB()->query("SELECT trunk_name, max_channels, max_calls_per_minute, cid_keep_last, cid_prepend, carrier_strip_prefix, carrier_add_prefix, carrier_e164_country, custom_sip_headers FROM pbx_trunks WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $tl) {
        $tName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($tl['trunk_name'] ?? '')) ?? '';
        if ($tName === '') continue;
        $trunk_limits[$tName] = intval($tl['max_channels']);
        $trunk_rates[$tName] = intval($tl['max_calls_per_minute'] ?? 0);
        $trunk_cid_norm[$tName] = [
            'keep_last' => max(0, min(20, intval($tl['cid_keep_last'] ?? 0))),
            'prepend' => preg_replace('/[^0-9+]/', '', (string)($tl['cid_prepend'] ?? '')),
        ];
        $trunk_carrier_norm[$tName] = [
            'strip' => preg_replace('/[^0-9+*#]/', '', (string)($tl['carrier_strip_prefix'] ?? '')),
            'add' => preg_replace('/[^0-9+*#]/', '', (string)($tl['carrier_add_prefix'] ?? '')),
            'e164' => trunkE164Plan((string)($tl['carrier_e164_country'] ?? '')),
        ];
        $trunk_headers[$tName] = TrunkService::parseSipHeaders((string)($tl['custom_sip_headers'] ?? ''))['lines'];
    }

    $db = getDB();
    $routes = $db->query("SELECT * FROM pbx_outbound_routes WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
    // A configured but disabled route is an explicit restriction, not a fresh install.
    $hasConfiguredRoutes = (int)$db->query('SELECT COUNT(*) FROM pbx_outbound_routes')->fetchColumn() > 0;
    $external_dial_timeout = intval(getSystemSetting('pjsip_external_dial_timeout', '60'));


    // Call normalization switched off as a whole: the per-device contexts stay
    // (the phones point at them), only without rules.
    $dialplan_rules = [];
    if ((string)getSystemSetting('dialplan_rules_enabled', '1') !== '0') {
        try {
            $dialplan_rules = $db->query("SELECT * FROM pbx_dialplan_rules WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            $dialplan_rules = [];
        }
    }

    // Routes are split by group. Every group gets its own context; users can
    // only use the routes of the group they are in.
    //
    // Group 1 is also generated as [from-internal-outbound]: the existing
    // endpoints and the Local/...@from-internal-pbx calls in the queues are
    // bound to this name, so nothing changes on installs without groups.
    $groups = [];
    foreach ($routes as $r) {
        $g = max(1, intval($r['route_group'] ?? 1));
        $groups[$g][] = $r;
    }
    try {
        $userGroups = $db->query("SELECT DISTINCT outbound_group FROM sys_users WHERE outbound_group > 1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($userGroups as $ug) {
            $ug = intval($ug);
            if ($ug > 1 && !isset($groups[$ug])) {
                $groups[$ug] = [];
            }
        }
    } catch (\Exception $e) {}
    if (empty($groups)) {
        $groups[1] = [];
    }
    ksort($groups);

    $conf = "; Native Outbound Dialplan Context (Auto-generated by AI PBX)\n\n";
    // Each route's body is also published as [outbound-route-<id>] (any number),
    // so a destination "outbound route" sends calls straight to that route.
    $route_blocks = [];
    $activePinFiles = [];

    foreach ($groups as $group_no => $group_routes) {
        $conf .= "; ---- Outbound route group {$group_no} ----\n";
        $conf .= "[from-internal-outbound-{$group_no}]\n\n";
        $routes = $group_routes;

    if (!empty($routes)) {
        foreach ($routes as $r) {
            $name = dialplanText($r['route_name']);
            $pattern = preg_replace('/[^0-9NXZnxz.\[\]_!*#+-]/', '', trim($r['match_pattern']));
            if ($pattern === '') {
                continue;
            }
            $prepend = cleanRoutePrefix((string)($r['prepend'] ?? ''));
            $append = preg_replace('/[^0-9]/', '', trim($r['append'] ?? ''));
            $strip_front = intval($r['strip_front'] ?? 0);
            $strip_back = intval($r['strip_back'] ?? 0);
            $is_internal = !empty($r['is_internal']);
            $is_emergency = !empty($r['is_emergency']);
            $geo_uri = trim((string)($r['geolocation_uri'] ?? ''));
            $geo_routing = trim((string)($r['geolocation_routing'] ?? 'yes'));
            if ($geo_uri === '' && $is_emergency) {
                $geo_uri = trim((string)getSystemSetting('emergency_default_geolocation_uri', ''));
            }
            // Also here: rows saved by older versions, and the system setting, were never checked.
            $geo_uri = $geo_uri === '' ? '' : (string)(cleanGeolocationUri($geo_uri) ?? '');

            // Keep the configured order of active trunks. An explicit route
            // with no available trunk must fail instead of using an unrelated one.
            $trunks_raw = json_decode((string) ($r['trunks_json'] ?? ''), true);
            $trunk_chain = [];
            foreach (is_array($trunks_raw) ? $trunks_raw : [] as $trunk) {
                $tn = is_string($trunk['trunk_name'] ?? null)
                    ? (preg_replace('/[^a-zA-Z0-9_-]/', '', $trunk['trunk_name']) ?? '')
                    : '';
                if ($tn === '' || !isset($trunk_limits[$tn])) continue;
                $trunk_chain[] = ['trunk_name' => $tn, 'callerid_override' => trim($trunk['callerid_override'] ?? ''), 'max_channels' => $trunk_limits[$tn]];
            }

            $trunk_label = !empty($trunk_chain) ? implode(' -> ', array_column($trunk_chain, 'trunk_name')) : 'NONE (no defined/active trunk)';
            $block_start = strlen($conf);
            $conf .= "; Outbound Route: {$name} (Pattern: {$pattern} -> Trunk: {$trunk_label})\n";
            $conf .= "exten => {$pattern},1,NoOp(Outbound Call via Route {$name} -> Trunk {$trunk_label})\n";
            $conf .= " same => n,Set(CDR(direction)=outbound)\n";
            if ($is_emergency || $geo_uri !== '') {
                $conf .= " same => n,Set(CDR(accountcode)=EMERGENCY)\n";
                if ($geo_uri !== '') {
                    // In a .conf file a bare semicolon starts a comment.
                    $cleanGeo = '<' . str_replace(';', '\\;', $geo_uri) . '>';
                    $routingVal = ($geo_routing === 'no') ? 'no' : 'yes';
                    $conf .= " same => n,Set(__AIPBX_GEOLOCATION_URI={$cleanGeo})\n";
                    $conf .= " same => n,Set(__AIPBX_GEOLOCATION_ROUTING={$routingVal})\n";
                }
            }
            $conf .= dialPermissionCheckLines();

            $routeId = (int) ($r['id'] ?? 0);
            $pinRequired = !empty($r['pin_required']);
            if ($pinRequired && !$is_emergency && $routeId > 0) {
                $pins = decryptOutboundRoutePins((string) ($r['pin_codes_encrypted'] ?? ''));
                $pinFilePath = ASTERISK_PBX_DIR . "/pinsets/route_{$routeId}.conf";
                $pinContent = !empty($pins) ? (implode("\n", $pins) . "\n") : '';
                if (FileHelper::writeFile($pinFilePath, $pinContent, 'asterisk', 'asterisk', 0640) === false) {
                    $err = error_get_last()['message'] ?? 'unknown error';
                    throw new \Exception(sprintf(t('sync.err_write'), $pinFilePath, $err));
                }
                $activePinFiles[$pinFilePath] = true;
                $conf .= outboundRoutePinLines($routeId, $pinFilePath, $pins);
            }

            if (empty($trunk_chain)) {
                $conf .= " same => n,NoOp(No defined/active trunk for this route)\n";
                $conf .= " same => n,Congestion(10)\n";
                $conf .= " same => n,Hangup(34)\n\n";
                $route_blocks[(int)$r['id']] = [$pattern, substr($conf, $block_start)];
                continue;
            }

            // Number transformation: strip from the front/back first, then add the prefix/suffix.
            // Asterisk ${VAR:offset:length} with a negative length means "N characters from the end".
            $core = "\${EXTEN}";
            if ($strip_front > 0 || $strip_back > 0) {
                $core = ($strip_back > 0) ? "\${EXTEN:{$strip_front}:-{$strip_back}}" : "\${EXTEN:{$strip_front}}";
            }
            $dial_num = $prepend . $core . $append;
            // The address book name of the number called, on the caller's display (not for a fax
            // or an emergency call: nothing may delay those).
            if (!$is_emergency) {
                $conf .= " same => n,GosubIf(\$[\"\${AIPBX_FAX}\" != \"1\"]?sub-callee-name,s,1(\${EXTEN}))\n";
            }
            $conf .= " same => n,Set(AIPBX_DIAL_TARGET={$dial_num})\n";
            // The number after this route's strip and prefix, before any trunk's carrier format:
            // bin/call_events.php (AMI class "user") reports it as the callee of the call.
            $conf .= " same => n,UserEvent(AiPBXOutbound,Number: \${FILTER(0-9+*#,\${AIPBX_DIAL_TARGET})})\n";

            // The CID of the first trunk to try is applied before the recording file name is set.
            // The original caller number is restored before every trunk attempt,
            // so a fallback trunk's normalization does not stack on the previous one.
            $conf .= " same => n,Set(AIPBX_SRC_CID=\${CALLERID(num)})\n";
            $conf .= buildTrunkCallerIdLine($trunk_chain[0], $is_internal);
            $conf .= buildTrunkCidNormalizeLine($trunk_cid_norm[$trunk_chain[0]['trunk_name']] ?? null);

            // A fax sent from the portal (AIPBX_FAX=1, set in its call file) takes
            // the same route but is not recorded: the recording is modem noise.
            // Same as inbound: the privacy opt-out (an inbound call forwarded out keeps
            // it) is honoured, and the recording beep setting applies. Outbound
            // recording itself can be switched off (Privacy page).
            // A user's own choice (endpoint set_var AIPBX_REC_POLICY) wins over the system setting.
            $policySkip = $record_outbound ? '"${AIPBX_REC_POLICY}" = "never"' : '"${AIPBX_REC_POLICY}" != "always"';
            $conf .= " same => n,GotoIf(\$[\"\${AIPBX_FAX}\" = \"1\" | \"\${PRIVACY_NO_RECORD}\" = \"1\" | \"\${MIXMONITOR_FILENAME}\" != \"\" | {$policySkip}]?norec)\n";
            $conf .= " same => n,Set(REC_FILE=" . dialplanRecordingPath('outbound', $dial_num) . ")\n";
            $conf .= " same => n,MixMonitor(\${REC_FILE}" . PrivacyService::mixMonitorOptionSuffix() . ")\n";
            $conf .= " same => n,Set(CDR(userfield)=\${MIXMONITOR_FILENAME})\n";
            $conf .= " same => n(norec),NoOp()\n";
            $conf .= " same => n,Set(CHANNEL(accountcode)=\${CALLERID(num)})\n";

            // Try in order: when a trunk returns CHANUNAVAIL/CONGESTION, move on to the next.
            // Every attempt applies its own trunk's CID (the first one was applied above already).
            $count = count($trunk_chain);
            foreach ($trunk_chain as $idx => $t) {
                $step = $idx + 1;
                if ($idx > 0) {
                    $conf .= " same => n(try{$step}),NoOp(Trying trunk {$t['trunk_name']})\n";
                    $conf .= " same => n,Set(CALLERID(num)=\${AIPBX_SRC_CID})\n";
                    $conf .= buildTrunkCallerIdLine($t, $is_internal);
                    $conf .= buildTrunkCidNormalizeLine($trunk_cid_norm[$t['trunk_name']] ?? null);
                }
                // Trunk channel limit. `max_channels` was entered in the panel
                // and saved to the database but NEVER reached the dialplan:
                // calls were unlimited although "at most N channels" was set
                // (2026-09-01 field audit).
                //
                // The GROUP counter is per channel; Asterisk drops it itself
                // when the call ends. When the limit is full this trunk counts
                // as CONGESTION so the next trunk in the chain is tried.
                // A call that came in on this trunk is not sent straight back
                // out through it: a number the PBX behind the trunk routes to
                // us and we route back looped, thousands of calls an hour
                // (production NEC trunk, October 2026). Call forwarding of an
                // extension (CF_HOPS set) may still go back out.
                $limit = (int) $t['max_channels'];
                $rate = intval($trunk_rates[$t['trunk_name']] ?? 0);
                // An emergency route is never held back by a monthly limit.
                $monthly = !$is_emergency && !empty($trunk_monthly[$t['trunk_name']]);
                $conf .= outboundTrunkHairpinLine($t['trunk_name'], 'hairpin' . $step);
                $limitLines = outboundTrunkLimitLines($t['trunk_name'], $limit, $rate, $monthly, 'trunkfull' . $step);
                $conf .= $limitLines;
                $limited = $limitLines !== '';
                // Per-trunk carrier dialed number normalization
                $conf .= buildTrunkCarrierDialLine($trunk_carrier_norm[$t['trunk_name']] ?? null);
                // D-1: the 'r' option was removed (only 'T' is used).
                // The carrier's early media (183 Session Progress / announcement / real busy tone)
                // thus reaches the caller directly instead of being masked by a fake local ring.
                // No jitter buffer for a fax: it reshapes the modem's timing.
                $conf .= jitterBufferLine();
                // Inherited by the callee channel, where sub-callee-jb adds them. Set on every
                // attempt, so a fallback trunk does not send the previous trunk's headers.
                if (array_filter($trunk_headers)) {
                    $header_sub = !empty($trunk_headers[$t['trunk_name']]) ? 'sub-trunk-headers-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $t['trunk_name']) : '';
                    $conf .= " same => n,Set(__AIPBX_TRUNK_HEADERS={$header_sub})\n";
                }
                // ${AIPBX_CL_KEEP} is "I" once sub-callee-name has put the address book name on the
                // caller's display: the trunk's own connected line (the bare number) does not replace it.
                $conf .= " same => n,Dial(PJSIP/\${AIPBX_TRUNK_DIAL}@{$t['trunk_name']},{$external_dial_timeout},Tb(sub-callee-jb^s^1)U(aipbx-callback-answered^\${FILTER(0-9+,\${EXTEN})}^\${FILTER(0-9,\${AIPBX_SRC_CID})})\${AIPBX_CL_KEEP})\n";
                if ($limited) {
                    $conf .= " same => n,Goto(afterdial{$step})\n";
                    $conf .= " same => n(trunkfull{$step}),NoOp(Trunk {$t['trunk_name']} over its limit: \${TRUNK_LIMIT})\n";
                    $conf .= " same => n,Set(DIALSTATUS=CONGESTION)\n";
                    $conf .= " same => n(afterdial{$step}),NoOp()\n";
                }
                $conf .= " same => n,Goto(afterhp{$step})\n";
                $conf .= " same => n(hairpin{$step}),NoOp(Call came in on trunk {$t['trunk_name']}: not sent back out through it)\n";
                $conf .= " same => n,Set(DIALSTATUS=CONGESTION)\n";
                $conf .= " same => n(afterhp{$step}),NoOp()\n";
                if ($step < $count) {
                    $next = $step + 1;
                    $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\"=\"CHANUNAVAIL\"|\"\${DIALSTATUS}\"=\"CONGESTION\"]?try{$next}:donecall)\n";
                }
            }
            // D-2: after Dial, instead of a bare Hangup, branch to the status handler that
            // passes the real DIALSTATUS and HANGUPCAUSE codes on to the SIP side.
            $done_label = ($count > 1) ? '(donecall)' : '';
            $conf .= " same => n{$done_label},Goto(sub-outbound-status,\${IF($[\"\${DIALSTATUS}\" != \"\"]?\${DIALSTATUS}:NOANSWER)},1)\n\n";
            $route_blocks[(int)$r['id']] = [$pattern, substr($conf, $block_start)];
        }
    } else {
        $rawFallback = $hasConfiguredRoutes ? null : AsteriskHelper::getPrimaryTrunkName();
        $fallback_trunk = is_string($rawFallback) ? (preg_replace('/[^a-zA-Z0-9_-]/', '', $rawFallback) ?: null) : null;
        $conf .= "; Fallback Outbound Route\n";
        if ($fallback_trunk === null) {
            $conf .= "; No eligible route or trunk - outbound calling is disabled.\n";
            $conf .= "exten => _NXXXXXX,1,NoOp(No trunk configured)\n";
            $conf .= " same => n,Congestion(10)\n";
            $conf .= " same => n,Hangup(34)\n\n";
            $conf .= "exten => _05XXXXXXXXX,1,NoOp(No trunk configured)\n";
            $conf .= " same => n,Congestion(10)\n";
            $conf .= " same => n,Hangup(34)\n\n";
        } else {
            // Without any route the same brakes as a route: dial permissions (and the
            // night protection in it), no hairpin back out of the trunk the call came
            // in on, the trunk's limits and number format. They were skipped here, so
            // a fresh install had unlimited, unchecked outbound calling.
            $limit = intval($trunk_limits[$fallback_trunk] ?? 0);
            $rate = intval($trunk_rates[$fallback_trunk] ?? 0);
            $monthly = !empty($trunk_monthly[$fallback_trunk]);
            foreach (['_NXXXXXX' => 'Fallback Outbound Call', '_05XXXXXXXXX' => 'Fallback Mobile Outbound Call'] as $fbPattern => $fbLabel) {
                $conf .= "exten => {$fbPattern},1,NoOp({$fbLabel})\n";
                $conf .= " same => n,Set(CDR(direction)=outbound)\n";
                $conf .= dialPermissionCheckLines();
                $conf .= outboundTrunkHairpinLine($fallback_trunk, 'refused');
                $conf .= outboundTrunkLimitLines($fallback_trunk, $limit, $rate, $monthly, 'refused');
                $conf .= " same => n,Set(AIPBX_DIAL_TARGET=\${EXTEN})\n";
                $conf .= buildTrunkCarrierDialLine($trunk_carrier_norm[$fallback_trunk] ?? null);
                $conf .= jitterBufferLine();
                $conf .= " same => n,Dial(PJSIP/\${AIPBX_TRUNK_DIAL}@{$fallback_trunk},{$external_dial_timeout},TU(aipbx-callback-answered^\${FILTER(0-9+,\${EXTEN})}^\${FILTER(0-9,\${CALLERID(num)})}))\n";
                $conf .= " same => n,Goto(sub-outbound-status,\${IF($[\"\${DIALSTATUS}\" != \"\"]?\${DIALSTATUS}:NOANSWER)},1)\n";
                $conf .= " same => n(refused),Goto(sub-outbound-status,CONGESTION,1)\n\n";
            }
        }
    }
    } // end of the group loop

    foreach ($route_blocks as $route_id => [$pattern, $block]) {
        $conf .= "[outbound-route-{$route_id}]\n";
        $conf .= preg_replace('/^exten => ' . preg_quote($pattern, '/') . ',1,/m', 'exten => _[0-9*#+].,1,', $block, 1);
    }

    // Publish group 1 under the old name too: the existing endpoints' context
    // and the Local/...@from-internal-pbx calls in the queues are bound to it.
    // So nothing changes on installs without groups.
    $conf .= "; ---- Backward compatibility: the old name of group 1 ----\n";
    $conf .= "[from-internal-outbound]\n";
    $conf .= "include => from-internal-outbound-1\n\n";

    // Ingress Call Normalization Pre-Filter for all groups
    foreach ($groups as $group_no => $_gr) {
        $conf .= buildDialplanNormalizationRules((int)$group_no, $dialplan_rules);
    }

    $conf .= "; ---- Ingress device aliases for group 1 ----\n";
    $conf .= "[from-internal-desktop]\ninclude => from-internal-desktop-1\n\n";
    $conf .= "[from-internal-mobile]\ninclude => from-internal-mobile-1\n\n";
    $conf .= "[from-internal-web]\ninclude => from-internal-web-1\n\n";

    $conf .= buildE164Subroutine();
    foreach ($trunk_headers as $header_trunk => $header_lines) {
        if ($header_lines !== []) {
            $conf .= '[sub-trunk-headers-' . preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$header_trunk) . "]\n";
            $conf .= "exten => s,1,NoOp(Trunk headers)\n";
            foreach ($header_lines as [$header_name, $header_value]) {
                // A semicolon starts a comment in the dialplan unless escaped.
                $conf .= " same => n,Set(PJSIP_HEADER(add,{$header_name})=" . str_replace(';', '\\;', $header_value) . ")\n";
            }
            $conf .= " same => n,Return()\n\n";
        }
    }

    $conf .= outboundCalleeNameSub();

    // Outbound call termination and status handling (D-1 / D-2)
    // BUSY -> 486 Busy Here, CONGESTION -> 503, NOANSWER -> 480, CHANUNAVAIL -> HANGUPCAUSE (e.g. 404/603)
    $conf .= "; ---- Outbound call status handling (D-1 / D-2) ----\n";
    $conf .= "[sub-outbound-status]\n";
    $conf .= "exten => s,1,NoOp(Outbound Status: s - Cause: \${HANGUPCAUSE})\n";
    $conf .= " same => n,Hangup(\${IF(\$[\"\${HANGUPCAUSE}\" != \"\" & \"\${HANGUPCAUSE}\" != \"0\"]?\${HANGUPCAUSE}:16)})\n\n";
    $conf .= "exten => ANSWER,1,NoOp(Outbound Status: ANSWER - Normal Hangup)\n";
    $conf .= " same => n,Hangup(16)\n\n";
    $conf .= "exten => BUSY,1,NoOp(Outbound Status: BUSY - Cause: \${HANGUPCAUSE})\n";
    $conf .= " same => n,Hangup(17)\n\n";
    $conf .= "exten => CONGESTION,1,NoOp(Outbound Status: CONGESTION - Cause: \${HANGUPCAUSE})\n";
    $conf .= " same => n,Hangup(34)\n\n";
    $conf .= "exten => CHANUNAVAIL,1,NoOp(Outbound Status: CHANUNAVAIL - Cause: \${HANGUPCAUSE})\n";
    $conf .= " same => n,Hangup(\${IF(\$[\"\${HANGUPCAUSE}\" != \"\" & \"\${HANGUPCAUSE}\" != \"0\"]?\${HANGUPCAUSE}:1)})\n\n";
    $conf .= "exten => NOANSWER,1,NoOp(Outbound Status: NOANSWER - Cause: \${HANGUPCAUSE})\n";
    $conf .= " same => n,Hangup(19)\n\n";
    $conf .= "exten => CANCEL,1,NoOp(Outbound Status: CANCEL)\n";
    $conf .= " same => n,Hangup(16)\n\n";
    $conf .= "exten => DONTCALL,1,NoOp(Outbound Status: DONTCALL)\n";
    $conf .= " same => n,Hangup(21)\n\n";
    $conf .= "exten => TORTURE,1,NoOp(Outbound Status: TORTURE)\n";
    $conf .= " same => n,Hangup(21)\n\n";
    $conf .= "exten => INVALIDARGS,1,NoOp(Outbound Status: INVALIDARGS)\n";
    $conf .= " same => n,Hangup(38)\n\n";
    $conf .= "exten => i,1,NoOp(Outbound Status: Unknown status - Cause: \${HANGUPCAUSE})\n";
    $conf .= " same => n,Hangup(\${IF(\$[\"\${HANGUPCAUSE}\" != \"\" & \"\${HANGUPCAUSE}\" != \"0\"]?\${HANGUPCAUSE}:16)})\n\n";
    $conf .= "exten => e,1,NoOp(Outbound Status: e)\n";
    $conf .= " same => n,Hangup(16)\n\n";
    $conf .= "exten => h,1,NoOp(Outbound Channel Hangup Complete)\n\n";

    $ok = writeConfWithRollback('extensions_outbound.conf', $conf, function() {
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('sync.ctx_outbound'));
    }, t('sync.ctx_outbound'));

    // Remove stale outbound route pinset files only after the new dialplan reloaded cleanly.
    $existingPinFiles = glob(ASTERISK_PBX_DIR . '/pinsets/route_*.conf') ?: [];
    foreach ($existingPinFiles as $pinFile) {
        if (!isset($activePinFiles[$pinFile])) {
            FileHelper::deleteFile($pinFile);
        }
    }

    return $ok;
}

/**
 * Builds ingress normalization contexts for a given outbound route group.
 * Generates:
 * - [sub-norm-desktop-N], [sub-norm-mobile-N], [sub-norm-web-N]
 * - [from-internal-desktop-N], [from-internal-mobile-N], [from-internal-web-N]
 */
function buildDialplanNormalizationRules(int $group_no, array $rules): string
{
    $conf = "; ---- Ingress Normalization Pre-Filter (Group {$group_no}) ----\n";

    $desktopRules = [];
    $mobileRules = [];
    $webRules = [];

    foreach ($rules as $r) {
        if (empty($r['is_active'])) continue;
        $ct = $r['client_type'] ?? 'all';
        if ($ct === 'desktop' || $ct === 'all') {
            $desktopRules[] = $r;
        }
        if ($ct === 'mobile' || $ct === 'all') {
            $mobileRules[] = $r;
        }
        if ($ct === 'web' || $ct === 'all') {
            $webRules[] = $r;
        }
    }

    $types = [
        'desktop' => $desktopRules,
        'mobile'  => $mobileRules,
        'web'     => $webRules,
    ];

    foreach ($types as $type => $typeRules) {
        $conf .= "[sub-norm-{$type}-{$group_no}]\n";
        foreach ($typeRules as $r) {
            $name = dialplanText($r['rule_name'] ?? '');
            $pattern = preg_replace('/[^0-9NXZnxz.\[\]_!*#+-]/', '', trim($r['match_pattern'] ?? ''));
            if ($pattern === '') continue;

            $strip_front = max(0, intval($r['strip_front'] ?? 0));
            $strip_back = max(0, intval($r['strip_back'] ?? 0));
            $prepend = preg_replace('/[^0-9*#+]/', '', trim((string)($r['prepend'] ?? '')));
            $append = preg_replace('/[^0-9*#+]/', '', trim((string)($r['append'] ?? '')));

            $core = "\${EXTEN}";
            if ($strip_front > 0 || $strip_back > 0) {
                $core = ($strip_back > 0) ? "\${EXTEN:{$strip_front}:-{$strip_back}}" : "\${EXTEN:{$strip_front}}";
            }
            $dial_num = $prepend . $core . $append;

            $conf .= "; Pre-filter: {$name} ({$pattern} -> {$dial_num})\n";
            $conf .= "exten => {$pattern},1,NoOp(Pre-filter [{$type}] rule: {$name} \${EXTEN} -> {$dial_num})\n";
            $conf .= " same => n,Set(__AIPBX_NORM_COUNT=\$[0\${AIPBX_NORM_COUNT} + 1])\n";
            $conf .= " same => n,GotoIf(\$[\${AIPBX_NORM_COUNT} > 3]?from-internal-outbound-{$group_no},\${EXTEN},1)\n";
            $conf .= " same => n,Goto(from-internal-outbound-{$group_no},{$dial_num},1)\n\n";
        }
        if (empty($typeRules)) {
            $conf .= "; (no active normalization rules for {$type})\n\n";
        }
    }

    foreach (['desktop', 'mobile', 'web'] as $type) {
        $conf .= "[from-internal-{$type}-{$group_no}]\n";
        $conf .= "include => from-internal-pbx-ortak\n";
        $conf .= "include => featurecodes-pbx\n";
        $conf .= "include => sub-norm-{$type}-{$group_no}\n";
        $conf .= "include => from-internal-outbound-{$group_no}\n\n";
    }

    return $conf;
}
