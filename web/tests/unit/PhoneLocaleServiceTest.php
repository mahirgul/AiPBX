<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneLocaleService.php';

/**
 * Cisco language files uploaded from the Phones page: what goes into the Locales folder, and
 * everything that must not (other names, paths, links, oversized or malformed files).
 */
final class PhoneLocaleServiceTest extends TestCase
{
    private const DICT = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phrases>\n<trkLocaleName>Italian</trkLocaleName>\n<phrase i=\"203\" t=\"Nome dominio\"/>\n</phrases>\n";

    private string $root = '';
    private string $dir = '';

    protected function setUp(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive is not available');
        }
        $this->root = sys_get_temp_dir() . '/aipbx-locales-' . bin2hex(random_bytes(4));
        $this->dir = $this->root . '/tftp/Locales';
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || (!file_exists($path) && !is_link($path))) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->removeTree($path . '/' . $f);
                }
            }
            rmdir($path);
            return;
        }
        unlink($path);
    }

    /** @param array<string, string> $entries */
    private function zip(array $entries, ?callable $more = null): string
    {
        $path = $this->root . '/upload-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE) === true);
        foreach ($entries as $name => $body) {
            $zip->addFromString($name, $body);
        }
        if ($more !== null) {
            $more($zip);
        }
        $zip->close();
        return $path;
    }

    private function file(string $body): string
    {
        $path = $this->root . '/upload-' . bin2hex(random_bytes(3));
        file_put_contents($path, $body);
        return $path;
    }

    /** @return list<string> */
    private function folder(): array
    {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }

    public function testCiscosZipLeavesOnlyTheLanguageFilesAndIgnoresItsFolders(): void
    {
        $font = "\x00\x01\x00\x00" . str_repeat("\x00", 60);
        $zip = $this->zip([
            'spa50x_30x_v749/spa50x_30x_it_v749.xml' => self::DICT,
            'spa50x_30x_v749/spa50x_30x_en_v749.xml' => str_replace('Italian', 'English_United_States', self::DICT),
            'mpp/it-IT_88xx-11.3.7.xml' => self::DICT,
            'mpp/zh-CN_88xx-11.3.7.ttf' => $font,
            'spa50x_30x_v749/spa50x_30x_es_mx_v749.xml' => self::DICT,   // Cisco's name, but not one the phones get
            'readme.txt' => 'hello',
            'tools/shell.php' => '<?php system($_GET["c"]);',
            '__MACOSX/spa50x_30x_v749/._spa50x_30x_it_v749.xml' => 'junk',
        ]);
        $r = PhoneLocaleService::install([['name' => 'spa50x_30x_v749_rc3.zip', 'path' => $zip]], $this->dir);

        sort($r['installed']);
        $this->assertSame(['it-IT_88xx-11.3.7.xml', 'spa50x_30x_en_v749.xml', 'spa50x_30x_it_v749.xml', 'zh-CN_88xx-11.3.7.ttf'], $r['installed']);
        $this->assertContains('shell.php', $r['skipped']);
        $this->assertContains('readme.txt', $r['skipped']);
        $this->assertContains('spa50x_30x_es_mx_v749.xml', $r['skipped']);
        $folder = $this->folder();
        sort($folder);
        $this->assertSame($r['installed'], $folder, 'nothing else, no folders, no temporary files');
        $this->assertSame(self::DICT, file_get_contents($this->dir . '/spa50x_30x_it_v749.xml'));
        $this->assertSame('0644', substr(sprintf('%o', fileperms($this->dir . '/spa50x_30x_it_v749.xml')), -4));

        // The page lists them by phone family, and the SPA template now finds the Italian set.
        $kinds = array_column(PhoneLocaleService::installed($this->dir), 'kind', 'name');
        $this->assertSame('spa', $kinds['spa50x_30x_it_v749.xml']);
        $this->assertSame('mpp', $kinds['it-IT_88xx-11.3.7.xml']);
        $pick = CiscoSpaLocales::pick('it', 'cisco-spa514g', '7.5.5', $this->dir);
        $this->assertSame('ready', $pick['state']);
        $this->assertSame('spa50x_30x_en_v749.xml', $pick['english']);
    }

    public function testCiscosOwnLanguageCodesAreFound(): void
    {
        $en = str_replace('Italian', 'English_United_States', self::DICT);
        $zip = $this->zip(['spa50x_30x_en_v749.xml' => $en, 'spa50x_30x_dk_v749.xml' => self::DICT,
            'spa50x_30x_se_v749.xml' => self::DICT, 'spa50x_30x_no_v749.xml' => self::DICT, 'spa50x_30x_cz_v749.xml' => self::DICT]);
        PhoneLocaleService::install([['name' => 'x.zip', 'path' => $zip]], $this->dir);
        foreach (['da' => 'dk', 'sv' => 'se', 'nb' => 'no', 'cs' => 'cz'] as $lang => $cisco) {
            $pick = CiscoSpaLocales::pick($lang, 'cisco-spa504g', '7.4.9', $this->dir);
            $this->assertSame('ready', $pick['state'], $lang);
            $this->assertSame('spa50x_30x_' . $cisco . '_v749.xml', $pick['dictionary'], $lang);
        }
    }

    public function testPathsInTheArchiveNeverLeaveTheFolder(): void
    {
        $zip = $this->zip([
            '../../spa50x_30x_de_v749.xml' => self::DICT,
            '/etc/spa50x_30x_fr_v749.xml' => self::DICT,
            'a\\..\\..\\spa50x_30x_nl_v749.xml' => self::DICT,
        ]);
        $r = PhoneLocaleService::install([['name' => 'x.zip', 'path' => $zip]], $this->dir);
        sort($r['installed']);
        $this->assertSame(['spa50x_30x_de_v749.xml', 'spa50x_30x_fr_v749.xml', 'spa50x_30x_nl_v749.xml'], $r['installed']);
        $this->assertFileDoesNotExist($this->root . '/spa50x_30x_de_v749.xml');
        $this->assertFileDoesNotExist(dirname($this->dir) . '/spa50x_30x_de_v749.xml');
        $this->assertCount(3, $this->folder());
    }

    public function testLinksInTheArchiveAndInTheFolderAreNotFollowed(): void
    {
        $outside = $this->root . '/outside.xml';
        file_put_contents($outside, 'keep');
        symlink($outside, $this->dir . '/spa50x_30x_fr_v749.xml');

        $zip = $this->zip(['spa50x_30x_fr_v749.xml' => self::DICT], function (ZipArchive $z): void {
            $z->addFromString('spa50x_30x_de_v749.xml', self::DICT);   // a valid dictionary: only the link mark refuses it
            $z->setExternalAttributesName('spa50x_30x_de_v749.xml', ZipArchive::OPSYS_UNIX, (0120777 << 16));
        });
        $r = PhoneLocaleService::install([['name' => 'x.zip', 'path' => $zip]], $this->dir);
        $this->assertSame([], $r['installed']);
        $this->assertSame('keep', file_get_contents($outside), 'the link in the folder is not written through');
        $this->assertFileDoesNotExist($this->dir . '/spa50x_30x_de_v749.xml');

        // Nor deleted through, nor listed.
        $this->assertFalse(PhoneLocaleService::delete('spa50x_30x_fr_v749.xml', $this->dir));
        $this->assertFileExists($outside);
        $this->assertSame([], PhoneLocaleService::installed($this->dir));
    }

    public function testOnlyRealDictionariesAndFontsAreKept(): void
    {
        $uploads = [
            // XML with entities: refused before it is parsed.
            ['name' => 'spa50x_30x_de_v749.xml', 'path' => $this->file('<?xml version="1.0"?><!DOCTYPE p [<!ENTITY a "aaaa">]><phrases>&a;</phrases>')],
            ['name' => 'spa50x_30x_fr_v749.xml', 'path' => $this->file('<phrases><phrase i="1" t="x"></phrases>')],   // not well-formed
            ['name' => 'spa50x_30x_nl_v749.xml', 'path' => $this->file('')],
            ['name' => 'zh-CN_88xx-11.3.7.ttf', 'path' => $this->file('<?php echo 1; ?>')],                             // not a font
            ['name' => 'spa50x_30x_pt_v749.xml', 'path' => $this->file('<phrases>' . str_repeat('x', CiscoSpaLocales::MAX_BYTES) . '</phrases>')],
            ['name' => 'spa50x_30x_it_v749.xml.php', 'path' => $this->file(self::DICT)],
            ['name' => '.htaccess', 'path' => $this->file('SetHandler application/x-httpd-php')],
            // A plain file with a folder in its name keeps only its own name.
            ['name' => '../../spa50x_30x_it_v749.xml', 'path' => $this->file(self::DICT)],
        ];
        $r = PhoneLocaleService::install($uploads, $this->dir);
        $this->assertSame(['spa50x_30x_it_v749.xml'], $r['installed']);
        $this->assertCount(7, $r['skipped']);
        $this->assertSame(['spa50x_30x_it_v749.xml'], $this->folder());
    }

    public function testAZipThatLiesAboutItsSizeIsReadOnlyUpToTheLimit(): void
    {
        $zip = $this->zip(['spa50x_30x_it_v749.xml' => '<phrases>' . str_repeat(' ', CiscoSpaLocales::MAX_BYTES + 10) . '</phrases>']);
        $r = PhoneLocaleService::install([['name' => 'x.zip', 'path' => $zip]], $this->dir);
        $this->assertSame([], $r['installed']);
        $this->assertSame([], $this->folder());
    }

    public function testDamagedOrHugeArchivesAndAnUnusableFolderAreRefused(): void
    {
        $bad = $this->file('not a zip');
        try {
            PhoneLocaleService::install([['name' => 'x.zip', 'path' => $bad]], $this->dir);
            $this->fail('a damaged zip must be refused');
        } catch (\Exception $e) {
            $this->assertSame(t('phones.locales_err_zip'), $e->getMessage());
        }

        $many = [];
        for ($i = 0; $i <= PhoneLocaleService::MAX_ZIP_ENTRIES; $i++) {
            $many['f' . $i . '.txt'] = '';
        }
        try {
            PhoneLocaleService::install([['name' => 'x.zip', 'path' => $this->zip($many)]], $this->dir);
            $this->fail('too many entries must be refused');
        } catch (\Exception $e) {
            $this->assertSame(t('phones.locales_err_zip'), $e->getMessage());
        }

        // The folder itself a link: nothing is written.
        $real = $this->root . '/elsewhere';
        mkdir($real);
        $linked = $this->root . '/linked';
        symlink($real, $linked);
        try {
            PhoneLocaleService::install([['name' => 'spa50x_30x_it_v749.xml', 'path' => $this->file(self::DICT)]], $linked);
            $this->fail('a linked folder must be refused');
        } catch (\Exception $e) {
            $this->assertSame(t('phones.locales_err_dir'), $e->getMessage());
        }
        $this->assertSame(['.', '..'], scandir($real));
    }

    public function testDeleteRemovesOneLanguageFileAndNothingElse(): void
    {
        PhoneLocaleService::install([['name' => 'spa50x_30x_it_v749.xml', 'path' => $this->file(self::DICT)]], $this->dir);
        file_put_contents($this->dir . '/notes.txt', 'keep');
        file_put_contents($this->root . '/tftp/spa50x_30x_de_v749.xml', 'keep');

        $this->assertFalse(PhoneLocaleService::delete('notes.txt', $this->dir));
        $this->assertFalse(PhoneLocaleService::delete('../spa50x_30x_de_v749.xml', $this->dir));
        $this->assertFalse(PhoneLocaleService::delete('spa50x_30x_de_v749.xml', $this->dir), 'not in the folder');
        $this->assertTrue(PhoneLocaleService::delete('spa50x_30x_it_v749.xml', $this->dir));
        $this->assertSame(['notes.txt'], $this->folder());
        $this->assertFileExists($this->root . '/tftp/spa50x_30x_de_v749.xml');
    }

    public function testUtf16DoctypeAndOversizedMppXmlAreRefused(): void
    {
        $utf16Doctype = "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE p [<!ENTITY a "x">]><phrases>&a;</phrases>', 'UTF-16LE', 'UTF-8');
        $this->assertFalse(PhoneLocaleService::validContent('spa50x_30x_it_v749.xml', $utf16Doctype));

        $hugeMppXml = '<phrases>' . str_repeat('x', PhoneLocaleService::MAX_XML_BYTES + 16) . '</phrases>';
        $r = PhoneLocaleService::install([
            ['name' => 'spa50x_30x_it_v749.xml', 'path' => $this->file($utf16Doctype)],
            ['name' => 'it-IT_88xx-11.3.7.xml', 'path' => $this->file($hugeMppXml)],
        ], $this->dir);
        $this->assertSame([], $r['installed']);
        $this->assertCount(2, $r['skipped']);
        $this->assertSame([], $this->folder());
    }
}
