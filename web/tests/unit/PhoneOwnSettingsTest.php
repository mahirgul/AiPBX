<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';

/**
 * Settings of one phone on top of its model's, and "Display always on": what each phone's
 * file gets, in which order, and what is refused.
 */
final class PhoneOwnSettingsTest extends TestCase
{
    private const EXT = '7731';
    private const MAC = '0022905bd7f1';
    private const CSRF = 'test-csrf-own-settings';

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
            VALUES ('owntest1', '', 'Anna Verdi', 'own1@example.com', 'user', ?, 'sip', ?, 1)")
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
        $this->db->exec("DELETE FROM sys_users WHERE username = 'owntest1'");
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'provision\\_%'");
        resetSystemSettingsCache();
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$key, $value]);
        resetSystemSettingsCache();
    }

    private function modelSettings(string $model, string $text): void
    {
        $this->db->prepare('INSERT INTO pbx_phone_model_settings (model, extra_settings) VALUES (?, ?) ON DUPLICATE KEY UPDATE extra_settings = VALUES(extra_settings)')
            ->execute([$model, $text]);
        PhoneModelSettingsService::resetCache();
    }

    private function save(string $model, string $own, int $id = 0): array
    {
        return PhoneProvisionService::savePhone([
            'csrf_token' => self::CSRF, 'id' => $id, 'mac' => self::MAC, 'model' => $model,
            'user_id' => $this->userId, 'notes' => '', 'extra_settings' => $own,
        ]);
    }

    private function phone(): array
    {
        $st = $this->db->prepare('SELECT * FROM pbx_phones WHERE mac = ?');
        $st->execute([self::MAC]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($p);
        return $p;
    }

    /** @return array<string, string> the settings of the phone's SPA/MPP file */
    private function spaFile(): array
    {
        $phone = $this->phone();
        $tpl = PhoneTemplates::forModel((string) $phone['model']);
        $ctx = PhoneProvisionService::buildContext($phone, PhoneProvisionService::userRow($this->userId));
        $xml = simplexml_load_string($tpl->render($ctx));
        $this->assertNotFalse($xml);
        $p = [];
        foreach ($xml->children() as $el) {
            $this->assertArrayNotHasKey($el->getName(), $p, 'each setting once: ' . $el->getName());
            $p[$el->getName()] = (string) $el;
        }
        return $p;
    }

    public function testAPhonesOwnSettingsWinOverItsModelsAndAiPbxs(): void
    {
        $this->modelSettings('cisco-spa514g', "Back_Light_Timer = 30 s\nText_Message = Yes");
        $r = $this->save('cisco-spa514g', "back_light_timer = 10 s\nDial_Plan_1_ = (1xxx|*xx|0[1-9]x.)\nDisplay_Name_1_ = Reception");
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame("back_light_timer = 10 s\nDial_Plan_1_ = (1xxx|*xx|0[1-9]x.)\nDisplay_Name_1_ = Reception", $this->phone()['extra_settings']);

        $p = $this->spaFile();
        $this->assertSame('10 s', $p['Back_Light_Timer'], "the phone's own value, whatever its case, over the model's");
        $this->assertArrayNotHasKey('back_light_timer', $p);
        $this->assertSame('Yes', $p['Text_Message'], "the model's other settings stay");
        $this->assertSame('(1xxx|*xx|0[1-9]x.)', $p['Dial_Plan_1_'], 'over what AiPBX writes');
        $this->assertSame('Reception', $p['Display_Name_1_']);

        // Cleared: back to the model's.
        $this->assertTrue($this->save('cisco-spa514g', '  ', (int) $this->phone()['id'])['success']);
        $this->assertNull($this->phone()['extra_settings']);
        $this->assertSame('30 s', $this->spaFile()['Back_Light_Timer']);
    }

    public function testDisplayAlwaysOnIsTheVendorsSettingUnderTheModelsAndThePhones(): void
    {
        $this->assertTrue($this->save('cisco-spa514g', '')['success']);
        $this->assertArrayNotHasKey('Back_Light_Timer', $this->spaFile(), 'off: the phone keeps its own timer');

        $this->setSetting('provision_display_always_on', '1');
        $this->assertSame('Always On', $this->spaFile()['Back_Light_Timer']);

        // A model, then a single phone, can still say otherwise.
        $this->modelSettings('cisco-spa514g', 'Back_Light_Timer = 20 s');
        $this->assertSame('20 s', $this->spaFile()['Back_Light_Timer']);
        $this->assertTrue($this->save('cisco-spa514g', 'Back_Light_Timer = Always On', (int) $this->phone()['id'])['success']);
        $this->assertSame('Always On', $this->spaFile()['Back_Light_Timer']);

        // The other vendors AiPBX knows; one it does not know gets nothing.
        $this->assertSame(['Back_Light_Timer' => 'Always On'], PhoneTemplates::forModel('cisco-mpp-8841')->alwaysOnDisplay());
        $this->assertSame(['phone_setting.backlight_time' => '0'], PhoneTemplates::forModel('yealink-t46u')->alwaysOnDisplay());
        $this->db->exec('DELETE FROM pbx_phones');
        $this->assertTrue($this->save('yealink-t46u', '')['success']);
        $ctx = PhoneProvisionService::buildContext($this->phone(), PhoneProvisionService::userRow($this->userId));
        $this->assertSame('0', $ctx['extra_settings']['phone_setting.backlight_time']);
        $this->assertStringContainsString('phone_setting.backlight_time = 0', PhoneTemplates::forModel('yealink-t46u')->render($ctx));

        // The provisioning form stores the switch, and takes it away.
        $form = PhoneProvisionService::settings();
        $form['csrf_token'] = self::CSRF;
        $form['provision_codecs'] = ['pcma'];
        unset($form['provision_display_always_on']);
        $this->assertTrue(PhoneProvisionService::saveSettings($form)['success']);
        $this->assertSame('0', PhoneProvisionService::settings()['provision_display_always_on']);
        $form['provision_display_always_on'] = '1';
        $this->assertTrue(PhoneProvisionService::saveSettings($form)['success']);
        $this->assertSame('1', PhoneProvisionService::settings()['provision_display_always_on']);
    }

    public function testWrongLinesAreRefusedAndNothingIsSaved(): void
    {
        foreach (["Back_Light_Timer Always On", "<Admin_Passwd>x</Admin_Passwd>", "xmlns = x", "Bad Name = 1", "A = " . "\x01", 'Long = ' . str_repeat('x', 501)] as $bad) {
            $r = $this->save('cisco-spa514g', $bad);
            $this->assertFalse($r['success'], $bad);
            $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM pbx_phones')->fetchColumn(), 'the phone is not saved either: ' . $bad);
        }

        // A phone saved without the field (CSV import, the waiting list) keeps its own settings.
        $this->assertTrue($this->save('cisco-spa514g', 'Back_Light_Timer = 10 s')['success']);
        $id = (int) $this->phone()['id'];
        $r = PhoneProvisionService::savePhone(['csrf_token' => self::CSRF, 'id' => $id, 'mac' => self::MAC, 'model' => 'cisco-spa514g', 'user_id' => $this->userId]);
        $this->assertTrue($r['success']);
        $this->assertSame('Back_Light_Timer = 10 s', $this->phone()['extra_settings']);

        // Values cannot break out of the XML file.
        $this->assertTrue($this->save('cisco-spa514g', 'Short_Name_2_ = </Short_Name_2_><Admin_Passwd>x', $id)['success']);
        $p = $this->spaFile();
        $this->assertSame('</Short_Name_2_><Admin_Passwd>x', $p['Short_Name_2_']);
        $this->assertNotSame('x', $p['Admin_Passwd']);
    }

    public function testAModelWithoutExtraSettingsTakesNone(): void
    {
        $plain = null;
        foreach (PhoneModels::MODELS as $key => $m) {
            $tpl = PhoneTemplates::forModel($key);
            if ($tpl !== null && !$tpl->supportsExtraSettings()) {
                $plain = $key;
                break;
            }
        }
        if ($plain === null) {
            $this->markTestSkipped('every model takes extra settings');
        }
        $r = $this->save($plain, 'Some_Setting = 1');
        $this->assertFalse($r['success']);
        $this->assertStringContainsString(t('phones.own_err_model'), (string) $r['error']);
        $this->assertTrue($this->save($plain, '')['success'], 'an empty field is fine on any model');
    }

    public function testSnomAttributeOverridesAlignCaseInsensitively(): void
    {
        $this->modelSettings('snom-d785', '<Language perm="R">English</Language>');
        $extra = PhoneModelSettingsService::forPhone([
            'model' => 'snom-d785',
            'extra_settings' => '<language perm="RW">Deutsch</language>',
        ]);
        $this->assertSame(['Language' => 'Deutsch'], $extra['settings']);
        $this->assertSame(['Language' => ['perm' => 'RW']], $extra['attributes']);
        $this->db->exec("DELETE FROM pbx_phone_model_settings WHERE model = 'snom-d785'");
        PhoneModelSettingsService::resetCache();
    }
}
