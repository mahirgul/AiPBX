<?php
/**
 * Single Master File IVR Sync Module (/etc/asterisk/pbx/extensions_ivrs.conf)
 * Consolidates all active IVR menus into a single master dialplan file.
 */

require_once __DIR__ . '/ConfWriter.php';

function syncIVR($ivr_id) {
    return syncAllIVRs();
}

function syncAllIVRs() {
    return withSyncLock('ivrs', '__syncAllIVRsBody');
}

/**
 * Generates the dialplan block of a single IVR menu — a pure function (no DB,
 * split out of __syncAllIVRsBody() so it can be tested).
 *
 * max_failures: every time "i" (invalid key) fires, a per-channel counter
 * (IVR{id}FAILS) is incremented; below the threshold the menu (s,1) plays
 * again from the start, at the threshold the call goes to the
 * invalid_dest_type/id destination. The timeout (t) goes straight to the
 * timeout destination, or — with timeout_repeat — counts in the same counter
 * and plays the menu again first.
 *
 * allow_direct_dial: when on, dialing an active extension number while the
 * IVR menu plays goes straight to the real call logic in [from-internal-pbx]
 * (DND/CF, dual-endpoint parallel ringing etc.) — the logic is NOT
 * DUPLICATED here, it is only handed over with Goto. Numbers that collide
 * with a key already defined in the menu (digit entry) are skipped (defining
 * the same exten twice causes an "already in use" warning on Asterisk reload).
 */
function buildIVRDialplanBlock($ivr, $entries, $active_exts = [], $internal_numbers = [], $outbound_routes = []) {
    $ivr_id = (int) $ivr['id'];
    $title = dialplanText($ivr['title']);
    $prompt = FileHelper::sanitizeAudioPath($ivr['prompt_file']);
    $timeout = intval($ivr['timeout_seconds'] ?: 10);
    $max_failures = max(1, intval($ivr['max_failures'] ?: 3));
    $digit_timeout = max(1, min(10, intval($ivr['digit_timeout'] ?? 3)));
    $fail_var = "IVR{$ivr_id}FAILS";

    $conf = "; Native Dialplan IVR Menu ID {$ivr_id}: {$title}\n";
    $conf .= "[app-ivr-{$ivr_id}]\n";
    $conf .= "exten => s,1,NoOp(Executing Native IVR ID {$ivr_id}: {$title})\n";
    $conf .= " same => n,Answer()\n";
    if (!empty($ivr['language'])) {
        $ivr_lang = preg_replace('/[^a-zA-Z_]/', '', $ivr['language']);
        $conf .= " same => n,Set(CHANNEL(language)={$ivr_lang})\n";
    }
    $conf .= " same => n,Set(TIMEOUT(digit)={$digit_timeout})\n";
    $conf .= " same => n,Set(TIMEOUT(response)={$timeout})\n";
    $conf .= " same => n,Background({$prompt})\n";
    $conf .= " same => n,WaitExten({$timeout})\n\n";

    $used_digits = [];
    if (!empty($entries)) {
        foreach ($entries as $e) {
            $digit = preg_replace('/[^0-9*#]/', '', trim((string) ($e['digit'] ?? ''))) ?? '';
            if ($digit === '' || isset($used_digits[$digit])) {
                continue;
            }
            $used_digits[$digit] = true;
            $entryDestType = sanitizeDestType((string) ($e['dest_type'] ?? ''));
            $conf .= "; Option Digit {$digit}\n";
            $conf .= "exten => {$digit},1,NoOp(IVR {$ivr_id} Pressed Digit {$digit} -> {$entryDestType})\n";
            $conf .= buildDestinationLines($e['dest_type'], $e['dest_id']) . "\n\n";
        }
    }

    if (!empty($ivr['allow_direct_dial'])) {
        $conf .= "; Direct extension dialing during the menu (allow_direct_dial)\n";
        $dialable = [];
        if (!empty($active_exts)) {
            foreach ($active_exts as $e) {
                $ext = preg_replace('/[^0-9]/', '', trim((string) ($e['extension'] ?? ''))) ?? '';
                if ($ext !== '' && !isset($used_digits[$ext]) && !isset($dialable[$ext])) {
                    $dialable[$ext] = "Extension {$ext}";
                }
            }
        }
        if (!empty($internal_numbers)) {
            foreach ($internal_numbers as $in) {
                $num = preg_replace('/[^0-9]/', '', trim((string) ($in['number'] ?? ''))) ?? '';
                if ($num !== '' && !isset($used_digits[$num]) && !isset($dialable[$num])) {
                    $dialable[$num] = "Internal Target {$num}";
                }
            }
        }
        foreach ($dialable as $ext => $desc) {
            $conf .= "exten => {$ext},1,NoOp(IVR {$ivr_id} Direct Dial to {$desc})\n";
            $conf .= " same => n,Goto(from-internal-pbx,{$ext},1)\n\n";
        }

        if (!empty($outbound_routes)) {
            $conf .= "; Outbound route patterns dialable during the menu (internal/inter-PBX)\n";
            foreach ($outbound_routes as $r) {
                $pattern = trim($r['match_pattern'] ?? '');
                if ($pattern === '') continue;
                $pat_clean = preg_replace('/[^0-9NXZnxz.\[\]_!*#+-]/', '', $pattern);
                if ($pat_clean === '') continue;
                $ext_rule = ($pat_clean[0] === '_' || preg_match('/^[+0-9*#]+$/', $pat_clean)) ? $pat_clean : "_{$pat_clean}";
                if (isset($used_digits[$ext_rule]) || isset($dialable[$ext_rule])) continue;
                if (in_array($ext_rule, ['_.', '_!', '_X.', '_X!'], true)) continue;
                $r_name = dialplanText($r['route_name'] ?? 'Route');
                $rg = max(1, (int) ($r['route_group'] ?? 1));
                $target_ctx = $rg > 1 ? "from-internal-outbound-{$rg}" : 'from-internal-pbx';
                $conf .= "exten => {$ext_rule},1,NoOp(IVR {$ivr_id} Direct Dial to Outbound Route {$r_name}: \${EXTEN})\n";
                $conf .= " same => n,Goto({$target_ctx},\${EXTEN},1)\n\n";
            }
        }
    }

    $timeoutDestType = sanitizeDestType((string) ($ivr['timeout_dest_type'] ?? ''));
    $invalidDestType = sanitizeDestType((string) ($ivr['invalid_dest_type'] ?? ''));

    $conf .= "; Timeout Destination\n";
    $conf .= "exten => t,1,NoOp(IVR {$ivr_id} Timed Out -> {$timeoutDestType})\n";
    if (!empty($ivr['timeout_repeat'])) {
        // No key pressed: "Please try again." and the menu once more; it counts
        // with the wrong keys, so after max_failures the timeout destination follows.
        $conf .= " same => n,Set({$fail_var}=\$[0\${{$fail_var}} + 1])\n";
        $conf .= " same => n,GotoIf(\$[0\${{$fail_var}} >= {$max_failures}]?tdest)\n";
        $conf .= " same => n,Playback(please-try-again)\n";
        $conf .= " same => n,Goto(s,1)\n";
        $conf .= " same => n(tdest),NoOp(IVR {$ivr_id} no key {$max_failures} times -> {$timeoutDestType})\n";
    }
    $conf .= buildDestinationLines($ivr['timeout_dest_type'], $ivr['timeout_dest_id']) . "\n\n";

    $conf .= "; Invalid Destination - {$max_failures} failed attempts repeat the menu\n";
    $conf .= "exten => i,1,NoOp(IVR {$ivr_id} Invalid Digit)\n";
    // "Invalid choice." before the menu repeats: without it the caller heard
    // the menu start again and could not tell the key was wrong.
    $conf .= " same => n,Playback(conf-errormenu)\n";
    $conf .= " same => n,Set({$fail_var}=\$[0\${{$fail_var}} + 1])\n";
    $conf .= " same => n,GotoIf(\$[0\${{$fail_var}} < {$max_failures}]?s,1)\n";
    $conf .= " same => n,NoOp(IVR {$ivr_id} Max Invalid Attempts ({$max_failures}) Reached -> {$invalidDestType})\n";
    $conf .= buildDestinationLines($ivr['invalid_dest_type'], $ivr['invalid_dest_id']) . "\n\n";

    $conf .= "exten => h,1,Hangup()\n\n";

    return $conf;
}

function __syncAllIVRsBody() {
    $db = getDB();
    $ivrs = $db->query("SELECT * FROM pbx_ivrs WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $active_exts = $db->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1 AND extension_type = 'sip'")->fetchAll(PDO::FETCH_ASSOC);
    $internal_numbers = function_exists('internalNumberEntries') ? internalNumberEntries() : [];
    $outbound_routes = $db->query("SELECT id, route_name, match_pattern, is_internal, route_group FROM pbx_outbound_routes WHERE is_active = 1 AND is_internal = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $conf = "; ==========================================================\n";
    $conf .= "; Master IVR Dialplan Menus (Auto-generated by AI PBX)\n";
    $conf .= "; ==========================================================\n\n";

    foreach ($ivrs as $ivr) {
        $e_st = $db->prepare("SELECT * FROM pbx_ivr_entries WHERE ivr_id = ? ORDER BY digit ASC");
        $e_st->execute([$ivr['id']]);
        $entries = $e_st->fetchAll(PDO::FETCH_ASSOC);

        $conf .= buildIVRDialplanBlock($ivr, $entries, $active_exts, $internal_numbers, $outbound_routes);
    }

    if (function_exists('buildIvrDataStepsConf')) {
        $ok = withSyncLock('ivr_data_steps', static function () use ($db, $conf) {
            $dataConf = buildIvrDataStepsConf($db);
            return writeConfsWithRollback([
                'extensions_ivrs.conf' => $conf,
                'extensions_ivrdata.conf' => $dataConf,
            ], function () {
                AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('pending_sync.domain_ivrs'));
            }, t('pending_sync.domain_ivrs'));
        });
    } else {
        $ok = writeConfWithRollback("extensions_ivrs.conf", $conf, function() {
            AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('pending_sync.domain_ivrs'));
        }, t('pending_sync.domain_ivrs'));
    }

    // Delete old individual IVR files only after the consolidated config reloads cleanly.
    $old_files = glob(ASTERISK_PBX_DIR . '/extensions_ivr_*.conf');
    if (is_array($old_files)) {
        foreach ($old_files as $f) {
            FileHelper::deleteFile($f);
        }
    }

    return $ok;
}
