<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds optional office-hours schedule (pbx_time_groups) and offline message
 * fields to pbx_web_widgets so visitors outside working hours see a clear notice.
 */
final class AddWebWidgetOfficeHours extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_web_widgets')) {
            return;
        }
        $table = $this->table('pbx_web_widgets');
        $changed = false;
        if (!$table->hasColumn('time_group_id')) {
            $table->addColumn('time_group_id', 'integer', [
                'null' => true,
                'default' => null,
                'after' => 'ask_name',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('offline_message')) {
            $table->addColumn('offline_message', 'string', [
                'limit' => 255,
                'null' => false,
                'default' => '',
                'after' => 'time_group_id',
            ]);
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_web_widgets')) {
            return;
        }
        $table = $this->table('pbx_web_widgets');
        $changed = false;
        if ($table->hasColumn('offline_message')) {
            $table->removeColumn('offline_message');
            $changed = true;
        }
        if ($table->hasColumn('time_group_id')) {
            $table->removeColumn('time_group_id');
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }
}
