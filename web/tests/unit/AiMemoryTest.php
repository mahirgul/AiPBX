<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/ai/AiMemoryService.php';

final class AiMemoryTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->db->exec("DELETE FROM ai_memories WHERE entity_key IN ('+905551112233', 'user:999001')");
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key IN ('ai_memory_enabled', 'ai_memory_retention_days')");
    }

    protected function tearDown(): void
    {
        $this->db->exec("DELETE FROM ai_memories WHERE entity_key IN ('+905551112233', 'user:999001')");
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key IN ('ai_memory_enabled', 'ai_memory_retention_days')");
    }

    public function testDisabledByDefaultDoesNotExtractOrRecall(): void
    {
        $this->assertFalse(AiMemoryService::isEnabled());
        $stored = AiMemoryService::extractAndStore(
            'caller',
            '+90 555 111 22 33',
            'Caller Ali asked about order 4821 and prefers Turkish.',
            'cdr:10',
            'en',
            static fn (): string => '[{"category":"preference","text":"Prefers Turkish"}]'
        );
        $this->assertSame(0, $stored);
        $this->assertSame([], AiMemoryService::recall('caller', '+905551112233'));
    }

    public function testExtractStoreVectorRecallAndForget(): void
    {
        AiMemoryService::saveSettings(true, 60);
        $this->assertTrue(AiMemoryService::isEnabled());
        $this->assertSame(60, AiMemoryService::retentionDays());

        $embedder = static function (string $text): array {
            $lower = mb_strtolower($text);
            if (str_contains($lower, 'turkish') || str_contains($lower, 'language')) {
                return [1.0, 0.0, 0.0];
            }
            if (str_contains($lower, 'order') || str_contains($lower, 'invoice')) {
                return [0.0, 1.0, 0.0];
            }
            return [0.0, 0.0, 1.0];
        };

        $stored = AiMemoryService::extractAndStore(
            'caller',
            '+90 555 111 22 33',
            'Caller Ali Yılmaz asked about order #4821 and prefers Turkish.',
            'cdr:42',
            'en',
            static fn (): string => json_encode([
                ['category' => 'fact', 'text' => 'Caller name is Ali Yilmaz'],
                ['category' => 'preference', 'text' => 'Prefers Turkish language'],
                ['category' => 'summary', 'text' => 'Asked about order #4821'],
            ], JSON_THROW_ON_ERROR),
            $embedder
        );
        $this->assertSame(3, $stored);

        // Duplicate extraction should not insert a duplicate row
        $storedAgain = AiMemoryService::extractAndStore(
            'caller',
            '+905551112233',
            'Caller Ali Yılmaz prefers Turkish language.',
            'cdr:43',
            'en',
            static fn (): string => '[{"category":"preference","text":"Prefers Turkish language"}]',
            $embedder
        );
        $this->assertSame(1, $storedAgain);
        $this->assertCount(3, AiMemoryService::listForEntity('caller', '+905551112233'));

        // Vector query should rank the order fact first
        $recalled = AiMemoryService::recall('caller', '+905551112233', 'invoice and order status', 2, $embedder);
        $this->assertCount(2, $recalled);
        $this->assertSame('Asked about order #4821', $recalled[0]['fact_text']);

        // Formatted context for prompt injection
        $ctx = AiMemoryService::formatContext($recalled);
        $this->assertStringContainsString('[summary] Asked about order #4821', $ctx);

        // KVKK/GDPR forget
        $deleted = AiMemoryService::forgetEntity('caller', '+905551112233');
        $this->assertSame(3, $deleted);
        $this->assertSame([], AiMemoryService::recall('caller', '+905551112233'));
    }

    public function testPrivacyRetentionAndSubjectErasureRemoveCallerMemories(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/privacy/PrivacyDataSubjectHelper.php';
        AiMemoryService::saveSettings(true, 30);

        $this->assertTrue(AiMemoryService::storeFact('caller', '+905551112233', 'Active caller fact'));
        $this->assertTrue(AiMemoryService::storeFact('caller', '+905551112233', 'Expired caller fact'));
        $this->db->exec("UPDATE ai_memories SET expires_at = '2020-01-01 00:00:00' WHERE entity_key = '+905551112233' AND fact_text = 'Expired caller fact'");

        PrivacyDataSubjectHelper::runRetentionPurge([
            'ret_recordings_days' => 0,
            'ret_voicemail_days' => 0,
            'ret_fax_days' => 0,
            'ret_chat_days' => 0,
            'ret_cdr_days' => 0,
            'ret_cdr_action' => 'anonymize',
        ], static function (array $kv): void {
        });

        $remaining = AiMemoryService::listForEntity('caller', '+905551112233');
        $this->assertCount(1, $remaining);
        $this->assertSame('Active caller fact', $remaining[0]['fact_text']);

        $eraseRes = PrivacyDataSubjectHelper::eraseSubject('+905551112233');
        $this->assertTrue($eraseRes['success']);
        $this->assertSame([], AiMemoryService::listForEntity('caller', '+905551112233'));
    }
}
