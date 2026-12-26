<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';
require_once __DIR__ . '/../../src/controllers/ProvisionController.php';

/**
 * Cisco Multiplatform (MPP / 3PCC) phones: the flat profile, the language files, the
 * daylight saving rule, the out-of-the-box bootstrap, and what is refused.
 */
final class CiscoMppTest extends TestCase
{
    private const EXT = '7711';
    private const EXT2 = '7712';
    private const HOSTILE_NAME = "Ali\" x=\"1\"<b>&\nx";
    private const UA_8841 = 'Cisco-CP-8841-3PCC/11.3.7 (00562b0a0b0c)';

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
        $this->tftp = sys_get_temp_dir() . '/aipbx-mpp-' . bin2hex(random_bytes(4));
        mkdir($this->tftp . '/Locales', 0755, true);
        putenv('AIPBX_TFTP_DIR=' . $this->tftp);

        $this->db = getDB();
        $this->cleanUp();
        $this->setSetting('provision_allowed_networks', '192.0.2.0/24');
        putenv('PORTAL_DOMAIN=pbx.test.example');
        $ins = $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
            VALUES (?, '', ?, ?, 'user', ?, 'sip', ?, 1)");
        $ins->execute(['mpptest1', 'Giulia Rossi', 'mpp1@example.com', self::EXT, self::$sipPassword]);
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
        $this->db->exec("DELETE FROM sip WHERE id IN ('" . self::EXT . "', '" . self::EXT2 . "')");
        $this->db->exec("DELETE FROM sys_users WHERE username IN ('mpptest1')");
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'provision\\_%'");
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

    private function context(string $model, array $keys = []): array
    {
        return [
            'mac' => '00562b0a0b0c', 'model' => $model, 'extension' => self::EXT,
            'display_name' => self::HOSTILE_NAME, 'sip_password' => self::$sipPassword,
            'server' => 'pbx.test.example', 'proxy' => '', 'port' => 5060, 'transport' => 'udp', 'srtp' => 0,
            'codecs' => ['opus', 'g722', 'pcma', 'pcmu'], 'ntp' => 'pool.ntp.org', 'syslog' => '',
            'utc_offset' => 60, 'timezone' => 'Europe/Rome', 'language' => 'it',
            'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => self::$adminPassword,
            'keys' => $keys, 'accounts' => [], 'provision_base' => 'https://pbx.test.example',
            'user_agent' => self::UA_8841,
        ];
    }

    /** @return array<string, string> element => value of a flat profile (and the XML must parse). */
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

    // ------------------------------------------------------------ the profile

    public function testRendersLineCodecsAndHostileValuesSafely(): void
    {
        $ctx = $this->context('cisco-mpp-8841');
        $ctx['transport'] = 'tls';
        $ctx['port'] = 5061;
        $ctx['proxy'] = 'sbc.test.example';
        $ctx['srtp'] = 2;
        $out = (new CiscoMppTemplate())->render($ctx);
        $p = $this->parse($out);

        $this->assertSame(self::EXT, $p['User_ID_1_']);
        $this->assertSame(self::EXT, $p['Auth_ID_1_']);
        $this->assertSame('Yes', $p['Use_Auth_ID_1_']);
        $this->assertSame(self::$sipPassword, $p['Password_1_'], 'escaped in the file, intact for the phone');
        $this->assertSame('pbx.test.example:5061', $p['Proxy_1_']);
        $this->assertSame('sbc.test.example:5061', $p['Outbound_Proxy_1_']);
        $this->assertSame('Yes', $p['Use_Outbound_Proxy_1_']);
        $this->assertSame('TLS', $p['SIP_Transport_1_']);
        $this->assertSame('Required', $p['Secure_Call_Option_1_']);
        $this->assertSame('No', $p['Auth_Resync-Reboot_1_'], 'Asterisk cannot answer a challenge of its NOTIFY');
        // The hostile name stays one value: no extra element, no line break.
        $this->assertSame('Ali" x="1"<b>&x', $p['Display_Name_1_']);
        $this->assertArrayNotHasKey('b', $p);

        $this->assertSame('OPUS', $p['Preferred_Codec_1_']);
        $this->assertSame('G722', $p['Second_Preferred_Codec_1_']);
        $this->assertSame('G711a', $p['Third_Preferred_Codec_1_']);
        $this->assertSame('Yes', $p['OPUS_Enable_1_']);
        $this->assertSame('No', $p['G729a_Enable_1_']);
        $this->assertSame('No', $p['Use_Pref_Codec_Only_1_']);
        $this->assertSame(self::$adminPassword, $p['Admin_Password']);
        $this->assertSame('*97', $p['Voice_Mail_Number']);
        $this->assertSame('([x*#].)', $p['Dial_Plan_1_']);
    }

    public function testDeviceOnlyExtensionsBecomeMoreLinesAndKeysPointAtThem(): void
    {
        $ctx = $this->context('cisco-mpp-7841', [
            ['page' => 0, 'position' => 1, 'type' => 'line', 'target' => '', 'label' => 'Me', 'account' => 1],
            ['page' => 0, 'position' => 2, 'type' => 'line', 'target' => '7790', 'label' => 'Lobby', 'account' => 2],
            ['page' => 0, 'position' => 3, 'type' => 'blf', 'target' => '1002;fnc=dnd', 'label' => 'a;nme=x$PROXY', 'account' => 1],
            ['page' => 0, 'position' => 4, 'type' => 'dnd', 'target' => '', 'label' => 'DND', 'account' => 1],
        ]);
        $ctx['accounts'] = [2 => ['extension' => '7790', 'display_name' => 'Lobby', 'sip_password' => 'lobby-secret']];
        $p = $this->parse((new CiscoMppTemplate())->render($ctx));

        $this->assertSame('7790', $p['User_ID_2_']);
        $this->assertSame('lobby-secret', $p['Password_2_']);
        $this->assertSame('1', $p['Extension_1_']);
        $this->assertSame('2', $p['Extension_2_']);
        $this->assertSame('Disabled', $p['Extension_3_']);
        // Target and label cannot add fields of their own to the function string.
        $this->assertSame('fnc=blf+sd+cp;sub=1002fncdnd@$PROXY;ext=1002fncdnd@$PROXY;nme=anmexPROXY', $p['Extended_Function_3_']);
        $this->assertSame('fnc=dnd', $p['Extended_Function_4_']);
        $this->assertSame('Asterisk', $p['Server_Type']);
        $this->assertSame('Yes', $p['BXfer_On_Speed_Dial_Enable']);
        $this->assertArrayNotHasKey('Number_of_Units', $p, 'the 7841 takes no module');
    }

    public function testKeyExpansionModulesOfThe8861(): void
    {
        $ctx = $this->context('cisco-mpp-8861', [
            ['page' => 0, 'position' => 1, 'type' => 'line', 'target' => '', 'label' => '', 'account' => 1],
            ['page' => 2, 'position' => 28, 'type' => 'speeddial', 'target' => '0612345678', 'label' => 'Office', 'account' => 1],
        ]);
        $p = $this->parse((new CiscoMppTemplate())->render($ctx));
        $this->assertSame('2', $p['Number_of_Units'], 'the last module that has keys');
        $this->assertSame('fnc=sd;ext=0612345678@$PROXY;nme=Office', $p['Unit_2_Key_28_']);
        $this->assertSame('', $p['Unit_1_Key_1_']);
        $this->assertArrayHasKey('Unit_3_Key_28_', $p);
        $this->assertArrayNotHasKey('Unit_1_Key_29_', $p, '28 keys per module');
        $this->assertArrayNotHasKey('Extension_11_', $p, '10 line keys');
    }

    public function testExtraSettingsReplaceTheTemplatesOwnAndBadNamesAreDropped(): void
    {
        $ctx = $this->context('cisco-mpp-8851');
        $ctx['extra_settings'] = ['dial_plan_1_' => '(xxxx|0x.)', 'Back_Light_Timer' => 'Always On', '1bad' => 'x', 'xmlEvil' => 'y', 'a<b' => 'z'];
        $out = (new CiscoMppTemplate())->render($ctx);
        $p = $this->parse($out);
        $this->assertSame('(xxxx|0x.)', $p['Dial_Plan_1_']);
        $this->assertSame('Always On', $p['Back_Light_Timer']);
        $this->assertArrayNotHasKey('dial_plan_1_', $p);
        $this->assertStringNotContainsString('1bad', $out);
        $this->assertStringNotContainsString('xmlEvil', $out);
    }

    // ------------------------------------------------------------ time

    public function testDaylightSavingRulesFromTheZone(): void
    {
        $this->assertSame(['standard' => 60, 'rule' => 'start=3/-1/7/2;end=10/-1/7/3;save=1'], CiscoMppTemplate::daylightRule('Europe/Rome', 2027));
        $this->assertSame(['standard' => -300, 'rule' => 'start=3/8/7/2;end=11/1/7/2;save=1'], CiscoMppTemplate::daylightRule('America/New_York', 2027));
        $this->assertSame(['standard' => 600, 'rule' => 'start=10/1/7/2;end=4/1/7/3;save=1'], CiscoMppTemplate::daylightRule('Australia/Sydney', 2027));
        $this->assertSame(['standard' => 330, 'rule' => ''], CiscoMppTemplate::daylightRule('Asia/Kolkata', 2027));
        $this->assertSame(['standard' => 180, 'rule' => ''], CiscoMppTemplate::daylightRule('Europe/Istanbul', 2027));
        $this->assertNull(CiscoMppTemplate::daylightRule('Mars/Olympus', 2027));

        $p = $this->parse((new CiscoMppTemplate())->render($this->context('cisco-mpp-6851')));
        $this->assertSame('GMT+01:00', $p['Time_Zone']);
        $this->assertSame('Yes', $p['Daylight_Saving_Time_Enable']);
        $this->assertSame('24hr', $p['Time_Format']);
        $this->assertSame('day/month', $p['Date_Format']);

        $ctx = ['timezone' => 'Asia/Kolkata', 'utc_offset' => 330] + $this->context('cisco-mpp-6851');
        $p = $this->parse((new CiscoMppTemplate())->render($ctx));
        $this->assertSame('GMT+05:00', $p['Time_Zone']);
        $this->assertSame('00/30', $p['Time_Offset__HH_mm_']);
        $this->assertSame('No', $p['Daylight_Saving_Time_Enable']);
    }

    public function testItalianTonesOnlyForItaly(): void
    {
        $it = $this->parse((new CiscoMppTemplate())->render($this->context('cisco-mpp-8841')));
        $this->assertSame('425@-19;10(.2/.2/1,.6/1/1)', $it['Dial_Tone']);
        $us = $this->parse((new CiscoMppTemplate())->render(['timezone' => 'America/Chicago', 'language' => 'en'] + $this->context('cisco-mpp-8841')));
        $this->assertArrayNotHasKey('Dial_Tone', $us, 'the phone keeps its own');
        $this->assertSame('12hr', $us['Time_Format']);
    }

    // ------------------------------------------------------------ language

    public function testItalianNeedsItsDictionaryOrStaysEnglishWithTheReason(): void
    {
        $out = (new CiscoMppTemplate())->render($this->context('cisco-mpp-8841'));
        $p = $this->parse($out);
        $this->assertSame('English', $p['Language_Selection']);
        $this->assertSame('en-US', $p['Locale']);
        $this->assertSame('', $p['Dictionary_Server_Script']);
        $this->assertStringContainsString('no it-IT_88xx-<version>.xml in the Locales folder', $out);

        // A dictionary of the other series is not this phone's.
        $this->locale('it-IT_78xx_68xx-11.3.7.0003.xml');
        $this->assertSame('English', $this->parse((new CiscoMppTemplate())->render($this->context('cisco-mpp-8841')))['Language_Selection']);

        $this->locale('it-IT_88xx-11.3.6.0006.xml');
        $this->locale('it-IT_88xx-11.3.7.0003.xml');
        $this->locale('it-IT_88xx-12.0.1.0001.xml');
        $out = (new CiscoMppTemplate())->render($this->context('cisco-mpp-8841'));
        $p = $this->parse($out);
        $this->assertSame('Italian', $p['Language_Selection'], 'the same name as d1');
        $this->assertSame('it-IT', $p['Locale']);
        $this->assertSame('ISO-8859-1', $p['Default_Character_Encoding']);
        $this->assertSame('serv=https://pbx.test.example/provision/;d1=Italian;x1=it-IT_88xx-11.3.7.0003.xml;', $p['Dictionary_Server_Script'], 'the phone runs 11.3.7');
        $this->assertStringContainsString('No en-US_88xx-<version>.xml in the Locales folder', $out);

        // English as entry 0, from the same release: the fix for phones that stay in English.
        $this->locale('en-US_88xx-11.3.7.0003.xml');
        $this->locale('en-US_88xx-12.0.1.0001.xml');
        $out = (new CiscoMppTemplate())->render($this->context('cisco-mpp-8841'));
        $p = $this->parse($out);
        $this->assertSame('serv=https://pbx.test.example/provision/;d0=English;x0=en-US_88xx-11.3.7.0003.xml;d1=Italian;x1=it-IT_88xx-11.3.7.0003.xml;', $p['Dictionary_Server_Script']);
        $this->assertStringNotContainsString('No en-US', $out);

        $p = $this->parse((new CiscoMppTemplate())->render(['model' => 'cisco-mpp-7841'] + $this->context('cisco-mpp-7841')));
        $this->assertStringContainsString('x1=it-IT_78xx_68xx-11.3.7.0003.xml;', $p['Dictionary_Server_Script']);
    }

    public function testDictionaryVersionChoice(): void
    {
        $v = ['11.3.6.0006', '11.3.7.0003', '12.0.1.0001'];
        $this->assertSame('11.3.7.0003', CiscoMppLocales::closestVersion($v, '11.3.7'));
        $this->assertSame('11.3.7.0003', CiscoMppLocales::closestVersion($v, '11.3.9'), 'newest not newer than the phone');
        $this->assertSame('12.0.1.0001', CiscoMppLocales::closestVersion($v, ''), 'unknown firmware: newest');
        $this->assertSame('11.3.6.0006', CiscoMppLocales::closestVersion($v, '11.2.1'), 'a phone older than every file: the oldest');
        $this->assertSame('11.3.7', CiscoMppLocales::firmwareFromUserAgent(self::UA_8841));
        $this->assertSame('12.0.8', CiscoMppLocales::firmwareFromUserAgent('sip88xx.12-0-8MPP0001-13'));
        $this->assertSame('', CiscoMppLocales::firmwareFromUserAgent('Yealink SIP-T46U 108.86.0.20'));
    }

    public function testChineseNeedsItsFont(): void
    {
        $this->locale('zh-CN_88xx-11.3.7.0003.xml');
        $ctx = ['language' => 'zh'] + $this->context('cisco-mpp-8841');
        $this->assertSame('English', $this->parse((new CiscoMppTemplate())->render($ctx))['Language_Selection']);
        $this->locale('zh-CN_88xx-11.3.7.0003.ttf', 'font');
        $p = $this->parse((new CiscoMppTemplate())->render($ctx));
        $this->assertSame('Chinese-Simplified', $p['Language_Selection']);
        $this->assertStringEndsWith(';f1=zh-CN_88xx-11.3.7.0003.ttf;', $p['Dictionary_Server_Script']);
    }

    public function testOnlyLanguageFilesOfTheFolderAreServable(): void
    {
        $this->locale('it-IT_88xx-11.3.7.0003.xml');
        $this->assertNotNull(CiscoMppLocales::servablePath('it-IT_88xx-11.3.7.0003.xml'));
        file_put_contents($this->tftp . '/secret.xml', 'x');
        file_put_contents($this->tftp . '/Locales/it-IT_88xx-1.2.php', '<?php echo 1;');
        file_put_contents($this->tftp . '/Locales/.htaccess', 'x');
        mkdir($this->tftp . '/Locales/sub');
        file_put_contents($this->tftp . '/Locales/sub/de-DE_88xx-11.3.7.xml', 'x');
        symlink($this->tftp . '/secret.xml', $this->tftp . '/Locales/fr-FR_88xx-11.3.7.0003.xml');
        foreach ([
            '../secret.xml', 'secret.xml', 'it-IT_88xx-1.2.php', '.htaccess', 'sub/de-DE_88xx-11.3.7.xml',
            'fr-FR_88xx-11.3.7.0003.xml', 'it-IT_88xx-11.3.7.0003.xml.php', 'it-it_88xx-11.3.7.0003.xml',
            "it-IT_88xx-11.3.7.0003.xml\0", 'it-IT_99xx-11.3.7.xml',
        ] as $bad) {
            $this->assertNull(CiscoMppLocales::servablePath($bad), $bad);
        }
        $names = array_column(CiscoMppLocales::files(), 'name');
        $this->assertSame(['it-IT_88xx-11.3.7.0003.xml'], $names, 'the link and the script are not listed');
    }

    // ------------------------------------------------------------ requests

    public function testLanguageFileIsServedOnlyInsideTheAllowedNetworks(): void
    {
        $this->locale('it-IT_88xx-11.3.7.0003.xml', '<dict>ciao</dict>');
        $res = PhoneProvisionService::handleRequest(null, 'it-IT_88xx-11.3.7.0003.xml', '192.0.2.10', self::UA_8841);
        $this->assertSame(200, $res['status']);
        $this->assertSame('<dict>ciao</dict>', $res['body']);
        $this->assertSame('shared', $res['result']);
        $this->assertStringStartsWith('application/xml', $res['type']);
        $this->assertSame(403, PhoneProvisionService::handleRequest(null, 'it-IT_88xx-11.3.7.0003.xml', '198.51.100.7', self::UA_8841)['status']);
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, '..%2Fsecret.xml', '192.0.2.10', self::UA_8841)['status']);
    }

    public function testFreshPhoneGetsTheBootstrapAndThenItsOwnFile(): void
    {
        $boot = PhoneProvisionService::handleRequest(null, 'CP-8841-3PCC.xml', '192.0.2.10', self::UA_8841);
        $this->assertSame(200, $boot['status']);
        $this->assertSame('bootstrap', $boot['result']);
        $p = $this->parse($boot['body']);
        $this->assertSame('https://pbx.test.example/provision/mpp$MA.xml', $p['Profile_Rule']);
        $this->assertSame($p['Profile_Rule'], $p['Profile_Rule_B']);
        $this->assertStringNotContainsString(self::$sipPassword, $boot['body']);

        // Not a Multiplatform phone, or a name that is no file: nothing.
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'CP-8841-3PCC.xml', '192.0.2.10', 'Yealink SIP-T46U')['status']);
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'x.php', '192.0.2.10', self::UA_8841)['status']);
        // Only Cisco's default names: a dictionary that is not served is not a bootstrap either.
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'de-DE_88xx-11.3.7.0003.xml', '192.0.2.10', self::UA_8841)['status']);
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'anything.xml', '192.0.2.10', self::UA_8841)['status']);
        $this->assertSame('bootstrap', PhoneProvisionService::handleRequest(null, 'CP-8841-3PCC.cfg', '192.0.2.10', self::UA_8841)['result']);

        // Its own file: unknown at first (waiting, recognised as MPP), then served once assigned.
        $this->assertSame(404, PhoneProvisionService::handleRequest(null, 'mpp00562b0a0b0c.xml', '192.0.2.10', self::UA_8841)['status']);
        $waiting = $this->db->query("SELECT vendor FROM pbx_phones_waiting WHERE mac = '00562b0a0b0c'")->fetchColumn();
        $this->assertSame('cisco-mpp', $waiting);
        $this->setSetting('provision_language', 'it');
        $this->locale('it-IT_88xx-11.3.7.0003.xml');
        $this->locale('it-IT_88xx-12.0.1.0001.xml');
        PhoneProvisionService::upsertPhone(0, '00562b0a0b0c', 'cisco-mpp-8841', $this->userId);
        $own = PhoneProvisionService::handleRequest(null, 'mpp00562b0a0b0c.xml', '192.0.2.10', self::UA_8841);
        $this->assertSame(200, $own['status']);
        $p = $this->parse($own['body']);
        $this->assertSame(self::EXT, $p['User_ID_1_']);
        // The very first file already matches the firmware the phone reports in this request.
        $this->assertStringContainsString('x1=it-IT_88xx-11.3.7.0003.xml;', $p['Dictionary_Server_Script']);
        // After a firmware upgrade the next request picks the newer dictionary.
        $upgraded = PhoneProvisionService::handleRequest(null, 'mpp00562b0a0b0c.xml', '192.0.2.10', 'Cisco-CP-8841-3PCC/12.0.1 (00562b0a0b0c)');
        $this->assertStringContainsString('x1=it-IT_88xx-12.0.1.0001.xml;', $this->parse($upgraded['body'])['Dictionary_Server_Script']);
    }

    public function testShowFileHidesThePasswordsEvenEscaped(): void
    {
        $id = PhoneProvisionService::upsertPhone(0, '00562b0a0b0c', 'cisco-mpp-8841', $this->userId);
        $phone = PhoneProvisionService::getPhone($id);
        $shown = PhoneProvisionService::previewFiles($phone);
        $this->assertNotNull($shown);
        $body = $shown[0]['content'];
        $this->assertStringNotContainsString(htmlspecialchars(self::$sipPassword, ENT_XML1 | ENT_QUOTES), $body, 'the SIP password, escaped (it has & and <)');
        $this->assertStringNotContainsString((string) $phone['admin_password'], $body);
        $p = $this->parse($body);
        $this->assertSame('••••••••', $p['Password_1_']);
        $this->assertSame('••••••••', $p['Admin_Password']);
        $this->assertSame(self::$sipPassword, $this->parse(PhoneProvisionService::previewFiles($phone, true)[0]['content'])['Password_1_']);
    }

    public function testNoBootstrapWhenEveryPhoneMustUseItsOwnUrl(): void
    {
        $this->setSetting('provision_require_token', '1');
        $this->assertSame(403, PhoneProvisionService::handleRequest(null, 'CP-8841-3PCC.xml', '192.0.2.10', self::UA_8841)['status']);
    }

    public function testCiscoDefaultPathIsThePhonesOwnFile(): void
    {
        $this->assertSame('/provision/mpp00562b0a0b0c.xml', ProvisionController::vendorPath('/provision/Cisco/CP-8841-3PCC/00562B0A0B0C.cfg'));
        $this->assertSame('/provision/mpp00562b0a0b0c.xml', ProvisionController::vendorPath('/provision//Cisco/CP-6851-3PCC/00562b0a0b0c.cfg'));
        foreach (['/provision/Cisco/CP-8841-3PCC/../x.cfg', '/provision/Cisco/CP-8841/00562b0a0b0c.cfg', '/provision/x/Cisco/CP-8841-3PCC/00562b0a0b0c.cfg', '/provision/abc/def'] as $p) {
            $this->assertSame($p, ProvisionController::vendorPath($p));
        }
    }

    public function testTftpBootstrapFilesPerModelWithoutSecrets(): void
    {
        $files = (new CiscoMppTemplate())->staticExportFiles('https://pbx.test.example');
        $this->assertArrayHasKey('8841-3PCC.xml', $files);
        $this->assertArrayHasKey('6851-3PCC.xml', $files);
        $this->assertCount(17, $files);
        $p = $this->parse($files['8841-3PCC.xml']);
        $this->assertSame('https://pbx.test.example/provision/mpp$MA.xml', $p['Profile_Rule']);
        $this->assertSame(['Provision_Enable', 'Profile_Rule', 'Profile_Rule_B', 'Resync_On_Reset', 'Resync_Periodic', 'Resync_Error_Retry_Delay'], array_keys($p));

        $this->setSetting('provision_tftp_export', '1');
        resetSystemSettingsCache();
        PhoneProvisionService::exportTftp($this->tftp);
        $this->assertFileExists($this->tftp . '/8841-3PCC.xml');
        $this->setSetting('provision_tftp_export', '0');
        resetSystemSettingsCache();
        PhoneProvisionService::exportTftp($this->tftp);
        $this->assertFileDoesNotExist($this->tftp . '/8841-3PCC.xml', 'removed with the export');
    }

    public function testRecognitionAndModelNames(): void
    {
        $this->assertSame('cisco-mpp', PhoneModels::guessVendor('00562b0a0b0c', self::UA_8841));
        $this->assertSame('cisco-mpp', PhoneModels::guessVendor('00562b0a0b0c', '', 'mpp00562b0a0b0c.xml'));
        $this->assertSame('cisco-cm', PhoneModels::guessVendor('00562b0a0b0c', 'Cisco-CP8841/14.2.1'));
        $this->assertSame('cisco-cm-8861', PhoneProvisionService::modelFromText('8861'), 'unchanged meaning');
        $this->assertSame('cisco-mpp-8861', PhoneProvisionService::modelFromText('Cisco 8861 MPP'));
        $this->assertSame('cisco-mpp-8861', PhoneProvisionService::modelFromText('CP-8861-3PCC-K9'));
        $this->assertSame('cisco-mpp-6851', PhoneProvisionService::modelFromText('cisco-mpp-6851'));
        $this->assertSame('', PhoneProvisionService::modelFromText('CP-9999-3PCC'));
    }

    public function testNewAdminPasswordsHaveThreeKindsOfCharacters(): void
    {
        $m = new ReflectionMethod(PhoneProvisionService::class, 'newPassword');
        for ($i = 0; $i < 200; $i++) {
            $pw = (string) $m->invoke(null);
            $this->assertSame(16, strlen($pw));
            $this->assertMatchesRegularExpression('/[A-Z]/', $pw);
            $this->assertMatchesRegularExpression('/[a-z]/', $pw);
            $this->assertMatchesRegularExpression('/[0-9]/', $pw);
        }
    }

    public function testEveryMppModelRendersAValidProfile(): void
    {
        foreach (PhoneModels::MODELS as $key => $m) {
            if ($m['vendor'] !== 'cisco-mpp') {
                continue;
            }
            $p = $this->parse((new CiscoMppTemplate())->render($this->context($key, [
                ['page' => 0, 'position' => 1, 'type' => 'blf', 'target' => '1002', 'label' => 'B', 'account' => 1],
            ])));
            $this->assertSame(self::EXT, $p['User_ID_1_'], $key);
            $this->assertSame($m['keys'] > 0, isset($p['Extension_1_']), $key);
        }
    }
}
