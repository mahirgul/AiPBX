<?php
/**
 * Qwen (Alibaba Cloud Model Studio) text-to-speech client (Layer 2: sits above TtsProviders L0 and AiEndpointGuard L1).
 *
 * Speaks the DashScope native multimodal-generation API on the account's endpoint host and downloads the
 * MP3 result it returns: workspace MaaS gateways do not serve the OpenAI-compatible /audio/speech route.
 * Uses the account settings configured under AI → Cloud AI (`ai_tts.<account>.*`).
 */

require_once __DIR__ . '/TtsProviders.php';
require_once dirname(__DIR__) . '/ai/AiEndpointGuard.php';
require_once dirname(__DIR__) . '/ai/AiProviderManifest.php';

final class QwenTts extends TtsProvider
{
    protected const DEFAULT_MODEL = 'qwen3-tts-flash';
    protected const DEFAULT_VOICE = 'Cherry';
    private const MODEL_RE = '#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D';
    private const VOICE_RE = '/^[^\r\n\x00-\x1F]{1,120}$/uD';
    public const VOICES = ['Cherry', 'Serena', 'Ethan', 'Chelsie'];

    public static function id(): string { return 'qwen'; }
    public static function title(): string { return 'Qwen TTS'; }
    public static function maxChars(): int { return 500; }

    public static function fields(): array
    {
        return [
            ['key' => 'base_url', 'label' => 'Endpoint', 'secret' => false, 'optional' => true,
             'default' => AiProviderManifest::llmBase('qwen')],
            ['key' => 'tts_model', 'label' => 'TTS Model', 'secret' => false, 'optional' => true,
             'default' => AiProviderManifest::ttsModel('qwen') ?: self::DEFAULT_MODEL],
            ['key' => 'tts_voice', 'label' => 'TTS Voice', 'secret' => false, 'optional' => true, 'default' => self::DEFAULT_VOICE],
            ['key' => 'api_key', 'label' => 'API key', 'secret' => true, 'optional' => true],
        ];
    }

    protected function baseUrl(): string
    {
        return rtrim($this->cfg('base_url', AiProviderManifest::llmBase('qwen')), '/');
    }

    public function configured(): bool
    {
        return AiEndpointGuard::validBaseUrl($this->baseUrl(), false) !== null;
    }

    public function voices(string $language = ''): array
    {
        // The account's configured voice first (a workspace model may use a custom voice name), then Qwen's presets.
        $configuredVoice = $this->cfg('tts_voice', self::DEFAULT_VOICE);
        $seen = [];
        $out = [];
        if ($configuredVoice !== '' && preg_match(self::VOICE_RE, $configuredVoice) === 1) {
            $seen[$configuredVoice] = true;
            $out[] = ['id' => $configuredVoice, 'name' => $configuredVoice, 'language' => '*', 'gender' => ''];
        }
        $presets = AiProviderManifest::ttsVoices('qwen') ?: self::VOICES;
        foreach ($presets as $v) {
            if (!isset($seen[$v])) {
                $seen[$v] = true;
                $out[] = ['id' => $v, 'name' => $v, 'language' => '*', 'gender' => ''];
            }
        }
        return $out;
    }

    public function synthesize(string $text, string $voice, string $language, float $speed): string
    {
        $base = AiEndpointGuard::validBaseUrl($this->baseUrl(), false);
        if ($base === null) {
            throw new TtsException(t('ai_cloud.err_base_url'));
        }
        if (preg_match('/[\r\n\x00-\x1F]/', $voice) === 1) {
            throw new TtsException('Qwen TTS: invalid voice');
        }
        $voice = trim($voice);
        if ($voice === '' || preg_match(self::VOICE_RE, $voice) !== 1) {
            throw new TtsException('Qwen TTS: invalid voice');
        }
        $model = $this->cfg('tts_model', self::DEFAULT_MODEL);
        if (preg_match(self::MODEL_RE, $model) !== 1) {
            throw new TtsException('Qwen TTS: invalid model');
        }
        $host = (string) parse_url($base, PHP_URL_HOST);
        if ($host === '') {
            throw new TtsException(t('ai_cloud.err_base_url'));
        }
        $url = 'https://' . $host . '/api/v1/services/aigc/multimodal-generation/generation';
        try {
            $resolve = AiEndpointGuard::validatedResolve($url, false);
        } catch (CloudAiException $e) {
            throw new TtsException($e->getMessage(), 0, $e);
        }
        $headers = ['Content-Type' => 'application/json'];
        $key = $this->cfg('api_key');
        if ($key !== '') {
            $headers['Authorization'] = 'Bearer ' . $key;
        }
        $body = json_encode([
            'model' => $model,
            'input' => ['text' => $text, 'voice' => $voice],
            'parameters' => ['response_format' => 'mp3'],
        ], JSON_UNESCAPED_UNICODE);
        $r = TtsHttp::request('POST', $url, $headers, (string) $body, 60, $resolve);
        $d = TtsHttp::json($r, 'Qwen TTS');
        $out = is_array($d['output'] ?? null) ? $d['output'] : [];
        $audio = is_array($out['audio'] ?? null) ? $out['audio'] : null;
        if (!is_array($audio)) {
            throw new TtsException('Qwen TTS: empty audio response');
        }
        $inline = (string) ($audio['data'] ?? '');
        if ($inline !== '') {
            $bytes = base64_decode($inline, true);
            if (!is_string($bytes) || $bytes === '') {
                throw new TtsException('Qwen TTS: invalid audio response');
            }
            return $bytes;
        }
        $audioUrl = (string) ($audio['url'] ?? '');
        if ($audioUrl === '') {
            throw new TtsException('Qwen TTS: empty audio response');
        }
        if (str_starts_with($audioUrl, 'http://')) {
            $audioUrl = 'https://' . substr($audioUrl, 7);     // the signed OSS URL is public; download over TLS
        }
        $audioUrl = AiEndpointGuard::validExternalUrl($audioUrl, false, 1000);
        if ($audioUrl === null) {
            throw new TtsException('Qwen TTS: invalid audio URL');
        }
        try {
            $audioResolve = AiEndpointGuard::validatedResolve($audioUrl, false);
        } catch (CloudAiException $e) {
            throw new TtsException($e->getMessage(), 0, $e);
        }
        $g = TtsHttp::request('GET', $audioUrl, [], null, 60, $audioResolve);
        return self::audio($g, 'Qwen TTS');
    }
}
