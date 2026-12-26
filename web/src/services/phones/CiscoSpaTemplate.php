<?php
require_once __DIR__ . '/CiscoFlatProfileTemplate.php';
require_once __DIR__ . '/CiscoSpaLocales.php';

/**
 * Cisco SPA3xx/5xx: the Linksys-style XML profile (<flat-profile>, one
 * element per setting, Name_With_Underscores_<n>_). The phone asks for the
 * file named in its Profile Rule; set it to the copied URL followed by
 * spa$MA.xml, i.e. spa<mac>.xml.
 *
 * Keys: the line keys use Extension_<n>_ / Short_Name_<n>_ /
 * Extended_Function_<n>_, the SPA500S modules Unit_<m>_Key_<k>_.
 *
 * Regional settings (time zone with its daylight saving rule, clock format, call progress
 * tones) are the same as on the Multiplatform phones (CiscoFlatProfileTemplate). The display
 * language needs Cisco's dictionaries in the Locales folder (CiscoSpaLocales).
 */
final class CiscoSpaTemplate extends CiscoFlatProfileTemplate
{
    private const CODECS = ['g722' => 'G722', 'pcma' => 'G711a', 'pcmu' => 'G711u', 'g729' => 'G729a'];

    /** The phone fills in $MA with its own MAC address. */
    public function urlFile(string $mac): string
    {
        return 'spa$MA.xml';
    }

    public function vendor(): string
    {
        return 'cisco';
    }

    public function macFromFile(string $file): string
    {
        return preg_match('/^spa([0-9a-f]{12})\.(?:xml|cfg)$/iD', $file, $m) ? PhoneModels::normalizeMac($m[1]) : '';
    }

    public function deviceFile(string $mac): string
    {
        return 'spa' . $mac . '.xml';
    }

    public function contentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    public function notifyResync(): string
    {
        return 'sipura-check-cfg';
    }

    public function notifyReboot(): string
    {
        return 'linksys-cold-restart';
    }

    /** What a SPA sends as User-Agent: Cisco/SPA514G-7.6.2b (MAC)(serial); older units Linksys/. */
    private const UA_RE = '/^(?:Cisco|Linksys|Sipura)\/SPA\d{3}/i';

    /** The factory Profile Rule is /spa$PSN.cfg: spa514G.cfg, spa525G2.cfg, spa303.cfg. */
    private const DEFAULT_NAME_RE = '/^spa\d{3}(?:G\d?)?\.cfg$/iD';

    /**
     * A SPA fresh from the box (or after a factory reset) asks the server from DHCP option
     * 66/160 for spa$PSN.cfg, not for spa<mac>.xml: answer with where its own file is.
     */
    public function bootstrapFor(string $file, string $userAgent, string $baseUrl): ?string
    {
        if (!preg_match(self::UA_RE, $userAgent) || !preg_match(self::DEFAULT_NAME_RE, $file)) {
            return null;
        }
        return self::bootstrap($baseUrl);
    }

    /** The same answer as files in the TFTP folder, one per model, for option 66 = this server's address. */
    public function staticExportFiles(string $baseUrl): array
    {
        $boot = self::bootstrap($baseUrl);
        $files = [];
        foreach (PhoneModels::MODELS as $m) {
            if ($m['vendor'] === 'cisco' && preg_match('/^Cisco SPA(\d{3}(?:G\d?)?)$/D', $m['label'], $psn)) {
                $files['spa' . $psn[1] . '.cfg'] = $boot;
            }
        }
        return $files;
    }

    /**
     * Only where the phone's own file is: no settings, no secrets, anyone may read it.
     * SPA firmware trusts Cisco's own certificate authority only, not a public one, so the
     * phone reached this file over HTTP and can fetch its own file only the same way.
     */
    public static function bootstrap(string $baseUrl): string
    {
        $base = 'http://' . preg_replace('~^https?://~i', '', rtrim($baseUrl, '/'));
        $rule = self::xml($base . '/provision/spa$MA.xml', 255);
        $p = [
            'Provision_Enable' => 'Yes',
            'Profile_Rule' => $rule,
            // The same rule again as B: it runs in this same resync, so the phone fetches its own file now.
            'Profile_Rule_B' => $rule,
            'Resync_On_Reset' => 'Yes',
            // Until its own file arrives (it sets 3600): an unknown phone keeps asking while it waits.
            'Resync_Periodic' => '60',
            // A failed fetch (404 while the phone waits to be assigned) is retried after this delay,
            // not after Resync_Periodic: the factory value is 3600, an hour before an assigned phone
            // got its file.
            'Resync_Error_Retry_Delay' => '60',
        ];
        return self::document($p, 'AiPBX: where this phone finds its configuration. No settings, no passwords.');
    }

    public function alwaysOnDisplay(): array
    {
        return ['Back_Light_Timer' => 'Always On'];
    }

    public function supportsExtraSettings(): bool
    {
        return true;
    }

    /** Cisco's SPA dictionaries from the Locales folder: no secrets. */
    public function publicFile(string $file): ?array
    {
        $path = CiscoSpaLocales::servablePath($file);
        return $path === null ? null : ['path' => $path, 'type' => 'application/xml; charset=utf-8'];
    }

    public function render(array $ctx): string
    {
        $transport = self::transport($ctx);
        $srtp = max(0, min(2, (int) ($ctx['srtp'] ?? 0)));
        $port = (int) $ctx['port'];
        $notes = [];
        $p = [
            // Provisioning: keep asking for this file, and let the PBX's NOTIFY trigger it. The
            // Profile Rule stays the one that brought the phone here (copied URL or bootstrap).
            'Provision_Enable' => 'Yes',
            'Resync_On_Reset' => 'Yes',
            'Resync_Periodic' => '3600',
            // Back to the factory value after the bootstrap's 60.
            'Resync_Error_Retry_Delay' => '3600',
            'Resync_From_SIP' => 'Yes',
            'Line_Enable_1_' => 'Yes',
            'Display_Name_1_' => self::xml($ctx['display_name']),
            'User_ID_1_' => self::xml($ctx['extension']),
            'Password_1_' => self::xml($ctx['sip_password'], 128),
            'Use_Auth_ID_1_' => 'Yes',
            'Auth_ID_1_' => self::xml($ctx['extension']),
            'Proxy_1_' => self::xml(self::hostPort((string) $ctx['server'], $port), 262),
            'Register_1_' => 'Yes',
            // The phone otherwise challenges the PBX's resync/reboot NOTIFY (401), which Asterisk
            // cannot answer, and the Resync and Reboot buttons of the Phones page do nothing.
            'Auth_Resync-Reboot_1_' => 'No',
            'Use_Outbound_Proxy_1_' => $ctx['proxy'] !== '' ? 'Yes' : 'No',
            'Outbound_Proxy_1_' => $ctx['proxy'] !== '' ? self::xml(self::hostPort((string) $ctx['proxy'], $port), 262) : '',
            'SIP_Transport_1_' => strtoupper($transport),
            'SRTP_Method_1_' => 's-descriptor',
            'Secure_Call_Setting_1_' => $srtp > 0 ? 'Yes' : 'No',
            'Secure_Call_Required_1_' => $srtp === 2 ? 'Yes' : 'No',
            'Voice_Mail_Number' => self::xml($ctx['voicemail']),
            'Call_Pickup_Code' => self::xml($ctx['pickup_prefix']),
            // The factory dial plan is American: its "0" rule dials at once, before the rest of an
            // Italian number (0…). Let Asterisk decide: dial after a short pause or on the Dial key.
            'Dial_Plan_1_' => '([x*#].)',
            'Interdigit_Short_Timer' => '3',
            'Interdigit_Long_Timer' => '5',
            'Admin_Passwd' => self::xml($ctx['admin_password'], 128),
        ];
        $p += self::time($ctx, $notes);
        $p += self::language($ctx, $notes);
        $p += self::tones((string) ($ctx['timezone'] ?? ''));

        $names = ['Preferred_Codec_1_', 'Second_Preferred_Codec_1_', 'Third_Preferred_Codec_1_'];
        foreach ($ctx['codecs'] as $c) {
            if (isset(self::CODECS[$c]) && $names !== []) {
                $p[array_shift($names)] = self::CODECS[$c];
            }
        }

        if (!empty($ctx['keys'])) {
            $model = PhoneModels::get($ctx['model']) ?? ['keys' => 0, 'exp_keys' => 0, 'exp_max' => 0];
            $phoneKeys = self::keysByPage($ctx['keys'], 0);
            $hasLine = false;
            for ($n = 1; $n <= $model['keys']; $n++) {
                if (isset($phoneKeys[$n]) && $phoneKeys[$n]['type'] === 'line') {
                    $hasLine = true;
                    break;
                }
            }
            if (!$hasLine && $model['keys'] >= 1 && !isset($phoneKeys[1])) {
                $phoneKeys[1] = ['type' => 'line', 'target' => '', 'label' => ''];
            }
            for ($n = 1; $n <= $model['keys']; $n++) {
                $k = $phoneKeys[$n] ?? null;
                $line = $k !== null && $k['type'] === 'line';
                $p["Extension_{$n}_"] = $line ? '1' : 'Disabled';
                $p["Short_Name_{$n}_"] = $k !== null ? self::xml($k['label']) : '';
                $p["Extended_Function_{$n}_"] = $line ? '' : self::function($k);
            }
            for ($unit = 1; $unit <= ($model['exp_keys'] > 0 ? $model['exp_max'] : 0); $unit++) {
                $unitKeys = self::keysByPage($ctx['keys'], $unit);
                for ($n = 1; $n <= $model['exp_keys']; $n++) {
                    $p["Unit_{$unit}_Key_{$n}_"] = self::function($unitKeys[$n] ?? null);
                }
            }
        }

        // Model settings from the Phones page: the element name is the label on the phone's web
        // page with underscores (Back Light Timer = Back_Light_Timer), and replaces AiPBX's value.
        foreach (self::extras($ctx) as $name => $value) {
            $name = (string) $name;
            if (self::validXmlName($name)) {
                $p[self::settingName($p, $name)] = self::xml((string) $value, 1024);
            }
        }
        return self::document($p, 'Generated by AiPBX; changes made on the phone are overwritten at the next provisioning.', $notes);
    }

    /**
     * Display language: Dictionary_Server_Script and Language_Selection, which must agree, or
     * English with the reason in a comment of the file.
     *
     * @param list<string> $notes
     * @return array<string, string>
     */
    private static function language(array $ctx, array &$notes): array
    {
        $model = (string) $ctx['model'];
        $firmware = CiscoSpaLocales::firmwareFromUserAgent((string) ($ctx['user_agent'] ?? ''));
        $pick = CiscoSpaLocales::pick((string) $ctx['language'], $model, $firmware);
        $english = ['Dictionary_Server_Script' => '', 'Language_Selection' => 'English'];
        $pattern = 'spa' . CiscoSpaLocales::series($model) . '_';
        if ($pick['state'] === 'english') {
            return $english;
        }
        $base = (string) ($ctx['provision_base'] ?? '');
        if ($pick['state'] !== 'ready' || $base === '') {
            $notes[] = $pick['name'] . ': no ' . $pattern . '<language>_v<release>.xml in the Locales folder, so the phone stays in English.';
            return $english;
        }
        if ($pick['english'] === '') {
            // Without the English set of the same release the phone ignores the other one.
            $notes[] = $pick['name'] . ': no ' . $pattern . 'en_v<release>.xml in the Locales folder, so the phone stays in English.';
            return $english;
        }
        if ($firmware !== '' && $pick['version'] !== $firmware) {
            $notes[] = $pick['name'] . ': dictionary ' . $pick['version'] . ' for firmware ' . $firmware . ' (no exact match in the Locales folder).';
        }
        // Plain HTTP, like the bootstrap: a SPA trusts no public certificate authority, so it cannot
        // fetch over HTTPS. The dictionaries hold no secrets.
        $base = 'http://' . preg_replace('~^https?://~i', '', rtrim($base, '/'));
        $script = 'serv=' . $base . '/provision/;d0=English;x0=' . $pick['english']
            . ';d1=' . $pick['name'] . ';x1=' . $pick['dictionary'] . ';';
        return [
            'Dictionary_Server_Script' => self::xml($script, 1024),
            'Language_Selection' => self::xml($pick['name']),
        ];
    }

    /** Extended function string; $PROXY is filled in by the phone. */
    private static function function(?array $k): string
    {
        if ($k === null) {
            return '';
        }
        $t = self::xml($k['target']);
        // ; and = separate the fields of the function string; $ triggers SPA macro expansion.
        $name = self::xml(str_replace([';', '=', '$'], '', (string) $k['label']));
        return match ($k['type']) {
            'blf' => "fnc=blf+sd+cp;sub={$t}@\$PROXY;ext={$t}@\$PROXY;nme={$name}",
            'speeddial' => "fnc=sd;ext={$t}@\$PROXY;nme={$name}",
            'park' => "fnc=prk;sub={$t}@\$PROXY;nme={$name}",
            'dnd' => 'fnc=dnd',
            default => '',
        };
    }
}
