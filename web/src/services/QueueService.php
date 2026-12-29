<?php
require_once __DIR__ . '/../internal_numbers.php';
require_once __DIR__ . '/../queue_helper.php';
require_once __DIR__ . '/AudioSelectionHelper.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
/**
 * Call Center Queue Service
 */

class QueueService {
    /** Canonical timeout fallback actions supported by both QueueService and DialplanDestinationBuilder. */
    public const FALLBACK_ACTIONS = ['hangup', 'announcement', 'forward'];
    /**
     * Merge a partial edit from the API or Assistant into the queue form shape.
     * Use the stored ID even when the edit supplies a different form ID.
     *
     * @param array<string, mixed> $queue
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function editPayload(array $queue, array $changes): array
    {
        $data = array_replace($queue, $changes);
        $data['queue_id'] = (int) $queue['id'];
        foreach (['members', 'static_members', 'supervisors'] as $field) {
            if (!isset($data[$field])) {
                $saved = json_decode((string) ($queue[$field . '_json'] ?? ''), true);
                $data[$field] = is_array($saved) ? $saved : [];
            }
        }
        // An explicitly empty list clears supervisors. Old queues may still
        // store just supervisor_extension, which saveQueue reads as a fallback.
        if (array_key_exists('supervisors', $changes) && $changes['supervisors'] === []) {
            $data['supervisor_extension'] = null;
        }
        // A form mode explicitly supplied by the caller controls recording.
        // Partial edits keep the stored trigger and enabled flag separate.
        if (array_key_exists('record_mode', $changes)) {
            unset($data['record_enabled']);
        }
        if (!array_key_exists('fallback_announcements', $changes) && !array_key_exists('fallback_announcements_json', $changes)) {
            $data['fallback_announcements'] = AudioSelectionHelper::decodeList($queue['fallback_announcements_json'] ?? null);
        }
        if (!array_key_exists('fallback_random', $changes) && array_key_exists('fallback_random', $queue)) {
            $data['fallback_random'] = (int) $queue['fallback_random'];
        }
        return $data;
    }

    public static function saveQueue($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $queue_id = intval($data['queue_id'] ?? 0);
            $queue_name = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['queue_name'] ?? ''));
            $title = trim($data['title'] ?? $queue_name);
            $strategy = trim($data['strategy'] ?? 'rrmemory');
            if (!in_array($strategy, ['ringall', 'leastrecent', 'fewestcalls', 'random', 'rrmemory', 'rrordered', 'linear', 'wrandom'], true)) {
                $strategy = 'rrmemory';
            }
            $timeout = intval($data['timeout'] ?? 15) ?: 15;
            $retry = intval($data['retry'] ?? 5) ?: 5;
            $wrapup = max(0, intval($data['wrapuptime'] ?? 10));
            $musicclass = trim($data['musicclass'] ?? '') ?: 'default';
            $maxlen = max(0, intval($data['maxlen'] ?? 0));
            $announce_frequency = max(0, intval($data['announce_frequency'] ?? 30));
            $announce_holdtime = trim($data['announce_holdtime'] ?? 'yes');
            if (!in_array($announce_holdtime, ['yes', 'no', 'once'], true)) {
                $announce_holdtime = 'yes';
            }
            $announce_position = ($data['announce_position'] ?? 'yes') === 'no' ? 'no' : 'yes';
            // 0 = no periodic announcement; otherwise 15–600 s.
            $periodic_frequency = intval($data['periodic_frequency'] ?? 45);
            $periodic_frequency = $periodic_frequency <= 0 ? 0 : max(15, min(600, $periodic_frequency));
            // Only announcements that exist in Sounds (pbx_announcements) may be played.
            $join_announce = AudioSelectionHelper::validateSingle($data['join_announce'] ?? '', false);
            // Played to the agent who answers (Dial U() gosub via _AIPBX_AGENT_ANNOUNCE), never to the caller.
            $agent_announce = AudioSelectionHelper::validateSingle($data['agent_announce'] ?? '', false);
            // Several periodic announcements, played in turn (or at random); only ones that exist.
            $periodic_list = AudioSelectionHelper::validateMultiple($data['periodic_announce'] ?? [], 10, false);
            $periodic_announce = implode(',', $periodic_list);
            $joinempty = trim($data['joinempty'] ?? 'yes');
            if (!in_array($joinempty, ['yes', 'no', 'strict', 'loose', 'penalty,paused,invalid,unavailable,inuse,ringing'], true)) {
                $joinempty = 'yes';
            }
            $leavewhenempty = trim($data['leavewhenempty'] ?? 'no');
            if (!in_array($leavewhenempty, ['yes', 'no', 'strict', 'loose', 'penalty,paused,invalid,unavailable,inuse,ringing'], true)) {
                $leavewhenempty = 'no';
            }
            $ringinuse = ($data['ringinuse'] ?? 'no') === 'yes' ? 'yes' : 'no';
            $max_wait_seconds = max(1, intval($data['max_wait_seconds'] ?? 300) ?: 300);
            $default_priority = max(0, min(100, intval($data['default_priority'] ?? 0)));
            $raw_fallback_action = trim((string) ($data['fallback_action'] ?? 'hangup'));
            $is_legacy_closed_msg = ($raw_fallback_action === 'closed_msg');
            $fallback_action = $is_legacy_closed_msg ? 'announcement' : $raw_fallback_action;
            if (!in_array($fallback_action, self::FALLBACK_ACTIONS, true)) {
                $fallback_action = 'hangup';
            }
            $fallback_target = preg_replace('/[^0-9]/', '', trim((string) ($data['fallback_target'] ?? ''))) ?: null;
            $raw_fallback_announcements = $data['fallback_announcements'] ?? ($data['fallback_announcements_json'] ?? []);
            $fallback_announcements = AudioSelectionHelper::validateMultiple($raw_fallback_announcements, 10, true);
            if ($is_legacy_closed_msg && $fallback_announcements === []) {
                $legacyClosed = AudioSelectionHelper::validateSingle('custom/closed', true);
                if ($legacyClosed !== '') {
                    $fallback_announcements = [$legacyClosed];
                }
            }
            $fallback_announcements_json = ($fallback_action === 'announcement')
                ? AudioSelectionHelper::encodeList($fallback_announcements)
                : null;
            $fallback_random = ($fallback_action === 'announcement')
                ? PBXHelper::boolFlag($data, 'fallback_random', 0)
                : 0;
            // One list on the form: off, from the agent's answer, from entering the queue.
            $record_mode = (string) ($data['record_mode'] ?? 'answer');
            $record_enabled = in_array($record_mode, ['answer', 'enter'], true)
                ? PBXHelper::boolFlag($data, 'record_enabled', 1)
                : 0;
            $record_mode = $record_mode === 'enter' ? 'enter' : 'answer';
            $record_format = trim($data['record_format'] ?? 'wav');
            if (!in_array($record_format, QUEUE_RECORD_FORMATS, true)) {
                $record_format = 'wav';   // it goes into the dialplan: never free text
            }
            $is_active = PBXHelper::boolFlag($data, 'is_active', 1);
            $callback_enabled = PBXHelper::boolFlag($data, 'callback_enabled', 0);
            $callback_auto_enabled = $callback_enabled && PBXHelper::boolFlag($data, 'callback_auto_enabled', 0) ? 1 : 0;
            $callback_announce = AudioSelectionHelper::validateSingle($data['callback_announce'] ?? '', true);
            if ($callback_enabled && ($periodic_announce === '' || $periodic_frequency <= 0)) {
                throw new \Exception(t('queues.callback_needs_announcement'));
            }
            if ($callback_enabled && $callback_announce === '') {
                throw new \Exception(t('queues.callback_needs_confirmation'));
            }
            $language = trim($data['language'] ?? '');
            if ($language !== '' && !in_array($language, getAvailableLanguages(), true)) {
                $language = '';
            }
            $pre_queue_ai_app_id = intval($data['pre_queue_ai_app_id'] ?? 0);
            if ($pre_queue_ai_app_id > 0 && !DBHelper::fetchColumn("SELECT 1 FROM pbx_ai_apps WHERE id = ? AND is_active = 1 AND app_type <> 'announcement'", [$pre_queue_ai_app_id])) {
                throw new \Exception(t('queues.err_pre_queue_ai'));
            }
            $pre_queue_ai_app_id = $pre_queue_ai_app_id > 0 ? $pre_queue_ai_app_id : null;

            if ($fallback_action === 'forward' && empty($fallback_target)) {
                throw new \Exception(t('srv_queue.err_timeout_ext'));
            }
            if ($fallback_action === 'announcement' && $fallback_announcements === []) {
                throw new \Exception(t('srv_queue.err_timeout_announcement'));
            }
            // A class that does not exist left the caller in silence (Asterisk only warns).
            if ($musicclass !== 'default' && !DBHelper::fetchColumn('SELECT 1 FROM pbx_moh_classes WHERE name = ? AND is_active = 1', [$musicclass])) {
                throw new \Exception(sprintf(t('srv_queue.err_musicclass'), $musicclass));
            }
            if ($queue_name !== '' && DBHelper::fetchColumn('SELECT 1 FROM pbx_queues WHERE queue_name = ? AND id <> ?', [$queue_name, $queue_id])) {
                throw new \Exception(sprintf(t('srv_queue.err_name_exists'), $queue_name));
            }
            // For every agent member_mode[ext] = '' (not assigned) | 'dynamic' | 'static'.
            $selected_members = [];
            $selected_static = [];
            if (isset($data['member_mode']) && is_array($data['member_mode'])) {
                foreach ($data['member_mode'] as $m_ext => $mode) {
                    $m_ext = preg_replace('/[^0-9]/', '', (string)$m_ext);
                    if ($m_ext === '' || !in_array($mode, ['dynamic', 'static'], true)) continue;
                    $selected_members[] = $m_ext;
                    if ($mode === 'static') $selected_static[] = $m_ext;
                }
            } elseif (isset($data['members']) && is_array($data['members'])) {
                foreach ($data['members'] as $m_ext) {
                    $m_ext = preg_replace('/[^0-9]/', '', (string)$m_ext);
                    if ($m_ext !== '') $selected_members[] = $m_ext;
                }
                $static_candidates = is_array($data['static_members'] ?? null) ? $data['static_members'] : [];
                foreach ($static_candidates as $s_ext) {
                    $s_ext = preg_replace('/[^0-9]/', '', (string)$s_ext);
                    if ($s_ext !== '' && in_array($s_ext, $selected_members, true)) {
                        $selected_static[] = $s_ext;
                    }
                }
            }
            $raw_supervisors = $data['supervisors'] ?? [];
            if (!is_array($raw_supervisors)) $raw_supervisors = [];
            if (empty($raw_supervisors) && !empty($data['supervisor_extension'])) {
                $raw_supervisors = [$data['supervisor_extension']];
            }
            $selected_supervisors = [];
            foreach ($raw_supervisors as $sup_ext) {
                $sup_clean = preg_replace('/[^0-9]/', '', (string) $sup_ext);
                if ($sup_clean !== '' && !in_array($sup_clean, $selected_supervisors, true)) {
                    $selected_supervisors[] = $sup_clean;
                }
            }

            if (empty($queue_name)) throw new \Exception(t('srv_queue.err_name'));

            $internal_number = internalNumberSanitize($data['internal_number'] ?? '');
            assertInternalNumberAvailable($internal_number, 'queue', $queue_id);


            $members_json = json_encode($selected_members);
            $static_members_json = json_encode($selected_static);
            $supervisors_json = json_encode($selected_supervisors);
            $primary_supervisor = !empty($selected_supervisors) ? $selected_supervisors[0] : null;

            $q_data = [
                'id' => $queue_id,
                'queue_name' => $queue_name,
                'title' => $title,
                'language' => $language ?: null,
                'strategy' => $strategy,
                'timeout' => $timeout,
                'retry' => $retry,
                'wrapuptime' => $wrapup,
                'musicclass' => $musicclass,
                'maxlen' => $maxlen,
                'announce_frequency' => $announce_frequency,
                'announce_holdtime' => $announce_holdtime,
                'announce_position' => $announce_position,
                'periodic_frequency' => $periodic_frequency,
                'periodic_announce' => $periodic_announce,
                'join_announce' => $join_announce,
                'agent_announce' => $agent_announce,
                'joinempty' => $joinempty,
                'leavewhenempty' => $leavewhenempty,
                'ringinuse' => $ringinuse,
                'max_wait_seconds' => $max_wait_seconds,
                'default_priority' => $default_priority,
                'fallback_action' => $fallback_action,
                'fallback_target' => $fallback_target,
                'fallback_announcements_json' => $fallback_announcements_json,
                'fallback_random' => $fallback_random,
                'record_enabled' => $record_enabled,
                'record_format' => $record_format,
                'record_mode' => $record_mode,
                'pre_queue_ai_app_id' => $pre_queue_ai_app_id,
                'members_json' => $members_json,
                'static_members_json' => $static_members_json,
                'supervisors_json' => $supervisors_json,
                'supervisor_extension' => $primary_supervisor,
                'internal_number' => $internal_number !== '' ? $internal_number : null,
                'is_active' => $is_active,
                'callback_enabled' => $callback_enabled,
                'callback_auto_enabled' => $callback_auto_enabled,
                'callback_announce' => $callback_announce
            ] + self::improvementColumns($data, $selected_members);

            $is_new = ($queue_id <= 0);
            $prevQueueRow = $is_new
                ? null
                : DBHelper::fetchOne('SELECT queue_name, members_json, static_members_json, is_active FROM pbx_queues WHERE id = ?', [$queue_id]);
            $id = DBHelper::save('pbx_queues', $q_data);
            $q_data['id'] = $id;
            QueueHelper::syncQueueToDetails($q_data);

            if (is_array($prevQueueRow)) {
                $prevMembers = self::decodeMemberList($prevQueueRow['members_json'] ?? null, $prevQueueRow['static_members_json'] ?? null);
                $removedMembers = ($is_active === 0)
                    ? $prevMembers
                    : array_values(array_diff($prevMembers, $selected_members));
                $prevQueueName = (string) ($prevQueueRow['queue_name'] ?? $queue_name);
                self::reconcileRemovedMembersPauseLogs($removedMembers, $prevQueueName);
            }

            // Not pushed to Asterisk right away — it waits until the admin
            // presses Apply on the "Apply" page (2026-08-24, deferred reload
            // system). The real regen+reload: applyPendingSync().
            $uid = $_SESSION['user_id'] ?? null;
            self::markQueueDialplanSync($queue_name, "{$title} ({$queue_name})", $is_new ? 'create' : 'update', $uid, true);

            return sprintf(t('srv_queue.saved'), $title, $queue_name);
        });
    }

    /**
     * @return list<string>
     */
    private static function decodeMemberList(mixed $membersJson, mixed $staticMembersJson): array
    {
        $all = [];
        foreach ([$membersJson, $staticMembersJson] as $raw) {
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $ext) {
                $clean = (string) preg_replace('/[^0-9]/', '', (string) $ext);
                if ($clean !== '' && !in_array($clean, $all, true)) {
                    $all[] = $clean;
                }
            }
        }
        return $all;
    }

    /**
     * Close open `cc_pause_logs` records for extensions removed from a queue (or belonging
     * to a disabled/deleted queue) when they are no longer a member of any remaining queue.
     *
     * @param list<string> $extensions
     */
    private static function reconcileRemovedMembersPauseLogs(array $extensions, string $excludeQueueName = ''): void
    {
        if ($extensions === []) {
            return;
        }
        $db = getDB();
        $exclude = $excludeQueueName !== '' ? $excludeQueueName : null;
        foreach (array_values(array_unique($extensions)) as $ext) {
            $clean = (string) preg_replace('/[^0-9]/', '', (string) $ext);
            if ($clean === '') {
                continue;
            }
            QueueHelper::closeAgentPauseIfNotInAnyQueue($db, $clean, null, true, null, $exclude);
        }
    }

    private static function markQueueDialplanSync(string|int $ref, string $label, string $action, mixed $uid, bool $includeAiApps): void
    {
        markPendingSync('queues', 'queue', $ref, "Queue: {$label}", $action, $uid);
        if ($includeAiApps) {
            markPendingSync('ai_apps', 'queue', $ref, "Pre-queue AI: {$label}", $action, $uid);
        }
        markPendingSync('general_dialplan', 'queue', $ref, "Queue callbacks: {$label}", 'update', $uid);
        markPendingSync('outbound_dialplan', 'queue', $ref, "Queue callbacks: {$label}", 'update', $uid);
        // Destination generators inline Queue() + join_announce/agent_announce/timeout/language/survey
        // via buildDestinationLines('queue'), including internal numbers of announcements/modifiers
        // that chain into this queue even when the queue itself has no internal_number.
        foreach (['inbound_dialplan', 'ivrs', 'time_conditions', 'ring_groups', 'widgets', 'parking', 'internal_numbers'] as $destDomain) {
            markPendingSync($destDomain, 'queue', $ref, "Queue destination dialplan: {$label}", 'update', $uid);
        }
    }

    public static function toggleStatus($queue_id, $csrf_token)
    {
        return PBXHelper::handleAction($csrf_token, function () use ($queue_id) {
            $id = (int) $queue_id;
            $row = DBHelper::fetchOne('SELECT queue_name, title, is_active, internal_number, pre_queue_ai_app_id, members_json, static_members_json FROM pbx_queues WHERE id = ?', [$id]);
            if (!$row || $row['is_active'] === null) {
                throw new \Exception(t('common.not_found'));
            }

            $active = (int) $row['is_active'] !== 1;
            DBHelper::update('pbx_queues', ['is_active' => (int) $active], 'id', $id);
            if (!$active) {
                self::reconcileRemovedMembersPauseLogs(
                    self::decodeMemberList($row['members_json'] ?? null, $row['static_members_json'] ?? null),
                    (string) ($row['queue_name'] ?? '')
                );
            }
            $status = t($active ? 'common.active' : 'common.passive');
            $label = $row['title'] ?: $id;
            $ref = !empty($row['queue_name']) ? (string) $row['queue_name'] : $id;
            self::markQueueDialplanSync($ref, "{$label} ({$status})", 'update', $_SESSION['user_id'] ?? null, !empty($row['pre_queue_ai_app_id']));
            return sprintf(t('common.status_set_apply'), $status);
        });
    }

    /**
     * A queue cannot be deleted while an active inbound route/IVR option/time
     * condition points to it — the polymorphic dest_type/dest_id field
     * (pbx_dids etc.) cannot be an FK at the DB level (found in the 2026-08-23
     * review: the risk of a DID silently landing on a broken/invalid target),
     * so the check is done here. The same approach as the existing pattern in
     * TimeConditionService::deleteTimeGroup().
     */
    public static function deleteQueue($queue_id, $csrf_token) {
        return PBXHelper::handleAction($csrf_token, function() use ($queue_id) {
            $queue_id = intval($queue_id);
            $q_row = DBHelper::fetchOne("SELECT queue_name, title, internal_number, pre_queue_ai_app_id, members_json, static_members_json FROM pbx_queues WHERE id = ?", [$queue_id]);
            $q_name = $q_row['queue_name'] ?? null;
            if (!empty($q_name)) {
                $refs = \PBX\Destinations\DestinationRegistry::usageCount('queue', [$q_name, (string) $queue_id]);
                if ($refs > 0) {
                    throw new \Exception(t('srv_queue.err_in_use'));
                }
                QueueHelper::deleteDetails($q_name);
            }
            getDB()->prepare('DELETE FROM cc_callbacks WHERE queue_id = ?')->execute([$queue_id]);
            DBHelper::delete('pbx_queues', 'id', $queue_id);
            if (is_array($q_row)) {
                self::reconcileRemovedMembersPauseLogs(
                    self::decodeMemberList($q_row['members_json'] ?? null, $q_row['static_members_json'] ?? null),
                    (string) ($q_name ?? '')
                );
            }
            self::markQueueDialplanSync($q_name ?: ('id_' . $queue_id), (string) ($q_row['title'] ?? $q_name ?? $queue_id) . ' (deleted)', 'delete', $_SESSION['user_id'] ?? null, !empty($q_row['pre_queue_ai_app_id']));

            return t('srv_queue.deleted');
        });
    }

    /**
     * Queue improvements, only when the form sends them (the API and imports leave them as they are):
     * random periodic announcements, member levels (0 = rung first) and the after-call survey.
     *
     * @param array<string, mixed> $data
     * @param list<string> $members
     * @return array<string, mixed>
     */
    public static function improvementColumns(array $data, array $members): array
    {
        $out = [];
        if (array_key_exists('periodic_random', $data)) {
            $out['periodic_random'] = PBXHelper::boolFlag($data, 'periodic_random', 0);
        }
        if (isset($data['member_level']) && is_array($data['member_level'])) {
            $levels = [];
            foreach ($data['member_level'] as $ext => $lvl) {
                $ext = preg_replace('/[^0-9]/', '', (string) $ext);
                $lvl = max(0, min(9, (int) $lvl));
                if ($ext !== '' && $lvl > 0 && in_array($ext, $members, true)) {
                    $levels[$ext] = $lvl;
                }
            }
            $out['member_levels_json'] = $levels ? json_encode($levels) : null;
        }
        if (array_key_exists('survey_enabled', $data)) {
            $on = PBXHelper::boolFlag($data, 'survey_enabled', 0);
            $file = AudioSelectionHelper::validateSingle($data['survey_announce'] ?? '', false);
            if ($on && $file === '') {
                throw new \Exception(t('queues.survey_needs_announcement'));
            }
            $out['survey_enabled'] = $on;
            $out['survey_announce'] = $file !== '' ? $file : null;
        }
        return $out;
    }

    /**
     * After-call survey of the last $days days, per queue (and per agent with $byAgent).
     *
     * @return array<string, array{avg: float, count: int}>
     */
    public static function surveyStats(int $days = 30, bool $byAgent = false): array
    {
        $col = $byAgent ? 'agent' : 'queue_name';
        try {
            $st = getDB()->prepare("SELECT {$col} AS k, AVG(score) AS a, COUNT(*) AS n FROM queue_survey_results
                                    WHERE created_at >= NOW() - INTERVAL ? DAY GROUP BY {$col}");
            $st->execute([max(1, $days)]);
        } catch (\Throwable $e) {
            return []; // before the migration
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['k']] = ['avg' => round((float) $r['a'], 2), 'count' => (int) $r['n']];
        }
        return $out;
    }
}
