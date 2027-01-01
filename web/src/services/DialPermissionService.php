<?php
/**
 * Calling Permission Groups & Rules Service
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/pending_sync.php';

class DialPermissionService {
    public const DEFAULT_GROUP_SETTING = 'default_extension_permission_group_id';

    /**
     * Returns the administrator-configured default calling permission group ID
     * applied to new extensions (and fax units when > 1), falling back to 1
     * if unset or if the configured group no longer exists or is inactive.
     */
    public static function defaultGroupId(): int
    {
        $configured = (int) getSystemSetting(self::DEFAULT_GROUP_SETTING, '1');
        if ($configured > 1) {
            $exists = DBHelper::fetchColumn('SELECT id FROM pbx_permission_groups WHERE id = ? AND is_active = 1 LIMIT 1', [$configured]);
            if ($exists !== false && (int) $exists > 0) {
                return (int) $exists;
            }
        }
        return 1;
    }

    /**
     * Whether a calling permission group ID exists (group 1 is built-in).
     */
    public static function groupExists(int $groupId): bool
    {
        if ($groupId <= 0) {
            return false;
        }
        if ($groupId === 1) {
            return true;
        }
        return DBHelper::fetchColumn('SELECT id FROM pbx_permission_groups WHERE id = ? LIMIT 1', [$groupId]) !== false;
    }

    /**
     * Whether the active caller may assign or change calling permission groups
     * on extensions / fax units. Interactive web/session callers MUST hold
     * non-read-only `edit` permission on `dial_permissions`. CLI/system callers
     * without an interactive user session remain permitted.
     */
    public static function canAssignPermissionGroup(): bool
    {
        if (!function_exists('hasNonReadOnlyModulePermission')) {
            return PHP_SAPI === 'cli' && empty($_SESSION['user_id']);
        }
        $roles = function_exists('userRoles') ? userRoles() : [];
        if ($roles === []) {
            return PHP_SAPI === 'cli' && empty($_SESSION['user_id']);
        }
        return hasNonReadOnlyModulePermission('dial_permissions', 'edit');
    }

    /**
     * Whether the active caller may delete calling permission groups or rules.
     */
    public static function canDeletePermissionGroup(): bool
    {
        if (!function_exists('hasNonReadOnlyModulePermission')) {
            return PHP_SAPI === 'cli' && empty($_SESSION['user_id']);
        }
        $roles = function_exists('userRoles') ? userRoles() : [];
        if ($roles === []) {
            return PHP_SAPI === 'cli' && empty($_SESSION['user_id']);
        }
        return hasNonReadOnlyModulePermission('dial_permissions', 'delete');
    }

    /**
     * Whether the active caller may assign or change outbound route groups
     * (`outbound_group`) on extensions / fax units. Requires non-read-only
     * `edit` access to `outbound_routes` for interactive web/session callers.
     */
    public static function canAssignOutboundGroup(): bool
    {
        if (!function_exists('hasNonReadOnlyModulePermission')) {
            return PHP_SAPI === 'cli' && empty($_SESSION['user_id']);
        }
        $roles = function_exists('userRoles') ? userRoles() : [];
        if ($roles === []) {
            return PHP_SAPI === 'cli' && empty($_SESSION['user_id']);
        }
        return hasNonReadOnlyModulePermission('outbound_routes', 'edit');
    }

    /**
     * Resolves `outbound_group` (1..99) safely on extension or fax account save.
     *
     * - Without `outbound_routes` edit access, existing records keep their stored
     *   group and new records receive group 1.
     * - With `outbound_routes` edit access, omitting the field preserves the
     *   existing group on updates instead of resetting it to 1.
     *
     * @param array<string, mixed> $data
     */
    public static function resolveOutboundGroupForSave(
        array $data,
        ?int $existingGroup,
        bool $isExisting,
        ?bool $canAssignOverride = null
    ): int {
        $canAssign = $canAssignOverride ?? self::canAssignOutboundGroup();
        $preserved = ($existingGroup !== null && $existingGroup >= 1) ? min(99, $existingGroup) : 1;

        if (!$canAssign) {
            return $isExisting ? $preserved : 1;
        }

        if (!array_key_exists('outbound_group', $data)) {
            return $isExisting ? $preserved : 1;
        }
        $raw = $data['outbound_group'];
        $trimmed = is_scalar($raw) ? trim((string) $raw) : '';
        if ($trimmed === '') {
            return $isExisting ? $preserved : 1;
        }

        return max(1, min(99, intval($trimmed)));
    }

    /**
     * Saves the administrator-chosen default calling permission group for new extensions.
     *
     * @param mixed $groupId
     * @return array<string, mixed>
     */
    public static function saveDefaultGroup($groupId, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($groupId) {
            if (!self::canAssignPermissionGroup()) {
                throw new \Exception(t('auth.no_edit_module'));
            }
            $id = intval($groupId);
            if ($id <= 0 || !self::groupExists($id)) {
                throw new \Exception(t('srv_dialperm.err_invalid_group'));
            }
            $group = self::getGroup($id);
            if ($id > 1 && (!is_array($group) || empty($group['is_active']))) {
                throw new \Exception(t('srv_dialperm.err_default_inactive'));
            }
            setSystemSetting(self::DEFAULT_GROUP_SETTING, (string) $id);
            $label = is_array($group) && !empty($group['group_name']) ? (string) $group['group_name'] : "Group #{$id}";
            writeAuditLog('dial_permissions', 'default_group', $id, $label, 'update', $_SESSION['user_id'] ?? null);
            return t('srv_dialperm.default_group_saved');
        });
    }

    /**
     * Resolves `permission_group_id` safely when creating or updating an extension
     * or fax account.
     *
     * - Without `dial_permissions` edit access, submitted values are ignored:
     *   existing records preserve their stored group; new records use the
     *   administrator-configured default group.
     * - With `dial_permissions` edit access, omitting the field preserves the
     *   existing group on updates and applies the configured default on creates,
     *   never silently falling back to unrestricted group 1.
     *
     * @param array<string, mixed> $data
     */
    public static function resolveGroupIdForSave(
        array $data,
        ?int $existingGroupId,
        bool $isExisting,
        bool $allowNull = false,
        ?bool $canAssignOverride = null
    ): ?int {
        $canAssign = $canAssignOverride ?? self::canAssignPermissionGroup();
        $defaultGroupId = self::defaultGroupId();

        if (!$canAssign) {
            if ($isExisting) {
                if ($allowNull) {
                    return ($existingGroupId !== null && $existingGroupId > 0) ? $existingGroupId : null;
                }
                return ($existingGroupId !== null && $existingGroupId > 0) ? $existingGroupId : $defaultGroupId;
            }
            if ($allowNull) {
                return $defaultGroupId > 1 ? $defaultGroupId : null;
            }
            return $defaultGroupId;
        }

        $hasField = array_key_exists('permission_group_id', $data);
        $rawVal = $hasField ? $data['permission_group_id'] : null;
        $trimmed = is_scalar($rawVal) ? trim((string) $rawVal) : '';

        if (!$hasField || $trimmed === '') {
            if ($isExisting) {
                if ($allowNull) {
                    return ($existingGroupId !== null && $existingGroupId > 0) ? $existingGroupId : null;
                }
                return ($existingGroupId !== null && $existingGroupId > 0) ? $existingGroupId : $defaultGroupId;
            }
            if ($allowNull) {
                return $defaultGroupId > 1 ? $defaultGroupId : null;
            }
            return $defaultGroupId;
        }

        $submitted = intval($trimmed);
        if ($submitted <= 0) {
            if ($allowNull) {
                return null;
            }
            if ($isExisting) {
                return ($existingGroupId !== null && $existingGroupId > 0) ? $existingGroupId : $defaultGroupId;
            }
            return $defaultGroupId;
        }

        if (!self::groupExists($submitted)) {
            throw new \Exception(t('srv_dialperm.err_invalid_group'));
        }

        return $submitted;
    }

    public static function getGroups() {
        $db = getDB();
        $stmt = $db->query("SELECT g.*, 
            (SELECT COUNT(*) FROM pbx_permission_rules r WHERE r.group_id = g.id) AS rules_count,
            (SELECT COUNT(*) FROM sys_users u WHERE u.permission_group_id = g.id) AS users_count
            FROM pbx_permission_groups g ORDER BY g.id ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getGroup($id) {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM pbx_permission_groups WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public static function saveGroup($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            if (!self::canAssignPermissionGroup()) {
                throw new \Exception(t('auth.no_edit_module'));
            }
            $id = intval($data['id'] ?? 0);
            $group_name = trim($data['group_name'] ?? '');
            $description = trim($data['description'] ?? '');
            $default_action = ($data['default_action'] ?? 'allow') === 'deny' ? 'deny' : 'allow';
            $is_active = isset($data['is_active']) ? intval($data['is_active']) : 1;

            if (empty($group_name)) {
                throw new \Exception(t('srv_dialperm.err_name'));
            }
            if ($id > 1 && $is_active === 0 && (int) getSystemSetting(self::DEFAULT_GROUP_SETTING, '1') === $id) {
                throw new \Exception(t('srv_dialperm.err_disable_default_group'));
            }

            $db = getDB();
            $is_new = ($id <= 0);
            if ($id > 0) {
                $stmt = $db->prepare("UPDATE pbx_permission_groups SET group_name = ?, description = ?, default_action = ?, is_active = ? WHERE id = ?");
                $stmt->execute([$group_name, $description, $default_action, $is_active, $id]);
            } else {
                $stmt = $db->prepare("INSERT INTO pbx_permission_groups (group_name, description, default_action, is_active) VALUES (?, ?, ?, ?)");
                $stmt->execute([$group_name, $description, $default_action, $is_active]);
                $id = (int)$db->lastInsertId();
            }

            $uid = $_SESSION['user_id'] ?? null;
            markPendingSync('permissions', 'group', $id, $group_name, $is_new ? 'create' : 'update', $uid);
            if (!$is_new) {
                // Disabling/re-enabling or updating a group changes PERMISSION_GROUP_ID references on endpoints and CF/Follow-Me.
                markPendingSync('extensions', 'group', $id, $group_name, 'update', $uid);
                markPendingSync('general_dialplan', 'group', $id, $group_name, 'update', $uid);
            }
            return t('srv_dialperm.saved');
        });
    }

    public static function deleteGroup($id, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($id) {
            if (!self::canDeletePermissionGroup()) {
                throw new \Exception(t('auth.no_delete_module'));
            }
            $id = intval($id);
            if ($id <= 1) {
                throw new \Exception(t('srv_dialperm.err_default'));
            }

            $db = getDB();
            // If the deleted group was configured as the default for new extensions, reset back to group 1 first.
            if ((int) getSystemSetting(self::DEFAULT_GROUP_SETTING, '1') === $id) {
                setSystemSetting(self::DEFAULT_GROUP_SETTING, '1');
            }
            $fallbackGroupId = self::defaultGroupId();
            if ($fallbackGroupId === $id) {
                $fallbackGroupId = 1;
            }
            // Reassign extensions using this group to the active default group (never a deleted ID).
            $upd = $db->prepare("UPDATE sys_users SET permission_group_id = ? WHERE permission_group_id = ?");
            $upd->execute([$fallbackGroupId, $id]);

            $del = $db->prepare("DELETE FROM pbx_permission_groups WHERE id = ?");
            $del->execute([$id]);

            $uid = $_SESSION['user_id'] ?? null;
            markPendingSync('permissions', 'group', $id, "Group #{$id}", 'delete', $uid);
            markPendingSync('extensions', 'group', $id, "Permission group #{$id} deleted", 'update', $uid);
            markPendingSync('general_dialplan', 'group', $id, "Permission group #{$id} deleted", 'update', $uid);
            return t('srv_dialperm.deleted');
        });
    }

    public static function getRules($groupId) {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM pbx_permission_rules WHERE group_id = ? ORDER BY priority ASC, id ASC");
        $stmt->execute([$groupId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function saveRule($data) {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function() use ($data) {
            if (!self::canAssignPermissionGroup()) {
                throw new \Exception(t('auth.no_edit_module'));
            }
            $id = intval($data['id'] ?? 0);
            $group_id = intval($data['group_id'] ?? 0);
            $pattern = preg_replace('/[^0-9NXZnxz.\[\]_!*#+-]/', '', trim((string) ($data['pattern'] ?? ''))) ?? '';
            $pattern_type = ($data['pattern_type'] ?? 'prefix') === 'exact' ? 'exact' : 'prefix';
            $action = ($data['action'] ?? 'deny') === 'allow' ? 'allow' : 'deny';
            $priority = intval($data['priority'] ?? 10);
            $description = trim($data['description'] ?? '');

            if ($group_id <= 0 || $pattern === '' || $pattern === '_') {
                throw new \Exception(t('srv_dialperm.err_rule'));
            }
            require_once dirname(__DIR__) . '/sync/SyncPermissions.php';
            $compiled = '/' . permissionPatternToRegex($pattern, $pattern_type === 'exact') . '/';
            if (@preg_match($compiled, '') === false) {
                throw new \Exception(t('srv_dialperm.err_rule'));
            }

            $db = getDB();
            $is_new = ($id <= 0);
            if ($id > 0) {
                $stmt = $db->prepare("UPDATE pbx_permission_rules SET pattern = ?, pattern_type = ?, action = ?, priority = ?, description = ? WHERE id = ? AND group_id = ?");
                $stmt->execute([$pattern, $pattern_type, $action, $priority, $description, $id, $group_id]);
            } else {
                $stmt = $db->prepare("INSERT INTO pbx_permission_rules (group_id, pattern, pattern_type, action, priority, description) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$group_id, $pattern, $pattern_type, $action, $priority, $description]);
                $id = (int)$db->lastInsertId();
            }

            markPendingSync('permissions', 'rule', $id, "Rule {$pattern}", $is_new ? 'create' : 'update', $_SESSION['user_id'] ?? null);
            return t('srv_dialperm.rule_saved');
        });
    }

    public static function deleteRule($ruleId, $groupId, $csrf_token = '') {
        return PBXHelper::handleAction($csrf_token, function() use ($ruleId, $groupId) {
            if (!self::canDeletePermissionGroup()) {
                throw new \Exception(t('auth.no_delete_module'));
            }
            $ruleId = intval($ruleId);
            $groupId = intval($groupId);
            $db = getDB();
            // Scoped like the update in saveRule(): a rule id from another
            // group must not be deletable by naming it.
            $del = $db->prepare("DELETE FROM pbx_permission_rules WHERE id = ? AND group_id = ?");
            $del->execute([$ruleId, $groupId]);
            if ($del->rowCount() === 0) {
                throw new \Exception(t('common.not_found'));
            }

            markPendingSync('permissions', 'rule', $ruleId, "Rule #{$ruleId}", 'delete', $_SESSION['user_id'] ?? null);
            return t('srv_dialperm.rule_deleted');
        });
    }

    /**
     * Evaluates whether a destination number is permitted for a given dial permission group.
     */
    public static function isDestinationAllowed(int $groupId, string $target): bool
    {
        if ($groupId <= 1 || $target === '') {
            return true;
        }
        $group = self::getGroup($groupId);
        if (!$group || empty($group['is_active'])) {
            return true;
        }
        require_once dirname(__DIR__) . '/sync/SyncPermissions.php';
        $rules = self::getRules($groupId);
        foreach ($rules as $r) {
            $pattern = preg_replace('/[^0-9NXZnxz.\[\]_!*#+-]/', '', trim((string)($r['pattern'] ?? '')));
            if ($pattern === '') {
                continue;
            }
            $isExact = (($r['pattern_type'] ?? 'prefix') === 'exact');
            $regex = '/' . permissionPatternToRegex($pattern, $isExact) . '/';
            if (@preg_match($regex, $target) === 1) {
                return ($r['action'] ?? 'deny') === 'allow';
            }
        }
        return ($group['default_action'] ?? 'allow') === 'allow';
    }
}
