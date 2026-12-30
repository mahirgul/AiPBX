<?php
require_once __DIR__ . '/DialplanRecording.php';
require_once __DIR__ . '/../services/AudioSelectionHelper.php';
/**
 * PBX Destination & Call Center Fallback Dialplan Builder
 *
 * Extracted from DialplanBuilders.php to keep destination routing (queues, IVRs,
 * time conditions, extensions, ring groups, conferences, voicemail, fax,
 * outbound routes, announcements, AI apps, and hangup actions) in a focused module.
 */

/**
 * Behaviour after a queue timeout/failure.
 *
 * Supported actions (aligned 1:1 with QueueService::FALLBACK_ACTIONS):
 *   - 'hangup'       : hang up immediately
 *   - 'forward'      : forward to numeric extension `$target`
 *   - 'announcement' : play selected announcement(s) from `$announcements` then hang up
 *                      (when multiple and `$random === false`, plays all sequentially;
 *                       when multiple and `$random === true`, picks one at random via `${RAND(1,N)}`)
 *   - 'closed_msg'   : legacy alias for 'announcement' (falls back to `custom/closed` if list empty)
 *
 * @param mixed $announcements JSON array string, PHP array, or comma-separated audio paths
 * @return list<string>
 */
function buildCallCenterFallbackLines($action = 'hangup', $target = '', $announcements = null, bool $random = false) {
    $action = trim((string) ($action ?? 'hangup'));
    $target = preg_replace('/[^0-9]/', '', (string) ($target ?? ''));

    if ($action === 'forward' && $target !== '') {
        $dest_lines = buildDestinationLines('extension', $target);
        return array_values(array_filter(explode("\n", $dest_lines), fn($l) => trim($l) !== ''));
    }

    if ($action === 'announcement' || $action === 'closed_msg') {
        $files = AudioSelectionHelper::sanitizeForDialplan($announcements);
        if ($files === [] && $action === 'closed_msg') {
            $files = ['custom/closed'];
        }
        if ($files === []) {
            return [" same => n,Hangup()"];
        }
        if (count($files) === 1) {
            return [
                " same => n,Playback({$files[0]})",
                " same => n,Hangup()",
            ];
        }
        if (!$random) {
            $lines = [];
            foreach ($files as $file) {
                $lines[] = " same => n,Playback({$file})";
            }
            $lines[] = " same => n,Hangup()";
            return $lines;
        }

        // Multiple announcements with random order: pick one announcement at random via ${RAND(1,N)}.
        static $fallback_rand_seq = 0;
        $seq = ++$fallback_rand_seq;
        $count = count($files);
        $endLabel = "qfb_{$seq}_end";
        $lines = [" same => n,Set(AIPBX_FB_IDX=\${RAND(1,{$count})})"];
        for ($i = 1; $i < $count; $i++) {
            $lines[] = " same => n,GotoIf(\$[\"\${AIPBX_FB_IDX}\" = \"{$i}\"]?qfb_{$seq}_{$i})";
        }
        $lines[] = " same => n,Goto(qfb_{$seq}_{$count})";
        foreach ($files as $idx => $file) {
            $n = $idx + 1;
            $lines[] = " same => n(qfb_{$seq}_{$n}),Playback({$file})";
            if ($n < $count) {
                $lines[] = " same => n,Goto({$endLabel})";
            }
        }
        $lines[] = " same => n({$endLabel}),Hangup()";
        return $lines;
    }

    return [" same => n,Hangup()"];
}

/**
 * Format Native Dialplan Destination Lines
 */
function buildDestinationLines($dest_type, $dest_id, $orig_did = '', $depth = 0) {
    $db = getDB();
    $lines = [];
    $internal_dial_timeout = intval(getSystemSetting('pjsip_internal_dial_timeout', '30'));

    switch ($dest_type) {
        case 'builtin_ai_agent':
        case 'ai_app':
            // AI → Applications: its own context answers, speaks and goes on (SyncAiApps.php).
            $lines[] = " same => n,Goto(aipbx-ai-app-" . (int) $dest_id . ",s,1)";
            break;

        case 'ivr_data':
            // Roadmap 2.3: IVR Data Step context (SyncIvrDataSteps.php).
            $lines[] = " same => n,Goto(aipbx-ivr-data-" . (int) $dest_id . ",s,1)";
            break;

        case 'call_modifier':
            $stMod = $db->prepare('SELECT * FROM pbx_call_modifiers WHERE id = ? AND is_active = 1');
            $stMod->execute([(int) $dest_id]);
            $mod = $stMod->fetch(PDO::FETCH_ASSOC);
            // $depth: a modifier that leads to itself (or a ring of them) must end.
            if ($mod && $depth < 5) {
                if (($mod['mod_type'] ?? '') === 'language') {
                    $lang = (string) ($mod['mod_value'] ?? '');
                    if (in_array($lang, getAvailableLanguages(), true)) {
                        $lines[] = " same => n,Set(CHANNEL(language)={$lang})";
                    }
                } elseif (($mod['mod_type'] ?? '') === 'queue_priority') {
                    $prio = max(0, min(100, (int) ($mod['mod_value'] ?? 0)));
                    $lines[] = " same => n,Set(QUEUE_PRIO={$prio})";
                } elseif (($mod['mod_type'] ?? '') === 'cid_prefix') {
                    $prefix = dialplanText((string) ($mod['mod_value'] ?? ''));
                    if ($prefix !== '') {
                        $lines[] = " same => n,Set(CALLERID(name)={$prefix} \${CALLERID(name)})";
                    }
                }
                $next = buildDestinationLines((string) $mod['dest_type'], (string) ($mod['dest_id'] ?? ''), $orig_did, $depth + 1);
                if ($next !== '') {
                    $lines[] = $next;
                }
            } else {
                // Deleted or switched off: the call must not run on into whatever follows.
                $lines[] = " same => n,Hangup()";
            }
            break;

        case 'queue':
            // 2026-08-19: queue timeout/fallback/recording settings are per queue (pbx_queues)
            // now, not global sys_settings — several queues can behave differently.
            // Destination pickers store queue_name (which may be all-numeric, e.g. "7261"),
            // so match queue_name first and only fall back to numeric primary key id for legacy rows.
            $q_row = $db->prepare("SELECT * FROM pbx_queues WHERE queue_name = ? LIMIT 1");
            $q_row->execute([(string)$dest_id]);
            $q = $q_row->fetch();
            if (!$q && is_numeric($dest_id)) {
                $q_row = $db->prepare("SELECT * FROM pbx_queues WHERE id = ? LIMIT 1");
                $q_row->execute([(int)$dest_id]);
                $q = $q_row->fetch();
            }
            $sanitized_dest = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$dest_id);
            $raw_q_name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($q['queue_name'] ?? ''));
            $q_name = $raw_q_name !== '' ? $raw_q_name : ($sanitized_dest !== '' ? $sanitized_dest : 'queue_cc');
            $qId = (int) ($q['id'] ?? 0);
            $preAiId = (int) ($q['pre_queue_ai_app_id'] ?? 0);
            if ($qId > 0 && $preAiId > 0) {
                $aiActive = false;
                try {
                    $stAi = $db->prepare('SELECT 1 FROM pbx_ai_apps WHERE id = ? AND is_active = 1');
                    $stAi->execute([$preAiId]);
                    $aiActive = (bool) $stAi->fetchColumn();
                } catch (\Throwable $e) {
                }
                if ($aiActive) {
                    static $preq_seq = 0;
                    $preqSkip = "preq_{$qId}_" . (++$preq_seq);
                    $lines[] = " same => n,GotoIf(\$[\"\${AIPBX_PRE_QUEUE_DONE_{$qId}}\" = \"1\"]?{$preqSkip})";
                    $lines[] = " same => n,Set(__AIPBX_PRE_QUEUE_DONE_{$qId}=1)";
                    $lines[] = " same => n,Set(__AIPBX_PRE_QUEUE_Q={$qId})";
                    $lines[] = " same => n,Goto(aipbx-ai-app-{$preAiId},s,1)";
                    $lines[] = " same => n({$preqSkip}),NoOp(Pre-Queue AI completed for queue {$qId})";
                }
            }

            $recordQueue = !empty($q['record_enabled'] ?? 1);
            if ($recordQueue) {
                // Queue's AGI hook runs on the CALLER only after an agent answers.
                // Preparing a name here must not create a file or link an unanswered call to one.
                $rec_format = in_array($q['record_format'] ?? '', QUEUE_RECORD_FORMATS, true) ? $q['record_format'] : 'wav';
                require_once __DIR__ . '/../services/PrivacyService.php';
                $recordOptions = ltrim(PrivacyService::mixMonitorOptionSuffix(), ',');
                $lines[] = " same => n,Set(AIPBX_QUEUE_REC_FILE=" . dialplanRecordingPath('inbound', '', $rec_format) . ")";
                $lines[] = " same => n,Set(AIPBX_QUEUE_REC_OPTIONS={$recordOptions})";
                if (($q['record_mode'] ?? 'answer') === 'enter') {
                    // From entering the queue (hold music included), as before 1.80. Not over a
                    // recording the inbound route already runs, nor when the caller opted out.
                    // The label is unique per use: a time condition can send several branches here.
                    static $queue_label_seq = 0;
                    $skip = 'queue_rec_' . (++$queue_label_seq);
                    $lines[] = " same => n,GotoIf(\$[\"\${PRIVACY_NO_RECORD}\" = \"1\" | \"\${MIXMONITOR_FILENAME}\" != \"\"]?{$skip})";
                    $lines[] = " same => n,MixMonitor(\${AIPBX_QUEUE_REC_FILE}" . ($recordOptions !== '' ? ",{$recordOptions}" : '') . ")";
                    $lines[] = " same => n,Set(CDR(userfield)=\${MIXMONITOR_FILENAME})";
                    $lines[] = " same => n({$skip}),NoOp(Queue recording: \${MIXMONITOR_FILENAME})";
                    $recordQueue = false;   // no hook after the answer
                }
            }
            // A language set on the queue itself overrides the language set so
            // far (inbound route/IVR) — queue hold prompts (announce-holdtime/
            // position) play in the caller's channel language; the most specific
            // (closest to the end) setting wins.
            if (!empty($q['language'])) {
                $q_lang = preg_replace('/[^a-zA-Z_]/', '', $q['language']);
                $lines[] = " same => n,Set(CHANNEL(language)={$q_lang})";
            }
            $queue_timeout = intval($q['max_wait_seconds'] ?? 300) ?: 300;
            // Answered first: an unanswered caller heard none of the queue's
            // music or position/hold-time announcements (only 180 Ringing went out).
            $lines[] = " same => n,ExecIf(\$[\"\${CHANNEL(state)}\" != \"Up\"]?Answer())";
            // A member's own voicemail must not take the queue call (SKIP_VM, as for a secretary).
            $lines[] = " same => n,Set(__SKIP_VM=1)";
            $join_file = FileHelper::sanitizeAudioPath((string) ($q['join_announce'] ?? ''));
            if ($join_file !== '') {
                $lines[] = " same => n,Playback({$join_file})";
            }
            static $ai_ho_seq = 0;
            $aiSkip = 'q_ai_ho_' . (++$ai_ho_seq);
            $lines[] = " same => n,GotoIf(\$[\${LEN(\${AI_SUMMARY})} = 0]?{$aiSkip})";
            $lines[] = " same => n,Set(AIPBX_AI_HANDOVER=\${FILTER(A-Za-z0-9 ._:,\${AI_SUMMARY})})";
            $lines[] = " same => n,GotoIf(\$[\${LEN(\${AIPBX_AI_HANDOVER})} = 0]?{$aiSkip})";
            $lines[] = " same => n,Set(CALLERID(name)=\${CALLERID(name)} | \${AIPBX_AI_HANDOVER:0:60})";
            $lines[] = " same => n({$aiSkip}),NoOp()";
            $queueAgi = $recordQueue ? ",/usr/local/bin/queue_record.php" : '';
            // After-call survey: with "c" the caller stays when the agent hangs up and is asked to rate.
            $survey = !empty($q['survey_enabled']) ? FileHelper::sanitizeAudioPath((string) ($q['survey_announce'] ?? '')) : '';
            if ($survey !== '') {
                $lines[] = " same => n,Set(MEMBERINTERFACE=)";
            }
            $lines[] = ' same => n,ExecIf($["${QUEUE_PRIO}" = "" & "${AIPBX_PHONEBOOK_VIP}" = "1"]?Set(QUEUE_PRIO=100))';
            $defaultPrio = max(0, min(100, (int) ($q['default_priority'] ?? 0)));
            if ($defaultPrio > 0) {
                $lines[] = " same => n,ExecIf(\$[\"\${QUEUE_PRIO}\" = \"\"]?Set(QUEUE_PRIO={$defaultPrio}))";
            }
            $lines[] = " same => n,Set(__AIPBX_QUEUE_NAME={$q_name})";
            // Announcement to the agent: played on the agent's own phone by the U() gosub of the
            // member's Dial (aipbx-callback-answered, ARG3), after the agent answers and before the
            // queue connects, while the caller still hears the hold music. Not queues.conf "announce":
            // app_queue plays that on the Local member channel between answer and bridge, and with
            // Local/.../n members and a WebRTC (Opus) agent the audio to the agent then stops at
            // random. One underscore: the member's Local channel gets it, nothing beyond it.
            $agent_file = FileHelper::sanitizeAudioPath((string) ($q['agent_announce'] ?? ''));
            $lines[] = " same => n,Set(_AIPBX_AGENT_ANNOUNCE={$agent_file})";
            $lines[] = " same => n,Queue({$q_name}," . ($survey !== '' ? 'tTc' : 'tT') . ",,,{$queue_timeout}{$queueAgi})";
            $lines[] = " same => n,Set(_AIPBX_AGENT_ANNOUNCE=)";
            $lines[] = " same => n,Set(AIPBX_AGENT_ANNOUNCE=)";
            $lines[] = " same => n,Set(__SKIP_VM=0)";
            if ($survey !== '') {
                static $survey_label_seq = 0;
                $nos = 'qsurvey_no_' . (++$survey_label_seq);
                $lines[] = " same => n,GotoIf(\$[\"\${MEMBERINTERFACE}\" = \"\"]?{$nos})";
                $lines[] = " same => n,Gosub(sub-queue-survey,s,1({$q_name},{$survey}))";
                $lines[] = " same => n,Hangup()";
                $lines[] = " same => n({$nos}),NoOp(Queue {$q_name}: not answered)";
            }
            $lines = array_merge($lines, buildCallCenterFallbackLines(
                $q['fallback_action'] ?? 'hangup',
                $q['fallback_target'] ?? '',
                $q['fallback_announcements_json'] ?? null,
                !empty($q['fallback_random'])
            ));
            break;

        case 'ivr':
            $lines[] = " same => n,Goto(app-ivr-" . intval($dest_id) . ",s,1)";
            break;

        case 'time_condition':
            $lines[] = " same => n,Goto(app-timecondition-" . intval($dest_id) . ",s,1)";
            break;

        case 'extension':
            if ($dest_id === '__did__') {
                $lines[] = " same => n,GotoIf(\$[\${DIALPLAN_EXISTS(from-internal-pbx-ortak,\${EXTEN},1)}]?from-internal-pbx-ortak,\${EXTEN},1)";
                $extLengths = [4, 5, 3, 6, 2];
                try {
                    $dbLens = $db->query("SELECT DISTINCT CHAR_LENGTH(extension) FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($dbLens as $dl) {
                        $dl = (int)$dl;
                        if ($dl > 0 && !in_array($dl, $extLengths, true)) {
                            $extLengths[] = $dl;
                        }
                    }
                } catch (\Throwable $e) {
                    // keep default lengths
                }
                foreach ($extLengths as $tailLen) {
                    $lines[] = " same => n,GotoIf(\$[\$[\${LEN(\${EXTEN})} > {$tailLen}] & \$[\${DIALPLAN_EXISTS(from-internal-pbx-ortak,\${EXTEN:-{$tailLen}},1)}]]?from-internal-pbx-ortak,\${EXTEN:-{$tailLen}},1)";
                }
                $lines[] = " same => n,NoOp(Auto-matched extension for DID \${EXTEN} not found)";
                $lines[] = " same => n,Playtones(congestion)";
                $lines[] = " same => n,Congestion(10)";
                $lines[] = " same => n,Hangup(1)";
                break;
            }
            // Into the extension's own line of the internal plan, not a second copy
            // of its dial lines: the copy skipped the boss-secretary filter, so a DID,
            // IVR key or time condition reached a boss unfiltered.
            $ext = preg_replace('/[^0-9]/', '', $dest_id);
            $lines[] = " same => n,Set(CHANNEL(accountcode)={$ext})";
            $lines[] = " same => n,GotoIf(\$[\${DIALPLAN_EXISTS(from-internal-pbx-ortak,{$ext},1)}]?from-internal-pbx-ortak,{$ext},1)";
            $lines[] = " same => n,NoOp(Extension {$ext} not found)";
            $lines[] = " same => n,Congestion(10)";
            $lines[] = " same => n,Hangup(1)";
            break;

        case 'ring_group':
            $lines[] = " same => n,Goto(app-ringgroup-" . intval($dest_id) . ",s,1)";
            break;

        case 'conference':
            $lines[] = " same => n,Goto(app-confbridge-" . intval($dest_id) . ",s,1)";
            break;

        case 'paging':
            $lines[] = " same => n,Goto(app-paging-" . intval($dest_id) . ",s,1)";
            break;

        case 'voicemail':
            $vm_ext = preg_replace('/[^0-9]/', '', (string)$dest_id);
            $lines[] = " same => n,VoiceMail({$vm_ext}@default,u)";
            $lines[] = " same => n,Hangup()";
            break;

        case 'voicemail_blast':
            $lines[] = " same => n,Goto(app-vmblast-" . intval($dest_id) . ",s,1)";
            break;

        case 'fax':
            // Prefer explicit fax unit/extension ($dest_id) when selected; fall back to
            // the inbound DID ($orig_did, keeping ${EXTEN} for pattern DIDs) or 'default'.
            $destClean = preg_replace('/[^0-9A-Za-z_.+*#-]/', '', (string) $dest_id);
            if ($destClean !== '') {
                $target = $destClean;
            } elseif ($orig_did === '${EXTEN}') {
                $target = '${EXTEN}';
            } else {
                $target = preg_replace('/[^0-9A-Za-z_.+*#-]/', '', (string) $orig_did);
            }
            $target = $target !== '' ? $target : 'default';
            $lines[] = " same => n,Goto(from-trunk-fax,{$target},1)";
            break;

        case 'outbound_route':
            // Sent straight to the chosen route (its trunks, number manipulation
            // and caller ID) with the DID as the dialled number; the route's
            // pattern is not checked. Inactive/missing route: normal group-1 routing.
            $target = !empty($orig_did)
                ? $orig_did
                : '${IF($["${CDR(did)}" != "" & "${CDR(did)}" != "s"]?${CDR(did)}:${EXTEN})}';
            $route_active = false;
            if (is_numeric($dest_id)) {
                $st = $db->prepare("SELECT 1 FROM pbx_outbound_routes WHERE id = ? AND is_active = 1");
                $st->execute([(int)$dest_id]);
                $route_active = (bool)$st->fetchColumn();
            }
            $lines[] = " same => n,Set(CDR(direction)=outbound)";
            $lines[] = $route_active
                ? " same => n,Goto(outbound-route-" . (int)$dest_id . ",{$target},1)"
                : " same => n,Goto(from-internal-outbound-1,{$target},1)";
            break;

        case 'announcement':
            $sound_file = '';
            if (is_numeric($dest_id)) {
                $st = $db->prepare("SELECT audio_file FROM pbx_announcements WHERE id = ? AND is_active = 1");
                $st->execute([$dest_id]);
                $sound_file = $st->fetchColumn() ?: '';
            } else {
                $sound_file = toCleanAscii($dest_id);
            }
            if (!empty($sound_file)) {
                $sound_clean = FileHelper::sanitizeAudioPath($sound_file);
                $lines[] = " same => n,Playback({$sound_clean})";
            }

            // Destination after the announcement ends. `post_dest_type`/
            // `post_dest_id` were saved by the panel but NEVER READ HERE: the
            // call was hung up whatever was selected (2026-09-01 field audit).
            //
            // $depth keeps an announcement -> announcement chain from going
            // on forever.
            $next_type = '';
            $next_id  = '';
            if (is_numeric($dest_id)) {
                $ps = $db->prepare("SELECT post_dest_type, post_dest_id FROM pbx_announcements WHERE id = ?");
                $ps->execute([$dest_id]);
                if ($row = $ps->fetch(PDO::FETCH_ASSOC)) {
                    $next_type = trim((string)($row['post_dest_type'] ?? ''));
                    $next_id  = trim((string)($row['post_dest_id'] ?? ''));
                }
            }

            if ($next_type !== '' && $depth < 3) {
                $lines[] = buildDestinationLines($next_type, $next_id, $orig_did, $depth + 1);
            } else {
                if ($depth >= 3) {
                    $lines[] = " same => n,NoOp(Announcement chain too deep, hanging up)";
                }
                $lines[] = " same => n,Hangup()";
            }
            break;

        case 'hangup':
        default:
            if ($dest_type !== 'hangup' && $dest_type !== '') {
                try {
                    if (!class_exists('\PBX\Destinations\DestinationRegistry', false)) {
                        $regFile = dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
                        if (is_file($regFile)) {
                            require_once $regFile;
                        }
                    }
                    if (class_exists('\PBX\Destinations\DestinationRegistry', false)) {
                        $pluginMod = \PBX\Destinations\DestinationRegistry::getModule((string) $dest_type);
                        if ($pluginMod instanceof \PBX\Destinations\PBXPluginDestinationInterface) {
                            $pluginLines = trim($pluginMod->buildDialplanLines((string) $dest_id, (string) $orig_did, (int) $depth));
                            if ($pluginLines !== '') {
                                return $pluginLines;
                            }
                            $lines[] = " same => n,Hangup()";
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('DialplanDestinationBuilder plugin dest error: ' . $e->getMessage());
                }
            }
            $ha_stmt = $db->prepare("SELECT ha.action_type, anc.audio_file FROM pbx_hangup_actions ha LEFT JOIN pbx_announcements anc ON ha.announcement_id = anc.id WHERE ha.action_key = ? AND ha.is_active = 1 AND (anc.id IS NULL OR anc.is_active = 1)");
            $ha_stmt->execute([$dest_id]);
            $ha_row = $ha_stmt->fetch(PDO::FETCH_ASSOC);
            $action_type = $ha_row['action_type'] ?? $dest_id;

            if (!empty($ha_row['audio_file'])) {
                $sound_clean = FileHelper::sanitizeAudioPath($ha_row['audio_file']);
                $lines[] = " same => n,Playback({$sound_clean})";
            }

            if ($action_type === 'busy' || $dest_id === 'busy') {
                $lines[] = " same => n,Busy(10)";
            } elseif ($action_type === 'congestion' || $dest_id === 'congestion') {
                $lines[] = " same => n,Congestion(10)";
            } else {
                $lines[] = " same => n,Hangup()";
            }
            break;
    }

    return implode("\n", $lines);
}
