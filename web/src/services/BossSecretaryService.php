<?php
/**
 * Boss - Secretary Groups Service
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/asterisk_sync.php';

class BossSecretaryService {
    public static function getGroups() {
        $db = getDB();
        $stmt = $db->query("SELECT bs.*, u.full_name AS boss_name 
            FROM pbx_boss_secretary_groups bs 
            LEFT JOIN sys_users u ON u.extension = bs.boss_extension 
            ORDER BY bs.group_number ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getGroup($id) {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM pbx_boss_secretary_groups WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public static function getAvailableExtensions() {
        $db = getDB();
        return $db->query("SELECT id, extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1 AND extension_type = 'sip' ORDER BY extension ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function saveGroup($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            $id = intval($data['id'] ?? 0);
            $group_number = intval($data['group_number'] ?? 1);
            $group_name = trim($data['group_name'] ?? '');
            $boss_extension = preg_replace('/[^0-9]/', '', trim($data['boss_extension'] ?? ''));
            $secretaries = is_array($data['secretaries'] ?? null) ? $data['secretaries'] : (array)($data['secretaries'] ?? []);
            $secretaries = array_values(array_filter(array_map(fn($e) => preg_replace('/[^0-9]/', '', trim($e)), $secretaries)));
            $secretaries_json = json_encode($secretaries);
            $ring_strategy = ($data['ring_strategy'] ?? 'ringall') === 'sequential' ? 'sequential' : 'ringall';
            $ring_timeout = max(5, min(120, intval($data['ring_timeout'] ?? 20)));
            $whitelist = trim($data['whitelist_extensions'] ?? '');
            $fallback_dest_type = sanitizeDestType($data['fallback_dest_type'] ?? 'hangup');
            $fallback_dest_id = trim($data['fallback_dest_id'] ?? 'busy');
            $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;

            if (empty($group_name) || empty($boss_extension)) {
                throw new \Exception(t('srv_boss.err_required'));
            }

            $db = getDB();
            // Check group_number uniqueness if new or changed
            $chk = $db->prepare("SELECT id FROM pbx_boss_secretary_groups WHERE group_number = ? AND id != ?");
            $chk->execute([$group_number, $id]);
            if ($chk->fetch()) {
                throw new \Exception(sprintf(t('srv_boss.err_exists'), $group_number));
            }

            $is_new = ($id <= 0);
            if ($id > 0) {
                $stmt = $db->prepare("UPDATE pbx_boss_secretary_groups SET group_number = ?, group_name = ?, boss_extension = ?, secretaries_json = ?, ring_strategy = ?, ring_timeout = ?, whitelist_extensions = ?, fallback_dest_type = ?, fallback_dest_id = ?, is_active = ? WHERE id = ?");
                $stmt->execute([$group_number, $group_name, $boss_extension, $secretaries_json, $ring_strategy, $ring_timeout, $whitelist, $fallback_dest_type, $fallback_dest_id, $is_active, $id]);
            } else {
                $stmt = $db->prepare("INSERT INTO pbx_boss_secretary_groups (group_number, group_name, boss_extension, secretaries_json, ring_strategy, ring_timeout, whitelist_extensions, fallback_dest_type, fallback_dest_id, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$group_number, $group_name, $boss_extension, $secretaries_json, $ring_strategy, $ring_timeout, $whitelist, $fallback_dest_type, $fallback_dest_id, $is_active]);
                $id = (int)$db->lastInsertId();
            }

            // Sync user group assignment (clear previous members first)
            $db->prepare("UPDATE sys_users SET boss_secretary_group_id = NULL, boss_secretary_role = 'none' WHERE boss_secretary_group_id = ?")->execute([$id]);
            $db->prepare("UPDATE sys_users SET boss_secretary_group_id = ?, boss_secretary_role = 'boss' WHERE extension = ?")->execute([$id, $boss_extension]);
            foreach ($secretaries as $s_ext) {
                $db->prepare("UPDATE sys_users SET boss_secretary_group_id = ?, boss_secretary_role = 'secretary' WHERE extension = ?")->execute([$id, $s_ext]);
            }

            markPendingSync('general_dialplan', 'boss_secretary', $id, $group_name, $is_new ? 'create' : 'update', $_SESSION['user_id'] ?? null);
            return t('srv_boss.saved');
        });
    }

    public static function deleteGroup($id, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($id) {
            $id = intval($id);
            $db = getDB();

            // Clear users referencing this group
            $db->prepare("UPDATE sys_users SET boss_secretary_group_id = NULL, boss_secretary_role = 'none' WHERE boss_secretary_group_id = ?")->execute([$id]);

            $del = $db->prepare("DELETE FROM pbx_boss_secretary_groups WHERE id = ?");
            $del->execute([$id]);

            markPendingSync('general_dialplan', 'boss_secretary', $id, "Boss group #{$id}", 'delete', $_SESSION['user_id'] ?? null);
            return t('srv_boss.deleted');
        });
    }

    public static function toggleGroup($id, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($id) {
            $id = intval($id);
            $db = getDB();
            $stmt = $db->prepare("SELECT id, group_name, is_active FROM pbx_boss_secretary_groups WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new \Exception(t('common.not_found', 'Not found'));
            }
            $newState = ((int)($row['is_active'] ?? 1) === 1) ? 0 : 1;
            $db->prepare("UPDATE pbx_boss_secretary_groups SET is_active = ? WHERE id = ?")->execute([$newState, $id]);

            markPendingSync('general_dialplan', 'boss_secretary', $id, (string)($row['group_name'] ?? "Boss group #{$id}"), 'update', $_SESSION['user_id'] ?? null);
            return t('common.status_updated', 'Status updated.');
        });
    }
}
