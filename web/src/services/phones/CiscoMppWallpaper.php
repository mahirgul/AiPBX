<?php
require_once __DIR__ . '/CiscoMppLocales.php';

/**
 * One wallpaper for the colour Cisco 8800 Multiplatform phones (8841, 8845, 8851, 8861, 8865).
 *
 * The phone shows a downloaded picture when its file says (Cisco's MPP administration guide,
 * Screen section of the phone's web page; the element names are the labels with underscores):
 *
 *     Phone_Background      Download Picture
 *     Picture_Download_URL  <where the picture is>   (at most 255 characters)
 *
 * and takes JPEG or PNG up to 625 KB; the screen is 800×480. The 6800/7800 series and the 8811
 * have no colour screen, so their files are left alone.
 *
 * Security: an upload is never served as it came. It must decode as a JPEG or PNG of sane
 * dimensions (no decompression bomb), and is redrawn with GD into a new 800×480 JPEG: whatever
 * else the uploaded file carried (scripts, a polyglot, metadata) is not in the file the phones get.
 * The file is named after a hash of its own content (wallpaper-<hash>.jpg), so a phone downloads a
 * new picture when it changes; it lives in its own folder, is served only by that name pattern,
 * as image/jpeg, never executed, and holds no secrets.
 */
final class CiscoMppWallpaper
{
    public const WIDTH = 800;
    public const HEIGHT = 480;

    /** Cisco's limit for a downloaded picture. */
    public const MAX_SERVED_BYTES = 640000;

    /** What an upload may weigh before it is redrawn (a photo from a phone camera). */
    public const MAX_UPLOAD_BYTES = 16777216;

    /** Biggest picture decoded: 40 megapixels, about 160 MB of memory in GD. */
    public const MAX_PIXELS = 40000000;

    public const FILE_RE = '/^wallpaper-[0-9a-f]{16}\.jpg$/D';

    /** sys_settings key: the file name of the wallpaper, '' for none. */
    public const SETTING = 'provision_wallpaper';

    /** Models with a colour screen. */
    public const MODELS = ['cisco-mpp-8841', 'cisco-mpp-8845', 'cisco-mpp-8851', 'cisco-mpp-8861', 'cisco-mpp-8865'];

    public static function dir(): string
    {
        return rtrim(getenv('AIPBX_TFTP_DIR') ?: '/var/lib/aipbx/tftp', '/') . '/Wallpapers';
    }

    public static function supports(string $model): bool
    {
        return in_array($model, self::MODELS, true);
    }

    /** The wallpaper being given to the phones ('' for none), only when its file is really there. */
    public static function current(?string $dir = null): string
    {
        $file = (string) getSystemSetting(self::SETTING, '');
        return $file !== '' && self::servablePath($file, $dir) !== null ? $file : '';
    }

    /**
     * What a phone's file says about the background: the picture for a colour 8800 when there is
     * one, the phone's own default otherwise (which also takes back a picture removed here);
     * nothing for the other models.
     *
     * @return array<string, string>
     */
    public static function settingsFor(string $model, string $baseUrl, ?string $dir = null): array
    {
        if (!self::supports($model)) {
            return [];
        }
        $file = self::current($dir);
        $base = rtrim($baseUrl, '/');
        if ($file === '' || $base === '') {
            return ['Phone_Background' => 'Default', 'Picture_Download_URL' => ''];
        }
        return ['Phone_Background' => 'Download Picture', 'Picture_Download_URL' => $base . '/provision/' . $file];
    }

    /**
     * Redraws an uploaded picture into the 800×480 JPEG the phones get, and writes it.
     *
     * @return string the new file's name
     * @throws \InvalidArgumentException when the upload is not a usable JPEG or PNG
     * @throws \RuntimeException when the folder cannot be written
     */
    public static function store(string $uploadPath, ?string $dir = null): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('PHP GD is missing.');
        }
        $size = @filesize($uploadPath);
        if ($size === false || $size === 0 || $size > self::MAX_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('size');
        }
        $body = (string) @file_get_contents($uploadPath, false, null, 0, self::MAX_UPLOAD_BYTES + 1);
        $info = @getimagesizefromstring($body);
        if (!is_array($info) || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new \InvalidArgumentException('type');
        }
        $src = @imagecreatefromstring($body);
        unset($body);
        if ($src === false) {
            throw new \InvalidArgumentException('type');
        }
        $out = self::render($src);
        unset($src);

        $dir ??= self::dir();
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0755, true)) || !is_writable($dir)) {
            throw new \RuntimeException('dir');
        }
        $realDir = (string) realpath($dir);
        $name = 'wallpaper-' . substr(hash('sha256', $out), 0, 16) . '.jpg';
        $tmp = @tempnam($realDir, '.upload-');
        if ($tmp === false || dirname($tmp) !== $realDir
            || @file_put_contents($tmp, $out) !== strlen($out) || !@chmod($tmp, 0644) || !@rename($tmp, $realDir . '/' . $name)) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            throw new \RuntimeException('dir');
        }
        return $name;
    }

    /**
     * The picture cropped to fill the screen (centred, like the phone's own wallpapers) and
     * encoded as JPEG under Cisco's size limit.
     */
    public static function render(\GdImage $src): string
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max(self::WIDTH / $sw, self::HEIGHT / $sh);
        $cw = (int) round(self::WIDTH / $scale);
        $ch = (int) round(self::HEIGHT / $scale);
        $dst = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        // A transparent PNG goes onto white, not onto black.
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, intdiv($sw - $cw, 2), intdiv($sh - $ch, 2), self::WIDTH, self::HEIGHT, $cw, $ch);
        $out = '';
        for ($quality = 88; $quality >= 40; $quality -= 8) {
            ob_start();
            imagejpeg($dst, null, $quality);
            $out = (string) ob_get_clean();
            if (strlen($out) <= self::MAX_SERVED_BYTES) {
                break;
            }
        }
        unset($dst);
        return $out;
    }

    /** Removes every wallpaper in the folder but $keep. */
    public static function prune(string $keep = '', ?string $dir = null): void
    {
        $dir ??= self::dir();
        foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if ($f !== $keep && preg_match(self::FILE_RE, $f) && !is_link($dir . '/' . $f) && is_file($dir . '/' . $f)) {
                @unlink($dir . '/' . $f);
            }
        }
    }

    /**
     * The path of the wallpaper a phone may download, or null: only names that match FILE_RE,
     * directly inside the folder, regular files (no links), within Cisco's size limit.
     */
    public static function servablePath(string $file, ?string $dir = null): ?string
    {
        $dir ??= self::dir();
        if (!preg_match(self::FILE_RE, $file) || !is_dir($dir) || is_link($dir)) {
            return null;
        }
        $realDir = realpath($dir);
        $path = $dir . '/' . $file;
        if ($realDir === false || is_link($path) || !is_file($path)) {
            return null;
        }
        $real = realpath($path);
        $size = $real === false ? false : filesize($real);
        if ($real === false || dirname($real) !== $realDir || !$size || $size > self::MAX_SERVED_BYTES) {
            return null;
        }
        return $real;
    }
}
