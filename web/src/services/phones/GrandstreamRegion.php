<?php

/**
 * Display language and time zone of Grandstream phones: which values each family takes, from the
 * vendor's configuration templates (tests/fixtures/grandstream-settings.json holds an extract).
 */
final class GrandstreamRegion
{
    /** Interface code => the phone's code, for the languages all families have. */
    private const COMMON = [
        'de' => 'de', 'en' => 'en', 'es' => 'es', 'fr' => 'fr', 'it' => 'it', 'nl' => 'nl', 'pl' => 'pl',
        'pt' => 'pt', 'ru' => 'ru', 'tr' => 'tr', 'zh' => 'zh', 'cs' => 'cz',
    ];

    private const WP8X6 = ['da' => 'da', 'el' => 'el', 'hr' => 'hr', 'hu' => 'hu', 'sv' => 'se', 'uk' => 'uk'];

    /** What each family has besides. "sv" is Slovak on several of them; Swedish is "se" there. */
    private const FAMILIES = [
        'grp260' => ['el' => 'el', 'hr' => 'hr', 'hu' => 'hu', 'sv' => 'se'],
        'grp26' => ['hr' => 'hr', 'hu' => 'hu', 'sv' => 'se', 'uk' => 'uk'],
        'gxp16' => ['hr' => 'hr', 'hu' => 'hu', 'sv' => 'se'],
        'gxp21' => ['hr' => 'hr', 'hu' => 'hu', 'sv' => 'se'],
        'ghp63' => ['hr' => 'hr', 'hu' => 'hu', 'sv' => 'se', 'uk' => 'uk'],
        'wp816' => self::WP8X6,
        'wp826' => self::WP8X6,
        'wp836' => self::WP8X6,
        'wp820' => ['hr' => 'hr', 'hu' => 'hu', 'sv' => 'sv', 'uk' => 'uk'],
        'wp8' => [],
    ];

    /** Android phones take a locale. */
    private const LOCALES = [
        'az' => 'az_Latn_AZ', 'bg' => 'bg_BG', 'cs' => 'cs_CZ', 'da' => 'da_DK', 'de' => 'de_DE', 'el' => 'el_GR',
        'en' => 'en_US', 'es' => 'es_ES', 'fi' => 'fi_FI', 'fr' => 'fr_FR', 'hr' => 'hr_HR', 'hu' => 'hu_HU',
        'it' => 'it_IT', 'nb' => 'nb_NO', 'nl' => 'nl_NL', 'pl' => 'pl_PL', 'pt' => 'pt_PT', 'ro' => 'ro_RO',
        'ru' => 'ru_RU', 'sr' => 'sr_Latn_RS', 'sv' => 'sv_SE', 'tr' => 'tr_TR', 'uk' => 'uk_UA', 'zh' => 'zh_Hans_CN',
    ];

    /** The time zones the Android phones and the WP820 choose from (some list four more); they take no rule of their own. */
    private const ZONES = 'Africa/Brazzaville Africa/Cairo Africa/Casablanca Africa/Harare Africa/Nairobi Africa/Windhoek '
        . 'America/Anchorage America/Barbados America/Bogota America/Buenos_Aires America/Caracas America/Chicago '
        . 'America/Chihuahua America/Costa_Rica America/Denver America/Godthab America/Halifax America/Los_Angeles '
        . 'America/Manaus America/Mexico_City America/Montevideo America/New_York America/Phoenix America/Recife '
        . 'America/Regina America/Santiago America/Sao_Paulo America/St_Johns America/Tijuana Asia/Almaty Asia/Amman '
        . 'Asia/Baghdad Asia/Baku Asia/Bangkok Asia/Beirut Asia/Calcutta Asia/Colombo Asia/Dubai Asia/Hong_Kong '
        . 'Asia/Irkutsk Asia/Jakarta Asia/Jerusalem Asia/Kabul Asia/Karachi Asia/Katmandu Asia/Krasnoyarsk '
        . 'Asia/Kuala_Lumpur Asia/Kuwait Asia/Magadan Asia/Oral Asia/Rangoon Asia/Seoul Asia/Shanghai Asia/Taipei '
        . 'Asia/Tbilisi Asia/Tehran Asia/Tokyo Asia/Vladivostok Asia/Yakutsk Asia/Yekaterinburg Asia/Yerevan '
        . 'Atlantic/Azores Atlantic/Cape_Verde Atlantic/South_Georgia Australia/Adelaide Australia/Brisbane '
        . 'Australia/Darwin Australia/Hobart Australia/Perth Australia/Sydney Europe/Amsterdam Europe/Athens '
        . 'Europe/Belgrade Europe/Brussels Europe/Helsinki Europe/Istanbul Europe/London Europe/Madrid Europe/Minsk '
        . 'Europe/Moscow Europe/Sarajevo Pacific/Auckland Pacific/Fiji Pacific/Guam Pacific/Honolulu Pacific/Majuro '
        . 'Pacific/Midway Pacific/Noumea Pacific/Tongatapu';

    /** Names in that list that a system without the old time zone names does not know. */
    private const RENAMED = [
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires', 'America/Godthab' => 'America/Nuuk',
        'Asia/Calcutta' => 'Asia/Kolkata', 'Asia/Katmandu' => 'Asia/Kathmandu', 'Asia/Rangoon' => 'Asia/Yangon',
    ];

    /** The phone's code for an interface language, English when it lacks it; null when the language is not set from here. */
    public static function language(string $model, string $language): ?string
    {
        $name = substr($model, strlen('grandstream-'));
        if (preg_match('/^(dp|ghp6[12]|gac2570$)/', $name)) {
            return null;
        }
        if (preg_match('/^(gxv|wp856$)/', $name)) {
            $locale = self::LOCALES[$language] ?? self::LOCALES['en'];
            return str_starts_with($name, 'gxv34') ? strtr($locale, '_', '-') : $locale;
        }
        foreach (self::FAMILIES as $family => $more) {
            if (str_starts_with($name, $family)) {
                return self::COMMON[$language] ?? $more[$language] ?? 'en';
            }
        }
        return $language; // GXP17xx and GAC2500: no vendor template to go by
    }

    /**
     * @param string $zone IANA name
     * @param int $offset minutes east of UTC, now
     * @return array<string, string> P-value name => value
     */
    public static function timeZone(string $model, string $zone, int $offset): array
    {
        if (preg_match('/^grandstream-(gxv|wp820$|wp856$|gac2570$)/', $model)) {
            $listed = self::listedZone($zone);
            return $listed === null ? [] : ['P64' => $listed];
        }
        return ['P64' => 'customize', 'P246' => self::posixTz($offset)];
    }

    /** The zone itself when the phone lists it, else one with the same time in winter and summer. */
    private static function listedZone(string $zone): ?string
    {
        $zones = explode(' ', self::ZONES);
        $renamed = array_search($zone, self::RENAMED, true);
        if ($renamed !== false || in_array($zone, $zones, true)) {
            return $renamed !== false ? $renamed : $zone;
        }
        $wanted = self::offsets($zone);
        foreach ($wanted === null ? [] : $zones as $candidate) {
            if (self::offsets(self::RENAMED[$candidate] ?? $candidate) === $wanted) {
                return $candidate;
            }
        }
        return null;
    }

    /** @return list<int>|null offset on the first day of each month of this year; null for an unknown zone */
    private static function offsets(string $zone): ?array
    {
        try {
            $tz = new \DateTimeZone($zone);
        } catch (\Exception $e) {
            return null;
        }
        return array_map(static fn(int $month): int => (new \DateTimeImmutable(date('Y') . "-{$month}-01 12:00", $tz))->getOffset(), range(1, 12));
    }

    /** POSIX TZ string for a fixed offset (POSIX counts west of UTC as positive). */
    private static function posixTz(int $minutes): string
    {
        $west = -$minutes;
        $sign = $west < 0 ? '-' : '';
        $abs = abs($west);
        $h = intdiv($abs, 60);
        $m = $abs % 60;
        return 'UTC' . $sign . $h . ($m ? ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '');
    }
}
