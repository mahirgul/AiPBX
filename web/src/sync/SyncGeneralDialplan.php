<?php
/**
 * Sync General Dialplan (/etc/asterisk/pbx/extensions_general.conf)
 */
require_once __DIR__ . '/ConfWriter.php';

require_once __DIR__ . '/DialplanBuilders.php';
require_once dirname(__DIR__) . '/services/LampService.php';

function syncGeneralDialplan() {
    return withSyncLock('general_dialplan', '__syncGeneralDialplanBody');
}

/**
 * Reload a committed change when it is the only pending change. Read from one
 * snapshot so edits committed during generation stay pending for a later Apply.
 */
function applyIsolatedGeneralDialplanChange(int $id, int $revision, int $userId, string $source): bool
{
    try {
        return (bool) withSyncLock('general_dialplan', static function () use ($id, $revision, $userId, $source): bool {
            $db = getDB();
            try {
                $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $db->beginTransaction();
                $rows = $db->query('SELECT id, revision, domain, entity_id FROM sys_pending_sync LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
                $row = $rows[0] ?? null;
                if (count($rows) !== 1 || (int) $row['id'] !== $id || (int) $row['revision'] !== $revision || $row['domain'] !== 'general_dialplan') {
                    $db->commit();
                    return false;
                }
                $conf = buildGeneralDialplanConf($db);
                $lamp = $db->prepare("SELECT dnd_enabled FROM sys_users WHERE extension = ? AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip' LIMIT 1");
                $lamp->execute([$row['entity_id']]);
                $dnd = $lamp->fetchColumn();
                $db->commit();

                if (!publishGeneralDialplanConf($conf)) {
                    throw new RuntimeException('General dialplan reload failed');
                }
                $delete = $db->prepare('DELETE FROM sys_pending_sync WHERE id = ? AND revision = ?');
                $delete->execute([$id, $revision]);
                if ($delete->rowCount() !== 1) {
                    return false;
                }
                if ($dnd !== false) {
                    LampService::refreshDnd((string) $row['entity_id'], (bool) $dnd);
                }
                writeAuditLog('general_dialplan', 'sync_apply', 'general_dialplan', "Automatic {$source} dialplan change", 'apply', $userId);
                return true;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                writeAuditLog('general_dialplan', 'sync_apply', 'general_dialplan', "Automatic {$source} dialplan reload failed", 'apply_failed', $userId);
                error_log("Automatic {$source} dialplan reload: " . $e->getMessage());
                return false;
            }
        }, true);
    } catch (Throwable $e) {
        error_log("Automatic {$source} dialplan reload: " . $e->getMessage());
        return false;
    }
}

/**
 * Fax users have no SIP device, so they are left out of the direct-dial list and
 * their number used to fall through to an outbound route. An outbound route such
 * as _9[0-5]XX then sent a fax for our own 9276 to the other exchange. A number
 * that lives here stays here: the numbers of active fax users and fax units go
 * to the fax receiver. A SIP extension with the same number keeps it.
 *
 * @param list<string> $sipExtensions
 */
function buildInternalFaxLines(PDO $db, array $sipExtensions): string {
    $numbers = array_merge(
        $db->query("SELECT extension FROM sys_users WHERE extension_type = 'fax' AND is_active = 1 AND extension IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN),
        $db->query("SELECT did_extension FROM sys_did_mappings WHERE is_active = 1 AND did_extension IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)
    );
    $taken = array_flip(array_map(static fn($e): string => trim((string) $e), $sipExtensions));

    $conf = '';
    $seen = [];
    foreach ($numbers as $raw) {
        $number = trim((string) $raw);
        if (preg_match('/^[0-9]+$/D', $number) !== 1 || isset($taken[$number]) || isset($seen[$number])) {
            continue;
        }
        $seen[$number] = true;
        $conf .= "exten => {$number},1,NoOp(Internal call to fax number {$number})\n";
        $conf .= " same => n,Goto(from-trunk-fax,{$number},1)\n";
    }
    return $conf === '' ? '' : "; Fax users and fax units: a number of ours is never sent to a trunk\n{$conf}";
}

function __syncGeneralDialplanBody() {
    $ok = publishGeneralDialplanConf(buildGeneralDialplanConf(getDB()));
    if ($ok) {
        LampService::refresh();
    }
    return $ok;
}

/**
 * Installed prompt languages without "number-not-answering" but with "vm-nobodyavail"
 * ([sub-status-prompt]). Asterisk's Spanish core sounds are one: without this a Spanish
 * caller would hear the English sentence and then "please try again" in Spanish.
 *
 * @param list<string>|null $languages default: getAvailableLanguages()
 * @param list<string>|null $bases     sound folders, default as getAvailableLanguages()
 * @return list<string>
 */
function statusPromptNoAnswerFallbacks(?array $languages = null, ?array $bases = null): array
{
    $languages ??= getAvailableLanguages();
    $bases ??= ['/usr/share/asterisk/sounds', dirname(SOUNDS_CUSTOM_DIR)];
    $has = static function (string $lang, string $sound) use ($bases): bool {
        foreach ($bases as $base) {
            if (glob("{$base}/{$lang}/{$sound}.*")) {
                return true;
            }
        }
        return false;
    };
    $out = [];
    foreach ($languages as $lang) {
        if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string) $lang)
            && !$has($lang, 'number-not-answering') && $has($lang, 'vm-nobodyavail')) {
            $out[] = (string) $lang;
        }
    }
    return $out;
}

function buildGeneralDialplanConf(PDO $db): string {
    // Fax users (extension_type='fax') have no PJSIP registration at all —
    // they are not part of the extension-to-extension (direct dial) list.
    $active_exts = $db->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1 AND extension_type = 'sip'")->fetchAll();
    $internal_dial_timeout = intval(getSystemSetting('pjsip_internal_dial_timeout', '30'));

    $conf = "; Native General PBX Dialplan Contexts (Auto-generated by AI PBX)\n\n";

    // Internal calls and hints live in the SHARED context; the outbound route
    // set is NOT included here. That way every group shares the same internal
    // plan and gets only its own outbound routes.
    $conf .= "[from-internal-pbx-ortak]\n";
    $conf .= "; Internal Extension-to-Extension Direct Calling\n";

    // Boss - secretary groups
    $bs_groups = [];
    try {
        $bs_stmt = $db->query("SELECT * FROM pbx_boss_secretary_groups WHERE is_active = 1");
        foreach ($bs_stmt->fetchAll(PDO::FETCH_ASSOC) as $bg) {
            $boss_ext = preg_replace('/[^0-9]/', '', trim((string) ($bg['boss_extension'] ?? '')));
            if ($boss_ext !== '') {
                $bs_groups[$boss_ext] = $bg;
            }
        }
    } catch (\PDOException $e) {
        if ($e->getCode() !== '42S02' && ($e->errorInfo[1] ?? null) !== 1146) {
            throw $e;
        }
        $bs_groups = [];
    }

    $seenExts = [];
    if (!empty($active_exts)) {
        foreach ($active_exts as $e) {
            $ext = preg_replace('/[^0-9]/', '', trim((string) ($e['extension'] ?? '')));
            if ($ext === '' || isset($seenExts[$ext])) {
                continue;
            }
            $seenExts[$ext] = true;
            $name = dialplanText($e['full_name']);
            // Without a hint, the device state of a queue member
            // "Local/{$ext}@from-internal-pbx" calling this extension ALWAYS
            // looked "Not in use" (idle/available) — the device state of a
            // Local channel never reflects the real PJSIP registration/call
            // state unless the target extension has a hint. Result: an
            // extension with its phone off/unregistered kept looking "online"
            // in the queue and on the supervisor screen.
            // BLF lamps for do-not-disturb, call forwarding and queue login
            // (LampService sets the custom device states). A desk phone key
            // with the value DND1001 / CF1001 / QUEUE1001 shows the lamp;
            // pressing it toggles (only the extension's own phone may).
            foreach (LampService::KINDS as $kind) {
                $conf .= "exten => {$kind}{$ext},hint,Custom:{$kind}{$ext}\n";
                $conf .= "exten => {$kind}{$ext},1,Gosub(aipbx-lamp-toggle,s,1(" . strtolower($kind) . ",{$ext}))\n";
                $conf .= " same => n,Hangup()\n";
            }
            $conf .= "exten => {$ext},hint,PJSIP/{$ext}-sip&PJSIP/{$ext}-webrtc&PJSIP/{$ext}-mob-webrtc\n";
            $conf .= "exten => {$ext},1,NoOp(Direct Call to Extension {$ext} - {$name})\n";
            $conf .= " same => n,ExecIf(\$[\"\${CDR(direction)}\" = \"\"]?Set(CDR(direction)=internal))\n";

            // Boss - secretary check: if this extension is an active boss, the secretary filter applies
            if (isset($bs_groups[$ext])) {
                $bg = $bs_groups[$ext];
                $secs = json_decode($bg['secretaries_json'] ?? '[]', true) ?: [];
                $whitelist = array_filter(array_map('trim', explode(',', $bg['whitelist_extensions'] ?? '')));
                $allowed = array_unique(array_merge([$ext], $secs, $whitelist));

                $condParts = [];
                foreach ($allowed as $ac) {
                    $ac_clean = preg_replace('/[^0-9]/', '', $ac);
                    if ($ac_clean !== '') {
                        $pjsipPrefix = "PJSIP/{$ac_clean}-";
                        $pjsipLen = strlen($pjsipPrefix);
                        // Require an internal (non-trunk) caller when matching CallerID so external callers cannot spoof a boss/secretary extension.
                        $condParts[] = "(\"\${CDR(inbound_trunk)}\" = \"\" & \"\${FILTER(0-9+,\${CALLERID(num)})}\" = \"{$ac_clean}\")";
                        $condParts[] = "(\"\${CDR(inbound_trunk)}\" = \"\" & \"\${FILTER(0-9+,\${REDIRECTING(from-num)})}\" = \"{$ac_clean}\")";
                        $condParts[] = "\"\${BLINDTRANSFER:0:{$pjsipLen}}\" = \"{$pjsipPrefix}\"";
                    }
                }
                if (!empty($condParts)) {
                    $conf .= " same => n,GotoIf(\$[" . implode(' | ', $condParts) . "]?allow_boss_{$ext})\n";
                }

                $conf .= " same => n,NoOp(Boss {$ext} called, caller not allowed -> ringing the secretary)\n";
                $sec_channels = [];
                foreach ($secs as $s_ext) {
                    $s_clean = preg_replace('/[^0-9]/', '', $s_ext);
                    if ($s_clean !== '') {
                        $sec_channels[] = "Local/{$s_clean}@from-internal-pbx-ortak/n";
                    }
                }

                $bg_timeout = max(5, min(120, intval($bg['ring_timeout'] ?: 20)));
                $bg_strategy = $bg['ring_strategy'] ?? 'ringall';

                if (!empty($sec_channels)) {
                    $conf .= " same => n,ExecIf(\$[\"\${BLINDTRANSFER}\" != \"\"]?Set(_AIPBX_AGENT_ANNOUNCE=))\n";
                    $conf .= " same => n,ExecIf(\$[\"\${BLINDTRANSFER}\" != \"\"]?Set(AIPBX_AGENT_ANNOUNCE=))\n";
                    $conf .= " same => n,Set(__SKIP_VM=1)\n";
                    if ($bg_strategy === 'sequential') {
                        $sec_step = max(5, intval($bg_timeout / max(1, count($sec_channels))));
                        foreach ($sec_channels as $sc) {
                            $conf .= " same => n,Dial({$sc},{$sec_step},tTU(aipbx-callback-answered^\${FILTER(0-9+,\${CALLERID(num)})}^{$ext}^\${AIPBX_AGENT_ANNOUNCE}))\n";
                            $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?sec_ans_{$ext})\n";
                        }
                    } else {
                        $sec_dial_str = implode('&', $sec_channels);
                        $conf .= " same => n,Dial({$sec_dial_str},{$bg_timeout},tTU(aipbx-callback-answered^\${FILTER(0-9+,\${CALLERID(num)})}^{$ext}^\${AIPBX_AGENT_ANNOUNCE}))\n";
                        $conf .= " same => n,GotoIf(\$[\"\${DIALSTATUS}\" = \"ANSWER\"]?sec_ans_{$ext})\n";
                    }
                    $conf .= " same => n,Set(__SKIP_VM=0)\n";
                }

                $conf .= " same => n,NoOp(Secretary did not answer -> fallback)\n";
                $conf .= buildDestinationLines($bg['fallback_dest_type'] ?? 'hangup', $bg['fallback_dest_id'] ?? 'busy') . "\n";
                $conf .= " same => n(sec_ans_{$ext}),Hangup()\n";
                $conf .= " same => n(allow_boss_{$ext}),NoOp(Caller allowed to reach the boss)\n";
                $conf .= " same => n,Set(__SKIP_VM=0)\n";
            }

            $extDial = buildExtensionDialLines($ext, $db, 'direct');
            $conf .= implode("\n", $extDial['lines']) . "\n";
        }
    } else {
        $conf .= "exten => _3XXX,1,NoOp(Internal Call to PJSIP Extension \${EXTEN})\n";
        $conf .= " same => n,Set(CDR(direction)=internal)\n";
        $conf .= " same => n,Set(C_SIP=\${PJSIP_DIAL_CONTACTS(\${EXTEN}-sip)})\n";
        $conf .= " same => n,Set(C_WEB=\${PJSIP_DIAL_CONTACTS(\${EXTEN}-webrtc)})\n";
        $conf .= " same => n,Set(C_MOB=\${PJSIP_DIAL_CONTACTS(\${EXTEN}-mob-webrtc)})\n";
        $conf .= " same => n,Set(DIAL_CONTACTS=\${C_SIP}\${IF(\$[\"\${C_SIP}\" != \"\" & \"\${C_WEB}\" != \"\"]?&)}\${C_WEB})\n";
        $conf .= " same => n,Set(DIAL_CONTACTS=\${DIAL_CONTACTS}\${IF(\$[\"\${DIAL_CONTACTS}\" != \"\" & \"\${C_MOB}\" != \"\"]?&)}\${C_MOB})\n";
        $conf .= " same => n,GotoIf(\$[\"\${DIAL_CONTACTS}\" = \"\"]?unavail)\n";
        $conf .= " same => n,ExecIf(\$[\"\${BLINDTRANSFER}\" != \"\"]?Set(_AIPBX_AGENT_ANNOUNCE=))\n";
        $conf .= " same => n,ExecIf(\$[\"\${BLINDTRANSFER}\" != \"\"]?Set(AIPBX_AGENT_ANNOUNCE=))\n";
        $conf .= " same => n,Dial(\${DIAL_CONTACTS},{$internal_dial_timeout},tTb(sub-internal-callee-hdr^s^1)U(aipbx-callback-answered^\${FILTER(0-9+,\${CALLERID(num)})}^\${EXTEN}^\${AIPBX_AGENT_ANNOUNCE}))\n";
        $conf .= " same => n,Hangup()\n";
        $conf .= " same => n(unavail),NoOp(No registered contacts for \${EXTEN})\n";
        $conf .= " same => n,Hangup()\n";
    }

    $conf .= buildInternalFaxLines($db, array_column($active_exts ?: [], 'extension'));

    // Default context: shared internal plan + group 1 outbound routes.
    // All existing endpoints and the Local/...@from-internal-pbx calls in the
    // queues are bound here, so its name and behaviour do not change.
    // Destinations given a number in the panel (IVR/queue/time condition/
    // announcement/call ending). Generated in a separate file
    // (SyncInternalNumbers.php) — so this big file is not rewritten when a
    // new number is added.
    // The include is searched after the shared context's OWN extensions:
    // a real extension number always wins.
    $conf .= "include => internal-numbers-pbx\n";
    // Conferences started from a group chat ("cc<room>", SyncConferences).
    $conf .= "include => chat-calls-pbx\n";
    $conf .= "include => custom-dialplan-pbx\n";
    try {
        $parkingActive = (int) $db->query("SELECT is_active FROM pbx_parking ORDER BY id ASC LIMIT 1")->fetchColumn();
        if ($parkingActive === 1) {
            $conf .= "include => parkedcalls\n";
        }
    } catch (\Throwable $e) {
        // Pre-migration safety: ignore when pbx_parking does not exist yet.
    }

    try {
        $tcToggleIds = $db->query("SELECT id FROM pbx_time_conditions WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tcToggleIds as $tcToggleId) {
            $tcToggleId = (int) $tcToggleId;
            if ($tcToggleId > 0) {
                $conf .= "include => app-tc-toggle-{$tcToggleId}\n";
            }
        }
    } catch (\Throwable $e) {
        // Ignore when pbx_time_conditions is unavailable.
    }

    $conf .= "\n; Extension-only transfer context for AI dynamic transfers (no parkedcalls, feature codes, or custom dialplan)\n";
    $conf .= "[aipbx-ai-ext-transfer]\n";
    foreach ($active_exts ?: [] as $row) {
        $xExt = preg_replace('/[^0-9]/', '', (string) ($row['extension'] ?? ''));
        if ($xExt !== '') {
            $conf .= "exten => {$xExt},1,Goto(from-internal-pbx-ortak,{$xExt},1)\n";
        }
    }

    $conf .= "\n; Default (group 1) — internal + outbound routes\n";
    $conf .= "[from-internal-pbx]\n";
    $conf .= "include => from-internal-pbx-ortak\n";
    $conf .= "include => from-internal-outbound-1\n";
    $conf .= "include => featurecodes-pbx\n\n";

    // Outbound route groups.
    //
    // [from-internal-pbx] uses group 1 (the include above). A separate context
    // is generated for users in other groups: internal calls and feature
    // codes work the same, only the outbound route set changes.
    //
    // Why it is built this way: group 1 stays untouched, so nothing changes
    // on installs without groups or for the Local/...@from-internal-pbx calls
    // in the queues.
    $groups = $db->query(
        "SELECT DISTINCT route_group FROM pbx_outbound_routes WHERE is_active = 1 AND route_group <> 1 ORDER BY route_group"
    )->fetchAll(PDO::FETCH_COLUMN);

    foreach ($groups as $g) {
        $g = intval($g);
        if ($g <= 1) continue;
        $conf .= "; Users of outbound route group {$g}\n";
        $conf .= "[from-internal-g{$g}]\n";
        $conf .= "include => from-internal-pbx-ortak\n";
        $conf .= "include => from-internal-outbound-{$g}\n";
        $conf .= "include => featurecodes-pbx\n\n";
    }

    $conf .= "; AMI Originate Context for Web Dialer & Header Softphone\n";
    $conf .= "[cc-internal]\n";
    $conf .= "include => from-internal-web\n";
    $conf .= "include => from-internal-pbx\n\n";
    $conf .= buildCallFromDeviceContext($db);
    $conf .= buildMobilePushWakeContext();

    // Transfer sandbox for external/inbound callers (set via TRANSFER_CONTEXT on trunk/widget entry)
    $conf .= "; Transfer denial context for untrusted external/inbound callers\n";
    $conf .= "[aipbx-transfer-denied]\n";
    $conf .= buildCatchAllExtensions('NoOp(External transfer denied to ${EXTEN})', " same => n,Hangup(21)\n");
    $conf .= "exten => s,1,NoOp(External transfer denied)\n";
    $conf .= " same => n,Hangup(21)\n\n";

    // Native Incoming FAX Context
    $conf .= "; Native Incoming FAX Context\n";
    $conf .= "[from-trunk-fax]\n";
    // The destination builder also sends an E.164 DID (+90…) and "default" (fax
    // reached from an IVR or time condition without a DID); _X! matches neither,
    // so such a fax was dropped as "invalid extension".
    $conf .= "exten => _+X!,1,Set(FAX_RX_EXTEN=\${EXTEN})\n";
    $conf .= " same => n,Goto(from-trunk-fax,\${EXTEN:1},1)\n";
    $conf .= "exten => default,1,Goto(from-trunk-fax,0,1)\n";
    $conf .= "exten => _X!,1,NoOp(Incoming FAX processing for \${EXTEN} from \${CALLERID(num)})\n";
    // In the h extension ${EXTEN} is "h": keep the number for the fax e-mail.
    $conf .= " same => n,GotoIf(\$[\${LEN(\${FAX_RX_EXTEN})} > 0]?fax_rx_set)\n";
    $conf .= " same => n,Set(FAX_RX_EXTEN=\${FILTER(0-9+,\${EXTEN})})\n";
    $conf .= " same => n(fax_rx_set),NoOp()\n";
    // The channel must be answered EXPLICITLY and the media path given time to settle.
    //
    // There was no Answer() here; ReceiveFAX tried to answer the channel
    // itself and failed:
    //     WARNING res_fax.c: Channel 'PJSIP/<trunk>-...' failed answer attempt.
    // Result: every incoming fax ended with Status=FAILED, Pages=0 (all 78
    // calls on 2026-09-01). Wait(1) gives the audio path time to come up
    // between answering and starting to listen for the fax tone — if the
    // first second of the tone is missed, negotiation never starts.
    $conf .= " same => n,Answer()\n";
    $conf .= " same => n,Wait(1)\n";
    $conf .= " same => n,StopPlaytones()\n";
    $conf .= " same => n,Set(FAXOPT(ecm)=no)\n";
    $conf .= " same => n,Set(FAXOPT(modem)=v29,v27)\n";
    $conf .= " same => n,Set(FAXOPT(maxrate)=9600)\n";
    $conf .= " same => n,Set(FAXOPT(minrate)=2400)\n";
    // UNIQUEID is added: if a 2nd call from the same CALLERID came in the same
    // second, FAX_ID (STRFTIME+CALLERID alone) could collide and overwrite the file.
    // CALLERID(num) is FILTERED: FAX_FILE goes to /bin/sh inside double quotes
    // via System() below; a number like "$(command)" from the outside line
    // (valid in the SIP URI user part) used to run as a command.
    $conf .= " same => n,Set(FAX_ID=\${STRFTIME(\${EPOCH},,%Y%m%d_%H%M%S)}_\${FILTER(0-9+,\${CALLERID(num)})}_\${UNIQUEID})\n";
    $conf .= " same => n,Set(FAX_FILE=/var/spool/asterisk/fax/\${FAX_ID}.tif)\n";
    // The `df` option: `d` (fax debug log) + `f` (on T.38-capable channels, allow
    // automatic fallback to voice band/G.711 when negotiation fails).
    $conf .= " same => n,ReceiveFAX(\${FAX_FILE},df)\n";
    $conf .= " same => n,Hangup()\n\n";
    $conf .= "exten => h,1,NoOp(FAX Receive Completed: Status=\${FAXOPT(status)}, Pages=\${FAXOPT(pages)}, Error=\${FAXOPT(error)})\n";
    $conf .= " same => n,Set(FAX_CNUM=\${FILTER(0-9+,\${CALLERID(num)})})\n";
    $conf .= " same => n,Set(FAX_DID=\${FILTER(0-9+,\${IF(\$[\"\${FAX_RX_EXTEN}\" != \"\" & \"\${FAX_RX_EXTEN}\" != \"0\"]?\${FAX_RX_EXTEN}:\${IF(\$[\"\${CDR(did)}\" != \"\"]?\${CDR(did)}:\${FAX_RX_EXTEN})})})})\n";
    // Why it failed (e.g. "NO_FAX: no fax tone"): without it a failed fax could not
    // be told apart from a person who dialled a fax number. Filtered like the
    // numbers: it goes into the shell command below.
    $conf .= " same => n,Set(FAX_ERR=\${FILTER(A-Za-z0-9_ .:/,\${FAXOPT(error)}: \${FAXOPT(statusstr)})})\n";
    $conf .= " same => n,ExecIf(\$[\"\${FAX_FILE}\" != \"\"]?System(/usr/local/bin/process_incoming_fax.sh \"\${FAX_FILE}\" \"\${FAX_DID}\" \"\${FAX_CNUM}\" \"\${FAXOPT(pages)}\" \"\${FAXOPT(status)}\" \"\${FAX_ERR}\"))\n";

    $fax_header_info = dialplanText(getSystemSetting('fax_header_info', 'AI PBX Fax Server'));
    $fax_station_id = dialplanText(getSystemSetting('fax_local_station_id', 'AiPBX'));

    $conf .= "\n; Native Outgoing FAX Context (SendFAX via Call Files)\n";
    $conf .= "[outbound-fax]\n";
    $conf .= "exten => s,1,NoOp(Sending Outbound FAX to \${FAX_DEST} from \${FAX_SENDER})\n";
    // The sender name arrives in the call file as SetVar: FAX_SENDER_NAME (fax_send.php);
    // when empty (e.g. an old/hand-made .call file) only the global header is used.
    $conf .= " same => n,Set(FAXOPT(headerinfo)={$fax_header_info}\${IF(\$[\"\${FAX_SENDER_NAME}\" != \"\"]? - \${FAX_SENDER_NAME}:)})\n";
    // TSID = global prefix + the sending fax user's extension (FAX_SENDER, already
    // set in the .call file by fax_send.php) — e.g. prefix 0312555 + extension
    // 1234 = 03125551234 (2026-08-31, user request).
    $conf .= " same => n,Set(FAXOPT(localstationid)={$fax_station_id}\${FAX_SENDER})\n";
    $conf .= " same => n,SendFAX(\${FAX_TIF_PATH},df)\n";
    $conf .= " same => n,Hangup()\n\n";
    $conf .= "exten => h,1,NoOp(Outbound FAX Completed. Status=\${FAXOPT(status)}, Pages=\${FAXOPT(pages)}, Error=\${FAXOPT(error)})\n";
    $conf .= " same => n,Set(FAX_ERR=\${FILTER(A-Za-z0-9_ .:/,\${FAXOPT(error)}: \${FAXOPT(statusstr)})})\n";
    $conf .= " same => n,System(/usr/local/bin/process_outgoing_fax_result.sh \"\${FAX_ID}\" \"\${FAXOPT(status)}\" \"\${FAX_ERR}\" \"\${FAXOPT(pages)}\")\n\n";

    // Pressing a DND / CF / QUEUE lamp key (see the hints above). ARG1 = kind,
    // ARG2 = extension. Only the extension's own devices may switch it.
    $conf .= "; BLF lamp keys: toggle do-not-disturb, cancel call forwarding, queue login/logout\n";
    $conf .= "[aipbx-lamp-toggle]\n";
    $conf .= "exten => s,1,NoOp(Lamp key \${ARG1} for \${ARG2} pressed on \${CHANNEL(endpoint)})\n";
    $conf .= " same => n,Answer()\n";
    $conf .= " same => n,GotoIf(\$[\"\${CUT(CHANNEL(endpoint),-,1)}\" != \"\${ARG2}\"]?deny)\n";
    $conf .= " same => n,GotoIf(\$[\"\${ARG1}\" = \"dnd\"]?dnd)\n";
    $conf .= " same => n,GotoIf(\$[\"\${ARG1}\" = \"cf\"]?cf)\n";
    $conf .= " same => n,GotoIf(\$[\"\${DEVICE_STATE(Custom:QUEUE\${ARG2})}\" = \"INUSE\"]?qout)\n";
    $conf .= " same => n,System(/usr/local/bin/feature_code_action.php queue_login \${ARG2} all &)\n";
    $conf .= " same => n,Goto(done)\n";
    $conf .= " same => n(qout),System(/usr/local/bin/feature_code_action.php queue_logout \${ARG2} all &)\n";
    $conf .= " same => n,Goto(done)\n";
    $conf .= " same => n(dnd),System(/usr/local/bin/feature_code_action.php dnd_toggle \${ARG2} &)\n";
    $conf .= " same => n,Goto(done)\n";
    // Forwarding needs a number, so the key can only cancel it (set it with *72 or in My Phone).
    $conf .= " same => n(cf),GotoIf(\$[\"\${DEVICE_STATE(Custom:CF\${ARG2})}\" != \"INUSE\"]?deny)\n";
    $conf .= " same => n,System(/usr/local/bin/feature_code_action.php cf_cancel \${ARG2} &)\n";
    $conf .= " same => n(done),Playback(beep)\n";
    $conf .= " same => n,Return()\n";
    $conf .= " same => n(deny),Playback(beep)\n";
    $conf .= " same => n,Wait(0.2)\n";
    $conf .= " same => n,Playback(beep)\n";
    $conf .= " same => n,Return()\n\n";

    // Enterprise Adaptive Jitter Buffer (AJB) Subroutine for Callee Channels

    $conf .= "; Enterprise Adaptive Jitter Buffer (AJB) Subroutine for Callee Channels\n";
    $conf .= "[sub-callee-jb]\n";
    $conf .= "exten => s,1,NoOp(Applying Adaptive Jitter Buffer & Outbound Headers to Channel \${CHANNEL})\n";
    $conf .= " same => n,ExecIf(\$[\"\${AIPBX_QUEUE_NAME}\" != \"\"]?Set(PJSIP_HEADER(add,X-AiPBX-Queue)=\${AIPBX_QUEUE_NAME}))\n";
    $conf .= " same => n,ExecIf(\$[\"\${AIPBX_GEOLOCATION_URI}\" != \"\"]?Set(PJSIP_HEADER(add,Geolocation)=\${AIPBX_GEOLOCATION_URI}))\n";
    $conf .= " same => n,ExecIf(\$[\"\${AIPBX_GEOLOCATION_ROUTING}\" != \"\"]?Set(PJSIP_HEADER(add,Geolocation-Routing)=\${AIPBX_GEOLOCATION_ROUTING}))\n";
    $conf .= " same => n,GosubIf(\$[\"\${AIPBX_TRUNK_HEADERS}\" != \"\"]?\${AIPBX_TRUNK_HEADERS},s,1)\n";
    // Not for a fax sent from the portal (AIPBX_FAX, inherited): a jitter buffer
    // reshapes the modem's timing.
    $conf .= jitterBufferLine();
    $conf .= " same => n,Return()\n\n";

    // Tag internal/agent legs with X-AiPBX-Queue when the call originated from Queue().
    $conf .= "[sub-internal-callee-hdr]\n";
    $conf .= "exten => s,1,ExecIf(\$[\"\${AIPBX_QUEUE_NAME}\" != \"\"]?Set(PJSIP_HEADER(add,X-AiPBX-Queue)=\${AIPBX_QUEUE_NAME}))\n";
    $conf .= " same => n,Return()\n\n";

    // Spoken status before a busy / unanswered / unreachable extension's call
    // ends (statusPromptLines): ARG1 busy|noanswer|unavail, ARG2 the extension.
    // An unanswered call hears it as early media (Progress), so a trunk call is
    // not answered and not billed; a fax gets nothing.
    // A queue or ring group rings each member through the member's extension with
    // SKIP_VM=1. The member's prompt is skipped there, as the member's voicemail is:
    // Dial passes the early media of a single callee on, so a sequential ring group
    // would tell the caller "extension 201 is on the phone" before the next member rings.
    // A blind transfer still hears it, like the voicemail rule.
    $conf .= "[sub-status-prompt]\n";
    $conf .= "exten => s,1,GotoIf(\$[\"\${AIPBX_FAX}\" = \"1\"]?done)\n";
    $conf .= " same => n,GotoIf(\$[\"\${SKIP_VM}\" = \"1\" & \"\${BLINDTRANSFER}\" = \"\"]?done)\n";
    $conf .= " same => n,ExecIf(\$[\"\${CHANNEL(state)}\" != \"Up\"]?Progress())\n";
    $conf .= " same => n,GotoIf(\$[\"\${ARG1}\" = \"noanswer\"]?noans)\n";
    $conf .= " same => n,Playback(vm-theperson,noanswer)\n";
    $conf .= " same => n,SayDigits(\${ARG2})\n";
    $conf .= " same => n,Playback(\${IF(\$[\"\${ARG1}\" = \"busy\"]?vm-isonphone:vm-isunavail)}&please-try-again,noanswer)\n";
    $conf .= " same => n,Goto(done)\n";
    // number-not-answering is missing from some prompt languages (Asterisk's Spanish core
    // sounds); those say "nobody is available to take your call" instead of the English sentence.
    $conf .= " same => n(noans),Set(LOCAL(SP_NOANS)=number-not-answering)\n";
    foreach (statusPromptNoAnswerFallbacks() as $lang) {
        $conf .= " same => n,ExecIf(\$[\"\${CHANNEL(language)}\" = \"{$lang}\"]?Set(LOCAL(SP_NOANS)=vm-nobodyavail))\n";
    }
    $conf .= " same => n,Playback(\${SP_NOANS}&please-try-again,noanswer)\n";
    $conf .= " same => n(done),Return()\n\n";

    // Follow Me (DialplanExtensionBuilder): a number of an extension's list is dialled through
    // [followme-confirm] when it must be accepted. The person who answers hears "press 1 to accept";
    // anything else (a mobile's voicemail) hangs that leg up and the others go on ringing.
    // FM_CTX (the user's outbound context) and FM_RING are inherited from the call.
    $conf .= "[followme-confirm]\n";
    $conf .= "exten => _X.,1,Dial(Local/\${EXTEN}@\${FM_CTX}/n,\${FM_RING},U(sub-followme-confirm))\n";
    $conf .= " same => n,Hangup()\n";
    $conf .= "exten => _+X.,1,Dial(Local/\${EXTEN}@\${FM_CTX}/n,\${FM_RING},U(sub-followme-confirm))\n";
    $conf .= " same => n,Hangup()\n\n";
    $conf .= "[sub-followme-confirm]\n";
    $conf .= "exten => s,1,Read(FM_OK,followme/options,1,,2,5)\n";
    $conf .= " same => n,GotoIf(\$[\"\${FM_OK}\" = \"1\"]?ok)\n";
    $conf .= " same => n,Set(GOSUB_RESULT=CONTINUE)\n";
    $conf .= " same => n(ok),Return()\n\n";

    $conf .= "[sub-call-screen]\n";
    $conf .= "exten => s,1,Playback(priv-callpending)\n";
    $conf .= " same => n,GotoIf(\$[\"\${ARG2}\" = \"\"]?prompt)\n";
    $conf .= " same => n,Playback(\${ARG2})\n";
    $conf .= " same => n(prompt),Read(SCREEN_OPT,followme/options,1,,2,5)\n";
    $conf .= " same => n,GotoIf(\$[\"\${SCREEN_OPT}\" = \"1\"]?accept)\n";
    $conf .= " same => n,GotoIf(\$[\"\${SCREEN_OPT}\" = \"3\"]?voicemail)\n";
    $conf .= " same => n,Set(SHARED(AIPBX_SCREEN_DECLINE,\${ARG3})=1)\n";
    $conf .= " same => n,Set(GOSUB_RESULT=CONTINUE)\n";
    $conf .= " same => n,Return()\n";
    $conf .= " same => n(voicemail),Set(SHARED(AIPBX_SCREEN_VM,\${ARG3})=1)\n";
    $conf .= " same => n,Set(GOSUB_RESULT=CONTINUE)\n";
    $conf .= " same => n,Return()\n";
    $conf .= " same => n(accept),Return()\n\n";

    $conf .= "[sub-call-screen-cleanup]\n";
    $conf .= "exten => s,1,Set(SCREEN_UID=\${FILTER(a-zA-Z0-9.-,\${ARG1})})\n";
    $conf .= " same => n,GotoIf(\$[\"\${SCREEN_UID}\" = \"\"]?done)\n";
    $conf .= " same => n,System(rm -f -- /tmp/aipbx-screen-\${SCREEN_UID}.wav)\n";
    $conf .= " same => n(done),Return()\n\n";

    // After-call survey of a queue (DialplanDestinationBuilder): the agent hung up, the caller
    // rates the call 1-5 with a key. ARG1 the queue, ARG2 the question (an announcement).
    // The agent is the extension in MEMBERINTERFACE (Local/<ext>@from-internal-pbx/n).
    require_once dirname(__DIR__) . '/core/LoopbackAuth.php';
    $surveyKey = LoopbackAuth::dialplanToken('queue_survey');
    $conf .= "[sub-queue-survey]\n";
    $conf .= "exten => s,1,Set(LOCAL(agent)=\${FILTER(0-9,\${CUT(MEMBERINTERFACE,@,1)})})\n";
    $conf .= " same => n,Read(QSCORE,\${ARG2},1,,2,6)\n";
    $conf .= " same => n,GotoIf(\$[\"\${FILTER(1-5,\${QSCORE})}\" = \"\"]?done)\n";
    $conf .= " same => n,Set(LOCAL(r)=\${CURL(http://127.0.0.1/api/queue_survey.php?q=\${ARG1}&a=\${agent}&s=\${QSCORE}&u=\${UNIQUEID}&c=\${FILTER(0-9,\${CALLERID(num)})},_k={$surveyKey})})\n";
    $conf .= " same => n,Playback(auth-thankyou)\n";
    $conf .= " same => n(done),Return()\n\n";

    $conf .= "[aipbx-callback-answered]\n";
    $conf .= "exten => s,1,Set(CHANNEL(hangup_handler_push)=aipbx-callback-finished,s,1(\${ARG1},\${ARG2},\${EPOCH}))\n";
    $conf .= " same => n,ExecIf(\$[\"\${AIPBX_AUTO_CB_ID}\" != \"\"]?Gosub(aipbx-auto-callback-result,s,1(customer_answered)))\n";
    // ARG3: a queue's announcement to the agent (DialplanDestinationBuilder), on the agent's phone, before the bridge.
    // Suppressed on blind transfers and cleared immediately after playing so subsequent transfers never replay it.
    $conf .= " same => n,ExecIf(\$[\"\${ARG3}\" != \"\" & \"\${BLINDTRANSFER}\" = \"\"]?Playback(\${FILTER(A-Za-z0-9_/.-,\${ARG3})}))\n";
    $conf .= " same => n,Set(_AIPBX_AGENT_ANNOUNCE=)\n";
    $conf .= " same => n,Set(AIPBX_AGENT_ANNOUNCE=)\n";
    $conf .= " same => n,Return()\n\n";
    $conf .= "[aipbx-callback-finished]\n";
    $conf .= "exten => s,1,System(/usr/local/bin/queue_callback.php complete '\${FILTER(0-9+,\${ARG1})}' '\${FILTER(0-9,\${ARG2})}' '\${FILTER(0-9,\${ARG3})}')\n";
    $conf .= " same => n,Return()\n\n";

    $conf .= "[aipbx-wakeup-answer]\n";
    $conf .= "exten => s,1,NoOp(Wake-up Call Answered ID=\${AIPBX_REMINDER_ID})\n";
    $conf .= " same => n,Answer()\n";
    $conf .= " same => n,Wait(0.5)\n";
    $conf .= " same => n,GotoIf(\$[\"\${AIPBX_WAKEUP_TTS_UUID}\" = \"\"]?wakeup_fallback)\n";
    $conf .= " same => n,AudioSocket(\${AIPBX_WAKEUP_TTS_UUID},127.0.0.1:8791)\n";
    $conf .= " same => n,Goto(wakeup_prompt)\n";
    $conf .= " same => n(wakeup_fallback),Playback(beep)\n";
    $conf .= " same => n,SayUnixTime(,,kM)\n";
    $conf .= " same => n(wakeup_prompt),Read(WAKEUP_CHOICE,beep,1,,2,10)\n";
    $conf .= " same => n,GotoIf(\$[\"\${WAKEUP_CHOICE}\" = \"2\"]?wakeup_snooze)\n";
    $conf .= " same => n,System(/usr/local/bin/wakeup_dialplan.php ack \${FILTER(0-9,\${AIPBX_REMINDER_ID})})\n";
    $conf .= " same => n,Playback(auth-thankyou)\n";
    $conf .= " same => n,Hangup()\n";
    $conf .= " same => n(wakeup_snooze),System(/usr/local/bin/wakeup_dialplan.php snooze \${FILTER(0-9,\${AIPBX_REMINDER_ID})} 10)\n";
    $conf .= " same => n,Playback(auth-thankyou)\n";
    $conf .= " same => n,Hangup()\n\n";

    return $conf;
}

function publishGeneralDialplanConf(string $conf): bool {
    // A restore can compare the generated revision with the active Asterisk dialplan.
    $revision = hash('sha256', $conf);
    $conf .= "\n[aipbx-config-health]\nexten => s,1,NoOp(AiPBX dialplan {$revision})\n same => n,Hangup()\n";

    return writeConfWithRollback('extensions_general.conf', $conf, function() {
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('sync.ctx_general'));
    }, t('sync.ctx_general'));
}
