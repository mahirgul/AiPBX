<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Removes links between fax numbers and people (pbx_fax_number_users) whose fax unit
 * (sys_did_mappings) or user (sys_users) is gone. Deleting a fax unit, or a user linked to
 * one, left them behind: the table has no foreign keys. A unit whose only person was deleted
 * then kept counting a user that no longer exists.
 */
final class DeleteOrphanFaxNumberLinks extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_fax_number_users') || !$this->hasTable('sys_did_mappings') || !$this->hasTable('sys_users')) {
            return;
        }
        $this->execute(
            'DELETE f FROM pbx_fax_number_users f
               LEFT JOIN sys_did_mappings m ON m.id = f.did_mapping_id
               LEFT JOIN sys_users u ON u.id = f.user_id
              WHERE m.id IS NULL OR u.id IS NULL'
        );
    }

    public function down(): void
    {
        // Nothing to restore: the rows pointed at nothing.
    }
}
