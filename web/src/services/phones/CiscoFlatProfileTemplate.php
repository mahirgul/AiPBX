<?php
require_once __DIR__ . '/PhoneTemplate.php';

/**
 * What Cisco's two XML flat-profile families share: Multiplatform (MPP / 3PCC,
 * CiscoMppTemplate) and the older SPA300/SPA500 (CiscoSpaTemplate). MPP firmware grew out of
 * the SPA firmware, and the regional settings kept their names and value formats: time zone
 * and daylight saving rule, 12/24-hour clock, call progress tone scripts, and the
 * <flat-profile> document itself.
 */
abstract class CiscoFlatProfileTemplate extends PhoneTemplate
{
    /**
     * Time zone and daylight saving from the region's IANA zone: Cisco wants the standard
     * offset plus a rule, so the phone changes the hour by itself (a fixed offset would be
     * wrong for half of the year).
     *
     * @param list<string> $notes
     */
    protected static function time(array $ctx, array &$notes): array
    {
        $zone = (string) ($ctx['timezone'] ?? '');
        $dst = self::daylightRule($zone, (int) date('Y'));
        $standard = $dst['standard'] ?? (int) $ctx['utc_offset'];
        $hours = intdiv($standard, 60);
        $minutes = abs($standard % 60);
        $p = [
            'Primary_NTP_Server' => self::xml((string) $ctx['ntp'], 255),
            'Time_Zone' => $hours === 0 && $standard >= 0 ? 'GMT' : sprintf('GMT%s%02d:00', $standard < 0 ? '-' : '+', abs($hours)),
            // Cisco's list has whole hours only; a :30/:45 zone gets the rest as an offset.
            'Time_Offset__HH_mm_' => sprintf('%s%02d/%02d', $standard < 0 && $minutes > 0 ? '-' : '', 0, $minutes),
            'Ignore_DHCP_Time_Offset' => 'Yes',
            'Daylight_Saving_Time_Enable' => $dst !== null && $dst['rule'] !== '' ? 'Yes' : 'No',
        ];
        if ($dst !== null && $dst['rule'] !== '') {
            $p['Daylight_Saving_Time_Rule'] = $dst['rule'];
        }
        // 24-hour clock and day/month everywhere except the United States and its neighbours.
        $us = preg_match('#^(America/(New_York|Chicago|Denver|Los_Angeles|Phoenix|Anchorage|Detroit|Indiana|Kentucky|Boise|Juneau|Toronto|Vancouver|Edmonton|Winnipeg|Halifax|Regina)|Pacific/Honolulu|US/)#', $zone) === 1;
        $p['Time_Format'] = $us ? '12hr' : '24hr';
        $p['Date_Format'] = $us ? 'month/day' : 'day/month';
        if ($zone !== '' && $dst === null) {
            $notes[] = 'Time zone ' . self::clean($zone) . ' is unknown here: fixed offset, no daylight saving.';
        }
        return $p;
    }

    /**
     * Cisco's daylight saving rule for one zone and year:
     * start=<month>/<day>/<weekday>/<time>;end=…;save=<hours>, where day -1 means "the last
     * <weekday> of the month" and a day d with a weekday means "the first <weekday> on or after d";
     * weekday 1-7 is Monday-Sunday. Start is the local standard time of the change, end the
     * local summer time (EU: start=3/-1/7/2;end=10/-1/7/3;save=1).
     *
     * @return array{standard: int, rule: string}|null null when the zone is unknown;
     *         rule '' when the zone has no daylight saving (standard = its offset in minutes)
     */
    public static function daylightRule(string $zone, int $year): ?array
    {
        if ($zone === '') {
            return null;
        }
        try {
            $tz = new \DateTimeZone($zone);
        } catch (\Exception $e) {
            return null;
        }
        $from = (new \DateTimeImmutable("{$year}-01-01 00:00:00", new \DateTimeZone('UTC')))->getTimestamp();
        $to = (new \DateTimeImmutable("{$year}-12-31 23:59:59", new \DateTimeZone('UTC')))->getTimestamp();
        $transitions = $tz->getTransitions($from, $to) ?: [];
        $start = null;
        $end = null;
        $standard = null;
        $summer = null;
        // The first entry is the state on 1 January, not a change.
        foreach (array_slice($transitions, 1) as $t) {
            if ($t['isdst'] && $start === null) {
                $start = $t;
                $summer = (int) $t['offset'];
            } elseif (!$t['isdst'] && $end === null) {
                $end = $t;
                $standard = (int) $t['offset'];
            }
        }
        if ($start === null || $end === null || $summer === null || $standard === null) {
            $offset = $tz->getOffset(new \DateTimeImmutable("{$year}-01-15 12:00:00", new \DateTimeZone('UTC')));
            $july = $tz->getOffset(new \DateTimeImmutable("{$year}-07-15 12:00:00", new \DateTimeZone('UTC')));
            return ['standard' => intdiv(min($offset, $july), 60), 'rule' => ''];
        }
        $point = static function (array $t, int $offset): string {
            $local = (new \DateTimeImmutable('@' . (int) $t['ts']))->modify(($offset >= 0 ? '+' : '-') . abs($offset) . ' seconds');
            $day = (int) $local->format('j');
            $daysInMonth = (int) $local->format('t');
            $weekday = (int) $local->format('N');
            $dayField = $day > $daysInMonth - 7 ? -1 : 7 * intdiv($day - 1, 7) + 1;
            $time = (int) $local->format('G') . ((int) $local->format('i') > 0 ? ':' . $local->format('i') : '');
            return (int) $local->format('n') . '/' . $dayField . '/' . $weekday . '/' . $time;
        };
        $save = $summer - $standard;
        $saveText = intdiv($save, 3600) . ($save % 3600 ? ':' . sprintf('%02d', intdiv($save % 3600, 60)) : '');
        return [
            'standard' => intdiv($standard, 60),
            'rule' => 'start=' . $point($start, $standard) . ';end=' . $point($end, $summer) . ';save=' . $saveText,
        ];
    }

    /**
     * Call progress tones (Cisco tone script: frequency@level;duration(on/off/frequency)).
     * Italy, San Marino and the Vatican: 425 Hz, the national cadences; the rest of
     * continental Europe: the ETSI 425 Hz tones. Other zones keep the phone's own.
     */
    protected static function tones(string $zone): array
    {
        $italy = in_array($zone, ['Europe/Rome', 'Europe/San_Marino', 'Europe/Vatican'], true);
        $europe = !$italy && str_starts_with($zone, 'Europe/')
            && !in_array($zone, ['Europe/London', 'Europe/Dublin', 'Europe/Belfast', 'Europe/Jersey', 'Europe/Guernsey', 'Europe/Isle_of_Man', 'Europe/Lisbon', 'Europe/Moscow'], true);
        if (!$italy && !$europe) {
            return [];
        }
        $t = [
            'Dial_Tone' => '425@-19;10(*/0/1)',
            'Busy_Tone' => '425@-19;10(.5/.5/1)',
            'Reorder_Tone' => '425@-19;10(.25/.25/1)',
            'Ring_Back_Tone' => '425@-19;*(1/4/1)',
            'Call_Waiting_Tone' => '425@-19;30(.4/9.6/1)',
        ];
        if ($italy) {
            // Italian dial tone: 0.2 on / 0.2 off, 0.6 on / 1 off (TIM / ETSI ES 201 970 annex for Italy).
            $t['Dial_Tone'] = '425@-19;10(.2/.2/1,.6/1/1)';
            $t['Busy_Tone'] = '425@-19;10(.5/.5/1)';
            $t['Reorder_Tone'] = '425@-19;10(.2/.2/1)';
            $t['Ring_Back_Tone'] = '425@-19;*(1/4/1)';
            $t['Call_Waiting_Tone'] = '425@-19;30(.4/.1/1,.25/.1/1,.15/14/1)';
        }
        return $t;
    }

    /**
     * @param array<string, string> $p
     * @param list<string> $notes
     */
    /**
     * The same LDAP settings on both families (SPA admin guide 7.5, MPP admin guide 11.3
     * "Parameters for LDAP Directory"). Searches match anywhere in the name, so "rossi" finds the
     * extension "Mario Rossi" too (an extension's sn is its whole name). The first number the entry
     * has is the one dialled: the extension or work number, then the mobile, then the other.
     */
    public function ldapPhonebook(array $book): array
    {
        $attrs = [];
        foreach (['telephoneNumber' => 'work', 'mobile' => 'mobile', 'homePhone' => 'other'] as $attr => $word) {
            $attrs[] = 'a=' . $attr . ',n=' . (self::ldapLabel($book[$word]) ?: $attr) . ',t=p';
        }
        return [
            'LDAP_Dir_Enable' => 'Yes',
            'LDAP_Corp_Dir_Name' => mb_substr(self::ldapLabel($book['name']), 0, 63) ?: 'AiPBX',
            'LDAP_Server' => $book['host'],
            'LDAP_Auth_Method' => 'Simple',
            'LDAP_Client_DN' => $book['bind_dn'],
            'LDAP_Password' => $book['password'],
            'LDAP_Search_Base' => $book['base'],
            'LDAP_Last_Name_Filter' => 'sn:(sn=*$VALUE*)',
            'LDAP_First_Name_Filter' => 'cn:(cn=*$VALUE*)',
            'LDAP_Display_Attrs' => 'a=cn;' . implode(';', $attrs),
        ];
    }

    protected static function document(array $p, string $comment, array $notes = []): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= '<!-- ' . str_replace('--', '- -', $comment) . " -->\n";
        foreach ($notes as $note) {
            $xml .= '<!-- ' . str_replace('--', '- -', self::clean($note, 300)) . " -->\n";
        }
        $xml .= "<flat-profile>\n";
        foreach ($p as $name => $value) {
            $xml .= $value === ''
                ? "  <{$name} ua=\"na\"/>\n"
                : "  <{$name} ua=\"na\">{$value}</{$name}>\n";
        }
        return $xml . "</flat-profile>\n";
    }
}
