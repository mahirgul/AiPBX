<?php
require_once __DIR__ . '/phones/CiscoMppLocales.php';
require_once __DIR__ . '/phones/CiscoSpaLocales.php';

/**
 * Cisco's language files, uploaded from PBX → Phones instead of copied into the Locales folder
 * by hand: the dictionaries of the SPA300/SPA500 phones (CiscoSpaLocales) and the dictionaries
 * and fonts of the Multiplatform phones (CiscoMppLocales). The administrator uploads the zip
 * Cisco publishes, or the files in it; AiPBX keeps the language files and drops the rest.
 *
 * Security: an upload never decides where a file goes or what it is called beyond a name
 * the two DICT_RE patterns accept. Every other entry is skipped, and the archive's folder names
 * are ignored. Symbolic links are skipped. Each file stays under the size limit of its kind, read with
 * that limit, so a zip that lies about its sizes cannot fill the disk. A dictionary must be
 * well-formed XML without a DOCTYPE (no entities, no network), and a font must start with a
 * TrueType/OpenType signature. Files are written under a temporary name in the folder and
 * renamed into place, 0644, never executed: the provisioning server serves them as XML or
 * font data only (PhoneTemplate::publicFile).
 */
final class PhoneLocaleService
{
    /** Entries an archive may list before AiPBX refuses to walk it. */
    public const MAX_ZIP_ENTRIES = 2000;

    /** What one upload may add to the folder in all. */
    public const MAX_TOTAL_BYTES = 268435456;

    /** XML dictionaries are tens to a few hundred KB; cap XML below the 32 MB font ceiling. */
    public const MAX_XML_BYTES = 2097152;

    /** 'spa' or 'mpp' for a name the phones can be given, '' for anything else. */
    public static function kind(string $name): string
    {
        if (preg_match(CiscoSpaLocales::DICT_RE, $name)) {
            return 'spa';
        }
        return preg_match(CiscoMppLocales::DICT_RE, $name) ? 'mpp' : '';
    }

    public static function maxBytes(string $kind, string $name = ''): int
    {
        if ($kind === 'spa') {
            return CiscoSpaLocales::MAX_BYTES;
        }
        if ($name !== '' && str_ends_with($name, '.xml')) {
            return min(CiscoMppLocales::MAX_BYTES, self::MAX_XML_BYTES);
        }
        return CiscoMppLocales::MAX_BYTES;
    }

    /** True when $body is what its name says: a dictionary (XML) or a font (.ttf). */
    public static function validContent(string $name, string $body): bool
    {
        if ($body === '') {
            return false;
        }
        if (str_ends_with($name, '.ttf')) {
            return in_array(substr($body, 0, 4), ["\x00\x01\x00\x00", 'OTTO', 'true', 'ttcf'], true);
        }
        // No DOCTYPE: no entities to expand and nothing to fetch.
        if (stripos($body, '<!DOCTYPE') !== false || stripos($body, '<!ENTITY') !== false) {
            return false;
        }
        $reader = new \XMLReader();
        $prev = libxml_use_internal_errors(true);
        try {
            if (!$reader->XML($body, null, LIBXML_NONET)) {
                return false;
            }
            $elements = 0;
            while ($reader->read()) {
                // Reject DOCTYPE regardless of XML encoding (e.g. UTF-16 bypasses ASCII stripos).
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    return false;
                }
                if ($reader->nodeType === \XMLReader::ELEMENT) {
                    $elements++;
                }
            }
            return $elements > 0 && libxml_get_errors() === [];
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /**
     * The language files in the folder, for the page.
     *
     * @return list<array{name: string, kind: string, language: string, version: string, size: int}>
     */
    public static function installed(?string $dir = null): array
    {
        $out = [];
        foreach (CiscoSpaLocales::files($dir) as $f) {
            $out[] = ['name' => $f['name'], 'kind' => 'spa', 'language' => $f['language'], 'version' => $f['version'],
                'size' => (int) @filesize(($dir ?? CiscoSpaLocales::dir()) . '/' . $f['name'])];
        }
        foreach (CiscoMppLocales::files($dir) as $f) {
            $out[] = ['name' => $f['name'], 'kind' => 'mpp', 'language' => $f['locale'], 'version' => $f['version'],
                'size' => (int) @filesize(($dir ?? CiscoMppLocales::dir()) . '/' . $f['name'])];
        }
        usort($out, static fn(array $a, array $b): int => [$a['kind'], $a['name']] <=> [$b['kind'], $b['name']]);
        return $out;
    }

    /**
     * Puts the language files of the uploads into the folder.
     *
     * @param list<array{name: string, path: string}> $uploads the uploaded files: their own name and where PHP stored them
     * @return array{installed: list<string>, skipped: list<string>}
     */
    public static function install(array $uploads, ?string $dir = null): array
    {
        $dir = $dir ?? CiscoSpaLocales::dir();
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0755, true)) || !is_writable($dir)) {
            throw new \Exception(t('phones.locales_err_dir'));
        }
        $installed = [];
        $skipped = [];
        $total = 0;
        foreach ($uploads as $u) {
            $name = basename(str_replace('\\', '/', (string) $u['name']));
            $path = (string) $u['path'];
            if (strtolower(substr($name, -4)) === '.zip') {
                $r = self::fromZip($path, $dir, $total);
                array_push($installed, ...$r['installed']);
                array_push($skipped, ...$r['skipped']);
                continue;
            }
            $kind = self::kind($name);
            $max = $kind === '' ? 0 : self::maxBytes($kind, $name);
            $size = (int) @filesize($path);
            if ($kind === '' || $size > $max || $total + $size > self::MAX_TOTAL_BYTES) {
                $skipped[] = $name;
                continue;
            }
            $body = @file_get_contents($path, false, null, 0, $max + 1);
            if (!is_string($body) || strlen($body) > $max || $total + strlen($body) > self::MAX_TOTAL_BYTES || !self::write($dir, $name, $body)) {
                $skipped[] = $name;
                continue;
            }
            $total += strlen($body);
            $installed[] = $name;
        }
        return ['installed' => array_values(array_unique($installed)), 'skipped' => array_values(array_unique($skipped))];
    }

    /**
     * @return array{installed: list<string>, skipped: list<string>}
     */
    private static function fromZip(string $path, string $dir, int &$total): array
    {
        $installed = [];
        $skipped = [];
        if (!class_exists('ZipArchive')) {
            throw new \Exception(t('phones.locales_err_zip'));
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \Exception(t('phones.locales_err_zip'));
        }
        try {
            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                throw new \Exception(t('phones.locales_err_zip'));
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $entry = (string) ($stat['name'] ?? '');
                if ($entry === '' || str_ends_with($entry, '/')) {
                    continue;
                }
                // Only the last part of the entry's name counts: the folders in the archive are ignored.
                $name = basename(str_replace('\\', '/', $entry));
                if (str_starts_with($name, '._') || str_contains($entry, '__MACOSX/')) {
                    continue;
                }
                $kind = self::kind($name);
                $max = $kind === '' ? 0 : self::maxBytes($kind, $name);
                $opsys = 0;
                $attr = 0;
                $link = $zip->getExternalAttributesIndex($i, $opsys, $attr)
                    && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000;
                if ($kind === '' || $link || (int) ($stat['size'] ?? 0) > $max || $total + (int) ($stat['size'] ?? 0) > self::MAX_TOTAL_BYTES) {
                    $skipped[] = $name;
                    continue;
                }
                // Read with the limit, whatever size the archive claims, and enforce total cap on actual bytes.
                $body = $zip->getFromIndex($i, $max + 1);
                if (!is_string($body) || strlen($body) > $max || $total + strlen($body) > self::MAX_TOTAL_BYTES || !self::write($dir, $name, $body)) {
                    $skipped[] = $name;
                    continue;
                }
                $total += strlen($body);
                $installed[] = $name;
            }
        } finally {
            $zip->close();
        }
        return ['installed' => $installed, 'skipped' => $skipped];
    }

    /** Writes one checked file into the folder, replacing a file of the same name. */
    private static function write(string $dir, string $name, string $body): bool
    {
        $kind = self::kind($name);
        if ($kind === '' || strlen($body) > self::maxBytes($kind, $name) || !self::validContent($name, $body)) {
            return false;
        }
        $realDir = realpath($dir);
        if ($realDir === false || is_link($dir)) {
            return false;
        }
        $target = $realDir . '/' . $name;
        if (is_link($target) || (file_exists($target) && !is_file($target))) {
            return false;
        }
        $tmp = @tempnam($realDir, '.upload-');
        if ($tmp === false || dirname($tmp) !== $realDir) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            return false;
        }
        if (@file_put_contents($tmp, $body) !== strlen($body) || !@chmod($tmp, 0644) || !@rename($tmp, $target)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /** Removes one language file; false when there is no such file. */
    public static function delete(string $name, ?string $dir = null): bool
    {
        $dir = $dir ?? CiscoSpaLocales::dir();
        $kind = self::kind($name);
        $path = match ($kind) {
            'spa' => CiscoSpaLocales::servablePath($name, $dir),
            'mpp' => CiscoMppLocales::servablePath($name, $dir),
            default => null,
        };
        return $path !== null && @unlink($path);
    }

    /**
     * The upload form of the Phones page.
     *
     * @param list<array{name: string, path: string}> $uploads
     */
    public static function installAction(array $uploads, string $csrf, bool $hadOversized = false): array
    {
        return PBXHelper::handleAction($csrf, function () use ($uploads, $hadOversized) {
            if ($uploads === []) {
                if ($hadOversized) {
                    throw new \Exception(sprintf(t('srv_sound.err_too_big'), (string) ini_get('upload_max_filesize')));
                }
                throw new \Exception(t('phones.locales_nothing'));
            }
            $r = self::install($uploads);
            if ($r['installed'] === []) {
                throw new \Exception(t('phones.locales_nothing'));
            }
            $label = mb_strimwidth(implode(', ', array_slice($r['installed'], 0, 20)), 0, 250, '…');
            writeAuditLog('phones', 'phone_locales', 0, $label, 'upload', $_SESSION['user_id'] ?? null);
            $msg = sprintf(t('phones.locales_installed'), count($r['installed']));
            if ($r['skipped'] !== []) {
                $msg .= ' ' . sprintf(t('phones.locales_skipped'), count($r['skipped']));
            }
            return $msg;
        });
    }

    public static function deleteAction(string $name, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($name) {
            if (!self::delete($name)) {
                throw new \Exception(t('phones.locales_err_not_found'));
            }
            writeAuditLog('phones', 'phone_locales', 0, $name, 'delete', $_SESSION['user_id'] ?? null);
            return t('phones.locales_deleted');
        });
    }
}
