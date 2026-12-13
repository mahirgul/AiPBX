<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/core/BaseRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/MyPhoneRepository.php';

final class CallScreeningTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    private function insertUser(string $ext, array $extra = []): int
    {
        $row = array_merge([
            'username' => "cs_{$ext}",
            'password_hash' => '',
            'full_name' => "CS {$ext}",
            'extension' => $ext,
            'sip_password' => "Pass{$ext}!",
            'sip_auth_digest' => 1,
            'extension_type' => 'sip',
            'is_active' => 1,
            'role' => 'user',
            'outbound_group' => 1,
            'cf_noanswer_timeout' => 20,
        ], $extra);
        $this->db->prepare(
            'INSERT INTO sys_users (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
        return (int) $this->db->lastInsertId();
    }

    public function testDisabledByDefaultEmitsNoCallScreeningDialplan(): void
    {
        $this->insertUser('7961');
        $d = implode("\n", buildExtensionDialLines('7961', $this->db)['lines']);
        $this->assertStringNotContainsString('sub-call-screen', $d);
        $this->assertStringNotContainsString('priv-recordintro', $d);
        $this->assertStringNotContainsString('Record(', $d);
    }

    public function testEnabledEmitsScreeningRecordSubroutineAndCleanup(): void
    {
        $this->insertUser('7962', [
            'call_screening_enabled' => 1,
            'voicemail_enabled' => 1,
        ]);
        $d = implode("\n", buildExtensionDialLines('7962', $this->db)['lines']);
        $this->assertStringContainsString('Playback(priv-recordintro)', $d);
        $this->assertStringContainsString('hangup_handler_push)=sub-call-screen-cleanup,s,1(${UNIQUEID})', $d);
        $this->assertStringContainsString('Record(${SCREEN_FILE}.wav,3,10,q)', $d);
        $this->assertStringContainsString('U(sub-call-screen^7962^${SCREEN_FILE}^${CHANNEL(name)})', $d);
        $this->assertStringContainsString('System(rm -f ${SCREEN_FILE}.wav)', $d);
        $this->assertStringContainsString('lbl_screen_vm_', $d);
        $this->assertStringContainsString('lbl_screen_decline_', $d);
        $this->assertStringContainsString('VoiceMail(7962@default,u)', $d);
        $this->assertStringContainsString('dial_plain_', $d);
    }

    public function testRepositoryPersistsCallScreeningSetting(): void
    {
        $userId = $this->insertUser('7963');
        $current = MyPhoneRepository::getUserExtensionDetails($userId);
        $this->assertNotNull($current);
        $this->assertSame(0, (int) ($current['call_screening_enabled'] ?? 0));

        $this->assertTrue(MyPhoneRepository::phoneSettingsChanged($current, 0, '', 'web', '', '', 20, 1));
        $this->assertTrue(MyPhoneRepository::updatePhoneSettings($userId, 0, '', 'web', '', '', 20, 1));

        $updated = MyPhoneRepository::getUserExtensionDetails($userId);
        $this->assertSame(1, (int) ($updated['call_screening_enabled'] ?? 0));
        $this->assertFalse(MyPhoneRepository::phoneSettingsChanged($updated, 0, '', 'web', '', '', 20, 1));
    }

    public function testGeneralDialplanDefinesCallScreenSubroutine(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/src/sync/SyncGeneralDialplan.php');
        $this->assertIsString($src);
        $this->assertStringContainsString('[sub-call-screen]', $src);
        $this->assertStringContainsString('[sub-call-screen-cleanup]', $src);
        $this->assertStringContainsString('Playback(priv-callpending)', $src);
        $this->assertStringContainsString('AIPBX_SCREEN_VM', $src);
        $this->assertStringContainsString('AIPBX_SCREEN_DECLINE', $src);
    }
}
