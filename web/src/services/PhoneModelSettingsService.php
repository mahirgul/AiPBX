<?php
require_once __DIR__ . '/phones/PhoneModels.php';
require_once __DIR__ . '/phones/PhoneTemplates.php';

/**
 * Extra settings per phone model: "name = value" lines an administrator adds to what
 * AiPBX writes for that model. They live in the database, so an update keeps them, and
 * a setting the template also writes takes the value given here.
 */
class PhoneModelSettingsService
{
    private const MAX_LINES = 200;
    private const MAX_VALUE = 500;
    private const MAX_BYTES = 65536;

    /** @var array<string, string>|null */
    private static ?array $cache = null;

    /** @return array<string, string> model => text */
    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (getDB()->query('SELECT model, extra_settings FROM pbx_phone_model_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                self::$cache[(string) $r['model']] = (string) $r['extra_settings'];
            }
        }
        return self::$cache;
    }

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    /** @return array<string, string> name => value for the templates */
    public static function forModel(string $model): array
    {
        return self::parse(self::all()[$model] ?? '', $model)['settings'];
    }

    /**
     * What one phone's file gets: $base (settings AiPBX derives from its own options, such as an
     * always-on display), then its model's settings, then the phone's own (pbx_phones.extra_settings).
     * A later one replaces an earlier one of the same name, whatever its case.
     *
     * @param array<string, string> $base
     * @return array{settings: array<string, string>, attributes: array<string, array<string, string>>}
     */
    public static function forPhone(array $phone, array $base = []): array
    {
        $model = (string) ($phone['model'] ?? '');
        $modelParsed = self::parse(self::all()[$model] ?? '', $model);
        $own = self::parse((string) ($phone['extra_settings'] ?? ''), $model);
        $settings = self::overlay(self::overlay($base, $modelParsed['settings']), $own['settings']);
        $attributes = self::overlayAttributes($modelParsed['attributes'], $own['attributes'], array_keys($settings));
        return ['settings' => $settings, 'attributes' => $attributes];
    }

    /**
     * $under with $over on top. A name of $over that $under has in another case keeps $under's
     * spelling (as PhoneTemplate::settingName does), so the file holds the setting once.
     *
     * @param array<string, string> $under
     * @param array<string, string> $over
     * @return array<string, string>
     */
    private static function overlay(array $under, array $over): array
    {
        foreach ($over as $name => $value) {
            $key = (string) $name;
            foreach (array_keys($under) as $existing) {
                if (strcasecmp((string) $existing, $key) === 0) {
                    $key = (string) $existing;
                    break;
                }
            }
            $under[$key] = $value;
        }
        return $under;
    }

    /**
     * Merges Snom XML element attributes case-insensitively, keyed by the winning setting spelling
     * so templates find phone-level attribute overrides under the same key as the setting value.
     *
     * @param array<string, array<string, string>> $under
     * @param array<string, array<string, string>> $over
     * @param list<int|string> $canonicalKeys
     * @return array<string, array<string, string>>
     */
    private static function overlayAttributes(array $under, array $over, array $canonicalKeys): array
    {
        $canonical = [];
        foreach ($canonicalKeys as $k) {
            $canonical[strtolower((string) $k)] = (string) $k;
        }
        $merged = [];
        foreach ($under as $name => $attrs) {
            $key = $canonical[strtolower((string) $name)] ?? (string) $name;
            $merged[$key] = $attrs;
        }
        foreach ($over as $name => $attrs) {
            $key = $canonical[strtolower((string) $name)] ?? (string) $name;
            $merged[$key] = isset($merged[$key]) ? array_merge($merged[$key], $attrs) : $attrs;
        }
        return $merged;
    }

    /**
     * The text of one phone's own settings, checked like a model's: '' clears them.
     *
     * @throws \Exception with the reason, when a line is wrong or the model takes no extra settings
     */
    public static function checkPhoneText(string $text, string $model): string
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return '';
        }
        if (!isset(self::supportedModels()[$model])) {
            throw new \Exception(t('phones.own_err_model'));
        }
        $parsed = self::parse($text, $model);
        if ($parsed['errors'] !== []) {
            throw new \Exception(implode(' ', $parsed['errors']));
        }
        return $text;
    }

    /** @return array<string, array<string, string>> name => attributes given in Snom XML (perm, label …) */
    public static function attributesForModel(string $model): array
    {
        return self::parse(self::all()[$model] ?? '', $model)['attributes'];
    }

    /**
     * Snom's own format, one element per line or a whole file: <language perm="RW">Deutsch</language>.
     * idx becomes "name.idx" like the plain form, and the wrappers (settings, phone-settings,
     * functionKeys) only hold what is inside them.
     *
     * @return array{settings: array<string, string>, attributes: array<string, array<string, string>>, ok: bool}
     */
    public static function parseSnomXml(string $xml): array
    {
        $out = ['settings' => [], 'attributes' => [], 'ok' => false];
        $xml = trim((string) preg_replace('/<\?xml[^>]*\?>/i', '', $xml));
        // No DOCTYPE: nothing here needs entities, and they can read files.
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return $out;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string('<aipbx>' . $xml . '</aipbx>', 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            return $out;
        }
        $walk = static function (\SimpleXMLElement $node) use (&$walk, &$out): void {
            foreach ($node->children() as $child) {
                if ($child->count() > 0) {
                    $walk($child);
                    continue;
                }
                $name = $child->getName();
                $attrs = [];
                foreach ($child->attributes() as $key => $value) {
                    $attrs[(string) $key] = (string) $value;
                }
                if (isset($attrs['idx'])) {
                    $name .= '.' . $attrs['idx'];
                    unset($attrs['idx']);
                }
                $out['settings'][$name] = trim((string) $child);
                if ($attrs !== []) {
                    $out['attributes'][$name] = $attrs;
                }
            }
        };
        $walk($doc);
        $out['ok'] = true;
        return $out;
    }

    /**
     * Blank lines and lines starting with # are skipped. A later line wins.
     * Snom models also take lines in Snom's XML, which are read together after the rest.
     *
     * @return array{settings: array<string, string>, attributes: array<string, array<string, string>>, errors: list<string>}
     */
    public static function parse(string $text, string $model = ''): array
    {
        $settings = [];
        $errors = [];
        $xmlLines = [];
        if (strlen($text) > self::MAX_BYTES) {
            return ['settings' => [], 'attributes' => [], 'errors' => [sprintf(t('phones.extra_err_many'), self::MAX_LINES)]];
        }
        $isSnom = (PhoneModels::get($model)['vendor'] ?? '') === 'snom';
        $counted = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $raw) {
            $line = trim($raw);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $counted++;
            if ($counted > self::MAX_LINES) {
                $errors[] = sprintf(t('phones.extra_err_many'), self::MAX_LINES);
                break;
            }
            if ($isSnom && $line[0] === '<') {
                $xmlLines[] = $line;
                continue;
            }
            $at = strpos($line, '=');
            $name = $at === false ? '' : trim(substr($line, 0, $at));
            $value = $at === false ? '' : trim(substr($line, $at + 1));
            // name = "value" as copied from a phone file: the quotes are not part of the value.
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if ($at === false
                || preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,99}$/D', $name) !== 1
                || preg_match('/^xml/i', $name) === 1) {
                $errors[] = sprintf(t('phones.extra_err_line'), $i + 1);
                continue;
            }
            if (strlen($value) > self::MAX_VALUE || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $errors[] = sprintf(t('phones.extra_err_line'), $i + 1);
                continue;
            }
            $settings[$name] = $value;
        }
        $attributes = [];
        if ($xmlLines !== []) {
            $xml = self::parseSnomXml(implode("\n", $xmlLines));
            if (!$xml['ok']) {
                $errors[] = t('phones.extra_err_xml');
            }
            foreach ($xml['settings'] as $name => $value) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,99}(\.[0-9]{1,4})?$/D', $name) !== 1
                    || preg_match('/^xml/i', $name) === 1
                    || strlen($value) > self::MAX_VALUE
                    || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                    $errors[] = sprintf(t('phones.extra_err_xml_item'), mb_substr($name, 0, 60));
                    continue;
                }
                $settings[$name] = $value;
            }
            foreach ($xml['attributes'] as $key => $attrMap) {
                if (!isset($settings[$key])) {
                    continue;
                }
                $cleanAttrs = [];
                foreach ($attrMap as $attrName => $attrVal) {
                    if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,30}$/D', (string) $attrName) !== 1
                        || preg_match('/^xml/i', (string) $attrName) === 1
                        || strlen((string) $attrVal) > self::MAX_VALUE
                        || preg_match('/[\x00-\x1F\x7F]/', (string) $attrVal) === 1) {
                        continue;
                    }
                    $cleanAttrs[(string) $attrName] = (string) $attrVal;
                }
                if ($cleanAttrs !== []) {
                    $attributes[$key] = $cleanAttrs;
                }
            }
            if (count($settings) > self::MAX_LINES) {
                $errors[] = sprintf(t('phones.extra_err_many'), self::MAX_LINES);
            }
        }
        return ['settings' => $settings, 'attributes' => $attributes, 'errors' => $errors];
    }

    /** @return array<string, string> model key => label, of the models that can use this */
    public static function supportedModels(): array
    {
        $out = [];
        foreach (PhoneModels::MODELS as $key => $m) {
            $tpl = PhoneTemplates::forModel($key);
            if ($tpl !== null && $tpl->supportsExtraSettings()) {
                $out[$key] = (string) $m['label'];
            }
        }
        return $out;
    }

    public static function save(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $model = (string) ($data['model'] ?? '');
            if (!isset(self::supportedModels()[$model])) {
                throw new \Exception(t('phones.extra_err_model'));
            }
            $text = trim(str_replace("\r\n", "\n", (string) ($data['extra_settings'] ?? '')));
            $parsed = self::parse($text, $model);
            if ($parsed['errors'] !== []) {
                throw new \Exception(implode(' ', $parsed['errors']));
            }
            $db = getDB();
            if ($text === '') {
                $db->prepare('DELETE FROM pbx_phone_model_settings WHERE model = ?')->execute([$model]);
            } else {
                $db->prepare('INSERT INTO pbx_phone_model_settings (model, extra_settings) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE extra_settings = VALUES(extra_settings)')->execute([$model, $text]);
            }
            self::resetCache();
            writeAuditLog('phones', 'phone_model', $model, "Extra settings of {$model}: " . count($parsed['settings']), 'update', $_SESSION['user_id'] ?? null);
            PhoneProvisionService::exportTftpQuietly();
            return t('phones.extra_saved');
        });
    }
}
