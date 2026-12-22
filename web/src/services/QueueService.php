<?php
require_once __DIR__ . '/../internal_numbers.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
/**
 * Call Center Queue Service
 */

class QueueService {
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
        return $data;
    }

    public static function saveQueue($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $queue_id = intval($data['queue_id'] ?? 0);
            $queue_name = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($data['queue_name'] ?? ''));
            $title = trim($data['title'] ?? $queue_name);
            $strategy = trim($data['strategy'] ?? 'rrmemory');
            $timeout = intval($data['timeout'] ?? 15) ?: 15;
            $retry = intval($data['retry'] ?? 5) ?: 5;
            $wrapup = intval($data['wrapuptime'] ?? 10) ?: 10;
            $musicclass = trim($data['musicclass'] ?? '') ?: 'default';
            $maxlen = intval($data['maxlen'] ?? 0);
            $announce_frequency = intval($data['announce_frequency'] ?? 30);
            $announce_holdtime = trim($data['announce_holdtime'] ?? 'yes');
            $announce_position = ($data['announce_position'] ?? 'yes') === 'no' ? 'no' : 'yes';
            // 0 = no periodic announcement; otherwise 15–600 s.
            $periodic_frequency = intval($data['periodic_frequency'] ?? 45);
            $periodic_frequency = $periodic_frequency <= 0 ? 0 : max(15, min(600, $periodic_frequency));
            // Only an announcement that exists may be played ('' = none / built-in).
            $join_announce = trim((string) ($data['join_announce'] ?? ''));
            if ($join_announce !== '' && !DBHelper::fetchColumn('SELECT 1 FROM pbx_announcements WHERE audio_file = ?', [$join_announce])) {
                $join_announce = '';
            }
            // Played to the agent who answers (Dial U() gosub via _AIPBX_AGENT_ANNOUNCE), never to the caller.
            $agent_announce = is_string($data['agent_announce'] ?? null) ? trim($data['agent_announce']) : '';
            if ($agent_announce !== '' && !DBHelper::fetchColumn('SELECT 1 FROM pbx_announcements WHERE audio_file = ?', [$agent_announce])) {
                $agent_announce = '';
            }
            // Several periodic announcements, played in turn (or at random); only ones that exist.
            $periodic_list = [];
            foreach ((array) ($data['periodic_announce'] ?? []) as $pa) {
                foreach (explode(',', (string) $pa) as $one) {
                    $one = trim($one);
                    if ($one !== '' && !in_array($one, $periodic_list, true) && count($periodic_list) < 10
                        && DBHelper::fetchColumn('SELECT 1 FROM pbx_announcements WHERE audio_file = ?', [$one])) {
                        $periodic_list[] = $one;
                    }
                }
            }
            $periodic_announce = implode(',', $periodic_list);
            $joinempty = trim($data['joinempty'] ?? 'yes');
            $leavewhenempty = trim($data['leavewhenempty'] ?? 'no');
            $ringinuse = trim($data['ringinuse'] ?? 'no');
            $max_wait_seconds = intval($data['max_wait_seconds'] ?? 300) ?: 300;
            $default_priority = max(0, min(100, intval($data['default_priority'] ?? 0)));
            $fallback_action = trim($data['fallback_action'] ?? 'hangup');
            $fallback_target = preg_replace('/[^0-9]/', '', trim($data['fallback_target'] ?? '')) ?: null;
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
            $callback_announce = trim((string) ($data['callback_announce'] ?? ''));
            if ($callback_announce !== '' && !DBHelper::fetchColumn('SELECT 1 FROM pbx_announcements WHERE audio_file = ? AND is_active = 1', [$callback_announce])) {
                $callback_announce = '';
            }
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
            $selected_supervisors = $data['supervisors'] ?? [];
            if (!is_array($selected_supervisors)) $selected_supervisors = [];
            if (empty($selected_supervisors) && !empty($data['supervisor_extension'])) {
                $selected_supervisors = [$data['supervisor_extension']];
            }

            if (empty($queue_name)) throw new \Exception(t('srv_queue.err_name'));

            $internal_number = internalNumberSanitize($data['internal_number'] ?? '');
            assertInternalNumberAvailable($internal_number, 'queue', $queue_id);


            $members_json = json_encode(array_values($selected_members));
            $static_members_json = json_encode(array_values($selected_static));
            $supervisors_json = json_encode(array_values($selected_supervisors));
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
            $id = DBHelper::save('pbx_queues', $q_data);
            $q_data['id'] = $id;
            QueueHelper::syncQueueToDetails($q_data);

            // Not pushed to Asterisk right away — it waits until the admin
            // presses Apply on the "Apply" page (2026-08-24, deferred reload
            // system). The real regen+reload: applyPendingSync().
            $uid = $_SESSION['user_id'] ?? null;
            markPendingSync('queues', 'queue', $queue_name, "Queue: {$title} ({$queue_name})", $is_new ? 'create' : 'update', $uid);
            markPendingSync('ai_apps', 'queue', $queue_name, "Pre-queue AI: {$title}", 'update', $uid);
            markPendingSync('general_dialplan', 'queue', $queue_name, "Queue callbacks: {$title}", 'update', $uid);
            markPendingSync('outbound_dialplan', 'queue', $queue_name, "Queue callbacks: {$title}", 'update', $uid);
            // Destination generators inline Queue() + join_announce/agent_announce/timeout/language/survey
            // via buildDestinationLines('queue'), including internal numbers of announcements/modifiers
            // that chain into this queue even when the queue itself has no internal_number.
            foreach (['inbound_dialplan', 'ivrs', 'time_conditions', 'ring_groups', 'widgets', 'parking', 'internal_numbers'] as $destDomain) {
                markPendingSync($destDomain, 'queue', $queue_name, "Queue destination dialplan: {$title} ({$queue_name})", 'update', $uid);
            }

            return sprintf(t('srv_queue.saved'), $title, $queue_name);
        });
    }

    public static function toggleStatus($queue_id, $csrf_token)
    {
        return PBXHelper::handleAction($csrf_token, function () use ($queue_id) {
            $id = (int) $queue_id;
            $row = DBHelper::fetchOne('SELECT title, is_active, internal_number, pre_queue_ai_app_id FROM pbx_queues WHERE id = ?', [$id]);
            if (!$row || $row['is_active'] === null) {
                throw new \Exception(t('common.not_found'));
            }

            $active = (int) $row['is_active'] !== 1;
            DBHelper::update('pbx_queues', ['is_active' => (int) $active], 'id', $id);
            $status = t($active ? 'common.active' : 'common.passive');
            $label = $row['title'] ?: $id;
            markPendingSync('queues', 'queue', $id, "{$label} ({$status})", 'update', $_SESSION['user_id'] ?? null);
            if (!empty($row['pre_queue_ai_app_id'])) {
                markPendingSync('ai_apps', 'queue', $id, "Pre-queue AI: {$label} ({$status})", 'update', $_SESSION['user_id'] ?? null);
            }
            if (!empty($row['internal_number'])) {
                self::markInternalNumber($id, "{$label} ({$status}, ext {$row['internal_number']})", 'update');
            }
            return sprintf(t('common.status_set_apply'), $status);
        });
    }

    private static function markInternalNumber(int $id, string $label, string $action): void
    {
        markPendingSync('internal_numbers', 'queue', $id, $label, $action, $_SESSION['user_id'] ?? null);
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
            $q_row = DBHelper::fetchOne("SELECT queue_name, title, internal_number, pre_queue_ai_app_id FROM pbx_queues WHERE id = ?", [$queue_id]);
            $q_name = $q_row['queue_name'] ?? null;
            if (!empty($q_name)) {
                $refs = \PBX\Destinations\DestinationRegistry::usageCount('queue', [$q_name, (string) $queue_id]);
                if ($refs > 0) {
                    throw new \Exception(t('srv_queue.err_in_use'));
                }
                QueueHelper::deleteDetails($q_name);
            }
            $removed_number = (string) ($q_row['internal_number'] ?? '');
            getDB()->prepare('DELETE FROM cc_callbacks WHERE queue_id = ?')->execute([$queue_id]);
            DBHelper::delete('pbx_queues', 'id', $queue_id);
            markPendingSync('queues', 'queue', $q_name ?: ('id_' . $queue_id), "Queue: " . ($q_row['title'] ?? $q_name ?? $queue_id) . " (deleted)", 'delete', $_SESSION['user_id'] ?? null);
            if (!empty($q_row['pre_queue_ai_app_id'])) {
                markPendingSync('ai_apps', 'queue', $q_name ?: ('id_' . $queue_id), "Pre-queue AI: " . ($q_row['title'] ?? $q_name ?? $queue_id) . " (deleted)", 'delete', $_SESSION['user_id'] ?? null);
            }
            if ($removed_number !== '') {
                self::markInternalNumber($queue_id, "Internal number removed: {$removed_number}", 'delete');
            }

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
            $file = trim((string) ($data['survey_announce'] ?? ''));
            if ($file !== '' && !DBHelper::fetchColumn('SELECT 1 FROM pbx_announcements WHERE audio_file = ?', [$file])) {
                $file = '';
            }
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
