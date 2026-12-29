<?php

declare(strict_types=1);

require_once __DIR__ . '/ProxyTrust.php';

/**
 * Declarative `hooks.ai_provider` validator and shared runtime registry.
 *
 * Strictly lower-triangular core leaf (depends only on L0 ProxyTrust):
 * - PluginArchiveInstaller validates ZIP manifests before extraction.
 * - PluginManager writes the enabled plugin provider registry atomically to disk.
 * - AiProviderManifest (L0 AI) and Python ai/aipbx_ai/providers.py read the same
 *   JSON registry file without coupling the AI service to MariaDB or PluginManager.
 */
final class PluginAiProviderRegistry
{
    public const DEFAULT_REGISTRY_PATH = '/var/lib/aipbx/plugin-ai-providers.json';

    /** Provider IDs reserved by built-in core providers (never overridable by plugins). */
    public const BUILTIN_RESERVED_IDS = [
        'azure',
        'claude',
        'deepgram',
        'elevenlabs',
        'google',
        'google_ai',
        'groq',
        'nvidia_local',
        'ollama',
        'openai',
        'openai_compat',
        'polly',
        'qwen',
    ];

    /** Allowed top-level keys inside `hooks.ai_provider` object. */
    private const ALLOWED_TOP_KEYS = ['id', 'title', 'url', 'free', 'caps', 'llm', 'models', 'test'];
    private const ALLOWED_CAPS = ['llm', 'embed'];
    private const ALLOWED_LLM_KEYS = ['endpoint', 'model', 'headers', 'model_list', 'json_mode'];
    private const ALLOWED_MODELS_KEYS = ['llm'];
    private const ALLOWED_TEST_KEYS = ['url', 'auth', 'display_field', 'display_prefix', 'display_decimals'];

    /** Blocked header names / prefixes that plugins may never inject on outbound AI requests. */
    private const FORBIDDEN_HEADER_PREFIXES = [
        'x-forwarded-',
        'x-original-',
        'x-rewrite-',
        'x-real-',
        'x-api-key',
        'x-auth',
        'proxy-',
    ];

    /** @var array{path: string, sig: string, data: array<string, array<string, mixed>>}|null */
    private static ?array $readCache = null;

    public static function resetCache(): void
    {
        self::$readCache = null;
    }

    /** Path to the synced enabled plugin AI provider registry shared with `aipbx-ai`. */
    public static function registryPath(): string
    {
        $envPath = getenv('AIPBX_PLUGIN_AI_PROVIDERS_FILE');
        if (is_string($envPath) && trim($envPath) !== '') {
            return trim($envPath);
        }
        if (getenv('DB_NAME') === 'asterisk_test') {
            return sys_get_temp_dir() . '/aipbx_plugin_ai_providers.json';
        }
        return self::DEFAULT_REGISTRY_PATH;
    }

    /** @return list<string> */
    public static function reservedProviderIds(array $extraBuiltInIds = []): array
    {
        $ids = array_merge(self::BUILTIN_RESERVED_IDS, array_map('strval', $extraBuiltInIds));
        $providersJson = dirname(__DIR__, 3) . '/ai/aipbx_ai/providers.json';
        if (is_file($providersJson) && !is_link($providersJson)) {
            $decoded = json_decode((string) @file_get_contents($providersJson), true);
            if (is_array($decoded) && is_array($decoded['providers'] ?? null)) {
                $ids = array_merge($ids, array_map('strval', array_keys($decoded['providers'])));
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Validate `hooks.ai_provider` inside a plugin manifest.
     *
     * @param array<string, mixed> $manifest
     * @param bool $allowBooleanFlag True only for official bundled core plugins (`ailocal`, `aicloud`).
     * @param list<string> $extraBuiltInIds
     * @return list<string> Validation errors (empty when valid or absent)
     */
    public static function validateManifestHook(array $manifest, bool $allowBooleanFlag = false, array $extraBuiltInIds = []): array
    {
        $hooks = $manifest['hooks'] ?? null;
        if (!is_array($hooks) || !array_key_exists('ai_provider', $hooks)) {
            return [];
        }
        $raw = $hooks['ai_provider'];
        if ($raw === true) {
            return $allowBooleanFlag ? [] : ['hooks.ai_provider boolean flag is reserved for official bundled plugins; community plugins must provide a declarative provider object.'];
        }
        if (!is_array($raw) || array_is_list($raw)) {
            return ['hooks.ai_provider must be a JSON object describing the cloud LLM provider.'];
        }
        $errors = [];
        self::parseAndValidate($raw, self::reservedProviderIds($extraBuiltInIds), $errors);
        return $errors;
    }

    /**
     * Validate and normalize a declarative `hooks.ai_provider` object.
     *
     * @param array<string, mixed> $raw
     * @param list<string> $reservedIds
     * @return array<string, mixed>|null Normalized entry or null on validation error
     */
    public static function normalizeProvider(array $raw, array $reservedIds = []): ?array
    {
        $errors = [];
        $reserved = $reservedIds !== [] ? $reservedIds : self::reservedProviderIds();
        $norm = self::parseAndValidate($raw, $reserved, $errors);
        return $errors === [] ? $norm : null;
    }

    /**
     * Atomically write the enabled plugin providers registry JSON (mode 0644, readable by `aipbx-ai`).
     *
     * @param array<string, array<string, mixed>> $providers provider id => normalized entry
     */
    public static function writeRegistry(array $providers, ?string $path = null): void
    {
        $target = $path ?? self::registryPath();
        $dir = dirname($target);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        if (is_link($target)) {
            @unlink($target);
        }

        ksort($providers);
        $payload = [
            'version'   => 1,
            'providers' => $providers === [] ? new \stdClass() : $providers,
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return;
        }

        $tmp = $dir . '/.plugin-ai-providers.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            @unlink($tmp);
            return;
        }
        @chmod($tmp, 0644);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($tmp, 'www-data');
            @chgrp($tmp, 'www-data');
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            return;
        }
        self::resetCache();
    }

    /**
     * Read and re-validate enabled plugin AI providers from the shared registry file.
     * Uses stat-based caching so long-running PHP workers pick up changes immediately.
     *
     * @param list<string> $builtInIds Built-in provider keys that must never be shadowed
     * @return array<string, array<string, mixed>> provider id => normalized entry
     */
    public static function readRegistry(array $builtInIds = [], ?string $path = null): array
    {
        $target = $path ?? self::registryPath();
        clearstatcache(true, $target);
        if (!is_file($target) || is_link($target) || !is_readable($target)) {
            self::$readCache = ['path' => $target, 'sig' => 'missing', 'data' => []];
            return [];
        }
        $mtime = @filemtime($target);
        $size = @filesize($target);
        $sig = ($mtime === false ? '0' : (string) $mtime) . ':' . ($size === false ? '0' : (string) $size);
        if (self::$readCache !== null && self::$readCache['path'] === $target && self::$readCache['sig'] === $sig) {
            return self::$readCache['data'];
        }
        if ($size === false || $size > 262144) {
            return [];
        }

        $raw = @file_get_contents($target);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !is_array($decoded['providers'] ?? null)) {
            self::$readCache = ['path' => $target, 'sig' => $sig, 'data' => []];
            return [];
        }

        $reserved = array_values(array_unique(array_merge(self::BUILTIN_RESERVED_IDS, $builtInIds)));
        $valid = [];
        foreach ($decoded['providers'] as $id => $entry) {
            if (!is_string($id) || !is_array($entry)) {
                continue;
            }
            $candidate = $entry + ['id' => $id];
            $norm = self::normalizeProvider($candidate, $reserved);
            if ($norm !== null && $norm['id'] === $id) {
                $valid[$id] = $norm;
            }
        }
        self::$readCache = ['path' => $target, 'sig' => $sig, 'data' => $valid];
        return $valid;
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string> $reservedIds
     * @param list<string> $errors
     * @return array<string, mixed>|null
     */
    private static function parseAndValidate(array $raw, array $reservedIds, array &$errors): ?array
    {
        foreach (array_keys($raw) as $k) {
            if (!in_array((string) $k, self::ALLOWED_TOP_KEYS, true)) {
                $errors[] = "hooks.ai_provider: unknown key '{$k}'";
            }
        }

        $id = $raw['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z][a-z_]{1,17}$/D', $id) !== 1) {
            $errors[] = "hooks.ai_provider.id must match ^[a-z][a-z_]{1,17}$";
            $id = '';
        } elseif (in_array($id, $reservedIds, true)) {
            $errors[] = "hooks.ai_provider.id '{$id}' collides with a built-in core provider";
        }

        $title = $raw['title'] ?? null;
        if (!is_string($title)) {
            $errors[] = 'hooks.ai_provider.title must be a non-empty string (1-60 chars)';
            $title = '';
        } else {
            $title = trim($title);
            if ($title === '' || mb_strlen($title) > 60 || preg_match('/[\x00-\x1F\x7F]/u', $title) === 1) {
                $errors[] = 'hooks.ai_provider.title must be a non-empty printable string (1-60 chars)';
            }
        }

        $signupUrl = $raw['url'] ?? '';
        if (!is_string($signupUrl) || !self::isSafePublicHttpsUrl($signupUrl, true, 250)) {
            $errors[] = 'hooks.ai_provider.url must be a valid public https:// URL';
            $signupUrl = '';
        }

        $free = $raw['free'] ?? false;
        if (!is_bool($free)) {
            $errors[] = 'hooks.ai_provider.free must be a boolean';
            $free = false;
        }

        $caps = ['llm'];
        if (array_key_exists('caps', $raw)) {
            $rawCaps = $raw['caps'];
            if (!is_array($rawCaps) || !array_is_list($rawCaps) || $rawCaps === [] || count($rawCaps) > 2) {
                $errors[] = 'hooks.ai_provider.caps must be a non-empty list containing llm (and optionally embed)';
            } else {
                $cleanCaps = [];
                foreach ($rawCaps as $c) {
                    if (!is_string($c) || !in_array($c, self::ALLOWED_CAPS, true)) {
                        $errors[] = "hooks.ai_provider.caps contains unsupported capability '{$c}'";
                    } else {
                        $cleanCaps[] = $c;
                    }
                }
                $cleanCaps = array_values(array_unique($cleanCaps));
                if (!in_array('llm', $cleanCaps, true)) {
                    $errors[] = "hooks.ai_provider.caps must include 'llm'";
                } else {
                    $caps = $cleanCaps;
                }
            }
        }

        $llmRaw = $raw['llm'] ?? null;
        if (!is_array($llmRaw) || array_is_list($llmRaw)) {
            $errors[] = 'hooks.ai_provider.llm must be a JSON object';
            return null;
        }
        foreach (array_keys($llmRaw) as $k) {
            if (!in_array((string) $k, self::ALLOWED_LLM_KEYS, true)) {
                $errors[] = "hooks.ai_provider.llm: unknown key '{$k}'";
            }
        }

        $endpoint = $llmRaw['endpoint'] ?? null;
        if (!is_string($endpoint) || !self::isSafePublicHttpsUrl($endpoint, false, 200)) {
            $errors[] = 'hooks.ai_provider.llm.endpoint must be a valid public https:// URL (no query or fragment)';
            $endpoint = '';
        } else {
            $path = (string) (parse_url($endpoint, PHP_URL_PATH) ?? '');
            if (!str_ends_with($path, '/chat/completions')) {
                $errors[] = 'hooks.ai_provider.llm.endpoint path must end with /chat/completions';
            }
        }

        $model = $llmRaw['model'] ?? null;
        if (!is_string($model) || preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $model) !== 1) {
            $errors[] = 'hooks.ai_provider.llm.model must be a valid model identifier';
            $model = '';
        }

        $headers = [];
        if (array_key_exists('headers', $llmRaw)) {
            if (!is_array($llmRaw['headers']) || array_is_list($llmRaw['headers']) || count($llmRaw['headers']) > 5) {
                $errors[] = 'hooks.ai_provider.llm.headers must be an object with at most 5 headers';
            } else {
                foreach ($llmRaw['headers'] as $hk => $hv) {
                    if (!is_string($hk) || !is_string($hv) || !self::isSafeHeader($hk, $hv)) {
                        $errors[] = "hooks.ai_provider.llm.headers contains disallowed header '{$hk}'";
                    } else {
                        $headers[$hk] = $hv;
                    }
                }
            }
        }

        $modelList = '';
        if (array_key_exists('model_list', $llmRaw) && $llmRaw['model_list'] !== '') {
            if (!is_string($llmRaw['model_list']) || !self::isSafePublicHttpsUrl($llmRaw['model_list'], true, 250)) {
                $errors[] = 'hooks.ai_provider.llm.model_list must be a valid public https:// URL';
            } else {
                $modelList = $llmRaw['model_list'];
            }
        }

        $jsonMode = false;
        if (array_key_exists('json_mode', $llmRaw)) {
            if (!is_bool($llmRaw['json_mode'])) {
                $errors[] = 'hooks.ai_provider.llm.json_mode must be a boolean';
            } else {
                $jsonMode = $llmRaw['json_mode'];
            }
        }

        $knownLlmModels = $model !== '' ? [$model] : [];
        if (array_key_exists('models', $raw)) {
            $modelsRaw = $raw['models'];
            if (!is_array($modelsRaw) || array_is_list($modelsRaw)) {
                $errors[] = 'hooks.ai_provider.models must be an object';
            } else {
                foreach (array_keys($modelsRaw) as $mk) {
                    if (!in_array((string) $mk, self::ALLOWED_MODELS_KEYS, true)) {
                        $errors[] = "hooks.ai_provider.models: unknown key '{$mk}'";
                    }
                }
                if (array_key_exists('llm', $modelsRaw)) {
                    $list = $modelsRaw['llm'];
                    if (!is_array($list) || !array_is_list($list) || count($list) === 0 || count($list) > 50) {
                        $errors[] = 'hooks.ai_provider.models.llm must be a list of 1-50 model names';
                    } else {
                        $knownLlmModels = [];
                        foreach ($list as $item) {
                            if (!is_string($item) || preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$#D', $item) !== 1) {
                                $errors[] = 'hooks.ai_provider.models.llm contains an invalid model name';
                            } else {
                                $knownLlmModels[] = $item;
                            }
                        }
                        $knownLlmModels = array_values(array_unique($knownLlmModels));
                    }
                }
            }
        }

        $testNorm = null;
        if (array_key_exists('test', $raw)) {
            $testRaw = $raw['test'];
            if (!is_array($testRaw) || array_is_list($testRaw)) {
                $errors[] = 'hooks.ai_provider.test must be a JSON object';
            } else {
                foreach (array_keys($testRaw) as $tk) {
                    if (!in_array((string) $tk, self::ALLOWED_TEST_KEYS, true)) {
                        $errors[] = "hooks.ai_provider.test: unknown key '{$tk}'";
                    }
                }
                $testUrl = $testRaw['url'] ?? null;
                if (!is_string($testUrl) || !self::isSafePublicHttpsUrl($testUrl, true, 250)) {
                    $errors[] = 'hooks.ai_provider.test.url must be a valid public https:// URL';
                    $testUrl = '';
                }
                $auth = $testRaw['auth'] ?? 'bearer';
                if ($auth !== 'bearer') {
                    $errors[] = "hooks.ai_provider.test.auth must be 'bearer'";
                }
                $testNorm = ['url' => $testUrl, 'auth' => 'bearer'];
                if (array_key_exists('display_field', $testRaw) && $testRaw['display_field'] !== '') {
                    $df = $testRaw['display_field'];
                    if (!is_string($df) || preg_match('/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+){0,3}$/D', $df) !== 1) {
                        $errors[] = 'hooks.ai_provider.test.display_field must be a dotted field path (e.g. data.limit_remaining)';
                    } else {
                        $testNorm['display_field'] = $df;
                    }
                }
                if (array_key_exists('display_prefix', $testRaw) && $testRaw['display_prefix'] !== '') {
                    $dp = $testRaw['display_prefix'];
                    if (!is_string($dp) || mb_strlen($dp) > 16 || preg_match('/[\x00-\x1F\x7F]/u', $dp) === 1) {
                        $errors[] = 'hooks.ai_provider.test.display_prefix must be a printable string (max 16 chars)';
                    } else {
                        $testNorm['display_prefix'] = $dp;
                    }
                }
                if (array_key_exists('display_decimals', $testRaw)) {
                    $dd = $testRaw['display_decimals'];
                    if (!is_int($dd) || $dd < 0 || $dd > 6) {
                        $errors[] = 'hooks.ai_provider.test.display_decimals must be an integer between 0 and 6';
                    } else {
                        $testNorm['display_decimals'] = $dd;
                    }
                }
            }
        }

        if ($errors !== []) {
            return null;
        }

        $llmEntry = [
            'endpoint' => $endpoint,
            'model'    => $model,
        ];
        if ($headers !== []) {
            $llmEntry['headers'] = $headers;
        }
        if ($modelList !== '') {
            $llmEntry['model_list'] = $modelList;
        }
        if ($jsonMode) {
            $llmEntry['json_mode'] = true;
        }

        $entry = [
            'id'     => $id,
            'title'  => $title,
            'url'    => $signupUrl,
            'free'   => $free,
            'caps'   => $caps,
            'llm'    => $llmEntry,
            'models' => ['llm' => $knownLlmModels],
        ];
        if ($testNorm !== null) {
            $entry['test'] = $testNorm;
        }
        return $entry;
    }

    private static function isSafeHeader(string $name, string $value): bool
    {
        if (preg_match('/^[\x20-\x7E]{1,120}$/D', $value) !== 1) {
            return false;
        }
        $lower = strtolower($name);
        if ($lower === 'http-referer') {
            return true;
        }
        if (preg_match('/^X-[A-Za-z0-9-]{1,40}$/D', $name) !== 1) {
            return false;
        }
        foreach (self::FORBIDDEN_HEADER_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return false;
            }
        }
        return true;
    }

    private static function isSafePublicHttpsUrl(string $url, bool $allowQuery, int $maxLen): bool
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > $maxLen || preg_match('/[\s\x00-\x1F\x7F#\\\\]/', $url) === 1) {
            return false;
        }
        if (!$allowQuery && str_contains($url, '?')) {
            return false;
        }
        if (!str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }
        $host = strtolower(rtrim(trim((string) ($parts['host'] ?? ''), '[]'), '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false || ProxyTrust::isNonCanonicalIpv4($host)) {
            return false;
        }
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host) !== 1) {
            return false;
        }
        foreach ([
            'localhost',
            'localhost.localdomain',
            'metadata.goog',
            'metadata.google.internal',
            'instance-data',
            'instance-data.ec2.internal',
        ] as $exact) {
            if ($host === $exact) {
                return false;
            }
        }
        foreach (['.localhost', '.local', '.localdomain', '.internal', '.metadata.goog', '.metadata.google.internal', '.home.arpa', '.lan', '.corp', '.intranet'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }
        return true;
    }
}
