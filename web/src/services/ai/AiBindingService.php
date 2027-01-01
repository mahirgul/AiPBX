<?php

require_once dirname(__DIR__) . '/LocalAiService.php';
require_once __DIR__ . '/CloudAiService.php';
require_once dirname(__DIR__, 2) . '/core/PluginManager.php';

/**
 * What each AI feature uses: one explicit account or model per feature and task (voicemail STT, call-analysis
 * summary, the PBX Assistant, reminders ...). There is no default model and no per-language override: a feature
 * with nothing chosen is off, and its page pre-selects the first usable one when the administrator first sets it up.
 */
final class AiBindingService
{
    public const CLOUD_TTS_PROVIDERS = ['openai', 'azure', 'elevenlabs', 'google', 'openai_compat', 'qwen'];

    /** @var array{llm: array<string,string>, stt: array<string,string>, tts: array<string,string>}|null */
    private static ?array $modelsCache = null;
    private static string $modelsCacheKey = '';

    public static function resetCache(): void
    {
        self::$modelsCache = null;
        self::$modelsCacheKey = '';
    }

    public static function isPrivacyCloudBlocked(): bool
    {
        return function_exists('getSystemSetting') && getSystemSetting('privacy_block_cloud_ai', '0') === '1';
    }

    public static function isScopeEnabled(string $scope): bool
    {
        if ($scope === 'cloud' && self::isPrivacyCloudBlocked()) {
            return false;
        }
        $slug = $scope === 'local' ? 'ailocal' : ($scope === 'cloud' ? 'aicloud' : '');
        if ($slug === '') {
            return false;
        }
        return PluginManager::isEnabled($slug);
    }

    public static function isCloudTtsAccount(string $account): bool
    {
        return in_array(CloudAiService::typeIfKnown($account), self::CLOUD_TTS_PROVIDERS, true);
    }

    /**
     * Accounts a voice application can speak with: configured, and Google Cloud only with an
     * API key (the service account works on the TTS page only).
     * @return list<string>
     */
    public static function cloudTtsAccounts(): array
    {
        return array_values(array_filter(array_keys(CloudAiService::accounts()), static fn (string $id): bool => self::isCloudTtsAccount($id)
            && CloudAiService::configured($id)
            && (CloudAiService::typeOf($id) !== 'google' || trim((string) (CloudAiService::config($id)['api_key'] ?? '')) !== '')));
    }

    /**
     * Usable models per capability: installed local TTS voices and configured cloud accounts.
     * @return array{llm: array<string,string>, stt: array<string,string>, tts: array<string,string>}
     */
    public static function models(): array
    {
        $localEnabled = PluginManager::isEnabled('ailocal');
        $cloudEnabled = self::isScopeEnabled('cloud');
        $cacheKey = ($localEnabled ? '1' : '0') . ':' . ($cloudEnabled ? '1' : '0') . ':' . AiAccountStore::cacheVersion();
        if (self::$modelsCache !== null && self::$modelsCacheKey === $cacheKey) {
            return self::$modelsCache;
        }
        $options = ['llm' => [], 'stt' => [], 'tts' => []];
        if ($localEnabled) {
            foreach (LocalAiService::models() as $model) {
                $kind = (string) ($model['kind'] ?? '');
                if (in_array($kind, ['tts', 'stt'], true) && in_array($model['state'] ?? '', ['ready', 'installed', 'loading'], true)) {
                    $options[$kind]['local:' . $model['id']] = (string) $model['title'];
                }
            }
        }
        if ($cloudEnabled) {
            foreach (['llm', 'stt'] as $kind) {
                foreach (CloudAiService::withCap($kind) as $account) {
                    $options[$kind]['cloud:' . $account] = (string) CloudAiService::provider($account)['title'];
                }
            }
            foreach (self::cloudTtsAccounts() as $account) {
                $options['tts']['cloud:' . $account] = (string) CloudAiService::provider($account)['title'];
            }
        }
        self::$modelsCacheKey = $cacheKey;
        return self::$modelsCache = $options;
    }

    /** The model a feature uses for a task ('stt', 'chat', 'tts', 'embed'), or null when it is off. */
    public static function resolve(string $feature, string $task, string $scopeRef = 'global'): ?string
    {
        try {
            $st = getDB()->prepare('SELECT model_ref_id FROM ai_bindings WHERE feature = ? AND scope_ref = ? AND task = ? AND language = ? AND mode = ? LIMIT 1');
            $st->execute([$feature, $scopeRef, $task, 'default', 'explicit']);
            $ref = trim((string) $st->fetchColumn());
        } catch (\Throwable $e) {
            return null;
        }
        return $ref !== '' ? $ref : null;
    }

    /** Whether the administrator ever chose (or switched off) this feature's model. */
    public static function isConfigured(string $feature, string $task, string $scopeRef = 'global'): bool
    {
        try {
            $st = getDB()->prepare('SELECT 1 FROM ai_bindings WHERE feature = ? AND scope_ref = ? AND task = ? LIMIT 1');
            $st->execute([$feature, $scopeRef, $task]);
            return $st->fetchColumn() !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Chooses the model of a feature ('' or null: off). */
    public static function save(string $feature, string $task, ?string $ref, string $scopeRef = 'global'): void
    {
        $ref = trim((string) $ref);
        if ($ref !== '' && !isset(self::options($task)[$ref])) {
            throw new \InvalidArgumentException(t('builtin_ai_agent.err_model'));
        }
        $prev = self::resolve($feature, $task, $scopeRef) ?? '';
        getDB()->prepare(
            'INSERT INTO ai_bindings (feature, scope_ref, task, language, mode, model_ref_id, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE mode = VALUES(mode), model_ref_id = VALUES(model_ref_id), updated_at = VALUES(updated_at)'
        )->execute([$feature, $scopeRef, $task, 'default', $ref !== '' ? 'explicit' : 'off', $ref !== '' ? $ref : null]);
        if ($prev !== $ref) {
            require_once dirname(__DIR__, 2) . '/audit_log.php';
            $target = $ref !== '' ? $ref : 'off';
            writeAuditLog('ai_models', 'ai_binding', "{$feature}:{$task}", "AI binding {$feature} ({$task}) -> {$target}", 'update', $_SESSION['user_id'] ?? null);
        }
    }

    /**
     * What a feature page offers for a task: [ref => label], local voices that are installed and cloud accounts that
     * can do it. @return array<string, string>
     */
    public static function options(string $task): array
    {
        return self::models()[$task === 'chat' ? 'llm' : $task] ?? ($task === 'embed' ? self::embedOptions() : []);
    }

    /** @return array<string, string> */
    private static function embedOptions(): array
    {
        $out = [];
        if (self::isScopeEnabled('cloud')) {
            foreach (CloudAiService::withCap('embed') as $account) {
                $out['cloud:' . $account] = CloudAiService::provider($account)['title'];
            }
        }
        return $out;
    }

    /** The model a feature page shows selected: only the saved choice ('' = Off when not yet configured). */
    public static function current(string $feature, string $task, string $scopeRef = 'global'): string
    {
        return self::resolve($feature, $task, $scopeRef) ?? '';
    }

    /** `<select>` with "off" and every usable model; never misleads by pre-selecting an unsaved binding. */
    public static function select(string $feature, string $task, string $name, string $attrs = ''): string
    {
        $h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES);
        $current = self::current($feature, $task);
        $html = '<select name="' . $h($name) . '" class="form-control form-control-sm"' . $attrs . '><option value="">' . $h(t('ai_selector.off', 'Off')) . '</option>';
        foreach (self::options($task) as $ref => $label) {
            $html .= '<option value="' . $h($ref) . '"' . ($ref === $current ? ' selected' : '') . '>' . $h($label) . '</option>';
        }
        return $html . '</select>';
    }

    /**
     * Who uses an account or voice before it is deleted or its plugin disabled.
     * @return list<array{source:string, label:string, target:string}>
     */
    public static function dependenciesForScope(string $scope): array
    {
        $deps = [];
        $prefix = $scope === 'local' ? 'local:' : 'cloud:';
        try {
            foreach (getDB()->query("SELECT feature, task, model_ref_id FROM ai_bindings WHERE mode = 'explicit'")->fetchAll() as $r) {
                if (str_starts_with((string) $r['model_ref_id'], $prefix)) {
                    $deps[] = ['source' => 'ai_bindings', 'label' => $r['feature'] . ' (' . $r['task'] . ')', 'target' => (string) $r['model_ref_id']];
                }
            }
        } catch (\Throwable $e) {
        }
        return $deps;
    }
}
