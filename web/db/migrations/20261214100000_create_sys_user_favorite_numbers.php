<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Per-user external favorite numbers (phonebook or ad-hoc speed dial) for Contacts & Agent Favourites.
 */
final class CreateSysUserFavoriteNumbers extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('sys_user_favorite_numbers')) {
            return;
        }
        $this->table('sys_user_favorite_numbers')
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('number', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('label', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['user_id', 'number'], ['unique' => true, 'name' => 'uq_user_fav_number'])
            ->addForeignKey('user_id', 'sys_users', 'id', ['delete' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('sys_user_favorite_numbers')) {
            $this->table('sys_user_favorite_numbers')->drop()->save();
        }
    }
}
