<?php
require_once __DIR__ . '/PhoneTemplate.php';
require_once __DIR__ . '/CiscoMppLocales.php';

/**
 * Cisco Multiplatform phones (MPP, also called 3PCC): the 6800, 7800 and 8800 series and
 * the 7832/8832 conference phones running Cisco's firmware for third-party call control.
 * They are the Cisco phones sold for SIP platforms other than Cisco's own (many hosted
 * PBX offers), and they are not the CallManager (enterprise) firmware of the same
 * hardware, which CiscoCallManagerTemplate covers.
 *
 * The file is Cisco's XML flat profile: <flat-profile> with one element per setting,
 * named after the field with underscores (Proxy_1_ is "Proxy" of extension 1). Unknown
 * elements are ignored by the phone; a setting the file does not name keeps its value.
 * Element names and value formats follow Cisco's "Cisco IP Desk Phone with Multiplatform
 * Firmware - Administration Guide" (6800/7800/8800, provisioning parameter reference).
 *
 * How a phone finds its file:
 *  - by hand: Profile Rule (web page → Voice → Provisioning) = the copied URL, which ends
 *    in mpp$MA.xml; the phone puts its MAC address in place of $MA;
 *  - zero touch: DHCP option 66/160 = https://<portal>/provision/ . A phone fresh from the
 *    box asks for its default profile (Cisco: /$PSN.xml); AiPBX answers with a small file
 *    without secrets that only sets the Profile Rule to its own mpp$MA.xml (bootstrap()).
 *
 * Settings AiPBX does not write keep the phone's own value; anything more can be added
 * per model as "name = value" lines on the Phones page (extra settings).
 */
final class CiscoMppTemplate extends PhoneTemplate
{
    /** AiPBX codec → Cisco codec name and its enable element (G.711 is always on). */
    private const CODECS = [
        'opus' => ['OPUS', 'OPUS_Enable'],
        'g722' => ['G722', 'G722_Enable'],
        'pcma' => ['G711a', null],
        'pcmu' => ['G711u', null],
        'g729' => ['G729a', 'G729a_Enable'],
    ];

    /** A User-Agent of a Multiplatform phone (HTTP and SIP), e.g. "Cisco-CP-8841-3PCC/11.3.7". */
    public const UA_RE = '/Cisco[-\/ ]?CP-?\d{4}[A-Z]{0,3}-3PCC|Cisco.{0,40}MPP/i';

    public function vendor(): string
    {
        return 'cisco-mpp';
    }

    /** The phone fills in $MA with its own MAC address. */
    public function urlFile(string $mac): string
    {
        return 'mpp$MA.xml';
    }

    public function macFromFile(string $file): string
    {
        return preg_match('/^mpp([0-9a-f]{12})\.xml$/iD', $file, $m) ? PhoneModels::normalizeMac($m[1]) : '';
    }

    public function deviceFile(string $mac): string
    {
        return 'mpp' . $mac . '.xml';
    }

    public function contentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    /** "Event: resync" (Resync_From_SIP); the file turns off the phone's challenge of it. */
    public function notifyResync(): string
    {
        return 'sipura-check-cfg';
    }

    /** "Event: reboot_now". */
    public function notifyReboot(): string
    {
        return 'linksys-cold-restart';
    }

    public function supportsExtraSettings(): bool
    {
        return true;
    }

    /** Cisco's language files (dictionaries and fonts) from the Locales folder: no secrets. */
    public function publicFile(string $file): ?array
    {
        $path = CiscoMppLocales::servablePath($file);
        return $path === null ? null : ['path' => $path, 'type' => CiscoMppLocales::contentType($file)];
    }

    /**
     * With DHCP option 66/150 (an address, not a URL) a phone fresh from the box tries TFTP first
     * for its default profile, $PSN.xml (8841-3PCC.xml): the same bootstrap, one file per model.
     */
    public function staticExportFiles(string $baseUrl): array
    {
        $boot = self::bootstrap($baseUrl);
        $files = [];
        foreach (PhoneModels::MODELS as $key => $m) {
            if ($m['vendor'] === 'cisco-mpp') {
                $files[substr($key, strlen('cisco-mpp-')) . '-3PCC.xml'] = $boot;
            }
        }
        return $files;
    }

    /** A phone fresh from the box asks for its default profile (Cisco: /$PSN.xml), not for mpp<mac>.xml. */
    /** The default profile names a Multiplatform phone asks for before it knows its server. */
    private const DEFAULT_NAME_RE = '/^(?:CP-)?\d{4}[A-Z]{0,3}-3PCC\.(?:xml|cfg)$/D';

    public function bootstrapFor(string $file, string $userAgent, string $baseUrl): ?string
    {
        // Only Cisco's default names ($PSN.xml = 8841-3PCC.xml, and CP-8841-3PCC.cfg in older
        // guides): any other name is not a phone looking for AiPBX and gets the usual 404.
        if (!preg_match(self::UA_RE, $userAgent) || !preg_match(self::DEFAULT_NAME_RE, $file)) {
            return null;
        }
        return self::bootstrap($baseUrl);
    }

    /**
     * The answer to a phone that asks for its default profile before it knows AiPBX: it
     * only tells the phone where its own file is. No secrets: anyone may read it.
     */
    public static function bootstrap(string $baseUrl): string
    {
        $rule = self::xml(rtrim($baseUrl, '/') . '/provision/mpp$MA.xml', 255);
        $p = [
            'Provision_Enable' => 'Yes',
            'Profile_Rule' => $rule,
            // The same rule again as B: it runs in this same resync, so the phone fetches its own file now.
            'Profile_Rule_B' => $rule,
            'Resync_On_Reset' => 'Yes',
            // Until its own file arrives (it sets 3600): an unknown phone keeps asking while it waits.
            'Resync_Periodic' => '60',
        ];
        return self::document($p, 'AiPBX: where this phone finds its configuration. No settings, no passwords.');
    }

    public function render(array $ctx): string
    {
        $transport = strtoupper(self::transport($ctx));
        $port = (int) $ctx['port'];
        $proxy = (string) $ctx['proxy'];
        $model = PhoneModels::get((string) $ctx['model']) ?? ['keys' => 0, 'exp_keys' => 0, 'exp_max' => 0];
        $notes = [];

        $p = [
            // Provisioning: keep asking for this file, and let the PBX's NOTIFY trigger it.
            'Provision_Enable' => 'Yes',
            'Resync_On_Reset' => 'Yes',
            'Resync_Periodic' => '3600',
            'Resync_From_SIP' => 'Yes',
            'Station_Name' => self::xml((string) $ctx['extension']),
            'Station_Display_Name' => self::xml((string) $ctx['display_name']),
        ];

        // Extension 1 is the user's own line; 2… are the device-only extensions of line keys.
        $own = ['extension' => $ctx['extension'], 'display_name' => $ctx['display_name'], 'sip_password' => $ctx['sip_password']];
        $accounts = [1 => $own] + (array) ($ctx['accounts'] ?? []);
        foreach ($accounts as $n => $account) {
            $p += self::extension((int) $n, (array) $account, $ctx, $transport, $port, $proxy);
        }

        $p['Voice_Mail_Number'] = self::xml((string) $ctx['voicemail']);
        $p['Call_Pickup_Code'] = self::xml((string) $ctx['pickup_prefix']);
        // Let Asterisk decide what a number is: dial after a short pause or on the Call key.
        $p['Dial_Plan_1_'] = '([x*#].)';
        $p['Interdigit_Short_Timer'] = '3';
        $p['Interdigit_Long_Timer'] = '5';

        $p += self::time($ctx, $notes);
        $p += self::language($ctx, $notes);
        $p += self::tones((string) ($ctx['timezone'] ?? ''));

        if ((string) ($ctx['syslog'] ?? '') !== '') {
            $p['Syslog_Server'] = self::xml((string) $ctx['syslog'], 255);
            $p['Syslog_Identifier'] = '$MA';
        }
        if ((string) ($ctx['admin_password'] ?? '') !== '') {
            $p['Admin_Password'] = self::xml((string) $ctx['admin_password'], 127);
        }

        $p += self::keys($ctx, $model);

        foreach (self::extras($ctx) as $name => $value) {
            $name = (string) $name;
            if (self::validXmlName($name)) {
                $p[self::settingName($p, $name)] = self::xml((string) $value, 1024);
            }
        }
        return self::document($p, 'Generated by AiPBX; changes made on the phone are overwritten at the next provisioning.', $notes);
    }

    /** Registration, transport and codecs of one extension. */
    private static function extension(int $n, array $account, array $ctx, string $transport, int $port, string $proxy): array
    {
        $ext = (string) ($account['extension'] ?? '');
        $p = [
            "Line_Enable_{$n}_" => 'Yes',
            "Display_Name_{$n}_" => self::xml((string) ($account['display_name'] ?? $ext)),
            "User_ID_{$n}_" => self::xml($ext),
            "Password_{$n}_" => self::xml((string) ($account['sip_password'] ?? ''), 128),
            "Use_Auth_ID_{$n}_" => 'Yes',
            "Auth_ID_{$n}_" => self::xml($ext),
            "Proxy_{$n}_" => self::xml(self::hostPort((string) $ctx['server'], $port), 262),
            "Use_Outbound_Proxy_{$n}_" => $proxy !== '' ? 'Yes' : 'No',
            "Outbound_Proxy_{$n}_" => $proxy !== '' ? self::xml(self::hostPort($proxy, $port), 262) : '',
            "Use_OB_Proxy_In_Dialog_{$n}_" => $proxy !== '' ? 'Yes' : 'No',
            "Register_{$n}_" => 'Yes',
            "Register_Expires_{$n}_" => '600',
            "Make_Call_Without_Reg_{$n}_" => 'No',
            "Ans_Call_Without_Reg_{$n}_" => 'No',
            "SIP_Transport_{$n}_" => $transport,
            "NAT_Keep_Alive_Enable_{$n}_" => 'Yes',
            "NAT_Mapping_Enable_{$n}_" => 'No',
            // The phone otherwise challenges the PBX's resync/reboot NOTIFY, which Asterisk cannot answer.
            "Auth_Resync-Reboot_{$n}_" => 'No',
            "Message_Waiting_{$n}_" => 'No',
            "Voice_Mail_Enable_{$n}_" => 'Yes',
            "Feature_Key_Sync_{$n}_" => 'No',
            "Use_Pref_Codec_Only_{$n}_" => 'No',
            "DTMF_Tx_Method_{$n}_" => 'AVT',
        ];
        $srtp = max(0, min(2, (int) ($ctx['srtp'] ?? 0)));
        if ($srtp > 0) {
            $p["Secure_Call_Option_{$n}_"] = $srtp === 2 ? 'Required' : 'Optional';
        }

        $names = ["Preferred_Codec_{$n}_", "Second_Preferred_Codec_{$n}_", "Third_Preferred_Codec_{$n}_"];
        $chosen = [];
        foreach ((array) $ctx['codecs'] as $c) {
            if (isset(self::CODECS[$c]) && $names !== []) {
                $p[array_shift($names)] = self::CODECS[$c][0];
                $chosen[$c] = true;
            }
        }
        foreach ($names as $name) {
            $p[$name] = 'Unspecified';
        }
        foreach (self::CODECS as $c => [, $enable]) {
            if ($enable !== null) {
                $p["{$enable}_{$n}_"] = in_array($c, (array) $ctx['codecs'], true) ? 'Yes' : 'No';
            }
        }
        $p["G722.2_Enable_{$n}_"] = 'No';
        $p["iLBC_Enable_{$n}_"] = 'No';
        $p["iSAC_Enable_{$n}_"] = 'No';
        return $p;
    }

    /**
     * Time zone and daylight saving from the region's IANA zone: Cisco wants the standard
     * offset plus a rule, so the phone changes the hour by itself (a fixed offset would be
     * wrong for half of the year).
     *
     * @param list<string> $notes
     */
    private static function time(array $ctx, array &$notes): array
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
     * Display language: the three settings that must agree, or English with the reason.
     *
     * @param list<string> $notes
     */
    private static function language(array $ctx, array &$notes): array
    {
        $firmware = CiscoMppLocales::firmwareFromUserAgent((string) ($ctx['user_agent'] ?? ''));
        $pick = CiscoMppLocales::pick((string) $ctx['language'], (string) $ctx['model'], $firmware);
        $english = [
            'Dictionary_Server_Script' => '',
            'Language_Selection' => 'English',
            'Locale' => 'en-US',
        ];
        if ($pick['state'] === 'english') {
            return $english;
        }
        if ($pick['state'] !== 'ready') {
            $notes[] = $pick['state'] === 'no_font'
                ? $pick['name'] . ': the font (' . $pick['locale'] . '_' . CiscoMppLocales::series((string) $ctx['model']) . '-<version>.ttf) is not in the Locales folder, so the phone stays in English.'
                : $pick['name'] . ': no ' . $pick['locale'] . '_' . CiscoMppLocales::series((string) $ctx['model']) . '-<version>.xml in the Locales folder, so the phone stays in English.';
            return $english;
        }
        $base = (string) ($ctx['provision_base'] ?? '');
        if ($base === '') {
            return $english;
        }
        $script = 'serv=' . rtrim($base, '/') . '/provision/;';
        if ($pick['english'] !== '') {
            $script .= 'd0=English;x0=' . $pick['english'] . ';';
        } else {
            $notes[] = 'No en-US_' . CiscoMppLocales::series((string) $ctx['model']) . '-<version>.xml in the Locales folder: add it from the same package, the phone may stay in English without it.';
        }
        $script .= 'd1=' . $pick['name'] . ';x1=' . $pick['dictionary'] . ';';
        if ($pick['font'] !== '') {
            $script .= 'f1=' . $pick['font'] . ';';
        }
        if ($firmware !== '' && !str_starts_with($pick['version'], $firmware)) {
            $notes[] = $pick['name'] . ': dictionary ' . $pick['version'] . ' for firmware ' . $firmware . ' (no exact match in the Locales folder).';
        }
        $p = [
            'Dictionary_Server_Script' => self::xml($script, 1024),
            'Language_Selection' => self::xml($pick['name']),
            'Locale' => self::xml($pick['locale']),
        ];
        // Accented letters of western European languages (Italian è, à, ù …).
        if (in_array($pick['locale'], CiscoMppLocales::LATIN1, true)) {
            $p['Default_Character_Encoding'] = 'ISO-8859-1';
        }
        return $p;
    }

    /**
     * Call progress tones (Cisco tone script: frequency@level;duration(on/off/frequency)).
     * Italy, San Marino and the Vatican: 425 Hz, the national cadences; the rest of
     * continental Europe: the ETSI 425 Hz tones. Other zones keep the phone's own.
     */
    private static function tones(string $zone): array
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

    /** Line keys (Extension/Short_Name/Extended_Function) and key expansion modules. */
    private static function keys(array $ctx, array $model): array
    {
        $p = [];
        if (empty($ctx['keys']) || (int) $model['keys'] < 1) {
            return $p;
        }
        $phoneKeys = self::keysByPage($ctx['keys'], 0);
        $hasLine = false;
        foreach ($phoneKeys as $n => $k) {
            if ($n <= $model['keys'] && $k['type'] === 'line') {
                $hasLine = true;
            }
        }
        if (!$hasLine && !isset($phoneKeys[1])) {
            $phoneKeys[1] = ['type' => 'line', 'target' => '', 'label' => '', 'account' => 1];
        }
        $blf = false;
        for ($n = 1; $n <= $model['keys']; $n++) {
            $k = $phoneKeys[$n] ?? null;
            $line = $k !== null && $k['type'] === 'line';
            $p["Extension_{$n}_"] = $line ? (string) max(1, (int) ($k['account'] ?? 1)) : 'Disabled';
            $p["Short_Name_{$n}_"] = $k !== null && $line ? self::xml((string) $k['label']) : '';
            $p["Extended_Function_{$n}_"] = $line ? '' : self::function($k);
            $blf = $blf || ($k !== null && $k['type'] === 'blf');
        }
        $units = 0;
        $maxUnits = $model['exp_keys'] > 0 ? (int) $model['exp_max'] : 0;
        for ($unit = 1; $unit <= $maxUnits; $unit++) {
            $unitKeys = self::keysByPage($ctx['keys'], $unit);
            if ($unitKeys !== []) {
                $units = $unit;
            }
            for ($n = 1; $n <= $model['exp_keys']; $n++) {
                $k = $unitKeys[$n] ?? null;
                $p["Unit_{$unit}_Key_{$n}_"] = self::function($k);
                $blf = $blf || ($k !== null && $k['type'] === 'blf');
            }
        }
        if ($maxUnits > 0) {
            $p['Number_of_Units'] = (string) $units;
        }
        if ($blf) {
            // Attendant console behaviour for Asterisk: a BLF key that rings is picked up, an idle one dials.
            $p['Server_Type'] = 'Asterisk';
            $p['BXfer_On_Speed_Dial_Enable'] = 'Yes';
        }
        return $p;
    }

    /** Extended function string; $PROXY is filled in by the phone. */
    private static function function(?array $k): string
    {
        if ($k === null) {
            return '';
        }
        $t = self::xml((string) preg_replace('/[^0-9A-Za-z*#+_.-]/', '', (string) $k['target']));
        // ; and = separate the fields of the function string; $ starts a phone macro.
        $name = self::xml(str_replace([';', '=', '$'], '', (string) $k['label']));
        return match ($k['type']) {
            'blf' => "fnc=blf+sd+cp;sub={$t}@\$PROXY;ext={$t}@\$PROXY;nme={$name}",
            'speeddial' => "fnc=sd;ext={$t}@\$PROXY;nme={$name}",
            'park' => "fnc=sd;ext={$t}@\$PROXY;nme={$name}",
            'dnd' => 'fnc=dnd',
            default => '',
        };
    }

    /**
     * @param array<string, string> $p
     * @param list<string> $notes
     */
    private static function document(array $p, string $comment, array $notes = []): string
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
