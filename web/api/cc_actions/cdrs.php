<?php
// The agent's call history (my_cdrs) and recent contacts (recent_contacts)
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }

/**
 * The other party of each call, for the operator panel's call actions (PluginManager::callActions()):
 * `peer` (the caller, or the dialled number when this extension called), `peer_name` (the user of that
 * extension or the phone book name), `direction` (in / out) and `queue_title` (only for a real queue).
 *
 * @param list<array<string, mixed>> $cdrs rows of the cdrs view (caller_num, agent_extension, queue_name)
 * @return list<array<string, mixed>>
 */
function ccCdrCallParties(PDO $db, array $cdrs, string $userExt): array
{
    if ($cdrs === []) {
        return $cdrs;
    }
    $extNames = [];
    foreach ($db->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $extNames[(string) $u['extension']] = (string) ($u['full_name'] ?? '');
    }
    $queueTitles = [];
    foreach ($db->query('SELECT queue_name, title FROM pbx_queues')->fetchAll(PDO::FETCH_ASSOC) as $q) {
        $queueTitles[(string) $q['queue_name']] = (string) ($q['title'] ?: $q['queue_name']);
    }
    $external = [];
    foreach ($cdrs as &$c) {
        $caller = trim((string) ($c['caller_num'] ?? ''));
        $out = $userExt !== '' && $caller === $userExt;
        $c['direction'] = $out ? 'out' : 'in';
        $c['peer'] = $out ? trim((string) ($c['agent_extension'] ?? '')) : $caller;
        $c['queue_title'] = $queueTitles[(string) ($c['queue_name'] ?? '')] ?? '';
        if ($c['peer'] !== '' && !isset($extNames[$c['peer']])) {
            $external[] = $c['peer'];
        }
    }
    unset($c);
    $pbNames = $external !== [] && class_exists('PhonebookService') ? PhonebookService::namesFor(array_values(array_unique($external))) : [];
    foreach ($cdrs as &$c) {
        $peer = $c['peer'];
        $c['peer_name'] = mb_substr(trim((string) ($extNames[$peer] ?? $pbNames[$peer] ?? '')), 0, 120);
    }
    unset($c);
    return $cdrs;
}

/**
 * One page of recent calls, one row per call. Asterisk writes a CDR per device that rang (desk
 * phone, web phone, app, ring group members) with the same uniqueid, so a call showed two or three
 * times (a 2 s "missed" leg next to the answered one). The answered leg wins, then the longest.
 * $ext limits it to calls of that extension; null is every call.
 *
 * @return array{rows: list<array<string, mixed>>, total: int, page: int, total_pages: int}
 */
function ccRecentCallsPage(PDO $db, ?string $ext, int $page, int $perPage): array
{
    $perPage = max(1, min(50, $perPage));
    $callKey = "COALESCE(NULLIF(call_id, ''), CONCAT('id:', id))";
    $where = $ext === null ? '' : 'WHERE (agent_extension = ? OR caller_num = ?)';
    $params = $ext === null ? [] : [$ext, $ext];
    $cnt = $db->prepare("SELECT COUNT(DISTINCT {$callKey}) FROM cdrs {$where}");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $page), $totalPages);
    $offset = ($page - 1) * $perPage;
    $stmt = $db->prepare("SELECT id, call_id, start_time, caller_num, agent_extension, agent_name, queue_name, duration, billsec, status, recording_path FROM (
            SELECT id, call_id, start_time, caller_num, agent_extension, agent_name, queue_name, duration, billsec, status, recording_path,
                   ROW_NUMBER() OVER (PARTITION BY {$callKey} ORDER BY (status = 'ANSWERED') DESC, billsec DESC, duration DESC, id DESC) AS leg
            FROM cdrs {$where}
        ) legs WHERE leg = 1 ORDER BY start_time DESC, id DESC LIMIT {$perPage} OFFSET {$offset}");
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'total_pages' => $totalPages];
}

/** @param array<string, mixed> $user */
function ccHandleCdrAction(string $action, PDO $db, array $user, string $user_ext): never
{
    if ($action === 'my_cdrs') {
        $can_listen = (userHasRole('admin') || !empty($user['can_listen_recordings']));
        $can_view_all = (userHasRole('admin') || !empty($user['can_view_all_cdrs']));
        $page = max(1, (int) ($_GET['page'] ?? $_POST['page'] ?? 1));
        $per_page = max(1, min(50, (int) ($_GET['per_page'] ?? $_POST['per_page'] ?? 10)));

        // Link pending note only when CSRF is sent via header or POST body (never URL query string).
        $csrfForClaim = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '');
        $can_claim_note = (array_diff(userRoles(), ['read_only_admin']) !== [])
            && $csrfForClaim !== ''
            && verifyCSRFToken($csrfForClaim);
        if ($user_ext !== '' && $can_claim_note && findAgentChannels($user_ext, CcAsteriskSnapshot::lines('core show channels concise')) === []) {
            $stmt_last_cdr = $db->prepare('SELECT call_id, start_time, duration FROM cdrs WHERE (agent_extension = ? OR caller_num = ?) AND call_id IS NOT NULL ORDER BY start_time DESC LIMIT 1');
            $stmt_last_cdr->execute([$user_ext, $user_ext]);
            $last_cdr = $stmt_last_cdr->fetch(PDO::FETCH_ASSOC);

            if ($last_cdr && !empty($last_cdr['call_id']) && !empty($last_cdr['start_time'])) {
                $has_note_stmt = $db->prepare('SELECT 1 FROM callcenter_notes WHERE call_id = ? LIMIT 1');
                $has_note_stmt->execute([$last_cdr['call_id']]);
                if (!$has_note_stmt->fetchColumn()) {
                    $winSecs = max(0, (int) ($last_cdr['duration'] ?? 0)) + 120;
                    $stmt_claim = $db->prepare(
                        "UPDATE callcenter_notes
                         SET call_id = ?
                         WHERE agent_extension = ?
                           AND call_id IS NULL
                           AND created_at >= (NOW() - INTERVAL 2 HOUR)
                           AND created_at >= DATE_SUB(?, INTERVAL 5 SECOND)
                           AND created_at <= DATE_ADD(?, INTERVAL ? SECOND)
                         ORDER BY id DESC LIMIT 1"
                    );
                    $stmt_claim->execute([$last_cdr['call_id'], $user_ext, $last_cdr['start_time'], $last_cdr['start_time'], $winSecs]);
                }
            }
        }

        if (!$can_view_all && $user_ext === '') {
            echo json_encode([
                'success' => true,
                'cdrs' => [],
                'page' => 1,
                'per_page' => $per_page,
                'total' => 0,
                'total_pages' => 1,
                'can_listen_recordings' => $can_listen,
                'can_view_all_cdrs' => false,
            ]);
            exit;
        }
        ['rows' => $cdrs, 'total' => $total, 'page' => $page, 'total_pages' => $total_pages]
            = ccRecentCallsPage($db, $can_view_all ? null : $user_ext, $page, $per_page);

        $supervisedExts = ($can_listen && !$can_view_all && userHasRole('cc_manager'))
            ? CcBoardRepository::supervisedMemberExtensions($user, $user_ext)
            : null;

        require_once dirname(__DIR__, 2) . '/src/services/RecordingStorage.php';
        foreach ($cdrs as &$c) {
            $has_rec = (!empty($c['recording_path']) && (RecordingStorage::isRemote($c['recording_path']) || file_exists($c['recording_path'])));
            $is_own = ($user_ext !== '' && ($c['agent_extension'] === $user_ext || $c['caller_num'] === $user_ext));
            $in_supervised = $can_listen && userHasRole('cc_manager') && (
                $supervisedExts === null
                || in_array((string) ($c['agent_extension'] ?? ''), $supervisedExts, true)
                || in_array((string) ($c['caller_num'] ?? ''), $supervisedExts, true)
            );
            $can_listen_row = userHasRole('admin')
                || $is_own
                || ($can_listen && $can_view_all)
                || $in_supervised;
            $c['has_recording'] = $has_rec;
            $c['can_listen'] = $can_listen_row;
            $c['audio_url'] = ($has_rec && $can_listen_row) ? '/api/cc_audio.php?id=' . $c['id'] : null;
            if (!$can_listen_row) {
                $c['recording_path'] = null;
            }
        }
        unset($c);
        $cdrs = ccCdrCallParties($db, $cdrs, $user_ext);

        echo json_encode([
            'success' => true,
            'cdrs' => $cdrs,
            'page' => $page,
            'per_page' => $per_page,
            'total' => $total,
            'total_pages' => $total_pages,
            'can_listen_recordings' => $can_listen,
            'can_view_all_cdrs' => $can_view_all,
        ]);
        exit;
    }

    if ($action === 'recent_contacts') {
        $can_view_all = (userHasRole('admin') || !empty($user['can_view_all_cdrs']));
        $limit = max(1, min(50, (int) ($_GET['limit'] ?? 30)));

        if ($user_ext !== '') {
            $stmt = $db->prepare('SELECT caller_num, agent_extension, start_time FROM cdrs WHERE (agent_extension = ? OR caller_num = ?) ORDER BY start_time DESC LIMIT 200');
            $stmt->execute([$user_ext, $user_ext]);
        } elseif ($can_view_all) {
            $stmt = $db->prepare('SELECT caller_num, agent_extension, start_time FROM cdrs ORDER BY start_time DESC LIMIT 200');
            $stmt->execute();
        } else {
            echo json_encode(['success' => true, 'contacts' => []]);
            exit;
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $extMap = [];
        foreach ($db->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
            $extMap[(string) $uRow['extension']] = (string) ($uRow['full_name'] ?: $uRow['extension']);
        }

        $seen = [];
        $pending = [];
        $externalNumbers = [];
        foreach ($rows as $row) {
            $caller = trim((string) ($row['caller_num'] ?? ''));
            $agent = trim((string) ($row['agent_extension'] ?? ''));
            if ($user_ext !== '') {
                $peer = ($caller === $user_ext) ? $agent : $caller;
            } else {
                $peer = $caller !== '' ? $caller : $agent;
            }
            $peer = trim($peer);
            if ($peer === '' || $peer === $user_ext) {
                continue;
            }
            $lower = strtolower($peer);
            if (in_array($lower, ['unknown', 'anonymous', 'restricted', 'private', 's'], true)) {
                continue;
            }
            $norm = preg_replace('/[^0-9+*#]/', '', $peer) ?? '';
            if ($norm === '' || isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;

            $isExt = isset($extMap[$norm]);
            if (!$isExt) {
                $externalNumbers[] = $peer;
            }
            $pending[] = [
                'peer' => $peer,
                'norm' => $norm,
                'is_ext' => $isExt,
                'last_at' => (string) ($row['start_time'] ?? ''),
            ];
            if (count($pending) >= $limit) {
                break;
            }
        }

        $pbNames = $externalNumbers !== [] ? PhonebookService::namesFor($externalNumbers) : [];
        $contacts = [];
        foreach ($pending as $item) {
            $peer = $item['peer'];
            $norm = $item['norm'];
            $isExt = $item['is_ext'];
            $name = '';
            $sub = '';
            if ($isExt) {
                $name = $extMap[$norm];
                $sub = $norm;
            } elseif (isset($pbNames[$peer]) && trim($pbNames[$peer]) !== '') {
                $name = trim($pbNames[$peer]);
                $sub = $peer;
            }
            if ($name === '') {
                $name = $peer;
            }
            $contacts[] = [
                'number' => $peer,
                'name' => $name,
                'sub' => $sub,
                'is_ext' => $isExt,
                'last_at' => $item['last_at'],
            ];
        }

        echo json_encode(['success' => true, 'contacts' => $contacts]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    exit;
}
