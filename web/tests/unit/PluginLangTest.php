<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';

final class PluginLangTest extends TestCase
{
    private string $tmpDir;
    private mixed $prevLang = null;

    protected function setUp(): void
    {
        $this->prevLang = $GLOBALS['AIPBX_REQUEST_LANGUAGE'] ?? null;
        $this->tmpDir = sys_get_temp_dir() . '/aipbx_plugin_lang_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/lang', 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->prevLang === null) {
            unset($GLOBALS['AIPBX_REQUEST_LANGUAGE']);
        } else {
            $GLOBALS['AIPBX_REQUEST_LANGUAGE'] = $this->prevLang;
        }
        unset($GLOBALS['AIPBX_PLUGIN_LANG_DIRS']['demo-i18n']);
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            }
        }
        @rmdir($dir);
    }

    public function testPtAndNamespacedTResolvePluginJsonWithFallbacks(): void
    {
        file_put_contents($this->tmpDir . '/lang/en.json', json_encode([
            'name' => 'Demo Plugin',
            'only_en' => 'English only value',
            'demo-i18n.tab' => 'Overview',
        ]));
        file_put_contents($this->tmpDir . '/lang/tr.json', json_encode([
            'name' => 'Demo Eklenti',
            'tab' => 'Genel Bakış',
            'common.save' => 'HIJACKED',
        ], JSON_UNESCAPED_UNICODE));

        registerPluginLangDir('demo-i18n', $this->tmpDir . '/lang');
        $GLOBALS['AIPBX_REQUEST_LANGUAGE'] = 'tr';

        self::assertSame('Demo Eklenti', pt('demo-i18n', 'name'));
        self::assertSame('English only value', pt('demo-i18n', 'only_en'));
        self::assertSame('Fallback', pt('demo-i18n', 'missing_key', 'Fallback'));

        // Namespaced t() works for both hyphenated and underscored plugin prefixes
        self::assertSame('Genel Bakış', t('demo-i18n.tab', 'Fallback'));
        self::assertSame('Genel Bakış', t('demo_i18n.tab', 'Fallback'));
        self::assertSame('English only value', t('demo-i18n.only_en', 'Fallback'));

        // Core portal strings can NEVER be overridden by a plugin
        self::assertNotSame('HIJACKED', t('common.save'));
    }

    public function testLocalizeTextPrefersLangJsonThenLegacyI18nThenFallback(): void
    {
        file_put_contents($this->tmpDir . '/lang/de.json', json_encode([
            'name' => 'JSON Deutsch',
        ]));
        file_put_contents($this->tmpDir . '/lang/en.json', json_encode([
            'description' => 'JSON English description',
        ]));

        registerPluginLangDir('demo-i18n', $this->tmpDir . '/lang');

        self::assertSame(
            'JSON Deutsch',
            PluginManager::localizeText('demo-i18n', 'name', ['de' => 'Legacy Deutsch'], 'Base Name', 'de')
        );
        self::assertSame(
            'Legacy Türk',
            PluginManager::localizeText('demo-i18n', 'name', ['tr' => 'Legacy Türk'], 'Base Name', 'tr')
        );
        self::assertSame(
            'JSON English description',
            PluginManager::localizeText('demo-i18n', 'description', null, 'Base Desc', 'fr')
        );
        self::assertSame(
            'Base Desc',
            PluginManager::localizeText('demo-i18n', 'missing', null, 'Base Desc', 'fr')
        );
    }

    public function testSymlinkedLangFileIsRefused(): void
    {
        $outside = sys_get_temp_dir() . '/aipbx_outside_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($outside, json_encode(['secret' => 'leaked']));
        @symlink($outside, $this->tmpDir . '/lang/fr.json');

        registerPluginLangDir('demo-i18n', $this->tmpDir . '/lang');
        $GLOBALS['AIPBX_REQUEST_LANGUAGE'] = 'fr';

        self::assertSame([], pluginLangStrings('demo-i18n', 'fr'));
        self::assertSame('safe', pt('demo-i18n', 'secret', 'safe'));
        @unlink($outside);
    }
}
