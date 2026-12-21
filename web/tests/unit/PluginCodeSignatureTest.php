<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';

/** bin/webhook_worker.php restarts itself when the plugins' code on disk changes. */
final class PluginCodeSignatureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/aipbx_plugin_sig_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/demo', 0755, true);
        file_put_contents($this->dir . '/demo/plugin.json', '{"slug":"demo","version":"0.1.0"}');
        touch($this->dir . '/demo/plugin.json', 1700000000);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/demo/plugin.json');
        @rmdir($this->dir . '/demo');
        @rmdir($this->dir);
    }

    /** @return array<string, array<string, mixed>> */
    private function manifests(string $version = '0.1.0'): array
    {
        return ['demo' => ['slug' => 'demo', 'version' => $version, 'dir' => $this->dir . '/demo']];
    }

    public function testTheSignatureFollowsTheCodeOnDisk(): void
    {
        $first = PluginManager::codeSignature($this->manifests());
        $this->assertSame($first, PluginManager::codeSignature($this->manifests()), 'nothing changed');

        // The same version uploaded again (a fix during development) is new code too.
        touch($this->dir . '/demo/plugin.json', 1700000060);
        $reuploaded = PluginManager::codeSignature($this->manifests());
        $this->assertNotSame($first, $reuploaded);

        $this->assertNotSame($reuploaded, PluginManager::codeSignature($this->manifests('0.1.1')), 'an update');
        $this->assertNotSame($reuploaded, PluginManager::codeSignature([]), 'a plugin removed');
        $this->assertNotSame($reuploaded, PluginManager::codeSignature($this->manifests() + ['other' => ['version' => '1', 'dir' => '']]), 'a plugin added');
    }

    public function testTheOrderOfDiscoveryDoesNotMatter(): void
    {
        $a = ['a' => ['version' => '1', 'dir' => ''], 'b' => ['version' => '2', 'dir' => '']];
        $this->assertSame(PluginManager::codeSignature($a), PluginManager::codeSignature(array_reverse($a, true)));
    }
}
