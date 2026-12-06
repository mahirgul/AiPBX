<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/repositories/MyPhoneRepository.php';

/**
 * Contract tests for the DND write path, written before it is consolidated.
 *
 * The portal form, the mobile API, the browser phone and the Assistant/MCP all
 * write `sys_users.dnd_enabled`; only the storage shape below is shared. Audit
 * labels, approval/undo and the Apply queue stay per entry point.
 *
 * `web/api/mobile/features.php` already keeps the stored value when a request
 * omits `dnd_enabled`; the portal form treats an unchecked box as "off" (its
 * hidden field is part of the form). Both rules must survive the refactor.
 */
final class MyPhoneDndContractTest extends TestCase
{
    private PDO $db;
    private int $id;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->db->exec("DELETE FROM sys_users WHERE extension = '7403'");
        $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active, dnd_enabled)
            VALUES ('dndtest7403', '', 'DND Contract', 'user', '7403', 'sip', 1, 0)")->execute();
        $this->id = (int) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->db->exec("DELETE FROM sys_users WHERE extension = '7403'");
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return $this->db->query("SELECT dnd_enabled, call_forward_number, cf_busy_number, cf_noanswer_number,
                cf_noanswer_timeout, allowed_phone_mode FROM sys_users WHERE id = {$this->id}")->fetch(PDO::FETCH_ASSOC);
    }

    public function testDndIsWrittenTogetherWithForwardingAndMode(): void
    {
        MyPhoneRepository::updatePhoneSettings($this->id, 1, '100', 'web,mobil', '101', '102', 30);
        $row = $this->row();
        $this->assertSame(1, (int) $row['dnd_enabled']);
        $this->assertSame('100', $row['call_forward_number']);
        $this->assertSame('101', $row['cf_busy_number']);
        $this->assertSame('102', $row['cf_noanswer_number']);
        $this->assertSame(30, (int) $row['cf_noanswer_timeout']);
        $this->assertSame('web,mobil', $row['allowed_phone_mode']);

        MyPhoneRepository::updatePhoneSettings($this->id, 0, '', 'web');
        $row = $this->row();
        $this->assertSame(0, (int) $row['dnd_enabled'], 'DND off is written, not skipped');
        $this->assertNull($row['call_forward_number'], 'an emptied forward is stored as NULL');
        $this->assertNull($row['cf_busy_number']);
        $this->assertNull($row['cf_noanswer_number']);
    }

    public function testTheSameDndValueIsANoOpForTheStoredRow(): void
    {
        MyPhoneRepository::updatePhoneSettings($this->id, 1, '100', 'web', '101', '102', 30);
        $first = $this->row();
        MyPhoneRepository::updatePhoneSettings($this->id, 1, '100', 'web', '101', '102', 30);
        $this->assertSame($first, $this->row(), 'writing the same settings must not change the row');
    }

    public function testOmittedDndPreservesTheCurrentValueWhileSavingOtherSettings(): void
    {
        MyPhoneRepository::setDnd($this->id, true);
        MyPhoneRepository::updatePhoneSettings($this->id, null, '100', 'web');

        $row = $this->row();
        $this->assertSame(1, (int) $row['dnd_enabled']);
        $this->assertSame('100', $row['call_forward_number']);
    }

    public function testTheNoAnswerTimeoutIsClamped(): void
    {
        MyPhoneRepository::updatePhoneSettings($this->id, 1, '', 'web', '', '', 4);
        $this->assertSame(5, (int) $this->row()['cf_noanswer_timeout']);
        MyPhoneRepository::updatePhoneSettings($this->id, 1, '', 'web', '', '', 500);
        $this->assertSame(120, (int) $this->row()['cf_noanswer_timeout']);
    }

    public function testSetDndReportsTheChangeAndThePreviousValue(): void
    {
        $this->assertSame(['changed' => true, 'previous' => false], MyPhoneRepository::setDnd($this->id, true));
        $this->assertSame(1, (int) $this->row()['dnd_enabled']);
        $this->assertSame(['changed' => false, 'previous' => true], MyPhoneRepository::setDnd($this->id, true));
        $this->assertSame(['changed' => true, 'previous' => true], MyPhoneRepository::setDnd($this->id, false));
        $this->assertSame(0, (int) $this->row()['dnd_enabled']);

        // The browser phone already read the locked row: pass it, no second SELECT.
        $this->db->exec("UPDATE sys_users SET dnd_enabled = 1 WHERE id = {$this->id}");
        $this->assertSame(['changed' => false, 'previous' => true], MyPhoneRepository::setDnd($this->id, true, true));
        $this->assertSame(['changed' => true, 'previous' => true], MyPhoneRepository::setDnd($this->id, false, true));
        $this->assertSame(0, (int) $this->row()['dnd_enabled']);
    }

    public function testSetDndDoesNotClaimAChangeForAMissingUser(): void
    {
        $missing = (int) $this->db->query('SELECT MAX(id) FROM sys_users')->fetchColumn() + 1000;
        $this->assertSame(['changed' => false, 'previous' => null], MyPhoneRepository::setDnd($missing, true));
    }

    public function testPhoneSettingsAndFollowMeNoOpDetection(): void
    {
        MyPhoneRepository::updatePhoneSettings($this->id, 1, '100', 'web', '101', '102', 30);
        $current = MyPhoneRepository::getUserExtensionDetails($this->id);
        $this->assertNotNull($current);

        $this->assertFalse(MyPhoneRepository::phoneSettingsChanged($current, 1, '100', 'web', '101', '102', 30));
        $this->assertFalse(MyPhoneRepository::phoneSettingsChanged($current, null, '100', 'web', '101', '102', 30));
        $this->assertTrue(MyPhoneRepository::phoneSettingsChanged($current, 0, '100', 'web', '101', '102', 30));
        $this->assertTrue(MyPhoneRepository::phoneSettingsChanged($current, 1, '105', 'web', '101', '102', 30));
        $this->assertTrue(MyPhoneRepository::phoneSettingsChanged($current, 1, '100', 'web,mobil', '101', '102', 30));

        $this->assertFalse(MyPhoneRepository::followMeChanged($current, []));
        $this->assertFalse(MyPhoneRepository::followMeChanged($current, [
            'followme_numbers' => null,
            'followme_mode' => 'sequential',
            'followme_ring_time' => 20,
            'followme_confirm' => 1,
        ]));
        $this->assertTrue(MyPhoneRepository::followMeChanged($current, [
            'followme_numbers' => '05320000000',
            'followme_mode' => 'sequential',
            'followme_ring_time' => 20,
            'followme_confirm' => 1,
        ]));
    }
}
