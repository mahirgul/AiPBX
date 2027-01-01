<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Aligns sys_role_permissions with recently consolidated tabbed pages and menu moves:
 *  - pause_reports now hosts Break Reasons CRUD -> grant edit/delete to admin & cc_manager.
 *  - fax_mail_settings now hosts Fax Units & Shared Cover Templates -> grant delete to admin
 *    (and inherit fax_settings.can_delete for roles that had both).
 *  - dynamic_routing moved to PBX Management as its own admin-only module -> ensure admin row.
 *  - Remove dead legacy module_key rows ('assistant', 'ai_assistant', 'ai_apps').
 */
final class FixRolesForConsolidatedPages extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_role_permissions')) {
            return;
        }

        // 1. Break Reasons live inside /pause-reports -> admin and cc_manager need edit/delete.
        $this->execute(
            "UPDATE sys_role_permissions
             SET can_edit = 1, can_delete = 1
             WHERE module_key = 'pause_reports'
               AND role_key IN ('admin', 'cc_manager')
               AND can_access = 1"
        );

        // 2. Fax Units & Shared Cover Templates live inside /fax-mail-settings -> admin needs delete.
        $this->execute(
            "UPDATE sys_role_permissions
             SET can_delete = 1
             WHERE module_key = 'fax_mail_settings'
               AND role_key = 'admin'
               AND can_access = 1"
        );
        $this->execute(
            "UPDATE sys_role_permissions fms
             JOIN sys_role_permissions fs
               ON fs.role_key = fms.role_key AND fs.module_key = 'fax_settings'
             SET fms.can_delete = 1
             WHERE fms.module_key = 'fax_mail_settings'
               AND fms.role_key <> 'read_only_admin'
               AND fms.can_access = 1
               AND fs.can_delete = 1"
        );

        // 3. Dynamic Routing has its own admin-only module key under PBX Management.
        $this->execute(
            "INSERT INTO sys_role_permissions (role_key, module_key, can_view, can_access, can_edit, can_delete)
             SELECT 'admin', 'dynamic_routing', 1, 1, 1, 1
             WHERE NOT EXISTS (
                 SELECT 1 FROM sys_role_permissions WHERE role_key = 'admin' AND module_key = 'dynamic_routing'
             )"
        );

        // 4. Clean up obsolete module keys no longer present in RoleRepository::modulesDefinition().
        $this->execute(
            "DELETE FROM sys_role_permissions WHERE module_key IN ('assistant', 'ai_assistant', 'ai_apps')"
        );
    }

    public function down(): void
    {
        if (!$this->hasTable('sys_role_permissions')) {
            return;
        }
        $this->execute("DELETE FROM sys_role_permissions WHERE module_key = 'dynamic_routing'");
    }
}
