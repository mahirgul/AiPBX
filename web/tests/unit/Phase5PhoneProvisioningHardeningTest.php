<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';
require_once __DIR__ . '/../../src/services/PhoneRegionService.php';
require_once __DIR__ . '/../../src/services/PhoneDiscoveryService.php';
require_once __DIR__ . '/../../src/services/PhoneModelSettingsService.php';
require_once __DIR__ . '/../../src/services/PhoneLogService.php';
require_once __DIR__ . '/../../src/services/NetworkServicesService.php';
require_once __DIR__ . '/../../src/services/phones/CiscoFirmware.php';

/**
 * Phase 5 regression suite: desk phone provisioning security, XML well-formedness fuzzing,
 * Gigaset coverage, TFTP/symlink safety, region atomicity/validation, discovery sweep bounds,
 * and lower-triangular Axiomatic Design boundaries.
 */
final class Phase5PhoneProvisioningHardeningTest extends TestCase
{
    private const MAC = '001565ee0001';
    private const EXT = '7751';
    private const USER = 'phase5_prov_user';
    private const CSRF = 'phase5-csrf-token';

    private int $userId = 0;

    protected function setUp(): void
    {
        $_SESSION['csrf_token'] = self::CSRF;
        $_SESSION['user_id'] = 1;
        putenv('PORTAL_DOMAIN=pbx.phase5.example');
        $this->cleanUp();

        $db = getDB();
        $db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
             VALUES (?, '', 'Phase5 User', 'p5@example.com', 'user', ?, 'sip', 'P5-Secret!123', 1)"
        )->execute([self::USER, self::EXT]);
        $this->userId = (int) $db->lastInsertId();
    }

    protected function tearDown(): void
    {
        PrivHelper::$fake = null;
        putenv('PORTAL_DOMAIN');
        putenv('AIPBX_TFTP_DIR');
        putenv('AIPBX_PHONE_LOG');
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM pbx_phone_fetch_log WHERE ip IN ('192.0.2.88', '192.0.2.89')");
        $db->exec("DELETE FROM pbx_phones_waiting WHERE mac LIKE '001565ee%'");
        $db->exec("DELETE FROM pbx_phones WHERE mac LIKE '001565ee%'");
        $db->exec("DELETE FROM pbx_phone_regions WHERE name LIKE 'zz_p5_%'");
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_type IN ('phone_region', 'phone_provision')");
        $db->exec("DELETE FROM sip WHERE id = '" . self::EXT . "'");
        $db->exec("DELETE FROM sys_users WHERE username = '" . self::USER . "'");
        $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('provision_allowed_networks', 'provision_require_token', 'provision_tftp_export', 'provision_tftp_files', 'provision_discovery_networks', 'provision_discovery', 'provision_discovery_sweep', 'provision_discovery_pool', 'provision_discovery_models')");
        resetSystemSettingsCache();
        PhoneRegionService::resetCache();
    }

    private function hostileContext(string $model): array
    {
        return [
            'mac' => self::MAC,
            'model' => $model,
            'extension' => self::EXT,
            'display_name' => "Jürg\" <x>&'\r\n\x00Inject",
            'sip_password' => 'S&<>"' . "\n" . 'Pass123!',
            'server' => '2001:db8::10',
            'proxy' => '2001:db8::20',
            'port' => 5061,
            'transport' => "tls\nevil",
            'srtp' => 2,
            'codecs' => ['g722', 'pcma', 'pcmu'],
            'ntp' => 'pool.ntp.org',
            'syslog' => '192.0.2.5',
            'utc_offset' => 120,
            'timezone' => 'Europe/Berlin',
            'language' => 'de',
            'voicemail' => '*97',
            'pickup_prefix' => '*21',
            'admin_password' => 'Adm&<>"12345678',
            'cisco_load' => 'SIP42.9-4-2SR3-1S',
            'keys' => [
                ['page' => 0, 'position' => 2, 'type' => 'blf', 'target' => '1002', 'label' => 'A;=$PROXY&<>"'],
                ['page' => 0, 'position' => 3, 'type' => 'speeddial', 'target' => '05551234567', 'label' => 'Mob$MA'],
            ],
            'accounts' => [
                2 => ['extension' => '7752', 'display_name' => 'Lobby & <Door>', 'sip_password' => 'Dev&<Pass>2!'],
            ],
            'extra_settings' => [
                '9invalid_leading_digit' => '1',
                'xml_reserved' => 'bad',
                'XMLNS' => 'bad',
                'valid_extra' => "val\"<>&'\nline2",
            ],
            'extra_attributes' => [
                'valid_extra' => ['perm' => 'RW', 'xmlbad' => '1', '9attr' => '2'],
            ],
        ];
    }

    private function assertValidXml(string $xml, string $label): \DOMDocument
    {
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        $errs = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $this->assertTrue($ok, "{$label} produced invalid XML: " . implode('; ', array_map(static fn($e) => trim($e->message), $errs)));
        return $dom;
    }

    public function testAllXmlVendorTemplatesRemainWellFormedUnderHostileInput(): void
    {
        $cases = [
            ['grandstream', 'grandstream-gxp2170'],
            ['snom', 'snom-d865'],
            ['poly', 'poly-vvx450'],
            ['cisco-cm', 'cisco-cm-7962g'],
            ['cisco', 'cisco-spa508g'],
            ['gigaset', 'gigaset-n670'],
            ['nec', 'nec-dt830'],
        ];
        foreach ($cases as [$vendor, $model]) {
            $tpl = PhoneTemplates::forVendor($vendor);
            $this->assertNotNull($tpl);
            $ctx = $this->hostileContext($model);
            foreach ($tpl->exportFiles(self::MAC, $model) as $file) {
                $body = $tpl->renderFile($file, $ctx);
                $this->assertValidXml($body, "{$vendor}/{$file}");
                $this->assertStringNotContainsString('9invalid_leading_digit', $body, "{$vendor} emitted leading-digit XML name");
                $this->assertStringNotContainsString('xml_reserved', $body, "{$vendor} emitted reserved xml* name");
            }
        }
    }

    public function testGigasetTemplateFullCoverage(): void
    {
        $tpl = new GigasetTemplate();
        $this->assertSame('gigaset', $tpl->vendor());
        $this->assertSame(self::MAC . '.xml', $tpl->deviceFile(self::MAC));
        $this->assertSame(self::MAC, $tpl->macFromFile(self::MAC . '.xml'));
        $this->assertSame(self::MAC, $tpl->macFromFile(strtoupper(self::MAC) . '.XML'));
        $this->assertSame('', $tpl->macFromFile(self::MAC . ".xml\n"), '/D must reject trailing newline');
        $this->assertSame('', $tpl->macFromFile(self::MAC . '.cfg'));

        $ctx = $this->hostileContext('gigaset-n670');
        $ctx['transport'] = 'tls';
        $ctx['server'] = 'pbx.phase5.example';
        $ctx['proxy'] = 'proxy.phase5.example';
        $body = $tpl->render($ctx);
        $this->assertValidXml($body, 'gigaset');
        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml);
        $this->assertSame('2', (string) $xml->Account_1->TransportProtocol);
        $this->assertSame('2', (string) $xml->Account_1->SrtpEnable);
        $this->assertSame('proxy.phase5.example', (string) $xml->Account_1->OutboundProxy);
        $this->assertSame('5061', (string) $xml->Account_1->OutboundProxyPort);
        $this->assertSame('7752', (string) $xml->Account_2->Username);
        $this->assertSame('Dev&<Pass>2!', (string) $xml->Account_2->Password);
    }

    public function testVendorSecurityHardeningSrtpIpv6AndPrimaryLinePreservation(): void
    {
        $ctx = $this->hostileContext('cisco-cm-7962g');
        $ctx['transport'] = 'tls';
        $cm = (new CiscoCallManagerTemplate())->render($ctx);
        $this->assertValidXml($cm, 'cisco-cm');
        $this->assertStringContainsString('<webAccess>1</webAccess>', $cm, 'CUCM 1 = disabled');
        $this->assertStringContainsString('<sshAccess>1</sshAccess>', $cm, 'CUCM 1 = disabled');
        $this->assertStringContainsString('<deviceSecurityMode>3</deviceSecurityMode>', $cm);
        $this->assertMatchesRegularExpression('/<line button="1" lineIndex="1">\s*<featureID>9<\/featureID>/', $cm, 'auto-inserts Line 1 when keys omit line');

        $spaCtx = $this->hostileContext('cisco-spa508g');
        $spaCtx['transport'] = 'tls';
        $spa = (new CiscoSpaTemplate())->render($spaCtx);
        $this->assertValidXml($spa, 'cisco-spa');
        $this->assertStringContainsString('<Proxy_1_ ua="na">[2001:db8::10]:5061</Proxy_1_>', $spa);
        $this->assertStringContainsString('<Outbound_Proxy_1_ ua="na">[2001:db8::20]:5061</Outbound_Proxy_1_>', $spa);
        $this->assertStringContainsString('<SRTP_Method_1_ ua="na">s-descriptor</SRTP_Method_1_>', $spa);
        $this->assertStringContainsString('<Secure_Call_Setting_1_ ua="na">Yes</Secure_Call_Setting_1_>', $spa);
        $this->assertStringContainsString('<Secure_Call_Required_1_ ua="na">Yes</Secure_Call_Required_1_>', $spa);
        $this->assertStringContainsString('<Extension_1_ ua="na">1</Extension_1_>', $spa, 'keeps Line 1 on button 1 when keys omit line');
        $this->assertStringNotContainsString('nme=A$PROXY', $spa, '$ must be stripped from SPA extended function label');
        $this->assertStringNotContainsString('nme=Mob$MA', $spa);

        $fanvil = (new FanvilTemplate())->render($this->hostileContext('fanvil-x4u'));
        $this->assertValidXml($fanvil, 'fanvil');
        $this->assertStringContainsString('<MediaCrypto>2</MediaCrypto>', $fanvil);
        $this->assertStringContainsString('<EnableTelnet>0</EnableTelnet>', $fanvil);

        $nec = (new NecTemplate())->render($this->hostileContext('nec-dt830'));
        $this->assertStringContainsString('line.1.srtp.mode="2"', $nec);
        $this->assertStringContainsString('security.telnet.mode="0"', $nec);
        $this->assertStringContainsString('security.ipphn.mgr.mode="0"', $nec);
        $this->assertStringContainsString('security.push.access="0"', $nec);

        $snom = (new SnomTemplate())->render($this->hostileContext('snom-d865'));
        $this->assertStringContainsString('[2001:db8::20]:5061;transport=udp', $snom, 'IPv6 bracketed + invalid transport falls back to udp');
        $this->assertStringContainsString('blf &lt;sip:1002@[2001:db8::10]&gt;|*21', $snom);

        $gs = (new GrandstreamTemplate())->render($this->hostileContext('grandstream-gxp2170'));
        $this->assertStringContainsString('<P47>[2001:db8::10]:5061</P47>', $gs);
        $this->assertStringContainsString('<P48>[2001:db8::20]:5061</P48>', $gs);

        $ylCtx = $this->hostileContext('yealink-t21pe2');
        $ylCtx['extra_settings'] = ['lang.gui' => 'Polski'];
        $yl = (new YealinkTemplate())->render($ylCtx);
        $this->assertStringContainsString("static.lang.gui = Polski\n", $yl, 'YealinkOldFirmware propagates modern extra setting override');
        $this->assertStringContainsString("lang.gui = Polski\n", $yl);
        $this->assertStringNotContainsString('static.lang.gui = German', $yl);
    }

    public function testTrailingNewlineRejectedAcrossRegexBoundaries(): void
    {
        foreach ([
            ['yealink', self::MAC . ".cfg\n"],
            ['grandstream', 'cfg' . self::MAC . ".xml\n"],
            ['fanvil', self::MAC . ".cfg\n"],
            ['snom', 'snom-' . self::MAC . ".xml\n"],
            ['cisco', 'spa' . self::MAC . ".xml\n"],
            ['cisco-cm', 'SEP' . strtoupper(self::MAC) . ".cnf.xml\n"],
            ['poly', self::MAC . ".cfg\n"],
            ['nec', 'dt-' . self::MAC . ".cfg\n"],
            ['gigaset', self::MAC . ".xml\n"],
        ] as [$vendor, $badFile]) {
            $this->assertSame('', PhoneTemplates::forVendor($vendor)->macFromFile($badFile), "{$vendor} accepted trailing newline");
        }
        $this->assertFalse(CiscoFirmware::validLoad("SIP42.9-4-2SR3-1S\n"));
        $this->assertFalse(NetworkServicesService::validTftpName("firmware.bin\n"));
        $this->assertFalse(NetworkServicesService::validTftpName('shell.php'));
        $this->assertFalse(NetworkServicesService::validTftpName('script.sh'));
        $this->assertFalse(NetworkServicesService::validTftpName('noext'));
        $this->assertFalse(NetworkServicesService::validTftpName('a..b.bin'));
    }

    public function testProvisionRequireTokenBlocksTokenlessMacFetchesAndCreateOnlyPreventsOverwrite(): void
    {
        $db = getDB();
        $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['provision_allowed_networks', '192.0.2.0/24']);
        $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['provision_require_token', '1']);
        resetSystemSettingsCache();

        $id = PhoneProvisionService::upsertPhone(0, self::MAC, 'yealink-t46u', $this->userId, '', null, true);
        $phone = PhoneProvisionService::getPhone($id);
        $this->assertNotNull($phone);

        // createOnly must refuse overwriting an existing MAC.
        $threw = false;
        try {
            PhoneProvisionService::upsertPhone(0, self::MAC, 'yealink-t48u', $this->userId, '', null, true);
        } catch (\Exception $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'createOnly=true must refuse overwriting an existing phone');
        $this->assertSame('yealink-t46u', PhoneProvisionService::getPhone($id)['model']);

        // Tokenless MAC request is denied when provision_require_token = 1.
        $noToken = PhoneProvisionService::handleRequest(null, self::MAC . '.cfg', '192.0.2.88', 'Yealink');
        $this->assertSame(403, $noToken['status']);
        $this->assertSame('denied', $noToken['result']);

        // Valid token request still succeeds; trailing newline in filename or token is rejected.
        $ok = PhoneProvisionService::handleRequest($phone['token'], self::MAC . '.cfg', '192.0.2.88', 'Yealink');
        $this->assertSame(200, $ok['status']);
        $this->assertSame(404, PhoneProvisionService::handleRequest($phone['token'], self::MAC . ".cfg\n", '192.0.2.88', 'Yealink')['status']);
        $this->assertSame(404, PhoneProvisionService::handleRequest($phone['token'] . "\n", self::MAC . '.cfg', '192.0.2.88', 'Yealink')['status']);
    }

    public function testAPhoneThatUsedItsOwnUrlIsNotServedByMacNameAnyMore(): void
    {
        $db = getDB();
        $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['provision_allowed_networks', '192.0.2.0/24']);
        $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['provision_require_token', '0']);
        resetSystemSettingsCache();
        $id = PhoneProvisionService::upsertPhone(0, self::MAC, 'yealink-t46u', $this->userId, '', null, true);
        $phone = PhoneProvisionService::getPhone($id);
        $this->assertNotNull($phone);

        // Zero-touch: before the phone uses its own URL, the MAC name works.
        $byMac = PhoneProvisionService::handleRequest(null, self::MAC . '.cfg', '192.0.2.88', 'Yealink');
        $this->assertSame(200, $byMac['status']);

        // An administrator trying the URL in a browser does not switch the phone over.
        $browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
        $this->assertSame(200, PhoneProvisionService::handleRequest($phone['token'], self::MAC . '.cfg', '192.0.2.88', $browser)['status']);
        $this->assertSame(200, PhoneProvisionService::handleRequest(null, self::MAC . '.cfg', '192.0.2.88', 'Yealink')['status']);

        // Once it has used its URL, someone who knows the MAC gets nothing (no SIP password).
        $this->assertSame(200, PhoneProvisionService::handleRequest($phone['token'], self::MAC . '.cfg', '192.0.2.88', 'Yealink')['status']);
        $refused = PhoneProvisionService::handleRequest(null, self::MAC . '.cfg', '192.0.2.89', 'Yealink');
        $this->assertSame(403, $refused['status']);
        $this->assertStringNotContainsString('P5-Secret!123', (string) ($refused['body'] ?? ''));
        $this->assertSame('token_only', $db->query("SELECT result FROM pbx_phone_fetch_log WHERE ip = '192.0.2.89' ORDER BY id DESC LIMIT 1")->fetchColumn());
        $this->assertSame(200, PhoneProvisionService::handleRequest($phone['token'], self::MAC . '.cfg', '192.0.2.88', 'Yealink')['status']);

        // A new URL lets the MAC name work again until the phone uses it.
        PhoneProvisionService::regenerateToken($id, self::CSRF);
        $this->assertSame(200, PhoneProvisionService::handleRequest(null, self::MAC . '.cfg', '192.0.2.88', 'Yealink')['status']);
    }

    public function testRequireTokenCanBeSwitchedOnFromTheSettingsPage(): void
    {
        $tpl = (string) file_get_contents(__DIR__ . '/../../templates/views/phone_regions/index.php');
        $this->assertStringContainsString('name="provision_require_token" value="1"', $tpl);
        foreach (glob(__DIR__ . '/../../lang/*.php') ?: [] as $f) {
            $l = require $f;
            foreach (['phones.require_token', 'phones.require_token_help', 'phones.result_token_only'] as $k) {
                $this->assertNotSame('', trim((string) ($l[$k] ?? '')), basename($f) . " $k");
            }
        }
    }

    public function testRegionValidationRollbackAndDeletedRegionFallback(): void
    {
        foreach ([
            ['sip_server' => 'default'],
            ['sip_server' => 'include'],
            ['sip_server' => 'hostnames'],
            ['sip_server' => 'volatile'],
            ['sip_server' => 'a..b.example.org'],
            ['sip443' => '1', 'sip_server' => 'singlelabel'],
            ['sip443' => '1', 'sip443_sources' => '0.0.0.0/0'],
            ['sip443' => '1', 'sip443_sources' => '::/0'],
        ] as $bad) {
            try {
                PhoneRegionService::validate($bad);
                $this->fail('Accepted unsafe region config: ' . json_encode($bad));
            } catch (\Exception $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        // PrivHelper failure during save() rolls back the DB row cleanly.
        PrivHelper::$fake = static fn(): array => ['success' => false, 'output' => 'nginx refused'];
        $res = PhoneRegionService::save([
            'csrf_token' => self::CSRF,
            'name' => 'zz_p5_rollback',
            'sip443' => '1',
            'sip_server' => 'sip99.phase5.example',
        ]);
        $this->assertFalse($res['success']);
        $count = (int) getDB()->query("SELECT COUNT(*) FROM pbx_phone_regions WHERE name = 'zz_p5_rollback'")->fetchColumn();
        $this->assertSame(0, $count, 'failed sip443 sync must roll back inserted region');

        // Deleted/missing region_id falls back to the default region.
        $fallback = PhoneRegionService::forPhone(['region_id' => 999999]);
        $this->assertSame(PhoneRegionService::defaultId(), (int) ($fallback['id'] ?? 0));
    }

    public function testTftpExportSymlinkRefusalAndSecretForms128CharBoundary(): void
    {
        $tmpRoot = sys_get_temp_dir() . '/aipbx-p5-tftp-' . bin2hex(random_bytes(4));
        $realDir = $tmpRoot . '/real';
        $linkDir = $tmpRoot . '/link';
        mkdir($realDir, 0700, true);
        symlink($realDir, $linkDir);
        try {
            $db = getDB();
            $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['provision_tftp_export', '1']);
            $db->prepare('REPLACE INTO sys_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['provision_tftp_files', json_encode(['kept.cfg'])]);
            resetSystemSettingsCache();

            // Exporting to a symlinked dir must do nothing and must NOT wipe provision_tftp_files.
            $res = PhoneProvisionService::exportTftp($linkDir);
            $this->assertSame(0, $res['written']);
            $this->assertSame(['kept.cfg'], json_decode((string) getSystemSetting('provision_tftp_files', '[]'), true));

            // CiscoFirmware::check() must refuse symlinked manifests.
            $outside = $tmpRoot . '/outside.loads';
            file_put_contents($outside, 'jar42sip.9-4-2ES26.sbn');
            symlink($outside, $realDir . '/SIP42.loads');
            $chk = CiscoFirmware::check('SIP42', $realDir);
            $this->assertSame('missing', $chk['state']);
        } finally {
            @unlink($realDir . '/SIP42.loads');
            @unlink($tmpRoot . '/outside.loads');
            @unlink($linkDir);
            @rmdir($realDir);
            @rmdir($tmpRoot);
        }

        $longPass = str_repeat('P', 140);
        $forms = PhoneProvisionService::secretForms([$longPass]);
        $this->assertContains($longPass, $forms);
        $this->assertContains(str_repeat('P', 128), $forms, '128-char template truncation must be masked');
        $this->assertContains(str_repeat('P', 31), $forms);
    }

    public function testDiscoverySweepNetworksRestrictedToPrivateIpv4AndModelSettingsEnforceLimits(): void
    {
        foreach (['8.8.8.0/24', '127.0.0.0/24', '169.254.169.254/32', '10.0.0.0/16', '2001:db8::/64', "10.0.1.0/24\n10.0.2.0/24\n10.0.3.0/24"] as $badNet) {
            try {
                PhoneDiscoveryService::saveDiscoverySettings(['provision_discovery_networks' => $badNet]);
                $this->fail("Accepted unsafe discovery sweep network: {$badNet}");
            } catch (\Exception $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        // Valid private RFC1918 + CGNAT networks succeed.
        PhoneDiscoveryService::saveDiscoverySettings(['provision_discovery_networks' => "192.168.50.0/24\n100.64.10.0/24"]);
        $this->assertSame("192.168.50.0/24\n100.64.10.0/24", PhoneDiscoveryService::settings()['provision_discovery_networks']);

        // Model settings enforce 64KB cap, leading-digit/xml rejection, and XML line count limit.
        $huge = str_repeat("a = 1\n", 15000);
        $this->assertNotSame([], PhoneModelSettingsService::parse($huge, 'snom-d865')['errors']);
        $tooManyXml = str_repeat("<language>Deutsch</language>\n", 205);
        $this->assertNotSame([], PhoneModelSettingsService::parse($tooManyXml, 'snom-d865')['errors']);
        $this->assertNotSame([], PhoneModelSettingsService::parse('9bad = 1', 'grandstream-gxp2170')['errors']);
        $this->assertNotSame([], PhoneModelSettingsService::parse('xmlbad = 1', 'grandstream-gxp2170')['errors']);
    }

    public function testPhoneLogNegativeCursorClampedAndEuropeanAsciiTransliteration(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'p5log');
        file_put_contents($file, "2026-10-15T11:10:01+03:00 192.0.2.10 info hello\n");
        putenv('AIPBX_PHONE_LOG=' . $file);
        try {
            $st = stat($file);
            $r = PhoneLogService::read('', '', ['ino' => (int) $st['ino'], 'pos' => -500]);
            $this->assertTrue($r['exists']);
            $this->assertCount(1, $r['lines']);
            $this->assertSame('hello', $r['lines'][0]['message']);
        } finally {
            @unlink($file);
        }

        $this->assertSame('Muller Jose Lukasz', toCleanAscii('Müller José Łukasz'));
    }

    public function testAxiomaticDesignDecouplingInPhoneServices(): void
    {
        $regionSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/PhoneRegionService.php');
        $this->assertStringNotContainsString('TransportService.php', $regionSrc);
        $this->assertStringNotContainsString('asterisk_sync.php', $regionSrc);

        $provSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/PhoneProvisionService.php');
        $this->assertStringNotContainsString('ForgotPasswordService.php', $provSrc);
        $this->assertStringNotContainsString('asterisk_sync.php', $provSrc);

        $netsvcSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/NetworkServicesService.php');
        $this->assertStringNotContainsString('ForgotPasswordService.php', $netsvcSrc);
    }
}
