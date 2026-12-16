<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddUserUiPrefs extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('users')) {
            return;
        }
        $table = $this->table('users');
        if (!$table->hasColumn('ui_prefs')) {
            $table->addColumn('ui_prefs', 'text', [
                'null'    => true,
                'default' => null,
                'comment' => 'Per-user JSON override for portal theme, icon style, menu display, avatar mode, and slot layout',
            ])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('users')) {
            return;
        }
        $table = $this->table('users');
        if ($table->hasColumn('ui_prefs')) {
            $table->removeColumn('ui_prefs')->update();
        }
    }
}
