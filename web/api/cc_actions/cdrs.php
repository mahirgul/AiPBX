<?php
// The agent's call history (my_cdrs) and recent contacts (recent_contacts)
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }

if ($action === 'my_cdrs') {
    $can_listen = (userHasRole('admin') || !empty($user['can_listen_recordings']));
    $can_view_all = (userHasRole('admin') || !empty($user['can_view_all_cdrs']));
    $page = max(1, (int) ($_GET['page'] ?? $_POST['page'] ?? 1));
    $per_page = max(1, min(50, (int) ($_GET['per_page'] ?? $_POST['per_page'] ?? 10)));

    // Link the "pending" note entered during the active call (by agent_extension, call_id IS NULL)
    // to this agent's most recently finished call (its CDR). Skip while the agent is still on a live
    // call, and require the pending note timestamp to overlap the CDR window (start_time .. end + 120s)
    // on a CDR that does not already have a note, so an active call's note never attaches to an older CDR.
    $can_claim_note = (array_diff(userRoles(), ['read_only_admin']) !== [])
        && verifyCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? '');
    if (!empty($user_ext) && $can_claim_note && findAgentChannels($user_ext, CcAsteriskSnapshot::lines('core show channels concise')) === []) {
        $stmt_last_cdr = $db->prepare('SELECT call_id, start_time, duration FROM cdrs WHERE (agent_extension = ? OR caller_num = ?) AND call_id IS NOT NULL ORDER BY start_time DESC LIMIT 1');
        $stmt_last_cdr->execute([$user_ext, $user_ext]);
        $last_cdr = $stmt_last_cdr->fetch(PDO::FETCH_ASSOC);

        if ($last_cdr && !empty($last_cdr['call_id']) && !empty($last_cdr['start_time'])) {
            $has_note_stmt = getDB()->prepare('SELECT 1 FROM callcenter_notes WHERE call_id = ? LIMIT 1');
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

    if ($can_view_all) {
        $total = (int) getDB()->query('SELECT COUNT(*) FROM cdrs')->fetchColumn();
        $total_pages = max(1, (int) ceil($total / $per_page));
        $page = min($page, $total_pages);
        $offset = ($page - 1) * $per_page;
        $stmt = $db->prepare("SELECT id, call_id, start_time, caller_num, agent_extension, agent_name, duration, billsec, status, recording_path FROM cdrs ORDER BY start_time DESC LIMIT {$per_page} OFFSET {$offset}");
        $stmt->execute();
    } elseif (empty($user_ext)) {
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
    } else {
        $cnt = getDB()->prepare('SELECT COUNT(*) FROM cdrs WHERE (agent_extension = ? OR caller_num = ?)');
        $cnt->execute([$user_ext, $user_ext]);
        $total = (int) $cnt->fetchColumn();
        $total_pages = max(1, (int) ceil($total / $per_page));
        $page = min($page, $total_pages);
        $offset = ($page - 1) * $per_page;
        $stmt = $db->prepare("SELECT id, call_id, start_time, caller_num, agent_extension, agent_name, duration, billsec, status, recording_path FROM cdrs WHERE (agent_extension = ? OR caller_num = ?) ORDER BY start_time DESC LIMIT {$per_page} OFFSET {$offset}");
        $stmt->execute([$user_ext, $user_ext]);
    }
    $cdrs = $stmt->fetchAll();

    // Add audio playback URL and check file existence
    require_once dirname(__DIR__, 2) . '/src/services/RecordingStorage.php';
    foreach ($cdrs as &$c) {
        $has_rec = (!empty($c['recording_path']) && (RecordingStorage::isRemote($c['recording_path']) || file_exists($c['recording_path'])));
        $is_own = (!empty($user_ext) && ($c['agent_extension'] === $user_ext || $c['caller_num'] === $user_ext));
        $can_listen_row = userHasRole('admin')
            || $is_own
            || ($can_listen && ($can_view_all || userHasRole('cc_manager')));
        $c['has_recording'] = $has_rec;
        $c['can_listen'] = $can_listen_row;
        $c['audio_url'] = ($has_rec && $can_listen_row) ? '/api/cc_audio.php?id=' . $c['id'] : null;
        if (!$can_listen_row) {
            $c['recording_path'] = null;
        }
    }
    unset($c);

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

    $pdo = getDB();
    if (!empty($user_ext)) {
        $stmt = $pdo->prepare('SELECT caller_num, agent_extension, start_time FROM cdrs WHERE (agent_extension = ? OR caller_num = ?) ORDER BY start_time DESC LIMIT 200');
        $stmt->execute([$user_ext, $user_ext]);
    } elseif ($can_view_all) {
        $stmt = $pdo->prepare('SELECT caller_num, agent_extension, start_time FROM cdrs ORDER BY start_time DESC LIMIT 200');
        $stmt->execute();
    } else {
        echo json_encode(['success' => true, 'contacts' => []]);
        exit;
    }

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Preload active internal extensions map for O(1) lookup
    $extMap = [];
    foreach ($pdo->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
        $extMap[(string) $uRow['extension']] = (string) ($uRow['full_name'] ?: $uRow['extension']);
    }

    $seen = [];
    $pending = [];
    $externalNumbers = [];
    foreach ($rows as $row) {
        $caller = trim((string) ($row['caller_num'] ?? ''));
        $agent = trim((string) ($row['agent_extension'] ?? ''));
        if (!empty($user_ext)) {
            $peer = ($caller === (string) $user_ext) ? $agent : $caller;
        } else {
            $peer = $caller !== '' ? $caller : $agent;
        }
        $peer = trim($peer);
        if ($peer === '' || $peer === (string) $user_ext) {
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

    // Batch-resolve phonebook names in a single query instead of per-row lookups.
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
