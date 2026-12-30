<?php
/**
 * Time Condition Sync Module (/etc/asterisk/pbx/extensions_timecondition_<id>.conf)
 */

require_once __DIR__ . '/ConfWriter.php';
require_once __DIR__ . '/../services/TimeGroupDates.php';

function syncTimeCondition($tc_id) {
    // Unlike the other domains, every time condition writes ITS OWN file
    // (extensions_timecondition_<id>.conf) — so the lock is per ID:
    // concurrent edits of different time conditions do not wait for each
    // other, only concurrent calls for the SAME ID are serialized.
    // (syncAllTimeConditions() calls this function in a loop — keeping the
    // lock per ID here, not around the loop, avoids a self-deadlock.)
    return withSyncLock('timecondition_' . intval($tc_id), function() use ($tc_id) {
        return __syncTimeConditionBody($tc_id);
    });
}

function __syncTimeConditionBody($tc_id) {
    $tc_id = (int) $tc_id;
    if ($tc_id <= 0) {
        return false;
    }
    $db = getDB();
    $st = $db->prepare("SELECT * FROM pbx_time_conditions WHERE id = ?");
    $st->execute([$tc_id]);
    $tc = $st->fetch();

    $filename = "extensions_timecondition_{$tc_id}.conf";
    $filepath = ASTERISK_PBX_DIR . '/' . $filename;

    if (!$tc || intval($tc['is_active']) !== 1) {
        FileHelper::deleteFile($filepath);
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('sync.ctx_time_condition'));
        return true;
    }

    $title = dialplanText($tc['title']);

    // Rule list: [{time_group_id, match_dest_type, match_dest_id}, ...]
    // Same schema as TimeConditionService::saveTimeCondition().
    // Evaluated in order; the FIRST rule whose time matches wins. If
    // rules_json is empty (an old/single-rule record) the plain columns are
    // used as one rule.
    $rule_defs = [];
    if (!empty($tc['rules_json'])) {
        $decoded = json_decode($tc['rules_json'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $er) {
                if (!empty($er['time_group_id']) && !empty($er['match_dest_type'])) {
                    $rule_defs[] = $er;
                }
            }
        }
    }
    if (empty($rule_defs) && intval($tc['time_group_id']) > 0) {
        $rule_defs[] = [
            'time_group_id' => $tc['time_group_id'],
            'match_dest_type' => $tc['match_dest_type'],
            'match_dest_id' => $tc['match_dest_id']
        ];
    }

    $day_map = [1=>'mon', 2=>'tue', 3=>'wed', 4=>'thu', 5=>'fri', 6=>'sat', 7=>'sun'];
    $resolved_rules = [];
    $holidays = [];
    $open_days = [];
    foreach ($rule_defs as $rd) {
        $tg_st = $db->prepare("SELECT * FROM pbx_time_groups WHERE id = ? AND is_active = 1");
        $tg_st->execute([intval($rd['time_group_id'])]);
        $tg = $tg_st->fetch();
        if (!$tg) continue;

        $t_start = substr((string) ($tg['time_start'] ?? '08:30:00'), 0, 5);
        $t_end = substr((string) ($tg['time_end'] ?? '17:30:00'), 0, 5);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $t_start)) {
            $t_start = '08:30';
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $t_end)) {
            $t_end = '17:30';
        }
        $days_raw = $tg['days_of_week'] ?? '1,2,3,4,5';

        $ast_days = [];
        foreach (explode(',', $days_raw) as $d) {
            $d = strtolower(trim($d));
            if (isset($day_map[$d])) {
                $ast_days[] = $day_map[$d];
            } elseif (in_array($d, $day_map, true)) {
                $ast_days[] = $d;
            }
        }

        $days_str = '*';
        if (count($ast_days) === 5 && !array_diff(['mon','tue','wed','thu','fri'], $ast_days)) {
            $days_str = 'mon-fri';
        } elseif (!empty($ast_days)) {
            $days_str = implode('&', $ast_days);
        }

        // Optional dates that repeat every year (24 & 31 of December…). Stored
        // normalized by the service; validate before adding holidays so a
        // hand-edited invalid group is skipped completely.
        $mdays_str = '*';
        $months_str = '*';
        try {
            $mdays_str = TimeGroupDates::asteriskDays(TimeGroupDates::normalizeDays((string) ($tg['days_of_month'] ?? '')));
            $months_str = TimeGroupDates::asteriskMonths(TimeGroupDates::normalizeMonths((string) ($tg['months'] ?? '')));
        } catch (\InvalidArgumentException $e) {
            // A row edited by hand: never write it to the dialplan; the group then matches no date.
            continue;
        }

        // Holidays and open make-up workdays (priority: open > closed > weekday mask).
        $ruleClosed = [];
        $ruleOpen = [];
        foreach ((array)json_decode($tg['holidays_json'] ?? '[]', true) as $h) {
            $h = trim((string)$h);
            // Only YYYY-MM-DD is accepted; nothing else reaches the dialplan.
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $h)) {
                $ruleClosed[$h] = true;
            }
        }
        // The holiday calendars the group picked (Time Conditions -> Holidays); past days are left out.
        if (!empty($tg['holiday_calendar_ids'])) {
            require_once __DIR__ . '/../services/HolidayCalendarService.php';
            $overrides = HolidayCalendarService::overridesFor((string) $tg['holiday_calendar_ids'], date('Y-m-d', strtotime('-1 day')));
            foreach ($overrides['closed'] as $h) {
                $ruleClosed[$h] = true;
            }
            foreach ($overrides['open'] as $od) {
                $ruleOpen[$od] = true;
                $open_days[$od] = true;
            }
        }
        foreach (array_keys($ruleOpen) as $od) {
            unset($ruleClosed[$od]);
        }
        foreach (array_keys($ruleClosed) as $h) {
            $holidays[$h] = true;
        }

        $resolved_rules[] = [
            'time' => "{$t_start}-{$t_end}",
            'days' => $days_str,
            'mdays' => $mdays_str,
            'months' => $months_str,
            'match_dest_type' => $rd['match_dest_type'],
            'match_dest_id' => $rd['match_dest_id'] ?? '',
            'closed_dates' => $ruleClosed,
            'open_dates' => $ruleOpen,
        ];
    }

    $tz = trim((string) ($tc['timezone'] ?? ''));
    if ($tz !== '' && !in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
        $tz = '';
    }

    $conf = "; Native Dialplan Time Condition ID {$tc_id}: {$title} (Auto-generated by AI PBX)\n";
    $conf .= "[app-timecondition-{$tc_id}]\n";
    $conf .= "exten => s,1,NoOp(Evaluating Native Time Condition ID {$tc_id}: {$title})\n";

    // Instant manual Day/Night override via AstDB (set from portal or *28<id> phone key)
    $openLabel = !empty($resolved_rules) ? 'tc_rule_0' : 'tc_force_open';
    $conf .= " same => n,Set(TC_OVERRIDE=\${DB(TC_OVERRIDE/{$tc_id})})\n";
    $conf .= " same => n,GotoIf(\$[\"\${TC_OVERRIDE}\" = \"force_open\"]?{$openLabel})\n";
    $conf .= " same => n,GotoIf(\$[\"\${TC_OVERRIDE}\" = \"force_closed\"]?tc_nomatch)\n";

    // Evaluation priority: open make-up workdays > closed holidays > weekday mask.
    // GotoIfTime has no YEAR field, so full YYYY-MM-DD dates are compared via BUGUN.
    $effectiveHolidays = array_diff_key($holidays, $open_days);
    ksort($open_days);
    $openGroups = [];
    $openDateGroup = [];
    foreach (array_keys($open_days) as $od) {
        $sigParts = [];
        foreach ($resolved_rules as $i => $r) {
            if (isset($r['open_dates'][$od])) {
                $sigParts[] = "{$i}:O";
            } elseif (isset($r['closed_dates'][$od])) {
                $sigParts[] = "{$i}:C";
            } else {
                $sigParts[] = "{$i}:N";
            }
        }
        $sig = implode('|', $sigParts);
        if (!isset($openGroups[$sig])) {
            $openGroups[$sig] = ['idx' => count($openGroups), 'states' => $sigParts];
        }
        $openDateGroup[$od] = $openGroups[$sig]['idx'];
    }

    if (!empty($effectiveHolidays) || !empty($open_days)) {
        $conf .= " same => n,Set(BUGUN=\${STRFTIME(\${EPOCH},{$tz},%Y-%m-%d)})\n";
        foreach ($openDateGroup as $od => $gIdx) {
            $conf .= " same => n,GotoIf(\$[\"\${BUGUN}\" = \"{$od}\"]?tc_open_{$gIdx})\n";
        }
        foreach (array_keys($effectiveHolidays) as $h) {
            $conf .= " same => n,GotoIf(\$[\"\${BUGUN}\" = \"{$h}\"]?tc_nomatch)\n";
        }
    }

    $tzSuffix = $tz !== '' ? ",{$tz}" : '';
    foreach ($resolved_rules as $i => $r) {
        $conf .= " same => n,GotoIfTime({$r['time']},{$r['days']},{$r['mdays']},{$r['months']}{$tzSuffix}?tc_rule_{$i})\n";
    }
    $conf .= " same => n,Goto(tc_nomatch)\n\n";

    foreach ($openGroups as $group) {
        $gIdx = $group['idx'];
        $conf .= " same => n(tc_open_{$gIdx}),NoOp(Time Condition {$tc_id} Open Workday Override)\n";
        foreach ($group['states'] as $state) {
            [$ruleIdxStr, $mode] = explode(':', $state, 2);
            $i = (int) $ruleIdxStr;
            $r = $resolved_rules[$i];
            if ($mode === 'O') {
                // Make-up workday: evaluate time-of-day only (bypass weekday/month/day mask).
                $conf .= " same => n,GotoIfTime({$r['time']},*,*,*{$tzSuffix}?tc_rule_{$i})\n";
            } elseif ($mode === 'N') {
                $conf .= " same => n,GotoIfTime({$r['time']},{$r['days']},{$r['mdays']},{$r['months']}{$tzSuffix}?tc_rule_{$i})\n";
            }
        }
        $conf .= " same => n,Goto(tc_nomatch)\n\n";
    }

    foreach ($resolved_rules as $i => $r) {
        $rule_num = $i + 1;
        $matchTypeClean = sanitizeDestType((string) $r['match_dest_type']);
        $conf .= " same => n(tc_rule_{$i}),NoOp(Time Condition {$tc_id} Rule {$rule_num} Matched -> {$matchTypeClean})\n";
        $conf .= buildDestinationLines($r['match_dest_type'], $r['match_dest_id']) . "\n\n";
    }

    $nomatchTypeClean = sanitizeDestType((string) ($tc['nomatch_dest_type'] ?? ''));
    $conf .= " same => n(tc_nomatch),NoOp(Time Condition {$tc_id} Not Matched -> {$nomatchTypeClean})\n";
    $conf .= buildDestinationLines($tc['nomatch_dest_type'], $tc['nomatch_dest_id']) . "\n\n";

    if (empty($resolved_rules)) {
        $fallbackMatchType = $tc['match_dest_type'] ?: 'hangup';
        $fallbackMatchTypeClean = sanitizeDestType((string) $fallbackMatchType);
        $fallbackMatchId = $tc['match_dest_id'] ?? '';
        $conf .= " same => n(tc_force_open),NoOp(Time Condition {$tc_id} Forced Open -> {$fallbackMatchTypeClean})\n";
        $conf .= buildDestinationLines($fallbackMatchType, $fallbackMatchId) . "\n\n";
    }

    $conf .= " same => n,Hangup()\n\n";

    // Phone Day/Night BLF subscription hint. [app-tc-toggle-<id>] is included in every
    // extension's dialplan (SyncGeneralDialplan), so it holds the hint and nothing that can be
    // dialled: the toggle itself is [app-tc-toggle-run-<id>], which no context includes and only
    // [featurecodes-pbx] reaches, after the day_night_toggle is_active & allowed_roles gate
    // (*28<id> and the custom override_code). An "s" here let any extension switch day/night.
    $conf .= "[app-tc-toggle-{$tc_id}]\n";
    $conf .= "exten => TC{$tc_id},hint,Custom:TC{$tc_id}\n\n";
    $conf .= "[app-tc-toggle-run-{$tc_id}]\n";
    $conf .= "exten => s,1,NoOp(Toggle Day/Night Time Condition {$tc_id})\n";
    $conf .= " same => n,Answer()\n";
    $conf .= " same => n,Set(TC_NEW_MODE=\${FILTER(a-z_,\${SHELL(/usr/local/bin/feature_code_action.php tc_toggle {$tc_id})})})\n";
    $conf .= " same => n,ExecIf(\$[\"\${TC_NEW_MODE}\" = \"force_closed\"]?Playback(beep&beep):Playback(beep))\n";
    $conf .= " same => n,Hangup()\n";

    return writeConfWithRollback($filename, $conf, function() use ($tc_id) {
        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], sprintf(t('sync.ctx_time_condition_id'), $tc_id));
    }, sprintf(t('sync.ctx_time_condition_id'), $tc_id));
}

function syncAllTimeConditions() {
    return withSyncLock('time_conditions_all', static function () {
        $db = getDB();
        $tcs = $db->query("SELECT id FROM pbx_time_conditions WHERE is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
        $active_files = [];

        foreach ($tcs as $id) {
            $id = (int) $id;
            if ($id <= 0) continue;
            syncTimeCondition($id);
            $active_files[] = "extensions_timecondition_{$id}.conf";
        }

        $all_files = glob(ASTERISK_PBX_DIR . '/extensions_timecondition_*.conf') ?: [];
        foreach ($all_files as $f) {
            $b = basename($f);
            if (!in_array($b, $active_files, true)) {
                FileHelper::deleteFile($f);
            }
        }

        AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadDialplan()], t('sync.ctx_time_conditions_all'));
        return true;
    });
}
