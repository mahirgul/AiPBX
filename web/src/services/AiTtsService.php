<?php
require_once __DIR__ . '/../pending_sync.php';
require_once __DIR__ . '/../audit_log.php';
require_once __DIR__ . '/../secret_box.php';
require_once __DIR__ . '/tts/TtsProviders.php';
require_once __DIR__ . '/tts/LocalTts.php';
require_once __DIR__ . '/tts/OpenAiCompatTts.php';
require_once __DIR__ . '/tts/QwenTts.php';
require_once __DIR__ . '/SoundService.php';

/**
 * AI → Cloud TTS: provider settings, voices, synthesis, history, and saving
 * a result as an Asterisk announcement (Sounds & Announcements).
 *
 * Credentials are stored in sys_settings as ai_tts.<provider>.<field>;
 * secret fields encrypted with SecretBox and never sent back to the page.
 * Generated MP3s live in AUDIO_DIR as <history id>.mp3.
 */
class AiTtsService
{
    public const AUDIO_DIR = '/var/lib/aipbx/tts';
    public const MAX_TEXT = 20000;
    public const MAX_MUSIC_PROMPT = 2000;
    /** @var list<class-string<TtsProvider>> */
    public const PROVIDERS = [LocalTts::class, GoogleTts::class, PollyTts::class, AzureTts::class, ElevenLabsTts::class, OpenAiTts::class, OpenAiCompatTts::class, QwenTts::class];

    /**
     * Built-in Asterisk / PBX prompt templates that can be loaded directly into TTS Studio.
     * @return list<array{id: string, sound_name: string, title: string, text: string}>
     */
    public static function promptTemplates(): array
    {
        return [
            ['id' => 'welcome_ivr', 'sound_name' => 'welcome_ivr', 'title' => t('ai_tts.tpl_welcome_title'), 'text' => t('ai_tts.tpl_welcome_text')],
            ['id' => 'after_hours', 'sound_name' => 'after_hours', 'title' => t('ai_tts.tpl_after_hours_title'), 'text' => t('ai_tts.tpl_after_hours_text')],
            ['id' => 'queue_wait', 'sound_name' => 'queue_wait', 'title' => t('ai_tts.tpl_queue_wait_title'), 'text' => t('ai_tts.tpl_queue_wait_text')],
            ['id' => 'voicemail_greeting', 'sound_name' => 'voicemail_greeting', 'title' => t('ai_tts.tpl_voicemail_title'), 'text' => t('ai_tts.tpl_voicemail_text')],
            ['id' => 'holiday_closed', 'sound_name' => 'holiday_closed', 'title' => t('ai_tts.tpl_holiday_title'), 'text' => t('ai_tts.tpl_holiday_text')],
            ['id' => 'recording_notice', 'sound_name' => 'recording_notice', 'title' => t('ai_tts.tpl_recording_title'), 'text' => t('ai_tts.tpl_recording_text')],
            ['id' => 'invalid_option', 'sound_name' => 'invalid_option', 'title' => t('ai_tts.tpl_invalid_title'), 'text' => t('ai_tts.tpl_invalid_text')],
            ['id' => 'goodbye', 'sound_name' => 'goodbye', 'title' => t('ai_tts.tpl_goodbye_title'), 'text' => t('ai_tts.tpl_goodbye_text')],
        ];
    }

    /**
     * Built-in instrumental hold music style presets for ElevenLabs Music API.
     * @return list<array{id: string, file_name: string, label: string, prompt: string}>
     */
    public static function musicPresets(): array
    {
        return [
            [
                'id' => 'acoustic_lounge',
                'file_name' => 'moh_acoustic_lounge',
                'label' => t('ai_tts.music_preset_acoustic'),
                'prompt' => 'Warm instrumental acoustic guitar and soft electric piano lounge music for telephone hold, calm steady tempo, gentle dynamics, smooth loopable feel, clear midrange suitable for 8kHz phone audio, no percussion harshness, no vocals.',
            ],
            [
                'id' => 'corporate_piano',
                'file_name' => 'moh_corporate_piano',
                'label' => t('ai_tts.music_preset_corporate'),
                'prompt' => 'Modern uplifting corporate background instrumental with clean felt piano, subtle warm strings, and soft muted pulse, reassuring professional mood for business phone hold music, balanced frequencies, no vocals.',
            ],
            [
                'id' => 'ambient_lofi',
                'file_name' => 'moh_ambient_lofi',
                'label' => t('ai_tts.music_preset_ambient'),
                'prompt' => 'Soft ambient lo-fi instrumental pad and mellow Rhodes chords for customer support hold music, peaceful atmospheric texture, gentle groove without sharp high frequencies or vinyl crackle, no vocals.',
            ],
            [
                'id' => 'smooth_jazz',
                'file_name' => 'moh_smooth_jazz',
                'label' => t('ai_tts.music_preset_jazz'),
                'prompt' => 'Relaxed instrumental smooth jazz trio with soft clean archtop guitar, upright bass, and subtle brush rhythm, warm boutique hotel lobby hold music vibe, steady energy, no brass spikes, no vocals.',
            ],
            [
                'id' => 'classical_strings',
                'file_name' => 'moh_classical_strings',
                'label' => t('ai_tts.music_preset_classical'),
                'prompt' => 'Elegant chamber strings and harp instrumental for executive phone hold music, warm baroque-inspired melody, calm and refined pacing, rich midrange tones suitable for telephony playback, no vocals.',
            ],
        ];
    }

    public static function audioDir(): string
    {
        return (string) portalEnv('AI_TTS_DIR', self::AUDIO_DIR);
    }

    /** Created only when something is written (by the web server), never on a read. */
    private static function writableDir(): string
    {
        $dir = self::audioDir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            throw new TtsException(t('ai_tts.err_store'));
        }
        return $dir;
    }

    /** @return class-string<TtsProvider> */
    public static function providerClass(string $id): string
    {
        $type = $id;
        if ($id !== 'local') {
            // A cloud account ("openai_b") speaks with its provider's class.
            require_once __DIR__ . '/ai/CloudAiService.php';
            try {
                $type = CloudAiService::typeOf($id);
            } catch (\Throwable $e) {
                throw new TtsException('unknown provider: ' . $id);
            }
        }
        foreach (self::PROVIDERS as $cls) {
            if ($cls::id() === $type) {
                return $cls;
            }
        }
        throw new TtsException('unknown provider: ' . $id);
    }

    /**
     * Resolves a model ref ('local:...', 'cloud:...',
     * or raw provider id) into a concrete AiTtsService provider id and enforces ailocal/aicloud policy.
     */
    public static function resolveProvider(string $selection, string $language = 'default'): string
    {
        $sel = trim($selection);
        if (str_starts_with($sel, 'local:')) {
            $sel = 'local';
        } elseif (str_starts_with($sel, 'cloud:')) {
            $sel = substr($sel, 6);
        }

        $cls = self::providerClass($sel);
        $pm = dirname(__DIR__) . '/core/PluginManager.php';
        if (is_file($pm)) {
            require_once $pm;
            if ($cls::local() && !PluginManager::isEnabled('ailocal')) {
                throw new TtsException(t('ai_local.plugin_disabled', 'Local AI plugin is disabled.'));
            }
            if (!$cls::local() && !PluginManager::isEnabled('aicloud')) {
                throw new TtsException(t('ai_cloud.plugin_disabled', 'Cloud AI plugin is disabled.'));
            }
        }
        if (!$cls::local() && function_exists('getSystemSetting') && getSystemSetting('privacy_block_cloud_ai', '0') === '1') {
            throw new TtsException(t('ai_gateway.error_privacy'));
        }
        return $sel;
    }

    /** Decrypted settings of a provider (server side only). */
    public static function config(string $id): array
    {
        $cls = self::providerClass($id);
        $cfg = [];
        foreach ($cls::fields() as $f) {
            $settingKey = "ai_tts.{$id}.{$f['key']}";
            $raw = (string) getSystemSetting($settingKey, '');
            $cfg[$f['key']] = $f['secret']
                ? SecretBox::decryptWithContext($raw, $settingKey)
                : ($raw !== '' ? $raw : ($f['default'] ?? ''));
        }
        return $cfg;
    }

    public static function client(string $id, ?array $overrideCfg = null): TtsProvider
    {
        $cls = self::providerClass($id);
        $client = new $cls($overrideCfg ?? self::config($id));
        if (!$client->configured()) {
            throw new TtsException(sprintf(t('ai_tts.err_not_configured'), $cls::title()));
        }
        return $client;
    }

    /**
     * Lists voices using typed form inputs if supplied (without updating DB/cache).
     */
    public static function testConfig(string $id, array $post = []): int
    {
        $cfg = self::config($id);
        $cls = self::providerClass($id);
        foreach ($cls::fields() as $f) {
            $k = $f['key'];
            if (isset($post[$k]) && trim((string) $post[$k]) !== '') {
                $cfg[$k] = trim((string) $post[$k]);
            }
        }
        $client = self::client($id, $cfg);
        return count($client->voices());
    }

    /**
     * What the settings page shows: secrets only masked.
     * @return list<array<string, mixed>>
     */
    public static function providersForPage(): array
    {
        require_once __DIR__ . '/ai/CloudAiService.php';
        // The local voice, then every cloud account whose provider speaks (two OpenAI accounts are two entries).
        $ids = ['local' => LocalTts::title()];
        foreach (CloudAiService::accounts() as $accountId => $a) {
            foreach (self::PROVIDERS as $cls) {
                if (!$cls::local() && $cls::id() === $a['type']) {
                    $ids[$accountId] = CloudAiService::label($accountId);
                }
            }
        }
        $out = [];
        foreach ($ids as $id => $title) {
            $cls = self::providerClass($id);
            $cfg = self::config($id);
            $fields = [];
            foreach ($cls::fields() as $f) {
                $v = $cfg[$f['key']] ?? '';
                // A service account key is shown by its account, not by its last characters.
                $masked = !empty($f['json']) ? (string) (json_decode($v, true)['client_email'] ?? '') : SecretBox::mask($v);
                $fields[] = $f + ['value' => $f['secret'] ? '' : $v, 'masked' => $f['secret'] ? $masked : ''];
            }
            $configured = (new $cls($cfg))->configured() && ($cls::local() || CloudAiService::configured($id));
            $out[] = [
                'id' => $id,
                'type' => $cls::id(),
                'title' => $title,
                'local' => $cls::local(),
                'supports_music' => $cls === ElevenLabsTts::class,
                'configured' => $configured,
                'fields' => $fields,
                'max_chars' => $cls::maxChars(),
            ];
        }
        return $out;
    }

    /** @return list<string> ids of providers with credentials */
    public static function configuredProviders(): array
    {
        return array_values(array_map(fn($p) => $p['id'], array_filter(self::providersForPage(), fn($p) => $p['configured'])));
    }

    /**
     * Saves one provider's settings. Empty secret fields keep the stored
     * value (the page never has it); "clear" removes the provider.
     */
    public static function saveProvider(string $id, array $post): void
    {
        $cls = self::providerClass($id);
        $db = getDB();
        $set = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $del = $db->prepare('DELETE FROM sys_settings WHERE setting_key = ?');
        foreach ($cls::fields() as $f) {
            $key = "ai_tts.{$id}.{$f['key']}";
            if (!empty($post['clear'])) {
                $del->execute([$key]);
                continue;
            }
            $v = trim((string) ($post[$f['key']] ?? ''));
            if ($v !== '' && !empty($f['json']) && $cls === GoogleTts::class) {
                $v = GoogleTts::validateServiceAccount($v);
            }
            if ($f['secret']) {
                if ($v !== '') {
                    $set->execute([$key, SecretBox::encryptWithContext($v, $key)]);
                }
            } elseif ($v === '') {
                $del->execute([$key]);
            } else {
                $set->execute([$key, mb_substr($v, 0, 200)]);
            }
        }
        resetSystemSettingsCache();
        self::forgetVoices($id);
        writeAuditLog(null, 'ai_tts', $id, $cls::title() . (!empty($post['clear']) ? ' (credentials removed)' : ' (settings saved)'), 'update', $_SESSION['user_id'] ?? null);
    }

    private static function voiceCacheFile(string $id): string
    {
        if (!preg_match('/^[a-z0-9_]{2,20}$/D', $id)) {
            throw new TtsException('unknown provider: ' . $id);
        }
        return self::audioDir() . '/.voices-' . $id . '.json';
    }

    private static function forgetVoices(string $id): void
    {
        if (preg_match('/^[a-z0-9_]{2,20}$/D', $id)) {
            @unlink(self::voiceCacheFile($id));
        }
    }

    /**
     * Voices of a provider (cached for 12 hours: the lists are long and rarely change).
     * Local voices change dynamically as models start/stop, so never cache 'local' on disk.
     * @return list<array{id: string, name: string, language: string, gender: string}>
     */
    public static function voices(string $id, bool $refresh = false): array
    {
        if ($id === 'local') {
            $voices = self::client($id)->voices();
            usort($voices, fn($a, $b) => [$a['language'], $a['name']] <=> [$b['language'], $b['name']]);
            return $voices;
        }
        // OpenAI-compatible and Qwen accounts build their voice list locally from the account's configured
        // tts_voice + presets: skip disk cache and keep the configured custom voice first.
        if (in_array(self::providerClass($id), [OpenAiCompatTts::class, QwenTts::class], true)) {
            return self::client($id)->voices();
        }
        $file = self::voiceCacheFile($id);
        if (!$refresh && is_readable($file) && !is_link($file) && filemtime($file) > time() - 43200) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $voices = self::client($id)->voices();
        usort($voices, fn($a, $b) => [$a['language'], $a['name']] <=> [$b['language'], $b['name']]);
        $dir = self::audioDir();
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            $tmp = $dir . '/.voices-' . $id . '-' . bin2hex(random_bytes(6)) . '.tmp';
            $encoded = json_encode($voices, JSON_UNESCAPED_UNICODE);
            if (is_string($encoded) && @file_put_contents($tmp, $encoded) === strlen($encoded)) {
                if (!@rename($tmp, $file)) {
                    @unlink($tmp);
                }
            } else {
                @unlink($tmp);
            }
        }
        return $voices;
    }

    /**
     * Splits text into pieces of at most $max characters, at sentence ends
     * where possible, then at spaces.
     * @return list<string>
     */
    public static function chunks(string $text, int $max): array
    {
        $text = trim(preg_replace("/[ \t]+/u", ' ', $text) ?? '');
        if (mb_strlen($text) <= $max) {
            return $text === '' ? [] : [$text];
        }
        $sentences = preg_split('/(?<=[.!?…;:])\s+|\n+/u', $text) ?: [$text];
        $out = [];
        $cur = '';
        foreach ($sentences as $s) {
            $s = trim($s);
            while (mb_strlen($s) > $max) {
                // One sentence longer than the limit: cut at the last space.
                $cut = mb_strrpos(mb_substr($s, 0, $max), ' ') ?: $max;
                $piece = trim(mb_substr($s, 0, $cut));
                if ($cur !== '') {
                    $out[] = $cur;
                    $cur = '';
                }
                $out[] = $piece;
                $s = trim(mb_substr($s, $cut));
            }
            if ($s === '') {
                continue;
            }
            if ($cur !== '' && mb_strlen($cur) + 1 + mb_strlen($s) > $max) {
                $out[] = $cur;
                $cur = $s;
            } else {
                $cur = $cur === '' ? $s : $cur . ' ' . $s;
            }
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out;
    }

    /** @return array<string, mixed> the history row */
    public static function synthesize(string $provider, string $voice, string $language, string $text, float $speed): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new TtsException(t('ai_tts.err_empty'));
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new TtsException(sprintf(t('ai_tts.err_too_long'), self::MAX_TEXT));
        }
        if ($voice === '' || mb_strlen($voice) > 128 || !preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$|^\*$/', $language)) {
            throw new TtsException(t('ai_tts.err_voice'));
        }
        $speed = max(0.5, min(2.0, round($speed, 2)));
        $provider = self::resolveProvider($provider, $language);
        $client = self::client($provider);
        $cls = self::providerClass($provider);
        $dir = self::writableDir();
        $pieces = self::chunks($text, $cls::maxChars());
        $cloud = !$cls::local();
        $month = date('Y-m');
        if ($cloud) {
            require_once __DIR__ . '/ai/AiUsageMeter.php';
            $requested = array_sum(array_map('mb_strlen', $pieces));
            if (!AiUsageMeter::checkAndReserveQuota($provider, 'tts_chars', $requested, $month)) {
                throw new TtsException(t('ai_cloud.err_quota_exceeded'));
            }
        }

        $audio = '';
        $used = 0;
        try {
            foreach ($pieces as $piece) {
                // MP3 frames can simply follow each other: players read one stream.
                $audio .= $client->synthesize($piece, $voice, $language === '*' ? '' : $language, $speed);
                $used += mb_strlen($piece);
            }
        } finally {
            if ($cloud && $used > 0) {
                AiUsageMeter::count($provider, 'tts_chars', $used, $month, 'tts_studio');
            } elseif ($cloud) {
                AiUsageMeter::releaseReservedQuota($provider, 'tts_chars', $month);
            }
        }

        $db = getDB();
        $db->prepare('INSERT INTO ai_tts_history (provider, voice, language, speed, text, chars, bytes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$provider, $voice, $language, $speed, $text, mb_strlen($text), strlen($audio), $_SESSION['user_id'] ?? null]);
        $id = (int) $db->lastInsertId();
        $path = $dir . '/' . $id . '.mp3';
        $tempPath = $dir . '/.tts-' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (@file_put_contents($tempPath, $audio) !== strlen($audio) || !@rename($tempPath, $path)) {
                throw new TtsException(t('ai_tts.err_store'));
            }
        } catch (\Throwable $e) {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
            $db->prepare('DELETE FROM ai_tts_history WHERE id = ?')->execute([$id]);
            throw $e;
        }
        $ms = self::durationMs($path);
        if ($ms !== null) {
            $db->prepare('UPDATE ai_tts_history SET duration_ms = ? WHERE id = ?')->execute([$ms, $id]);
        }
        writeAuditLog(null, 'ai_tts', (string) $id, $cls::title() . ' · ' . $voice . ' · ' . mb_strlen($text) . ' chars', 'create', $_SESSION['user_id'] ?? null);
        return self::get($id);
    }

    private static function durationMs(string $path): ?int
    {
        $out = trim((string) @shell_exec('soxi -D ' . escapeshellarg($path) . ' 2>/dev/null'));
        return is_numeric($out) ? (int) round((float) $out * 1000) : null;
    }

    public static function audioPath(int $id): string
    {
        return self::audioDir() . '/' . $id . '.mp3';
    }

    private static function scopedUserId(): ?int
    {
        $role = function_exists('userEffectiveRole') ? userEffectiveRole() : (string) ($_SESSION['role'] ?? '');
        if ($role === 'admin') {
            return null;
        }
        if ($role === '' && empty($_SESSION['user_id']) && PHP_SAPI === 'cli') {
            return null;
        }
        return (int) ($_SESSION['user_id'] ?? 0);
    }

    public static function get(int $id): ?array
    {
        $uid = self::scopedUserId();
        if ($uid !== null) {
            $stmt = getDB()->prepare('SELECT h.*, u.full_name AS created_by_name FROM ai_tts_history h LEFT JOIN sys_users u ON u.id = h.created_by WHERE h.id = ? AND h.created_by = ?');
            $stmt->execute([$id, $uid]);
        } else {
            $stmt = getDB()->prepare('SELECT h.*, u.full_name AS created_by_name FROM ai_tts_history h LEFT JOIN sys_users u ON u.id = h.created_by WHERE h.id = ?');
            $stmt->execute([$id]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public static function history(int $limit = 50): array
    {
        $lim = max(1, min(500, $limit));
        $uid = self::scopedUserId();
        if ($uid !== null) {
            $stmt = getDB()->prepare('SELECT h.*, u.full_name AS created_by_name FROM ai_tts_history h LEFT JOIN sys_users u ON u.id = h.created_by WHERE h.created_by = ? ORDER BY h.id DESC LIMIT ' . $lim);
            $stmt->execute([$uid]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $stmt = getDB()->query('SELECT h.*, u.full_name AS created_by_name FROM ai_tts_history h LEFT JOIN sys_users u ON u.id = h.created_by ORDER BY h.id DESC LIMIT ' . $lim);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function delete(int $id): void
    {
        $row = self::get($id);
        if (!$row) {
            return;
        }
        getDB()->prepare('DELETE FROM ai_tts_history WHERE id = ?')->execute([$id]);
        @unlink(self::audioPath($id));
    }

    /**
     * Saves a result as an announcement: 8 kHz WAV in the custom sounds
     * folder plus a Sounds & Announcements entry, like an upload there.
     */
    public static function saveAsAnnouncement(int $id, string $soundName, string $title): string
    {
        $row = self::get($id);
        $src = self::audioPath($id);
        if (!$row || !is_file($src)) {
            throw new TtsException(t('ai_tts.err_not_found'));
        }
        $soundName = preg_replace('/[^a-zA-Z0-9_-]/', '', $soundName) ?? '';
        if ($soundName === '' || strlen($soundName) > 60) {
            throw new TtsException(t('ai_tts.err_sound_name'));
        }
        $title = trim($title) !== '' ? mb_substr(trim($title), 0, 100) : $soundName;
        $target = SOUNDS_CUSTOM_DIR . '/' . $soundName . '.wav';
        SoundService::convertToAsteriskWav($src, $target);
        @chown($target, 'asterisk');
        @chgrp($target, 'asterisk');
        @chmod($target, 0664);

        $db = getDB();
        $db->prepare('INSERT INTO pbx_announcements (title, audio_file, is_active) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE title = VALUES(title)')
            ->execute([$title, 'custom/' . $soundName]);
        $db->prepare('UPDATE ai_tts_history SET announcement = ? WHERE id = ?')->execute(['custom/' . $soundName, $id]);

        // Same as an upload in Sounds & Announcements: destinations across all routing domains read the table.
        $uid = $_SESSION['user_id'] ?? null;
        foreach (SoundService::POST_DEST_DOMAINS as $domain) {
            markPendingSync($domain, 'announcement', $soundName, "Announcement: {$title}", 'create', $uid);
        }
        writeAuditLog(null, 'ai_tts', (string) $id, "Saved as announcement custom/{$soundName}", 'create', $uid);
        return 'custom/' . $soundName;
    }

    /**
     * Generates hold music using an ElevenLabs provider account, stores the MP3
     * in TTS Studio history, and returns the created history record.
     *
     * @return array<string, mixed>
     */
    public static function generateMusic(string $provider, string $prompt, int $durationSec = 60, bool $instrumental = true, string $modelId = 'music_v1'): array
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new TtsException(t('ai_tts.err_empty'));
        }
        if (mb_strlen($prompt) > self::MAX_MUSIC_PROMPT) {
            throw new TtsException(sprintf(t('ai_tts.err_too_long'), self::MAX_MUSIC_PROMPT));
        }

        $durationSec = max(10, min(300, $durationSec));
        $lengthMs = $durationSec * 1000;
        $provider = self::resolveProvider($provider);
        $client = self::client($provider);
        if (!$client instanceof ElevenLabsTts) {
            throw new TtsException(t('ai_tts.err_music_provider'));
        }
        if (!in_array($modelId, ElevenLabsTts::MUSIC_MODELS, true)) {
            $modelId = 'music_v1';
        }

        require_once __DIR__ . '/ai/AiUsageMeter.php';
        $month = date('Y-m');
        $promptChars = mb_strlen($prompt);
        if (!AiUsageMeter::checkAndReserveQuota($provider, 'tts_chars', $promptChars, $month)) {
            throw new TtsException(t('ai_cloud.err_quota_exceeded'));
        }

        $generated = false;
        try {
            $audio = $client->generateMusic($prompt, $lengthMs, $instrumental, $modelId);
            $generated = true;
        } finally {
            if ($generated) {
                AiUsageMeter::count($provider, 'tts_chars', $promptChars, $month, 'tts_studio');
            } else {
                AiUsageMeter::releaseReservedQuota($provider, 'tts_chars', $month);
            }
        }

        $db = getDB();
        $dir = self::writableDir();
        $voiceTag = 'music:' . $modelId;
        $langTag = $instrumental ? 'inst' : 'vocal';
        $db->prepare('INSERT INTO ai_tts_history (provider, voice, language, speed, text, chars, bytes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$provider, $voiceTag, $langTag, 1.00, $prompt, $promptChars, strlen($audio), $_SESSION['user_id'] ?? null]);
        $id = (int) $db->lastInsertId();
        $path = $dir . '/' . $id . '.mp3';
        $tempPath = $dir . '/.music-' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (@file_put_contents($tempPath, $audio) !== strlen($audio) || !@rename($tempPath, $path)) {
                throw new TtsException(t('ai_tts.err_store'));
            }
        } catch (\Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            $db->prepare('DELETE FROM ai_tts_history WHERE id = ?')->execute([$id]);
            throw $e;
        }
        $ms = self::durationMs($path) ?? $lengthMs;
        $db->prepare('UPDATE ai_tts_history SET duration_ms = ? WHERE id = ?')->execute([$ms, $id]);

        $uid = $_SESSION['user_id'] ?? null;
        writeAuditLog(null, 'ai_tts', (string) $id, "ElevenLabs Music · {$durationSec}s · " . ($instrumental ? 'instrumental' : 'vocal'), 'create', $uid);
        return self::get($id);
    }

    /**
     * Converts a TTS Studio history entry to 8 kHz Asterisk WAV and adds it
     * to a Music on Hold class.
     */
    public static function saveAsMoh(int $id, string $mohClass, string $fileName): string
    {
        $row = self::get($id);
        $src = self::audioPath($id);
        if (!$row || !is_file($src)) {
            throw new TtsException(t('ai_tts.err_not_found'));
        }

        try {
            $installed = SoundService::installMohAudioFile($src, $mohClass, $fileName);
        } catch (TtsException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new TtsException($e->getMessage(), 0, $e);
        }

        $base = pathinfo($installed['file'], PATHINFO_FILENAME);
        $marker = 'moh:' . $installed['class'] . '/' . $base;
        getDB()->prepare('UPDATE ai_tts_history SET announcement = ? WHERE id = ?')->execute([$marker, $id]);

        $uid = $_SESSION['user_id'] ?? null;
        writeAuditLog(null, 'ai_tts', (string) $id, "Saved to MOH {$installed['class']}/{$installed['file']}", 'create', $uid);
        return $installed['class'] . '/' . $installed['file'];
    }
}
