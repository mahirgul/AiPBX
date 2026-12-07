<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddCallScreeningToUsers extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('sys_users');
        if (!$table->hasColumn('call_screening_enabled')) {
            $table->addColumn('call_screening_enabled', 'boolean', [
                'default' => false,
                'null' => false,
                'after' => 'dnd_enabled',
            ])->update();
        }
    }
}
