<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Removes orphan fax references left behind when a fax unit (sys_did_mappings) or user
 * (sys_users) was deleted without foreign keys:
 *  - pbx_fax_number_users rows whose unit or user is gone
 *  - sys_did_mappings.assigned_user_id pointers whose user is gone
 *  - pbx_fax_cover_templates rows whose user is gone
 */
final class DeleteOrphanFaxNumberLinks extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_users')) {
            return;
        }
        if ($this->hasTable('pbx_fax_number_users') && $this->hasTable('sys_did_mappings')) {
            $this->execute(
                'DELETE f FROM pbx_fax_number_users f
                   LEFT JOIN sys_did_mappings m ON m.id = f.did_mapping_id
                   LEFT JOIN sys_users u ON u.id = f.user_id
                  WHERE m.id IS NULL OR u.id IS NULL'
            );
        }
        if ($this->hasTable('sys_did_mappings')) {
            $this->execute(
                'UPDATE sys_did_mappings m
                   LEFT JOIN sys_users u ON u.id = m.assigned_user_id
                    SET m.assigned_user_id = NULL
                  WHERE m.assigned_user_id IS NOT NULL AND u.id IS NULL'
            );
        }
        if ($this->hasTable('pbx_fax_cover_templates')) {
            $this->execute(
                'DELETE t FROM pbx_fax_cover_templates t
                   LEFT JOIN sys_users u ON u.id = t.user_id
                  WHERE u.id IS NULL'
            );
        }
    }

    public function down(): void
    {
        // Nothing to restore: the rows and pointers referenced deleted records.
    }
}
