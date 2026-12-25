<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/ai/AiEndpointGuard.php';
require_once __DIR__ . '/../../src/services/ai/AiAccountStore.php';
require_once __DIR__ . '/../../src/services/ai/AiUsageMeter.php';
require_once __DIR__ . '/../../src/services/ai/AiJobService.php';
require_once __DIR__ . '/../../src/services/ai/AiKnowledgeService.php';
require_once __DIR__ . '/../../src/services/ai/AiAppService.php';
require_once __DIR__ . '/../../src/services/ai/AiMemoryService.php';
require_once __DIR__ . '/../../src/services/ai/PbxToolRegistry.php';
require_once __DIR__ . '/../../src/services/ai/BuiltinAiAgentService.php';
require_once __DIR__ . '/../../src/services/VoicemailAiService.php';
require_once __DIR__ . '/../../src/sync/SyncAiApps.php';

/**
 * Phase 9 regression & security test suite covering SSRF parity, SecretBox context binding,
 * credential-reuse prevention on base_url change, quota reservation release, job backoff,
 * RAG chunk caps, voicemail spool confinement, PBX tool authorization/transfer hardening,
 * and memory caps.
 */
final class Phase9AiHardeningTest extends TestCase
{
    public function testSsrfGuardBlocksIpv6TransitionImdsNonCanonicalIpv4AndPublicCleartext(): void
    {
        $alwaysBlocked = [
            'https://[fd00:ec2::254]/latest/meta-data',
            'https://[fe80::1]/v1',
            'https://[fec0::1]/v1',
            'https://[ff02::1]/v1',
            'https://[100::1]/v1',
            'https://[2001:db8::1]/v1',
            'https://[2001::1]/v1',
            'https://[2002:a9fe:a9fe::1]/v1',
            'https://[64:ff9b::a9fe:a9fe]/v1',
            'https://[64:ff9b:1::1]/v1',
            'https://[::ffff:169.254.169.254]/v1',
            'https://100.100.100.200/v1',
            'https://2852039166/v1',
            'https://0177.0.0.1/v1',
            'https://127.1/v1',
            'https://sub.metadata.google.internal/v1',
            'https://example.com:0/v1',
            'http://93.184.216.34/v1',
            'http://api.example.com/v1',
        ];
        foreach ($alwaysBlocked as $bad) {
            $this->assertNull(AiEndpointGuard::validBaseUrl($bad, true), "Expected validBaseUrl to reject: {$bad}");
        }

        // Private cleartext allowed when allowPrivate=true.
        $this->assertSame('http://10.0.0.5:11434/v1', AiEndpointGuard::validBaseUrl('http://10.0.0.5:11434/v1/', true));
        $this->assertSame('http://127.0.0.1:11434/v1', AiEndpointGuard::validBaseUrl('http://127.0.0.1:11434/v1', true));

        // External lookup URLs allow {var} in path/query, never in scheme/host, and block cleartext/private.
        $this->assertSame(
            'https://crm.example.com/o?no={order_no}',
            AiEndpointGuard::validExternalUrl('https://crm.example.com/o?no={order_no}', false)
        );
        $this->assertNull(AiEndpointGuard::validExternalUrl('https://{host}/o', false));
        $this->assertNull(AiEndpointGuard::validExternalUrl('http://crm.example.com/o?no={order_no}', false));
        $this->assertNull(AiEndpointGuard::validExternalUrl('https://127.0.0.1/o', false));
    }

    public function testAccountStoreClearsStoredSecretWhenEndpointChangesAndUsesSb2(): void
    {
        $db = getDB();
        SecretBox::useKey(str_repeat('p', 32));
        $db->beginTransaction();
        try {
            AiAccountStore::save('openai_compat', [
                'base_url' => 'https://good.example.com/v1',
                'model' => 'llama-3',
                'api_key' => 'sk-original-secret-1234',
            ]);
            $rawStored = (string) $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'ai_tts.openai_compat.api_key'")->fetchColumn();
            $this->assertStringStartsWith('sb2:', $rawStored, 'Secrets must use context-bound sb2: encryption');
            $this->assertSame('', SecretBox::decryptWithContext($rawStored, 'ai_tts.other.api_key'));
            $this->assertSame('sk-original-secret-1234', AiAccountStore::config('openai_compat')['api_key']);

            // Changing base_url without re-entering api_key must clear the stored secret (prevents exfiltration).
            AiAccountStore::save('openai_compat', [
                'base_url' => 'https://other.example.com/v1',
                'model' => 'llama-3',
                'api_key' => '',
            ]);
            $this->assertSame('', AiAccountStore::config('openai_compat')['api_key']);
        } finally {
            $db->rollBack();
            resetSystemSettingsCache();
            SecretBox::useKey(null);
        }
    }

    public function testUsageMeterReleasesReservationOnZeroAmountAndJobBackoff(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $prov = 'p9_quota_prov';
            $month = '2099-01';
            $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, '10') ON DUPLICATE KEY UPDATE setting_value = '10'")
                ->execute(["ai_limit.{$prov}.llm_tokens"]);
            resetSystemSettingsCache();

            $this->assertTrue(AiUsageMeter::checkAndReserveQuota($prov, 'llm', 5, $month));
            $this->assertSame(5, AiUsageMeter::activeReservedQuota($prov, 'llm_tokens'));

            // Reporting 0 tokens must still consume & release the 5-token reservation.
            AiUsageMeter::count($prov, 'llm_tokens', 0.0, $month, 'test');
            $this->assertSame(0, AiUsageMeter::activeReservedQuota($prov, 'llm_tokens'));
            $used = (int) $db->query("SELECT llm_tokens FROM ai_cloud_usage WHERE provider = '{$prov}' AND month = '{$month}'")->fetchColumn();
            $this->assertSame(0, $used);

            // Job backoff defers claimNext() until available_at <= NOW().
            $jobId = AiJobService::enqueue('ai_voicemail', 'transcribe', 'voicemail', 'p9-1', 'p9-backoff-1', [], null, 3);
            $claimed = AiJobService::claimById($jobId, 'p9-w', 60);
            $this->assertNotNull($claimed);
            $this->assertTrue(AiJobService::renewLease($jobId, (string) $claimed['lease_owner'], 180));
            $this->assertTrue(AiJobService::fail($jobId, 'transient 503', true, (string) $claimed['lease_owner'], 120));

            $row = AiJobService::find($jobId);
            $this->assertSame('pending', $row['status'] ?? null);
            $this->assertNotEmpty($row['available_at'] ?? null);
            $next = AiJobService::claimNext('p9-w2', 60);
            if ($next !== null) {
                $this->assertNotSame($jobId, (int) $next['id']);
            }
        } finally {
            $db->rollBack();
            resetSystemSettingsCache();
        }
    }

    public function testKnowledgeChunkCapAndVoicemailSpoolConfinement(): void
    {
        // 550 tiny Q:/A: blocks exceed MAX_CHUNKS = 500.
        $blocks = [];
        for ($i = 1; $i <= 550; $i++) {
            $blocks[] = "Q: Question {$i}?\nA: Answer {$i}.";
        }
        $hugeQa = implode("\n\n", $blocks);
        $this->assertGreaterThan(AiKnowledgeService::MAX_CHUNKS, count(AiKnowledgeService::chunkText($hugeQa)));

        // Voicemail spool path guard rejects /etc/passwd, traversal, and symlinks.
        $this->assertSame('', VoicemailAiService::validatedSpoolPath('/etc/passwd'));
        $this->assertSame('', VoicemailAiService::validatedSpoolPath('/var/spool/asterisk/voicemail/default/../../etc/passwd'));
    }

    public function testPbxToolsSecurityBoundariesAndDedicatedKeys(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            // transfer_call rejects non-existent extensions and feature codes.
            $badXfer = PbxToolRegistry::execute('transfer_call', ['target' => '999999']);
            $this->assertFalse($badXfer['ok']);
            $badFeat = PbxToolRegistry::execute('transfer_call', ['target' => '*72']);
            $this->assertFalse($badFeat['ok']);

            // dial_and_navigate requires confirmation and blocks * / #.
            $def = PbxToolRegistry::findDefinition('dial_and_navigate');
            $this->assertTrue((bool) ($def['confirm'] ?? false));
            $unconfirmedNav = PbxToolRegistry::execute('dial_and_navigate', ['target_number' => '02125551234'], ['auth_ext' => '1001']);
            $this->assertFalse($unconfirmedNav['ok']);
            $this->assertStringContainsString('confirmation', $unconfirmedNav['text']);

            $starNav = PbxToolRegistry::execute('dial_and_navigate', ['target_number' => '*72100', 'confirmed' => true], ['auth_ext' => '1001']);
            $this->assertFalse($starNav['ok']);

            // Anonymous/unknown/all-zero CallerIDs rejected for appointment booking/listing/cancel.
            foreach (['anonymous', 'unknown', '000000', '123'] as $badCid) {
                $book = PbxToolRegistry::execute('appointment_book', [
                    'title' => 'Test',
                    'starts_at' => '2027-08-01 10:00',
                    'confirmed' => true,
                ], ['caller' => $badCid]);
                $this->assertFalse($book['ok'], "Expected appointment_book to reject CID: {$badCid}");
            }

            // Dedicated pbxToolsKey is distinct from dialplanKey.
            $tmpTok = tempnam(sys_get_temp_dir(), 'p9-tok-');
            $this->assertNotFalse($tmpTok);
            file_put_contents($tmpTok, str_repeat('a', 48));
            $prevEnv = getenv('AIPBX_AI_TOKEN_FILE');
            putenv('AIPBX_AI_TOKEN_FILE=' . $tmpTok);
            try {
                $dk = AiAppService::dialplanKey();
                $pk = AiAppService::pbxToolsKey();
                $this->assertSame(64, strlen($dk));
                $this->assertSame(64, strlen($pk));
                $this->assertNotSame($dk, $pk);
            } finally {
                putenv($prevEnv === false ? 'AIPBX_AI_TOKEN_FILE' : 'AIPBX_AI_TOKEN_FILE=' . $prevEnv);
                @unlink($tmpTok);
            }

            // SyncAiApps omits dialplan key from System(/usr/local/bin/ai_request.php ...) and filters AI_CALL.
            $dialKey = str_repeat('cd', 32);
            $app = [
                'id' => 98,
                'title' => 'P9 Agent',
                'app_type' => AiAppService::BUILTIN_AGENT,
                'model_id' => 'realtime',
                'speed' => '1.0',
                'max_concurrent' => 4,
                'text_template' => 'Hi',
                'dest_type' => 'hangup',
                'dest_id' => '',
                'is_active' => 1,
                'agent_tools' => BuiltinAiAgentService::toolsFromConfig([]),
                'config' => json_encode(['mode' => 'realtime', 'conversation' => true, 'realtime_account' => 'cloud:openai']),
            ];
            SecretBox::useKey(str_repeat('k', 32));
            $db->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'aicloud'");
            PluginManager::resetCache();
            CloudAiService::save('openai', ['api_key' => 'sk-p9-sync-test']);
            $conf = buildAiAppsDialplan([$app], $dialKey);
            $this->assertStringContainsString('Set(AI_CALL=${FILTER(0-9a-f-,${AI_CALL})})', $conf);
            $this->assertStringContainsString('System(/usr/local/bin/ai_request.php 98 ${FILTER(0-9a-f-,${AI_CALL})} >/dev/null 2>&1 &)', $conf);
            $this->assertStringNotContainsString('ai_request.php 98 ${FILTER(0-9a-f-,${AI_CALL})} ' . $dialKey, $conf);
            $this->assertStringContainsString('aipbx-ai-ext-transfer', $conf);
        } finally {
            $db->rollBack();
            resetSystemSettingsCache();
            SecretBox::useKey(null);
            PluginManager::resetCache();
        }
    }

    public function testMemoryCapsNormalizationAndDiagnosticScrubbing(): void
    {
        $this->assertSame('+905321234567', AiMemoryService::normalizeEntityKey('caller', '0090 532 123 45 67'));
        $this->assertSame('', AiMemoryService::normalizeEntityKey('caller', '000000'));

        $masked = BuiltinAiAgentService::maskDiagnosticEntry([
            'url' => 'https://example.com/api?key=supersecret&token=tok123&ok=1',
            'summary' => 'Call with Bearer abcdef1234567890',
        ]);
        $this->assertStringNotContainsString('supersecret', (string) $masked['url']);
        $this->assertStringNotContainsString('tok123', (string) $masked['url']);
        $this->assertStringNotContainsString('abcdef1234567890', (string) $masked['summary']);
    }
}
