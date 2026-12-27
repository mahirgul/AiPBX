<?php
/**
 * AI → Local models (roadmap 5, step 0): the portal side of the local AI
 * service `aipbx-ai` (ai/, docs/local-ai.md), which runs AI models on the PBX
 * itself so text and audio never leave the server.
 *
 * Two parts, both admin only:
 *  - the runtime (Python venv with ONNX Runtime, ~160 MB): installed and removed by
 *    `aipbx-priv ai runtime-install|runtime-remove`, which runs as root in the
 *    background; its progress is read with `aipbx-priv ai runtime-status`.
 *  - the models: downloaded, removed, measured and used through the service's
 *    HTTP API on 127.0.0.1:8790, with the shared token /etc/aipbx/ai.token.
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/priv_helper.php';
require_once dirname(__DIR__) . '/audit_log.php';
require_once __DIR__ . '/tts/TtsProviders.php';

final class LocalAiException extends RuntimeException
{
}

class LocalAiService
{
    public const BASE_URL = 'http://127.0.0.1:8790';
    public const TTS_RATES = [8000, 16000, 24000, 48000];

    /** Answers of this request (the page and the TTS provider ask several times). */
    private static ?array $modelsCache = null;
    private static ?array $diskCache = null;

    public static function tokenFile(): string
    {
        return getenv('AIPBX_AI_TOKEN_FILE') ?: '/etc/aipbx/ai.token';
    }

    private static function token(): string
    {
        // No token file = the service was never installed here (not an error to log).
        $file = self::tokenFile();
        $t = is_readable($file) ? trim((string) file_get_contents($file)) : '';
        if (!preg_match('/^[A-Za-z0-9]{16,128}$/', $t)) {
            throw new LocalAiException(t('ai_models.err_no_service'));
        }
        return $t;
    }

    /**
     * One call to the service.
     * @return array{status: int, body: string, type: string}
     */
    private static function call(string $method, string $path, ?array $json = null, int $timeout = 5): array
    {
        $headers = ['Authorization' => 'Bearer ' . self::token()];
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        try {
            return TtsHttp::request($method, self::BASE_URL . $path, $headers, $json !== null ? self::body($json) : null, $timeout, ['127.0.0.1:8790:127.0.0.1']);
        } catch (TtsException $e) {
            throw new LocalAiException(t('ai_models.err_no_service'));
        }
    }

    /** JSON object body: the service refuses anything else, and json_encode([]) is "[]". */
    private static function body(array $json): string
    {
        return $json === [] ? '{}' : (string) json_encode($json, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private static function callJson(string $method, string $path, ?array $json = null, int $timeout = 5): array
    {
        $r = self::call($method, $path, $json, $timeout);
        $data = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($data)) {
            $err = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'HTTP ' . $r['status'];
            throw new LocalAiException(mb_substr($err, 0, 300));
        }
        return $data;
    }

    /**
     * Authenticated Bearer POST to the loopback local AI service (`/v1/ari/dtmf`, `/v1/outbound/navigate`, etc.).
     * Never places secrets in query strings.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function postJson(string $path, array $payload, int $timeout = 5): array
    {
        try {
            $r = self::call('POST', $path, $payload, max(1, $timeout));
        } catch (LocalAiException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $decoded = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($decoded)) {
            $msg = is_array($decoded) && !empty($decoded['error']) ? (string) $decoded['error'] : 'HTTP ' . $r['status'];
            return ['ok' => false, 'error' => mb_substr($msg, 0, 300)];
        }
        return $decoded;
    }

    // ------------------------------------------------------------ runtime

    /**
     * State of the runtime install (aipbx-ai-setup writes it).
     * @return array{state: string, step: string, error: ?string, started: ?int, finished: ?int}
     */
    public static function runtime(): array
    {
        $res = PrivHelper::run(['ai', 'runtime-status']);
        return self::parseRuntime($res['success'] ? $res['output'] : '');
    }

    /** @return array{state: string, step: string, error: ?string, started: ?int, finished: ?int} */
    public static function parseRuntime(string $json): array
    {
        $d = json_decode($json, true);
        $d = is_array($d) ? $d : [];
        $state = in_array($d['state'] ?? '', ['absent', 'installing', 'installed', 'failed', 'removing'], true) ? $d['state'] : 'absent';
        return [
            'state' => $state,
            'step' => is_string($d['step'] ?? null) ? mb_substr($d['step'], 0, 200) : '',
            'error' => is_string($d['error'] ?? null) ? mb_substr($d['error'], 0, 500) : null,
            'started' => isset($d['started']) ? (int) $d['started'] : null,
            'finished' => isset($d['finished']) ? (int) $d['finished'] : null,
        ];
    }

    public static function installRuntime(): void
    {
        $res = PrivHelper::run(['ai', 'runtime-install']);
        if (!$res['success']) {
            throw new LocalAiException(sprintf(t('ai_models.err_runtime'), $res['output']));
        }
        writeAuditLog('ai_models', 'runtime', 0, 'Local AI runtime', 'install', $_SESSION['user_id'] ?? null);
    }

    /**
     * Ensures the local AI ML runtime (venv with numpy/onnxruntime) is
     * installed before starting a model download or load. Starts the
     * background installer automatically if missing/failed and returns false so
     * the caller can report progress instead of failing with ModuleNotFoundError.
     */
    public static function ensureRuntimeReady(): bool
    {
        $rt = self::runtime();
        if ($rt['state'] === 'installed') {
            return true;
        }
        if ($rt['state'] === 'removing') {
            throw new LocalAiException(t('ai_models.err_runtime_removing'));
        }
        if ($rt['state'] !== 'installing') {
            self::installRuntime();
        }
        return false;
    }

    public static function removeRuntime(): void
    {
        $res = PrivHelper::run(['ai', 'runtime-remove']);
        if (!$res['success']) {
            throw new LocalAiException(sprintf(t('ai_models.err_runtime'), $res['output']));
        }
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'runtime', 0, 'Local AI runtime and models', 'delete', $_SESSION['user_id'] ?? null);
    }

    // ------------------------------------------------------------ service

    /** @return array<string, mixed>|null null when the service does not answer */
    public static function health(): ?array
    {
        try {
            return self::callJson('GET', '/v1/health', null, 3);
        } catch (LocalAiException $e) {
            return null;
        }
    }

    /**
     * Models the service knows, with their state; [] when it does not answer.
     * @return list<array<string, mixed>>
     */
    public static function models(): array
    {
        if (self::$modelsCache !== null) {
            return self::$modelsCache;
        }
        try {
            $data = self::callJson('GET', '/v1/models', null, 3);
        } catch (LocalAiException $e) {
            self::$diskCache = null;
            return self::$modelsCache = [];
        }
        $disk = is_array($data['disk'] ?? null) ? $data['disk'] : [];
        self::$diskCache = ['used_mb' => (int) ($disk['used_mb'] ?? 0), 'limit_mb' => (int) ($disk['limit_mb'] ?? 0)];
        $out = [];
        foreach ((array) ($data['models'] ?? []) as $m) {
            if (is_array($m) && is_string($m['id'] ?? null) && self::validId($m['id'])) {
                $out[] = $m;
            }
        }
        return self::$modelsCache = $out;
    }

    /** @return array{used_mb: int, limit_mb: int}|null */
    public static function disk(): ?array
    {
        self::models();
        return self::$diskCache;
    }

    /**
     * Running text-to-speech models (the voices of the "Local models" TTS provider).
     * @return list<array<string, mixed>>
     */
    public static function readyTtsModels(): array
    {
        return array_values(array_filter(self::models(), fn($m) => ($m['kind'] ?? '') === 'tts' && ($m['state'] ?? '') === 'ready'));
    }

    /**
     * Running speech-to-text models (TinyASR local STT).
     * @return list<array<string, mixed>>
     */
    public static function readySttModels(): array
    {
        return array_values(array_filter(self::models(), fn($m) => ($m['kind'] ?? '') === 'stt' && ($m['state'] ?? '') === 'ready'));
    }

    /** "tr" → "tr-TR"; tags that already carry a region stay as they are. */
    public static function languageTag(string $lang): string
    {
        $lang = str_replace('_', '-', $lang);
        if (str_contains($lang, '-')) {
            return $lang;
        }
        return match ($lang) {
            'tr' => 'tr-TR', 'de' => 'de-DE', 'en' => 'en-US', 'fr' => 'fr-FR', 'es' => 'es-ES', 'it' => 'it-IT',
            default => $lang,
        };
    }

    public static function model(string $id): ?array
    {
        foreach (self::models() as $m) {
            if ($m['id'] === $id) {
                return $m;
            }
        }
        return null;
    }

    public static function ready(string $id): bool
    {
        return (self::model($id)['state'] ?? '') === 'ready';
    }

    public static function validId(string $id): bool
    {
        return !str_contains($id, '..') && (bool) preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $id);
    }

    private static function requireId(string $id): void
    {
        if (!self::validId($id)) {
            throw new LocalAiException(t('ai_models.err_model'));
        }
    }

    public static function installModel(string $id, bool $acceptLicense): void
    {
        self::requireId($id);
        if (!$acceptLicense) {
            throw new LocalAiException(t('ai_models.err_license'));
        }
        self::callJson('POST', '/v1/models/' . $id . '/install', ['accept_license' => true], 10);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $id, 'Local model ' . $id . ' (licence accepted)', 'install', $_SESSION['user_id'] ?? null);
    }

    /**
     * Every Piper voice of the public voice list (cached by the service for a day).
     * @return list<array<string, mixed>>
     */
    public static function piperCatalog(): array
    {
        $d = self::callJson('GET', '/v1/catalog/piper', null, 30);
        return array_values(array_filter((array) ($d['voices'] ?? []), 'is_array'));
    }

    /** Adds a Piper voice from the list (licence accepted) and starts its download. */
    public static function addPiperVoice(string $key, bool $acceptLicense): string
    {
        if (!preg_match('/^[A-Za-z]{2,3}_[A-Za-z]{2}-[A-Za-z0-9_]+-(x_low|low|medium|high)$/D', $key)) {
            throw new LocalAiException(t('ai_models.err_model'));
        }
        if (!$acceptLicense) {
            throw new LocalAiException(t('ai_models.err_license'));
        }
        $d = self::callJson('POST', '/v1/models/add', ['engine' => 'piper', 'key' => $key, 'accept_license' => true], 60);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $key, 'Piper voice ' . $key . ' added (licence accepted)', 'install', $_SESSION['user_id'] ?? null);
        return (string) ($d['id'] ?? '');
    }

    /**
     * Every TinyASR speech-to-text bundle of the pinned Hugging Face repository (cached by the service for a day).
     * @return list<array<string, mixed>>
     */
    public static function tinyasrCatalog(): array
    {
        $d = self::callJson('GET', '/v1/catalog/tinyasr', null, 30);
        return array_values(array_filter((array) ($d['models'] ?? []), 'is_array'));
    }

    /** Adds a TinyASR language bundle (GPL-3.0-or-later licence accepted) and starts its download. */
    public static function addTinyasrModel(string $key, bool $acceptLicense): string
    {
        if (!preg_match('/^[a-z]{2,3}(?:-[a-z]{2,3}){0,7}$/D', $key)) {
            throw new LocalAiException(t('ai_models.err_model'));
        }
        if (!$acceptLicense) {
            throw new LocalAiException(t('ai_models.err_license'));
        }
        $d = self::callJson('POST', '/v1/models/add', ['engine' => 'tinyasr', 'key' => $key, 'accept_license' => true], 60);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $key, 'TinyASR model ' . $key . ' added (licence accepted)', 'install', $_SESSION['user_id'] ?? null);
        return (string) ($d['id'] ?? '');
    }

    /** Loads a downloaded model into memory (it stays running after restarts). */
    public static function runModel(string $id): void
    {
        self::requireId($id);
        self::callJson('POST', '/v1/models/' . $id . '/run', [], 10);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $id, 'Local model ' . $id . ' started', 'update', $_SESSION['user_id'] ?? null);
    }

    /** Unloads a model; its files stay (it stays stopped after restarts). */
    public static function stopModel(string $id): void
    {
        self::requireId($id);
        self::callJson('POST', '/v1/models/' . $id . '/stop', [], 60);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $id, 'Local model ' . $id . ' stopped', 'update', $_SESSION['user_id'] ?? null);
    }

    /** Stops a running download; the service deletes the partial files. */
    public static function cancelDownload(string $id): void
    {
        self::requireId($id);
        self::callJson('POST', '/v1/models/' . $id . '/cancel', [], 10);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $id, 'Local model ' . $id . ' download cancelled', 'update', $_SESSION['user_id'] ?? null);
    }

    public static function removeModel(string $id): void
    {
        self::requireId($id);
        self::callJson('POST', '/v1/models/' . $id . '/remove', [], 30);
        self::$modelsCache = null;
        writeAuditLog('ai_models', 'model', $id, 'Local model ' . $id, 'delete', $_SESSION['user_id'] ?? null);
    }

    /** @return array{audio_seconds: float, first_audio_ms: int, seconds: float, realtime_factor: float} */
    public static function benchmark(string $id): array
    {
        self::requireId($id);
        $d = self::callJson('POST', '/v1/models/' . $id . '/benchmark', [], 180);
        return [
            'audio_seconds' => round((float) ($d['audio_seconds'] ?? 0), 2),
            'first_audio_ms' => (int) ($d['first_audio_ms'] ?? 0),
            'seconds' => round((float) ($d['seconds'] ?? 0), 2),
            'realtime_factor' => round((float) ($d['realtime_factor'] ?? 0), 1),
        ];
    }

    /**
     * Forgets the synthesised prompts and phrases of the AI applications (they are made again on use).
     * @return array{removed: int, bytes: int}
     */
    public static function clearVoiceCache(): array
    {
        $d = self::callJson('POST', '/v1/tts-cache/clear', [], 10);
        return ['removed' => (int) ($d['removed'] ?? 0), 'bytes' => (int) ($d['bytes'] ?? 0)];
    }

    /**
     * The newest AI calls (what the AI service kept): result, timing, pacing, transcripts and problems.
     * @return list<array<string, mixed>>
     */
    public static function callLog(int $limit = 30): array
    {
        try {
            $d = self::callJson('GET', '/v1/calls/log?limit=' . max(1, min(100, $limit)), null, 2);
        } catch (LocalAiException $e) {
            return [];
        }
        return array_values(array_filter((array) ($d['calls'] ?? []), 'is_array'));
    }

    /** A voice's own speed, speaker and pause between sentences (the service applies them to every call). */
    public static function setTtsSettings(string $id, float $speed, string $speaker, string $pause): void
    {
        self::requireId($id);
        $body = ['speed' => max(0.5, min(2.0, $speed)), 'pause' => in_array($pause, ['short', 'normal', 'long'], true) ? $pause : 'normal'];
        if ($speaker !== '') {
            $body['speaker'] = mb_substr($speaker, 0, 80);   // a map name or an index, always as text
        }
        self::callJson('POST', '/v1/models/' . $id . '/tts-settings', $body, 10);
        self::$modelsCache = null;
    }

    /** 16-bit mono WAV bytes. Long texts take a while on a CPU: generous timeout. */
    public static function tts(string $model, string $text, float $speed, int $sampleRate = 24000): string
    {
        self::requireId($model);
        if (!in_array($sampleRate, self::TTS_RATES, true)) {
            throw new LocalAiException(t('ai_models.err_model'));
        }
        $r = self::call('POST', '/v1/tts', ['model' => $model, 'text' => $text, 'speed' => $speed, 'sample_rate' => $sampleRate], 600);
        if ($r['status'] !== 200 || !str_starts_with($r['body'], 'RIFF')) {
            $data = json_decode($r['body'], true);
            throw new LocalAiException(is_array($data) && is_string($data['error'] ?? null) ? mb_substr($data['error'], 0, 300) : 'HTTP ' . $r['status']);
        }
        return $r['body'];
    }

    /**
     * Transcribes WAV audio locally through `aipbx-ai` (`POST /v1/stt`) without leaving the PBX.
     *
     * @param list<string> $keyterms
     * @return array{text: string, language: string, audio_seconds: float, elapsed_ms: int, realtime_factor: float}
     */
    public static function stt(string $model, string $wav, string $lang = '', array $keyterms = [], int $beam = 4): array
    {
        self::requireId($model);
        if (strlen($wav) < 44 || !str_starts_with($wav, 'RIFF') || substr($wav, 8, 4) !== 'WAVE') {
            throw new LocalAiException('Invalid WAV audio input.');
        }
        if (strlen($wav) > 25165824) {
            throw new LocalAiException('Audio file exceeds 24 MiB limit.');
        }
        $query = 'model=' . rawurlencode($model) . '&beam=' . max(1, min(8, $beam));
        $cleanLang = preg_replace('/[^A-Za-z0-9_-]/', '', trim($lang)) ?? '';
        if ($cleanLang !== '') {
            $query .= '&lang=' . rawurlencode(substr($cleanLang, 0, 16));
        }
        foreach (array_slice($keyterms, 0, 32) as $kt) {
            $kt = trim((string) $kt);
            if ($kt !== '') {
                $query .= '&keyterm=' . rawurlencode(mb_substr($kt, 0, 64));
            }
        }
        $headers = [
            'Authorization' => 'Bearer ' . self::token(),
            'Content-Type' => 'audio/wav',
        ];
        try {
            $r = TtsHttp::request('POST', self::BASE_URL . '/v1/stt?' . $query, $headers, $wav, 180, ['127.0.0.1:8790:127.0.0.1']);
        } catch (TtsException $e) {
            throw new LocalAiException(t('ai_models.err_no_service'));
        }
        $data = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($data)) {
            $err = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'HTTP ' . $r['status'];
            throw new LocalAiException(mb_substr($err, 0, 300));
        }
        return [
            'text' => trim((string) ($data['text'] ?? '')),
            'language' => (string) ($data['language'] ?? $cleanLang),
            'audio_seconds' => round((float) ($data['audio_seconds'] ?? 0), 3),
            'elapsed_ms' => (int) ($data['elapsed_ms'] ?? 0),
            'realtime_factor' => round((float) ($data['realtime_factor'] ?? 0), 2),
        ];
    }

    /**
     * Makes the service hold exactly these voice-requests settings
     * (id => config): PUT the wanted ones, DELETE the others.
     * @param array<int, array> $wanted
     */
    public static function pushApps(array $wanted): void
    {
        $have = self::callJson('GET', '/v1/apps', null, 5);
        $existing = [];
        foreach ((array) ($have['apps'] ?? $have) as $k => $v) {
            $existing[] = (int) (is_array($v) ? ($v['id'] ?? $k) : $k);
        }
        $failed = [];
        foreach ($wanted as $id => $cfg) {
            try {
                self::callJson('PUT', '/v1/apps/' . (int) $id, $cfg, 10);
            } catch (LocalAiException $e) {
                $failed[] = '#' . (int) $id . ': ' . $e->getMessage();      // one refused app does not stop the others
            }
        }
        foreach (array_diff($existing, array_keys($wanted)) as $id) {
            if ($id > 0) {
                self::callJson('DELETE', '/v1/apps/' . (int) $id, null, 5);
            }
        }
        if ($failed) {
            throw new LocalAiException(implode('; ', $failed));
        }
    }

    /**
     * Enables or disables draining on the local AI live-call service:
     * when draining, new calls are refused while active calls finish naturally.
     *
     * @return array<string, mixed>
     */
    public static function drainCalls(bool $drain = true): array
    {
        return self::callJson('POST', '/v1/calls/drain', ['drain' => $drain], 3);
    }

    /** The caller's recording of a voice-requests call ('' when the service no longer has it). */
    public static function callAudio(string $uuid): string
    {
        if (!preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
            return '';
        }
        $r = self::call('GET', '/v1/calls/' . $uuid . '/audio', null, 10);
        return $r['status'] === 200 && str_starts_with($r['body'], 'RIFF') ? $r['body'] : '';
    }

    /** WAV → MP3 (what Cloud TTS keeps and plays), with lame. */
    public static function wavToMp3(string $wav): string
    {
        $workDir = sys_get_temp_dir() . '/aipbx-ai-' . bin2hex(random_bytes(8));
        if (!@mkdir($workDir, 0700, true)) {
            throw new LocalAiException('Unable to create temporary audio directory');
        }
        @chmod($workDir, 0700);
        $in = $workDir . '/in.wav';
        $out = $workDir . '/out.mp3';
        try {
            if (file_put_contents($in, $wav) === false) {
                throw new LocalAiException('Failed to write temporary WAV input');
            }
            exec('lame --quiet -b 64 ' . escapeshellarg($in) . ' ' . escapeshellarg($out) . ' 2>&1', $o, $ret);
            $mp3 = ($ret === 0 && is_file($out) && !is_link($out)) ? (string) @file_get_contents($out) : '';
            if ($mp3 === '') {
                throw new LocalAiException('MP3 conversion failed: ' . implode(' ', $o));
            }
            return $mp3;
        } finally {
            @unlink($in);
            @unlink($out);
            @rmdir($workDir);
        }
    }

    /** Everything the page and its polling show. */
    public static function status(): array
    {
        $runtime = self::runtime();
        $health = $runtime['state'] === 'installed' ? self::health() : null;
        return [
            'runtime' => $runtime,
            'service' => $health,
            'models' => $health !== null ? self::models() : [],
            'disk' => $health !== null ? self::disk() : null,
        ];
    }
}
