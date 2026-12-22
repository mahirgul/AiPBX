<?php
require_once __DIR__ . '/PhoneTemplate.php';
require_once __DIR__ . '/GrandstreamKeys.php';

/**
 * Grandstream GXP/GRP: cfg<mac>.xml (also asked as cfg<mac>) in the
 * gs_provision P-value format.
 *
 * Keys: GrandstreamKeys knows where each model keeps them.
 */
final class GrandstreamTemplate extends PhoneTemplate
{
    /** Models the vendor has no template for (GXP17xx) get their first keys only, on the P-values of the older GXP models. */
    public const LEGACY_KEYS = 7;

    /** Key modes of those models. */
    private const KEY_MODES = ['speeddial' => 0, 'blf' => 1, 'park' => 9];

    /**
     * P-value base of accounts 2 to 4 (account 2: P401 active, P402 server, … P417 name), from
     * Grandstream's P-value list for GXP/GRP. Not yet confirmed on a real phone.
     */
    private const ACCOUNT_BASE = [2 => 400, 3 => 500, 4 => 600];

    /** RTP payload numbers in P57…P62. */
    private const CODECS = ['pcmu' => 0, 'pcma' => 8, 'g722' => 9, 'g729' => 18, 'opus' => 123];

    public function vendor(): string
    {
        return 'grandstream';
    }

    public function macFromFile(string $file): string
    {
        return preg_match('/^cfg([0-9a-f]{12})(\.xml)?$/i', $file, $m) ? PhoneModels::normalizeMac($m[1]) : '';
    }

    public function deviceFile(string $mac): string
    {
        return 'cfg' . $mac . '.xml';
    }

    public function contentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    public function notifyResync(): string
    {
        return 'grandstream-check-cfg';
    }

    public function notifyReboot(): string
    {
        // Grandstream reboots after the check-sync download anyway.
        return '';
    }

    public function supportsExtraSettings(): bool
    {
        return true;
    }

    public function render(array $ctx): string
    {
        $tls = $ctx['transport'] === 'tls';
        $server = self::clean($ctx['server'], 255) . ':' . (int) $ctx['port'];
        $p = [
            'P271' => '1',                                     // account 1 active
            'P270' => self::clean($ctx['extension']),          // account name
            'P47' => $server,                                  // SIP server
            'P48' => $ctx['proxy'] !== '' ? self::clean($ctx['proxy'], 255) . ':' . (int) $ctx['port'] : '', // outbound proxy
            'P35' => self::clean($ctx['extension']),           // SIP user ID
            'P36' => self::clean($ctx['extension']),           // authenticate ID
            'P34' => self::clean($ctx['sip_password'], 128),   // authenticate password
            'P3' => self::clean($ctx['display_name']),         // display name
            'P33' => self::clean($ctx['voicemail']),           // voicemail access number
            'P130' => ['udp' => '0', 'tcp' => '1', 'tls' => '2'][$ctx['transport']] ?? '0', // transport: 0 UDP, 1 TCP, 2 TLS
            'P183' => (string) (int) $ctx['srtp'],             // SRTP: 0 off, 1 optional, 2 forced
            'P30' => self::clean($ctx['ntp'], 255),            // NTP server
            'P64' => 'customize',                              // time zone: custom POSIX rule in P246
            'P246' => self::posixTz((int) $ctx['utc_offset']),
            'P1362' => self::clean($ctx['language'], 5),       // display language
            'P1347' => self::clean($ctx['pickup_prefix']),     // BLF call-pickup prefix
            'P2' => self::clean($ctx['admin_password'], 128),  // web admin password
        ];

        // Accounts 2 to 4: device-only extensions of line keys.
        foreach ($ctx['accounts'] ?? [] as $n => $account) {
            $base = self::ACCOUNT_BASE[(int) $n] ?? null;
            if ($base === null) {
                continue;
            }
            $p['P' . ($base + 1)] = '1';                                       // account active
            $p['P' . ($base + 17)] = self::clean($account['extension']);       // account name
            $p['P' . ($base + 2)] = $server;                                   // SIP server
            $p['P' . ($base + 3)] = $p['P48'];                                 // outbound proxy
            $p['P' . ($base + 4)] = self::clean($account['extension']);        // SIP user ID
            $p['P' . ($base + 5)] = self::clean($account['extension']);        // authenticate ID
            $p['P' . ($base + 6)] = self::clean($account['sip_password'], 128);
            $p['P' . ($base + 7)] = self::clean($account['display_name']);
            $p['P' . ($base + 26)] = self::clean($ctx['voicemail']);           // voicemail access number
            $p['P' . ($base + 48)] = $p['P130'];                               // transport
            $p['P' . ($base + 43)] = $p['P183'];                               // SRTP
        }

        $slot = 57;
        foreach ($ctx['codecs'] as $codec) {
            if (isset(self::CODECS[$codec]) && $slot <= 62) {
                $p['P' . $slot++] = (string) self::CODECS[$codec];
            }
        }

        if (!empty($ctx['keys'])) {
            if (GrandstreamKeys::layout($ctx['model']) === null) {
                $p += self::legacyKeys(self::keysByPage($ctx['keys'], 0));
            }
            for ($page = 0; $page < PhoneModels::pageCount($ctx['model']); $page++) {
                foreach (GrandstreamKeys::settings($ctx['model'], $page, self::keysByPage($ctx['keys'], $page)) as $name => $value) {
                    $p[$name] = self::clean($value);
                }
            }
        }

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<!-- Generated by AiPBX; changes made on the phone are overwritten at the next provisioning. -->\n";
        $xml .= "<gs_provision version=\"1\">\n  <mac>" . $ctx['mac'] . "</mac>\n  <config version=\"1\">\n";
        foreach (self::extras($ctx) as $name => $value) {
            $p[self::settingName($p, $name)] = self::clean($value, 500);
        }
        foreach ($p as $name => $value) {
            $xml .= "    <{$name}>" . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</{$name}>\n";
        }
        return $xml . "  </config>\n</gs_provision>\n";
    }

    /** @return array<string, string> */
    private static function legacyKeys(array $keys): array
    {
        $p = [];
        for ($i = 0; $i < self::LEGACY_KEYS; $i++) {
            $k = $keys[$i + 1] ?? null;
            $mode = $k !== null ? (self::KEY_MODES[$k['type']] ?? null) : null;
            $p['P' . (323 + $i)] = $mode === null ? '0' : (string) $mode;
            $p['P' . (301 + 3 * $i)] = '0';
            $p['P' . (302 + 3 * $i)] = $mode === null ? '' : self::clean($k['label']);
            $p['P' . (303 + 3 * $i)] = $mode === null ? '' : self::clean($k['target']);
        }
        return $p;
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
