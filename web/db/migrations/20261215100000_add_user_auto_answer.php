<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds per-user WebRTC auto-answer settings (off / audio / video + optional
 * comma-separated caller allowlist) to sys_users (#205).
 */
final class AddUserAutoAnswer extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('sys_users')) {
            return;
        }
        $table = $this->table('sys_users');
        $changed = false;
        if (!$table->hasColumn('auto_answer_mode')) {
            $table->addColumn('auto_answer_mode', 'string', [
                'limit' => 16,
                'null' => false,
                'default' => 'off',
                'after' => 'call_screening_enabled',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('auto_answer_allowed')) {
            $table->addColumn('auto_answer_allowed', 'string', [
                'limit' => 255,
                'null' => false,
                'default' => '',
                'after' => 'auto_answer_mode',
            ]);
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('sys_users')) {
            return;
        }
        $table = $this->table('sys_users');
        $changed = false;
        if ($table->hasColumn('auto_answer_allowed')) {
            $table->removeColumn('auto_answer_allowed');
            $changed = true;
        }
        if ($table->hasColumn('auto_answer_mode')) {
            $table->removeColumn('auto_answer_mode');
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }
}
