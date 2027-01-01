<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Adds open/make-up workday overrides (`work_days_json`) and ICS event classification mode
 * (`ics_parse_mode`: 'auto' | 'all_closed') to `pbx_holiday_calendars` (Issue #327).
 */
final class AddWorkDaysToHolidayCalendars extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pbx_holiday_calendars')) {
            return;
        }
        $table = $this->table('pbx_holiday_calendars');
        $changed = false;
        if (!$table->hasColumn('work_days_json')) {
            $table->addColumn('work_days_json', 'text', [
                'limit' => MysqlAdapter::TEXT_MEDIUM,
                'null' => true,
                'default' => null,
                'after' => 'dates_json',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('ics_parse_mode')) {
            $table->addColumn('ics_parse_mode', 'string', [
                'limit' => 16,
                'null' => false,
                'default' => 'auto',
                'after' => 'ics_url',
            ]);
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('pbx_holiday_calendars')) {
            return;
        }
        $table = $this->table('pbx_holiday_calendars');
        $changed = false;
        if ($table->hasColumn('ics_parse_mode')) {
            $table->removeColumn('ics_parse_mode');
            $changed = true;
        }
        if ($table->hasColumn('work_days_json')) {
            $table->removeColumn('work_days_json');
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }
}
