<?php
require_once __DIR__ . '/PhoneModels.php';

/**
 * Display languages of Cisco Multiplatform (MPP / 3PCC) phones.
 *
 * These phones show English out of the box. Every other language needs a dictionary
 * (XML) from Cisco's locale package, and Chinese also a font (TTF). The files belong
 * to Cisco, so AiPBX ships none: the administrator extracts the package that matches
 * the phones' firmware into the Locales folder below. AiPBX then picks, for each phone,
 * the dictionary of its series and of the firmware version closest to the one it runs,
 * and writes the three settings that must agree with each other:
 *
 *     Dictionary_Server_Script  serv=<where the files are>;d1=<name>;x1=<dictionary>[;f1=<font>]
 *     Language_Selection        <name>, the same name as d1
 *     Locale                    <code>, e.g. it-IT
 *
 * Why this is careful: when any of the three disagrees, or the dictionary cannot be
 * downloaded, or it belongs to another firmware release, the phone silently stays in
 * English. So a language is written only when its file is really in the folder, and
 * the phone gets English (with the reason in a comment of its file) otherwise.
 *
 * Security: only files whose names match DICT_RE are ever served, read from this one
 * folder (no sub-folders, no symbolic links, nothing outside it), never executed, with a
 * fixed content type. The files hold no secrets.
 */
final class CiscoMppLocales
{
    /** it-IT_88xx-11.3.6.0006.xml, zh-CN_78xx_68xx-11.2.1.1004.ttf */
    public const DICT_RE = '/^([a-z]{2}-[A-Z]{2})_((?:88xx|78xx_68xx|78xx|68xx))-(\d{1,3}(?:\.\d{1,5}){1,4})\.(xml|ttf)$/D';

    /** Fonts reach several MB; dictionaries are far smaller. Anything bigger is not served. */
    public const MAX_BYTES = 33554432;

    /**
     * AiPBX's language code → Cisco locale and the name shown in the phone's Language menu.
     * Locale codes from Cisco's list of languages for the phone display. Languages Cisco does
     * not offer (az, ro, sr) stay English.
     */
    public const LANGUAGES = [
        'it' => ['it-IT', 'Italian'],
        'de' => ['de-DE', 'German'],
        'fr' => ['fr-FR', 'French'],
        'es' => ['es-ES', 'Spanish'],
        'pt' => ['pt-PT', 'Portuguese'],
        'nl' => ['nl-NL', 'Dutch'],
        'ru' => ['ru-RU', 'Russian'],
        'tr' => ['tr-TR', 'Turkish'],
        'pl' => ['pl-PL', 'Polish'],
        'cs' => ['cs-CZ', 'Czech'],
        'da' => ['da-DK', 'Danish'],
        'fi' => ['fi-FI', 'Finnish'],
        'el' => ['el-GR', 'Greek'],
        'hr' => ['hr-HR', 'Croatian'],
        'hu' => ['hu-HU', 'Hungarian'],
        'nb' => ['nn-NO', 'Norwegian'],
        'sv' => ['sv-SE', 'Swedish'],
        'bg' => ['bg-BG', 'Bulgarian'],
        'uk' => ['uk-UA', 'Ukrainian'],
        'zh' => ['zh-CN', 'Chinese-Simplified'],
    ];

    /** Locales written in ISO-8859-1 on the phone (Cisco's setting for western European accents). */
    public const LATIN1 = ['it-IT', 'de-DE', 'fr-FR', 'es-ES', 'pt-PT', 'nl-NL', 'da-DK', 'fi-FI', 'nn-NO', 'sv-SE'];

    /** Languages that need a font file next to the dictionary (Cisco: Asian and right-to-left). */
    private const NEEDS_FONT = ['zh-CN' => true];

    /** The folder the files are read from: Locales/ inside the TFTP/FTP folder, as in Cisco's examples. */
    public static function dir(): string
    {
        return rtrim(getenv('AIPBX_TFTP_DIR') ?: '/var/lib/aipbx/tftp', '/') . '/Locales';
    }

    /** Dictionary series of a model: 88xx for the 8800 series, 78xx_68xx for the 7800 and 6800. */
    public static function series(string $model): string
    {
        return preg_match('/^cisco-mpp-88/', $model) ? '88xx' : '78xx_68xx';
    }

    /** Firmware version a phone reported, e.g. "11.3.7" from "Cisco-CP-8841-3PCC/11.3.7" or "sip88xx.11-3-7MPP…". */
    public static function firmwareFromUserAgent(string $ua): string
    {
        if (preg_match('/3PCC\/(\d{1,3}(?:\.\d{1,5}){1,4})/i', $ua, $m)) {
            return $m[1];
        }
        if (preg_match('/(\d{1,3})-(\d{1,3})-(\d{1,3})(?:SR\d+)?MPP/i', $ua, $m)) {
            return $m[1] . '.' . $m[2] . '.' . $m[3];
        }
        return '';
    }

    /**
     * The files to give one phone for one language, or why there are none.
     *
     * @return array{state: string, locale: string, name: string, dictionary: string, font: string, version: string, english: string}
     *         state: 'english' (English or a language Cisco does not offer), 'ready',
     *         'missing' (no dictionary of this series in the folder), 'no_font' (Chinese without its font)
     */
    public static function pick(string $language, string $model, string $firmware = '', ?string $dir = null): array
    {
        $out = ['state' => 'english', 'locale' => 'en-US', 'name' => 'English', 'dictionary' => '', 'font' => '', 'version' => '', 'english' => ''];
        if (!isset(self::LANGUAGES[$language])) {
            return $out;
        }
        [$locale, $name] = self::LANGUAGES[$language];
        $out['locale'] = $locale;
        $out['name'] = $name;
        $series = self::series($model);
        $files = self::files($dir);

        $dicts = [];
        $fonts = [];
        $english = [];
        foreach ($files as $f) {
            if ($f['locale'] === 'en-US' && $f['ext'] === 'xml' && self::sameSeries($f['series'], $series)) {
                $english[$f['version']] = $f['name'];
            }
            if ($f['locale'] !== $locale || !self::sameSeries($f['series'], $series)) {
                continue;
            }
            if ($f['ext'] === 'xml') {
                $dicts[$f['version']] = $f['name'];
            } else {
                $fonts[$f['version']] = $f['name'];
            }
        }
        if ($dicts === []) {
            $out['state'] = 'missing';
            return $out;
        }
        $version = self::closestVersion(array_map('strval', array_keys($dicts)), $firmware);
        $out['dictionary'] = $dicts[$version];
        $out['version'] = $version;
        // English as entry 0 of the script, from the same release: Cisco's phones fall back to
        // English when a script names only the other language and its set fails to load.
        if ($english !== []) {
            $out['english'] = $english[self::closestVersion(array_map('strval', array_keys($english)), $version)];
        }
        if (isset(self::NEEDS_FONT[$locale])) {
            $fontVersion = $fonts === [] ? '' : self::closestVersion(array_map('strval', array_keys($fonts)), $version);
            if ($fontVersion === '') {
                $out['state'] = 'no_font';
                return $out;
            }
            $out['font'] = $fonts[$fontVersion];
        }
        $out['state'] = 'ready';
        return $out;
    }

    /**
     * Every usable file of the folder.
     *
     * @return list<array{name: string, locale: string, series: string, version: string, ext: string}>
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
            $out[] = ['name' => $name, 'locale' => $m[1], 'series' => $m[2], 'version' => $m[3], 'ext' => $m[4]];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * The path of a file a phone may download, or null. Only names that match DICT_RE,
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

    /** The content type of a servable file. */
    public static function contentType(string $file): string
    {
        return str_ends_with($file, '.ttf') ? 'font/ttf' : 'application/xml; charset=utf-8';
    }

    private static function sameSeries(string $fileSeries, string $series): bool
    {
        return $fileSeries === $series || ($series === '78xx_68xx' && in_array($fileSeries, ['78xx', '68xx'], true));
    }

    /**
     * The version to use: the one the phone runs; else the newest older than it (a dictionary
     * of a later release can name strings the phone lacks); else the oldest; with no known
     * firmware, the newest.
     *
     * @param list<string> $versions
     */
    public static function closestVersion(array $versions, string $firmware): string
    {
        usort($versions, 'version_compare');
        if ($versions === []) {
            return '';
        }
        if ($firmware === '') {
            return (string) end($versions);
        }
        // 11.3.7 matches 11.3.7.0001: compare on the precision the phone reported.
        $depth = count(explode('.', $firmware));
        $same = array_values(array_filter($versions, static fn(string $v): bool
            => implode('.', array_slice(explode('.', $v), 0, $depth)) === $firmware));
        if ($same !== []) {
            return (string) end($same);
        }
        $older = array_values(array_filter($versions, static fn(string $v): bool => version_compare($v, $firmware, '<')));
        // A phone older than every file: the oldest one is the closest.
        return (string) ($older !== [] ? end($older) : $versions[0]);
    }
}
