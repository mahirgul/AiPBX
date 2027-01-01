<?php
require_once __DIR__ . '/PhoneTemplate.php';
require_once __DIR__ . '/FanvilTime.php';
require_once __DIR__ . '/FanvilLayout.php';

/**
 * Fanvil IP phones:
 *  - Modern V-series (V61–V67), X30x, XU/X-V2, X1S, X7/X7A/X7C, X210/X210i, H2U/H2U-V2,
 *    and W-series Wi-Fi handsets (W610W/W611W/W620W): <sysConf> XML served as <mac>.cfg
 *    (and <mac>.xml for W-series handsets).
 *  - Classic pre-2019 X-series (X3S/X3G/X4/X5S/X6) and H3/H5 hotel phones:
 *    <VOIP_CONFIG_FILE> XML served as <mac>.cfg.
 *
 * Function keys: Type 1 = memory key ("<number>@<account>/<subtype>": b = BLF, f = speed dial,
 * c = call park), Type 2 = line ("SIP<account>"), Type 3 = key event ("F_DND"), Type 0 = none.
 */
final class FanvilTemplate extends PhoneTemplate
{
    public function vendor(): string
    {
        return 'fanvil';
    }

    public function macFromFile(string $file): string
    {
        return preg_match('/^([0-9a-f]{12})\.(?:cfg|xml)$/iD', $file, $m) ? PhoneModels::normalizeMac($m[1]) : '';
    }

    public function deviceFile(string $mac): string
    {
        return $mac . '.cfg';
    }

    public function exportFiles(string $mac, string $model = ''): array
    {
        $files = [$mac . '.cfg'];
        if ($model !== '' && FanvilLayout::profile($model)['xml_file']) {
            $files[] = $mac . '.xml';
        }
        return $files;
    }

    public function contentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    public function notifyResync(): string
    {
        return 'fanvil-check-cfg';
    }

    public function notifyReboot(): string
    {
        return 'fanvil-reboot';
    }

    public function supportsExtraSettings(): bool
    {
        return true;
    }

    /** 0: backlight never dims or turns off (<phone><display><BacklightOffTime>). */
    public function alwaysOnDisplay(): array
    {
        return ['phone.display.BacklightOffTime' => '0'];
    }

    /**
     * Fanvil LDAP phonebook (<phone><ldap index="1">): searched from the Directory/Phonebook
     * menu and queried on incoming/outgoing calls for caller-name display.
     */
    public function ldapPhonebook(array $book): array
    {
        return [
            'phone.ldap.1.Title' => self::ldapLabel($book['name']) ?: 'AiPBX',
            'phone.ldap.1.Server' => $book['host'],
            'phone.ldap.1.port' => '389',
            'phone.ldap.1.Base' => $book['base'],
            'phone.ldap.1.UseSSL' => '0',
            'phone.ldap.1.Version' => '3',
            'phone.ldap.1.CallingLine' => '-1',
            'phone.ldap.1.BindLine' => '-1',
            'phone.ldap.1.InCallSearch' => '1',
            'phone.ldap.1.OutCallSearch' => '1',
            'phone.ldap.1.Authenticate' => '3',
            'phone.ldap.1.Username' => $book['bind_dn'],
            'phone.ldap.1.Password' => $book['password'],
            'phone.ldap.1.TelAttr' => 'telephoneNumber',
            'phone.ldap.1.MobileAttr' => 'mobile',
            'phone.ldap.1.OtherAttr' => 'homePhone',
            'phone.ldap.1.NameAttr' => 'cn',
            'phone.ldap.1.SortAttr' => 'cn',
            'phone.ldap.1.Displayname' => 'cn',
            'phone.ldap.1.NumberFilter' => '(|(telephoneNumber=%)(mobile=%)(homePhone=%))',
            'phone.ldap.1.NameFilter' => '(|(cn=*%*)(sn=*%*))',
            'phone.ldap.1.MaxHits' => '50',
        ];
    }

    public function render(array $ctx): string
    {
        $model = (string) ($ctx['model'] ?? '');
        if (FanvilLayout::isLegacy($model)) {
            return $this->renderLegacy($ctx, $model);
        }
        return $this->renderSysConf($ctx, $model);
    }

    /**
     * Renders modern Fanvil <sysConf> XML (V-series, X30x, XU/X-V2, X1S, X7/X210, H2U, W-series).
     */
    private function renderSysConf(array $ctx, string $model): string
    {
        $profile = FanvilLayout::profile($model);
        $transport = self::transport($ctx);
        $transportCode = FanvilLayout::transportCode($model, $transport);
        $srtp = max(0, min(2, (int) ($ctx['srtp'] ?? 0)));
        $port = (int) ($ctx['port'] ?? 5060);
        $codecs = FanvilLayout::codecList((array) ($ctx['codecs'] ?? []));
        $server = self::clean((string) ($ctx['server'] ?? ''), 255);
        $proxy = self::clean((string) ($ctx['proxy'] ?? ''), 255);
        $voicemail = self::clean((string) ($ctx['voicemail'] ?? ''));
        $pickup = self::clean((string) ($ctx['pickup_prefix'] ?? ''));
        $ownExt = self::clean((string) ($ctx['extension'] ?? ''));
        $ownName = self::clean((string) ($ctx['display_name'] ?? ''));

        $tree = [
            'Version' => '2.0000000000',
            'mm' => [
                'capability' => [
                    'AudioCodecSets' => $codecs,
                ] + ($profile['video'] ? ['VideoCodecSets' => 'H264'] : []),
            ],
            'sip' => [
                'SIPPort' => '5060',
                'NotifyReboot' => '1',
                'line' => [],
            ],
            'phone' => [
                'display' => [
                    'LCDTitle' => $ownName !== '' ? $ownName : $ownExt,
                    'DefaultLanguage' => FanvilLayout::language((string) ($ctx['language'] ?? 'en')),
                ],
                'date' => [
                    'EnableSNTP' => '1',
                    'SNTPServer' => self::clean((string) ($ctx['ntp'] ?? ''), 255),
                    'SNTPTimeout' => '60',
                ] + FanvilTime::settings((string) ($ctx['timezone'] ?? ''), (int) ($ctx['utc_offset'] ?? 0)),
            ],
            'web' => [
                'EnableTelnet' => '0',
                'account' => [
                    1 => [
                        'Name' => 'admin',
                        'Password' => self::clean((string) ($ctx['admin_password'] ?? ''), 128),
                        'Level' => '10',
                    ],
                ],
            ],
        ];

        $own = [
            'extension' => (string) ($ctx['extension'] ?? ''),
            'display_name' => (string) ($ctx['display_name'] ?? ''),
            'sip_password' => (string) ($ctx['sip_password'] ?? ''),
        ];
        foreach ([1 => $own] + ($ctx['accounts'] ?? []) as $n => $account) {
            $n = (int) $n;
            $ext = self::clean((string) $account['extension']);
            $line = [
                'PhoneNumber' => $ext,
                'DisplayName' => self::clean((string) $account['display_name']),
                'SipName' => $ext,
                'RegisterAddr' => $server,
                'RegisterPort' => (string) $port,
                'RegisterUser' => $ext,
                'RegisterPswd' => self::clean((string) $account['sip_password'], 128),
                'RegisterTTL' => '1800',
                'EnableReg' => '1',
            ];
            if ($profile['need_reg']) {
                $line['NeedRegOn'] = '1';
            }
            $line += [
                'ProxyAddr' => $proxy,
                'ProxyPort' => $proxy !== '' ? (string) $port : '',
                'Transport' => $transportCode,
                'EnableOSRTP' => $srtp === 1 ? '1' : '0',
                'MediaCrypto' => (string) $srtp,
                'DTMFMode' => '1',
                'EnableRport' => '1',
                'Subscribe' => '1',
                'MWINum' => $voicemail,
                'PickupNum' => $pickup,
                'VoiceCodecMap' => $codecs,
            ];
            if ($profile['video']) {
                $line['VideoCodecMap'] = 'H264';
            }
            $tree['sip']['line'][$n] = $line;
        }

        $syslog = self::clean((string) ($ctx['syslog'] ?? ''), 255);
        if ($syslog !== '') {
            $tree['log'] = [
                'Level' => 'INFO',
                'OutputDevice' => 'syslog',
                'SyslogTag' => 'platform',
                'SyslogServer' => $syslog,
                'SyslogServerPort' => '514',
            ];
        }

        if (!empty($ctx['keys']) && $profile['dss_mode'] !== 'none') {
            $tree['dsskey'] = self::buildSysConfDssKeys($ctx['keys'], $model, $profile);
        }

        foreach (self::extras($ctx) as $path => $value) {
            self::applyDottedSetting($tree, (string) $path, self::clean((string) $value, 500));
        }

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<!-- Generated by AiPBX; changes made on the phone are overwritten at the next provisioning. -->\n";
        $xml .= "<sysConf>\n";
        $xml .= self::renderXmlTree($tree, 1);
        return $xml . "</sysConf>\n";
    }

    /**
     * Renders legacy pre-2019 Fanvil <VOIP_CONFIG_FILE> XML (X3S/X3G/X4/X5S/X6/H3/H5).
     */
    private function renderLegacy(array $ctx, string $model): string
    {
        $transport = self::transport($ctx);
        $transportCode = FanvilLayout::transportCode($model, $transport);
        $srtp = max(0, min(2, (int) ($ctx['srtp'] ?? 0)));
        $port = (int) ($ctx['port'] ?? 5060);
        $codecs = FanvilLayout::codecList((array) ($ctx['codecs'] ?? []));
        $server = self::clean((string) ($ctx['server'] ?? ''), 255);
        $proxy = self::clean((string) ($ctx['proxy'] ?? ''), 255);
        $voicemail = self::clean((string) ($ctx['voicemail'] ?? ''));
        $pickup = self::clean((string) ($ctx['pickup_prefix'] ?? ''));
        $ownExt = self::clean((string) ($ctx['extension'] ?? ''));
        $ownName = self::clean((string) ($ctx['display_name'] ?? ''));

        $global = [
            'Enable_SNTP' => '1',
            'SNTP_Server' => self::clean((string) ($ctx['ntp'] ?? ''), 255),
            'SNTP_Timeout' => '60',
            'Language' => FanvilLayout::language((string) ($ctx['language'] ?? 'en')),
        ] + FanvilTime::legacySettings((string) ($ctx['timezone'] ?? ''), (int) ($ctx['utc_offset'] ?? 0));

        $phone = [
            'LCD_Title' => $ownName !== '' ? $ownName : $ownExt,
        ];

        $extras = self::extras($ctx);
        $extraSections = [];
        foreach ($extras as $path => $value) {
            $cleanVal = self::clean((string) $value, 500);
            // Translate portable vendor hooks emitted by alwaysOnDisplay() / ldapPhonebook().
            if (strcasecmp((string) $path, 'phone.display.BacklightOffTime') === 0) {
                $phone['Backlight_Off_Time'] = $cleanVal;
                continue;
            }
            if (stripos((string) $path, 'phone.ldap.') === 0) {
                continue;
            }
            $parts = explode('.', (string) $path);
            if (count($parts) === 2 && self::validXmlName($parts[0]) && self::validXmlName($parts[1])) {
                if (strcasecmp($parts[0], 'GLOBAL_CONFIG_MODULE') === 0) {
                    $global[self::settingName($global, $parts[1])] = $cleanVal;
                } elseif (strcasecmp($parts[0], 'PHONE_CONFIG_MODULE') === 0) {
                    $phone[self::settingName($phone, $parts[1])] = $cleanVal;
                } else {
                    $sec = self::settingName($extraSections, $parts[0]);
                    $extraSections[$sec][self::settingName($extraSections[$sec] ?? [], $parts[1])] = $cleanVal;
                }
            }
        }

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<!-- Generated by AiPBX; changes made on the phone are overwritten at the next provisioning. -->\n";
        $xml .= "<VOIP_CONFIG_FILE>\n";
        $xml .= "  <version>2.0002</version>\n";

        $xml .= "  <GLOBAL_CONFIG_MODULE>\n";
        foreach ($global as $k => $v) {
            $xml .= "    <{$k}>" . self::xmlVal($v) . "</{$k}>\n";
        }
        $xml .= "  </GLOBAL_CONFIG_MODULE>\n";

        $xml .= "  <MM_CONFIG_MODULE>\n";
        $xml .= "    <Audio_Codec_Sets>" . self::xmlVal($codecs) . "</Audio_Codec_Sets>\n";
        $xml .= "  </MM_CONFIG_MODULE>\n";

        $xml .= "  <MMI_CONFIG_MODULE>\n";
        $xml .= "    <Enable_Telnet>0</Enable_Telnet>\n";
        $xml .= "    <MMI_Account>\n";
        $xml .= "      <MMI_Account_Entry>\n";
        $xml .= "        <ID>Account1</ID>\n";
        $xml .= "        <Name>admin</Name>\n";
        $xml .= "        <Password>" . self::xmlVal(self::clean((string) ($ctx['admin_password'] ?? ''), 128)) . "</Password>\n";
        $xml .= "        <Level>10</Level>\n";
        $xml .= "      </MMI_Account_Entry>\n";
        $xml .= "    </MMI_Account>\n";
        $xml .= "  </MMI_CONFIG_MODULE>\n";

        $own = [
            'extension' => (string) ($ctx['extension'] ?? ''),
            'display_name' => (string) ($ctx['display_name'] ?? ''),
            'sip_password' => (string) ($ctx['sip_password'] ?? ''),
        ];
        $xml .= "  <SIP_CONFIG_MODULE>\n";
        $xml .= "    <SIP_Line_List>\n";
        foreach ([1 => $own] + ($ctx['accounts'] ?? []) as $n => $account) {
            $n = (int) $n;
            $ext = self::clean((string) $account['extension']);
            $xml .= "      <SIP_Line_List_Entry>\n";
            $xml .= "        <ID>SIP{$n}</ID>\n";
            $xml .= "        <Phone_Number>" . self::xmlVal($ext) . "</Phone_Number>\n";
            $xml .= "        <Display_Name>" . self::xmlVal(self::clean((string) $account['display_name'])) . "</Display_Name>\n";
            $xml .= "        <Sip_Name>" . self::xmlVal($ext) . "</Sip_Name>\n";
            $xml .= "        <Register_Addr>" . self::xmlVal($server) . "</Register_Addr>\n";
            $xml .= "        <Register_Port>{$port}</Register_Port>\n";
            $xml .= "        <Proxy_Addr>" . self::xmlVal($proxy) . "</Proxy_Addr>\n";
            $xml .= "        <Proxy_Port>" . ($proxy !== '' ? $port : '') . "</Proxy_Port>\n";
            $xml .= "        <Register_User>" . self::xmlVal($ext) . "</Register_User>\n";
            $xml .= "        <Register_Pswd>" . self::xmlVal(self::clean((string) $account['sip_password'], 128)) . "</Register_Pswd>\n";
            $xml .= "        <Register_TTL>1800</Register_TTL>\n";
            $xml .= "        <Enable_Reg>1</Enable_Reg>\n";
            $xml .= "        <Transport>{$transportCode}</Transport>\n";
            $xml .= "        <Media_Crypto>{$srtp}</Media_Crypto>\n";
            $xml .= "        <DTMF_Mode>1</DTMF_Mode>\n";
            $xml .= "        <Subscribe>1</Subscribe>\n";
            $xml .= "        <MWI_Num>" . self::xmlVal($voicemail) . "</MWI_Num>\n";
            $xml .= "        <Pickup_Num>" . self::xmlVal($pickup) . "</Pickup_Num>\n";
            $xml .= "        <Voice_Codec_Map>" . self::xmlVal($codecs) . "</Voice_Codec_Map>\n";
            $xml .= "      </SIP_Line_List_Entry>\n";
        }
        $xml .= "    </SIP_Line_List>\n";
        $xml .= "  </SIP_CONFIG_MODULE>\n";

        $syslog = self::clean((string) ($ctx['syslog'] ?? ''), 255);
        if ($syslog !== '') {
            $xml .= "  <AAA_CONFIG_MODULE>\n";
            $xml .= "    <Enable_Syslog>1</Enable_Syslog>\n";
            $xml .= "    <Syslog_address>" . self::xmlVal($syslog) . "</Syslog_address>\n";
            $xml .= "    <Syslog_port>514</Syslog_port>\n";
            $xml .= "  </AAA_CONFIG_MODULE>\n";
        }

        $xml .= "  <PHONE_CONFIG_MODULE>\n";
        foreach ($phone as $k => $v) {
            $xml .= "    <{$k}>" . self::xmlVal($v) . "</{$k}>\n";
        }
        if (!empty($ctx['keys'])) {
            $modelMeta = PhoneModels::get($model) ?? ['keys' => 0];
            $keys = self::keysByPage($ctx['keys'], 0);
            $xml .= "    <Function_Key>\n";
            for ($pos = 1; $pos <= $modelMeta['keys']; $pos++) {
                [$type, $value, $title] = self::keyEntry($keys[$pos] ?? null);
                $xml .= "      <Function_Key_Entry>\n";
                $xml .= "        <ID>Fkey{$pos}</ID>\n";
                $xml .= "        <Type>{$type}</Type>\n";
                $xml .= "        <Value>" . self::xmlVal($value) . "</Value>\n";
                $xml .= "        <Title>" . self::xmlVal($title) . "</Title>\n";
                $xml .= "      </Function_Key_Entry>\n";
            }
            $xml .= "    </Function_Key>\n";
        }
        $xml .= "  </PHONE_CONFIG_MODULE>\n";

        foreach ($extraSections as $sec => $entries) {
            $xml .= "  <{$sec}>\n";
            foreach ($entries as $k => $v) {
                $xml .= "    <{$k}>" . self::xmlVal($v) . "</{$k}>\n";
            }
            $xml .= "  </{$sec}>\n";
        }

        return $xml . "</VOIP_CONFIG_FILE>\n";
    }

    /**
     * Builds <dsskey> child tree for modern <sysConf> models.
     *
     * @param list<array<string, mixed>> $rawKeys
     * @param array{format: string, tls_code: string, need_reg: bool, xml_file: bool, video: bool, dss_mode: string, top: int, per_page: int} $profile
     * @return array<string, mixed>
     */
    private static function buildSysConfDssKeys(array $rawKeys, string $model, array $profile): array
    {
        $total = (PhoneModels::get($model) ?? ['keys' => 0])['keys'];
        if ($total <= 0) {
            return [];
        }
        $keys = self::keysByPage($rawKeys, 0);
        $dss = [];

        if ($profile['dss_mode'] === 'side') {
            $fkeys = [];
            for ($pos = 1; $pos <= $total; $pos++) {
                $fkeys[$pos] = self::fkeyNode($keys[$pos] ?? null);
            }
            $dss['dssSide'] = [1 => ['Fkey' => $fkeys]];
            return $dss;
        }

        if ($profile['dss_mode'] === 'split' && $profile['top'] > 0) {
            $topCount = min($profile['top'], $total);
            $sideKeys = [];
            for ($pos = 1; $pos <= $topCount; $pos++) {
                $sideKeys[$pos] = self::fkeyNode($keys[$pos] ?? null);
            }
            $dss['dssSide'] = [1 => ['Fkey' => $sideKeys]];

            $remaining = $total - $topCount;
            $perPage = max(1, $profile['per_page']);
            if ($remaining > 0) {
                $pages = (int) ceil($remaining / $perPage);
                $dss['FuncKeyPageNum'] = (string) $pages;
                $internal = [];
                for ($p = 1; $p <= $pages; $p++) {
                    $pageKeys = [];
                    for ($slot = 1; $slot <= $perPage; $slot++) {
                        $pos = $topCount + ($p - 1) * $perPage + $slot;
                        if ($pos > $total) {
                            break;
                        }
                        $pageKeys[$slot] = self::fkeyNode($keys[$pos] ?? null);
                    }
                    $internal[$p] = ['Fkey' => $pageKeys];
                }
                $dss['internal'] = $internal;
            }
            return $dss;
        }

        // 'internal' paginated mode (V-series, X1S, X7, X7A, H2U).
        $perPage = max(1, $profile['per_page']);
        $pages = (int) ceil($total / $perPage);
        $dss['FuncKeyPageNum'] = (string) $pages;
        $internal = [];
        for ($p = 1; $p <= $pages; $p++) {
            $pageKeys = [];
            for ($slot = 1; $slot <= $perPage; $slot++) {
                $pos = ($p - 1) * $perPage + $slot;
                if ($pos > $total) {
                    break;
                }
                $pageKeys[$slot] = self::fkeyNode($keys[$pos] ?? null);
            }
            $internal[$p] = ['Fkey' => $pageKeys];
        }
        $dss['internal'] = $internal;
        return $dss;
    }

    /** @return array{Type: string, Value: string, Title: string} */
    private static function fkeyNode(?array $k): array
    {
        [$type, $value, $title] = self::keyEntry($k);
        return ['Type' => (string) $type, 'Value' => $value, 'Title' => $title];
    }

    /** @return array{0: int, 1: string, 2: string} [type, value, title] */
    private static function keyEntry(?array $k): array
    {
        if ($k === null) {
            return [0, '', ''];
        }
        $target = self::clean((string) ($k['target'] ?? ''));
        $acct = max(1, (int) ($k['account'] ?? 1));
        [$type, $value] = match ($k['type'] ?? '') {
            'blf' => [1, "{$target}@{$acct}/b"],
            'speeddial' => [1, "{$target}@{$acct}/f"],
            'park' => [1, "{$target}@{$acct}/c"],
            'line' => [2, "SIP{$acct}"],
            'dnd' => [3, 'F_DND'],
            default => [0, ''],
        };
        return [$type, $value, $type === 0 ? '' : self::clean((string) ($k['label'] ?? ''))];
    }

    /**
     * Merges a dotted path (e.g. "phone.display.BacklightOffTime" or "sip.line.1.RegisterTTL")
     * into the <sysConf> tree, replacing matching keys case-insensitively without duplicates.
     *
     * @param array<string|int, mixed> $tree
     */
    private static function applyDottedSetting(array &$tree, string $path, string $value): void
    {
        $parts = explode('.', $path);
        if (count($parts) < 2) {
            return;
        }
        $last = count($parts) - 1;
        // Validate every segment: XML element names, or positive integer index for non-first/non-last segments.
        foreach ($parts as $i => $seg) {
            if ($seg === '') {
                return;
            }
            if ($i > 0 && $i < $last && ctype_digit($seg)) {
                if ((int) $seg < 1 || (int) $seg > 999) {
                    return;
                }
                continue;
            }
            if (!self::validXmlName($seg)) {
                return;
            }
        }
        $cursor = &$tree;
        for ($i = 0; $i < $last; $i++) {
            $seg = $parts[$i];
            $key = ($i > 0 && ctype_digit($seg)) ? (int) $seg : self::settingName($cursor, $seg);
            if (isset($cursor[$key]) && !is_array($cursor[$key])) {
                return;
            }
            if (!isset($cursor[$key])) {
                $cursor[$key] = [];
            }
            $cursor = &$cursor[$key];
        }
        $leafKey = self::settingName($cursor, $parts[$last]);
        $cursor[$leafKey] = $value;
    }

    /**
     * Renders a nested <sysConf> associative array to indented XML.
     * Arrays whose keys are positive integers render repeated `<tag index="N">…</tag>` elements.
     *
     * @param array<string|int, mixed> $node
     */
    private static function renderXmlTree(array $node, int $depth): string
    {
        $indent = str_repeat('  ', $depth);
        $out = '';
        foreach ($node as $key => $val) {
            $tag = (string) $key;
            if (!self::validXmlName($tag)) {
                continue;
            }
            if (!is_array($val)) {
                $out .= "{$indent}<{$tag}>" . self::xmlVal((string) $val) . "</{$tag}>\n";
                continue;
            }
            if ($val === []) {
                continue;
            }
            if (self::isIndexedMap($val)) {
                ksort($val);
                foreach ($val as $idx => $child) {
                    if (!is_array($child)) {
                        $out .= "{$indent}<{$tag} index=\"{$idx}\">" . self::xmlVal((string) $child) . "</{$tag}>\n";
                        continue;
                    }
                    $out .= "{$indent}<{$tag} index=\"{$idx}\">\n";
                    $out .= self::renderXmlTree($child, $depth + 1);
                    $out .= "{$indent}</{$tag}>\n";
                }
                continue;
            }
            $out .= "{$indent}<{$tag}>\n";
            $out .= self::renderXmlTree($val, $depth + 1);
            $out .= "{$indent}</{$tag}>\n";
        }
        return $out;
    }

    /** @param array<string|int, mixed> $arr */
    private static function isIndexedMap(array $arr): bool
    {
        foreach (array_keys($arr) as $k) {
            if (!is_int($k)) {
                return false;
            }
        }
        return true;
    }

    private static function xmlVal(string $clean): string
    {
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
