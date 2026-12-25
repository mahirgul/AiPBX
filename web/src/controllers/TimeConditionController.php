<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/HolidayCalendarService.php';
require_once __DIR__ . '/../services/TimeGroupDates.php';
require_once __DIR__ . '/../../modules/destinations/DestinationRegistry.php';

use PBX\Destinations\DestinationRegistry;

/**
 * Time Plan page (/time-conditions).
 * Renders templates/views/time_conditions/index.php with assets/js/destinations_helper.js,
 * time_conditions.js.
 * Logic: TimeConditionRepository, TimeConditionService.
 * POST actions: delete_time_condition, delete_time_group, save_time_condition, save_time_group,
 * toggle_status, toggle_tg_status, save_holiday_calendar, delete_holiday_calendar.
 * Admins only.
 */
class TimeConditionController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_time_condition' => fn() => TimeConditionService::saveTimeCondition($_POST),
            'toggle_status' => fn() => PBXHelper::toggleStatus('pbx_time_conditions', $_POST['tc_id'] ?? 0, static::csrfToken()),
            'set_tc_override' => fn() => TimeConditionService::setOverrideAction(
                (int) ($_POST['tc_id'] ?? 0),
                (string) ($_POST['override_mode'] ?? 'auto'),
                static::csrfToken()
            ),
            'delete_time_condition' => fn() => TimeConditionService::deleteTimeCondition($_POST['tc_id'] ?? 0, static::csrfToken()),
            'save_time_group' => fn() => TimeConditionService::saveTimeGroup($_POST),
            'toggle_tg_status' => fn() => PBXHelper::toggleStatus('pbx_time_groups', $_POST['tg_id'] ?? 0, static::csrfToken()),
            'delete_time_group' => fn() => TimeConditionService::deleteTimeGroup($_POST['tg_id'] ?? 0, static::csrfToken()),
            'save_holiday_calendar' => fn() => HolidayCalendarService::save($_POST, $_FILES['ics_file'] ?? null),
            'delete_holiday_calendar' => fn() => HolidayCalendarService::delete((int) ($_POST['hc_id'] ?? 0), static::csrfToken()),
        ]);

        $tcs = TimeConditionRepository::allWithGroupInfo();
        $time_groups = TimeConditionRepository::allTimeGroups();
        $tg_map = TimeConditionRepository::timeGroupMap($time_groups);
        $modules = DestinationRegistry::getModuleList();
        $day_names = [1 => t('tc.day_mon'), 2 => t('tc.day_tue'), 3 => t('tc.day_wed'), 4 => t('tc.day_thu'), 5 => t('tc.day_fri'), 6 => t('tc.day_sat'), 7 => t('tc.day_sun')];
        $month_names = [1 => t('tc.month_1'), 2 => t('tc.month_2'), 3 => t('tc.month_3'), 4 => t('tc.month_4'), 5 => t('tc.month_5'), 6 => t('tc.month_6'),
            7 => t('tc.month_7'), 8 => t('tc.month_8'), 9 => t('tc.month_9'), 10 => t('tc.month_10'), 11 => t('tc.month_11'), 12 => t('tc.month_12')];

        $page_title = t('tc.title');
        static::renderPage('time_conditions/index', [
            'tcs' => $tcs,
            'time_groups' => $time_groups,
            'tg_map' => $tg_map,
            'modules' => $modules,
            'day_names' => $day_names,
            'month_names' => $month_names,
            'holiday_calendars' => HolidayCalendarService::all(),
        ], ['title' => $page_title] + $notices);
    }
}
