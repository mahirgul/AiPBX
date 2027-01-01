<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';
require_once __DIR__ . '/../../src/services/phones/FanvilTemplate.php';

/**
 * Fanvil desk, hotel, and Wi-Fi phone provisioning:
 *  - Modern <sysConf> XML (V61–V67, X301/X303, X1S, XU/X-V2, X7/X210, H2U, W610W–W620W)
 *  - Legacy <VOIP_CONFIG_FILE> XML (X3S/X4/X5S/X6, H3/H5)
 *  - Quarter-hour time zone + recurring by-week DST rules (FanvilTime)
 *  - Multi-account SIP, TLS transport codes (3 on sysConf, 2 on legacy), SRTP, codecs
 *  - Paginated DSS / line / BLF / speed-dial (/f) / call-park (/c) / DND keys
 *  - LDAP phonebook, always-on display, syslog, dotted extra settings, OUI attribution
 */
final class FanvilProvisionTest extends TestCase
{
    private function baseCtx(string $model, array $overrides = []): array
    {
        return $overrides + [
            'mac' => '0c383e112233',
            'model' => $model,
            'extension' => '1001',
            'display_name' => 'Ada Lovelace',
            'sip_password' => 'SipSecret&<1>!',
            'server' => 'pbx.example.com',
            'proxy' => '',
            'port' => 5060,
            'transport' => 'udp',
            'srtp' => 1,
            'codecs' => ['opus', 'g722', 'pcma', 'pcmu'],
            'ntp' => 'pool.ntp.org',
            'syslog' => '',
            'utc_offset' => 60,
            'timezone' => 'Europe/Vienna',
            'language' => 'de',
            'voicemail' => '*97',
            'pickup_prefix' => '*21',
            'admin_password' => 'AdminPass&99',
            'keys' => [],
            'accounts' => [],
            'extra_settings' => [],
            'extra_attributes' => [],
        ];
    }

    public function testEveryFanvilModelHasConsistentLayoutAndAccountCapacity(): void
    {
        $fanvilModels = array_filter(
            PhoneModels::MODELS,
            static fn (array $m): bool => $m['vendor'] === 'fanvil'
        );
        $this->assertGreaterThanOrEqual(50, count($fanvilModels));

        $tpl = new FanvilTemplate();
        foreach (array_keys($fanvilModels) as $key) {
            $this->assertGreaterThanOrEqual(2, PhoneModels::accountCount($key), "{$key} must declare multi-account capacity");
            $xmlStr = $tpl->render($this->baseCtx($key));
            $xml = simplexml_load_string($xmlStr);
            $this->assertNotFalse($xml, "{$key} must render valid XML");
            $expectedRoot = FanvilLayout::isLegacy($key) ? 'VOIP_CONFIG_FILE' : 'sysConf';
            $this->assertSame($expectedRoot, $xml->getName(), $key);
        }

        // CSV/short-name resolution works unambiguously for key Fanvil models.
        foreach ([
            'V64' => 'fanvil-v64',
            'Fanvil V65' => 'fanvil-v65',
            'V62 Pro' => 'fanvil-v62pro',
            'V66 Pro' => 'fanvil-v66pro',
            'X303G' => 'fanvil-x303g',
            'X4U V2' => 'fanvil-x4uv2',
            'X210i' => 'fanvil-x210i',
            'W611W' => 'fanvil-w611w',
            'H2U V2' => 'fanvil-h2uv2',
        ] as $input => $expected) {
            $this->assertSame($expected, PhoneProvisionService::modelFromText($input), $input);
        }
    }

    public function testModernVSeriesRendersMultiAccountTls3CodecsDstAndPaginatedKeys(): void
    {
        $ctx = $this->baseCtx('fanvil-v65', [
            'transport' => 'tls',
            'port' => 5061,
            'srtp' => 2,
            'proxy' => 'proxy.example.com',
            'syslog' => '10.10.0.5',
            'accounts' => [
                2 => ['extension' => '1002', 'display_name' => 'Support & Sales', 'sip_password' => 'Sec2!'],
            ],
            'keys' => [
                ['page' => 0, 'position' => 1, 'type' => 'line', 'target' => '', 'label' => 'Main', 'account' => 1],
                ['page' => 0, 'position' => 2, 'type' => 'line', 'target' => '1002', 'label' => 'Support', 'account' => 2],
                ['page' => 0, 'position' => 3, 'type' => 'blf', 'target' => '1005', 'label' => 'Boss', 'account' => 1],
                ['page' => 0, 'position' => 4, 'type' => 'speeddial', 'target' => '0123456', 'label' => 'Gate', 'account' => 1],
                ['page' => 0, 'position' => 10, 'type' => 'park', 'target' => '701', 'label' => 'Park 1', 'account' => 2],
            ],
        ]);
        $out = (new FanvilTemplate())->render($ctx);
        $xml = simplexml_load_string($out);
        $this->assertNotFalse($xml);

        // Codecs in exact priority order.
        $this->assertSame('OPUS,G722,PCMA,PCMU', (string) $xml->mm->capability->AudioCodecSets);
        $this->assertCount(2, $xml->sip->line);

        // Line 1: TLS = 3 on modern <sysConf>, mandatory SRTP = 2, outbound proxy + codecs.
        $l1 = $xml->sip->line[0];
        $this->assertSame('1', (string) $l1['index']);
        $this->assertSame('3', (string) $l1->Transport);
        $this->assertSame('2', (string) $l1->MediaCrypto);
        $this->assertSame('0', (string) $l1->EnableOSRTP);
        $this->assertSame('proxy.example.com', (string) $l1->ProxyAddr);
        $this->assertSame('5061', (string) $l1->ProxyPort);
        $this->assertSame('*21', (string) $l1->PickupNum);
        $this->assertSame('OPUS,G722,PCMA,PCMU', (string) $l1->VoiceCodecMap);

        // Line 2: secondary account XML-escaped cleanly.
        $l2 = $xml->sip->line[1];
        $this->assertSame('2', (string) $l2['index']);
        $this->assertSame('1002', (string) $l2->RegisterUser);
        $this->assertSame('Support & Sales', (string) $l2->DisplayName);
        $this->assertSame('Sec2!', (string) $l2->RegisterPswd);

        // V65 DSS keys: 45 keys paginated 9 per page across 5 <internal> blocks.
        $this->assertSame('5', (string) $xml->dsskey->FuncKeyPageNum);
        $this->assertCount(5, $xml->dsskey->internal);
        $p1 = $xml->dsskey->internal[0]->Fkey;
        $this->assertCount(9, $p1);
        $this->assertSame('2', (string) $p1[0]->Type);
        $this->assertSame('SIP1', (string) $p1[0]->Value);
        $this->assertSame('SIP2', (string) $p1[1]->Value);
        $this->assertSame('1005@1/b', (string) $p1[2]->Value);
        $this->assertSame('0123456@1/f', (string) $p1[3]->Value, 'Fanvil speed dial uses /f subtype');
        $this->assertSame('0', (string) $p1[4]->Type, 'unused key is cleared');
        // Position 10 lands on page 2 slot 1 with account 2.
        $p2 = $xml->dsskey->internal[1]->Fkey;
        $this->assertSame('1', (string) $p2[0]->Type);
        $this->assertSame('701@2/c', (string) $p2[0]->Value);

        // Syslog and security hardening.
        $this->assertSame('syslog', (string) $xml->log->OutputDevice);
        $this->assertSame('10.10.0.5', (string) $xml->log->SyslogServer);
        $this->assertSame('0', (string) $xml->web->EnableTelnet);
        $this->assertSame('AdminPass&99', (string) $xml->web->account[0]->Password);

        // Europe/Vienna: standard winter offset UTC+1 = quarter-hour 4 + weekly DST rule.
        $this->assertSame('4', (string) $xml->phone->date->TimeZone);
        $this->assertSame('UTC+1', (string) $xml->phone->date->TimeZoneName);
        $this->assertSame('2', (string) $xml->phone->date->EnableDST);
        $this->assertSame('3', (string) $xml->phone->date->DSTStartMon);
        $this->assertSame('5', (string) $xml->phone->date->DSTStartWeek);
        $this->assertSame('0', (string) $xml->phone->date->DSTStartWday);
        $this->assertSame('10', (string) $xml->phone->date->DSTEndMon);
    }

    public function testSplitScreenModelsPutTopLineKeysInDssSideAndSideScreenInInternal(): void
    {
        $ctx = $this->baseCtx('fanvil-x210', [
            'keys' => [
                ['page' => 0, 'position' => 1, 'type' => 'line', 'target' => '', 'label' => 'L1', 'account' => 1],
                ['page' => 0, 'position' => 10, 'type' => 'blf', 'target' => '1010', 'label' => 'Top10', 'account' => 1],
                ['page' => 0, 'position' => 11, 'type' => 'blf', 'target' => '1011', 'label' => 'Side1', 'account' => 1],
                ['page' => 0, 'position' => 43, 'type' => 'speeddial', 'target' => '555', 'label' => 'SideP2', 'account' => 1],
            ],
        ]);
        $xml = simplexml_load_string((new FanvilTemplate())->render($ctx));
        $this->assertNotFalse($xml);

        // Video phone sets H264 video codec.
        $this->assertSame('H264', (string) $xml->mm->capability->VideoCodecSets);
        $this->assertSame('H264', (string) $xml->sip->line[0]->VideoCodecMap);

        // Top 10 keys in <dssSide index="1">, remaining 96 keys across 3 <internal> pages of 32.
        $this->assertCount(10, $xml->dsskey->dssSide[0]->Fkey);
        $this->assertSame('1010@1/b', (string) $xml->dsskey->dssSide[0]->Fkey[9]->Value);
        $this->assertSame('3', (string) $xml->dsskey->FuncKeyPageNum);
        $this->assertCount(3, $xml->dsskey->internal);
        $this->assertSame('1011@1/b', (string) $xml->dsskey->internal[0]->Fkey[0]->Value);
        $this->assertSame('555@1/f', (string) $xml->dsskey->internal[1]->Fkey[0]->Value);
    }

    public function testWifiHandsetsSupportXmlFileAndNeedRegOn(): void
    {
        $tpl = new FanvilTemplate();
        $this->assertSame('0c383e112233', $tpl->macFromFile('0c383e112233.cfg'));
        $this->assertSame('0c383e112233', $tpl->macFromFile('0c383e112233.xml'));
        $this->assertSame('', $tpl->macFromFile('F0V611W00000.cfg'));
        $this->assertSame(['0c383e112233.cfg', '0c383e112233.xml'], $tpl->exportFiles('0c383e112233', 'fanvil-w611w'));
        $this->assertSame(['0c383e112233.cfg'], $tpl->exportFiles('0c383e112233', 'fanvil-v65'));

        $xml = simplexml_load_string($tpl->render($this->baseCtx('fanvil-w611w')));
        $this->assertNotFalse($xml);
        $this->assertSame('1', (string) $xml->sip->line[0]->EnableReg);
        $this->assertSame('1', (string) $xml->sip->line[0]->NeedRegOn);
    }

    public function testLegacyModelsUseVoipConfigFileXmlAndTlsCode2(): void
    {
        $ctx = $this->baseCtx('fanvil-x3s', [
            'transport' => 'tls',
            'port' => 5061,
            'timezone' => 'Europe/Istanbul',
            'utc_offset' => 180,
            'keys' => [
                ['page' => 0, 'position' => 1, 'type' => 'blf', 'target' => '1002', 'label' => 'Desk', 'account' => 1],
            ],
            'extra_settings' => [
                'phone.display.BacklightOffTime' => '0',
                'GLOBAL_CONFIG_MODULE.SNTP_Timeout' => '120',
            ],
        ]);
        $xml = simplexml_load_string((new FanvilTemplate())->render($ctx));
        $this->assertNotFalse($xml);
        $this->assertSame('VOIP_CONFIG_FILE', $xml->getName());
        $this->assertSame('12', (string) $xml->GLOBAL_CONFIG_MODULE->Time_Zone);
        $this->assertSame('UTC+3', (string) $xml->GLOBAL_CONFIG_MODULE->Time_Zone_Name);
        $this->assertSame('0', (string) $xml->GLOBAL_CONFIG_MODULE->Enable_DST);
        $this->assertSame('120', (string) $xml->GLOBAL_CONFIG_MODULE->SNTP_Timeout);
        $this->assertSame('2', (string) $xml->SIP_CONFIG_MODULE->SIP_Line_List->SIP_Line_List_Entry[0]->Transport);
        $this->assertSame('0', (string) $xml->PHONE_CONFIG_MODULE->Backlight_Off_Time);
        $this->assertSame('1002@1/b', (string) $xml->PHONE_CONFIG_MODULE->Function_Key->Function_Key_Entry[0]->Value);
    }

    public function testLdapAlwaysOnAndDottedExtraOverridesWorkWithoutDuplicateTags(): void
    {
        $tpl = new FanvilTemplate();
        $book = [
            'host' => 'pbx.example.com',
            'base' => 'ou=contacts,dc=aipbx,dc=local',
            'bind_dn' => 'cn=phonebook,dc=aipbx,dc=local',
            'password' => 'LdapSecret!9',
            'name' => 'Rehber',
            'work' => 'Work',
            'mobile' => 'Mobile',
            'other' => 'Other',
        ];
        $extras = array_merge($tpl->alwaysOnDisplay(), $tpl->ldapPhonebook($book), [
            'phone.ldap.1.maxhits' => '25',
            'SIP.LINE.1.REGISTERTTL' => '600',
            'phone.display.BacklightOffTime' => '90',
            'invalid_single_segment' => 'ignored',
            'sip.SIPPort.cannot_descend_into_scalar' => 'ignored',
        ]);

        $out = $tpl->render($this->baseCtx('fanvil-v64', ['extra_settings' => $extras]));
        $xml = simplexml_load_string($out);
        $this->assertNotFalse($xml);

        $this->assertSame('90', (string) $xml->phone->display->BacklightOffTime);
        $this->assertSame('600', (string) $xml->sip->line[0]->RegisterTTL);
        $this->assertSame('5060', (string) $xml->sip->SIPPort, 'scalar leaf protected from nested override');
        $this->assertSame('Rehber', (string) $xml->phone->ldap[0]->Title);
        $this->assertSame('pbx.example.com', (string) $xml->phone->ldap[0]->Server);
        $this->assertSame('LdapSecret!9', (string) $xml->phone->ldap[0]->Password);
        $this->assertSame('25', (string) $xml->phone->ldap[0]->MaxHits);
        $this->assertSame(1, substr_count($out, '<RegisterTTL>'), 'override replaces rather than duplicates tag');
        $this->assertSame(1, substr_count($out, '<MaxHits>'));
    }

    public function testFanvilTimeQuarterHoursAndNonDstZones(): void
    {
        $ist = FanvilTime::settings('Europe/Istanbul', 180, strtotime('2026-06-15 12:00:00 UTC'));
        $this->assertSame('12', $ist['TimeZone']);
        $this->assertSame('UTC+3', $ist['TimeZoneName']);
        $this->assertSame('0', $ist['EnableDST']);

        $ny = FanvilTime::settings('America/New_York', -240, strtotime('2026-06-15 12:00:00 UTC'));
        $this->assertSame('-20', $ny['TimeZone'], 'uses winter standard offset UTC-5 = -20');
        $this->assertSame('UTC-05', $ny['TimeZoneName']);
        $this->assertSame('2', $ny['EnableDST']);
        $this->assertSame('3', $ny['DSTStartMon']);
        $this->assertSame('2', $ny['DSTStartWeek']);
        $this->assertSame('11', $ny['DSTEndMon']);
        $this->assertSame('1', $ny['DSTEndWeek']);

        $kolkata = FanvilTime::settings('Asia/Kolkata', 330, strtotime('2026-06-15 12:00:00 UTC'));
        $this->assertSame('22', $kolkata['TimeZone']);
        $this->assertSame('UTC+5:30', $kolkata['TimeZoneName']);

        $utc = FanvilTime::settings('UTC', 0, strtotime('2026-06-15 12:00:00 UTC'));
        $this->assertSame('0', $utc['TimeZone']);
        $this->assertSame('UCT', $utc['TimeZoneName']);
    }

    public function testOuiAttributionSeparatesFanvilFromGigasetAndAkuvox(): void
    {
        $this->assertSame('fanvil', PhoneModels::guessVendor('0c383e112233', ''));
        $this->assertSame('gigaset', PhoneModels::guessVendor('7c2f80112233', ''));
        $this->assertSame('', PhoneModels::guessVendor('0c1105112233', ''), 'Akuvox OUI is no longer misattributed to Fanvil');
        $this->assertSame('fanvil', PhoneModels::guessVendor('aabbccddeeff', 'Fanvil V65 2.12.21.1 aabbccddeeff'));
    }
}
