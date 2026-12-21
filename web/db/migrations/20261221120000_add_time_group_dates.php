<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Time groups get optional days of the month and months (TimeGroupDates), so a
 * group can say "24 and 31 of December from 18:00" and repeat every year.
 * NULL = every day / every month, as before.
 */
final class AddTimeGroupDates extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_time_groups')) {
            return;
        }
        $table = $this->table('pbx_time_groups');
        $changed = false;
        if (!$table->hasColumn('days_of_month')) {
            $table->addColumn('days_of_month', 'string', ['limit' => 100, 'null' => true, 'after' => 'days_of_week']);
            $changed = true;
        }
        if (!$table->hasColumn('months')) {
            $table->addColumn('months', 'string', ['limit' => 40, 'null' => true, 'after' => 'days_of_month']);
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_time_groups')) {
            return;
        }
        $table = $this->table('pbx_time_groups');
        $changed = false;
        if ($table->hasColumn('months')) {
            $table->removeColumn('months');
            $changed = true;
        }
        if ($table->hasColumn('days_of_month')) {
            $table->removeColumn('days_of_month');
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }
}
