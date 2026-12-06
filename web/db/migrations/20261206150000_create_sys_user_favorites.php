<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Per-user favorite extensions for the live Contacts / BLF status page.
 */
final class CreateSysUserFavorites extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sys_user_favorites')
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('target_user_id', 'integer', ['null' => false])
            ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['user_id', 'target_user_id'], ['unique' => true, 'name' => 'uq_user_target'])
            ->addForeignKey('user_id', 'sys_users', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('target_user_id', 'sys_users', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
