<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/services/ai/AiBindingService.php';
require_once __DIR__ . '/../../src/services/ai/AiEndpointGuard.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/CdrAiService.php';
require_once __DIR__ . '/../../src/services/ai/AiJobService.php';
require_once __DIR__ . '/../../src/core/BaseRepository.php';
require_once __DIR__ . '/../../src/repositories/CdrReportRepository.php';

final class CdrAiServiceTest extends TestCase
{
    private array $beforeSettings = [];
    private ?int $beforeAiCloudEnabled = null;

    protected function setUp(): void
    {
        $db = getDB();
        $this->beforeSettings = $db->query(
            "SELECT setting_key, setting_value FROM sys_settings WHERE setting_key LIKE 'ai_tts.%' OR setting_key LIKE 'ai_engine.%' OR setting_key LIKE 'ai_limit.%' OR setting_key = 'privacy_block_cloud_ai'"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $aiCloud = $db->query("SELECT enabled FROM sys_plugins WHERE slug = 'aicloud'")->fetchColumn();
        $this->beforeAiCloudEnabled = $aiCloud === false ? null : (int) $aiCloud;
        setSystemSetting('privacy_block_cloud_ai', '0');
        $db->exec("DELETE FROM asteriskcdr WHERE linkedid LIKE 'test-cdr-ai-%'");
        $db->exec("DELETE FROM cdr_ai WHERE call_id LIKE 'test-cdr-ai-%'");
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'cdr_qa_%'");
        $_SESSION['user_id'] = null;
        AiEndpointGuard::$resolver = static fn (string $host): array => ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        TtsHttp::$transport = null;
        AiEndpointGuard::$resolver = null;
        CdrReportRepository::resetLookupMaps();
        $db = getDB();
        $db->exec("DELETE FROM cdr_ai WHERE call_id LIKE 'test-cdr-ai-%'");
        $db->exec("DELETE FROM asteriskcdr WHERE linkedid LIKE 'test-cdr-ai-%'");
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'ai_tts.%' OR setting_key LIKE 'ai_engine.%' OR setting_key LIKE 'ai_limit.%' OR setting_key LIKE 'cdr_qa_%' OR setting_key = 'privacy_block_cloud_ai'");
        $st = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($this->beforeSettings as $k => $v) {
            $st->execute([$k, $v]);
        }
        if ($this->beforeAiCloudEnabled !== null) {
            $db->prepare("UPDATE sys_plugins SET enabled = ? WHERE slug = 'aicloud'")->execute([$this->beforeAiCloudEnabled]);
            if (class_exists('PluginManager')) {
                PluginManager::resetCache();
            }
        }
        $db->exec("DELETE FROM ai_cloud_usage WHERE provider IN ('deepgram', 'openai')");
    }

    private static function wav(float $seconds, int $rate = 8000): string
    {
        $pcm = str_repeat("\0\0", (int) ($seconds * $rate));
        return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
    }

    /** A feature's model choice, written as the feature page does once the account is usable. */
    private static function choose(string $task, string $ref): void
    {
        getDB()->exec("UPDATE sys_plugins SET enabled = 1 WHERE slug = 'aicloud'");
        getDB()->prepare("INSERT INTO ai_bindings (feature, scope_ref, task, language, mode, model_ref_id, updated_at)
            VALUES ('ai_call_analysis', 'global', ?, 'default', 'explicit', ?, NOW())
            ON DUPLICATE KEY UPDATE mode = 'explicit', model_ref_id = VALUES(model_ref_id)")->execute([$task, $ref]);
    }

    public function testTranscribeSummarizeSearchAndDelete(): void
    {
        $db = getDB();
        $db->prepare(
            "INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, billsec, duration, disposition, linkedid, uniqueid, userfield)
             VALUES (NOW(), '\"Ali\" <05051234567>', '05051234567', '100', 'from-internal-pbx', 'PJSIP/tr1-01', 'PJSIP/100-01', 'Dial', 'PJSIP/100', 42, 45, 'ANSWERED', 'test-cdr-ai-1', 'test-cdr-ai-1', '')"
        )->execute();
        $cdrId = (int) $db->lastInsertId();

        CloudAiService::save('deepgram', ['api_key' => 'dg-cdr-key']);
        CloudAiService::save('openai', ['api_key' => 'sk-cdr-key']);
        self::choose('stt', 'cloud:deepgram');
        self::choose('chat', 'cloud:openai');

        TtsHttp::$transport = function (string $method, string $url): array {
            if (str_contains($url, 'deepgram.com')) {
                return [
                    'status' => 200,
                    'body' => json_encode(['results' => ['channels' => [['alternatives' => [['transcript' => 'Klima arızası için teknik servis istiyorum.']]]]]]),
                    'type' => 'application/json',
                ];
            }
            if (str_contains($url, 'openai.com')) {
                return [
                    'status' => 200,
                    'body' => json_encode(['choices' => [['message' => ['content' => 'Müşteri klima arızası nedeniyle teknik servis talep etti.']]], 'usage' => ['total_tokens' => 24]]),
                    'type' => 'application/json',
                ];
            }
            return ['status' => 404, 'body' => '{}', 'type' => 'application/json'];
        };

        $db->exec("INSERT INTO sys_webhooks (name, target_url, events_json, is_active) VALUES ('zz ai event', 'https://crm.example.com/h', '[\"call.ai_completed\"]', 1)");
        $hookId = (int) $db->lastInsertId();
        $db->exec('CREATE TEMPORARY TABLE cdr_ai (cdr_id INT NOT NULL)');
        try {
            try {
                CdrAiService::forCdr($cdrId, 'tr', false, self::wav(1.0));
                $this->fail('A failed write must reach the job caller.');
            } catch (PDOException $error) {
                $this->assertStringContainsString('call_id', $error->getMessage());
            }
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sys_webhook_queue WHERE webhook_id = {$hookId}")->fetchColumn());
        } finally {
            $db->exec('DROP TEMPORARY TABLE cdr_ai');
        }
        $item = CdrAiService::forCdr($cdrId, 'tr', false, self::wav(1.0));
        $queued = $db->query("SELECT payload_json FROM sys_webhook_queue WHERE webhook_id = {$hookId} AND event_name = 'call.ai_completed'")->fetchColumn();
        $db->exec("DELETE FROM sys_webhook_queue WHERE webhook_id = {$hookId}");
        $db->exec("DELETE FROM sys_webhooks WHERE id = {$hookId}");
        $ev = json_decode((string) $queued, true)['data'] ?? [];
        $this->assertSame('test-cdr-ai-1', $ev['linkedid'] ?? null, 'the same id as the live call events');
        $this->assertSame('Müşteri klima arızası nedeniyle teknik servis talep etti.', $ev['summary'] ?? null);
        $this->assertSame('Klima arızası için teknik servis istiyorum.', $ev['transcript'] ?? null);
        $this->assertNotNull($item);
        $this->assertSame($cdrId, $item['cdr_id']);
        $this->assertSame('Klima arızası için teknik servis istiyorum.', $item['transcript']);
        $this->assertSame('Müşteri klima arızası nedeniyle teknik servis talep etti.', $item['summary']);
        $this->assertSame('cloud:deepgram', $item['engine']);

        $found = CdrAiService::find($cdrId);
        $this->assertNotNull($found);
        $this->assertSame($item['summary'], $found['summary']);

        $batch = CdrAiService::forCdrIds([$cdrId, 99999999]);
        $this->assertArrayHasKey($cdrId, $batch);
        $this->assertArrayNotHasKey(99999999, $batch);
        $this->assertSame('cloud:deepgram', $batch[$cdrId]['engine']);

        // Search in grouped and raw CDR report views by AI transcript and summary text.
        $grouped = CdrReportRepository::search(true, '', null, null, '', '', 'klima arızası', 1, 20, '', 'grouped');
        $this->assertContains($cdrId, array_map('intval', array_column($grouped, 'id')));

        $raw = CdrReportRepository::search(true, '', null, null, '', '', 'talep etti', 1, 20, '', 'raw');
        $this->assertContains($cdrId, array_map('intval', array_column($raw, 'id')));

        CdrAiService::deleteForCdr($cdrId, 'test-cdr-ai-1');
        $this->assertNull(CdrAiService::find($cdrId));
    }

    public function testQualityReview(): void
    {
        // No criteria: no review, and nothing is asked.
        $this->assertNull(CdrAiService::review('Merhaba', 'tr', fn() => $this->fail('asked without criteria')));

        CloudAiService::save('openai', ['api_key' => 'sk-cdr-key']);
        self::choose('chat', 'cloud:openai');
        $_SESSION['csrf_token'] = 'qa';
        CdrAiService::saveQaSettings(['qa_criteria' => 'Greets with the company name.', 'qa_auto' => '1', 'qa_daily_max' => '5']);
        $this->assertSame(['criteria' => 'Greets with the company name.', 'auto' => true, 'daily_max' => 5], CdrAiService::qaSettings());

        $asked = '';
        $qa = CdrAiService::review('Merhaba, ACME teknik destek.', 'tr', function (string $p) use (&$asked) {
            $asked = $p;
            return 'Sure: {"score": 87.6, "sentiment": "positive", "resolved": true, "notes": "Şirket adıyla karşıladı."}';
        });
        $this->assertSame(['qa_score' => 88, 'qa_sentiment' => 'positive', 'qa_resolved' => true, 'qa_notes' => 'Şirket adıyla karşıladı.'], $qa);
        $this->assertStringContainsString('Greets with the company name.', $asked);
        $this->assertStringContainsString('ACME teknik destek', $asked);

        // An odd answer is no review, a wrong mood is left out, the score is kept in 0-100.
        $this->assertNull(CdrAiService::review('x', 'tr', fn() => 'I think it was fine'));
        $odd = CdrAiService::review('x', 'tr', fn() => '{"score": 250, "sentiment": "angry", "resolved": "maybe"}');
        $this->assertSame([100, '', null], [$odd['qa_score'], $odd['qa_sentiment'], $odd['qa_resolved']]);

        // Automatic: switched off without criteria.
        CdrAiService::saveQaSettings(['qa_criteria' => '', 'qa_auto' => '1']);
        $this->assertFalse(CdrAiService::qaSettings()['auto']);
        $this->assertSame(0, CdrAiService::autoReview());
    }

    public function testAutomaticReviewTriesEachCallOnceAndKeepsTheDailyMaximum(): void
    {
        $db = getDB();
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $db->prepare(
                "INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, billsec, duration, disposition, linkedid, uniqueid, userfield)
                 VALUES (NOW() - INTERVAL 10 MINUTE, '', '0505', '100', 'from-internal-pbx', 'PJSIP/tr1-01', 'PJSIP/100-01', 'Dial', 'PJSIP/100', 42, 45, 'ANSWERED', ?, ?, '/nonexistent/test-cdr-ai.wav')"
            )->execute(["test-cdr-ai-q{$i}", "test-cdr-ai-q{$i}"]);
            $ids[] = (int) $db->lastInsertId();
        }
        $_SESSION['csrf_token'] = 'qa';
        CdrAiService::saveQaSettings(['qa_criteria' => 'Polite.', 'qa_auto' => '1', 'qa_daily_max' => '2']);
        $db->exec("DELETE FROM cdr_ai WHERE source = 'auto'");
        CdrAiService::autoReview();
        $tried = $db->query("SELECT cdr_id, transcript FROM cdr_ai WHERE source = 'auto'")->fetchAll(PDO::FETCH_KEY_PAIR);
        // The newest two (the daily maximum); no audio: remembered with no transcript, not tried again.
        $this->assertSame([$ids[1] => '', $ids[2] => ''], array_intersect_key($tried, array_flip($ids)) + [], 'newest two only');
        $this->assertCount(2, $tried);
        $this->assertSame(0, CdrAiService::autoReview(), 'the maximum of the day is reached');
        $db->exec("DELETE FROM cdr_ai WHERE cdr_id IN (" . implode(',', $ids) . ")");
    }


    public function testQualityByAgent(): void
    {
        $db = getDB();
        $ids = [];
        foreach ([[90, 1, 'positive'], [60, 0, 'negative'], [null, null, '']] as $i => [$score, $resolved, $mood]) {
            $db->prepare(
                "INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, billsec, duration, disposition, linkedid, uniqueid, userfield)
                 VALUES (NOW(), '', '0505', '100', 'from-internal-pbx', 'PJSIP/tr1-01', 'PJSIP/100-01', 'Dial', 'PJSIP/100', 42, 45, 'ANSWERED', ?, ?, '')"
            )->execute(["test-cdr-ai-a{$i}", "test-cdr-ai-a{$i}"]);
            $ids[] = $id = (int) $db->lastInsertId();
            $db->prepare("INSERT INTO cdr_ai (cdr_id, call_id, transcript, qa_score, qa_resolved, qa_sentiment) VALUES (?, ?, 'x', ?, ?, ?)")
               ->execute([$id, "test-cdr-ai-a{$i}", $score, $resolved, $mood]);
        }
        $ext = (string) $db->query('SELECT agent_extension FROM cdrs WHERE id = ' . $ids[0])->fetchColumn();
        // The database's own day: it may run in UTC while PHP runs in local time (a few hours after midnight they differ).
        $today = (string) $db->query("SELECT DATE_FORMAT(CURDATE(), '%Y-%m-%d 00:00:00')")->fetchColumn();
        $row = array_values(array_filter(CdrAiService::qaByAgent($today), fn($r) => $r['extension'] === $ext))[0] ?? null;
        $this->assertNotNull($row, 'agent row');
        $this->assertSame([2, 75, 50, 1], [$row['calls'], $row['avg'], $row['resolved_pct'], $row['negative']]);   // the unreviewed call is not counted
        $later = (string) $db->query('SELECT NOW() + INTERVAL 1 HOUR')->fetchColumn();
        $this->assertSame([], array_filter(CdrAiService::qaByAgent($later), fn($r) => $r['extension'] === $ext));
        $db->exec('DELETE FROM cdr_ai WHERE cdr_id IN (' . implode(',', $ids) . ')');
    }

    private function insertCdr(string $linkedid, string $recordingPath = ''): int
    {
        getDB()->prepare(
            "INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, billsec, duration, disposition, linkedid, uniqueid, userfield)
             VALUES (NOW(), '', '0505', '100', 'from-internal-pbx', 'PJSIP/tr1-01', 'PJSIP/100-01', 'Dial', 'PJSIP/100', 42, 45, 'ANSWERED', ?, ?, ?)"
        )->execute([$linkedid, $linkedid, $recordingPath]);
        return (int) getDB()->lastInsertId();
    }

    public function testTranscriptionLanguageUsesTheSystemDefaultNotTurkish(): void
    {
        $old = (string) getSystemSetting('system_default_language', '');
        try {
            setSystemSetting('system_default_language', 'de');
            getDB()->exec("DELETE FROM sys_settings WHERE setting_key = 'default_lang'");   // never written; must not force 'tr'
            $cdrId = $this->insertCdr('test-cdr-ai-lang');
            CloudAiService::save('deepgram', ['api_key' => 'dg-lang-key']);
            self::choose('stt', 'cloud:deepgram');
            $seen = '';
            TtsHttp::$transport = function (string $method, string $url) use (&$seen): array {
                $seen = $url;
                return ['status' => 200, 'body' => json_encode(['results' => ['channels' => [['alternatives' => [['transcript' => 'Hallo Welt']]]]]]), 'type' => 'application/json'];
            };
            $item = CdrAiService::forCdr($cdrId, '', false, self::wav(1.0));
            $this->assertNotNull($item);
            $this->assertStringContainsString('language=de', $seen);
            $this->assertStringNotContainsString('language=tr', $seen);
        } finally {
            setSystemSetting('system_default_language', $old);
        }
    }

    public function testFailedTranscriptionPropagatesAndIsRetryable(): void
    {
        $wavFile = MONITOR_STORAGE_PATH . '/test-cdr-ai-retry-' . getmypid() . '.wav';
        file_put_contents($wavFile, self::wav(1.0));
        $cdrId = 0;
        try {
            $cdrId = $this->insertCdr('test-cdr-ai-retry', $wavFile);
            CloudAiService::save('deepgram', ['api_key' => 'dg-retry-key']);
            self::choose('stt', 'cloud:deepgram');
            TtsHttp::$transport = fn (string $method, string $url): array => ['status' => 500, 'body' => '{"message":"boom"}', 'type' => 'application/json'];
            $jobId = CdrAiService::enqueue((string) $cdrId, ['lang' => 'tr', 'source' => 'manual']);
            $job = AiJobService::claimById($jobId, 'test-retry', 180);
            $this->assertNotNull($job);
            try {
                CdrAiService::processJob($job);
                $this->fail('A provider failure must propagate, not be swallowed into a permanent skip.');
            } catch (\Throwable $e) {
                // expected: the failure reaches the caller so the job can be requeued
            }
            AiJobService::fail($jobId, 'boom', true, (string) $job['lease_owner']);
            $row = getDB()->query("SELECT status, attempts FROM ai_jobs WHERE id = {$jobId}")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame('pending', $row['status']);
            $this->assertSame(1, (int) $row['attempts']);
            $this->assertNotNull(AiJobService::claimById($jobId, 'test-retry-2', 180), 'a failed recording can be retried');
        } finally {
            @unlink($wavFile);
            if ($cdrId > 0) {
                getDB()->exec("DELETE FROM ai_jobs WHERE entity_type = 'cdr' AND entity_id = '{$cdrId}'");
            }
        }
    }

    public function testSilentRecordingIsNotAnError(): void
    {
        CloudAiService::save('deepgram', ['api_key' => 'dg-silence-key']);
        self::choose('stt', 'cloud:deepgram');
        TtsHttp::$transport = fn (string $method, string $url): array => ['status' => 200, 'body' => json_encode(['results' => ['channels' => [['alternatives' => [['transcript' => '']]]]]]), 'type' => 'application/json'];
        [$text, $engine] = CdrAiService::transcribeAudio(self::wav(1.0), 'tr');
        $this->assertSame('', $text);
        $this->assertSame('cloud:deepgram', $engine);
    }

}
