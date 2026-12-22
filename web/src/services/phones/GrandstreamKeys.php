<?php

/**
 * Where each Grandstream model keeps its programmable keys, from the vendor's configuration
 * templates (config.gdms.cloud, December 2026). The tests check it against an extract of them:
 * web/tests/fixtures/grandstream-models.json.
 *
 * There are three sets, and (hotel and Android phones apart) a set has the same P-values on every model that has it:
 *   mpk  the physical multi-purpose keys next to the screen
 *   vpk  the line keys and their further pages ("virtual" multi-purpose keys)
 *   ext  the keys of the expansion modules, one list for all modules
 *
 * Key 1 of the layout is the first mpk key where a model has them; the vpk keys follow.
 */
final class GrandstreamKeys
{
    /** Android phones: 160 virtual keys, numbered like those of the expansion modules. */
    private const ANDROID = ['mpk' => 0, 'vpk' => 0, 'lines' => 0, 'codes' => 'android', 'ext' => 160];

    /** Models without an entry have no template: see GrandstreamTemplate::LEGACY_KEYS. */
    private const LAYOUT = [
        // lines: how many of the vpk keys are line keys from the factory
        'grandstream-grp2602' => ['mpk' => 0, 'vpk' => 8, 'lines' => 4, 'codes' => 'grp'],
        'grandstream-grp2603' => ['mpk' => 0, 'vpk' => 12, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-grp2604' => ['mpk' => 10, 'vpk' => 12, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-grp2610' => ['mpk' => 0, 'vpk' => 8, 'lines' => 2, 'codes' => 'grp'],
        'grandstream-grp2610p' => ['mpk' => 0, 'vpk' => 8, 'lines' => 2, 'codes' => 'grp'],
        'grandstream-grp2611g' => ['mpk' => 0, 'vpk' => 12, 'lines' => 3, 'codes' => 'grp'],
        'grandstream-grp2612' => ['mpk' => 0, 'vpk' => 16, 'lines' => 2, 'codes' => 'grp'],
        'grandstream-grp2612g' => ['mpk' => 0, 'vpk' => 16, 'lines' => 2, 'codes' => 'grp'],
        'grandstream-grp2612p' => ['mpk' => 0, 'vpk' => 16, 'lines' => 2, 'codes' => 'grp'],
        'grandstream-grp2612w' => ['mpk' => 0, 'vpk' => 16, 'lines' => 2, 'codes' => 'grp'],
        'grandstream-grp2613' => ['mpk' => 0, 'vpk' => 24, 'lines' => 3, 'codes' => 'grp'],
        'grandstream-grp2613w' => ['mpk' => 0, 'vpk' => 24, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-grp2614' => ['mpk' => 24, 'vpk' => 16, 'lines' => 4, 'codes' => 'grp'],
        'grandstream-grp2615' => ['mpk' => 0, 'vpk' => 40, 'lines' => 5, 'codes' => 'grp'],
        'grandstream-grp2616' => ['mpk' => 24, 'vpk' => 24, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-grp2624' => ['mpk' => 0, 'vpk' => 32, 'lines' => 4, 'codes' => 'grp'],
        'grandstream-grp2624pro' => ['mpk' => 0, 'vpk' => 32, 'lines' => 4, 'codes' => 'grp'],
        'grandstream-grp2634' => ['mpk' => 10, 'vpk' => 32, 'lines' => 4, 'codes' => 'grp'],
        'grandstream-grp2636' => ['mpk' => 24, 'vpk' => 48, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-grp2650' => ['mpk' => 0, 'vpk' => 56, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-grp2670' => ['mpk' => 0, 'vpk' => 48, 'lines' => 6, 'codes' => 'grp'],
        'grandstream-gxp1620' => ['mpk' => 0, 'vpk' => 2, 'lines' => 2, 'codes' => 'gxp1620'],
        'grandstream-gxp1625' => ['mpk' => 0, 'vpk' => 2, 'lines' => 2, 'codes' => 'gxp1620'],
        'grandstream-gxp1628' => ['mpk' => 8, 'vpk' => 2, 'lines' => 2, 'codes' => 'gxp1628'],
        'grandstream-gxp1630' => ['mpk' => 8, 'vpk' => 3, 'lines' => 3, 'codes' => 'gxp1628'],
        'grandstream-gxp2130' => ['mpk' => 8, 'vpk' => 12, 'lines' => 3, 'codes' => 'gxp21'],
        'grandstream-gxp2135' => ['mpk' => 0, 'vpk' => 32, 'lines' => 4, 'codes' => 'gxp21'],
        'grandstream-gxp2140' => ['mpk' => 0, 'vpk' => 16, 'lines' => 4, 'codes' => 'gxp21'],
        'grandstream-gxp2160' => ['mpk' => 24, 'vpk' => 24, 'lines' => 6, 'codes' => 'gxp21'],
        'grandstream-gxp2170' => ['mpk' => 0, 'vpk' => 48, 'lines' => 6, 'codes' => 'gxp21'],
        // Hotel phones: programmable keys, then a speed dial list on the first P-values of the mpk set.
        'grandstream-ghp610' => ['mpk' => 3, 'vpk' => 0, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp611' => ['mpk' => 3, 'vpk' => 0, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp620' => ['mpk' => 6, 'vpk' => 0, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp621' => ['mpk' => 6, 'vpk' => 0, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp621w' => ['mpk' => 6, 'vpk' => 0, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp630' => ['mpk' => 0, 'vpk' => 6, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp630w' => ['mpk' => 0, 'vpk' => 6, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp631' => ['mpk' => 0, 'vpk' => 6, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-ghp631w' => ['mpk' => 0, 'vpk' => 6, 'lines' => 0, 'codes' => 'ghp', 'speed' => 10],
        'grandstream-gxv3350' => self::ANDROID,
        'grandstream-gxv3370' => self::ANDROID,
        'grandstream-gxv3380' => self::ANDROID,
        'grandstream-gxv3450' => self::ANDROID,
        'grandstream-gxv3470' => self::ANDROID,
        'grandstream-gxv3480' => self::ANDROID,
        'grandstream-wp856' => self::ANDROID,
    ];

    /**
     * Key type => mode value ('' = the mode of an empty key). The same function has another number on
     * the line keys of the GXP models. A type that is missing is not offered by the phone.
     */
    private const KEY = ['' => -1, 'speeddial' => 0, 'blf' => 1, 'park' => 9, 'dnd' => 22];
    private const CODES = [
        'grp' => ['mpk' => self::KEY, 'vpk' => self::KEY + ['line' => 31]],
        'gxp21' => ['mpk' => self::KEY, 'vpk' => ['' => -1, 'line' => 0, 'speeddial' => 10, 'blf' => 11, 'park' => 19, 'dnd' => 32]],
        // No "none" here: an empty key is a speed dial without a number, or a line key.
        'gxp1628' => ['mpk' => ['' => 0, 'speeddial' => 0, 'blf' => 1, 'park' => 9], 'vpk' => ['' => 0, 'line' => 0, 'speeddial' => 10, 'blf' => 11, 'park' => 19]],
        'gxp1620' => ['mpk' => [], 'vpk' => ['' => 0, 'line' => 0, 'speeddial' => 10]],
        'ghp' => ['mpk' => ['' => -1, 'speeddial' => 0], 'vpk' => ['' => -1, 'speeddial' => 0]],
        'android' => ['mpk' => ['' => 0, 'speeddial' => 0, 'blf' => 1, 'park' => 9], 'vpk' => []],
    ];

    /** All types of the key page. */
    public const TYPES = ['blf', 'speeddial', 'park', 'dnd', 'line'];

    /** @return array{mpk: int, vpk: int, lines: int, codes: string, speed?: int, ext?: int}|null */
    public static function layout(string $model): ?array
    {
        return self::LAYOUT[$model] ?? null;
    }

    /**
     * The key types a model takes, in the order of the key page.
     *
     * @return list<string>
     */
    public static function types(string $model): array
    {
        $layout = self::layout($model);
        $codes = $layout === null ? [] : self::CODES[$layout['codes']]['mpk'] + self::CODES[$layout['codes']]['vpk'];
        return array_values(array_filter(self::TYPES, static fn(string $type): bool => $layout === null || isset($codes[$type])));
    }

    /**
     * The settings of all keys of one page (0 = the phone, 1… = its expansion modules).
     *
     * @param array<int, array<string, mixed>> $keys the page's keys by position
     * @return array<string, string> P-value => value
     */
    public static function settings(string $model, int $page, array $keys): array
    {
        $layout = self::layout($model);
        if ($layout === null) {
            return [];
        }
        $codes = self::CODES[$layout['codes']];
        $out = [];
        if ($page > 0) {
            $perModule = PhoneModels::keysOnPage($model, $page);
            for ($i = 1; $i <= $perModule; $i++) {
                $out += self::key(self::four(23000 + 5 * (($page - 1) * $perModule + $i - 1)), self::KEY, $keys[$i] ?? null);
            }
            return $out;
        }
        for ($i = 1; $i <= ($layout['ext'] ?? 0); $i++) {
            $out += self::key(self::four(23000 + 5 * ($i - 1)), $codes['mpk'], $keys[$i] ?? null);
        }
        $speed = $layout['speed'] ?? 0;
        for ($i = 1; $i <= $layout['mpk']; $i++) {
            $out += self::key(self::mpk($speed + $i), $codes['mpk'], $keys[$i] ?? null);
        }
        for ($i = 1; $i <= $speed; $i++) {
            // The list starts at the second place of the set; its last entry has the first.
            $out += self::key(self::mpk($i % $speed + 1), $codes['mpk'], $keys[$layout['mpk'] + $layout['vpk'] + $i] ?? null);
        }
        for ($i = 1; $i <= $layout['vpk']; $i++) {
            $key = $keys[$layout['mpk'] + $i] ?? null;
            if ($key === null && $i <= $layout['lines']) {
                // An empty line key goes back to the factory setting: line i of the phone.
                $key = ['type' => 'line', 'account' => $i];
            }
            $out += self::key(self::vpk($i), $codes['vpk'], $key);
        }
        return $out;
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: int} $p P-values of mode, account, description and value
     * @param array<string, int> $codes
     * @param array<string, mixed>|null $key
     * @return array<string, string>
     */
    private static function key(array $p, array $codes, ?array $key): array
    {
        $type = (string) ($key['type'] ?? '');
        if ($type === '' || !isset($codes[$type])) {
            $type = '';
            $key = [];
        }
        return [
            'P' . $p[0] => (string) $codes[$type],
            // Only a line key can belong to another account; the rest use the user's own line.
            'P' . $p[1] => (string) ($type === 'line' ? max(1, (int) ($key['account'] ?? 1)) - 1 : 0),
            'P' . $p[2] => (string) ($key['label'] ?? ''),
            'P' . $p[3] => $type === 'line' ? '' : (string) ($key['target'] ?? ''),
        ];
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private static function mpk(int $i): array
    {
        if ($i <= 7) {
            $account = 301 + 3 * ($i - 1);
            return [322 + $i, $account, $account + 1, $account + 2];
        }
        return self::four($i <= 18 ? 353 + 4 * ($i - 8) : 1440 + 4 * ($i - 19));
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private static function vpk(int $i): array
    {
        if ($i <= 6) {
            $n = 2 * ($i - 1);
            return [1363 + $n, 1364 + $n, 1465 + $n, 1466 + $n];
        }
        return self::four($i <= 48 ? 23800 + 4 * ($i - 7) : 33800 + 4 * ($i - 49));
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private static function four(int $first): array
    {
        return [$first, $first + 1, $first + 2, $first + 3];
    }
}
