<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';
require_once __DIR__ . '/../../src/services/PhoneWallpaperService.php';

/**
 * The wallpaper of the colour Cisco 8800 Multiplatform phones: an upload is redrawn into a new
 * 800×480 JPEG, only colour models get it, and it is served like the language files.
 */
final class CiscoMppWallpaperTest extends TestCase
{
    private PDO $db;
    private string $tftp = '';
    private string $tftpBefore = '';
    private string $work = '';

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('PHP GD is not installed.');
        }
        $this->tftpBefore = (string) getenv('AIPBX_TFTP_DIR');
        $this->tftp = sys_get_temp_dir() . '/aipbx-wp-' . bin2hex(random_bytes(4));
        $this->work = $this->tftp . '-upload';
        mkdir($this->tftp, 0755, true);
        mkdir($this->work, 0755, true);
        putenv('AIPBX_TFTP_DIR=' . $this->tftp);
        $this->db = getDB();
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'provision\\_%'");
        $this->setSetting('provision_allowed_networks', '192.0.2.0/24');
    }

    protected function tearDown(): void
    {
        $this->db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'provision\\_%'");
        resetSystemSettingsCache();
        putenv($this->tftpBefore === '' ? 'AIPBX_TFTP_DIR' : 'AIPBX_TFTP_DIR=' . $this->tftpBefore);
        foreach ([$this->tftp . '/Wallpapers', $this->tftp, $this->work] as $dir) {
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
                if ($f !== '.' && $f !== '..' && !is_dir($dir . '/' . $f)) {
                    unlink($dir . '/' . $f);
                }
            }
        }
        @rmdir($this->tftp . '/Wallpapers');
        @rmdir($this->tftp);
        @rmdir($this->work);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$key, $value]);
        resetSystemSettingsCache();
    }

    /** A noisy picture (hard to compress), as an upload file. */
    private function picture(int $w, int $h, string $type = 'png', string $append = ''): string
    {
        $im = imagecreatetruecolor($w, $h);
        mt_srand(42);
        for ($y = 0; $y < $h; $y += 2) {
            for ($x = 0; $x < $w; $x += 2) {
                imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xffffff));
            }
        }
        ob_start();
        $type === 'png' ? imagepng($im) : ($type === 'gif' ? imagegif($im) : imagejpeg($im, null, 95));
        $body = (string) ob_get_clean() . $append;
        unset($im);
        $path = $this->work . '/up-' . bin2hex(random_bytes(3));
        file_put_contents($path, $body);
        return $path;
    }

    private function mppContext(string $model): array
    {
        return [
            'mac' => '00562b0a0b0c', 'model' => $model, 'extension' => '7731',
            'display_name' => 'Wallpaper Test', 'sip_password' => 'secret-sip',
            'server' => 'pbx.test.example', 'proxy' => '', 'port' => 5060, 'transport' => 'udp', 'srtp' => 0,
            'codecs' => ['g722', 'pcma'], 'ntp' => 'pool.ntp.org', 'syslog' => '',
            'utc_offset' => 60, 'timezone' => 'Europe/Rome', 'language' => 'en',
            'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => 'admin-pass',
            'keys' => [], 'accounts' => [], 'provision_base' => 'https://pbx.test.example',
            'user_agent' => 'Cisco-CP-8841-3PCC/12.0.7 (00562b0a0b0c)',
        ];
    }

    /** @return array<string, string> */
    private function render(string $model): array
    {
        $xml = simplexml_load_string((new CiscoMppTemplate())->render($this->mppContext($model)));
        $this->assertNotFalse($xml);
        $p = [];
        foreach ($xml->children() as $el) {
            $p[$el->getName()] = (string) $el;
        }
        return $p;
    }

    public function testAnUploadIsRedrawnAsAn800x480JpegUnderCiscosLimit(): void
    {
        $name = CiscoMppWallpaper::store($this->picture(1600, 1200));
        $this->assertMatchesRegularExpression(CiscoMppWallpaper::FILE_RE, $name);
        $path = $this->tftp . '/Wallpapers/' . $name;
        $info = getimagesize($path);
        $this->assertSame([800, 480, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
        $this->assertLessThanOrEqual(CiscoMppWallpaper::MAX_SERVED_BYTES, filesize($path), 'noise, yet under 625 KB');
        $this->assertSame('0644', substr(sprintf('%o', fileperms($path)), -4));

        $small = CiscoMppWallpaper::store($this->picture(320, 200, 'jpg'));
        $this->assertSame([800, 480], array_slice(getimagesize($this->tftp . '/Wallpapers/' . $small), 0, 2), 'a small picture is scaled up to fill the screen');
    }

    public function testWhatTheUploadCarriedBesideThePictureIsNotKept(): void
    {
        $name = CiscoMppWallpaper::store($this->picture(800, 480, 'jpg', '<?php system($_GET["c"]); ?><script>alert(1)</script>'));
        $body = (string) file_get_contents($this->tftp . '/Wallpapers/' . $name);
        $this->assertStringNotContainsString('<?php', $body);
        $this->assertStringNotContainsString('<script', $body);
    }

    public function testAnythingButAReadableJpegOrPngIsRefused(): void
    {
        $bomb = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 50000, 50000) . "\x08\x02\x00\x00\x00" . pack('N', 0);
        $cases = [
            'text' => 'just text, not a picture',
            'svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'php' => '<?php system($_GET["c"]);',
            'gif' => (string) file_get_contents($this->picture(100, 60, 'gif')),
            'decompression bomb' => $bomb,
            'empty' => '',
        ];
        foreach ($cases as $label => $body) {
            $path = $this->work . '/bad-' . bin2hex(random_bytes(3));
            file_put_contents($path, $body);
            try {
                CiscoMppWallpaper::store($path);
                $this->fail('accepted: ' . $label);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], glob($this->tftp . '/Wallpapers/*') ?: [], 'nothing written');
    }

    public function testOnlyTheColour8800ModelsGetThePictureAndARemovedOneGoesBackToDefault(): void
    {
        $name = CiscoMppWallpaper::store($this->picture(800, 480));
        $this->setSetting(CiscoMppWallpaper::SETTING, $name);
        foreach (CiscoMppWallpaper::MODELS as $model) {
            $p = $this->render($model);
            $this->assertSame('Download Picture', $p['Phone_Background'], $model);
            $this->assertSame('https://pbx.test.example/provision/' . $name, $p['Picture_Download_URL'], $model);
        }
        foreach (['cisco-mpp-6851', 'cisco-mpp-7841', 'cisco-mpp-8811'] as $model) {
            $p = $this->render($model);
            $this->assertArrayNotHasKey('Phone_Background', $p, $model . ' has no colour screen: left alone');
            $this->assertArrayNotHasKey('Picture_Download_URL', $p, $model);
        }

        $this->setSetting(CiscoMppWallpaper::SETTING, '');
        $p = $this->render('cisco-mpp-8841');
        $this->assertSame(['Default', ''], [$p['Phone_Background'], $p['Picture_Download_URL']]);

        // Named but gone from the folder: the default, not a URL that answers 404.
        $this->setSetting(CiscoMppWallpaper::SETTING, 'wallpaper-0123456789abcdef.jpg');
        $this->assertSame('Default', $this->render('cisco-mpp-8841')['Phone_Background']);
    }

    public function testThePictureIsServedOnlyInsideTheAllowedNetworksAndOnlyByItsName(): void
    {
        $name = CiscoMppWallpaper::store($this->picture(800, 480));
        $res = PhoneProvisionService::handleRequest(null, $name, '192.0.2.10', 'Cisco-CP-8841-3PCC/12.0.7 (00562b0a0b0c)');
        $this->assertSame(200, $res['status']);
        $this->assertSame('image/jpeg', $res['type']);
        $this->assertSame('shared', $res['result']);
        $this->assertSame(403, PhoneProvisionService::handleRequest(null, $name, '198.51.100.7', 'x')['status']);

        symlink('/etc/hostname', $this->tftp . '/Wallpapers/wallpaper-aaaaaaaaaaaaaaaa.jpg');
        copy($this->tftp . '/Wallpapers/' . $name, $this->tftp . '/Wallpapers/wallpaper.jpg');
        foreach (['wallpaper-aaaaaaaaaaaaaaaa.jpg', 'wallpaper.jpg', '../Wallpapers/' . $name] as $f) {
            $this->assertNull(CiscoMppWallpaper::servablePath($f), $f);
        }
        unlink($this->tftp . '/Wallpapers/wallpaper-aaaaaaaaaaaaaaaa.jpg');
    }

    public function testANewPictureReplacesTheOldOneAndRemovingClearsIt(): void
    {
        $_SESSION['csrf_token'] = 'wp-csrf';
        $_SESSION['user_id'] = 1;
        $first = CiscoMppWallpaper::store($this->picture(800, 480));
        $this->setSetting(CiscoMppWallpaper::SETTING, $first);
        $res = PhoneWallpaperService::uploadAction($this->picture(1024, 600, 'jpg'), false, 'wp-csrf');
        $this->assertTrue($res['success'] ?? false, $res['error'] ?? '');
        $second = CiscoMppWallpaper::current();
        $this->assertNotSame($first, $second);
        $this->assertSame([$second], array_map('basename', glob($this->tftp . '/Wallpapers/wallpaper-*.jpg') ?: []), 'the old picture is gone');

        $this->assertFalse(PhoneWallpaperService::uploadAction(null, true, 'wp-csrf')['success'] ?? true, 'too big for PHP: an error, nothing changed');
        $this->assertSame($second, CiscoMppWallpaper::current());

        $this->assertTrue(PhoneWallpaperService::removeAction('wp-csrf')['success'] ?? false);
        $this->assertSame('', CiscoMppWallpaper::current());
        $this->assertSame([], glob($this->tftp . '/Wallpapers/*') ?: []);
        unset($_SESSION['csrf_token'], $_SESSION['user_id']);
    }
}
