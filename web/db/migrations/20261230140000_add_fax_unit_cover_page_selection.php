<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Enables organization-wide shared fax cover templates (pbx_fax_cover_templates.user_id IS NULL)
 * and per-fax-unit cover page selection (fax_cover_mode + fax_cover_template_id on
 * sys_did_mappings and sys_users).
 */
final class AddFaxUnitCoverPageSelection extends AbstractMigration
{
    private function hasConstraint(string $table, string $name): bool
    {
        $row = $this->fetchRow(
            "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND TABLE_NAME = '{$table}'
               AND CONSTRAINT_NAME = '{$name}'
             LIMIT 1"
        );
        return !empty($row);
    }

    public function up(): void
    {
        // 1. Allow organization-wide shared cover templates with user_id = NULL while keeping
        //    ON DELETE CASCADE for personal user templates.
        if ($this->hasTable('pbx_fax_cover_templates') && $this->table('pbx_fax_cover_templates')->hasColumn('user_id')) {
            $hadFk = $this->hasConstraint('pbx_fax_cover_templates', 'fk_fax_cover_user');
            if ($hadFk) {
                $this->execute('ALTER TABLE `pbx_fax_cover_templates` DROP FOREIGN KEY `fk_fax_cover_user`');
            }
            $this->execute('ALTER TABLE `pbx_fax_cover_templates` MODIFY COLUMN `user_id` INT NULL DEFAULT NULL');
            if ($this->hasTable('sys_users')) {
                $this->execute(
                    'ALTER TABLE `pbx_fax_cover_templates` ADD CONSTRAINT `fk_fax_cover_user`
                     FOREIGN KEY (`user_id`) REFERENCES `sys_users` (`id`) ON DELETE CASCADE'
                );
            }
        }

        // 2. Per-unit cover page policy on sys_did_mappings and sys_users.
        foreach (['sys_did_mappings', 'sys_users'] as $tbl) {
            if (!$this->hasTable($tbl)) {
                continue;
            }
            $table = $this->table($tbl);
            if (!$table->hasColumn('fax_cover_mode')) {
                $table->addColumn('fax_cover_mode', 'string', [
                    'limit' => 16,
                    'null' => false,
                    'default' => 'inherit',
                ])->update();
            }
            if (!$table->hasColumn('fax_cover_template_id')) {
                $table->addColumn('fax_cover_template_id', 'integer', [
                    'null' => true,
                    'default' => null,
                ])->update();
            }
        }
    }

    public function down(): void
    {
        foreach (['sys_users', 'sys_did_mappings'] as $tbl) {
            if (!$this->hasTable($tbl)) {
                continue;
            }
            $table = $this->table($tbl);
            if ($table->hasColumn('fax_cover_template_id')) {
                $table->removeColumn('fax_cover_template_id')->update();
            }
            if ($table->hasColumn('fax_cover_mode')) {
                $table->removeColumn('fax_cover_mode')->update();
            }
        }

        if ($this->hasTable('pbx_fax_cover_templates') && $this->table('pbx_fax_cover_templates')->hasColumn('user_id')) {
            // Preserve shared templates on rollback by reassigning them to an existing admin/user
            // instead of deleting them (only delete if sys_users has no rows to satisfy the FK).
            $owner = $this->hasTable('sys_users')
                ? ($this->fetchRow("SELECT id FROM sys_users WHERE role = 'admin' ORDER BY is_active DESC, id ASC LIMIT 1")
                    ?: $this->fetchRow('SELECT id FROM sys_users ORDER BY id ASC LIMIT 1'))
                : false;
            if (!empty($owner['id'])) {
                $ownerId = (int) $owner['id'];
                $this->execute("UPDATE `pbx_fax_cover_templates` SET `user_id` = {$ownerId} WHERE `user_id` IS NULL");
            } else {
                $this->execute('DELETE FROM `pbx_fax_cover_templates` WHERE `user_id` IS NULL');
            }
            if ($this->hasConstraint('pbx_fax_cover_templates', 'fk_fax_cover_user')) {
                $this->execute('ALTER TABLE `pbx_fax_cover_templates` DROP FOREIGN KEY `fk_fax_cover_user`');
            }
            $this->execute('ALTER TABLE `pbx_fax_cover_templates` MODIFY COLUMN `user_id` INT NOT NULL');
            if ($this->hasTable('sys_users')) {
                $this->execute(
                    'ALTER TABLE `pbx_fax_cover_templates` ADD CONSTRAINT `fk_fax_cover_user`
                     FOREIGN KEY (`user_id`) REFERENCES `sys_users` (`id`) ON DELETE CASCADE'
                );
            }
        }
    }
}
