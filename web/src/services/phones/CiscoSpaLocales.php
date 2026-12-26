<?php
require_once __DIR__ . '/CiscoMppLocales.php';

/**
 * Display languages of Cisco SPA300/SPA500 phones (SPA303, SPA50x, SPA51x, SPA525G2).
 *
 * Like the Multiplatform phones (CiscoMppLocales), these phones show English out of the box:
 * setting the language alone changes nothing. Every other language needs Cisco's XML
 * dictionary, and the English dictionary of the same release must be listed too, or the
 * phone stays in English. Cisco publishes the dictionaries per firmware release, named
 *
 *     spa50x_30x_<language>_v<release>.xml    SPA303 and SPA50x/51x, e.g. spa50x_30x_it_v762.xml
 *     spa525_<language>_v<release>.xml        SPA525G2
 *
 * where <release> is the firmware version without dots (7.6.2 → 762). The files belong to
 * Cisco, so AiPBX ships none: the administrator puts them into the same Locales folder as the
 * Multiplatform files. AiPBX then picks, for each phone, the files of its family and of the
 * release closest to the firmware it reports, and writes the two settings that must agree:
 *
 *     Dictionary_Server_Script  serv=<where the files are>;d0=English;x0=<en>;d1=<name>;x1=<dictionary>;
 *     Language_Selection        <name>, the same name as d1
 *
 * Security: only names that match DICT_RE are ever served, from this one folder (no
 * sub-folders, no symbolic links, nothing outside it), never executed, as XML. They hold no
 * secrets.
 */
final class CiscoSpaLocales
{
    /** spa50x_30x_it_v762.xml, spa525_de_v7410.xml */
    public const DICT_RE = '/^spa(50x_30x|525)_([a-z]{2})_v(\d{3,5})\.xml$/D';

    /** A dictionary is some tens of KB; anything bigger is not one. */
    public const MAX_BYTES = 1048576;

    /**
     * AiPBX's language code → the two letters in Cisco's file names, where they differ
     * (Cisco's own packages: spa50x_30x_dk_v749.xml, _se_, _no_, and _cz_ for Czech).
     */
    private const FILE_CODES = ['nb' => 'no', 'da' => 'dk', 'sv' => 'se', 'cs' => 'cz'];

    /** Languages Cisco's SPA dictionaries do not cover the same way (Chinese needs a font the SPA cannot load from a script). */
    private const UNSUPPORTED = ['zh' => true];

    /** The folder: the same Locales folder as the Multiplatform files. */
    public static function dir(): string
    {
        return CiscoMppLocales::dir();
    }

    /** Dictionary family of a model: 525 for the SPA525G2, 50x_30x for every other SPA. */
    public static function series(string $model): string
    {
        return str_starts_with($model, 'cisco-spa525') ? '525' : '50x_30x';
    }

    /** Firmware a phone reported, e.g. "7.6.2" from "Cisco/SPA514G-7.6.2b (0022905bd7e6)". */
    public static function firmwareFromUserAgent(string $ua): string
    {
        return preg_match('/\bSPA\d{3}[A-Z]{0,2}\d?-(\d{1,2})\.(\d{1,2})\.(\d{1,2})/i', $ua, $m)
            ? $m[1] . '.' . $m[2] . '.' . $m[3]
            : '';
    }

    /** "762" → "7.6.2", "7410" → "7.4.10": major and minor are one digit in every SPA release. */
    public static function releaseVersion(string $digits): string
    {
        $patch = ltrim(substr($digits, 2), '0');
        return $digits[0] . '.' . $digits[1] . '.' . ($patch === '' ? '0' : $patch);
    }

    /**
     * The files to give one phone for one language, or why there are none.
     *
     * @return array{state: string, name: string, dictionary: string, english: string, version: string}
     *         state: 'english' (English or a language not offered), 'ready', 'missing' (no dictionary of
     *         this family in the folder)
     */
    public static function pick(string $language, string $model, string $firmware = '', ?string $dir = null): array
    {
        $out = ['state' => 'english', 'name' => 'English', 'dictionary' => '', 'english' => '', 'version' => ''];
        if (!isset(CiscoMppLocales::LANGUAGES[$language]) || isset(self::UNSUPPORTED[$language])) {
            return $out;
        }
        $out['name'] = CiscoMppLocales::LANGUAGES[$language][1];
        $code = self::FILE_CODES[$language] ?? $language;
        $series = self::series($model);
        $dicts = [];
        $english = [];
        foreach (self::files($dir) as $f) {
            if ($f['series'] !== $series) {
                continue;
            }
            if ($f['language'] === $code) {
                $dicts[$f['version']] = $f['name'];
            } elseif ($f['language'] === 'en') {
                $english[$f['version']] = $f['name'];
            }
        }
        if ($dicts === []) {
            $out['state'] = 'missing';
            return $out;
        }
        $version = CiscoMppLocales::closestVersion(array_map('strval', array_keys($dicts)), $firmware);
        $out['dictionary'] = $dicts[$version];
        $out['version'] = $version;
        if ($english !== []) {
            $out['english'] = $english[CiscoMppLocales::closestVersion(array_map('strval', array_keys($english)), $version)];
        }
        $out['state'] = 'ready';
        return $out;
    }

    /**
     * Every usable dictionary of the folder.
     *
     * @return list<array{name: string, series: string, language: string, version: string}>
     */
    public static function files(?string $dir = null): array
    {
        $dir = $dir ?? self::dir();
        if (!is_dir($dir) || is_link($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (!preg_match(self::DICT_RE, $name, $m)) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_file($path) || filesize($path) > self::MAX_BYTES) {
                continue;
            }
            $out[] = ['name' => $name, 'series' => $m[1], 'language' => $m[2], 'version' => self::releaseVersion($m[3])];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * The path of a dictionary a phone may download, or null. Only names that match DICT_RE,
     * only directly inside the folder, only regular files (no links), never too big.
     */
    public static function servablePath(string $file, ?string $dir = null): ?string
    {
        $dir = $dir ?? self::dir();
        if (!preg_match(self::DICT_RE, $file) || !is_dir($dir) || is_link($dir)) {
            return null;
        }
        $realDir = realpath($dir);
        $path = $dir . '/' . $file;
        if ($realDir === false || is_link($path) || !is_file($path)) {
            return null;
        }
        $real = realpath($path);
        if ($real === false || dirname($real) !== $realDir || filesize($real) > self::MAX_BYTES) {
            return null;
        }
        return $real;
    }
}
