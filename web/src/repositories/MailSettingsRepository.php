<?php

/**
 * Database access for the E-mail settings.
 * Tables: sys_settings.
 * Used by MailSettingsController, FaxMailSettingsController, MailSettingsService.
 */
class MailSettingsRepository extends BaseRepository
{
    protected static string $table = 'sys_settings';

    public static function allSettings(): array
    {
        $settings = static::db()->query("SELECT setting_key, setting_value FROM sys_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

        // Without the setting in DB yet, ensure key exists for forms.
        $settings += ['mail_relay_host' => ''];

        return $settings;
    }
}
