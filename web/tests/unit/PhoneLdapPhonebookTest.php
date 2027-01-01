<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';
require_once __DIR__ . '/../../src/services/PhonebookService.php';

/**
 * "Phonebook on the phone": the AiPBX LDAP phonebook written into each phone's file, in the
 * vendor's own settings, only when both switches are on.
 */
final class PhoneLdapPhonebookTest extends TestCase
{
    private const EXT = '7741';
    private const MAC = '0022905bd7f2';
    private const CSRF = 'test-csrf-ldap-book';

    private PDO $db;
    private int $userId;
    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        $_SESSION['csrf_token'] = self::CSRF;
        $_SESSION['user_id'] = 1;
        $_SESSION['user_role'] = 'admin';
        $this->db = getDB();
        $this->cleanUp();
        putenv('PORTAL_DOMAIN=pbx.test.example');
        $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
            VALUES ('booktest1', '', 'Bruno Neri', 'book1@example.com', 'user', ?, 'sip', ?, 1)")
            ->execute([self::EXT, 'S' . bin2hex(random_bytes(6))]);
        $this->userId = (int) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        putenv('PORTAL_DOMAIN');
        $_SESSION = $this->session;
    }

    private function cleanUp(): void
    {
        $this->db->exec('DELETE FROM pbx_phone_fetch_log');
        $this->db->exec('DELETE FROM pbx_phones_waiting');
        $this->db->exec('DELETE FROM pbx_phones');
        $this->db->exec("DELETE FROM pbx_phone_model_settings WHERE model IN ('cisco-spa514g', 'yealink-t46u', 'cisco-mpp-8841')");
        PhoneModelSettingsService::resetCache();
        $this->db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'phone_provision'");
        $this->db->exec("DELETE FROM sip WHERE id = '" . self::EXT . "'");
        $this->db->exec("DELETE FROM sys_users WHERE username = 'booktest1'");
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'provision\\_%' OR setting_key LIKE 'ldap\\_server\\_%'");
        resetSystemSettingsCache();
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$key, $value]);
        resetSystemSettingsCache();
    }

    private function phone(string $model, string $own = ''): array
    {
        $this->db->exec('DELETE FROM pbx_phones');
        $r = PhoneProvisionService::savePhone([
            'csrf_token' => self::CSRF, 'id' => 0, 'mac' => self::MAC, 'model' => $model,
            'user_id' => $this->userId, 'notes' => '', 'extra_settings' => $own,
        ]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $st = $this->db->prepare('SELECT * FROM pbx_phones WHERE mac = ?');
        $st->execute([self::MAC]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string, string> */
    private function extras(array $phone): array
    {
        return PhoneProvisionService::buildContext($phone, PhoneProvisionService::userRow($this->userId))['extra_settings'];
    }

    /** @return array<string, string> the settings of a Cisco flat-profile file */
    private function ciscoFile(array $phone): array
    {
        $ctx = PhoneProvisionService::buildContext($phone, PhoneProvisionService::userRow($this->userId));
        $xml = simplexml_load_string(PhoneTemplates::forModel((string) $phone['model'])->render($ctx));
        $this->assertNotFalse($xml);
        $p = [];
        foreach ($xml->children() as $el) {
            $this->assertArrayNotHasKey($el->getName(), $p, 'each setting once: ' . $el->getName());
            $p[$el->getName()] = (string) $el;
        }
        return $p;
    }

    public function testNothingIsWrittenUntilBothSwitchesAreOn(): void
    {
        $phone = $this->phone('cisco-spa514g');
        $this->assertArrayNotHasKey('LDAP_Dir_Enable', $this->ciscoFile($phone), 'both off');

        $this->setSetting('provision_phonebook', '1');
        $this->assertNull(PhoneProvisionService::ldapPhonebook($phone, PhoneProvisionService::settings()));
        $this->assertArrayNotHasKey('LDAP_Dir_Enable', $this->ciscoFile($phone), 'the phonebook is not served over LDAP');

        $this->setSetting('provision_phonebook', '0');
        PhonebookService::saveLdapSettings(true, false);
        $this->assertArrayNotHasKey('LDAP_Dir_Enable', $this->ciscoFile($phone), 'served, but not asked for the phones');
    }

    public function testCiscoSpaAndMultiplatformGetTheServerInThePhonesLanguage(): void
    {
        PhonebookService::saveLdapSettings(true, false);
        $password = PhonebookService::ldapSettings()['password'];
        $this->setSetting('provision_phonebook', '1');
        $this->setSetting('provision_language', 'it');

        foreach (['cisco-spa514g', 'cisco-mpp-8841'] as $model) {
            $p = $this->ciscoFile($this->phone($model));
            $this->assertSame('Yes', $p['LDAP_Dir_Enable'], $model);
            $this->assertSame('Rubrica', $p['LDAP_Corp_Dir_Name']);
            $this->assertSame('pbx.test.example', $p['LDAP_Server'], 'the host phones fetch their files from');
            $this->assertSame('Simple', $p['LDAP_Auth_Method']);
            $this->assertSame(PhonebookService::BIND_DN, $p['LDAP_Client_DN']);
            $this->assertSame($password, $p['LDAP_Password']);
            $this->assertSame(PhonebookService::BASE_DN, $p['LDAP_Search_Base']);
            $this->assertSame('sn:(sn=*$VALUE*)', $p['LDAP_Last_Name_Filter']);
            $this->assertSame('cn:(cn=*$VALUE*)', $p['LDAP_First_Name_Filter']);
            $this->assertSame('a=cn;a=telephoneNumber,n=Ufficio,t=p;a=mobile,n=Cellulare,t=p;a=homePhone,n=Altro,t=p', $p['LDAP_Display_Attrs']);
        }

        // A region's own address is the host of its phones.
        $this->setSetting('provision_base_url', 'https://10.0.0.5:8443');
        $this->assertSame('10.0.0.5', $this->ciscoFile($this->phone('cisco-spa514g'))['LDAP_Server']);
    }

    public function testYealinkGetsItsLdapSettingsAndTheModelOrThePhoneStillWin(): void
    {
        PhonebookService::saveLdapSettings(true, false);
        $this->setSetting('provision_phonebook', '1');
        $e = $this->extras($this->phone('yealink-t46u'));
        $this->assertSame('1', $e['ldap.enable']);
        $this->assertSame('pbx.test.example', $e['ldap.host']);
        $this->assertSame('389', $e['ldap.port']);
        $this->assertSame(PhonebookService::BASE_DN, $e['ldap.base']);
        $this->assertSame(PhonebookService::BIND_DN, $e['ldap.user']);
        $this->assertSame('(|(cn=*%*)(sn=*%*))', $e['ldap.name_filter']);
        $this->assertSame('(|(telephoneNumber=%)(mobile=%)(homePhone=%))', $e['ldap.number_filter']);
        $this->assertSame('1', $e['ldap.call_in_lookup']);
        $this->assertSame('Address Book', $e['ldap.customize_label'], 'English by default');

        // The model's settings and the phone's own come after, as for Display always on.
        $this->db->prepare('INSERT INTO pbx_phone_model_settings (model, extra_settings) VALUES (?, ?)')
            ->execute(['yealink-t46u', 'ldap.max_hits = 20']);
        PhoneModelSettingsService::resetCache();
        $e = $this->extras($this->phone('yealink-t46u', 'ldap.host = ldap.example.net'));
        $this->assertSame('20', $e['ldap.max_hits']);
        $this->assertSame('ldap.example.net', $e['ldap.host']);
        $this->assertStringContainsString("ldap.host = ldap.example.net\n", PhoneTemplates::forModel('yealink-t46u')->render(
            PhoneProvisionService::buildContext($this->phone('yealink-t46u', 'ldap.host = ldap.example.net'), PhoneProvisionService::userRow($this->userId))
        ));
    }

    public function testTheSwitchIsStoredAndVendorsWithoutSettingsGetNone(): void
    {
        $form = PhoneProvisionService::settings();
        $form['csrf_token'] = self::CSRF;
        $form['provision_codecs'] = ['pcma'];
        $form['provision_phonebook'] = '1';
        $this->assertTrue(PhoneProvisionService::saveSettings($form)['success']);
        $this->assertSame('1', PhoneProvisionService::settings()['provision_phonebook']);
        unset($form['provision_phonebook']);
        $this->assertTrue(PhoneProvisionService::saveSettings($form)['success']);
        $this->assertSame('0', PhoneProvisionService::settings()['provision_phonebook']);

        $book = ['host' => 'h', 'base' => 'b', 'bind_dn' => 'd', 'password' => 'p', 'name' => 'N', 'work' => 'W', 'mobile' => 'M', 'other' => 'O'];
        foreach (array_keys(PhoneModels::MODELS) as $key) {
            $tpl = PhoneTemplates::forModel($key);
            if ($tpl !== null && !$tpl instanceof CiscoFlatProfileTemplate && !$tpl instanceof YealinkTemplate && !$tpl instanceof FanvilTemplate) {
                $this->assertSame([], $tpl->ldapPhonebook($book), $key);
            }
        }
        // Words that would break the phone's display list are cleaned.
        $p = PhoneTemplates::forModel('cisco-spa514g')->ldapPhonebook(['work' => 'Ufficio;n=x', 'mobile' => '', 'other' => 'Altro(2)', 'name' => ''] + $book);
        $this->assertSame('a=cn;a=telephoneNumber,n=Ufficio n x,t=p;a=mobile,n=mobile,t=p;a=homePhone,n=Altro 2,t=p', $p['LDAP_Display_Attrs']);
        $this->assertSame('AiPBX', $p['LDAP_Corp_Dir_Name']);
    }

    public function testPreviewFilesRedactsLdapPasswordUnlessRevealed(): void
    {
        PhonebookService::saveLdapSettings(true, false);
        $password = PhonebookService::ldapSettings()['password'];
        $this->assertNotSame('', $password);
        $this->setSetting('provision_phonebook', '1');

        foreach (['cisco-spa514g', 'yealink-t46u', 'fanvil-v64'] as $model) {
            $phone = $this->phone($model);
            $masked = PhoneProvisionService::previewFiles($phone, false);
            $this->assertIsArray($masked);
            $this->assertStringNotContainsString($password, $masked[0]['content'], 'LDAP password must be masked in read-only preview: ' . $model);
            $this->assertStringContainsString('••••••••', $masked[0]['content']);

            $revealed = PhoneProvisionService::previewFiles($phone, true);
            $this->assertIsArray($revealed);
            $this->assertStringContainsString($password, $revealed[0]['content'], 'LDAP password shown only when explicitly revealed: ' . $model);
        }
    }
}
