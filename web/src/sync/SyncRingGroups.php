<?php
require_once __DIR__ . '/DialplanRecording.php';
/**
 * Sync Ring Groups Dialplan (/etc/asterisk/pbx/extensions_ringgroups.conf)
 */

require_once __DIR__ . '/ConfWriter.php';

require_once __DIR__ . '/DialplanBuilders.php';

/** Device states that mean "on a call" for the not_in_call member filter. */
const RING_GROUP_IN_CALL_STATES = 'INUSE|BUSY|RINGINUSE|HOLDINUSE|ONHOLD';

/**
 * The dialling part of a ring group: who to ring, and how.
 *
 * $members: dial string => extension number (null for an external number, rung
 * whatever the filter: it has no device state). $filter (member_filter):
 *  - all:         every member, the dialplan written before the option existed;
 *  - not_in_call: skips an extension whose hint (in from-internal-pbx-ortak)
 *                 says it is on a call, on hold or busy;
 *  - idle:        only extensions whose hint says NOT_INUSE (not ringing for
 *                 another call, not offline either).
 * The state is read when the call reaches the group, member by member for
 * "sequential". When nobody is left the call goes straight on to the fallback.
 *
 * @param array<string, string|null> $members
 */
function ringGroupDialLines(int $id, array $members, string $strategy, int $timeout, string $filter = 'all'): string
{
    $channels = array_keys($members);
    $conf = '';
    if (empty($channels)) {
        return " same => n,NoOp(Ring group {$id} has no numbers to ring)\n";
    }

    $filter = in_array($filter, ['all', 'not_in_call', 'idle'], true) ? $filter : 'all';
    if ($filter === 'all') {
        if ($strategy === 'sequential') {
            $step_timeout = max(5, intval($timeout / max(1, count($channels))));
            foreach ($channels as $chan) {
                $conf .= " same => n,Dial({$chan},{$step_timeout},tT)\n";
                $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?rg_done_{$id})\n";
            }
        } elseif ($strategy === 'random' && count($channels) > 1) {
            // Random means one target picked per call ("pick a target at
            // random"). Shuffling here would freeze the order until the next
            // resync, and dialling everybody at once is ringall, not random —
            // so the choice happens in the dialplan, once per call.
            $n = count($channels);
            $conf .= " same => n,Set(RG_PICK_{$id}=\${RAND(1,{$n})})\n";
            foreach ($channels as $idx => $chan) {
                $pick = $idx + 1;
                $conf .= " same => n,GotoIf(\$[\${RG_PICK_{$id}} = {$pick}]?rg_rand_{$id}_{$pick})\n";
            }
            foreach ($channels as $idx => $chan) {
                $pick = $idx + 1;
                $conf .= " same => n(rg_rand_{$id}_{$pick}),Dial({$chan},{$timeout},tT)\n";
                $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?rg_done_{$id})\n";
                $conf .= " same => n,Goto(rg_missed_{$id})\n";
            }
            $conf .= " same => n(rg_missed_{$id}),NoOp(Ring group {$id} random pick not answered)\n";
        } else {
            // 'ringall' (default: ring all targets at the same time)
            $conf .= " same => n,Dial(" . implode('&', $channels) . ",{$timeout},tT)\n";
            $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?rg_done_{$id})\n";
        }
        return $conf;
    }

    // Whether extension $ext may be rung now, as a dialplan expression.
    $ok = static function (string $ext) use ($filter): string {
        $state = "\${EXTENSION_STATE({$ext}@from-internal-pbx-ortak)}";
        return $filter === 'idle'
            ? "\$[\"{$state}\" = \"NOT_INUSE\"]"
            : "\$[\${REGEX(\"^(" . RING_GROUP_IN_CALL_STATES . ")\$\" {$state})} = 0]";
    };

    if ($strategy === 'sequential') {
        $step_timeout = max(5, intval($timeout / max(1, count($channels))));
        $i = 0;
        foreach ($members as $chan => $ext) {
            $i++;
            if ($ext !== null) {
                $conf .= " same => n,GotoIf({$ok($ext)}?:rg_skip_{$id}_{$i})\n";
            }
            $conf .= " same => n,Dial({$chan},{$step_timeout},tT)\n";
            $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?rg_done_{$id})\n";
            $conf .= " same => n(rg_skip_{$id}_{$i}),NoOp()\n";
        }
        return $conf;
    }

    // ringall and random: the members that may be rung now, '&'-separated.
    $conf .= " same => n,Set(RG_DIAL_{$id}=)\n";
    foreach ($members as $chan => $ext) {
        $add = "Set(RG_DIAL_{$id}=\${RG_DIAL_{$id}}&{$chan})";
        $conf .= $ext !== null ? " same => n,ExecIf({$ok($ext)}?{$add})\n" : " same => n,{$add}\n";
    }
    $conf .= " same => n,GotoIf(\$[\"\${RG_DIAL_{$id}}\" = \"\"]?rg_none_{$id})\n";
    $conf .= " same => n,Set(RG_DIAL_{$id}=\${RG_DIAL_{$id}:1})\n";
    if ($strategy === 'random') {
        $conf .= " same => n,Set(RG_DIAL_{$id}=\${CUT(RG_DIAL_{$id},&,\${RAND(1,\${FIELDQTY(RG_DIAL_{$id},&)})})})\n";
    }
    $conf .= " same => n,Dial(\${RG_DIAL_{$id}},{$timeout},tT)\n";
    $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?rg_done_{$id})\n";
    $conf .= " same => n(rg_none_{$id}),NoOp(Ring group {$id}: nobody to ring or nobody answered)\n";
    return $conf;
}

function syncRingGroups() {
    return withSyncLock('ring_groups', '__syncRingGroupsBody');
}

function __syncRingGroupsBody() {
    $db = getDB();
    $ring_groups = $db->query("SELECT * FROM pbx_ring_groups WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $conf = "; Native Ring Groups Dialplan Context (Auto-generated by AI PBX)\n\n";

    foreach ($ring_groups as $rg) {
        $id = intval($rg['id']);
        $num = preg_replace('/[^0-9]/', '', (string)$rg['group_number']);
        $name = dialplanText($rg['name']);
        $timeout = max(5, min(300, intval($rg['ring_timeout'] ?: 30)));
        $strategy = $rg['ring_strategy'] ?? 'ringall';
        $cid_prefix = trim($rg['cid_prefix'] ?? '');
        $record = !empty($rg['record_call']);

        $conf .= "; ---- Ring Group #{$id}: {$name} ({$num}) ----\n";
        $conf .= "[app-ringgroup-{$id}]\n";
        $conf .= "exten => s,1,NoOp(Ring Group {$id}: {$name} - Group Number: {$num})\n";
        $conf .= " same => n,Set(CDR(direction)=internal)\n";
        // Carry the caller's permission group onto the Local legs below: the
        // endpoint variable does not cross channels, but a __-prefixed copy
        // does. Without it an internal caller's restrictions did not apply
        // to the external members (an inbound call has no group: allowed).
        $conf .= " same => n,Set(__PERMISSION_GROUP_ID=\${PERMISSION_GROUP_ID})\n";

        // Standalone Set() via GotoIf so colons/parentheses in CALLERID(name) can never split ExecIf().
        $clean_prefix = dialplanText($cid_prefix);
        if ($clean_prefix !== '') {
            $conf .= " same => n,GotoIf(\$[\${LEN(\${CALLERID(name)})} = 0]?rg_cid_num_{$id})\n";
            $conf .= " same => n,Set(CALLERID(name)={$clean_prefix} \${CALLERID(name)})\n";
            $conf .= " same => n,Goto(rg_cid_done_{$id})\n";
            $conf .= " same => n(rg_cid_num_{$id}),Set(CALLERID(name)={$clean_prefix} \${CALLERID(num)})\n";
            $conf .= " same => n(rg_cid_done_{$id}),NoOp()\n";
        }

        if ($record) {
            require_once __DIR__ . '/../services/PrivacyService.php';
            $beepOpt = PrivacyService::mixMonitorOptionSuffix();
            $conf .= " same => n,GotoIf(\$[\"\${PRIVACY_NO_RECORD}\" = \"1\"]?rg_rec_exists_{$id})\n";
            $conf .= " same => n,GotoIf(\$[\"\${MIXMONITOR_FILENAME}\" != \"\"]?rg_rec_exists_{$id})\n";
            $conf .= " same => n,Set(REC_FILE=" . dialplanRecordingPath('rg') . ")\n";
            $conf .= " same => n,MixMonitor(\${REC_FILE}{$beepOpt})\n";
            $conf .= " same => n,Set(CDR(userfield)=\${MIXMONITOR_FILENAME})\n";
            $conf .= " same => n(rg_rec_exists_{$id}),NoOp(Ring Group Record: \${MIXMONITOR_FILENAME})\n";
        }

        // Parse numbers list (comma/space/newline separated)
        $raw_numbers = preg_split('/[\s,;]+/', trim($rg['numbers_list'] ?? ''));
        $ext_check = $db->prepare('SELECT 1 FROM sys_users WHERE extension = ?');
        $members = [];
        foreach ($raw_numbers as $entry) {
            $entry = preg_replace('/[^0-9+]/', '', trim($entry));
            if ($entry === '') continue;

            // A registered extension is always internal, whatever its length:
            // the old length-only heuristic sent 6-digit and 0-leading
            // extensions out through the outbound routes. Short unregistered
            // numbers keep the old internal routing (a typo rings nothing
            // instead of placing an outbound call).
            $is_extension = false;
            if (str_starts_with($entry, '+')) {
                $is_extension = false;
            } elseif (strlen($entry) <= 5 && !str_starts_with($entry, '0')) {
                $is_extension = true;
            } else {
                $ext_check->execute([$entry]);
                $is_extension = (bool) $ext_check->fetchColumn();
            }
            if ($is_extension) {
                $members["Local/{$entry}@from-internal-pbx-ortak/n"] = $entry;
            } else {
                // External number (through the outbound routes): no device state, always rung.
                $members["Local/{$entry}@from-internal-outbound-1/n"] = null;
            }
        }
        $conf .= " same => n,ExecIf(\$[\"\${CHANNEL(state)}\" != \"Up\"]?Ringing())\n";
        // Clear any leftover queue agent announce so blind transfers into a ring group never replay it on Local/ legs.
        $conf .= " same => n,Set(_AIPBX_AGENT_ANNOUNCE=)\n";
        $conf .= " same => n,Set(AIPBX_AGENT_ANNOUNCE=)\n";
        // A member's own voicemail must not answer the group's call.
        $conf .= " same => n,Set(__SKIP_VM=1)\n";
        $conf .= ringGroupDialLines($id, $members, $strategy, $timeout, (string) ($rg['member_filter'] ?? 'all'));

        // Fallback destination: an extension there keeps its own voicemail again.
        $conf .= " same => n,Set(__SKIP_VM=0)\n";
        $fallback = buildDestinationLines($rg['fallback_dest_type'] ?? 'hangup', $rg['fallback_dest_id'] ?? 'busy');
        $conf .= " same => n,NoOp(Ring group {$id} not answered -> fallback)\n";
        $conf .= $fallback . "\n";
        $conf .= " same => n(rg_done_{$id}),Hangup()\n\n";
    }

    return writeConfWithRollback('extensions_ringgroups.conf', $conf, function() {
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('sync.ctx_ring_groups'));
    }, t('sync.ctx_ring_groups'));
}
