<?php
/**
 * Calls to a cloud AI provider: speech to text, one answer of a language model, the model list, and the connection the
 * AI gateway uses. Counts what it uses with AiUsageMeter. Above the account store, below the gateway.
 */

require_once dirname(__DIR__, 2) . '/helpers.php';
require_once dirname(__DIR__, 2) . '/secret_box.php';
require_once dirname(__DIR__, 2) . '/audit_log.php';
require_once dirname(__DIR__) . '/tts/TtsProviders.php';
require_once __DIR__ . '/CloudAiException.php';
require_once __DIR__ . '/AiLanguages.php';
require_once __DIR__ . '/AiEndpointGuard.php';
require_once __DIR__ . '/AiUsageMeter.php';
require_once __DIR__ . '/AiProviderManifest.php';
require_once __DIR__ . '/AiAccountStore.php';

final class AiProviderClient
{
    /**
     * Text of a WAV file with a cloud provider.
     * @return array{text: string, ms: int}
     */
    public static function stt(string $id, string $wav, string $lang, string $feature = 'other'): array
    {
        if (!in_array('stt', AiAccountStore::provider($id)['caps'], true) || !AiAccountStore::configured($id)) {
            throw new CloudAiException(t('ai_cloud.err_no_stt'));
        }
        if (AiUsageMeter::overLimit($id, 'stt')) {
            throw new CloudAiException(t('ai_cloud.err_quota_exceeded'));
        }
        $lang = AiLanguages::resolve($lang);
        $cfg = AiAccountStore::config($id);
        $k = $cfg['api_key'] ?? '';
        $cfgSttModel = trim((string) ($cfg['stt_model'] ?? ''));
        if ($cfgSttModel !== '' && !preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $cfgSttModel)) {
            throw new CloudAiException(t('ai_cloud.err_model'));
        }
        $started = microtime(true);
        $type = AiAccountStore::typeOf($id);
        switch ($type) {
            case 'openai':
            case 'groq':
                $url = $type === 'openai' ? 'https://api.openai.com/v1/audio/transcriptions' : 'https://api.groq.com/openai/v1/audio/transcriptions';
                $model = $cfgSttModel !== '' ? $cfgSttModel : AiProviderManifest::sttModel($type);
                [$body, $type] = self::multipart(['model' => $model, 'language' => AiLanguages::iso639($lang), 'response_format' => 'json'], 'file', 'speech.wav', $wav);
                $d = self::json(TtsHttp::request('POST', $url, ['Authorization' => 'Bearer ' . $k, 'Content-Type' => $type], $body, 120), $id);
                $text = (string) ($d['text'] ?? '');
                break;
            case 'openai_compat':
                $base = rtrim((string) ($cfg['base_url'] ?? ''), '/');
                $model = $cfgSttModel ?: (trim((string) ($cfg['model'] ?? '')) ?: 'whisper-1');
                if (self::isQwenNativeAsrModel($model)) {
                    $text = self::qwenNativeStt($id, $k, $model, $base, $wav, AiProviderManifest::privateOk($type));
                    break;
                }
                $resolve = AiEndpointGuard::validatedResolve($base, AiProviderManifest::privateOk($type));
                [$body, $contentType] = self::multipart(['model' => $model, 'language' => AiLanguages::iso639($lang), 'response_format' => 'json'], 'file', 'speech.wav', $wav);
                $headers = ['Content-Type' => $contentType];
                if ($k !== '') {
                    $headers['Authorization'] = 'Bearer ' . $k;
                }
                $d = self::json(TtsHttp::request('POST', $base . '/audio/transcriptions', $headers, $body, 120, $resolve), $id);
                $text = (string) ($d['text'] ?? '');
                break;
            case 'deepgram':
                $dgModel = $cfgSttModel !== '' ? $cfgSttModel : AiProviderManifest::sttModel('deepgram');
                $dgLang = strpos($lang, '-') !== false ? AiLanguages::localeOf($lang) : $lang;
                $d = self::json(TtsHttp::request('POST', 'https://api.deepgram.com/v1/listen?model=' . rawurlencode($dgModel) . '&smart_format=true&language=' . rawurlencode($dgLang),
                    ['Authorization' => 'Token ' . $k, 'Content-Type' => 'audio/wav'], $wav, 120), $id);
                $text = (string) ($d['results']['channels'][0]['alternatives'][0]['transcript'] ?? '');
                break;
            case 'azure':
                $region = $cfg['region'] ?: 'westeurope';
                if (!preg_match('/^[a-z0-9]{3,30}$/D', $region)) {
                    throw new CloudAiException('Azure: invalid region');
                }
                $d = self::json(TtsHttp::request('POST', "https://{$region}.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?format=simple&language=" . rawurlencode(AiLanguages::localeOf($lang)),
                    ['Ocp-Apim-Subscription-Key' => $k, 'Content-Type' => 'audio/wav; codecs=audio/pcm; samplerate=16000'], $wav, 120), $id);
                $text = (string) ($d['DisplayText'] ?? '');
                break;
            case 'elevenlabs':
                $elModel = $cfgSttModel !== '' ? $cfgSttModel : AiProviderManifest::sttModel('elevenlabs');
                [$body, $type] = self::multipart(['model_id' => $elModel, 'language_code' => AiLanguages::iso639($lang)], 'file', 'speech.wav', $wav);
                $d = self::json(TtsHttp::request('POST', 'https://api.elevenlabs.io/v1/speech-to-text', ['xi-api-key' => $k, 'Content-Type' => $type], $body, 120), $id);
                $text = (string) ($d['text'] ?? '');
                break;
            case 'google_ai':
                $gSttModel = $cfgSttModel !== '' ? $cfgSttModel : AiProviderManifest::llmModel('google_ai');
                $prompt = 'Transcribe this telephone audio word for word in ' . AiLanguages::nameOf($lang)
                    . '. Output only the transcript, nothing else. If nothing is said, output nothing.';
                $req = ['contents' => [['parts' => [['text' => $prompt], ['inline_data' => ['mime_type' => 'audio/wav', 'data' => base64_encode($wav)]]]]],
                        'generationConfig' => ['temperature' => 0]];
                $d = self::json(TtsHttp::request('POST', AiProviderManifest::llmUrl('google_ai', $gSttModel),
                    ['x-goog-api-key' => $k, 'Content-Type' => 'application/json'], json_encode($req), 120), $id);
                $text = trim((string) ($d['candidates'][0]['content']['parts'][0]['text'] ?? ''));
                break;
            case 'qwen':
                $model = $cfgSttModel !== '' ? $cfgSttModel : AiProviderManifest::sttModel('qwen');
                $text = self::qwenNativeStt($id, $k, $model, (string) ($cfg['base_url'] ?? ''), $wav, AiProviderManifest::privateOk('qwen'));
                break;
            default:
                throw new CloudAiException(t('ai_cloud.err_no_stt'));
        }
        $seconds = self::wavSeconds($wav);
        AiUsageMeter::count($id, 'stt_seconds', $seconds, feature: $feature);
        return ['text' => trim($text), 'ms' => (int) round((microtime(true) - $started) * 1000), 'seconds' => round($seconds, 2)];
    }

    /**
     * One answer of a cloud language model (temperature 0, except Claude). Google AI uses
     * Gemini's own API, every other provider the OpenAI chat API.
     */
    public static function chat(string $id, string $prompt, int $maxTokens = 300, int $timeout = 30, string $feature = 'other'): string
    {
        if (!in_array('llm', AiAccountStore::provider($id)['caps'], true) || !AiAccountStore::configured($id)) {
            throw new CloudAiException(t('ai_cloud.err_no_llm'));
        }
        if (!AiAccountStore::isLoopbackOllama($id) && AiUsageMeter::overLimit($id, 'llm')) {
            throw new CloudAiException(t('ai_cloud.err_quota_exceeded'));
        }
        $type = AiAccountStore::typeOf($id);
        if ($type === 'google_ai') {
            $gCfg = AiAccountStore::config($id);
            $gModel = trim((string) ($gCfg['llm_model'] ?? '')) ?: AiProviderManifest::llmModel('google_ai');
            if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $gModel)) {
                throw new CloudAiException(t('ai_cloud.err_model'));
            }
            $d = self::json(TtsHttp::request('POST', AiProviderManifest::llmUrl('google_ai', $gModel),
                ['x-goog-api-key' => $gCfg['api_key'] ?? '', 'Content-Type' => 'application/json'],
                (string) json_encode(['contents' => [['parts' => [['text' => $prompt]]]],
                                      'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => $maxTokens]]), $timeout), $id);
            AiUsageMeter::count($id, 'llm_tokens', (float) ($d['usageMetadata']['totalTokenCount'] ?? 0), feature: $feature);
            return trim((string) ($d['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        }
        [$base, $model, $key] = self::llmTarget($id);
        $allowPrivate = AiProviderManifest::privateOk($type);
        if ($type === 'claude') {
            $resolve = AiEndpointGuard::validatedResolve($base, false);
            $d = self::json(TtsHttp::request('POST', $base . '/messages', [
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
                'Content-Type' => 'application/json',
            ], (string) json_encode([
                // Current Claude models refuse temperature 0 and count their thinking toward max_tokens.
                'model' => $model,
                'max_tokens' => max(2048, $maxTokens),
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ] + (preg_match('/^claude-(haiku|sonnet|opus|fable|mythos)-5/', $model) ? ['output_config' => ['effort' => 'low']] : [])),
                $timeout, $resolve), $id);
            $usage = (float) (($d['usage']['input_tokens'] ?? 0) + ($d['usage']['output_tokens'] ?? 0));
            AiUsageMeter::count($id, 'llm_tokens', $usage, feature: $feature);
            foreach ((array) ($d['content'] ?? []) as $block) {
                if (is_array($block) && ($block['type'] ?? 'text') === 'text') {
                    return trim((string) ($block['text'] ?? ''));
                }
            }
            return '';
        }
        $resolve = AiEndpointGuard::validatedResolve($base, $allowPrivate);
        $headers = ['Content-Type' => 'application/json'] + AiProviderManifest::llmHeaders($type);
        if ($key !== '') {
            $headers['Authorization'] = 'Bearer ' . $key;
        }
        $d = self::json(TtsHttp::request('POST', $base . '/chat/completions', $headers, (string) json_encode([
            'model' => $model, 'temperature' => 0, 'max_tokens' => $maxTokens,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ]), $timeout, $resolve), $id);
        AiUsageMeter::count($id, 'llm_tokens', (float) ($d['usage']['total_tokens'] ?? 0), feature: $feature);
        return trim((string) ($d['choices'][0]['message']['content'] ?? ''));
    }

    /** Chat endpoint and model of a provider's language model. */
    private static function llmTarget(string $id, array $post = [], bool $isNew = false): array
    {
        $type = AiAccountStore::typeOf($id);
        $s = $isNew ? [] : AiAccountStore::llmSettings($id);
        $base = AiProviderManifest::llmBase($type);
        $model = AiProviderManifest::llmModel($type);
        $storedBase = (string) ($s['base_url'] ?? '');
        if ($storedBase !== '') {
            $base = $storedBase;
        }
        if (!empty($s['model'])) {
            $model = (string) $s['model'];
        }
        $key = $isNew ? '' : (string) ($s['api_key'] ?? '');
        $ownAddress = AiProviderManifest::ownAddress($type);
        $allowPrivate = AiProviderManifest::privateOk($type);
        // Form fields typed but not yet saved win over the stored account,
        // validated exactly as Save validates them.
        $typedBase = $ownAddress ? trim((string) ($post['base_url'] ?? '')) : '';
        $typedKey = trim((string) ($post['api_key'] ?? ''));
        if ($typedBase !== '') {
            $typedBase = AiEndpointGuard::validBaseUrl($typedBase, $allowPrivate) ?? throw new CloudAiException(t('ai_cloud.err_base_url'));
            if (!$isNew && $typedKey === '' && rtrim($typedBase, '/') !== rtrim($base, '/')) {
                $key = '';
            }
            $base = $typedBase;
        }
        if (in_array($type, AiProviderCatalog::LLM_FIELDS_OWN, true)) {
            $typedModel = trim((string) ($post['model'] ?? ''));
        } elseif (array_key_exists('llm_model', $post) || $type === 'openai') {
            $typedModel = trim((string) ($post['llm_model'] ?? ''));
        } else {
            $typedModel = trim((string) ($post['model'] ?? ''));
        }
        if ($typedModel !== '') {
            if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $typedModel)) {
                throw new CloudAiException(t('ai_cloud.err_model'));
            }
            $model = $typedModel;
        }
        if ($typedKey !== '') {
            $key = $typedKey;
        }
        return [$base, $model, $key];
    }

    /** Credential resolver bridge; never expose this array to browser/worker job JSON. */
    public static function gatewayConfig(string $id, array $post = [], string $operation = 'chat'): array
    {
        $isNew = !empty($post['_is_new']);
        $type = AiAccountStore::typeOf($id);
        if ($type === 'google_ai') {
            $cfg = $isNew ? [] : AiAccountStore::config($id);
            if (trim((string) ($post['api_key'] ?? '')) !== '') { $cfg['api_key'] = trim((string) ($post['api_key'] ?? '')); }
            $gModel = trim((string) ($post['llm_model'] ?? '')) ?: (trim((string) ($cfg['llm_model'] ?? '')) ?: AiProviderManifest::llmModel('google_ai'));
            if ($operation === 'embed') {
                $embedModel = trim((string) ($post['embed_model'] ?? ($cfg['embed_model'] ?? '')));
                if ($embedModel === '') {
                    $embedModel = ($gModel !== '' && stripos($gModel, 'embed') !== false) ? $gModel : 'gemini-embedding-001';
                }
                if (str_starts_with($embedModel, 'models/')) {
                    $embedModel = substr($embedModel, 7);
                }
                if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $embedModel)) {
                    throw new CloudAiException(t('ai_cloud.err_model'));
                }
                return ['adapter' => 'google', 'model' => $embedModel,
                    'url' => 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($embedModel) . ':embedContent',
                    'api_key' => $cfg['api_key'] ?? ''];
            }
            if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $gModel)) {
                throw new CloudAiException(t('ai_cloud.err_model'));
            }
            return ['adapter' => 'google', 'model' => $gModel,
                'url' => AiProviderManifest::llmUrl('google_ai', $gModel),
                'api_key' => $cfg['api_key'] ?? ''];
        }
        [$base, $model, $key] = self::llmTarget($id, $post, $isNew);
        if ($type === 'claude') {
            return ['adapter' => 'anthropic', 'model' => $model, 'url' => $base . '/messages',
                'api_key' => $key, 'allow_private' => false];
        }
        $path = $operation === 'embed' ? '/embeddings' : '/chat/completions';
        $headers = AiProviderManifest::llmHeaders($type);
        return ['adapter' => 'openai', 'model' => $model, 'url' => $base . $path,
            'api_key' => $key, 'allow_private' => AiProviderManifest::privateOk($type)] + ($headers !== [] ? ['headers' => $headers] : []);
    }

    /**
     * Discovers available models for a configured LLM/embedding provider, cached for 15 minutes.
     * `kinds`: what each model is for (llm, stt, tts, realtime, embed, other), so that the account form offers
     * each model field only the models that fit it.
     * @return array{models: list<string>, kinds: array<string, string>, cached: bool}
     */
    public static function discoverModels(string $id, array $post = [], bool $refresh = false, bool $isNew = false): array
    {
        if (!in_array('llm', AiAccountStore::provider($id)['caps'], true)) {
            return ['models' => [], 'kinds' => [], 'cached' => false];      // no model list to ask (speech-only providers)
        }
        $cacheKey = 'ai_cloud_cache.' . $id;
        [$base, , $key] = self::llmTarget($id, $post, $isNew);
        try {
            $fingerprint = hash_hmac('sha256', $id . '|' . $base . '|' . $key, SecretBox::derivedKey('ai-model-cache'));
        } catch (\Throwable) {
            $fingerprint = hash('sha256', $id . '|' . $base . '|' . $key);
        }
        if (!$isNew && !$refresh && function_exists('getSystemSetting')) {
            $raw = json_decode((string) getSystemSetting($cacheKey, ''), true);
            if (is_array($raw) && ($raw['fp'] ?? '') === $fingerprint && (int) ($raw['exp'] ?? 0) > time()
                && is_array($raw['models'] ?? null) && is_array($raw['kinds'] ?? null)) {
                return ['models' => array_values($raw['models']), 'kinds' => $raw['kinds'], 'cached' => true];
            }
        }

        $models = [];
        $methods = [];      // Google: what each model supports (generateContent, bidiGenerateContent, embedContent)
        $type = AiAccountStore::typeOf($id);
        $allowPrivate = AiProviderManifest::privateOk($type);
        if ($type === 'google_ai') {
            $k = trim((string) ($post['api_key'] ?? '')) ?: ($isNew ? '' : (AiAccountStore::config($id)['api_key'] ?? ''));
            $d = self::json(TtsHttp::request('GET', 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000', ['x-goog-api-key' => $k], null, 20), $id);
            foreach ((array) ($d['models'] ?? []) as $m) {
                $name = (string) ($m['name'] ?? '');
                if ($name !== '') {
                    $name = str_starts_with($name, 'models/') ? substr($name, 7) : $name;
                    $models[] = $name;
                    $methods[$name] = array_map('strval', (array) ($m['supportedGenerationMethods'] ?? []));
                }
            }
        } elseif ($type === 'claude') {
            $resolve = AiEndpointGuard::validatedResolve($base, false);
            $d = self::json(TtsHttp::request('GET', $base . '/models', ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'], null, 20, $resolve), $id);
            foreach ((array) ($d['data'] ?? []) as $m) {
                if (!empty($m['id'])) {
                    $models[] = (string) $m['id'];
                }
            }
        } else {
            $publicList = AiProviderManifest::llmModelList($type);
            $listUrl = $publicList !== '' ? $publicList : rtrim($base, '/') . '/models';
            $resolve = AiEndpointGuard::validatedResolve($listUrl, $allowPrivate);
            $headers = $key !== '' && $publicList === '' ? ['Authorization' => 'Bearer ' . $key] : [];
            $d = self::json(TtsHttp::request('GET', $listUrl, $headers, null, 20, $resolve), $id);
            foreach ((array) ($d['data'] ?? $d['models'] ?? []) as $m) {
                if (is_string($m)) {
                    $models[] = $m;
                } elseif (!empty($m['id'])) {
                    $models[] = (string) $m['id'];
                }
            }
        }

        $models = array_values(array_unique(array_filter($models, fn($v) => $v !== '')));
        sort($models, SORT_STRING);
        $kinds = [];
        foreach ($models as $m) {
            $kinds[$m] = self::modelKind($m, $methods[$m] ?? null);
        }
        if (!$isNew && function_exists('setSystemSetting')) {
            setSystemSetting($cacheKey, json_encode(['fp' => $fingerprint, 'exp' => time() + 900, 'models' => $models, 'kinds' => $kinds], JSON_UNESCAPED_UNICODE));
        }
        return ['models' => $models, 'kinds' => $kinds, 'cached' => false];
    }

    /**
     * What a listed model is for, from Google's supported methods or else from its name (the providers' lists do
     * not say): realtime, stt, tts, embed, other (images, moderation ...) or llm.
     * @param list<string>|null $methods
     */
    public static function modelKind(string $model, ?array $methods = null): string
    {
        $m = strtolower($model);
        return match (true) {
            str_contains($m, 'realtime') || str_contains($m, '-live') || in_array('bidiGenerateContent', (array) $methods, true) => 'realtime',
            (bool) preg_match('/whisper|transcribe|distil-|-asr|\bstt\b/', $m) => 'stt',
            (bool) preg_match('/(^|[-_])tts|text-to-speech|playai|orpheus/', $m) => 'tts',
            (bool) preg_match('/embed|rerank/', $m) || in_array('embedContent', (array) $methods, true) => 'embed',
            (bool) preg_match('/dall-e|gpt-image|imagen|veo|moderation|guard|babbage|davinci|aqa|computer-use|search/', $m)
                || ($methods !== null && !in_array('generateContent', $methods, true)) => 'other',
            default => 'llm',
        };
    }

    public static function json(array $r, string $id): array
    {
        try {
            return TtsHttp::json($r, AiAccountStore::provider($id)['title']);
        } catch (TtsException $e) {
            throw new CloudAiException($e->getMessage());
        }
    }

    /** @return array{0: string, 1: string} body and Content-Type */
    private static function multipart(array $fields, string $fileField, string $fileName, string $data): array
    {
        $b = '----aipbx' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $n => $v) {
            $body .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$n}\"\r\n\r\n{$v}\r\n";
        }
        $body .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$fileField}\"; filename=\"{$fileName}\"\r\nContent-Type: audio/wav\r\n\r\n{$data}\r\n--{$b}--\r\n";
        return [$body, 'multipart/form-data; boundary=' . $b];
    }

    public static function wavSeconds(string $wav): float
    {
        if (strlen($wav) < 44 || substr($wav, 0, 4) !== 'RIFF') {
            return 0.0;
        }
        $fmt = strpos($wav, 'fmt ');
        $data = strpos($wav, 'data');
        if ($fmt === false || $data === false) {
            return 0.0;
        }
        $byteRate = unpack('V', substr($wav, $fmt + 16, 4))[1] ?? 0;
        $size = unpack('V', substr($wav, $data + 4, 4))[1] ?? 0;
        return $byteRate > 0 ? min($size, strlen($wav) - $data - 8) / $byteRate : 0.0;
    }

    private static function isQwenNativeAsrModel(string $model): bool
    {
        $low = strtolower(trim($model));
        return str_starts_with($low, 'qwen-audio') && str_contains($low, 'asr');
    }

    /**
     * Qwen-Audio-ASR speaks the DashScope native multimodal-generation API, not OpenAI
     * /audio/transcriptions multipart (workspace MaaS gateways reject multipart bodies).
     */
    private static function qwenNativeStt(string $id, string $apiKey, string $model, string $baseUrl, string $wav, bool $privateOk): string
    {
        $host = self::qwenDashscopeHost($baseUrl);
        $url = "https://{$host}/api/v1/services/aigc/multimodal-generation/generation";
        $resolve = AiEndpointGuard::validatedResolve($url, $privateOk);
        $req = [
            'model' => $model,
            'input' => ['messages' => [['role' => 'user', 'content' => [[
                'type' => 'input_audio',
                'input_audio' => ['data' => 'data:audio/wav;base64,' . base64_encode(self::wav16kMono($wav))],
            ]]]]],
            'parameters' => ['format' => 'wav', 'sample_rate' => '16000'],
        ];
        $headers = [
            'Content-Type' => 'application/json',
            'X-DashScope-SSE' => 'disable',
        ];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }
        $r = TtsHttp::request('POST', $url, $headers, (string) json_encode($req, JSON_UNESCAPED_SLASHES), 120, $resolve);
        // Pure silence comes back as an opaque 400 {}: an empty transcript, not an error.
        if ($r['status'] === 400) {
            $silence = json_decode((string) $r['body'], true);
            if (!is_array($silence) || (!isset($silence['code']) && !isset($silence['message']) && !isset($silence['text']))) {
                return '';
            }
        }
        $d = self::json($r, $id);
        $text = $d['text'] ?? ($d['output']['choices'][0]['message']['content'][0]['text'] ?? '');
        return is_string($text) ? $text : '';
    }

    /**
     * DashScope host of a Qwen account: the host of its endpoint (a workspace MaaS domain
     * keeps its own host), else the mainland/international default. Mirrors realtime.py.
     */
    private static function qwenDashscopeHost(string $base): string
    {
        $host = (string) (parse_url($base, PHP_URL_HOST) ?: '');
        if ($host !== '') {
            return $host;
        }
        return str_contains($base, 'dashscope.aliyuncs.com') ? 'dashscope.aliyuncs.com' : 'dashscope-intl.aliyuncs.com';
    }

    /**
     * Canonical 16 kHz mono 16-bit WAV for the DashScope ASR request. Recordings are often
     * 8 kHz; downmix stereo and linearly resample. Anything not PCM16 is passed through.
     */
    private static function wav16kMono(string $wav): string
    {
        $wavLen = strlen($wav);
        if ($wavLen < 44 || substr($wav, 0, 4) !== 'RIFF') {
            return $wav;
        }
        $fmt = strpos($wav, 'fmt ');
        $data = strpos($wav, 'data');
        if ($fmt === false || $data === false || $fmt + 24 > $wavLen || $data + 8 > $wavLen) {
            return $wav;
        }
        $f = unpack('vformat/vchannels/Vrate/VbyteRate/valign/vbits', substr($wav, $fmt + 8, 16));
        if (!is_array($f)) {
            return $wav;
        }
        $rate = (int) $f['rate'];
        $ch = max(1, (int) $f['channels']);
        if ($rate === 16000 && $ch === 1 && (int) $f['bits'] === 16) {
            return $wav;
        }
        if ((int) $f['bits'] !== 16 || (int) $f['format'] !== 1 || $rate <= 0) {
            return $wav;
        }
        $sizeUnpacked = unpack('V', substr($wav, $data + 4, 4));
        $size = is_array($sizeUnpacked) ? (int) ($sizeUnpacked[1] ?? 0) : 0;
        if ($size <= 0) {
            return $wav;
        }
        $pcm = substr($wav, $data + 8, $size);
        $pcm = substr($pcm, 0, intdiv(strlen($pcm), 2) * 2);
        if ($pcm === '') {
            return $wav;
        }
        $unpacked = unpack('v*', $pcm);
        if (!is_array($unpacked) || $unpacked === []) {
            return $wav;
        }
        $samples = [];
        foreach ($unpacked as $v) {
            $samples[] = $v >= 32768 ? $v - 65536 : $v;
        }
        if ($ch > 1) {
            $mono = [];
            for ($i = 0; $i + $ch <= count($samples); $i += $ch) {
                $sum = 0;
                for ($c = 0; $c < $ch; $c++) {
                    $sum += $samples[$i + $c];
                }
                $mono[] = (int) round($sum / $ch);
            }
            $samples = $mono;
        }
        $n = count($samples);
        if ($n === 0) {
            return $wav;
        }
        $outN = max(1, (int) round($n * 16000 / $rate));
        $body = '';
        for ($i = 0; $i < $outN; $i++) {
            $t = $i * $rate / 16000;
            $i0 = min($n - 1, (int) floor($t));
            $a = $samples[$i0];
            $b = $samples[$i0 + 1] ?? $a;
            $v = (int) round($a + ($b - $a) * ($t - $i0));
            $body .= pack('v', max(-32768, min(32767, $v)) & 0xFFFF);
        }
        $len = strlen($body);
        return 'RIFF' . pack('V', 36 + $len) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', $len) . $body;
    }

    /**
     * Voices the provider supports for an account's Realtime model (for the account form's refresh button).
     * Only Qwen has a remote list: its Realtime API reports the supported voices when the session asks for
     * one it does not know, so this opens a short WebSocket session, sends that request and reads the list.
     * @return list<string>
     */
    public static function realtimeVoices(string $id, array $post = [], bool $isNew = false): array
    {
        $type = AiAccountStore::typeOf($id);
        if ($type !== 'qwen') {
            throw new CloudAiException(t('ai_tts.err_voice'));
        }
        $cfg = $isNew ? [] : AiAccountStore::config($id);
        $allowPrivate = AiProviderManifest::privateOk($type);
        $base = trim((string) ($post['base_url'] ?? ''));
        if ($base === '') {
            $base = (string) ($cfg['base_url'] ?? '');
        }
        if ($base === '') {
            $base = AiProviderManifest::llmBase($type);
        }
        $base = AiEndpointGuard::validBaseUrl($base, $allowPrivate) ?? throw new CloudAiException(t('ai_cloud.err_base_url'));
        $key = trim((string) ($post['api_key'] ?? ''));
        if ($key === '') {
            $key = (string) ($cfg['api_key'] ?? '');
        }
        if ($key === '') {
            throw new CloudAiException(t('ai_tts.not_configured'));
        }
        if (preg_match('/[\\r\\n\\0]/', $key) === 1) {
            throw new CloudAiException(t('ai_tts.not_configured'));
        }
        $model = trim((string) ($post['realtime_model'] ?? ''));
        if ($model === '') {
            $model = trim((string) ($cfg['realtime_model'] ?? ''));
        }
        if ($model === '') {
            $model = (string) (AiProviderManifest::realtimeModels()[$type] ?? '');
        }
        if ($model === '' || !preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $model)) {
            throw new CloudAiException(t('ai_cloud.err_model'));
        }
        $host = (string) (parse_url($base, PHP_URL_HOST) ?: '');
        if ($host === '') {
            throw new CloudAiException(t('ai_cloud.err_base_url'));
        }
        return self::qwenRealtimeVoices($host, (int) (parse_url($base, PHP_URL_PORT) ?: 443), $key, $model, $allowPrivate);
    }

    /**
     * Voices for the account's TTS model: the provider's cloned/designed voices plus the model's built-in
     * system voices (Qwen3-TTS has no system-voice list API, so its documented voices come from the manifest).
     * @return list<string>
     */
    public static function ttsVoices(string $id, array $post = [], bool $isNew = false): array
    {
        $type = AiAccountStore::typeOf($id);
        if ($type !== 'qwen') {
            throw new CloudAiException(t('ai_tts.err_voice'));
        }
        $cfg = $isNew ? [] : AiAccountStore::config($id);
        $allowPrivate = AiProviderManifest::privateOk($type);
        $base = trim((string) ($post['base_url'] ?? ''));
        if ($base === '') {
            $base = (string) ($cfg['base_url'] ?? '');
        }
        if ($base === '') {
            $base = AiProviderManifest::llmBase($type);
        }
        $base = AiEndpointGuard::validBaseUrl($base, $allowPrivate) ?? throw new CloudAiException(t('ai_cloud.err_base_url'));
        $key = trim((string) ($post['api_key'] ?? ''));
        if ($key === '') {
            $key = (string) ($cfg['api_key'] ?? '');
        }
        if ($key === '') {
            throw new CloudAiException(t('ai_tts.not_configured'));
        }
        $model = trim((string) ($post['tts_model'] ?? ''));
        if ($model === '') {
            $model = trim((string) ($cfg['tts_model'] ?? ''));
        }
        if ($model === '') {
            $model = AiProviderManifest::ttsModel($type);
        }
        if ($model === '' || !preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $model)) {
            throw new CloudAiException(t('ai_cloud.err_model'));
        }
        $voices = [];
        $host = (string) (parse_url($base, PHP_URL_HOST) ?: '');
        if ($host !== '') {
            try {
                $url = 'https://' . $host . '/api/v1/services/audio/tts/customization';
                $resolve = AiEndpointGuard::validatedResolve($url, $allowPrivate);
                $payload = json_encode(['model' => 'voice-enrollment',
                    'input' => ['action' => 'list_voice', 'page_size' => 100, 'page_index' => 0]], JSON_UNESCAPED_UNICODE);
                $r = TtsHttp::request('POST', $url, ['Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $key], (string) $payload, 20, $resolve);
                if ($r['status'] < 400) {
                    $d = json_decode($r['body'], true);
                    $out = is_array($d) && is_array($d['output'] ?? null) ? $d['output'] : [];
                    $list = is_array($out['voice_list'] ?? null) ? $out['voice_list'] : [];
                    foreach ($list as $v) {
                        $vid = is_array($v) ? (string) ($v['voice_id'] ?? '') : '';
                        if ($vid !== '' && preg_match('/^[A-Za-z0-9_.:\/ -]{1,80}$/D', $vid) === 1 && !in_array($vid, $voices, true)) {
                            $voices[] = $vid;
                        }
                    }
                }
            } catch (Throwable) {
                // custom voices are optional; the model's system voices follow
            }
        }
        if ($model === AiProviderManifest::ttsModel($type) || str_starts_with($model, 'qwen3-tts')) {
            foreach (AiProviderManifest::ttsVoices($type) as $v) {
                if (!in_array($v, $voices, true)) {
                    $voices[] = $v;
                }
            }
        }
        if ($voices === []) {
            throw new CloudAiException(t('ai_tts.err_generic'));
        }
        return $voices;
    }

    /** @return list<string> */
    private static function qwenRealtimeVoices(string $host, int $port, string $apiKey, string $model, bool $allowPrivate): array
    {
        $fail = static fn (string $why = ''): CloudAiException =>
            new CloudAiException($why !== '' ? $why : t('ai_tts.err_generic'));
        $target = 'https://' . (str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host)
            . ($port !== 443 ? ':' . $port : '');
        try {
            $resolve = AiEndpointGuard::validatedResolve($target, $allowPrivate);
        } catch (CloudAiException $e) {
            throw $fail($e->getMessage());
        }
        $ips = [];
        $bareHost = trim($host, '[]');
        if (filter_var($bareHost, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $bareHost;       // IP-literal host: validatedResolve() returns no addresses to pin
        }
        foreach ($resolve as $line) {
            $parts = explode(':', $line, 3);
            if (!isset($parts[2])) {
                continue;
            }
            foreach (explode(',', $parts[2]) as $ip) {
                $ip = trim($ip, '[]');
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
        }
        $ip = '';
        foreach ($ips as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $candidate;
                break;
            }
        }
        if ($ip === '' && $ips !== []) {
            $ip = $ips[0];
        }
        $remote = (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
        $ctx = stream_context_create(['ssl' => [
            'peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        $timeout = 10;
        $sock = @stream_socket_client('ssl://' . $remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw $fail();
        }
        stream_set_timeout($sock, $timeout);
        $deadline = microtime(true) + 10.0;
        try {
            $path = '/api-ws/v1/realtime?' . http_build_query(['model' => $model]);
            $hostHeader = $host . ($port !== 443 ? ':' . $port : '');
            $wsKey = base64_encode(random_bytes(16));
            $request = 'GET ' . $path . " HTTP/1.1\r\n"
                . 'Host: ' . $hostHeader . "\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . 'Sec-WebSocket-Key: ' . $wsKey . "\r\n"
                . "Sec-WebSocket-Version: 13\r\n"
                . 'Authorization: Bearer ' . $apiKey . "\r\n"
                . "OpenAI-Beta: realtime=v1\r\n\r\n";
            fwrite($sock, $request);
            $header = '';
            while (!str_contains($header, "\r\n\r\n")) {
                if (microtime(true) > $deadline) {
                    throw $fail();
                }
                $chunk = fread($sock, 2048);
                if ($chunk === '' || $chunk === false) {
                    throw $fail();
                }
                $header .= $chunk;
                if (strlen($header) > 16384) {
                    throw $fail();
                }
            }
            [$head, $rest] = explode("\r\n\r\n", $header, 2);
            $status = (string) strtok($head, "\r\n");
            if (!str_contains($status, ' 101 ')) {
                throw $fail();
            }
            $probe = json_encode([
                'type' => 'session.update',
                'session' => [
                    'instructions' => 'voice list probe',
                    'modalities' => ['audio', 'text'],
                    'voice' => '__aipbx_invalid_voice__',
                    'input_audio_format' => 'pcm16',
                    'output_audio_format' => 'pcm16',
                    'turn_detection' => ['type' => 'server_vad'],
                ],
            ], JSON_UNESCAPED_UNICODE);
            fwrite($sock, self::wsClientText((string) $probe));
            $buffer = $rest;
            $read = static function (int $n) use ($sock, &$buffer, $deadline): string {
                while (strlen($buffer) < $n) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('read deadline exceeded');
                    }
                    $chunk = fread($sock, max(2048, $n - strlen($buffer)));
                    if ($chunk === '' || $chunk === false) {
                        throw new RuntimeException('socket closed');
                    }
                    $buffer .= $chunk;
                }
                $out = substr($buffer, 0, $n);
                $buffer = substr($buffer, $n);
                return $out;
            };
            $providerMessage = '';
            for ($i = 0; $i < 8; $i++) {
                try {
                    $h = $read(2);
                } catch (RuntimeException) {
                    break;
                }
                $opcode = ord($h[0]) & 0x0F;
                $len = ord($h[1]) & 0x7F;
                try {
                    if ($len === 126) {
                        $u = unpack('n', $read(2));
                        $len = is_array($u) ? (int) ($u[1] ?? 0) : 0;
                    } elseif ($len === 127) {
                        $u = unpack('J', $read(8));
                        $len = is_array($u) ? (int) ($u[1] ?? 0) : 0;
                    }
                    if ($len > 131072) {
                        break;
                    }
                    $body = $len > 0 ? $read($len) : '';
                } catch (RuntimeException) {
                    break;
                }
                if ($opcode === 0x8) {
                    break;
                }
                if ($opcode !== 0x1) {
                    continue;
                }
                $event = json_decode($body, true);
                if (!is_array($event)) {
                    continue;
                }
                $err = $event['error'] ?? null;
                $message = is_array($err) && is_string($err['message'] ?? null)
                    ? $err['message']
                    : (is_string($event['message'] ?? null) ? $event['message'] : '');
                if ($message !== '') {
                    $providerMessage = mb_substr($message, 0, 300);
                }
                if (preg_match('/Supported voices:\s*(.+)$/s', $message, $m) === 1) {
                    $voices = [];
                    foreach (explode(',', rtrim($m[1], ". \n\r\t")) as $voice) {
                        $voice = trim($voice);
                        if ($voice !== '' && preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', $voice) === 1 && !in_array($voice, $voices, true)) {
                            $voices[] = $voice;
                        }
                    }
                    if ($voices !== []) {
                        return $voices;
                    }
                }
            }
            throw $fail($providerMessage !== '' ? $providerMessage : '');
        } finally {
            @fwrite($sock, self::wsClientFrame(0x8, ''));
            fclose($sock);
        }
    }

    private static function wsClientText(string $payload): string
    {
        return self::wsClientFrame(0x1, $payload);
    }

    private static function wsClientFrame(int $opcode, string $payload): string
    {
        $len = strlen($payload);
        $head = chr(0x80 | ($opcode & 0x0F));
        if ($len <= 125) {
            $head .= chr(0x80 | $len);
        } elseif ($len <= 65535) {
            $head .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $len);
        }
        $mask = random_bytes(4);
        $out = $head . $mask;
        for ($i = 0; $i < $len; $i++) {
            $out .= $payload[$i] ^ $mask[$i % 4];
        }
        return $out;
    }
}
