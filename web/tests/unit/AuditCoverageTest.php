<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../Fixtures.php';
require_once __DIR__ . '/../../src/asterisk_sync.php';
require_once __DIR__ . '/../../src/helpers.php';

/** Changes that used to leave no trace in Security → Audit log. */
final class AuditCoverageTest extends TestCase
{
    private const CSRF = 'audit-coverage';

    protected function setUp(): void
    {
        Fixtures::load();
        $_SESSION['csrf_token'] = self::CSRF;
        $_SESSION['user_id'] = null;
    }

    private function lastAudit(): array
    {
        return getDB()->query('SELECT entity_type, entity_label, action FROM sys_audit_log ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function testDeletingATimeGroupIsLogged(): void
    {
        $db = getDB();
        $db->exec("INSERT INTO pbx_time_groups (title, time_start, time_end, days_of_week, is_active) VALUES ('Audit test group', '08:00', '17:00', '1,2,3', 1)");
        $id = (int) $db->lastInsertId();
        $res = TimeConditionService::deleteTimeGroup($id, self::CSRF);
        $this->assertTrue($res['success'] ?? false, $res['error'] ?? '');
        $this->assertSame(['entity_type' => 'time_group', 'entity_label' => 'Audit test group', 'action' => 'delete'], $this->lastAudit());
    }

    public function testGoogleSignInSettingsAreLoggedWithoutTheSecret(): void
    {
        $res = GoogleAuthService::saveSettings(['google_oauth_enabled' => '1', 'google_client_id' => 'id.apps.example', 'google_client_secret' => 'very-secret-value']);
        $this->assertTrue($res['success'] ?? false, $res['error'] ?? '');
        $row = $this->lastAudit();
        $this->assertSame('settings', $row['entity_type']);
        $this->assertStringContainsString('client secret changed', $row['entity_label']);
        $this->assertStringNotContainsString('very-secret-value', (string) json_encode(getDB()->query('SELECT * FROM sys_audit_log ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC)));
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'google_%'");
    }

    public function testRemovingAWaitingPhoneIsLogged(): void
    {
        $db = getDB();
        $db->exec("INSERT INTO pbx_phones_waiting (mac, vendor, ip, user_agent, request_count, first_seen_at, last_seen_at) VALUES ('001122aabbcc', 'test', '192.0.2.5', 'ua', 1, NOW(), NOW())");
        $id = (int) $db->lastInsertId();
        $res = PhoneProvisionService::deleteWaiting($id, self::CSRF);
        $this->assertTrue($res['success'] ?? false, $res['error'] ?? '');
        $row = $this->lastAudit();
        $this->assertSame(['phone_waiting', 'delete'], [$row['entity_type'], $row['action']]);
        $this->assertStringContainsStringIgnoringCase('00:11:22:aa:bb:cc', $row['entity_label']);
    }

    public function testRecordsWithoutADomainAreFoundUnderTheirArea(): void
    {
        require_once __DIR__ . '/../../src/repositories/AuditLogRepository.php';
        $db = getDB();
        // An older row: written before the domain was filled in from the type.
        $db->exec("INSERT INTO sys_audit_log (domain, entity_type, entity_id, entity_label, action, created_at)
                   VALUES (NULL, 'firewall', 'x', 'audit-domain-test old firewall rule', 'create', NOW())");
        writeAuditLog(null, 'role', 'y', 'audit-domain-test new role', 'update');
        $this->assertSame('users', $db->query("SELECT domain FROM sys_audit_log WHERE entity_label = 'audit-domain-test new role'")->fetchColumn());

        $find = fn(string $domain) => array_column(AuditLogRepository::search(0, time() + 60, $domain, '', '', 'audit-domain-test'), 'effective_domain', 'entity_label');
        $this->assertSame(['audit-domain-test old firewall rule' => 'security'], $find('security'));
        $this->assertSame(['audit-domain-test new role' => 'users'], $find('users'));
        $this->assertCount(2, $find(''));
    }

    public function testAllActiveAuditDomainsAreFilterableAndTranslated(): void
    {
        $ctrlSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/controllers/AuditLogController.php');
        preg_match('/\$audit_domains\s*=\s*array_merge\(PENDING_SYNC_DOMAIN_MAP,\s*\[(.*?)\]\);/s', $ctrlSrc, $m);
        preg_match_all("/'([^']+)'\s*=>/", $m[1] ?? '', $dm);
        $controllerDomains = array_unique(array_merge(array_keys(PENDING_SYNC_DOMAIN_MAP), $dm[1]));

        $expectedDomains = [
            'call_center', 'cc_board', 'my_phone', 'chat', 'pbx', 'asterisk',
            'call_quality', 'settings', 'fail2ban', 'directory_sync', 'integrations',
            'health', 'ha', 'backup', 'ai_models', 'ai_voicemail', 'ai_agents',
            'ai_settings', 'ai-engineer', 'network', 'fax',
        ];
        foreach ($expectedDomains as $d) {
            $this->assertContains($d, $controllerDomains, "Audit domain '{$d}' must appear in AuditLogController filter");
        }

        // Verify pending_sync domain keys exist in both en and tr
        $en = require dirname(__DIR__, 2) . '/lang/en.php';
        $tr = require dirname(__DIR__, 2) . '/lang/tr.php';
        foreach (['voicemail', 'signaling', 'conferences', 'ring_groups', 'permissions', 'ai_engineer'] as $dom) {
            $this->assertArrayHasKey('pending_sync.domain_' . $dom, $en);
            $this->assertArrayHasKey('pending_sync.domain_' . $dom, $tr);
        }
    }

    public function testFaxUnitToggleAndDeleteLogUnderFaxDomain(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/FaxSettingsService.php';
        $db = getDB();
        $db->exec("DELETE FROM sys_did_mappings WHERE did_extension = '88991'");
        try {
            $res = FaxSettingsService::saveAccount([
                'csrf_token' => self::CSRF,
                'department_name' => 'zzAuditFaxUnit',
                'did_extension' => '88991',
                'is_active' => 1,
            ]);
            $this->assertTrue($res['success'] ?? false, $res['error'] ?? '');
            $id = (int) $db->query("SELECT id FROM sys_did_mappings WHERE did_extension = '88991'")->fetchColumn();
            $this->assertGreaterThan(0, $id);

            FaxSettingsService::toggleAccount(['csrf_token' => self::CSRF, 'did_id' => 'm' . $id]);
            $toggleRow = $db->query("SELECT domain, entity_type, action FROM sys_audit_log WHERE domain = 'fax' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['domain' => 'fax', 'entity_type' => 'fax_unit', 'action' => 'update'], $toggleRow);

            FaxSettingsService::deleteAccount(['csrf_token' => self::CSRF, 'did_id' => 'm' . $id]);
            $delRow = $db->query("SELECT domain, entity_type, action FROM sys_audit_log WHERE domain = 'fax' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['domain' => 'fax', 'entity_type' => 'fax_unit', 'action' => 'delete'], $delRow);
        } finally {
            $db->exec("DELETE FROM sys_did_mappings WHERE did_extension = '88991'");
        }
    }

    public function testToggleSystemUserWithoutExtensionWritesAuditLog(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_users WHERE username = 'zz_audit_noext'");
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, email, role, is_active, is_device, token_epoch)
                       VALUES ('zz_audit_noext', '', 'Audit NoExt User', 'noext@example.com', 'read_only_admin', 1, 0, 0)");
            $id = (int) $db->lastInsertId();

            $res = PBXHelper::toggleStatus('sys_users', $id, self::CSRF);
            $this->assertTrue($res['success'] ?? false, $res['error'] ?? '');

            $row = $db->query("SELECT domain, entity_type, entity_id, action FROM sys_audit_log WHERE domain = 'users' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['domain' => 'users', 'entity_type' => 'user', 'entity_id' => (string) $id, 'action' => 'update'], $row);
        } finally {
            $db->exec("DELETE FROM sys_users WHERE username = 'zz_audit_noext'");
        }
    }

    public function testAiBindingSaveWritesAuditLogOnChange(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/ai/AiBindingService.php';
        $db = getDB();
        $db->exec("DELETE FROM ai_bindings WHERE feature = 'zz_audit_feature'");
        try {
            // Pre-seed an explicit binding and clear it via save() -> triggers change audit without requiring a live provider
            $db->exec("INSERT INTO ai_bindings (feature, scope_ref, task, language, mode, model_ref_id, updated_at)
                       VALUES ('zz_audit_feature', 'global', 'tts', 'default', 'explicit', 'local:piper-test', NOW())");

            AiBindingService::save('zz_audit_feature', 'tts', '');
            $row = $db->query("SELECT domain, entity_type, entity_id, action FROM sys_audit_log WHERE domain = 'ai_models' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['domain' => 'ai_models', 'entity_type' => 'ai_binding', 'entity_id' => 'zz_audit_feature:tts', 'action' => 'update'], $row);
        } finally {
            $db->exec("DELETE FROM ai_bindings WHERE feature = 'zz_audit_feature'");
        }
    }
}
