<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/SystemUpdateService.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginManager.php';

final class SystemUpdateServiceTest extends TestCase
{
    private string $tmpDir = '';
    private string $keyBefore = '';
    private string|false $customDirBefore = false;
    private string $catalogSettingBefore = '0';
    private string $catalogWatermarkBefore = '0';
    private string $catalogNextWatermarkBefore = '0';
    private string $secretKey = '';
    /** @var array<string, string|null> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-su-test-' . bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0750, true);
        $this->customDirBefore = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        $this->catalogSettingBefore = (string) getSystemSetting('plugins_community_catalog', '0');
        $this->catalogWatermarkBefore = (string) getSystemSetting('plugins_catalog_min_generated', '0');
        $this->catalogNextWatermarkBefore = (string) getSystemSetting('plugins_catalog_next_min_generated', '0');
        setSystemSetting('plugins_catalog_min_generated', '0');
        setSystemSetting('plugins_catalog_next_min_generated', '0');
        PluginManager::$catalogChannelOverride = null;
        PluginCatalogClient::$installedNextBuildOverride = null;
        $this->keyBefore = PluginManager::$catalogKey;

        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        PluginManager::$catalogKey = base64_encode(sodium_crypto_sign_publickey($pair));
        PluginManager::$fetch = fn(string $url): ?string => $this->files[basename($url)] ?? null;
        PrivHelper::$fake = static fn(array $args): array => ['success' => true, 'output' => 'ok'];
    }

    protected function tearDown(): void
    {
        PluginManager::$fetch = null;
        PluginManager::$catalogChannelOverride = null;
        PluginCatalogClient::$installedNextBuildOverride = null;
        PluginManager::$catalogKey = $this->keyBefore;
        PrivHelper::$fake = null;
        setSystemSetting('plugins_community_catalog', $this->catalogSettingBefore);
        setSystemSetting('plugins_catalog_min_generated', $this->catalogWatermarkBefore);
        setSystemSetting('plugins_catalog_next_min_generated', $this->catalogNextWatermarkBefore);
        putenv($this->customDirBefore === false ? 'AIPBX_CUSTOM_PLUGINS_DIR' : 'AIPBX_CUSTOM_PLUGINS_DIR=' . $this->customDirBefore);
        PluginManager::resetCache();
        try {
            $db = getDB();
            $db->prepare("DELETE FROM sys_plugins WHERE slug IN ('cli-sample', 'cli-sample-two', 'cli-sample-three', 'cli-sample-broken', 'cli-sample-future')")->execute();
            $db->prepare("DELETE FROM sys_plugin_settings WHERE plugin_slug IN ('cli-sample', 'cli-sample-two', 'cli-sample-broken', 'cli-sample-future')")->execute();
        } catch (\Throwable $e) {
        }
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    public function testValidatePolicyAcceptsValidSchedulesAndRejectsBadInputs(): void
    {
        $valid = SystemUpdateService::validatePolicy([
            'frequency'      => 'weekly',
            'time'           => '04:15',
            'weekday'        => '2',
            'monthday'       => '15',
            'update_os'      => '1',
            'update_aipbx'   => '0',
            'update_plugins' => true,
            'calls_policy'   => 'wait',
            'auto_reload'    => '1',
        ]);
        $this->assertSame([
            'frequency'      => 'weekly',
            'hour'           => 4,
            'minute'         => 15,
            'weekday'        => 2,
            'monthday'       => 15,
            'update_os'      => 1,
            'update_aipbx'   => 0,
            'update_plugins' => 1,
            'calls_policy'   => 'wait',
            'auto_reload'    => 1,
        ], $valid);

        $base = SystemUpdateService::defaultPolicy();
        foreach ([
            ['frequency' => 'hourly'],
            ['calls_policy' => 'force'],
            ['hour' => '24'],
            ['minute' => '60'],
            ['weekday' => '7'],
            ['monthday' => '29'],
            ['update_os' => '2'],
            ['time' => '25:00'],
        ] as $override) {
            $input = array_replace($base, $override);
            if (isset($override['time'])) {
                unset($input['hour'], $input['minute']);
            }
            $this->assertNull(SystemUpdateService::validatePolicy($input), json_encode($override));
        }
    }

    public function testIsAbandonedDetectsStaleRunningJob(): void
    {
        $now = 1765000000;
        $stale = ['state' => 'running', 'updated_at' => date('c', $now - 4000)];
        $fresh = ['state' => 'running', 'updated_at' => date('c', $now - 60)];
        $this->assertTrue(SystemUpdateService::isAbandoned($stale, $now, false));
        $this->assertFalse(SystemUpdateService::isAbandoned($stale, $now, true));
        $this->assertFalse(SystemUpdateService::isAbandoned($fresh, $now, false));
        $this->assertFalse(SystemUpdateService::isAbandoned(['state' => 'done', 'updated_at' => date('c', $now - 9000)], $now, false));
    }

    private function buildSignedPluginZip(string $slug, string $version, ?string $requiresAipbx = null): string
    {
        $zipFile = $this->tmpDir . "/{$slug}-{$version}.zip";
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $manifest = [
            'slug'        => $slug,
            'name'        => 'CLI Sample Plugin',
            'version'     => $version,
            'author'      => 'AiPBX Test',
            'type'        => 'community',
            'description' => 'Sample plugin for scheduled catalog upgrade test.',
        ];
        if ($requiresAipbx !== null && $requiresAipbx !== '') {
            $manifest['requires_aipbx'] = $requiresAipbx;
        }
        $zip->addFromString("{$slug}/plugin.json", json_encode($manifest, JSON_PRETTY_PRINT));
        $zip->close();
        return (string) file_get_contents($zipFile);
    }

    private function publishCatalog(array $plugins, int $generated): void
    {
        $payload = json_encode(['generated' => $generated, 'expires' => time() + 86400, 'plugins' => $plugins]);
        $sig = base64_encode(sodium_crypto_sign_detached((string) $payload, $this->secretKey));
        $this->files['catalog.signed.json'] = json_encode([
            'payload'   => base64_encode((string) $payload),
            'signature' => $sig,
        ]);
    }

    public function testCliCatalogUpdaterUpgradesInstalledPluginAndRespectsRequiresAipbx(): void
    {
        $customDir = $this->tmpDir . '/custom';
        mkdir($customDir . '/cli-sample', 0750, true);
        file_put_contents($customDir . '/cli-sample/plugin.json', json_encode([
            'slug' => 'cli-sample', 'name' => 'CLI Sample Plugin', 'version' => '1.0.0', 'author' => 'Test',
        ]));
        getDB()->prepare(
            "INSERT INTO sys_plugins (slug, name, version, source, origin, enabled) VALUES ('cli-sample', 'CLI Sample Plugin', '1.0.0', 'custom', 'catalog', 1)"
        )->execute();
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
        PluginManager::resetCache();

        // Off when community catalog setting is disabled
        setSystemSetting('plugins_community_catalog', '0');
        $offRes = PluginManager::updateInstalledCatalogPluginsCli(true);
        $this->assertFalse($offRes['enabled']);

        // Enable catalog and upgrade 1.0.0 -> 1.1.0
        setSystemSetting('plugins_community_catalog', '1');
        $zip11 = $this->buildSignedPluginZip('cli-sample', '1.1.0');
        $sha11 = hash('sha256', $zip11);
        $asset11 = "cli-sample-{$sha11}.zip";
        $this->files[$asset11] = $zip11;
        $this->publishCatalog([[
            'slug'    => 'cli-sample',
            'name'    => 'CLI Sample Plugin',
            'version' => '1.1.0',
            'sha256'  => $sha11,
            'asset'   => $asset11,
        ]], 100);

        $upRes = PluginManager::updateInstalledCatalogPluginsCli(true);
        $this->assertTrue($upRes['enabled']);
        $this->assertSame([], $upRes['errors']);
        $this->assertCount(1, $upRes['updated']);
        $this->assertSame('1.1.0', $upRes['updated'][0]['to']);

        // Skip 1.2.0 if requires_aipbx exceeds current version (unless running in 'dev')
        if (AIPBX_VERSION !== 'dev') {
            $zip12 = $this->buildSignedPluginZip('cli-sample', '1.2.0');
            $sha12 = hash('sha256', $zip12);
            $asset12 = "cli-sample-{$sha12}.zip";
            $this->files[$asset12] = $zip12;
            $this->publishCatalog([[
                'slug'           => 'cli-sample',
                'name'           => 'CLI Sample Plugin',
                'version'        => '1.2.0',
                'requires_aipbx' => '99.99.99',
                'sha256'         => $sha12,
                'asset'          => $asset12,
            ]], 200);

            $skipRes = PluginManager::updateInstalledCatalogPluginsCli(true);
            $this->assertSame([], $skipRes['errors']);
            $this->assertCount(1, $skipRes['skipped']);
            $this->assertSame('requires_aipbx', $skipRes['skipped'][0]['reason']);
        }
    }

    public function testCatalogDoesNotReplaceAPluginThatWasNotInstalledFromIt(): void
    {
        $customDir = $this->tmpDir . '/custom';
        foreach (['cli-sample' => 'upload', 'cli-sample-two' => '', 'cli-sample-three' => 'catalog'] as $slug => $origin) {
            mkdir($customDir . '/' . $slug, 0750, true);
            file_put_contents($customDir . '/' . $slug . '/plugin.json', json_encode([
                'slug' => $slug, 'name' => 'Plugin ' . $slug, 'version' => '1.0.0', 'author' => 'Test',
            ]));
            getDB()->prepare("INSERT INTO sys_plugins (slug, name, version, source, origin, enabled) VALUES (?, ?, '1.0.0', 'custom', ?, 1)")
                ->execute([$slug, 'Plugin ' . $slug, $origin]);
        }
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
        setSystemSetting('plugins_community_catalog', '1');
        PluginManager::resetCache();
        $entries = [];
        foreach (['cli-sample', 'cli-sample-two', 'cli-sample-three'] as $slug) {
            $zip = $this->buildSignedPluginZip($slug, '2.0.0');
            $sha = hash('sha256', $zip);
            $this->files["{$slug}-{$sha}.zip"] = $zip;
            $entries[] = ['slug' => $slug, 'name' => 'Same slug, other author', 'version' => '2.0.0', 'sha256' => $sha, 'asset' => "{$slug}-{$sha}.zip"];
        }
        $this->publishCatalog($entries, 300);

        $res = PluginManager::updateInstalledCatalogPluginsCli(true);
        $this->assertSame([], $res['errors']);
        $this->assertSame(['cli-sample-three'], array_column($res['updated'], 'slug'), 'only the plugin that came from the catalog follows it');
        $versions = getDB()->query("SELECT slug, version FROM sys_plugins WHERE slug LIKE 'cli-sample%' ORDER BY slug")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame('1.0.0', $versions['cli-sample']);
        $this->assertSame('1.0.0', $versions['cli-sample-two']);
        $this->assertSame('2.0.0', $versions['cli-sample-three']);
        $this->assertSame('catalog', getDB()->query("SELECT origin FROM sys_plugins WHERE slug = 'cli-sample-three'")->fetchColumn());

        // The plugins page still offers the update, flagged so that it asks first.
        $merged = PluginCatalogClient::mergeWithCatalog(PluginManager::allPlugins(), PluginManager::communityCatalog());
        $bySlug = array_column($merged, null, 'slug');
        $this->assertSame('2.0.0', $bySlug['cli-sample']['catalog_update'] ?? null);
        $this->assertTrue($bySlug['cli-sample']['catalog_update_unverified'] ?? false);
        $this->assertTrue($bySlug['cli-sample-two']['catalog_update_unverified'] ?? false);
    }

    public function testUpdateAllFromCatalogUpgradesAllInstalledPluginsAndReportsPartialResults(): void
    {
        $customDir = $this->tmpDir . '/custom';
        foreach (['cli-sample', 'cli-sample-two', 'cli-sample-broken'] as $slug) {
            mkdir($customDir . '/' . $slug, 0750, true);
            file_put_contents($customDir . '/' . $slug . '/plugin.json', json_encode([
                'slug' => $slug, 'name' => 'Plugin ' . $slug, 'version' => '1.0.0', 'author' => 'Test',
            ]));
            getDB()->prepare(
                "INSERT INTO sys_plugins (slug, name, version, source, origin, enabled) VALUES (?, ?, '1.0.0', 'custom', 'catalog', 1)"
            )->execute([$slug, 'Plugin ' . $slug]);
        }
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
        PluginManager::resetCache();

        $_SESSION['csrf_token'] = 'test-batch-csrf-token';
        $badCsrf = PluginManager::updateAllFromCatalog('wrong-token');
        $this->assertFalse($badCsrf['success']);

        setSystemSetting('plugins_community_catalog', '0');
        $disabledRes = PluginManager::updateAllFromCatalog('test-batch-csrf-token');
        $this->assertFalse($disabledRes['success']);
        $this->assertStringContainsString('Enable the community plugin catalog first', (string) ($disabledRes['error'] ?? ''));

        setSystemSetting('plugins_community_catalog', '1');
        $zipOne = $this->buildSignedPluginZip('cli-sample', '1.1.0');
        $shaOne = hash('sha256', $zipOne);
        $assetOne = "cli-sample-{$shaOne}.zip";
        $this->files[$assetOne] = $zipOne;

        $zipTwo = $this->buildSignedPluginZip('cli-sample-two', '1.2.0');
        $shaTwo = hash('sha256', $zipTwo);
        $assetTwo = "cli-sample-two-{$shaTwo}.zip";
        $this->files[$assetTwo] = $zipTwo;

        $this->publishCatalog([
            ['slug' => 'cli-sample', 'name' => 'Plugin cli-sample', 'version' => '1.1.0', 'sha256' => $shaOne, 'asset' => $assetOne],
            ['slug' => 'cli-sample-two', 'name' => 'Plugin cli-sample-two', 'version' => '1.2.0', 'sha256' => $shaTwo, 'asset' => $assetTwo],
        ], 300);

        $allOk = PluginManager::updateAllFromCatalog('test-batch-csrf-token');
        $this->assertTrue($allOk['success']);
        $this->assertSame('', $allOk['error'] ?? '');
        $this->assertStringContainsString('Updated 2 plugin(s):', (string) ($allOk['message'] ?? ''));
        $this->assertStringContainsString('cli-sample (1.0.0 -> 1.1.0)', (string) ($allOk['message'] ?? ''));
        $this->assertStringContainsString('cli-sample-two (1.0.0 -> 1.2.0)', (string) ($allOk['message'] ?? ''));

        $noneLeft = PluginManager::updateAllFromCatalog('test-batch-csrf-token');
        $this->assertTrue($noneLeft['success']);
        $this->assertSame('All installed community plugins are already up to date.', $noneLeft['message'] ?? '');

        if (AIPBX_VERSION !== 'dev') {
            mkdir($customDir . '/cli-sample-future', 0750, true);
            file_put_contents($customDir . '/cli-sample-future/plugin.json', json_encode([
                'slug' => 'cli-sample-future', 'name' => 'Plugin cli-sample-future', 'version' => '1.0.0', 'author' => 'Test',
            ]));
            getDB()->prepare(
                "INSERT INTO sys_plugins (slug, name, version, source, origin, enabled) VALUES ('cli-sample-future', 'Plugin cli-sample-future', '1.0.0', 'custom', 'catalog', 1)"
            )->execute();
            PluginManager::resetCache();

            $zipOneNext = $this->buildSignedPluginZip('cli-sample', '1.2.0');
            $shaOneNext = hash('sha256', $zipOneNext);
            $assetOneNext = "cli-sample-{$shaOneNext}.zip";
            $this->files[$assetOneNext] = $zipOneNext;

            $badSha = str_repeat('a', 64);
            $this->files["cli-sample-broken-{$badSha}.zip"] = 'corrupt-zip-bytes';

            $futureZip = $this->buildSignedPluginZip('cli-sample-future', '2.0.0');
            $futureSha = hash('sha256', $futureZip);

            $this->publishCatalog([
                ['slug' => 'cli-sample', 'name' => 'Plugin cli-sample', 'version' => '1.2.0', 'sha256' => $shaOneNext, 'asset' => $assetOneNext],
                ['slug' => 'cli-sample-broken', 'name' => 'Plugin cli-sample-broken', 'version' => '1.1.0', 'sha256' => $badSha, 'asset' => "cli-sample-broken-{$badSha}.zip"],
                ['slug' => 'cli-sample-future', 'name' => 'Plugin cli-sample-future', 'version' => '2.0.0', 'requires_aipbx' => '99.99.99', 'sha256' => $futureSha, 'asset' => "cli-sample-future-{$futureSha}.zip"],
            ], 400);

            $withCat = PluginManager::withCatalog(PluginManager::allPlugins(), true);
            $bySlug = [];
            foreach ($withCat as $row) {
                $bySlug[$row['slug']] = $row;
            }
            $this->assertSame('99.99.99', $bySlug['cli-sample-future']['catalog_update_requires_aipbx'] ?? '');

            $partial = PluginManager::updateAllFromCatalog('test-batch-csrf-token');
            $this->assertFalse($partial['success']);
            $this->assertStringContainsString('Updated 1 plugin(s): cli-sample (1.1.0 -> 1.2.0)', (string) ($partial['message'] ?? ''));
            $this->assertStringContainsString('Skipped 1 requiring a newer AiPBX version: cli-sample-future (AiPBX >= 99.99.99)', (string) ($partial['message'] ?? ''));
            $this->assertStringContainsString('Failed to update 1 plugin(s): cli-sample-broken:', (string) ($partial['error'] ?? ''));
        }
    }

    public function testUpdateChannelValidationPersistenceAndPrivDispatch(): void
    {
        $this->assertSame('stable', SystemUpdateService::validateChannel('stable'));
        $this->assertSame('next', SystemUpdateService::validateChannel(' next '));
        foreach (['', 'main', 'nightly', '../next', 'next;id', 'STABLE'] as $bad) {
            $this->assertNull(SystemUpdateService::validateChannel($bad), $bad);
        }

        // Missing file -> stable
        $missing = $this->tmpDir . '/no-channel';
        $this->assertSame('stable', SystemUpdateService::channel($missing));

        // Regular file with next -> next; garbage -> stable
        $chFile = $this->tmpDir . '/update-channel';
        file_put_contents($chFile, "next\n");
        $this->assertSame('next', SystemUpdateService::channel($chFile));
        file_put_contents($chFile, "other\n");
        $this->assertSame('stable', SystemUpdateService::channel($chFile));

        // Symlink refused -> falls back to stable
        $symTarget = $this->tmpDir . '/sym-target';
        file_put_contents($symTarget, "next\n");
        $symFile = $this->tmpDir . '/update-channel-link';
        symlink($symTarget, $symFile);
        $this->assertSame('stable', SystemUpdateService::channel($symFile));

        // setChannel dispatches update channel + check via PrivHelper
        $calls = [];
        PrivHelper::$fake = static function (array $args) use (&$calls): array {
            $calls[] = $args;
            return ['success' => true, 'output' => 'ok'];
        };
        $badRes = SystemUpdateService::setChannel('invalid');
        $this->assertFalse($badRes['success']);
        $this->assertSame([], $calls);

        $okRes = SystemUpdateService::setChannel('next');
        $this->assertTrue($okRes['success']);
        $this->assertSame('next', $okRes['channel']);
        $this->assertSame(['update', 'channel', 'next'], $calls[0]);
        $this->assertSame(['update', 'check'], $calls[1]);
    }

    public function testCommunityCatalogSeparatesStableAndNextChannelsAndWatermarks(): void
    {
        $customDir = $this->tmpDir . '/custom-ch';
        mkdir($customDir, 0750, true);
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
        setSystemSetting('plugins_community_catalog', '1');
        PluginManager::resetCache();

        $sign = function (array $payload): string {
            $json = (string) json_encode($payload);
            $sig = base64_encode(sodium_crypto_sign_detached($json, $this->secretKey));
            return (string) json_encode(['payload' => base64_encode($json), 'signature' => $sig]);
        };

        $shaA = hash('sha256', 'stable-zip');
        $shaB = hash('sha256', 'next-zip');
        $byUrl = [
            PluginManager::CATALOG_BASE . 'catalog.signed.json' => $sign([
                'generated' => 500,
                'expires'   => time() + 86400,
                'channel'   => 'stable',
                'plugins'   => [['slug' => 'cli-sample', 'name' => 'Stable Sample', 'version' => '1.0.0', 'sha256' => $shaA, 'asset' => "cli-sample-{$shaA}.zip"]],
            ]),
            PluginManager::CATALOG_NEXT_BASE . 'catalog.signed.json' => $sign([
                'generated' => 900,
                'expires'   => time() + 86400,
                'channel'   => 'next',
                'plugins'   => [['slug' => 'cli-sample', 'name' => 'Next Sample', 'version' => '1.1.0', 'sha256' => $shaB, 'asset' => "cli-sample-{$shaB}.zip"]],
            ]),
        ];
        PluginManager::$fetch = static fn(string $url): ?string => $byUrl[$url] ?? null;

        // Fetch next catalog first (higher generated timestamp = 900)
        PluginManager::$catalogChannelOverride = 'next';
        $nextCat = PluginManager::communityCatalog(true);
        $this->assertArrayHasKey('cli-sample', $nextCat);
        $this->assertSame('1.1.0', $nextCat['cli-sample']['version']);

        // Switching back to stable (lower generated = 500) must NOT be blocked by next's watermark
        PluginManager::$catalogChannelOverride = 'stable';
        $stableCat = PluginManager::communityCatalog(true);
        $this->assertArrayHasKey('cli-sample', $stableCat);
        $this->assertSame('1.0.0', $stableCat['cli-sample']['version']);

        // Cross-channel replay: serving a next-signed payload on the stable URL MUST be refused
        $byUrl[PluginManager::CATALOG_BASE . 'catalog.signed.json'] = $sign([
            'generated' => 1200,
            'expires'   => time() + 86400,
            'channel'   => 'next',
            'plugins'   => [['slug' => 'cli-sample', 'name' => 'Replayed Next', 'version' => '2.0.0', 'sha256' => $shaB, 'asset' => "cli-sample-{$shaB}.zip"]],
        ]);
        $afterReplay = PluginManager::communityCatalog(true);
        // Refused replay falls back to cached verified stable catalog (1.0.0), never 2.0.0
        $this->assertSame('1.0.0', $afterReplay['cli-sample']['version']);
    }

    public function testRebootPolicyValidationDetectionAndPrivDispatch(): void
    {
        $valid = SystemUpdateService::validateRebootPolicy([
            'mode'         => 'once',
            'time'         => '04:15',
            'weekday'      => '3',
            'calls_policy' => 'wait',
        ]);
        $this->assertSame([
            'mode'         => 'once',
            'hour'         => 4,
            'minute'       => 15,
            'weekday'      => 3,
            'calls_policy' => 'wait',
        ], $valid);

        $base = SystemUpdateService::defaultRebootPolicy();
        foreach ([
            ['mode' => 'monthly'],
            ['mode' => 'immediate'],
            ['calls_policy' => 'force'],
            ['hour' => '24'],
            ['minute' => '60'],
            ['weekday' => '7'],
            ['time' => '25:00'],
        ] as $override) {
            $input = array_replace($base, $override);
            if (isset($override['time'])) {
                unset($input['hour'], $input['minute']);
            }
            $this->assertNull(SystemUpdateService::validateRebootPolicy($input), (string) json_encode($override));
        }

        // Reboot required file detection rejects missing and symlinks
        $missing = $this->tmpDir . '/no-reboot';
        $this->assertFalse(SystemUpdateService::rebootRequired($missing));
        $realFlag = $this->tmpDir . '/reboot-required';
        file_put_contents($realFlag, "*** System restart required ***\n");
        $this->assertTrue(SystemUpdateService::rebootRequired($realFlag));
        $symFlag = $this->tmpDir . '/reboot-symlink';
        symlink($realFlag, $symFlag);
        $this->assertFalse(SystemUpdateService::rebootRequired($symFlag));

        // Package list sanitization and deduplication
        $pkgsFile = $this->tmpDir . '/reboot-required.pkgs';
        file_put_contents($pkgsFile, "linux-image-6.14.0-1-generic\nlibc6\nlibc6\n../evil pkg\n;id\nopenssl\n");
        $this->assertSame(['linux-image-6.14.0-1-generic', 'libc6', 'openssl'], SystemUpdateService::rebootPackages($pkgsFile));

        // Pre-boot stale reboot-status is ignored; post-boot status is returned
        $stFile = $this->tmpDir . '/reboot-status.json';
        $bootEpoch = 1765001000;
        file_put_contents($stFile, json_encode(['state' => 'rebooting', 'step' => 'Old', 'updated_at' => date('c', $bootEpoch - 60)]));
        $this->assertNull(SystemUpdateService::rebootStatus($stFile, $bootEpoch));
        file_put_contents($stFile, json_encode(['state' => 'waiting', 'step' => 'Waiting', 'updated_at' => date('c', $bootEpoch + 60)]));
        $this->assertSame('waiting', SystemUpdateService::rebootStatus($stFile, $bootEpoch)['state'] ?? null);

        // saveRebootPolicy and rebootNow dispatch through PrivHelper
        $calls = [];
        PrivHelper::$fake = static function (array $args) use (&$calls): array {
            $calls[] = $args;
            return ['success' => true, 'output' => 'ok'];
        };

        $saveOk = SystemUpdateService::saveRebootPolicy([
            'mode'         => 'daily',
            'hour'         => '4',
            'minute'       => '30',
            'weekday'      => '0',
            'calls_policy' => 'wait',
        ]);
        $this->assertTrue($saveOk['success']);
        $this->assertSame(['update', 'reboot-policy', 'daily', '4', '30', '0', 'wait'], $calls[0]);

        // rebootNow refuses when flag absent, dispatches when present
        $noNeed = SystemUpdateService::rebootNow($missing);
        $this->assertFalse($noNeed['success']);
        $this->assertCount(1, $calls);

        $goRes = SystemUpdateService::rebootNow($realFlag);
        $this->assertTrue($goRes['success']);
        $this->assertSame(['update', 'reboot'], $calls[1]);
    }

    public function testInstalledNextBuildSatisfiesNextMinorRequiresAipbx(): void
    {
        $chanFile = $this->tmpDir . '/update-channel';
        $statusFile = $this->tmpDir . '/update-status.json';
        $checkFile = $this->tmpDir . '/update-check.json';

        // Stable channel is never treated as a next build
        file_put_contents($chanFile, "stable\n");
        file_put_contents($statusFile, json_encode(['state' => 'done', 'to' => 'next@abc12345']));
        $this->assertFalse(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile));

        // Switched to next channel but still on stable core (not yet updated) -> false
        file_put_contents($chanFile, "next\n");
        file_put_contents($statusFile, json_encode(['state' => 'done', 'to' => 'v1.86.0']));
        file_put_contents($checkFile, json_encode([
            'ok' => true, 'channel' => 'next', 'available' => true, 'current_commit' => '11111111', 'latest' => 'next@22222222',
        ]));
        $this->assertFalse(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile));

        // Actually upgraded to next@<sha> -> true
        file_put_contents($statusFile, json_encode(['state' => 'done', 'to' => 'next@d7e486b9']));
        $this->assertTrue(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile));

        // Manual git checkout next + check shows up to date on next@<commit> -> true even without status file
        unlink($statusFile);
        file_put_contents($checkFile, json_encode([
            'ok' => true, 'channel' => 'next', 'available' => false, 'current_commit' => 'd7e486b9', 'latest' => 'next@d7e486b9',
        ]));
        $this->assertTrue(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile));

        // Manual git checkout next + install.sh --upgrade persists installed-build.json: stays true even after origin/next advances
        $buildFile = $this->tmpDir . '/installed-build.json';
        file_put_contents($checkFile, json_encode([
            'ok' => true, 'channel' => 'next', 'available' => true, 'current_commit' => 'd7e486b9', 'latest' => 'next@99999999',
        ]));
        $this->assertFalse(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile, $buildFile));
        file_put_contents($buildFile, json_encode([
            'base_version' => AIPBX_VERSION, 'commit' => 'd7e486b9', 'is_next' => true,
        ]));
        $this->assertTrue(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile, $buildFile));
        file_put_contents($chanFile, "stable\n");
        $this->assertFalse(PluginCatalogClient::isInstalledNextBuild($chanFile, $statusFile, $checkFile, $buildFile));
        file_put_contents($chanFile, "next\n");
        unlink($buildFile);

        // Effective version math: 1.86.0 on next satisfies up to 1.87.0, never 1.88.0 / 99.99.99
        $this->assertFalse(PluginCatalogClient::satisfiesRequiresAipbx('1.87.0', '1.86.0', false));
        $this->assertTrue(PluginCatalogClient::satisfiesRequiresAipbx('1.86.0', '1.86.0', false));
        $this->assertTrue(PluginCatalogClient::satisfiesRequiresAipbx('1.87.0', '1.86.0', true));
        $this->assertTrue(PluginCatalogClient::satisfiesRequiresAipbx('1.86.9', '1.86.0', true));
        $this->assertFalse(PluginCatalogClient::satisfiesRequiresAipbx('1.88.0', '1.86.0', true));
        $this->assertFalse(PluginCatalogClient::satisfiesRequiresAipbx('99.99.99', '1.86.0', true));

        // End-to-end catalog upgrade on an installed next build when plugin requires the upcoming minor
        if (preg_match('/^(\d+)\.(\d+)\.\d+/', AIPBX_VERSION, $m)) {
            $nextMinor = $m[1] . '.' . ((int) $m[2] + 1) . '.0';
            $customDir = $this->tmpDir . '/custom';
            mkdir($customDir . '/cli-sample', 0750, true);
            file_put_contents($customDir . '/cli-sample/plugin.json', json_encode([
                'slug' => 'cli-sample', 'name' => 'CLI Sample Plugin', 'version' => '1.0.0', 'author' => 'Test',
            ]));
            getDB()->prepare(
                "INSERT INTO sys_plugins (slug, name, version, source, origin, enabled) VALUES ('cli-sample', 'CLI Sample Plugin', '1.0.0', 'custom', 'catalog', 1)"
            )->execute();
            putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
            setSystemSetting('plugins_community_catalog', '1');
            PluginManager::$catalogChannelOverride = 'next';
            PluginManager::resetCache();

            $zipNext = $this->buildSignedPluginZip('cli-sample', '1.1.0', $nextMinor);
            $shaNext = hash('sha256', $zipNext);
            $assetNext = "cli-sample-{$shaNext}.zip";
            $this->files[$assetNext] = $zipNext;
            $payload = json_encode(['generated' => 500, 'expires' => time() + 86400, 'channel' => 'next', 'plugins' => [[
                'slug'           => 'cli-sample',
                'name'           => 'CLI Sample Plugin',
                'version'        => '1.1.0',
                'requires_aipbx' => $nextMinor,
                'sha256'         => $shaNext,
                'asset'          => $assetNext,
            ]]]);
            $sig = base64_encode(sodium_crypto_sign_detached((string) $payload, $this->secretKey));
            $this->files['catalog.signed.json'] = json_encode(['payload' => base64_encode((string) $payload), 'signature' => $sig]);

            // Before upgrading core to next: skipped & flagged in UI
            PluginCatalogClient::$installedNextBuildOverride = false;
            $mergedBefore = array_column(PluginCatalogClient::mergeWithCatalog(PluginManager::allPlugins(), PluginManager::communityCatalog(true)), null, 'slug');
            $this->assertSame($nextMinor, $mergedBefore['cli-sample']['catalog_update_requires_aipbx'] ?? null);
            $skipRes = PluginManager::updateInstalledCatalogPluginsCli(true);
            $this->assertCount(1, $skipRes['skipped']);

            // On an installed next build: not flagged in UI and upgrades cleanly through PluginArchiveInstaller
            PluginCatalogClient::$installedNextBuildOverride = true;
            $mergedNext = array_column(PluginCatalogClient::mergeWithCatalog(PluginManager::allPlugins(), PluginManager::communityCatalog(true)), null, 'slug');
            $this->assertArrayNotHasKey('catalog_update_requires_aipbx', $mergedNext['cli-sample']);
            $upRes = PluginManager::updateInstalledCatalogPluginsCli(true);
            $this->assertSame([], $upRes['errors']);
            $this->assertSame([], $upRes['skipped']);
            $this->assertCount(1, $upRes['updated']);
            $this->assertSame('1.1.0', $upRes['updated'][0]['to']);
        }
    }
}
