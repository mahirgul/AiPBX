<?php

/**
 * Database access for the Feature codes page.
 * Tables: pbx_feature_codes, sys_roles.
 * Used by FeatureCodeController.
 */
class FeatureCodeRepository extends BaseRepository
{
    protected static string $table = 'pbx_feature_codes';

    /** @var array<string, string> */
    public const BUILTIN_TITLES = [
        'dnd_toggle'        => 'Do Not Disturb (DND) on/off',
        'dnd_on'            => 'Do Not Disturb (DND) activate',
        'dnd_off'           => 'Do Not Disturb (DND) deactivate',
        'cf_set'            => 'Set call forwarding',
        'cf_cancel'         => 'Cancel call forwarding',
        'pickup_group'      => 'Group call pickup',
        'pickup_directed'   => 'Directed call pickup',
        'spy'               => 'Call listening (spy)',
        'spy_whisper'       => 'Call whisper',
        'spy_barge'         => 'Call barge',
        'voicemail_my'      => 'My voicemail',
        'voicemail_general' => 'Voicemail login',
        'queue_login'       => 'Queue login (with queue ID, *81<id>)',
        'queue_logout'      => 'Queue logout (with queue ID, *80<id>)',
        'queue_pause'       => 'Queue break (with break ID, *22<id>)',
        'queue_unpause'     => 'End queue break (*23)',
        'conference_join'   => 'Conference room login (*9 / #9)',
        'intercom'          => 'Intercom / Auto-Answer',
        'wakeup'            => 'Wake-up Call',
        'day_night_toggle'  => 'Day / Night Toggle',
    ];

    /**
     * Presentation-only localized title for a feature code row.
     * Unmodified built-in rows translate via fc.items.<feature_key>; custom titles
     * always keep their stored text untouched across languages and upgrades.
     *
     * @param array<string, mixed> $row
     */
    public static function displayTitle(array $row): string
    {
        $rawTitle = (string) ($row['title'] ?? '');
        $key = (string) ($row['feature_key'] ?? '');
        $isCustom = !empty($row['title_is_custom']);
        if (!$isCustom && $key !== '' && isset(self::BUILTIN_TITLES[$key])) {
            return (string) t('fc.items.' . $key, $rawTitle !== '' ? $rawTitle : self::BUILTIN_TITLES[$key]);
        }
        return $rawTitle;
    }

    /**
     * Enriches a row with `display_title` without modifying the raw `title`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function localizeRow(array $row): array
    {
        $row['display_title'] = self::displayTitle($row);
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public static function allOrderedById(): array
    {
        return array_map([self::class, 'localizeRow'], static::findAll('id ASC'));
    }

    public static function allRoles(): array
    {
        return localizeRoles(static::db()->query("SELECT role_key, role_name FROM sys_roles ORDER BY role_name ASC")->fetchAll());
    }
}
