<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/DialPermissionService.php';
require_once dirname(__DIR__, 2) . '/src/services/NightGuardService.php';
require_once dirname(__DIR__, 2) . '/src/services/ExtensionService.php';
require_once dirname(__DIR__, 2) . '/src/services/ExtensionImportExportService.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxSettingsService.php';

/**
 * RBAC enforcement for calling permission group assignment on extensions,
 * CSV imports, and fax units.
 *
 * A custom role with edit access to `extensions` (or `fax_settings`) but
 * without edit access to `dial_permissions` must NOT be able to assign or
 * escalate `permission_group_id` (e.g., to unrestricted group 1). Existing
 * records preserve their stored group, while new records receive the
 * administrator-configured default group.
 */
final class ExtensionDialPermissionRbacTest extends TestCase
{
    use \ResetsSuperglobals;

    private const ROLE_EXT_ONLY = 'zz_ext_only_role';
    private const ROLE_EXT_AND_PERM = 'zz_ext_and_perm_role';
    private const ROLE_FAX_ONLY = 'zz_fax_only_role';
    private const ROLE_PRIV_MGR = 'zz_priv_mgr_role';
    private const EXTS = ['7491', '7492', '7493', '7494', '7495', '7496'];
    private const FAX_NUMS = ['88911', '88912'];
    private const CSRF = 'test-dial-perm-rbac-csrf';

    private PDO $db;
    private string $prevDefaultGroup = '1';
    private int $restrictedGroupA = 0;
    private int $restrictedGroupB = 0;

    protected function setUp(): void
    {
        if (DB_NAME !== 'asterisk_test') {
            $this->fail('tests must run only on asterisk_test');
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $this->db = getDB();
        $this->prevDefaultGroup = (string) getSystemSetting(DialPermissionService::DEFAULT_GROUP_SETTING, '1');
        $this->cleanUp();

        $_SESSION = ['csrf_token' => self::CSRF];

        // Create two restricted calling permission groups
        $this->db->prepare("INSERT INTO pbx_permission_groups (group_name, description, default_action, is_active) VALUES (?, 'Restricted A', 'deny', 1)")
            ->execute(['zzRbacRestrictedA']);
        $this->restrictedGroupA = (int) $this->db->lastInsertId();

        $this->db->prepare("INSERT INTO pbx_permission_groups (group_name, description, default_action, is_active) VALUES (?, 'Restricted B', 'deny', 1)")
            ->execute(['zzRbacRestrictedB']);
        $this->restrictedGroupB = (int) $this->db->lastInsertId();

        // Seed custom roles in sys_role_permissions
        $stmt = $this->db->prepare(
            'INSERT INTO sys_role_permissions (role_key, module_key, can_view, can_access, can_edit, can_delete)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        // Extensions-only editor (no dial_permissions access)
        $stmt->execute([self::ROLE_EXT_ONLY, 'extensions', 1, 1, 1, 1]);
        $stmt->execute([self::ROLE_EXT_ONLY, 'dial_permissions', 0, 0, 0, 0]);
        // Extensions + Dial Permissions editor
        $stmt->execute([self::ROLE_EXT_AND_PERM, 'extensions', 1, 1, 1, 1]);
        $stmt->execute([self::ROLE_EXT_AND_PERM, 'dial_permissions', 1, 1, 1, 0]);
        // Fax-settings-only editor (no dial_permissions access)
        $stmt->execute([self::ROLE_FAX_ONLY, 'fax_settings', 1, 1, 1, 1]);
        $stmt->execute([self::ROLE_FAX_ONLY, 'dial_permissions', 0, 0, 0, 0]);

        getRolePermissionsMap(null, true);
    }

    protected function tearDown(): void
    {
        setSystemSetting(DialPermissionService::DEFAULT_GROUP_SETTING, $this->prevDefaultGroup);
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        $extList = "'" . implode("','", self::EXTS) . "'";
        $faxList = "'" . implode("','", self::FAX_NUMS) . "'";
        $roleList = "'" . implode("','", [self::ROLE_EXT_ONLY, self::ROLE_EXT_AND_PERM, self::ROLE_FAX_ONLY, self::ROLE_PRIV_MGR]) . "'";

        $this->db->exec("DELETE f FROM pbx_fax_number_users f JOIN sys_users u ON u.id = f.user_id WHERE u.username LIKE 'zzrbacfax%'");
        $this->db->exec("DELETE FROM sys_did_mappings WHERE did_extension IN ({$faxList})");
        $this->db->exec("DELETE FROM sys_users WHERE extension IN ({$extList}) OR username LIKE 'zzrbacfax%' OR username LIKE 'zzrbacadmin%'");
        $this->db->exec("DELETE FROM sip WHERE id IN ({$extList})");
        $this->db->exec("DELETE FROM pbx_permission_groups WHERE group_name IN ('zzRbacRestrictedA', 'zzRbacRestrictedB', 'zzRbacInactive', 'zzRbacSvcGroup')");
        $this->db->exec("DELETE FROM sys_role_permissions WHERE role_key IN ({$roleList})");
        $this->db->exec("DELETE FROM sys_roles WHERE role_key IN ({$roleList})");
        getRolePermissionsMap(null, true);
    }

    private function actAs(string $role, int $userId = 9001): void
    {
        $_SESSION['csrf_token'] = self::CSRF;
        $_SESSION['user_id'] = $userId;
        $_SESSION['user_role'] = $role;
        $_SESSION['user_roles'] = [$role];
        getRolePermissionsMap(null, true);
    }

    private function extPayload(string $ext, array $extra = []): array
    {
        return array_merge([
            'csrf_token' => self::CSRF,
            'extension' => $ext,
            'full_name' => 'RBAC Ext ' . $ext,
            'extension_type' => 'sip',
            'sip_password' => 'StrongPass!' . $ext,
            'is_active' => '1',
        ], $extra);
    }

    public function testExtensionsOnlyRoleCannotEscalateExistingOrNewExtension(): void
    {
        // Admin configures restrictedGroupA as default and creates extension 7491 in restrictedGroupB
        $this->actAs('admin', 1);
        $defRes = DialPermissionService::saveDefaultGroup($this->restrictedGroupA, self::CSRF);
        $this->assertTrue($defRes['success'] ?? false, $defRes['error'] ?? '');
        $this->assertSame($this->restrictedGroupA, DialPermissionService::defaultGroupId());

        $createAdmin = ExtensionService::saveExtension($this->extPayload('7491', [
            'permission_group_id' => (string) $this->restrictedGroupB,
        ]));
        $this->assertTrue($createAdmin['success'] ?? false, $createAdmin['error'] ?? '');
        $userId = (int) DBHelper::fetchColumn("SELECT id FROM sys_users WHERE extension = '7491'");
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));

        // Switch to custom role with extensions=edit but NO dial_permissions=edit
        $this->actAs(self::ROLE_EXT_ONLY, 9002);
        $this->assertFalse(DialPermissionService::canAssignPermissionGroup());

        // 1. Attempting to escalate existing extension 7491 to unrestricted group 1 must preserve group B
        $tamperEdit = ExtensionService::saveExtension($this->extPayload('7491', [
            'user_id' => $userId,
            'full_name' => 'Renamed By IT',
            'permission_group_id' => '1',
        ]));
        $this->assertTrue($tamperEdit['success'] ?? false, $tamperEdit['error'] ?? '');
        $this->assertSame(
            $this->restrictedGroupB,
            (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]),
            'Extensions-only role must not be able to escalate an existing extension to group 1'
        );

        // 2. Omitting permission_group_id on existing extension must also preserve group B
        $omitEdit = ExtensionService::saveExtension($this->extPayload('7491', [
            'user_id' => $userId,
            'full_name' => 'Renamed Again',
        ]));
        $this->assertTrue($omitEdit['success'] ?? false, $omitEdit['error'] ?? '');
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));

        // 3. Creating a new extension while submitting permission_group_id=1 must land in admin default group A
        $tamperCreate = ExtensionService::saveExtension($this->extPayload('7492', [
            'permission_group_id' => '1',
        ]));
        $this->assertTrue($tamperCreate['success'] ?? false, $tamperCreate['error'] ?? '');
        $this->assertSame(
            $this->restrictedGroupA,
            (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7492'"),
            'New extension created by extensions-only role must use admin default group even if group 1 is submitted'
        );

        // 4. Creating a new extension while omitting permission_group_id must land in admin default group A
        $omitCreate = ExtensionService::saveExtension($this->extPayload('7493'));
        $this->assertTrue($omitCreate['success'] ?? false, $omitCreate['error'] ?? '');
        $this->assertSame(
            $this->restrictedGroupA,
            (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7493'")
        );

        // 5. Extensions-only role cannot change the default group setting
        $deniedDefault = DialPermissionService::saveDefaultGroup(1, self::CSRF);
        $this->assertFalse($deniedDefault['success'] ?? true);
        $this->assertSame($this->restrictedGroupA, DialPermissionService::defaultGroupId());
    }

    public function testRoleWithDialPermissionsEditCanAssignGroupsAndInvalidGroupIsRefused(): void
    {
        $this->actAs('admin', 1);
        DialPermissionService::saveDefaultGroup($this->restrictedGroupA, self::CSRF);

        $this->actAs(self::ROLE_EXT_AND_PERM, 9003);
        $this->assertTrue(DialPermissionService::canAssignPermissionGroup());

        // Omitting permission_group_id on create applies admin default group A (not hardcoded 1)
        $resNew = ExtensionService::saveExtension($this->extPayload('7494'));
        $this->assertTrue($resNew['success'] ?? false, $resNew['error'] ?? '');
        $userId = (int) DBHelper::fetchColumn("SELECT id FROM sys_users WHERE extension = '7494'");
        $this->assertSame($this->restrictedGroupA, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));

        // Authorized role can move extension to group B and back to group 1
        $resMoveB = ExtensionService::saveExtension($this->extPayload('7494', [
            'user_id' => $userId,
            'permission_group_id' => (string) $this->restrictedGroupB,
        ]));
        $this->assertTrue($resMoveB['success'] ?? false, $resMoveB['error'] ?? '');
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));

        // Omitting permission_group_id on update preserves group B
        $resOmitUpd = ExtensionService::saveExtension($this->extPayload('7494', [
            'user_id' => $userId,
            'full_name' => 'Preserved Update',
        ]));
        $this->assertTrue($resOmitUpd['success'] ?? false, $resOmitUpd['error'] ?? '');
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));

        // Non-existent group ID must be rejected cleanly
        $resInvalid = ExtensionService::saveExtension($this->extPayload('7494', [
            'user_id' => $userId,
            'permission_group_id' => '999999',
        ]));
        $this->assertFalse($resInvalid['success'] ?? true, 'Invalid permission_group_id must be rejected');
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));

        // Explicitly setting group 1 works when authorized
        $resMove1 = ExtensionService::saveExtension($this->extPayload('7494', [
            'user_id' => $userId,
            'permission_group_id' => '1',
        ]));
        $this->assertTrue($resMove1['success'] ?? false, $resMove1['error'] ?? '');
        $this->assertSame(1, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$userId]));
    }

    public function testCsvImportEnforcesDialPermissionRbac(): void
    {
        $this->actAs('admin', 1);
        DialPermissionService::saveDefaultGroup($this->restrictedGroupA, self::CSRF);
        ExtensionService::saveExtension($this->extPayload('7491', [
            'permission_group_id' => (string) $this->restrictedGroupB,
        ]));

        // Switch to extensions-only role
        $this->actAs(self::ROLE_EXT_ONLY, 9004);

        // 1. Trying to change existing extension 7491 to group 1 in CSV must produce a validation error
        $checkedEscalate = ExtensionImportExportService::validate([
            2 => [
                'extension' => '7491',
                'full_name' => 'CSV Escalate',
                'permission_group' => '1',
            ],
        ], true);
        $this->assertNotEmpty($checkedEscalate[2]['errors'], 'Changing permission_group via CSV must be rejected without dial_permissions edit');
        $this->assertContains(t('srv_ext_import.e_perm_group_denied'), $checkedEscalate[2]['errors']);

        // 2. Re-importing existing extension 7491 with its unchanged group (or empty column) must succeed
        $checkedSame = ExtensionImportExportService::validate([
            2 => [
                'extension' => '7491',
                'full_name' => 'CSV Keep Same',
                'permission_group' => 'zzRbacRestrictedB',
            ],
            3 => [
                'extension' => '7495',
                'full_name' => 'CSV New Default',
                'permission_group' => '',
            ],
        ], true);
        $this->assertSame([], $checkedSame[2]['errors'], json_encode($checkedSame[2]['errors']));
        $this->assertSame([], $checkedSame[3]['errors'], json_encode($checkedSame[3]['errors']));
        $this->assertSame($this->restrictedGroupB, $checkedSame[2]['row']['permission_group_id']);
        $this->assertSame($this->restrictedGroupA, $checkedSame[3]['row']['permission_group_id']);

        // 3. Trying to create a new extension with explicit group 1 when default is restrictedGroupA must be rejected
        $checkedNewEscalate = ExtensionImportExportService::validate([
            2 => [
                'extension' => '7495',
                'full_name' => 'CSV New Escalate',
                'permission_group' => '1',
            ],
        ], false);
        $this->assertContains(t('srv_ext_import.e_perm_group_denied'), $checkedNewEscalate[2]['errors']);

        // 4. Even if import() is invoked directly with tampered permission_group_id=1, ExtensionService enforces RBAC
        $importRes = ExtensionImportExportService::import([
            2 => [
                'extension' => '7491',
                'full_name' => 'Direct Import Tamper',
                'extension_type' => 'sip',
                'permission_group_id' => 1,
            ],
            3 => [
                'extension' => '7495',
                'full_name' => 'Direct Import New',
                'extension_type' => 'sip',
                'permission_group_id' => 1,
            ],
        ], true, self::CSRF);
        $this->assertSame(1, $importRes['updated']);
        $this->assertSame(1, $importRes['created']);
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7491'"));
        $this->assertSame($this->restrictedGroupA, (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7495'"));
    }

    public function testFaxUnitSaveEnforcesDialPermissionRbac(): void
    {
        $this->actAs('admin', 1);
        DialPermissionService::saveDefaultGroup($this->restrictedGroupA, self::CSRF);

        // Admin creates a fax account assigned to restrictedGroupB
        $createRes = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'department_name' => 'RBAC Fax 1',
            'did_extension' => '88911',
            'create_login' => 1,
            'username' => 'zzrbacfax1',
            'permission_group_id' => (string) $this->restrictedGroupB,
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($createRes['success'] ?? false, $createRes['error'] ?? '');
        $faxUserId = (int) DBHelper::fetchColumn("SELECT id FROM sys_users WHERE username = 'zzrbacfax1'");
        $this->assertSame($this->restrictedGroupB, (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$faxUserId]));

        // Switch to fax-settings-only role (no dial_permissions edit)
        $this->actAs(self::ROLE_FAX_ONLY, 9005);

        // 1. Editing existing fax account with permission_group_id=0 or 1 must preserve restrictedGroupB
        $tamperFax = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'did_id' => 'u' . $faxUserId,
            'department_name' => 'RBAC Fax 1 Renamed',
            'did_extension' => '88911',
            'username' => 'zzrbacfax1',
            'permission_group_id' => '0',
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($tamperFax['success'] ?? false, $tamperFax['error'] ?? '');
        $this->assertSame(
            $this->restrictedGroupB,
            (int) DBHelper::fetchColumn('SELECT permission_group_id FROM sys_users WHERE id = ?', [$faxUserId]),
            'Fax-only role must not be able to clear or escalate an existing fax unit permission group'
        );

        // 2. Creating a new fax account while submitting permission_group_id=1 must receive admin default group A
        $newFax = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'department_name' => 'RBAC Fax 2',
            'did_extension' => '88912',
            'create_login' => 1,
            'username' => 'zzrbacfax2',
            'permission_group_id' => '1',
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($newFax['success'] ?? false, $newFax['error'] ?? '');
        $this->assertSame(
            $this->restrictedGroupA,
            (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE username = 'zzrbacfax2'"),
            'New fax account created by fax-only role must receive admin default group'
        );
    }

    public function testDeletingDefaultOrNonDefaultGroupReassignsSafely(): void
    {
        $this->actAs('admin', 1);
        DialPermissionService::saveDefaultGroup($this->restrictedGroupA, self::CSRF);

        // Extension 7491 in group B (non-default); Extension 7492 in group A (default)
        ExtensionService::saveExtension($this->extPayload('7491', ['permission_group_id' => (string) $this->restrictedGroupB]));
        ExtensionService::saveExtension($this->extPayload('7492', ['permission_group_id' => (string) $this->restrictedGroupA]));

        // Deleting non-default group B must reassign 7491 to active default group A (NOT unrestricted 1)
        $delB = DialPermissionService::deleteGroup($this->restrictedGroupB, self::CSRF);
        $this->assertTrue($delB['success'] ?? false, $delB['error'] ?? '');
        $this->assertSame($this->restrictedGroupA, DialPermissionService::defaultGroupId());
        $this->assertSame($this->restrictedGroupA, (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7491'"));

        // Deleting the active default group A must reset default back to 1 and reassign its extensions to 1
        $delA = DialPermissionService::deleteGroup($this->restrictedGroupA, self::CSRF);
        $this->assertTrue($delA['success'] ?? false, $delA['error'] ?? '');
        $this->assertSame(1, DialPermissionService::defaultGroupId());
        $this->assertSame(1, (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7491'"));
        $this->assertSame(1, (int) DBHelper::fetchColumn("SELECT permission_group_id FROM sys_users WHERE extension = '7492'"));
    }

    public function testFaxOnlyRoleCannotEscalateToCustomFaxRole(): void
    {
        // Create a privileged custom role that also has fax_inbox access
        $this->db->prepare("INSERT INTO sys_roles (role_key, role_name, is_system) VALUES (?, 'Privileged PBX Manager', 0)")
            ->execute([self::ROLE_PRIV_MGR]);
        $stmt = $this->db->prepare(
            'INSERT INTO sys_role_permissions (role_key, module_key, can_view, can_access, can_edit, can_delete)
             VALUES (?, ?, 1, 1, 1, 1)'
        );
        $stmt->execute([self::ROLE_PRIV_MGR, 'fax_inbox']);
        $stmt->execute([self::ROLE_PRIV_MGR, 'trunks']);
        getRolePermissionsMap(null, true);

        $this->assertContains(self::ROLE_PRIV_MGR, array_column(FaxSettingsService::faxRoles(), 'role_key'));

        // Non-admin fax_settings editor tries to mint a fax login with the privileged role
        $this->actAs(self::ROLE_FAX_ONLY, 9010);
        $resNew = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'department_name' => 'Escalate Fax',
            'did_extension' => '88911',
            'create_login' => 1,
            'username' => 'zzrbacfaxesc',
            'password' => 'StrongFaxPass123!',
            'role' => self::ROLE_PRIV_MGR,
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($resNew['success'] ?? false, $resNew['error'] ?? '');
        $faxUserId = (int) DBHelper::fetchColumn("SELECT id FROM sys_users WHERE username = 'zzrbacfaxesc'");
        $this->assertSame(
            'fax_user',
            (string) DBHelper::fetchColumn('SELECT role FROM sys_users WHERE id = ?', [$faxUserId]),
            'Non-admin fax_settings editor must not assign arbitrary custom roles to a new fax login'
        );

        // Editing the existing fax login must also refuse switching to the privileged role
        $resEdit = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'did_id' => 'u' . $faxUserId,
            'department_name' => 'Escalate Fax Updated',
            'did_extension' => '88911',
            'username' => 'zzrbacfaxesc',
            'role' => self::ROLE_PRIV_MGR,
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($resEdit['success'] ?? false, $resEdit['error'] ?? '');
        $this->assertSame('fax_user', (string) DBHelper::fetchColumn('SELECT role FROM sys_users WHERE id = ?', [$faxUserId]));

        // Admin CAN assign the custom role
        $this->actAs('admin', 1);
        $resAdmin = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'did_id' => 'u' . $faxUserId,
            'department_name' => 'Admin Assigned Fax',
            'did_extension' => '88911',
            'username' => 'zzrbacfaxesc',
            'role' => self::ROLE_PRIV_MGR,
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($resAdmin['success'] ?? false, $resAdmin['error'] ?? '');
        $this->assertSame(self::ROLE_PRIV_MGR, (string) DBHelper::fetchColumn('SELECT role FROM sys_users WHERE id = ?', [$faxUserId]));
    }

    public function testNonAdminCannotMutateToggleRemoveOrImportAdminExtension(): void
    {
        // Seed two active admin accounts (one with extension 7496) so last-admin guard alone would not block
        $this->db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, sip_password, is_active)
             VALUES ('zzrbacadmin1', 'x', 'Admin Target', 'admin', '7496', 'sip', 'AdminSipPass99', 1)"
        )->execute();
        $adminTargetId = (int) $this->db->lastInsertId();
        $this->db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, role, is_active)
             VALUES ('zzrbacadmin2', 'x', 'Admin Backup', 'admin', 1)"
        )->execute();

        $this->actAs(self::ROLE_EXT_ONLY, 9011);

        // 1. saveExtension on admin account must fail
        $resSave = ExtensionService::saveExtension($this->extPayload('7496', [
            'user_id' => $adminTargetId,
            'sip_password' => 'HijackedPass123',
            'is_active' => '0',
        ]));
        $this->assertFalse($resSave['success'] ?? true, 'Non-admin must not mutate an admin account extension');
        $this->assertSame('AdminSipPass99', (string) DBHelper::fetchColumn('SELECT sip_password FROM sys_users WHERE id = ?', [$adminTargetId]));
        $this->assertSame(1, (int) DBHelper::fetchColumn('SELECT is_active FROM sys_users WHERE id = ?', [$adminTargetId]));

        // 2. removeExtension on admin account must fail
        $resRemove = ExtensionService::removeExtension($adminTargetId, self::CSRF);
        $this->assertFalse($resRemove['success'] ?? true, 'Non-admin must not remove an admin account extension');
        $this->assertSame('7496', (string) DBHelper::fetchColumn('SELECT extension FROM sys_users WHERE id = ?', [$adminTargetId]));

        // 3. PBXHelper::toggleStatus('sys_users', $adminTargetId) must fail
        $resToggle = PBXHelper::toggleStatus('sys_users', $adminTargetId, self::CSRF);
        $this->assertFalse($resToggle['success'] ?? true, 'Non-admin must not deactivate an admin account via toggleStatus');
        $this->assertSame(1, (int) DBHelper::fetchColumn('SELECT is_active FROM sys_users WHERE id = ?', [$adminTargetId]));

        // 4. CSV import validate() targeting admin extension must fail
        $checked = ExtensionImportExportService::validate([
            2 => [
                'extension' => '7496',
                'full_name' => 'CSV Admin Hijack',
            ],
        ], true);
        $this->assertContains(t('srv_ext.err_admin_target'), $checked[2]['errors']);
    }

    public function testOutboundGroupRequiresOutboundRoutesEdit(): void
    {
        $this->actAs('admin', 1);
        $createExt = ExtensionService::saveExtension($this->extPayload('7491', ['outbound_group' => '3']));
        $this->assertTrue($createExt['success'] ?? false, $createExt['error'] ?? '');
        $extId = (int) DBHelper::fetchColumn("SELECT id FROM sys_users WHERE extension = '7491'");
        $this->assertSame(3, (int) DBHelper::fetchColumn('SELECT outbound_group FROM sys_users WHERE id = ?', [$extId]));

        $createFax = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'department_name' => 'OB Fax 1',
            'did_extension' => '88911',
            'create_login' => 1,
            'username' => 'zzrbacfaxob1',
            'outbound_group' => '4',
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($createFax['success'] ?? false, $createFax['error'] ?? '');
        $faxId = (int) DBHelper::fetchColumn("SELECT id FROM sys_users WHERE username = 'zzrbacfaxob1'");
        $this->assertSame(4, (int) DBHelper::fetchColumn('SELECT outbound_group FROM sys_users WHERE id = ?', [$faxId]));

        // Extensions-only role (no outbound_routes edit) cannot change existing outbound_group or set non-1 on create
        $this->actAs(self::ROLE_EXT_ONLY, 9012);
        $tamperExt = ExtensionService::saveExtension($this->extPayload('7491', [
            'user_id' => $extId,
            'outbound_group' => '1',
        ]));
        $this->assertTrue($tamperExt['success'] ?? false, $tamperExt['error'] ?? '');
        $this->assertSame(3, (int) DBHelper::fetchColumn('SELECT outbound_group FROM sys_users WHERE id = ?', [$extId]));

        $newExt = ExtensionService::saveExtension($this->extPayload('7492', ['outbound_group' => '5']));
        $this->assertTrue($newExt['success'] ?? false, $newExt['error'] ?? '');
        $this->assertSame(1, (int) DBHelper::fetchColumn("SELECT outbound_group FROM sys_users WHERE extension = '7492'"));

        // CSV validate rejects outbound_group change but allows unchanged value
        $csvBad = ExtensionImportExportService::validate([
            2 => ['extension' => '7491', 'full_name' => 'CSV OB Escalate', 'outbound_group' => '1'],
        ], true);
        $this->assertContains(t('srv_ext_import.e_outbound_group_denied'), $csvBad[2]['errors']);
        $csvOk = ExtensionImportExportService::validate([
            2 => ['extension' => '7491', 'full_name' => 'CSV OB Same', 'outbound_group' => '3'],
        ], true);
        $this->assertSame([], $csvOk[2]['errors'], json_encode($csvOk[2]['errors']));

        // Fax-only role (no outbound_routes edit) preserves existing outbound_group and gets 1 on create
        $this->actAs(self::ROLE_FAX_ONLY, 9013);
        $tamperFax = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'did_id' => 'u' . $faxId,
            'department_name' => 'OB Fax 1 Edit',
            'did_extension' => '88911',
            'username' => 'zzrbacfaxob1',
            'outbound_group' => '1',
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($tamperFax['success'] ?? false, $tamperFax['error'] ?? '');
        $this->assertSame(4, (int) DBHelper::fetchColumn('SELECT outbound_group FROM sys_users WHERE id = ?', [$faxId]));

        $newFax = FaxSettingsService::saveAccount([
            'csrf_token' => self::CSRF,
            'department_name' => 'OB Fax 2',
            'did_extension' => '88912',
            'create_login' => 1,
            'username' => 'zzrbacfaxob2',
            'outbound_group' => '6',
            'is_active' => 1,
            'fax_mail' => 1,
        ]);
        $this->assertTrue($newFax['success'] ?? false, $newFax['error'] ?? '');
        $this->assertSame(1, (int) DBHelper::fetchColumn("SELECT outbound_group FROM sys_users WHERE username = 'zzrbacfaxob2'"));

        // Admin omitting outbound_group on update preserves 3; explicit 7 updates to 7
        $this->actAs('admin', 1);
        ExtensionService::saveExtension($this->extPayload('7491', ['user_id' => $extId]));
        $this->assertSame(3, (int) DBHelper::fetchColumn('SELECT outbound_group FROM sys_users WHERE id = ?', [$extId]));
        ExtensionService::saveExtension($this->extPayload('7491', ['user_id' => $extId, 'outbound_group' => '7']));
        $this->assertSame(7, (int) DBHelper::fetchColumn('SELECT outbound_group FROM sys_users WHERE id = ?', [$extId]));
    }

    public function testInactiveDefaultGroupRejectedAndServiceLevelRbacEnforced(): void
    {
        $this->actAs('admin', 1);
        $this->db->prepare("INSERT INTO pbx_permission_groups (group_name, description, default_action, is_active) VALUES ('zzRbacInactive', 'Disabled', 'deny', 0)")
            ->execute();
        $inactiveId = (int) $this->db->lastInsertId();

        // 1. Inactive group cannot be chosen as default
        $resInactive = DialPermissionService::saveDefaultGroup($inactiveId, self::CSRF);
        $this->assertFalse($resInactive['success'] ?? true, 'Inactive group must not be set as default');
        $this->assertSame(1, DialPermissionService::defaultGroupId());

        // 2. Active default group cannot be disabled while set as default
        $this->assertTrue(DialPermissionService::saveDefaultGroup($this->restrictedGroupA, self::CSRF)['success'] ?? false);
        $resDisableDef = DialPermissionService::saveGroup([
            'csrf_token' => self::CSRF,
            'id' => $this->restrictedGroupA,
            'group_name' => 'zzRbacRestrictedA',
            'default_action' => 'deny',
            'is_active' => 0,
        ]);
        $this->assertFalse($resDisableDef['success'] ?? true, 'Active default group must not be disabled before changing default');

        // 3. Role without dial_permissions edit/delete is refused at service layer
        $this->actAs(self::ROLE_EXT_ONLY, 9014);
        $this->assertFalse(DialPermissionService::saveGroup([
            'csrf_token' => self::CSRF,
            'group_name' => 'zzRbacSvcGroup',
            'default_action' => 'allow',
        ])['success'] ?? true);
        $this->assertFalse(DialPermissionService::deleteGroup($this->restrictedGroupB, self::CSRF)['success'] ?? true);
        $this->assertFalse(DialPermissionService::saveRule([
            'csrf_token' => self::CSRF,
            'group_id' => $this->restrictedGroupB,
            'pattern' => '00',
            'action' => 'deny',
        ])['success'] ?? true);
        $this->assertFalse(NightGuardService::save([
            'csrf_token' => self::CSRF,
            'night_guard_enabled' => '0',
        ])['success'] ?? true);

        // 4. Role with dial_permissions edit=1, delete=0 can save but cannot delete
        $this->actAs(self::ROLE_EXT_AND_PERM, 9015);
        $this->assertFalse(DialPermissionService::deleteGroup($this->restrictedGroupB, self::CSRF)['success'] ?? true);
    }
}
