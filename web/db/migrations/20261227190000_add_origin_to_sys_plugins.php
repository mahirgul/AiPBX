<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Where a custom plugin came from: 'catalog' (installed or updated from the community catalog)
 * or 'upload' (a .zip an administrator uploaded). Only 'catalog' plugins follow the catalog by
 * themselves (scheduled update, "Update all"): a catalog entry with the same slug as a private
 * plugin could otherwise replace its code. Existing rows are told apart by their last install
 * entry in the audit log; without one they stay '' and are updated only by an explicit click.
 */
final class AddOriginToSysPlugins extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_plugins')) {
            return;
        }
        $table = $this->table('sys_plugins');
        if (!$table->hasColumn('origin')) {
            $table->addColumn('origin', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'after' => 'source'])
                ->update();
        }
        if (!$this->hasTable('sys_audit_log')) {
            return;
        }
        $this->execute("UPDATE sys_plugins p
            JOIN (SELECT a.entity_id, a.entity_label FROM sys_audit_log a
                  JOIN (SELECT entity_id, MAX(id) AS id FROM sys_audit_log
                        WHERE entity_type = 'plugin' AND action = 'create' AND entity_label LIKE 'Custom plugin %'
                        GROUP BY entity_id) last ON last.id = a.id) l ON l.entity_id = p.slug
            SET p.origin = CASE
                WHEN l.entity_label LIKE 'Custom plugin installed from the catalog:%' THEN 'catalog'
                WHEN l.entity_label LIKE 'Custom plugin uploaded:%' THEN 'upload'
                ELSE '' END
            WHERE p.source = 'custom' AND p.origin = ''");
    }

    public function down(): void
    {
        if (!$this->hasTable('sys_plugins')) {
            return;
        }
        $table = $this->table('sys_plugins');
        if ($table->hasColumn('origin')) {
            $table->removeColumn('origin')->update();
        }
    }
}
