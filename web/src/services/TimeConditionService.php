<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../asterisk_helper.php';
require_once __DIR__ . '/../internal_numbers.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
/**
 * Time Condition Service
 */

class TimeConditionService {
    public static function saveTimeCondition($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $tc_id = intval($data['tc_id'] ?? 0);
            $title = trim($data['title'] ?? '');
            $rules_post = $data['rules'] ?? [];
            $rules_list = [];

            if (is_array($rules_post)) {
                foreach ($rules_post as $rp) {
                    $tgId = intval($rp['time_group_id'] ?? 0);
                    $mTypeRaw = trim($rp['match_dest_type'] ?? '');
                    $mId = trim($rp['match_dest_id'] ?? '');
                    $nmType = sanitizeDestType($rp['nomatch_dest_type'] ?? '');
                    $nmId = trim($rp['nomatch_dest_id'] ?? '');

                    if ($tgId > 0 && !empty($mTypeRaw)) {
                        $rules_list[] = [
                            'time_group_id' => $tgId,
                            'match_dest_type' => sanitizeDestType($mTypeRaw),
                            'match_dest_id' => $mId,
                            'nomatch_dest_type' => $nmType,
                            'nomatch_dest_id' => $nmId
                        ];
                    }
                }
            }

            $rules_json = !empty($rules_list) ? json_encode($rules_list, JSON_UNESCAPED_UNICODE) : null;
            $first_rule = $rules_list[0] ?? [];
            $time_group_id = intval($first_rule['time_group_id'] ?? ($data['time_group_id'] ?? 1));
            $match_dest_type = sanitizeDestType($first_rule['match_dest_type'] ?? ($data['match_dest_type'] ?? 'queue'));
            $match_dest_id = $first_rule['match_dest_id'] ?? ($data['match_dest_id'] ?? '');
            $nomatch_dest_type = sanitizeDestType($data['nomatch_dest_type'] ?? 'announcement');
            $nomatch_dest_id = trim($data['nomatch_dest_id'] ?? '');
            $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;

            if (empty($title)) throw new \Exception(t('srv_tc.err_title'));

            $internal_number = internalNumberSanitize($data['internal_number'] ?? '');
            $old_number = (string) (DBHelper::fetchColumn(
                "SELECT internal_number FROM pbx_time_conditions WHERE id = ?", [$tc_id]
            ) ?? '');
            assertInternalNumberAvailable($internal_number, 'time_condition', $tc_id);

            $timezone = trim((string) ($data['timezone'] ?? ''));
            if ($timezone !== '' && !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                throw new \Exception(t('srv_tc.err_timezone'));
            }

            $override_code = preg_replace('/[^0-9*#]/', '', trim((string) ($data['override_code'] ?? '')));
            if (strlen($override_code) > 20) {
                throw new \Exception(t('srv_tc.err_override_code'));
            }
            if ($override_code !== '') {
                $dupTc = DBHelper::fetchColumn(
                    "SELECT title FROM pbx_time_conditions WHERE override_code = ? AND id <> ?",
                    [$override_code, $tc_id]
                );
                if ($dupTc !== false && $dupTc !== null) {
                    throw new \Exception(sprintf(t('srv_tc.err_override_code_used'), $override_code, (string) $dupTc));
                }
                $dupFc = DBHelper::fetchColumn(
                    "SELECT title FROM pbx_feature_codes WHERE code = ?",
                    [$override_code]
                );
                if ($dupFc !== false && $dupFc !== null) {
                    throw new \Exception(sprintf(t('srv_tc.err_override_code_used'), $override_code, (string) $dupFc));
                }
            }
            $old_tc = $tc_id > 0
                ? DBHelper::fetchOne("SELECT override_code, is_active FROM pbx_time_conditions WHERE id = ?", [$tc_id])
                : null;
            $old_override_code = (string) ($old_tc['override_code'] ?? '');
            $old_is_active = $old_tc !== null ? (int) $old_tc['is_active'] : null;

            $is_new = ($tc_id <= 0);
            $payload = [
                'id' => $tc_id,
                'title' => $title,
                'time_group_id' => $time_group_id,
                'match_dest_type' => $match_dest_type,
                'match_dest_id' => $match_dest_id,
                'nomatch_dest_type' => $nomatch_dest_type,
                'nomatch_dest_id' => $nomatch_dest_id,
                'rules_json' => $rules_json,
                'internal_number' => $internal_number !== '' ? $internal_number : null,
                'timezone' => $timezone !== '' ? $timezone : null,
                'override_code' => $override_code !== '' ? $override_code : null,
                'is_active' => $is_active
            ];
            if ($is_new) {
                $payload['override_mode'] = 'auto';
            }
            $id = DBHelper::save('pbx_time_conditions', $payload);

            $uid = $_SESSION['user_id'] ?? null;
            markPendingSync('time_conditions', 'time_condition', $id, "Time condition: {$title}", $is_new ? 'create' : 'update', $uid);
            if ($is_new || $override_code !== $old_override_code || $old_is_active !== $is_active) {
                markPendingSync('general_dialplan', 'time_condition', $id, "Time condition toggle: {$title}", $is_new ? 'create' : 'update', $uid);
            }
            if ($override_code !== $old_override_code || ($override_code !== '' && ($is_new || $old_is_active !== $is_active))) {
                markPendingSync('featurecodes', 'time_condition', $id, "Time condition override code: {$title}", $is_new ? 'create' : 'update', $uid);
            }
            // When a number was added, changed or removed, the internal targets context must be rebuilt too.
            if ($internal_number !== $old_number) {
                markPendingSync('internal_numbers', 'time_condition', $id,
                    "Internal number: " . ($internal_number !== '' ? $internal_number : 'removed'),
                    'update', $_SESSION['user_id'] ?? null);
            }

            return sprintf(t('srv_tc.saved'), $title);
        });
    }

    public static function deleteTimeCondition($tc_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($tc_id) {
            $tc_id = intval($tc_id);
            $sid = (string)$tc_id;
            $refs = \PBX\Destinations\DestinationRegistry::usageCount('time_condition', $sid, ['pbx_time_conditions' => ['id', $tc_id]]);
            if ($refs > 0) {
                throw new \Exception(t('srv_tc.err_in_use'));
            }
            $tc_row = DBHelper::fetchOne("SELECT title, internal_number, override_code FROM pbx_time_conditions WHERE id = ?", [$tc_id]) ?: [];
            $tc_title = $tc_row['title'] ?? null;
            $removed_number = (string) ($tc_row['internal_number'] ?? '');
            $removed_override_code = trim((string) ($tc_row['override_code'] ?? ''));
            DBHelper::delete('pbx_time_conditions', 'id', $tc_id);
            $uid = $_SESSION['user_id'] ?? null;
            markPendingSync('time_conditions', 'time_condition', $tc_id, "Time condition: " . ($tc_title ?: $tc_id) . " (deleted)", 'delete', $uid);
            markPendingSync('general_dialplan', 'time_condition', $tc_id, "Time condition toggle removed: " . ($tc_title ?: $tc_id), 'delete', $uid);
            if ($removed_override_code !== '') {
                markPendingSync('featurecodes', 'time_condition', $tc_id, "Time condition override code removed: " . ($tc_title ?: $tc_id), 'delete', $uid);
            }
            if ($removed_number !== '') {
                markPendingSync('internal_numbers', 'time_condition', $tc_id,
                    "Internal number removed: {$removed_number}", 'delete',
                    $uid);
            }

            return t('srv_tc.deleted');
        });
    }

    public static function saveTimeGroup($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $tg_id = intval($data['tg_id'] ?? 0);
            $title = trim($data['title'] ?? '');
            $time_start = trim($data['time_start'] ?? '08:30');
            $time_end = trim($data['time_end'] ?? '17:30');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time_start)) $time_start = '08:30';
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time_end)) $time_end = '17:30';
            $daysRaw = isset($data['days']) && is_array($data['days'])
                ? $data['days']
                : explode(',', trim((string) ($data['days_of_week'] ?? '1,2,3,4,5')));
            $validDays = [];
            foreach ($daysRaw as $dVal) {
                $dStr = trim((string) $dVal);
                if (ctype_digit($dStr) && (int) $dStr >= 1 && (int) $dStr <= 7) {
                    $validDays[(int) $dStr] = (string) ((int) $dStr);
                }
            }
            ksort($validDays);
            $days = $validDays !== [] ? implode(',', $validDays) : '1,2,3,4,5';
            $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;

            require_once __DIR__ . '/HolidayCalendarService.php';
            $holidays_raw = trim($data['holidays'] ?? '');
            $holidays_arr = array_values(array_unique(array_filter(
                array_map('trim', explode(',', $holidays_raw)),
                static fn(string $d): bool => HolidayCalendarService::validDate($d)
            )));
            $holidays_json = !empty($holidays_arr) ? json_encode($holidays_arr) : null;
            $calendar_ids = HolidayCalendarService::idCsv($data['holiday_calendars'] ?? []);

            if (strlen($time_start) == 5) $time_start .= ':00';
            if (strlen($time_end) == 5) $time_end .= ':00';

            if (empty($title)) throw new \Exception(t('srv_tc.err_group_title'));

            // Optional dates that repeat every year ("24,31" of month 12). Empty = every day / month.
            require_once __DIR__ . '/TimeGroupDates.php';
            try {
                $days_of_month = TimeGroupDates::normalizeDays($data['days_of_month'] ?? '');
            } catch (\InvalidArgumentException $e) {
                throw new \Exception(sprintf(t('srv_tc.err_days_of_month'), $e->getMessage()));
            }
            try {
                $months = TimeGroupDates::normalizeMonths($data['months'] ?? '');
            } catch (\InvalidArgumentException $e) {
                throw new \Exception(sprintf(t('srv_tc.err_months'), $e->getMessage()));
            }
            $days_of_month = $days_of_month !== '' ? $days_of_month : null;
            $months = $months !== '' ? $months : null;

            $db = getDB();
            if ($tg_id > 0) {
                $stmt = $db->prepare("UPDATE pbx_time_groups SET title = ?, time_start = ?, time_end = ?, days_of_week = ?, days_of_month = ?, months = ?, holidays_json = ?, holiday_calendar_ids = ?, is_active = ? WHERE id = ?");
                $stmt->execute([$title, $time_start, $time_end, $days, $days_of_month, $months, $holidays_json, $calendar_ids, $is_active, $tg_id]);
                $msg = sprintf(t('srv_tc.group_updated'), $title);
                $group_id = $tg_id;
                $group_action = 'update';
            } else {
                $stmt = $db->prepare("INSERT INTO pbx_time_groups (title, time_start, time_end, days_of_week, days_of_month, months, holidays_json, holiday_calendar_ids, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$title, $time_start, $time_end, $days, $days_of_month, $months, $holidays_json, $calendar_ids, $is_active]);
                $msg = sprintf(t('srv_tc.group_added'), $title);
                $group_id = $db->lastInsertId();
                $group_action = 'create';
            }

            // Changing a time group's hour/day range affects the dialplan
            // generated by ALL time conditions using it — "time_conditions" on
            // the domain level triggers a single regen (no need to know which
            // TCs use this group, syncAllTimeConditions() regenerates them all
            // anyway).
            markPendingSync('time_conditions', 'time_group', $group_id, "Time group: {$title}", $group_action, $_SESSION['user_id'] ?? null);
            $msg .= ' ' . t('common.apply_hint');
            return $msg;
        });
    }

    /**
     * A time group cannot be deleted while an active time condition uses it —
     * checks both the old single-rule (time_group_id column) and the new
     * multi-rule (references inside rules_json) schema. This check used to be
     * embedded in src/time_conditions.php (the only exception outside the
     * service layer); moved here during the MVC migration (2026-08-22), logic
     * UNCHANGED.
     */
    public static function deleteTimeGroup($tg_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($tg_id) {
            $tg_id = intval($tg_id);
            if ($tg_id <= 0) {
                throw new \Exception(t('srv_tc.err_group_id'));
            }
            $db = getDB();
            $checkDirect = $db->prepare("SELECT COUNT(*) FROM pbx_time_conditions WHERE time_group_id = ?");
            $checkDirect->execute([$tg_id]);
            $inUse = (int) $checkDirect->fetchColumn() > 0;
            if (!$inUse) {
                $allRules = $db->query("SELECT rules_json FROM pbx_time_conditions WHERE rules_json IS NOT NULL AND rules_json <> ''")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($allRules as $rJson) {
                    $decoded = json_decode((string) $rJson, true);
                    if (!is_array($decoded)) {
                        continue;
                    }
                    foreach ($decoded as $rule) {
                        if (is_array($rule) && (int) ($rule['time_group_id'] ?? 0) === $tg_id) {
                            $inUse = true;
                            break 2;
                        }
                    }
                }
            }
            if ($inUse) {
                throw new \Exception(t('srv_tc.err_group_in_use'));
            }
            $name = $db->prepare('SELECT title FROM pbx_time_groups WHERE id = ?');
            $name->execute([$tg_id]);
            $label = (string) ($name->fetchColumn() ?: "#{$tg_id}");
            $stmt = $db->prepare("DELETE FROM pbx_time_groups WHERE id = ?");
            $stmt->execute([$tg_id]);
            writeAuditLog('time_conditions', 'time_group', $tg_id, $label, 'delete', $_SESSION['user_id'] ?? null);
            return t('srv_tc.group_deleted');
        });
    }

    /**
     * Maps override mode to Asterisk Custom:TC<id> device state.
     */
    public static function overrideLampState(string $mode): string
    {
        return match ($mode) {
            'force_closed' => 'BUSY',
            'force_open' => 'RINGING',
            default => 'NOT_INUSE',
        };
    }

    /**
     * Immediately updates a time condition's Day/Night manual override (DB + AstDB + BLF lamp)
     * without requiring a full dialplan reload.
     */
    public static function setOverride(int $id, string $mode): array
    {
        $allowed = ['auto', 'force_open', 'force_closed'];
        if (!in_array($mode, $allowed, true)) {
            throw new \InvalidArgumentException(t('srv_tc.err_override_mode'));
        }
        if ($id <= 0) {
            throw new \Exception(t('common.not_found'));
        }

        $db = getDB();
        $st = $db->prepare("SELECT id, title, override_mode FROM pbx_time_conditions WHERE id = ?");
        $st->execute([$id]);
        $tc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$tc) {
            throw new \Exception(t('common.not_found'));
        }

        $upd = $db->prepare("UPDATE pbx_time_conditions SET override_mode = ? WHERE id = ?");
        $upd->execute([$mode, $id]);

        if ($mode === 'auto') {
            @AsteriskHelper::execCLI("database del TC_OVERRIDE {$id}");
        } else {
            @AsteriskHelper::execCLI("database put TC_OVERRIDE {$id} {$mode}");
        }

        $lampState = self::overrideLampState($mode);
        require_once __DIR__ . '/LampService.php';
        LampService::refreshTimeCondition($id, $lampState);

        return [
            'success' => true,
            'id' => $id,
            'mode' => $mode,
            'lamp_state' => $lampState,
            'message' => sprintf(t('srv_tc.override_saved'), (string) $tc['title'], $mode),
        ];
    }

    /**
     * Web UI CSRF wrapper around setOverride().
     */
    public static function setOverrideAction(int $id, string $mode, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($id, $mode) {
            $res = self::setOverride($id, $mode);
            return (string) ($res['message'] ?? t('common.done'));
        });
    }

    /**
     * Cycles Day/Night override state: auto -> force_closed -> force_open -> auto.
     */
    public static function toggleOverride(int $id): array
    {
        $st = getDB()->prepare("SELECT override_mode FROM pbx_time_conditions WHERE id = ?");
        $st->execute([$id]);
        $current = (string) ($st->fetchColumn() ?: 'auto');

        $nextMap = [
            'auto' => 'force_closed',
            'force_closed' => 'force_open',
            'force_open' => 'auto',
        ];
        $nextMode = $nextMap[$current] ?? 'force_closed';
        return self::setOverride($id, $nextMode);
    }
}
