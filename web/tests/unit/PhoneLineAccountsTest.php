<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';
require_once __DIR__ . '/../../src/services/phones/PhoneTemplates.php';

/**
 * A "line" key that names a device-only extension makes the phone register that extension as one
 * more account, next to the user's own line. Only a device-only extension: a key must not make a
 * phone register as another person.
 */
final class PhoneLineAccountsTest extends TestCase
{
    private const OWN = '7410';
    private const DEVICE = '7411';
    private const DEVICE2 = '7412';
    private const PERSON = '7413';
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->cleanUp();
        $ins = $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active, is_device)
            VALUES (?, '', ?, '', 'user', ?, 'sip', ?, 1, ?)");
        $ins->execute(['lineacct_own', 'Own Line', self::OWN, 'Own-Secret-1!', 0]);
        $ins->execute(['lineacct_dev', 'Lobby', self::DEVICE, 'Lobby-Secret-2!', 1]);
        $ins->execute(['lineacct_dev2', 'Door', self::DEVICE2, 'Door-Secret-3!', 1]);
        $ins->execute(['lineacct_person', 'Somebody Else', self::PERSON, 'Person-Secret-4!', 0]);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        $this->db->exec("DELETE FROM sip WHERE id IN ('" . self::OWN . "', '" . self::DEVICE . "', '" . self::DEVICE2 . "', '" . self::PERSON . "')");
        $this->db->exec("DELETE FROM sys_users WHERE username LIKE 'lineacct\\_%'");
    }

    /** @return list<array<string, mixed>> */
    private function keys(): array
    {
        return [
            ['page' => 0, 'position' => 1, 'type' => 'line', 'target' => '', 'label' => 'Me'],
            ['page' => 0, 'position' => 2, 'type' => 'line', 'target' => self::DEVICE, 'label' => 'Lobby'],
            ['page' => 0, 'position' => 3, 'type' => 'blf', 'target' => self::PERSON, 'label' => 'BLF'],
            ['page' => 0, 'position' => 4, 'type' => 'line', 'target' => self::DEVICE2, 'label' => 'Door'],
            ['page' => 0, 'position' => 5, 'type' => 'line', 'target' => self::DEVICE, 'label' => 'Lobby again'],
        ];
    }

    private function context(string $model): array
    {
        [$keys, $accounts] = PhoneProvisionService::lineAccounts($this->keys(), $model, self::OWN);
        return [
            'mac' => '001565aabbcc', 'model' => $model, 'extension' => self::OWN,
            'display_name' => 'Own Line', 'sip_password' => 'Own-Secret-1!',
            'server' => 'pbx.test.example', 'proxy' => '', 'port' => 5060, 'transport' => 'udp', 'srtp' => 1,
            'codecs' => ['g722', 'pcma'], 'ntp' => 'pool.ntp.org', 'utc_offset' => 180, 'language' => 'en',
            'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => 'Admin-1',
            'keys' => $keys, 'accounts' => $accounts,
        ];
    }

    public function testLineKeysOfDeviceExtensionsBecomeAccounts(): void
    {
        [$keys, $accounts] = PhoneProvisionService::lineAccounts($this->keys(), 'yealink-t46u', self::OWN);
        $this->assertSame([2, 3], array_keys($accounts));
        $this->assertSame(self::DEVICE, $accounts[2]['extension']);
        $this->assertSame('Lobby-Secret-2!', $accounts[2]['sip_password']);
        $this->assertSame([1, 2, 1, 3, 2], array_column($keys, 'account'), 'the same extension twice is one account');
    }

    public function testTheModelLimitAndVanishedDevicesFallBackToTheOwnLine(): void
    {
        // The T31G registers two accounts: the second device has no place.
        [$keys, $accounts] = PhoneProvisionService::lineAccounts($this->keys(), 'yealink-t31g', self::OWN);
        $this->assertSame([2], array_keys($accounts));
        $this->assertSame([1, 2, 1, 1, 2], array_column($keys, 'account'));

        // A model with one account, and a device that became a person since the key was saved.
        $this->assertSame([], PhoneProvisionService::lineAccounts($this->keys(), 'yealink-t30', self::OWN)[1]);
        $this->db->exec("UPDATE sys_users SET is_device = 0 WHERE extension = '" . self::DEVICE . "'");
        $this->assertSame([self::DEVICE2], array_column(PhoneProvisionService::lineAccounts($this->keys(), 'yealink-t46u', self::OWN)[1], 'extension'));
    }

    public function testALineKeyTakesOnlyADeviceExtension(): void
    {
        $key = fn(string $target): array => [['page' => 0, 'position' => 1, 'type' => 'line', 'target' => $target, 'label' => '']];
        $this->assertSame(self::DEVICE, PhoneProvisionService::validateKeys($key(self::DEVICE))[0]['target']);
        $this->assertSame('', PhoneProvisionService::validateKeys($key(''))[0]['target']);
        // Anything that is no number is dropped, as before this feature.
        $this->assertSame('', PhoneProvisionService::validateKeys($key('ignored'))[0]['target']);
        $this->assertSame('', PhoneProvisionService::validateKeys($key(self::DEVICE . "\nx"))[0]['target']);
        foreach ([self::PERSON, '99999'] as $bad) {
            try {
                PhoneProvisionService::validateKeys($key($bad));
                $this->fail("a line key took '{$bad}'");
            } catch (\Exception $e) {
                $this->assertStringContainsString('device-only', $e->getMessage());
            }
        }
    }

    public function testYealinkWritesTheAccountsAndBindsTheKeys(): void
    {
        $out = (new YealinkTemplate())->render($this->context('yealink-t46u'));
        $this->assertStringContainsString('account.1.user_name = ' . self::OWN, $out);
        $this->assertStringContainsString('account.2.user_name = ' . self::DEVICE, $out);
        $this->assertStringContainsString('account.2.password = Lobby-Secret-2!', $out);
        $this->assertStringContainsString('account.2.sip_server.1.address = pbx.test.example', $out);
        $this->assertStringContainsString('account.3.user_name = ' . self::DEVICE2, $out);
        $this->assertStringNotContainsString('account.4.', $out);
        $this->assertStringNotContainsString('Person-Secret-4!', $out);
        $this->assertStringContainsString("linekey.1.type = 15\nlinekey.1.line = 1\n", $out);
        $this->assertStringContainsString("linekey.2.type = 15\nlinekey.2.line = 2\n", $out);
        $this->assertStringContainsString("linekey.3.type = 16\nlinekey.3.line = 1\n", $out, 'a BLF key stays on the own line');
        $this->assertStringContainsString("linekey.4.type = 15\nlinekey.4.line = 3\n", $out);
    }

    public function testSnomWritesTheIdentitiesAndBindsTheKeys(): void
    {
        $out = (new SnomTemplate())->render($this->context('snom-d785'));
        $this->assertStringContainsString('<user_name idx="1" perm="">' . self::OWN . '</user_name>', $out);
        $this->assertStringContainsString('<user_name idx="2" perm="">' . self::DEVICE . '</user_name>', $out);
        $this->assertStringContainsString('<user_pass idx="2" perm="">Lobby-Secret-2!</user_pass>', $out);
        $this->assertStringContainsString('<user_host idx="3" perm="">pbx.test.example</user_host>', $out);
        $this->assertStringContainsString('<fkey idx="0" context="active" label="Me" perm="">line</fkey>', $out);
        $this->assertStringContainsString('<fkey idx="1" context="2" label="Lobby" perm="">line</fkey>', $out);
        $this->assertStringContainsString('<fkey idx="3" context="3" label="Door" perm="">line</fkey>', $out);
        $this->assertNotFalse(simplexml_load_string($out), 'well-formed XML');
    }

    public function testGrandstreamWritesTheAccounts(): void
    {
        $out = (new GrandstreamTemplate())->render($this->context('grandstream-gxp2170'));
        $xml = simplexml_load_string($out);
        $this->assertNotFalse($xml);
        $p = (array) $xml->config;
        $this->assertSame(self::OWN, (string) $p['P35']);
        $this->assertSame(['1', self::DEVICE, self::DEVICE, 'Lobby-Secret-2!', 'pbx.test.example:5060'],
            [(string) $p['P401'], (string) $p['P404'], (string) $p['P405'], (string) $p['P406'], (string) $p['P402']]);
        $this->assertSame([self::DEVICE2, 'Door-Secret-3!'], [(string) $p['P504'], (string) $p['P506']]);
        $this->assertArrayNotHasKey('P601', $p);
    }

    public function testAPhoneWithoutDeviceLinesIsWrittenAsBefore(): void
    {
        $ctx = $this->context('yealink-t46u');
        $ctx['keys'] = [['page' => 0, 'position' => 1, 'type' => 'line', 'target' => '', 'label' => '', 'account' => 1]];
        $ctx['accounts'] = [];
        $withKey = (new YealinkTemplate())->render($ctx);
        unset($ctx['accounts'], $ctx['keys'][0]['account']);
        $this->assertSame((new YealinkTemplate())->render($ctx), $withKey, 'a context from before this feature renders the same');
        $this->assertStringNotContainsString('account.2.', $withKey);
    }

    public function testPreviewMasksSecondaryAccountPasswordsUnlessRevealed(): void
    {
        $ownId = (int) $this->db->query("SELECT id FROM sys_users WHERE username = 'lineacct_own'")->fetchColumn();
        $this->assertGreaterThan(0, $ownId);
        // Include XML-special characters in a secondary SIP password to verify both plain and XML-escaped masking.
        $this->db->prepare("UPDATE sys_users SET sip_password = ? WHERE username = 'lineacct_dev'")
            ->execute(['Lobby&Sec<2>!']);
        $_SESSION['csrf_token'] = 'lineacct-preview-csrf';
        $saveKeys = PhoneProvisionService::saveKeys($ownId, $this->keys(), 'lineacct-preview-csrf');
        $this->assertTrue($saveKeys['success'], (string) ($saveKeys['error'] ?? ''));

        $macs = ['001565cc0001', '000b82cc0002'];
        try {
            $yealinkId = PhoneProvisionService::upsertPhone(0, $macs[0], 'yealink-t46u', $ownId);
            $gsId = PhoneProvisionService::upsertPhone(0, $macs[1], 'grandstream-gxp2170', $ownId);
            $yealink = PhoneProvisionService::getPhone($yealinkId);
            $gs = PhoneProvisionService::getPhone($gsId);
            $this->assertNotNull($yealink);
            $this->assertNotNull($gs);

            foreach ([$yealink, $gs] as $phone) {
                $masked = PhoneProvisionService::previewFiles($phone, false);
                $this->assertNotNull($masked);
                $maskedBody = implode("\n", array_column($masked, 'content'));
                $this->assertStringNotContainsString('Own-Secret-1!', $maskedBody);
                $this->assertStringNotContainsString('Lobby&Sec<2>!', $maskedBody);
                $this->assertStringNotContainsString('Lobby&amp;Sec&lt;2&gt;!', $maskedBody);
                $this->assertStringNotContainsString('Door-Secret-3!', $maskedBody);
                $this->assertStringContainsString('••••••••', $maskedBody);

                $revealed = PhoneProvisionService::previewFiles($phone, true);
                $this->assertNotNull($revealed);
                $revealedBody = implode("\n", array_column($revealed, 'content'));
                $this->assertStringContainsString('Own-Secret-1!', $revealedBody);
                $this->assertStringContainsString('Door-Secret-3!', $revealedBody);
            }
        } finally {
            $this->db->prepare('DELETE FROM pbx_phone_keys WHERE user_id = ?')->execute([$ownId]);
            $this->db->exec("DELETE FROM pbx_phones WHERE mac IN ('" . implode("','", $macs) . "')");
        }
    }

    public function testDectBaseMultiAccountCapacitiesAndTemplates(): void
    {
        $this->assertTrue(PhoneModels::isDect('yealink-w80b'));
        $this->assertTrue(PhoneModels::isDect('snom-m700'));
        $this->assertTrue(PhoneModels::isDect('gigaset-n870'));
        $this->assertTrue(PhoneModels::isDect('grandstream-dp755'));
        $this->assertFalse(PhoneModels::isDect('yealink-t46u'));

        $caps = PhoneModels::accountCapacities();
        $this->assertSame(8, $caps['yealink-w60b']);
        $this->assertSame(10, $caps['yealink-w70b']);
        $this->assertSame(100, $caps['yealink-w80b']);
        $this->assertSame(250, $caps['yealink-w90b']);
        $this->assertSame(20, $caps['snom-m400']);
        $this->assertSame(40, $caps['snom-m700']);
        $this->assertSame(100, $caps['snom-m900']);
        $this->assertSame(6, $caps['gigaset-n510']);
        $this->assertSame(20, $caps['gigaset-n670']);
        $this->assertSame(30, $caps['gigaset-n720']);
        $this->assertSame(60, $caps['gigaset-n870']);
        $this->assertSame(20, $caps['grandstream-dp755']);

        // Assigned real user + device extensions become accounts 2..N even without DSS line keys.
        $assigned = [
            ['extension' => self::PERSON, 'full_name' => 'Somebody Else', 'sip_password' => 'Person-Secret-4!'],
            ['extension' => self::DEVICE, 'full_name' => 'Lobby', 'sip_password' => 'Lobby-Secret-2!'],
        ];
        [$keys, $accounts] = PhoneProvisionService::lineAccounts([], 'yealink-w80b', self::OWN, $assigned);
        $this->assertSame([], $keys);
        $this->assertSame([2, 3], array_keys($accounts));
        $this->assertSame(self::PERSON, $accounts[2]['extension']);
        $this->assertSame(self::DEVICE, $accounts[3]['extension']);

        $baseCtx = [
            'mac' => '001565dd0001', 'extension' => self::OWN,
            'display_name' => 'Own Line', 'sip_password' => 'Own-Secret-1!',
            'server' => 'pbx.test.example', 'proxy' => '', 'port' => 5060, 'transport' => 'udp', 'srtp' => 1,
            'codecs' => ['g722', 'pcma'], 'ntp' => 'pool.ntp.org', 'utc_offset' => 180, 'language' => 'en',
            'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => 'Admin-1',
            'keys' => [], 'accounts' => $accounts,
        ];

        // Yealink W80B: accounts 1..3 + 1-to-1 handset line assignment (overridable via extra_settings).
        $yl = (new YealinkTemplate())->render(['model' => 'yealink-w80b', 'extra_settings' => ['handset.2.incoming_lines' => '1,2']] + $baseCtx);
        $this->assertStringContainsString('account.1.user_name = ' . self::OWN, $yl);
        $this->assertStringContainsString('account.2.user_name = ' . self::PERSON, $yl);
        $this->assertStringContainsString('account.3.user_name = ' . self::DEVICE, $yl);
        $this->assertStringContainsString("handset.1.incoming_lines = 1\nhandset.1.dial_out_lines = 1\nhandset.1.dial_out_default_line = 1", $yl);
        $this->assertStringContainsString('handset.2.incoming_lines = 1,2', $yl);
        $this->assertStringContainsString('handset.3.dial_out_default_line = 3', $yl);

        // Single-account Yealink W70B keeps factory handset routing (no handset.1.* lines forced).
        $ylSingle = (new YealinkTemplate())->render(['model' => 'yealink-w70b', 'accounts' => []] + $baseCtx);
        $this->assertStringNotContainsString('handset.1.', $ylSingle);

        // Snom M700 DECT: XML identities idx="1..3".
        $snom = (new SnomTemplate())->render(['model' => 'snom-m700'] + $baseCtx);
        $this->assertNotFalse(simplexml_load_string($snom));
        $this->assertStringContainsString('<user_name idx="2" perm="">' . self::PERSON . '</user_name>', $snom);
        $this->assertStringContainsString('<user_name idx="3" perm="">' . self::DEVICE . '</user_name>', $snom);

        // Gigaset N870 DECT: <Account_1>..<Account_3>.
        $gig = (new GigasetTemplate())->render(['model' => 'gigaset-n870'] + $baseCtx);
        $gigXml = simplexml_load_string($gig);
        $this->assertNotFalse($gigXml);
        $this->assertSame(self::OWN, (string) $gigXml->Account_1->Username);
        $this->assertSame(self::PERSON, (string) $gigXml->Account_2->Username);
        $this->assertSame(self::DEVICE, (string) $gigXml->Account_3->Username);
    }

    public function testSavePhoneAndCsvImportPersistMultipleDectAccounts(): void
    {
        $ids = [];
        foreach (['lineacct_own', 'lineacct_dev', 'lineacct_dev2', 'lineacct_person'] as $u) {
            $ids[$u] = (int) $this->db->query("SELECT id FROM sys_users WHERE username = '{$u}'")->fetchColumn();
        }
        $_SESSION['csrf_token'] = 'dect-multi-csrf';
        $mac1 = '001565de0001';
        $mac2 = '000413de0002';
        try {
            // 1. savePhone with extra_user_ids on Yealink W80B
            $res = PhoneProvisionService::savePhone([
                'csrf_token' => 'dect-multi-csrf',
                'mac' => $mac1,
                'model' => 'yealink-w80b',
                'user_id' => $ids['lineacct_own'],
                'has_extra_accounts' => '1',
                'extra_user_ids' => [$ids['lineacct_person'], $ids['lineacct_dev'], $ids['lineacct_dev2']],
            ]);
            $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));

            $listed = array_column(PhoneProvisionService::listPhones(), null, 'mac');
            $this->assertArrayHasKey($mac1, $listed);
            $this->assertSame(
                [$ids['lineacct_person'], $ids['lineacct_dev'], $ids['lineacct_dev2']],
                $listed[$mac1]['extra_user_ids']
            );
            $this->assertCount(3, $listed[$mac1]['extra_accounts']);

            $preview = PhoneProvisionService::previewFiles($listed[$mac1], true);
            $this->assertNotNull($preview);
            $cfg = $preview[0]['content'];
            $this->assertStringContainsString('account.1.user_name = ' . self::OWN, $cfg);
            $this->assertStringContainsString('account.2.user_name = ' . self::PERSON, $cfg);
            $this->assertStringContainsString('account.3.user_name = ' . self::DEVICE, $cfg);
            $this->assertStringContainsString('account.4.user_name = ' . self::DEVICE2, $cfg);
            $this->assertStringContainsString('handset.4.dial_out_default_line = 4', $cfg);

            // Rejects exceeding a 1-account model's capacity without mutating existing rows
            $tooMany = PhoneProvisionService::savePhone([
                'csrf_token' => 'dect-multi-csrf',
                'mac' => $mac1,
                'model' => 'nec-dt830',
                'user_id' => $ids['lineacct_own'],
                'has_extra_accounts' => '1',
                'extra_user_ids' => [$ids['lineacct_person']],
            ]);
            $this->assertFalse($tooMany['success']);

            // 2. CSV import with numeric extension range (7410-7413) on Snom M700
            $csvRes = PhoneProvisionService::importCsv("mac,model,extension\n{$mac2},snom-m700," . self::OWN . '-' . self::PERSON . "\n");
            $this->assertSame(1, $csvRes['added'], implode('; ', $csvRes['errors']));
            $this->assertSame([], $csvRes['errors']);

            $listed2 = array_column(PhoneProvisionService::listPhones(), null, 'mac');
            $this->assertSame($ids['lineacct_own'], (int) $listed2[$mac2]['user_id']);
            $this->assertCount(3, $listed2[$mac2]['extra_user_ids']);
        } finally {
            $this->db->exec("DELETE FROM pbx_phones WHERE mac IN ('{$mac1}', '{$mac2}')");
        }
    }
}
