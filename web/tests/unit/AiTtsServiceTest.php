<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/AiTtsService.php';

/**
 * Cloud TTS service: settings stay encrypted and masked, long texts are
 * split per provider limit, results are kept and can become announcements.
 * The provider is faked (TtsHttp::$transport); paths are the test temp dirs.
 */
final class AiTtsServiceTest extends TestCase
{
    private static string $mp3 = '';
    private int $calls = 0;
    private mixed $prevAicloud = false;

    public static function setUpBeforeClass(): void
    {
        // A real (short) MP3 when sox can write one, so durations and WAV conversion run for real.
        $f = sys_get_temp_dir() . '/aipbx-tts-test.mp3';
        @exec('sox -n -r 22050 -c 1 ' . escapeshellarg($f) . ' synth 0.4 sine 440 2>/dev/null', $o, $ret);
        self::$mp3 = ($ret === 0 && is_file($f)) ? (string) file_get_contents($f) : "ID3\x03fake";
        @unlink($f);
    }

    protected function setUp(): void
    {
        $db = getDB();
        $this->prevAicloud = $db->query("SELECT enabled FROM sys_plugins WHERE slug = 'aicloud'")->fetchColumn();
        $now = date('Y-m-d H:i:s');
        $db->prepare("INSERT INTO sys_plugins (slug, name, version, source, enabled, worker_enabled, config_version, installed_at, updated_at)
                      VALUES ('aicloud', 'Cloud AI', '1.0.0', 'official', 1, 0, 1, ?, ?)
                      ON DUPLICATE KEY UPDATE enabled = 1")->execute([$now, $now]);
        if (class_exists('PluginManager')) {
            PluginManager::resetCache();
        }
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'ai_tts.%'");
        $db->exec("DELETE FROM ai_tts_history");
        $db->exec("DELETE FROM pbx_announcements WHERE audio_file LIKE 'custom/tts_test%'");
        $this->calls = 0;
        TtsHttp::$transport = function ($method, $url, $headers, $body) {
            $this->calls++;
            if (str_contains($url, '/voices')) {
                return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['voices' => [['name' => 'tr-TR-Standard-A', 'languageCodes' => ['tr-TR'], 'ssmlGender' => 'FEMALE']]])];
            }
            if (str_contains($url, '/v1/music')) {
                return ['status' => 200, 'type' => 'audio/mpeg', 'body' => self::$mp3];
            }
            return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['audioContent' => base64_encode(self::$mp3)])];
        };
    }

    protected function tearDown(): void
    {
        TtsHttp::$transport = null;
        AiEndpointGuard::$resolver = null;
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'ai_tts.%' OR setting_key = 'ai_cloud_accounts'");
        if (function_exists('resetSystemSettingsCache')) {
            resetSystemSettingsCache();
        }
        if ($this->prevAicloud === false) {
            $db->exec("DELETE FROM sys_plugins WHERE slug = 'aicloud'");
        } else {
            $db->prepare("UPDATE sys_plugins SET enabled = ? WHERE slug = 'aicloud'")->execute([(int) $this->prevAicloud]);
        }
        if (class_exists('PluginManager')) {
            PluginManager::resetCache();
        }
    }

    public function testChunksStayWithinTheLimitAndKeepTheText(): void
    {
        $text = str_repeat('Bu bir cümledir. ', 40) . str_repeat('uzun', 300);
        $chunks = AiTtsService::chunks($text, 200);
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(200, mb_strlen($c));
        }
        $this->assertSame(preg_replace('/\s+/', '', $text), preg_replace('/\s+/', '', implode('', $chunks)), 'nothing lost or added');
        $this->assertStringEndsWith('.', $chunks[0], 'cut at a sentence end');
        $this->assertSame(['Kısa metin.'], AiTtsService::chunks('  Kısa metin.  ', 200));
        $this->assertSame([], AiTtsService::chunks('   ', 200));
    }

    public function testSettingsAreEncryptedAndNeverSentToThePage(): void
    {
        AiTtsService::saveProvider('google', ['api_key' => 'AIzaSyTESTKEY987654']);
        $raw = (string) getSystemSetting('ai_tts.google.api_key', '');
        $this->assertStringStartsWith('sb2:', $raw);
        $this->assertStringNotContainsString('TESTKEY', $raw);
        $this->assertSame('AIzaSyTESTKEY987654', AiTtsService::config('google')['api_key']);

        $page = json_encode(AiTtsService::providersForPage());
        $this->assertStringNotContainsString('TESTKEY', $page, 'the secret never reaches the browser');
        $this->assertStringContainsString('7654', $page, 'only its last digits, masked');
        $this->assertSame(['google'], AiTtsService::configuredProviders());

        AiTtsService::saveProvider('google', ['api_key' => '']);
        $this->assertSame('AIzaSyTESTKEY987654', AiTtsService::config('google')['api_key'], 'an empty field keeps the stored key');
        AiTtsService::saveProvider('google', ['clear' => '1']);
        $this->assertSame([], AiTtsService::configuredProviders());
    }

    public function testSynthesizeStoresTheResultAndSplitsLongText(): void
    {
        AiTtsService::saveProvider('google', ['api_key' => 'k']);
        $row = AiTtsService::synthesize('google', 'tr-TR-Standard-A', 'tr-TR', 'Merhaba, AiPBX santraline hoş geldiniz.', 1.0);
        $this->assertSame(1, $this->calls);
        $this->assertSame('google', $row['provider']);
        $this->assertSame(39, (int) $row['chars']);
        $this->assertStringEqualsFile(AiTtsService::audioPath((int) $row['id']), self::$mp3);

        $this->calls = 0;
        $long = str_repeat('Bir cümle daha geliyor. ', 400);   // > Google's 4500 limit
        AiTtsService::synthesize('google', 'tr-TR-Standard-A', 'tr-TR', $long, 1.0);
        $this->assertGreaterThan(1, $this->calls, 'split into several requests');

        $this->expectException(TtsException::class);
        AiTtsService::synthesize('polly', 'Filiz|standard', 'tr-TR', 'x', 1.0);   // not configured
    }

    public function testSaveAsAnnouncement(): void
    {
        if (!str_starts_with(self::$mp3, "\xFF") && !str_starts_with(self::$mp3, 'ID3') || strlen(self::$mp3) < 100) {
            $this->markTestSkipped('sox cannot write MP3 here');
        }
        AiTtsService::saveProvider('google', ['api_key' => 'k']);
        $row = AiTtsService::synthesize('google', 'tr-TR-Standard-A', 'tr-TR', 'Mesai saatleri dışındayız.', 1.0);
        $file = AiTtsService::saveAsAnnouncement((int) $row['id'], 'tts_test_mesai', 'Mesai dışı');
        $this->assertSame('custom/tts_test_mesai', $file);
        $wav = SOUNDS_CUSTOM_DIR . '/tts_test_mesai.wav';
        $this->assertFileExists($wav);
        $this->assertStringContainsString('8000', (string) shell_exec('soxi -r ' . escapeshellarg($wav)), 'Asterisk format: 8 kHz');
        $this->assertSame('Mesai dışı', getDB()->query("SELECT title FROM pbx_announcements WHERE audio_file = 'custom/tts_test_mesai'")->fetchColumn());
        $this->assertSame('custom/tts_test_mesai', AiTtsService::get((int) $row['id'])['announcement']);
        @unlink($wav);

        // Path characters are stripped: the file can only land in the custom sounds folder.
        $this->assertSame('custom/tts_testetcpasswd', AiTtsService::saveAsAnnouncement((int) $row['id'], 'tts_test../../etc/passwd', 'x'));
        $this->assertFileExists(SOUNDS_CUSTOM_DIR . '/tts_testetcpasswd.wav');
        @unlink(SOUNDS_CUSTOM_DIR . '/tts_testetcpasswd.wav');

        $this->expectException(TtsException::class);
        AiTtsService::saveAsAnnouncement((int) $row['id'], '../..', 'x');
    }

    public function testQuotaReservesBeforeCallingProviderAndKeepsCompletedChunks(): void
    {
        AiTtsService::saveProvider('google', ['api_key' => 'k']);
        $text = str_repeat('Bir cümle daha geliyor. ', 220);
        $first = AiTtsService::chunks($text, GoogleTts::maxChars())[0];
        $limitKey = 'ai_limit.google.tts_chars';
        $oldLimit = (string) getSystemSetting($limitKey, '0');
        $usedBefore = CloudAiService::usageThisMonth()['google']['tts_chars'] ?? 0;
        try {
            setSystemSetting($limitKey, (string) ($usedBefore + mb_strlen($first)));
            try {
                AiTtsService::synthesize('google', 'tr-TR-Standard-A', 'tr-TR', $text, 1.0);
                $this->fail('The provider must not be called when the request exceeds the remaining quota.');
            } catch (TtsException $error) {
                $this->assertSame(t('ai_cloud.err_quota_exceeded'), $error->getMessage());
            }
            $this->assertSame(0, $this->calls);

            setSystemSetting($limitKey, (string) ($usedBefore + mb_strlen($text) + 10));
            TtsHttp::$transport = function (): array {
                if (++$this->calls === 1) {
                    return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['audioContent' => base64_encode(self::$mp3)])];
                }
                return ['status' => 400, 'type' => 'application/json', 'body' => '{"error":{"message":"second chunk rejected"}}'];
            };
            try {
                AiTtsService::synthesize('google', 'tr-TR-Standard-A', 'tr-TR', $text, 1.0);
                $this->fail('A failed chunk should fail the synthesis.');
            } catch (TtsException) {
                $this->assertSame(2, $this->calls);
            }
            $this->assertSame($usedBefore + mb_strlen($first), CloudAiService::usageThisMonth()['google']['tts_chars']);
            $this->assertSame(0, (int) getDB()->query('SELECT COUNT(*) FROM ai_tts_history')->fetchColumn());
        } finally {
            setSystemSetting($limitKey, $oldLimit);
        }
    }

    public function testCompletedSynthesisStillCountsWhenAudioCannotBeSaved(): void
    {
        AiTtsService::saveProvider('google', ['api_key' => 'k']);
        $originalDir = getenv('AI_TTS_DIR');
        $dir = sys_get_temp_dir() . '/aipbx-tts-store-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        putenv('AI_TTS_DIR=' . $dir);
        $usedBefore = CloudAiService::usageThisMonth()['google']['tts_chars'] ?? 0;
        $text = 'Merhaba';
        TtsHttp::$transport = static function () use ($dir): array {
            rmdir($dir);
            file_put_contents($dir, 'Audio directory unavailable');
            return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['audioContent' => base64_encode(self::$mp3)])];
        };
        try {
            AiTtsService::synthesize('google', 'tr-TR-Standard-A', 'tr-TR', $text, 1.0);
            $this->fail('A disk failure should fail the history entry.');
        } catch (TtsException $error) {
            $this->assertSame(t('ai_tts.err_store'), $error->getMessage());
            $this->assertSame(0, (int) getDB()->query('SELECT COUNT(*) FROM ai_tts_history')->fetchColumn());
            $this->assertSame($usedBefore + mb_strlen($text), CloudAiService::usageThisMonth()['google']['tts_chars']);
        } finally {
            if (is_file($dir)) {
                unlink($dir);
            } elseif (is_dir($dir)) {
                rmdir($dir);
            }
            putenv($originalDir === false ? 'AI_TTS_DIR' : 'AI_TTS_DIR=' . $originalDir);
        }
    }

    /**
     * api/ai_tts.php loads only config.php + auth.php before the service:
     * the service must bring its own dependencies (writeAuditLog was missing
     * there and every save failed half-way). Checked in a fresh process.
     */
    public function testServiceWorksWithWhatTheApiLoads(): void
    {
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/config.php', true) . '; require ' . var_export($root . '/auth.php', true) . ';'
            . ' require ' . var_export($root . '/src/services/AiTtsService.php', true) . ';'
            . ' AiTtsService::saveProvider("openai", ["api_key" => "sk-standalone"]); echo implode(",", AiTtsService::configuredProviders());';
        $env = '';
        foreach (['DB_NAME', 'DB_USER', 'DB_PASS', 'AIPBX_SETTINGS_KEY', 'AI_TTS_DIR', 'SOUNDS_CUSTOM_DIR'] as $k) {
            $env .= $k . '=' . escapeshellarg((string) getenv($k)) . ' ';
        }
        $out = (string) shell_exec($env . 'php -r ' . escapeshellarg($code) . ' 2>&1');
        $this->assertStringContainsString('openai', $out, $out);
    }

    public function testPromptTemplatesAndMusicSupportFlags(): void
    {
        $templates = AiTtsService::promptTemplates();
        $presets = AiTtsService::musicPresets();
        $this->assertNotEmpty($templates);
        $this->assertNotEmpty($presets);
        $this->assertArrayHasKey('sound_name', $templates[0]);
        $this->assertArrayHasKey('prompt', $presets[0]);

        AiTtsService::saveProvider('elevenlabs', ['api_key' => 'XI-1234']);
        AiTtsService::saveProvider('google', ['api_key' => 'AIza-5678']);
        $byId = array_column(AiTtsService::providersForPage(), null, 'id');
        $this->assertTrue($byId['elevenlabs']['supports_music']);
        $this->assertFalse($byId['google']['supports_music']);
    }

    public function testGenerateMusicAndSaveAsMoh(): void
    {
        if (!str_starts_with(self::$mp3, "\xFF") && !str_starts_with(self::$mp3, 'ID3') || strlen(self::$mp3) < 100) {
            $this->markTestSkipped('sox cannot write MP3 here');
        }
        AiTtsService::saveProvider('elevenlabs', ['api_key' => 'XI-TEST-KEY']);
        AiTtsService::saveProvider('google', ['api_key' => 'AIza-TEST-KEY']);

        $row = AiTtsService::generateMusic('elevenlabs', 'Warm ambient piano hold music', 30, true, 'music_v1');
        $this->assertSame('elevenlabs', $row['provider']);
        $this->assertSame('music:music_v1', $row['voice']);
        $this->assertSame('inst', $row['language']);
        $this->assertStringEqualsFile(AiTtsService::audioPath((int) $row['id']), self::$mp3);

        // Save into default MOH class and verify 8 kHz WAV output.
        $saved = AiTtsService::saveAsMoh((int) $row['id'], 'default', 'ai_hold_test');
        $this->assertSame('default/ai_hold_test.wav', $saved);
        $wav = MOH_BASE_DIR . '/ai_hold_test.wav';
        $this->assertFileExists($wav);
        $this->assertStringContainsString('8000', (string) shell_exec('soxi -r ' . escapeshellarg($wav)));
        $this->assertSame('moh:default/ai_hold_test', AiTtsService::get((int) $row['id'])['announcement']);
        @unlink($wav);

        // Non-ElevenLabs provider is rejected.
        try {
            AiTtsService::generateMusic('google', 'Calm piano', 30, true);
            $this->fail('expected TtsException for non-ElevenLabs provider');
        } catch (TtsException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        // Unknown MOH class is rejected.
        try {
            AiTtsService::saveAsMoh((int) $row['id'], 'nonexistent_moh_class_xyz', 'ai_hold_test');
            $this->fail('expected TtsException for unknown MOH class');
        } catch (TtsException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        // Path traversal yields empty sanitized base name and is rejected.
        $this->expectException(TtsException::class);
        AiTtsService::saveAsMoh((int) $row['id'], 'default', '../..');
    }

    public function testOpenAiCompatAccountWorksEndToEndInPortalTts(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/ai/CloudAiService.php';
        $accountId = CloudAiService::addAccount('openai_compat', 'Local Kokoro TTS', [
            'base_url' => 'http://10.0.0.5:8880/v1',
            'model' => 'gpt-4o-mini',
            'tts_model' => 'kokoro',
            'tts_voice' => 'af_heart',
        ]);
        $this->assertSame('openai_compat', $accountId);
        $this->assertSame('openai_compat', AiTtsService::resolveProvider('cloud:' . $accountId));
        $this->assertContains($accountId, AiTtsService::configuredProviders());

        $byId = array_column(AiTtsService::providersForPage(), null, 'id');
        $this->assertArrayHasKey($accountId, $byId);
        $this->assertTrue($byId[$accountId]['configured']);
        $this->assertSame('openai_compat', $byId[$accountId]['type']);
        $this->assertSame('Local Kokoro TTS', $byId[$accountId]['title']);

        $voices = AiTtsService::voices($accountId);
        $this->assertSame('af_heart', $voices[0]['id']);

        // Updating tts_voice in Cloud AI must take effect immediately (no stale 12h voice cache).
        CloudAiService::save($accountId, [
            'base_url' => 'http://10.0.0.5:8880/v1',
            'model' => 'gpt-4o-mini',
            'tts_model' => 'kokoro',
            'tts_voice' => 'zh_female_1',
        ]);
        $updatedVoices = AiTtsService::voices($accountId);
        $this->assertSame('zh_female_1', $updatedVoices[0]['id']);

        $captured = [];
        TtsHttp::$transport = function ($method, $url, $headers, $body) use (&$captured) {
            $captured[] = compact('method', 'url', 'headers', 'body');
            return ['status' => 200, 'type' => 'audio/mpeg', 'body' => self::$mp3];
        };
        $usedBefore = CloudAiService::usageThisMonth()[$accountId]['tts_chars'] ?? 0;
        $row = AiTtsService::synthesize('cloud:' . $accountId, 'zh_female_1', '*', 'Merhaba gateway.', 1.0);
        $this->assertSame($accountId, $row['provider']);
        $this->assertSame('zh_female_1', $row['voice']);
        $this->assertSame('http://10.0.0.5:8880/v1/audio/speech', $captured[0]['url']);
        $payload = json_decode((string) $captured[0]['body'], true);
        $this->assertSame('kokoro', $payload['model']);
        $this->assertSame('zh_female_1', $payload['voice']);
        $this->assertSame($usedBefore + mb_strlen('Merhaba gateway.'), CloudAiService::usageThisMonth()[$accountId]['tts_chars']);
        $this->assertStringEqualsFile(AiTtsService::audioPath((int) $row['id']), self::$mp3);
    }
}
