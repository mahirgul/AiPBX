<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/secret_box.php';
require_once dirname(__DIR__, 2) . '/src/services/tts/TtsProviders.php';
require_once dirname(__DIR__, 2) . '/src/services/tts/OpenAiCompatTts.php';
require_once dirname(__DIR__, 2) . '/src/services/tts/QwenTts.php';

/**
 * Cloud TTS clients: the requests they build and how they read answers.
 * No network: TtsHttp::$transport records requests and returns canned
 * answers shaped like each provider's documented responses.
 */
final class TtsProvidersTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: array, body: ?string}> */
    private array $sent = [];

    protected function tearDown(): void
    {
        TtsHttp::$transport = null;
        AiEndpointGuard::$resolver = null;
        SecretBox::useKey(null);
    }

    private function answer(int $status, string $body, string $type = 'application/json'): void
    {
        $this->sent = [];
        TtsHttp::$transport = function ($method, $url, $headers, $reqBody) use ($status, $body, $type) {
            $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $reqBody];
            return ['status' => $status, 'body' => $body, 'type' => $type];
        };
    }

    /** AWS's published SigV4 test vector "get-vanilla". */
    public function testSigV4MatchesAwsTestSuite(): void
    {
        $h = AwsSigV4::sign('GET', 'https://example.amazonaws.com/', [], '', 'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'us-east-1', 'service', gmmktime(12, 36, 0, 8, 30, 2015));
        $this->assertSame('20150830T123600Z', $h['x-amz-date']);
        $this->assertSame('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, SignedHeaders=host;x-amz-date, Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31', $h['Authorization']);
    }

    public function testSecretBox(): void
    {
        SecretBox::useKey(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $enc = SecretBox::encrypt('AIzaSy-secret-1234');
        $this->assertStringStartsWith('sb1:', $enc);
        $this->assertStringNotContainsString('secret', $enc);
        $this->assertSame('AIzaSy-secret-1234', SecretBox::decrypt($enc));
        $this->assertNotSame($enc, SecretBox::encrypt('AIzaSy-secret-1234'), 'random nonce');
        SecretBox::useKey(str_repeat('x', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $this->assertSame('', SecretBox::decrypt($enc), 'another key cannot read it');
        $this->assertSame('••••1234', SecretBox::mask('AIzaSy-secret-1234'));
        $this->assertSame('', SecretBox::decrypt('plain'));
    }

    public function testGoogle(): void
    {
        $g = new GoogleTts(['api_key' => 'KEY1']);
        $this->answer(200, json_encode(['voices' => [['name' => 'tr-TR-Wavenet-A', 'languageCodes' => ['tr-TR'], 'ssmlGender' => 'FEMALE']]]));
        $this->assertSame([['id' => 'tr-TR-Wavenet-A', 'name' => 'tr-TR-Wavenet-A', 'language' => 'tr-TR', 'gender' => 'female']], $g->voices('tr-TR'));
        $this->assertStringContainsString('/v1/voices?languageCode=tr-TR', $this->sent[0]['url']);
        $this->assertStringNotContainsString('KEY1', $this->sent[0]['url']);
        $this->assertSame('KEY1', $this->sent[0]['headers']['X-Goog-Api-Key'] ?? null);

        $this->answer(200, json_encode(['audioContent' => base64_encode('MP3DATA')]));
        $this->assertSame('MP3DATA', $g->synthesize('Merhaba dünya', 'tr-TR-Wavenet-A', 'tr-TR', 1.1));
        $req = json_decode($this->sent[0]['body'], true);
        $this->assertSame(['text' => 'Merhaba dünya'], $req['input']);
        $this->assertSame('MP3', $req['audioConfig']['audioEncoding']);
        $this->assertSame(1.1, $req['audioConfig']['speakingRate']);

        $this->answer(403, json_encode(['error' => ['message' => 'API key not valid.']]));
        try {
            $g->voices();
            $this->fail('expected an error');
        } catch (TtsException $e) {
            $this->assertSame('Google 403: API key not valid.', $e->getMessage(), 'the provider\'s own message reaches the user');
        }
    }

    public function testPolly(): void
    {
        $p = new PollyTts(['access_key' => 'AKID', 'secret_key' => 'SECRET', 'region' => 'eu-central-1']);
        $this->answer(200, json_encode(['Voices' => [['Id' => 'Filiz', 'Name' => 'Filiz', 'LanguageCode' => 'tr-TR', 'Gender' => 'Female', 'SupportedEngines' => ['standard']], ['Id' => 'Burcu', 'Name' => 'Burcu', 'LanguageCode' => 'tr-TR', 'Gender' => 'Female', 'SupportedEngines' => ['neural']]]]));
        $this->assertSame(['Filiz|standard', 'Burcu|neural'], array_column($p->voices('tr-TR'), 'id'));
        $req = $this->sent[0];
        $this->assertStringStartsWith('https://polly.eu-central-1.amazonaws.com/v1/voices?', $req['url']);
        $this->assertStringContainsString('Credential=AKID/', $req['headers']['Authorization']);
        $this->assertStringContainsString('/eu-central-1/polly/aws4_request', $req['headers']['Authorization']);

        $this->answer(200, 'ID3audio', 'audio/mpeg');
        $this->assertSame('ID3audio', $p->synthesize('A & B <c>', 'Burcu|neural', 'tr-TR', 0.9));
        $body = json_decode($this->sent[0]['body'], true);
        $this->assertSame(['neural', 'Burcu', 'mp3', 'ssml'], [$body['Engine'], $body['VoiceId'], $body['OutputFormat'], $body['TextType']]);
        $this->assertSame('<speak><prosody rate="90%">A &amp; B &lt;c&gt;</prosody></speak>', $body['Text'], 'text is escaped inside SSML');

        $this->expectException(TtsException::class);
        (new PollyTts(['access_key' => 'a', 'secret_key' => 'b', 'region' => 'evil.com/x']))->voices();
    }

    public function testAzure(): void
    {
        $a = new AzureTts(['api_key' => 'SK', 'region' => 'westeurope']);
        $this->answer(200, json_encode([['ShortName' => 'tr-TR-EmelNeural', 'LocalName' => 'Emel', 'Locale' => 'tr-TR', 'Gender' => 'Female'], ['ShortName' => 'en-US-JennyNeural', 'LocalName' => 'Jenny', 'Locale' => 'en-US', 'Gender' => 'Female']]));
        $this->assertSame(['tr-TR-EmelNeural'], array_column($a->voices('tr-TR'), 'id'));
        $this->assertSame('SK', $this->sent[0]['headers']['Ocp-Apim-Subscription-Key']);

        $this->answer(200, 'audio', 'audio/mpeg');
        $a->synthesize('Merhaba', 'tr-TR-EmelNeural', 'tr-TR', 1.25);
        $this->assertSame('https://westeurope.tts.speech.microsoft.com/cognitiveservices/v1', $this->sent[0]['url']);
        $this->assertStringContainsString("<voice name='tr-TR-EmelNeural'><prosody rate='+25%'>Merhaba</prosody>", $this->sent[0]['body']);
        $this->assertStringContainsString('mp3', $this->sent[0]['headers']['X-Microsoft-OutputFormat']);
    }

    public function testElevenLabsAndOpenAi(): void
    {
        $e = new ElevenLabsTts(['api_key' => 'XI']);
        $this->answer(200, 'mp3', 'audio/mpeg');
        $e->synthesize('Merhaba', 'abcdefgh12345678', 'tr-TR', 1.0);
        $this->assertStringContainsString('/v1/text-to-speech/abcdefgh12345678?output_format=mp3', $this->sent[0]['url']);
        $this->assertSame('eleven_multilingual_v2', json_decode($this->sent[0]['body'], true)['model_id']);

        $o = new OpenAiTts(['api_key' => 'sk-1']);
        $this->assertContains('nova', array_column($o->voices(), 'id'));
        $this->answer(200, 'mp3', 'audio/mpeg');
        $o->synthesize('Merhaba', 'nova', 'tr-TR', 1.0);
        $this->assertSame('Bearer sk-1', $this->sent[0]['headers']['Authorization']);
        $this->answer(401, json_encode(['error' => ['message' => 'Incorrect API key provided']]));
        $this->expectExceptionMessage('OpenAI 401: Incorrect API key provided');
        $o->synthesize('Merhaba', 'nova', 'tr-TR', 1.0);
    }

    public function testConfiguredNeedsRequiredFields(): void
    {
        $this->assertFalse((new PollyTts(['access_key' => 'a', 'region' => 'eu-central-1']))->configured());
        $this->assertTrue((new PollyTts(['access_key' => 'a', 'secret_key' => 'b', 'region' => 'eu-central-1']))->configured());
        $this->assertTrue((new OpenAiTts(['api_key' => 'k']))->configured(), 'model is optional');
    }

    /** Service account: a signed JWT is exchanged for a token, then used as Bearer. */
    public function testGoogleServiceAccount(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $pub = openssl_pkey_get_details($key)['key'];
        $json = GoogleTts::validateServiceAccount(json_encode(['type' => 'service_account', 'project_id' => 'p', 'private_key_id' => 'kid1',
            'private_key' => $pem, 'client_email' => 'tts@p.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token', 'client_id' => 'drop-me']));
        $this->assertStringNotContainsString('drop-me', $json, 'only the fields needed are kept');

        $sent = [];
        TtsHttp::$transport = function ($method, $url, $headers, $body) use (&$sent) {
            $sent[] = compact('method', 'url', 'headers', 'body');
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['access_token' => 'ya29.TOKEN', 'expires_in' => 3599])];
            }
            return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['audioContent' => base64_encode('MP3')])];
        };
        $g = new GoogleTts(['service_account' => $json]);
        $this->assertTrue($g->configured());
        $this->assertSame('MP3', $g->synthesize('Merhaba', 'tr-TR-Wavenet-A', 'tr-TR', 1.0));
        $this->assertSame('MP3', $g->synthesize('Tekrar', 'tr-TR-Wavenet-A', 'tr-TR', 1.0));
        $this->assertCount(3, $sent, 'one token for both requests');

        parse_str($sent[0]['body'], $form);
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        [$h, $c, $sig] = explode('.', $form['assertion']);
        $d = fn($x) => base64_decode(strtr($x, '-_', '+/'));
        $this->assertSame(1, openssl_verify("{$h}.{$c}", $d($sig), $pub, OPENSSL_ALGO_SHA256), 'RS256 signature verifies with the public key');
        $claims = json_decode($d($c), true);
        $this->assertSame(['tts@p.iam.gserviceaccount.com', 'https://oauth2.googleapis.com/token'], [$claims['iss'], $claims['aud']]);
        $this->assertSame('Bearer ya29.TOKEN', $sent[1]['headers']['Authorization']);
        $this->assertStringNotContainsString('key=', $sent[1]['url']);

        $this->expectException(TtsException::class);
        GoogleTts::validateServiceAccount('{"type":"authorized_user"}');
    }

    public function testElevenLabsGenerateMusic(): void
    {
        $e = new ElevenLabsTts(['api_key' => 'XI-MUSIC']);
        $this->answer(200, 'ID3MUSIC', 'audio/mpeg');
        $bytes = $e->generateMusic('Calm acoustic hold music', 45000, true, 'music_v1');
        $this->assertSame('ID3MUSIC', $bytes);
        $this->assertSame('POST', $this->sent[0]['method']);
        $this->assertSame('https://api.elevenlabs.io/v1/music?output_format=mp3_44100_128', $this->sent[0]['url']);
        $this->assertSame('XI-MUSIC', $this->sent[0]['headers']['xi-api-key']);
        $payload = json_decode((string) $this->sent[0]['body'], true);
        $this->assertSame([
            'prompt' => 'Calm acoustic hold music',
            'music_length_ms' => 45000,
            'model_id' => 'music_v1',
            'force_instrumental' => true,
        ], $payload);

        // Duration bounds are clamped between MUSIC_MIN_MS and MUSIC_MAX_MS.
        $this->answer(200, 'ID3SHORT', 'audio/mpeg');
        $e->generateMusic('Short loop', 1000, false, 'music_v2_5');
        $shortPayload = json_decode((string) $this->sent[0]['body'], true);
        $this->assertSame(ElevenLabsTts::MUSIC_MIN_MS, $shortPayload['music_length_ms']);
        $this->assertFalse($shortPayload['force_instrumental']);

        $this->answer(200, 'ID3LONG', 'audio/mpeg');
        $e->generateMusic('Long loop', 999999, true, 'music_v2');
        $this->assertSame(ElevenLabsTts::MUSIC_MAX_MS, json_decode((string) $this->sent[0]['body'], true)['music_length_ms']);

        // Provider API error propagates cleanly.
        $this->answer(403, json_encode(['detail' => ['message' => 'Music tier required']]));
        try {
            $e->generateMusic('Jazz', 30000);
            $this->fail('expected TtsException');
        } catch (TtsException $ex) {
            $this->assertSame('ElevenLabs Music 403: Music tier required', $ex->getMessage());
        }

        // Empty prompt and unknown model are rejected locally before network call.
        try {
            $e->generateMusic('   ');
            $this->fail('expected empty prompt exception');
        } catch (TtsException $ex) {
            $this->assertStringContainsString('empty prompt', $ex->getMessage());
        }

        $this->expectException(TtsException::class);
        $e->generateMusic('Valid prompt', 30000, true, 'music_invalid');
    }

    public function testOpenAiCompatCustomEndpointModelVoiceAndKeylessLan(): void
    {
        // Public HTTPS endpoint with custom model, custom voice, and Bearer key
        AiEndpointGuard::$resolver = static fn(string $host): array => ['93.184.216.34'];
        $c = new OpenAiCompatTts([
            'base_url' => 'https://tts.example.com/v1/',
            'tts_model' => 'qwen3-tts-flash',
            'tts_voice' => 'Cherry',
            'api_key' => 'sk-compat-123',
        ]);
        $this->assertTrue($c->configured());
        $voices = $c->voices();
        $this->assertSame('Cherry', $voices[0]['id']);
        $this->assertSame('Cherry', $voices[0]['name']);
        $this->assertSame('*', $voices[0]['language']);
        $this->assertContains('alloy', array_column($voices, 'id'));

        $this->answer(200, 'ID3COMPAT', 'audio/mpeg');
        $bytes = $c->synthesize('Hello custom gateway', 'Cherry', '*', 1.15);
        $this->assertSame('ID3COMPAT', $bytes);
        $this->assertSame('POST', $this->sent[0]['method']);
        $this->assertSame('https://tts.example.com/v1/audio/speech', $this->sent[0]['url']);
        $this->assertSame('Bearer sk-compat-123', $this->sent[0]['headers']['Authorization'] ?? null);
        $payload = json_decode((string) $this->sent[0]['body'], true);
        $this->assertSame([
            'model' => 'qwen3-tts-flash',
            'input' => 'Hello custom gateway',
            'voice' => 'Cherry',
            'response_format' => 'mp3',
            'speed' => 1.15,
        ], $payload);

        // Keyless LAN endpoint (Kokoro-FastAPI / OpenedAI Speech / Speaches) omits Authorization header
        $lan = new OpenAiCompatTts([
            'base_url' => 'http://10.0.0.5:8880/v1',
            'tts_model' => 'kokoro',
            'tts_voice' => 'af_heart',
        ]);
        $this->assertTrue($lan->configured());
        $this->answer(200, 'ID3LAN', 'audio/mpeg');
        $this->assertSame('ID3LAN', $lan->synthesize('Local TTS', 'af_heart', '*', 1.0));
        $this->assertSame('http://10.0.0.5:8880/v1/audio/speech', $this->sent[0]['url']);
        $this->assertArrayNotHasKey('Authorization', $this->sent[0]['headers']);

        // SSRF & cleartext public URLs are rejected
        $this->assertFalse((new OpenAiCompatTts(['base_url' => 'http://169.254.169.254/latest/meta-data']))->configured());
        $this->assertFalse((new OpenAiCompatTts(['base_url' => 'http://tts.example.com/v1']))->configured());
        try {
            (new OpenAiCompatTts(['base_url' => 'http://169.254.169.254/v1']))->synthesize('hi', 'alloy', '*', 1.0);
            $this->fail('IMDS endpoint must be rejected');
        } catch (TtsException) {
            $this->addToAssertionCount(1);
        }

        // Invalid model / voice with whitespace rejected before network call
        try {
            $lan->synthesize('hi', "bad voice\r\n", '*', 1.0);
            $this->fail('voice with whitespace must be rejected');
        } catch (TtsException $e) {
            $this->assertStringContainsString('invalid voice', $e->getMessage());
        }
        try {
            (new OpenAiCompatTts(['base_url' => 'http://10.0.0.5:8880/v1', 'tts_model' => 'bad model!']))->synthesize('hi', 'alloy', '*', 1.0);
            $this->fail('invalid model must be rejected');
        } catch (TtsException $e) {
            $this->assertStringContainsString('invalid model', $e->getMessage());
        }
    }

    public function testQwenNativeTtsVoicesAndSynthesis(): void
    {
        AiEndpointGuard::$resolver = static fn(string $host): array => ['93.184.216.34'];
        $c = new QwenTts([
            'base_url' => 'https://ws-test.cn-beijing.maas.aliyuncs.com/compatible-mode/v1',
            'tts_model' => 'qwen3-tts-flash',
            'tts_voice' => 'Eldric Sage',
            'api_key' => 'sk-qwen-123',
        ]);
        $this->assertTrue($c->configured());
        $voices = array_column($c->voices(), 'id');
        $this->assertSame('Eldric Sage', $voices[0]);
        $this->assertContains('Cherry', $voices);
        $this->assertContains('Kiki', $voices);

        $this->sent = [];
        TtsHttp::$transport = function ($method, $url, $headers, $reqBody) {
            $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $reqBody];
            if ($method === 'POST') {
                return ['status' => 200, 'type' => 'application/json',
                    'body' => json_encode(['output' => ['audio' => ['url' => 'http://oss.example.com/out.mp3?sig=1']]])];
            }
            return ['status' => 200, 'type' => 'audio/mpeg', 'body' => 'ID3QWEN'];
        };
        $this->assertSame('ID3QWEN', $c->synthesize('Hello', 'Eldric Sage', 'zh', 1.0));
        $this->assertSame('POST', $this->sent[0]['method']);
        $this->assertSame('https://ws-test.cn-beijing.maas.aliyuncs.com/api/v1/services/aigc/multimodal-generation/generation', $this->sent[0]['url']);
        $this->assertSame('Bearer sk-qwen-123', $this->sent[0]['headers']['Authorization'] ?? null);
        $this->assertSame(
            ['model' => 'qwen3-tts-flash', 'input' => ['text' => 'Hello', 'voice' => 'Eldric Sage'], 'parameters' => ['response_format' => 'mp3']],
            json_decode((string) $this->sent[0]['body'], true)
        );
        $this->assertSame('GET', $this->sent[1]['method']);
        $this->assertSame('https://oss.example.com/out.mp3?sig=1', $this->sent[1]['url']);

        try {
            $c->synthesize('hi', "bad\r\n", 'zh', 1.0);
            $this->fail('voice with newline must be rejected');
        } catch (TtsException $e) {
            $this->assertStringContainsString('invalid voice', $e->getMessage());
        }
    }
}
