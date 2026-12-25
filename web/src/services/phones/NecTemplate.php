<?php
require_once __DIR__ . '/PhoneTemplate.php';

/**
 * NEC DT700 / DT800 / DT900 series with SIP firmware (DT710, DT730, DT750,
 * DT820, DT830, DT920, DT930), three files per phone:
 *  - dt-<mac>.cfg        master file (<DT_APPLICATION DATA_FILES=...>, master())
 *  - dt-<mac>-phone.cfg  data file: NEC's XML data format (<DT_PHONE_CONFIG_DATA>
 *                        with one element per group, settings as attributes)
 *  - dt-<mac>-local.cfg  local override file (renderLocal(); uppercase MAC for
 *                        DT800/DT900 models)
 * dt-000000000000.cfg is the shared default file and is not served.
 *
 * The file follows NEC's "Data Configuration File" template for DT700/DT800
 * group by group, with every setting of the template, as a file proven on
 * DT710 (ITL-6DE, firmware 2.3.82.21). The phone checks each value against
 * its schema and rejects the whole file when one is out of range ("XmlConfig:
 * configuration is invalid", then it restarts), so values follow the schema
 * ("SIP Phone 2.3 XML Schema Configuration Parameters"):
 *
 * - network.sntp.address and network.syslog.address take an IP address only;
 *   a name is left out (empty).
 * - line.1.displayname allows no spaces or special characters: the extension.
 * - phone.audio.*.pref: all six codecs get a distinct rank.
 * - network.gmt.offset: whole hours (-12 to +13); daylight saving is off
 *   (dst.start.month 0), as the offset is the zone's current one.
 * - security.admin.password is not written: the phone's admin menu takes
 *   digits only, so the phone keeps its own (6633222 by default).
 *
 * Line ends are LF: the phones read them as well as NEC's CRLF files
 * (checked on DT710, 2026-10-16). Next to the data file the phone reads
 * dt-<mac>-local.cfg, its local override (renderLocal), which carries a
 * version number that must rise with every change (config_version).
 *
 * The boot server (where the phone fetches this file) cannot be set from the
 * file: it comes from DHCP or the phone's menu. Keys are not written (the line
 * key layout stays the phone's default).
 */
final class NecTemplate extends PhoneTemplate
{
    /** phone.audio.<name>.pref ranks, PBX codecs first. */
    private const CODECS = ['g722' => 'g722', 'pcma' => 'pcma', 'pcmu' => 'pcmu', 'g729' => 'g729'];
    private const OTHER_CODECS = ['g7221.24kbps', 'g7221.32kbps'];

    private const LANGUAGES = [
        'en' => 'en_UK', 'nl' => 'nl_NL', 'it' => 'it_IT', 'de' => 'de_DE', 'da' => 'da_DK',
        'sv' => 'sv_SE', 'es' => 'es_ES', 'pt' => 'pt_PT', 'fr' => 'fr_BE',
    ];

    /** log.level.<area> of the local override file. */
    private const LOG_AREAS = ['cc', 'ept', 'app', 'pm', 'sntp', 'pdir', 'ch', 'cfg', 'net', 'rtpt', 'lldp', 'prof',
        'dot1x', 'crypto', 'opt', 'kmgr', 'wsmgr', 'csta', 'stup', 'usb', 'vpn'];

    /**
     * Models whose firmware requests dt-<UPPERCASE_MAC>-local.cfg over FTP/TFTP
     * and never falls back to lowercase (measured on NEC DT820 firmware 4.3.36.18;
     * DT900 5.3.x shares the same DT800/DT900 SIP configuration pipeline).
     */
    private const UPPERCASE_LOCAL_MAC_MODELS = [
        'nec-dt820' => true,
        'nec-dt830' => true,
        'nec-dt920' => true,
        'nec-dt930' => true,
    ];

    public function vendor(): string
    {
        return 'nec';
    }

    public function macFromFile(string $file): string
    {
        if (preg_match('/^dt-0{12}\.cfg$/iD', $file)) {
            return '';
        }
        return preg_match('/^dt-([0-9a-f]{12})(?:-phone|-local)?\.cfg$/iD', $file, $m) ? PhoneModels::normalizeMac($m[1]) : '';
    }

    /** Master file, data file, local override file, in the order the phone reads them. */
    public function exportFiles(string $mac, string $model = ''): array
    {
        $lower = strtolower($mac);
        $localMac = isset(self::UPPERCASE_LOCAL_MAC_MODELS[$model]) ? strtoupper($lower) : $lower;
        return ['dt-' . $lower . '.cfg', 'dt-' . $lower . '-phone.cfg', 'dt-' . $localMac . '-local.cfg'];
    }

    public function supportsExtraSettings(): bool
    {
        return true;
    }

    public function renderFile(string $file, array $ctx): string
    {
        if (preg_match('/-local\.cfg$/iD', $file)) {
            return $this->renderLocal($ctx);
        }
        return preg_match('/-phone\.cfg$/iD', $file) ? $this->render($ctx) : self::master((string) $ctx['mac']);
    }

    /**
     * dt-<mac>.cfg is the phone's MASTER file (as NEC's dt-000000000000.cfg):
     * it names the data file. A DT710 read the settings file under this name as
     * a master file without data files ("data config file name is unavailable")
     * and applied only its local override file, so daylight saving, codecs,
     * language and telnet of the data file never reached it. No FIRMWARE_VERSION:
     * the phone skips the firmware download.
     */
    public static function master(string $mac): string
    {
        $mac = self::xml(strtolower($mac), 12);
        return "<!-- Generated by AiPBX: master file of this phone; its settings are in dt-{$mac}-phone.cfg -->\n"
            . "<DT_APPLICATION DATA_FILES=\"dt-{$mac}-phone.cfg\" />\n";
    }

    public function deviceFile(string $mac): string
    {
        return 'dt-' . $mac . '.cfg';
    }

    public function contentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    public function notifyResync(): string
    {
        // The phone restarts and reads its file again.
        return 'nec-check-sync';
    }

    public function notifyReboot(): string
    {
        return '';
    }

    public function render(array $ctx): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n";
        $xml .= "<!-- Generated by AiPBX; changes made on the phone are overwritten at the next provisioning. -->\n";
        $xml .= "<DT_PHONE_CONFIG_DATA>\n";
        foreach (self::groups($ctx) as $group => $attrs) {
            $xml .= "  <{$group}";
            foreach ($attrs as $name => $value) {
                if (!self::validXmlName((string) $name)) {
                    continue;
                }
                $xml .= " {$name}=\"{$value}\"";
            }
            $xml .= " />\n";
        }
        return $xml . "</DT_PHONE_CONFIG_DATA>\n";
    }

    /**
     * dt-<mac>-local.cfg: the local override file. The phone asks for it after
     * the data file and logs an error when it is missing; its settings win over
     * the data file. Written in the phone's own format (as the phone uploads it)
     * with the same line, SIP and network values, so nothing set on the phone's
     * menu earlier overrides AiPBX's settings.
     *
     * <VERSION Version="n"/>: the phone applies the file only when n is higher
     * than the version it applied last, so n is the phone's config_version
     * (PhoneProvisionService::withConfigVersion), raised on every change.
     */
    public function renderLocal(array $ctx): string
    {
        // The keys and order of a local file written by a DT710 (2.3.82.21).
        $g = self::groups($ctx);
        $line = $g['DT_LINE_DATA'];
        unset($line['line.1.secondary.address'], $line['line.1.secondary.port']);
        $attrs = $line + $g['DT_SIP_DATA'] + [
            'phone.voicemail.extension' => $g['DT_PHONE_DATA']['phone.voicemail.extension'],
            'phone.show.registration.name' => $g['DT_PHONE_DATA']['phone.show.registration.name'],
            'security.8021x.enable' => '0',
            'security.8021x.username' => '',
            'security.8021x.password' => '',
        ] + $g['DT_PHONE_NETWORK_DATA'];
        foreach (self::LOG_AREAS as $area) {
            $attrs["log.level.$area"] = '1';
        }
        // The local file wins over the data file, so an extra setting has to be here too.
        foreach (self::extras($ctx) as $name => $value) {
            $resolved = self::settingName($attrs, (string) $name);
            if (!self::validXmlName($resolved)) {
                continue;
            }
            $attrs[$resolved] = self::xml($value, 500);
        }
        $out = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\" ?>\n<PHONE_CONFIG>\n<VERSION Version=\"" . max(1, (int) ($ctx['config_version'] ?? 1)) . "\"/>\n<NEC_Override>\n<DT_PHONE_CONFIG_DATA \n";
        foreach ($attrs as $name => $value) {
            if (!self::validXmlName((string) $name)) {
                continue;
            }
            $out .= "{$name}=\"{$value}\" \n";
        }
        return rtrim($out, " \n") . " />\n</NEC_Override>\n</PHONE_CONFIG>";
    }

    /** @return array<string, array<string, string>> groups of the data file, in NEC's order */
    private static function groups(array $ctx): array
    {
        $ext = self::xml($ctx['extension'], 31);
        $srtp = max(0, min(2, (int) ($ctx['srtp'] ?? 0)));
        $transport = self::transport($ctx);
        $proxy = self::xml($ctx['proxy'], 255);

        $groups = [
            'DT_LINE_DATA' => [
                'line.1.extension' => $ext,
                'line.1.displayname' => $ext,
                'line.1.primary.address' => self::xml($ctx['server'], 255),
                'line.1.primary.port' => (string) (int) $ctx['port'],
                'line.1.secondary.address' => '',
                'line.1.secondary.port' => '',
                'line.1.outboundproxy.address' => $proxy,
                'line.1.outboundproxy.port' => $proxy !== '' ? (string) (int) $ctx['port'] : '',
                'line.1.authentication.username' => $ext,
                'line.1.authentication.password' => self::xml($ctx['sip_password'], 31),
                // Anything dialled is sent after the inter-digit timeout or #.
                'line.1.digitmap' => 'x.T|[*]x.T|[#]x.T',
                'line.1.digitmap.impossiblematch' => '1',
                'line.1.maxcalls' => '3',
                'line.1.srtp.mode' => (string) $srtp,
                'line.1.srtp.authentication' => '1',
                'line.1.pin.code.hiding' => '0',
                'line.1.sip.ip.mode' => '0',
            ],
            'DT_SIP_DATA' => [
                'sip.reg.expiry' => '300',
                // 1 = UDP, 2 = TCP, 4 = TLS
                'sip.transport' => match ($transport) {
                    'tls' => '4',
                    'tcp' => '2',
                    default => '1',
                },
                'sip.mwi.mode' => '1',
                'sip.prack.mode' => '2',
                'sip.hold.reinvite' => '0',
                'sip.looserouting' => '1',
                'sip.local.port' => '5060',
                'sip.sessiontimer.mode' => '0',
                'sip.sessiontimer.refresh.interval' => '1800',
                'sip.sessiontimer.minse' => '90',
                'sip.subscription.expiry' => '3600',
            ],
            'DT_PHONE_NETWORK_DATA' => [
                'network.sntp.address' => self::ipOnly($ctx['ntp']),
                'network.sntp.address2' => '',
                'network.sntp.address3' => '',
                'network.gmt.offset' => self::wholeHours((int) $ctx['utc_offset']),
                'network.syslog.address' => self::ipOnly($ctx['syslog'] ?? ''),
                'network.syslog.address2' => '',
                'network.syslog.address3' => '',
                'network.syslog.port' => '514',
                'network.syslog.level' => '5',
                'network.lanport.l2.vlan.priority' => '6',
                'network.lanport.l3.callcontrol.priority' => '48',
                'network.lanport.l3.voice.priority' => '46',
                'network.pcport.mode' => '0',
                'network.pcport.speed' => '1',
                'network.pcport.vlan.mode' => '1',
                'network.pcport.vlan.id' => '1',
                'network.pcport.vlan.priority' => '5',
                'network.lldp.mode' => '0',
                'network.lldp.power.priority' => '0',
                'network.rtp.base.port' => '49000',
                'network.srtp.base.port' => '31000',
                'network.ipm.self.port' => '3530',
                'network.http.user.agent.name' => '',
                'network.file.transfer.timeout' => '90',
                'network.vpn.gateway.address' => '',
                'network.vpn.mode' => '0',
                'network.vpn.ip.address' => '',
                'network.nat.keep.alive' => '20',
                'network.nat.port' => '4500',
                'network.ip.mode' => '2',
                'network.ip.preference' => '0',
                'network.ipv6.slaac' => '0',
                'network.tftp.timeout' => '',
            ],
            'DT_PHONE_DST_DATA' => [
                // 0 = no daylight saving: the offset above is the zone's current one.
                'dst.start.month' => '0', 'dst.end.month' => '10',
                'dst.start.dayofmonth' => '0', 'dst.end.dayofmonth' => '0',
                'dst.start.weekday' => '1', 'dst.end.weekday' => '1',
                'dst.start.occurence' => '2', 'dst.end.occurence' => '1',
                'dst.start.last' => '1', 'dst.end.last' => '1',
                'dst.start.change.time' => '120', 'dst.end.change.time' => '180',
                // 0 as well: a DT710 kept adding the hour of an earlier file's
                // rule with dst.start.month 0 alone.
                'dst.time.adjustment' => '0',
            ],
            'DT_PHONE_SECURITY_DATA' => [
                // Keep unauthenticated legacy remote management protocols disabled by default;
                // administrators can still override per model via Extra Settings if debugging.
                'security.telnet.mode' => '0',
                'security.snmp.mode' => '0',
                'security.ipphn.mgr.mode' => '0',
                'security.push.access' => '0',
                'security.push.server.address' => '',
                'security.push.server.port' => '82',
                'security.8021x.enable' => '0',
                'security.usb.access' => '1',
                'security.signed.fw.updates' => '1',
            ],
            'DT_PHONE_DATA' => [
                'phone.voicemail.extension' => self::xml($ctx['voicemail'], 31),
                'phone.show.registration.name' => '1',
                'phone.ring.during.dialing' => '1',
                'phone.dial.firstdigit.timeout' => '60',
                'phone.dial.interdigit.timeout' => '4',
                'phone.dial.openended.timeout' => '4',
                'phone.dial.waitonhook.timeout' => '4',
                'phone.audio.rfc2833.payload' => '96',
                'phone.audio.rfc2833.dtmf.relay' => '0',
            ],
            'DT_PHONE_FEATURE_DATA' => [
                'feature.hotline.support' => '0',
                'feature.dnd.support' => '0',
                'feature.pickup.support' => '0',
                'feature.voicemail.support' => '1',
                'feature.ipdial.support' => '0',
            ],
            'DT_USER_DATA' => [
                'user.lang.value' => self::LANGUAGES[$ctx['language']] ?? 'en_UK',
            ],
        ];

        // Codecs in the PBX's order, then the phone's others: six distinct ranks.
        $rank = 1;
        $prefs = [];
        foreach ($ctx['codecs'] as $c) {
            if (isset(self::CODECS[$c])) {
                $prefs[self::CODECS[$c]] = $rank++;
            }
        }
        foreach ([...array_values(self::CODECS), ...self::OTHER_CODECS] as $name) {
            $prefs[$name] = $prefs[$name] ?? $rank++;
        }
        foreach ($prefs as $name => $p) {
            $groups['DT_PHONE_DATA']["phone.audio.{$name}.pref"] = (string) $p;
        }
        // No user.lang.menu.*: each entry makes the phone fetch <lang>.mo from the
        // file server at boot (9 failed downloads); the menu language itself works without.
        foreach (self::extras($ctx) as $name => $value) {
            $name = (string) $name;
            $target = 'DT_PHONE_DATA';
            foreach ($groups as $group => $attrs) {
                $found = self::settingName($attrs, $name);
                if (array_key_exists($found, $attrs)) {
                    $target = $group;
                    $name = $found;
                    break;
                }
            }
            if (!self::validXmlName($name)) {
                continue;
            }
            $groups[$target][$name] = self::xml($value, 500);
        }
        return $groups;
    }

    /** An IPv4 address, or '' (the phone takes no names here). */
    private static function ipOnly(string $value): string
    {
        $value = trim($value);
        return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $value : '';
    }

    /** network.gmt.offset: whole hours, "+3" / "-5", within -12 .. +13. */
    private static function wholeHours(int $minutes): string
    {
        $h = max(-12, min(13, (int) round($minutes / 60)));
        return ($h < 0 ? '-' : '+') . abs($h);
    }
}
