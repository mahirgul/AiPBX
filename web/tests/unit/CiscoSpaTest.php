<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';

/**
 * Cisco SPA300/SPA500 phones: the models, the dial plan, time and tones shared with the
 * Multiplatform phones, the display language from Cisco's dictionaries, and what is refused.
 */
final class CiscoSpaTest extends TestCase
{
    private const EXT = '7721';
    private const MAC = '0022905bd7e6';
    private const UA_514 = 'Cisco/SPA514G-7.6.2b (0022905BD7E6)(CCQ17160UCQ)';

    private static string $sipPassword = '';
    private static string $adminPassword = '';

    private PDO $db;
    private int $userId;
    private string $tftp = '';
    private string $tftpBefore = '';
    private string $zoneBefore = '';

    public static function setUpBeforeClass(): void
    {
        self::$sipPassword = 'S' . bin2hex(random_bytes(6)) . '&<';
        self::$adminPassword = 'A' . bin2hex(random_bytes(5)) . 'z9';
    }

    protected function setUp(): void
    {
        $this->zoneBefore = date_default_timezone_get();
        date_default_timezone_set('Europe/Rome');
        $this->tftpBefore = (string) getenv('AIPBX_TFTP_DIR');
        $this->tftp = sys_get_temp_dir() . '/aipbx-spa-' . bin2hex(random_bytes(4));
        mkdir($this->tftp . '/Locales', 0755, true);
        putenv('AIPBX_TFTP_DIR=' . $this->tftp);

        $this->db = getDB();
        $this->cleanUp();
        $this->setSetting('provision_allowed_networks', '192.0.2.0/24');
        putenv('PORTAL_DOMAIN=pbx.test.example');
        $ins = $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
            VALUES (?, '', ?, ?, 'user', ?, 'sip', ?, 1)");
        $ins->execute(['spatest1', 'Marco Bianchi', 'spa1@example.com', self::EXT, self::$sipPassword]);
        $this->userId = (int) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        putenv('PORTAL_DOMAIN');
        putenv($this->tftpBefore === '' ? 'AIPBX_TFTP_DIR' : 'AIPBX_TFTP_DIR=' . $this->tftpBefore);
        $this->removeTree($this->tftp);
        date_default_timezone_set($this->zoneBefore);
    }

    private function cleanUp(): void
    {
        $this->db->exec('DELETE FROM pbx_phone_fetch_log');
        $this->db->exec('DELETE FROM pbx_phones_waiting');
        $this->db->exec('DELETE FROM pbx_phones');
        $this->db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'phone_provision'");
        $this->db->exec("DELETE FROM sip WHERE id = '" . self::EXT . "'");
        $this->db->exec("DELETE FROM sys_users WHERE username = 'spatest1'");
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'provision\\_%'");
        resetSystemSettingsCache();
    }

    private function removeTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) && !is_link($p) ? $this->removeTree($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$key, $value]);
        resetSystemSettingsCache();
    }

    private function locale(string $name, string $content = '<dictionary/>'): void
    {
        file_put_contents($this->tftp . '/Locales/' . $name, $content);
    }

    private function context(string $model, array $over = []): array
    {
        return $over + [
            'mac' => self::MAC, 'model' => $model, 'extension' => self::EXT,
            'display_name' => 'Marco Bianchi', 'sip_password' => self::$sipPassword,
            'server' => 'pbx.test.example', 'proxy' => '', 'port' => 5060, 'transport' => 'udp', 'srtp' => 0,
            'codecs' => ['g722', 'pcma', 'pcmu'], 'ntp' => 'pool.ntp.org', 'syslog' => '',
            'utc_offset' => 60, 'timezone' => 'Europe/Rome', 'language' => 'it',
            'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => self::$adminPassword,
            'keys' => [], 'accounts' => [], 'provision_base' => 'https://pbx.test.example',
            'user_agent' => self::UA_514,
        ];
    }

    /** @return array<string, string> element => value (and the XML must parse, each setting once). */
    private function parse(string $out): array
    {
        $xml = simplexml_load_string($out);
        $this->assertNotFalse($xml, 'valid XML');
        $this->assertSame('flat-profile', $xml->getName());
        $p = [];
        foreach ($xml->children() as $el) {
            $this->assertArrayNotHasKey($el->getName(), $p, 'each setting once: ' . $el->getName());
            $p[$el->getName()] = (string) $el;
        }
        return $p;
    }

    private function render(string $model, array $over = []): array
    {
        return $this->parse((new CiscoSpaTemplate())->render($this->context($model, $over)));
    }

    // ------------------------------------------------------------ models and profile

    public function testTheSpa500ModelsAreListedWithTheirKeys(): void
    {
        $want = ['cisco-spa501g' => 8, 'cisco-spa502g' => 1, 'cisco-spa504g' => 4, 'cisco-spa508g' => 8,
            'cisco-spa509g' => 12, 'cisco-spa512g' => 1, 'cisco-spa514g' => 4, 'cisco-spa525g' => 5];
        foreach ($want as $key => $keys) {
            $m = PhoneModels::get($key);
            $this->assertNotNull($m, $key);
            $this->assertSame('cisco', $m['vendor'], $key);
            $this->assertSame($keys, $m['keys'], $key);
            $this->assertSame(32, $m['exp_keys'], $key . ': SPA500S');
            $this->assertSame(2, $m['exp_max'], $key);
        }
        $this->assertSame('cisco-spa514g', PhoneProvisionService::modelFromText('Cisco SPA514G'));
        $this->assertSame('cisco-spa514g', PhoneProvisionService::modelFromText('SPA514G'));
        $this->assertSame('cisco', PhoneModels::guessVendor(self::MAC, self::UA_514));
    }

    public function testEverySpaModelRendersAValidProfileWithItsKeys(): void
    {
        foreach (PhoneModels::MODELS as $key => $m) {
            if ($m['vendor'] !== 'cisco') {
                continue;
            }
            $p = $this->render($key, ['keys' => [
                ['page' => 0, 'position' => 2, 'type' => 'blf', 'target' => '1002', 'label' => 'B'],
                ['page' => 1, 'position' => 1, 'type' => 'speeddial', 'target' => '1003', 'label' => 'C'],
            ]]);
            $this->assertSame(self::EXT, $p['User_ID_1_'], $key);
            $this->assertSame('1', $p['Extension_1_'], $key . ': key 1 is the line');
            $this->assertSame($m['keys'] >= 2, isset($p['Extension_2_']), $key);
            $this->assertSame($m['exp_max'] > 0, isset($p['Unit_1_Key_1_']), $key);
            if ($m['exp_max'] > 0) {
                $this->assertSame('fnc=sd;ext=1003@$PROXY;nme=C', $p['Unit_1_Key_1_'], $key);
            }
        }
        $p = $this->render('cisco-spa514g', ['keys' => [['page' => 0, 'position' => 4, 'type' => 'blf', 'target' => '1002', 'label' => 'Anna']]]);
        $this->assertSame('fnc=blf+sd+cp;sub=1002@$PROXY;ext=1002@$PROXY;nme=Anna', $p['Extended_Function_4_']);
        $this->assertArrayNotHasKey('Extension_5_', $p, 'the SPA514G has 4 line keys');
    }

    public function testTheDialPlanLetsItalianNumbersStartWithZero(): void
    {
        $p = $this->render('cisco-spa514g');
        // The factory plan dials "0" at once; AiPBX's waits for the whole number.
        $this->assertSame('([x*#].)', $p['Dial_Plan_1_']);
        $this->assertSame('3', $p['Interdigit_Short_Timer']);
        $this->assertSame('5', $p['Interdigit_Long_Timer']);
    }

    public function testTimeZoneWithDaylightSavingAndItalianTones(): void
    {
        $p = $this->render('cisco-spa514g');
        $this->assertSame('GMT+01:00', $p['Time_Zone'], 'the standard offset, not the summer one');
        $this->assertSame('Yes', $p['Daylight_Saving_Time_Enable']);
        $this->assertSame('start=3/-1/7/2;end=10/-1/7/3;save=1', $p['Daylight_Saving_Time_Rule']);
        $this->assertSame('24hr', $p['Time_Format']);
        $this->assertSame('day/month', $p['Date_Format']);
        $this->assertSame('pool.ntp.org', $p['Primary_NTP_Server']);
        $this->assertSame('425@-19;10(.2/.2/1,.6/1/1)', $p['Dial_Tone']);
        $this->assertSame('425@-19;10(.5/.5/1)', $p['Busy_Tone']);

        $us = $this->render('cisco-spa514g', ['timezone' => 'America/Chicago', 'utc_offset' => -360, 'language' => 'en']);
        $this->assertSame('GMT-06:00', $us['Time_Zone']);
        $this->assertSame('12hr', $us['Time_Format']);
        $this->assertArrayNotHasKey('Dial_Tone', $us, 'the phone keeps its own');
        $this->assertSame('English', $us['Language_Selection']);
    }

    // ------------------------------------------------------------ language

    public function testItalianNeedsTheDictionaryAndTheEnglishOneOrStaysEnglishWithTheReason(): void
    {
        $out = (new CiscoSpaTemplate())->render($this->context('cisco-spa514g'));
        $p = $this->parse($out);
        $this->assertSame('English', $p['Language_Selection'], 'Italian alone would change nothing on the phone');
        $this->assertSame('', $p['Dictionary_Server_Script']);
        $this->assertStringContainsString('no spa50x_30x_<language>_v<release>.xml in the Locales folder', $out);

        // The SPA525G2's family is not the SPA514G's.
        $this->locale('spa525_it_v762.xml');
        $this->locale('spa525_en_v762.xml');
        $this->assertSame('English', $this->render('cisco-spa514g')['Language_Selection']);

        // Italian without the English set of the same release: still English, and the file says why.
        $this->locale('spa50x_30x_it_v756.xml');
        $this->locale('spa50x_30x_it_v762.xml');
        $out = (new CiscoSpaTemplate())->render($this->context('cisco-spa514g'));
        $this->assertSame('English', $this->parse($out)['Language_Selection']);
        $this->assertStringContainsString('no spa50x_30x_en_v<release>.xml in the Locales folder', $out);

        $this->locale('spa50x_30x_en_v756.xml');
        $this->locale('spa50x_30x_en_v762.xml');
        $out = (new CiscoSpaTemplate())->render($this->context('cisco-spa514g'));
        $p = $this->parse($out);
        $this->assertSame('Italian', $p['Language_Selection'], 'the same name as d1');
        $this->assertSame('serv=http://pbx.test.example/provision/;d0=English;x0=spa50x_30x_en_v762.xml;d1=Italian;x1=spa50x_30x_it_v762.xml;', $p['Dictionary_Server_Script'], 'the phone runs 7.6.2, and fetches over plain HTTP: it trusts no public CA');
        $this->assertStringNotContainsString('stays in English', $out);

        // An older firmware gets the release closest to it, and the file notes the mismatch.
        $out = (new CiscoSpaTemplate())->render($this->context('cisco-spa514g', ['user_agent' => 'Cisco/SPA514G-7.5.9 (0022905BD7E6)']));
        $this->assertStringContainsString('x0=spa50x_30x_en_v756.xml;d1=Italian;x1=spa50x_30x_it_v756.xml;', $this->parse($out)['Dictionary_Server_Script']);
        $this->assertStringContainsString('dictionary 7.5.6 for firmware 7.5.9', $out);

        $this->assertStringContainsString('x1=spa525_it_v762.xml;', $this->render('cisco-spa525g', ['user_agent' => 'Cisco/SPA525G2-7.6.2'])['Dictionary_Server_Script']);
    }

    public function testReleaseNamesAndFirmwareFromTheUserAgent(): void
    {
        $this->assertSame('7.6.2', CiscoSpaLocales::releaseVersion('762'));
        $this->assertSame('7.4.10', CiscoSpaLocales::releaseVersion('7410'));
        $this->assertSame('7.6.0', CiscoSpaLocales::releaseVersion('760'));
        $this->assertSame('7.6.2', CiscoSpaLocales::firmwareFromUserAgent(self::UA_514));
        $this->assertSame('7.5.5', CiscoSpaLocales::firmwareFromUserAgent('Cisco/SPA303-7.5.5'));
        $this->assertSame('7.6.2', CiscoSpaLocales::firmwareFromUserAgent('Cisco/SPA525G2-7.6.2'));
        $this->assertSame('', CiscoSpaLocales::firmwareFromUserAgent('Cisco-CP-8841-3PCC/11.3.7'));
        $this->assertSame('50x_30x', CiscoSpaLocales::series('cisco-spa303'));
        $this->assertSame('525', CiscoSpaLocales::series('cisco-spa525g'));
    }

    public function testOnlyDictionariesOfTheFolderAreServable(): void
    {
        $this->locale('spa50x_30x_it_v762.xml');
        $this->assertNotNull(CiscoSpaLocales::servablePath('spa50x_30x_it_v762.xml'));
        file_put_contents($this->tftp . '/secret.xml', 'x');
        file_put_contents($this->tftp . '/Locales/spa50x_30x_it_v762.php', '<?php echo 1;');
        mkdir($this->tftp . '/Locales/sub');
        file_put_contents($this->tftp . '/Locales/sub/spa50x_30x_de_v762.xml', 'x');
        symlink($this->tftp . '/secret.xml', $this->tftp . '/Locales/spa50x_30x_fr_v762.xml');
        foreach ([
            '../secret.xml', 'secret.xml', 'spa50x_30x_it_v762.php', 'sub/spa50x_30x_de_v762.xml',
            'spa50x_30x_fr_v762.xml', 'spa50x_30x_it_v762.xml.php', 'SPA50x_30x_it_v762.xml',
            "spa50x_30x_it_v762.xml\0", 'spa999_it_v762.xml', 'spa50x_30x_it_v76.xml',
        ] as $bad) {
            $this->assertNull(CiscoSpaLocales::servablePath($bad), $bad);
        }
        $this->assertSame(['spa50x_30x_it_v762.xml'], array_column(CiscoSpaLocales::files(), 'name'), 'the link and the script are not listed');
    }

    // ------------------------------------------------------------ requests

    public function testDictionaryIsServedOnlyInsideTheAllowedNetworks(): void
    {
        $this->locale('spa50x_30x_it_v762.xml', '<dict>ciao</dict>');
        $res = PhoneProvisionService::handleRequest(null, 'spa50x_30x_it_v762.xml', '192.0.2.10', self::UA_514);
        $this->assertSame(200, $res['status']);
        $this->assertSame('<dict>ciao</dict>', $res['body']);
        $this->assertSame('shared', $res['result']);
        $this->assertStringStartsWith('application/xml', $res['type']);
        $this->assertSame(403, PhoneProvisionService::handleRequest(null, 'spa50x_30x_it_v762.xml', '198.51.100.7', self::UA_514)['status']);
    }

    public function testAssignedSpa514gGetsItsFileInItalianWithoutLeakingInThePreview(): void
    {
        $this->setSetting('provision_language', 'it');
        $this->locale('spa50x_30x_it_v762.xml');
        $this->locale('spa50x_30x_en_v762.xml');
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'spa' . self::MAC . '.xml', '192.0.2.10', self::UA_514)['status']);
        $this->assertSame('cisco', $this->db->query("SELECT vendor FROM pbx_phones_waiting WHERE mac = '" . self::MAC . "'")->fetchColumn());

        $id = PhoneProvisionService::upsertPhone(0, self::MAC, 'cisco-spa514g', $this->userId);
        $own = PhoneProvisionService::handleRequest(null, 'spa' . self::MAC . '.xml', '192.0.2.10', self::UA_514);
        $this->assertSame(200, $own['status']);
        $p = $this->parse($own['body']);
        $this->assertSame(self::EXT, $p['User_ID_1_']);
        $this->assertSame(self::$sipPassword, $p['Password_1_']);
        $this->assertSame('Italian', $p['Language_Selection']);
        $this->assertStringStartsWith('serv=http://', $p['Dictionary_Server_Script']);
        $this->assertStringContainsString('/provision/;d0=English;x0=spa50x_30x_en_v762.xml;d1=Italian;x1=spa50x_30x_it_v762.xml;', $p['Dictionary_Server_Script']);

        $phone = PhoneProvisionService::getPhone($id);
        $shown = PhoneProvisionService::previewFiles($phone);
        $this->assertNotNull($shown);
        $body = $shown[0]['content'];
        $this->assertStringNotContainsString(htmlspecialchars(self::$sipPassword, ENT_XML1 | ENT_QUOTES), $body, 'the SIP password, escaped (it has & and <)');
        $this->assertStringNotContainsString((string) $phone['admin_password'], $body);
        $this->assertSame('••••••••', $this->parse($body)['Password_1_']);
    }

    public function testFreshSpaFromDhcpGetsTheBootstrapAndThenItsOwnFile(): void
    {
        // Factory Profile Rule /spa$PSN.cfg, server from DHCP option 66/160.
        $boot = PhoneProvisionService::handleRequest(null, 'spa514G.cfg', '192.0.2.10', self::UA_514);
        $this->assertSame(200, $boot['status']);
        $this->assertSame('bootstrap', $boot['result']);
        $p = $this->parse($boot['body']);
        // HTTP even though the portal is HTTPS: SPA firmware trusts no public certificate authority.
        $this->assertSame('http://pbx.test.example/provision/spa$MA.xml', $p['Profile_Rule']);
        $this->assertSame($p['Profile_Rule'], $p['Profile_Rule_B']);
        // Assigned after this first contact: fetched again within a minute, not an hour.
        $this->assertSame('60', $p['Resync_Error_Retry_Delay']);
        $this->assertSame(['Provision_Enable', 'Profile_Rule', 'Profile_Rule_B', 'Resync_On_Reset', 'Resync_Periodic', 'Resync_Error_Retry_Delay'], array_keys($p));
        $this->assertStringNotContainsString(self::$sipPassword, $boot['body']);
        $this->assertSame('bootstrap', PhoneProvisionService::handleRequest(null, 'spa525G2.cfg', '192.0.2.10', 'Cisco/SPA525G2-7.6.2c (0022905bd7e6)')['result']);
        $this->assertSame('bootstrap', PhoneProvisionService::handleRequest(null, 'spa303.cfg', '192.0.2.10', 'Cisco/SPA303-7.6.2 (0022905bd7e6)')['result']);

        // Not a SPA, not its default name, or outside the allowed networks: nothing.
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'spa514G.cfg', '192.0.2.10', 'Yealink SIP-T46U 66.86.0.15')['status']);
        foreach (['spa514G.xml', 'spa514G.cfg.php', 'spa5140G.cfg', '../spa514G.cfg', 'x.cfg'] as $name) {
            $this->assertSame(404, PhoneProvisionService::handleRequest(null, $name, '192.0.2.10', self::UA_514)['status'], $name);
        }
        $this->assertSame(403, PhoneProvisionService::handleRequest(null, 'spa514G.cfg', '198.51.100.7', self::UA_514)['status']);

        // Its own file: unknown at first (waiting), then served once assigned, with the resync settings.
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'spa' . self::MAC . '.xml', '192.0.2.10', self::UA_514)['status']);
        $this->assertSame('cisco', $this->db->query("SELECT vendor FROM pbx_phones_waiting WHERE mac = '" . self::MAC . "'")->fetchColumn());
        PhoneProvisionService::upsertPhone(0, self::MAC, 'cisco-spa514g', $this->userId);
        $own = PhoneProvisionService::handleRequest(null, 'spa' . self::MAC . '.xml', '192.0.2.10', self::UA_514);
        $this->assertSame(200, $own['status']);
        $p = $this->parse($own['body']);
        $this->assertSame(self::EXT, $p['User_ID_1_']);
        $this->assertSame('3600', $p['Resync_Periodic']);
        $this->assertSame('Yes', $p['Resync_From_SIP']);
        $this->assertSame('No', $p['Auth_Resync-Reboot_1_'], 'or the phone answers the NOTIFY with 401');
        $this->assertSame('3600', $p['Resync_Error_Retry_Delay']);
        $this->assertArrayNotHasKey('Profile_Rule', $p, 'the rule that brought the phone here stays');
    }

    public function testNoSpaBootstrapWhenEveryPhoneMustUseItsOwnUrl(): void
    {
        $this->setSetting('provision_require_token', '1');
        $this->assertSame(403, PhoneProvisionService::handleRequest(null, 'spa514G.cfg', '192.0.2.10', self::UA_514)['status']);
    }

    public function testTftpBootstrapFilesPerSpaModelWithoutSecrets(): void
    {
        $files = (new CiscoSpaTemplate())->staticExportFiles('https://pbx.test.example');
        $this->assertSame(['spa303.cfg', 'spa501G.cfg', 'spa502G.cfg', 'spa504G.cfg', 'spa508G.cfg', 'spa509G.cfg', 'spa512G.cfg', 'spa514G.cfg', 'spa525G2.cfg'], array_keys($files));
        $this->assertSame('http://pbx.test.example/provision/spa$MA.xml', $this->parse($files['spa514G.cfg'])['Profile_Rule']);

        $this->setSetting('provision_tftp_export', '1');
        PhoneProvisionService::exportTftp($this->tftp);
        $this->assertFileExists($this->tftp . '/spa514G.cfg');
        $this->setSetting('provision_tftp_export', '0');
        PhoneProvisionService::exportTftp($this->tftp);
        $this->assertFileDoesNotExist($this->tftp . '/spa514G.cfg', 'removed with the export');
    }

    public function testModelSettingsAddToTheFileOrReplaceAiPbxValues(): void
    {
        $this->assertArrayHasKey('cisco-spa514g', PhoneModelSettingsService::supportedModels());
        $p = $this->render('cisco-spa514g', ['extra_settings' => [
            'Back_Light_Timer' => 'Always On',
            'dial_plan_1_' => '(1xx|*xx|0xxxxxxxxx|[3]xxxxxxxxx)',
            'Station_Name' => 'a<b>&"c',
            'xmlBad' => 'x',
            '1abc' => 'x',
            'Bad Name' => 'x',
        ]]);
        $this->assertSame('Always On', $p['Back_Light_Timer']);
        // Same setting, other case: AiPBX's name is kept, with the administrator's value, once.
        $this->assertSame('(1xx|*xx|0xxxxxxxxx|[3]xxxxxxxxx)', $p['Dial_Plan_1_']);
        $this->assertArrayNotHasKey('dial_plan_1_', $p);
        $this->assertSame('a<b>&"c', $p['Station_Name'], 'escaped in the XML, read back as written');
        foreach (['xmlBad', '1abc', 'Bad Name'] as $bad) {
            $this->assertArrayNotHasKey($bad, $p);
        }
    }
}
