<?php
/**
 * OpenAI-compatible text-to-speech client (Layer 2: sits above TtsProviders L0 and AiEndpointGuard L1).
 *
 * Talks to any gateway implementing POST <base_url>/audio/speech (vLLM, Kokoro-FastAPI,
 * OpenedAI Speech, Speaches, OneAPI, LiteLLM, Alibaba/SiliconFlow/DashScope gateways, etc.)
 * using the account settings configured under AI → Cloud AI (`ai_tts.<account>.*`).
 */

require_once __DIR__ . '/TtsProviders.php';
require_once dirname(__DIR__) . '/ai/AiEndpointGuard.php';

final class OpenAiCompatTts extends TtsProvider
{
    private const MODEL_RE = '#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D';
    private const VOICE_RE = '/^[^\s\r\n]{1,120}$/uD';

    public static function id(): string { return 'openai_compat'; }
    public static function title(): string { return 'OpenAI-compatible TTS'; }
    public static function maxChars(): int { return 4000; }

    public static function fields(): array
    {
        return [
            ['key' => 'base_url', 'label' => 'Base URL (…/v1)', 'secret' => false],
            ['key' => 'tts_model', 'label' => 'TTS Model', 'secret' => false, 'optional' => true, 'default' => 'tts-1'],
            ['key' => 'tts_voice', 'label' => 'TTS Voice', 'secret' => false, 'optional' => true, 'default' => 'alloy'],
            ['key' => 'api_key', 'label' => 'API key', 'secret' => true, 'optional' => true],
        ];
    }

    public function configured(): bool
    {
        return AiEndpointGuard::validBaseUrl($this->cfg('base_url'), true, true) !== null;
    }

    public function voices(string $language = ''): array
    {
        // Put the account's configured tts_voice first so custom gateway voices are selected immediately,
        // followed by the standard OpenAI preset voice names (deduplicated).
        $configuredVoice = $this->cfg('tts_voice', 'alloy');
        $seen = [];
        $out = [];
        if ($configuredVoice !== '' && preg_match(self::VOICE_RE, $configuredVoice) === 1) {
            $seen[$configuredVoice] = true;
            $label = in_array($configuredVoice, OpenAiTts::VOICES, true) ? ucfirst($configuredVoice) : $configuredVoice;
            $out[] = ['id' => $configuredVoice, 'name' => $label, 'language' => '*', 'gender' => ''];
        }
        foreach (OpenAiTts::VOICES as $v) {
            if (!isset($seen[$v])) {
                $seen[$v] = true;
                $out[] = ['id' => $v, 'name' => ucfirst($v), 'language' => '*', 'gender' => ''];
            }
        }
        return $out;
    }

    public function synthesize(string $text, string $voice, string $language, float $speed): string
    {
        $base = AiEndpointGuard::validBaseUrl($this->cfg('base_url'), true, true);
        if ($base === null) {
            throw new TtsException(t('ai_cloud.err_base_url'));
        }
        $voice = trim($voice);
        if ($voice === '' || preg_match(self::VOICE_RE, $voice) !== 1) {
            throw new TtsException('OpenAI-compatible TTS: invalid voice');
        }
        $model = $this->cfg('tts_model', 'tts-1');
        if (preg_match(self::MODEL_RE, $model) !== 1) {
            throw new TtsException('OpenAI-compatible TTS: invalid model');
        }
        try {
            $resolve = AiEndpointGuard::validatedResolve($base, true, true);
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
            'input' => $text,
            'voice' => $voice,
            'response_format' => 'mp3',
            'speed' => max(0.25, min(4.0, $speed)),
        ], JSON_UNESCAPED_UNICODE);
        $r = TtsHttp::request('POST', $base . '/audio/speech', $headers, $body, 60, $resolve);
        return self::audio($r, 'OpenAI-compatible TTS');
    }
}
