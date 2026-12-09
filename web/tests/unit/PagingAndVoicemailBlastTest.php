<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/PagingService.php';
require_once dirname(__DIR__, 2) . '/src/services/VoicemailBlastService.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncPaging.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncVoicemail.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncFeatureCodes.php';

final class PagingAndVoicemailBlastTest extends TestCase
{
    private PDO $db;
    private string $csrf = 'test-csrf-w4-paging';

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $_SESSION['csrf_token'] = $this->csrf;
        $_SESSION['user_id'] = null;

        $this->cleanup();

        $insUser = $this->db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, extension, role, extension_type, voicemail_enabled, is_active)
             VALUES (?, 'x', ?, ?, 'user', 'sip', ?, 1)"
        );
        $insUser->execute(['zz_w4_pg_7601', 'Ext 7601', '7601', 1]);
        $insUser->execute(['zz_w4_pg_7602', 'Ext 7602', '7602', 1]);
        $insUser->execute(['zz_w4_pg_7603', 'Ext 7603 NoVM', '7603', 0]);
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        foreach (['extensions_paging.conf', 'extensions_vmblast.conf', 'voicemail_pbx.conf', 'extensions_featurecodes.conf'] as $f) {
            @unlink(ASTERISK_PBX_DIR . '/' . $f);
        }
    }

    private function cleanup(): void
    {
        $this->db->exec("DELETE FROM pbx_dids WHERE did_number = '9997610'");
        $this->db->exec("DELETE FROM pbx_paging_groups WHERE name LIKE 'zz_w4_%'");
        $this->db->exec("DELETE FROM pbx_voicemail_blast_groups WHERE name LIKE 'zz_w4_%'");
        $this->db->exec("DELETE FROM pbx_announcements WHERE title = 'zz_w4_vmblast_intro'");
        $this->db->exec("DELETE FROM sys_users WHERE username LIKE 'zz_w4_pg_%'");
    }

    public function testPagingGroupCrudValidationSyncAndDeleteGuard(): void
    {
        // Reject empty members
        $emptyRes = PagingService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_empty',
            'internal_number' => '7610',
            'members' => [],
        ]);
        $this->assertFalse($emptyRes['success']);

        // Reject nonexistent member extension
        $badExtRes = PagingService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_badext',
            'internal_number' => '7610',
            'members' => ['7601', '99999'],
        ]);
        $this->assertFalse($badExtRes['success']);

        // Reject internal_number collision with active extension 7601
        $dupExtRes = PagingService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_dup',
            'internal_number' => '7601',
            'members' => ['7602'],
        ]);
        $this->assertFalse($dupExtRes['success']);

        // Valid save
        $ok = PagingService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_all_floor',
            'internal_number' => '7610',
            'members' => ['7601', '7602'],
            'duplex' => '1',
            'skip_busy' => '1',
            'auto_answer' => '1',
            'beep' => '0',
            'timeout_sec' => '45',
            'is_active' => '1',
        ]);
        $this->assertTrue($ok['success'], (string) ($ok['error'] ?? ''));

        $row = $this->db->query("SELECT * FROM pbx_paging_groups WHERE name = 'zz_w4_all_floor'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row);
        $id = (int) $row['id'];

        $pending = $this->db->query("SELECT domain FROM sys_pending_sync")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('paging', $pending);
        $this->assertContains('internal_numbers', $pending);

        $this->assertTrue(syncPaging());
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_paging.conf');
        $this->assertStringContainsString('[sub-paging-autoanswer]', $conf);
        $this->assertStringContainsString('Set(PJSIP_HEADER(add,Call-Info)=<sip:127.0.0.1>\\;answer-after=0)', $conf);
        $this->assertStringContainsString('Set(PJSIP_HEADER(add,Alert-Info)=Ring Answer)', $conf);
        $this->assertStringContainsString('Set(PJSIP_HEADER(add,Answer-After)=0)', $conf);
        $this->assertStringContainsString("[app-paging-{$id}]", $conf);
        $this->assertStringContainsString('Page(PJSIP/7601-sip&PJSIP/7602-sip,diqb(sub-paging-autoanswer^s^1),45)', $conf);

        // Delete guard blocks while DID points to this paging group
        $this->db->prepare(
            "INSERT INTO pbx_dids (did_number, title, dest_type, dest_id, is_active) VALUES (?, ?, 'paging', ?, 1)"
        )->execute(['9997610', 'Paging DID', (string) $id]);
        $blocked = PagingService::deleteGroup($id, $this->csrf);
        $this->assertFalse($blocked['success']);

        // Unblock DID and delete cleanly
        $this->db->exec("DELETE FROM pbx_dids WHERE did_number = '9997610'");
        $deleted = PagingService::deleteGroup($id, $this->csrf);
        $this->assertTrue($deleted['success']);
    }

    public function testVoicemailBlastRequiresActiveMailboxesAndSyncsDialplan(): void
    {
        $this->db->exec(
            "INSERT INTO pbx_announcements (title, audio_file, is_active)
             VALUES ('zz_w4_vmblast_intro', 'custom/vmblast_welcome', 1)"
        );
        $annId = (int) $this->db->lastInsertId();

        // Extension 7603 has voicemail_enabled = 0 -> must be rejected
        $badVm = VoicemailBlastService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_vm_invalid',
            'internal_number' => '7620',
            'members' => ['7601', '7603'],
        ]);
        $this->assertFalse($badVm['success']);

        // Extension number collision rejected
        $badNum = VoicemailBlastService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_vm_dupnum',
            'internal_number' => '7602',
            'members' => ['7601'],
        ]);
        $this->assertFalse($badNum['success']);

        // Valid save
        $this->db->exec("DELETE FROM sys_pending_sync");
        $ok = VoicemailBlastService::saveGroup([
            'csrf_token' => $this->csrf,
            'name' => 'zz_w4_sales_vmblast',
            'internal_number' => '7620',
            'members' => ['7601', '7602'],
            'announcement_id' => $annId,
            'skip_instructions' => '1',
            'is_active' => '1',
        ]);
        $this->assertTrue($ok['success'], (string) ($ok['error'] ?? ''));

        $row = $this->db->query("SELECT * FROM pbx_voicemail_blast_groups WHERE name = 'zz_w4_sales_vmblast'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row);
        $id = (int) $row['id'];

        $pending = $this->db->query("SELECT domain FROM sys_pending_sync")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('voicemail', $pending);
        $this->assertContains('internal_numbers', $pending);

        $this->assertTrue(syncVoicemail());
        $vmBlastConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_vmblast.conf');
        $this->assertStringContainsString("[app-vmblast-{$id}]", $vmBlastConf);
        $this->assertStringContainsString('Playback(custom/vmblast_welcome)', $vmBlastConf);
        $this->assertStringContainsString('VoiceMail(7601@default&7602@default,s)', $vmBlastConf);
    }

    public function testIntercomFeatureCodeDialplan(): void
    {
        $exists = $this->db->query("SELECT id FROM pbx_feature_codes WHERE feature_key = 'intercom'")->fetchColumn();
        $inserted = false;
        if (!$exists) {
            $this->db->exec(
                "INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active)
                 VALUES ('intercom', 'Intercom', '*54', 'admin,cc_manager,cc_agent,user', 1)"
            );
            $inserted = true;
        }

        try {
            $this->assertTrue(syncFeatureCodes());
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
            $this->assertStringContainsString('exten => _*54X.,1,', $conf);
            $this->assertStringContainsString('Dial(PJSIP/${INTERCOM_TARGET}-sip,30,b(sub-paging-autoanswer^s^1))', $conf);
        } finally {
            if ($inserted) {
                $this->db->exec("DELETE FROM pbx_feature_codes WHERE feature_key = 'intercom'");
            }
        }
    }
}
