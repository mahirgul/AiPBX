<?php
// Call notes: get_call_note, get_pending_note, save_call_note (callcenter_notes table)
if (!defined('CC_DISPATCH_ACTIVE')) { http_response_code(403); exit; }

/** @param array<string, mixed> $user */
function ccHandleNoteAction(string $action, PDO $db, array $user, string $user_ext): never
{
    if ($action === 'get_call_note') {
        $call_id = mb_substr(trim((string) ($_GET['call_id'] ?? '')), 0, 128);
        if ($call_id === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_channel')]);
            exit;
        }

        $can_view_all = (userHasRole('admin') || !empty($user['can_view_all_cdrs']));
        if ($can_view_all) {
            $stmt = $db->prepare('SELECT id, call_id, customer_name, phone, disposition, notes, created_at FROM callcenter_notes WHERE call_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$call_id]);
            $note = $stmt->fetch();
        } elseif (userHasRole('cc_manager')) {
            $allowedExts = CcBoardRepository::supervisedMemberExtensions($user, $user_ext);
            if ($allowedExts === null) {
                $stmt = $db->prepare('SELECT id, call_id, customer_name, phone, disposition, notes, created_at FROM callcenter_notes WHERE call_id = ? ORDER BY id DESC LIMIT 1');
                $stmt->execute([$call_id]);
                $note = $stmt->fetch();
            } elseif ($allowedExts === []) {
                $note = false;
            } else {
                $in = implode(',', array_fill(0, count($allowedExts), '?'));
                $stmt = $db->prepare("SELECT id, call_id, customer_name, phone, disposition, notes, created_at FROM callcenter_notes WHERE call_id = ? AND agent_extension IN ({$in}) ORDER BY id DESC LIMIT 1");
                $stmt->execute([$call_id, ...$allowedExts]);
                $note = $stmt->fetch();
            }
        } elseif ($user_ext === '') {
            $note = false;
        } else {
            $stmt = $db->prepare('SELECT id, call_id, customer_name, phone, disposition, notes, created_at FROM callcenter_notes WHERE call_id = ? AND agent_extension = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$call_id, $user_ext]);
            $note = $stmt->fetch();
        }

        echo json_encode(['success' => true, 'note' => $note ?: null]);
        exit;
    }

    if ($action === 'get_pending_note') {
        if ($user_ext === '') {
            echo json_encode(['success' => false, 'error' => t('api_cc.err_ext')]);
            exit;
        }

        $stmt = $db->prepare('SELECT id, customer_name, phone, disposition, notes, created_at FROM callcenter_notes WHERE agent_extension = ? AND call_id IS NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$user_ext]);
        $note = $stmt->fetch();

        echo json_encode(['success' => true, 'note' => $note ?: null]);
        exit;
    }

    if ($action === 'save_call_note') {
        $call_id = mb_substr(trim((string) ($_POST['call_id'] ?? '')), 0, 128);
        $customer_name = mb_substr(trim((string) ($_POST['customer_name'] ?? '')), 0, 150);
        $phone = mb_substr(trim((string) ($_POST['phone'] ?? '')), 0, 40);
        $disposition = mb_substr(trim((string) ($_POST['disposition'] ?? '')), 0, 80);
        $notes = mb_substr(trim((string) ($_POST['notes'] ?? '')), 0, 4000);

        if ($call_id !== '') {
            // Admin may edit any call note; cc_manager is scoped to supervised queue members
            // unless granted global can_view_all_cdrs; regular agents only their own CDRs.
            $isAdmin = userHasRole('admin');
            $isManager = userHasRole('cc_manager');
            $canEditGlobal = $isAdmin || ($isManager && !empty($user['can_view_all_cdrs']));

            if (!$canEditGlobal) {
                if ($isManager) {
                    $allowedExts = CcBoardRepository::supervisedMemberExtensions($user, $user_ext);
                    if ($allowedExts !== null) {
                        if ($allowedExts === []) {
                            http_response_code(403);
                            echo json_encode(['success' => false, 'error' => t('auth.forbidden')]);
                            exit;
                        }
                        $in = implode(',', array_fill(0, count($allowedExts), '?'));
                        $ownsCdr = DBHelper::fetchColumn(
                            "SELECT 1 FROM cdrs WHERE call_id = ? AND (agent_extension IN ({$in}) OR caller_num IN ({$in})) LIMIT 1",
                            [$call_id, ...$allowedExts, ...$allowedExts]
                        );
                        if (!$ownsCdr) {
                            http_response_code(403);
                            echo json_encode(['success' => false, 'error' => t('auth.forbidden')]);
                            exit;
                        }
                    }
                } else {
                    if ($user_ext === '') {
                        echo json_encode(['success' => false, 'error' => t('api_cc.err_note_ext')]);
                        exit;
                    }
                    $ownsCdr = DBHelper::fetchColumn(
                        'SELECT 1 FROM cdrs WHERE call_id = ? AND (agent_extension = ? OR caller_num = ?) LIMIT 1',
                        [$call_id, $user_ext, $user_ext]
                    );
                    if (!$ownsCdr) {
                        http_response_code(403);
                        echo json_encode(['success' => false, 'error' => t('auth.forbidden')]);
                        exit;
                    }
                }
            }

            if ($isAdmin || $isManager) {
                $stmt = $db->prepare('SELECT id FROM callcenter_notes WHERE call_id = ? ORDER BY id DESC LIMIT 1');
                $stmt->execute([$call_id]);
            } else {
                $stmt = $db->prepare('SELECT id FROM callcenter_notes WHERE call_id = ? AND agent_extension = ? ORDER BY id DESC LIMIT 1');
                $stmt->execute([$call_id, $user_ext]);
            }
            $existing_id = $stmt->fetchColumn();

            if ($existing_id) {
                $stmt = $db->prepare('UPDATE callcenter_notes SET customer_name = ?, phone = ?, disposition = ?, notes = ? WHERE id = ?');
                $stmt->execute([$customer_name, $phone, $disposition, $notes, $existing_id]);
            } else {
                $stmt = $db->prepare('INSERT INTO callcenter_notes (call_id, agent_extension, customer_name, phone, disposition, notes) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute([$call_id, ($user_ext !== '' ? $user_ext : null), $customer_name, $phone, $disposition, $notes]);
            }
        } else {
            if ($user_ext === '') {
                echo json_encode(['success' => false, 'error' => t('api_cc.err_note_ext')]);
                exit;
            }

            $stmt = $db->prepare('SELECT id FROM callcenter_notes WHERE agent_extension = ? AND call_id IS NULL ORDER BY id DESC LIMIT 1');
            $stmt->execute([$user_ext]);
            $existing_id = $stmt->fetchColumn();

            if ($existing_id) {
                $stmt = $db->prepare('UPDATE callcenter_notes SET customer_name = ?, phone = ?, disposition = ?, notes = ? WHERE id = ?');
                $stmt->execute([$customer_name, $phone, $disposition, $notes, $existing_id]);
            } else {
                $stmt = $db->prepare('INSERT INTO callcenter_notes (call_id, agent_extension, customer_name, phone, disposition, notes) VALUES (NULL, ?, ?, ?, ?, ?)');
                $stmt->execute([$user_ext, $customer_name, $phone, $disposition, $notes]);
            }
        }

        echo json_encode(['success' => true, 'message' => t('api_cc.note_saved')]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    exit;
}
