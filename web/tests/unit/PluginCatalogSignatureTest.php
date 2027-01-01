<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The community catalog is used only with a valid Ed25519 signature of its exact bytes: the
 * SHA-256 of a package is worth what the list naming it is worth.
 */
final class PluginCatalogSignatureTest extends TestCase
{
    private string $dir;
    private string $secret;
    private string $keyBefore;
    private string|false $dirBefore;
    private string $settingBefore;
    private string $watermarkBefore;
    private string $nextWatermarkBefore;
    /** @var array<string, string|null> */
    private array $files = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/src/core/PluginManager.php';
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->keyBefore = PluginManager::$catalogKey;
        PluginManager::$catalogKey = base64_encode(sodium_crypto_sign_publickey($pair));
        $this->dir = sys_get_temp_dir() . '/aipbx-catalog-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->dirBefore = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->dir);
        $this->settingBefore = (string) getSystemSetting('plugins_community_catalog', '0');
        $this->watermarkBefore = (string) getSystemSetting('plugins_catalog_min_generated', '0');
        setSystemSetting('plugins_community_catalog', '1');
        setSystemSetting('plugins_catalog_min_generated', '0');
        $this->nextWatermarkBefore = (string) getSystemSetting('plugins_catalog_next_min_generated', '0');
        setSystemSetting('plugins_catalog_next_min_generated', '0');
        PluginManager::$fetch = fn(string $url): ?string => $this->files[basename($url)] ?? null;
    }

    protected function tearDown(): void
    {
        PluginManager::$fetch = null;
        PluginManager::$catalogChannelOverride = null;
        setSystemSetting('plugins_catalog_next_min_generated', $this->nextWatermarkBefore);
        PluginManager::$catalogKey = $this->keyBefore;
        setSystemSetting('plugins_community_catalog', $this->settingBefore);
        setSystemSetting('plugins_catalog_min_generated', $this->watermarkBefore);
        putenv($this->dirBefore === false ? 'AIPBX_CUSTOM_PLUGINS_DIR' : 'AIPBX_CUSTOM_PLUGINS_DIR=' . $this->dirBefore);
        PluginManager::resetCache();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * Publish a signed list the way the catalog builder does: "generated", "expires" and, when given,
     * "channel" (a list built before "expires" existed is published with $expires = null).
     */
    private function publish(string $slug, int $generated, ?string $signWith = null, ?string $channel = null, ?int $expires = 0): string
    {
        $payload = ['generated' => $generated];
        if ($expires !== null) {
            $payload['expires'] = $expires === 0 ? time() + 3600 : $expires;
        }
        if ($channel !== null) {
            $payload['channel'] = $channel;
        }
        $payload['plugins'] = [['slug' => $slug, 'version' => '1.0.0', 'sha256' => str_repeat('a', 64)]];
        $json = (string) json_encode($payload);
        $this->files = ['catalog.json' => $json, 'catalog.json.sig' => base64_encode(sodium_crypto_sign_detached($json, $signWith ?? $this->secret))];
        return $json;
    }

    /** @return list<string> the plugins a fresh look at the published catalog lists */
    private function listed(): array
    {
        @touch($this->dir . '/.catalog.json', time() - 7200); // older than the hour the list is kept
        @touch($this->dir . '/.catalog-next.json', time() - 7200);
        clearstatcache();
        PluginManager::resetCache();
        return array_keys(PluginManager::communityCatalog());
    }

    public function testASignedCatalogIsUsed(): void
    {
        $this->publish('signed-one', 100);
        $this->assertSame(['signed-one'], $this->listed());
    }

    public function testSignedEnvelopeDoesNotNeedSeparateMetadataFiles(): void
    {
        $json = $this->publish('envelope', 100);
        $signature = $this->files['catalog.json.sig'];
        $this->files = ['catalog.signed.json' => json_encode([
            'payload' => base64_encode($json), 'signature' => $signature,
        ], JSON_THROW_ON_ERROR)];
        $this->assertSame(['envelope'], $this->listed());

        $this->files['catalog.signed.json'] = json_encode([
            'payload' => base64_encode(str_replace('envelope', 'other-one', $json)), 'signature' => $signature,
        ], JSON_THROW_ON_ERROR);
        $this->assertSame(['envelope'], $this->listed());
    }

    public function testWithoutAValidSignatureTheLastGoodListStays(): void
    {
        $this->publish('good-one', 100);
        $this->assertSame(['good-one'], $this->listed());

        // No signature file at all (a catalog from before signing, or a stripped one).
        $this->publish('evil-one', 200);
        $this->files['catalog.json.sig'] = null;
        $this->assertSame(['good-one'], $this->listed());

        // The list changed after it was signed.
        $json = $this->publish('good-one', 300);
        $this->files['catalog.json'] = str_replace('good-one', 'evil-two', $json);
        $this->assertSame(['good-one'], $this->listed());

        // Signed, but with another key.
        $this->publish('evil-three', 400, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $this->assertSame(['good-one'], $this->listed());
    }

    public function testAnOlderSignedCatalogCannotComeBack(): void
    {
        $this->publish('new-one', 500);
        $this->assertSame(['new-one'], $this->listed());
        $this->publish('old-one', 400);
        $this->assertSame(['new-one'], $this->listed());
        $this->publish('newer-one', 600);
        $this->assertSame(['newer-one'], $this->listed());
    }

    public function testNothingIsListedFromAnUnsignedFirstCatalog(): void
    {
        $this->publish('evil-one', 100);
        $this->files['catalog.json.sig'] = 'not a signature';
        $this->assertSame([], $this->listed());
    }

    public function testForcedRefreshIgnoresAFreshCache(): void
    {
        $this->publish('first-one', 100);
        $this->assertSame(['first-one'], array_keys(PluginManager::communityCatalog(true)));

        $this->publish('second-one', 200);
        // The list on disk is only seconds old, but a page visit asks for the current one.
        $this->assertSame(['second-one'], array_keys(PluginManager::communityCatalog(true)));
        $this->assertSame(['second-one'], array_column(PluginManager::withCatalog([], true), 'slug'));
    }

    public function testThePinnedKeyVerifiesWhatTheCatalogBuilderSigns(): void
    {
        $keyFile = dirname(__DIR__, 4) . '/aipbx-plugins/secrets/catalog-signing.key';
        if (!is_readable($keyFile)) {
            $this->markTestSkipped('the signing key is only on the maintainer\'s machine');
        }
        $secret = base64_decode(trim((string) file_get_contents($keyFile)), true);
        $this->assertSame($this->keyBefore, base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)), 'the pinned public key belongs to the signing key');
    }

    public function testExpiredCatalogIsRefusedWhileFutureExpiresIsAccepted(): void
    {
        $expiredJson = json_encode([
            'generated' => 100,
            'expires' => time() - 60,
            'plugins' => [['slug' => 'expired-one', 'version' => '1.0.0', 'sha256' => str_repeat('b', 64)]],
        ]);
        $this->files = [
            'catalog.json' => $expiredJson,
            'catalog.json.sig' => base64_encode(sodium_crypto_sign_detached((string) $expiredJson, $this->secret)),
        ];
        $this->assertSame([], $this->listed());
        $this->assertSame('0', (string) getSystemSetting('plugins_catalog_min_generated', '0'));

        $validJson = json_encode([
            'generated' => 200,
            'expires' => time() + 3600,
            'plugins' => [['slug' => 'fresh-one', 'version' => '1.0.0', 'sha256' => str_repeat('c', 64)]],
        ]);
        $this->files = [
            'catalog.json' => $validJson,
            'catalog.json.sig' => base64_encode(sodium_crypto_sign_detached((string) $validJson, $this->secret)),
        ];
        $this->assertSame(['fresh-one'], $this->listed());
        $this->assertSame('200', (string) getSystemSetting('plugins_catalog_min_generated', '0'));
    }

    public function testRollbackRefusedEvenAfterCatalogCacheUnlink(): void
    {
        $this->publish('new-one', 700);
        $this->assertSame(['new-one'], $this->listed());
        $this->assertSame('700', (string) getSystemSetting('plugins_catalog_min_generated', '0'));

        // Simulate toggling catalog off/on or deleting .catalog.json
        @unlink($this->dir . '/.catalog.json');
        $this->publish('old-one', 600);
        $this->assertSame([], $this->listed());

        $this->publish('newer-one', 800);
        $this->assertSame(['newer-one'], $this->listed());
        $this->assertSame('800', (string) getSystemSetting('plugins_catalog_min_generated', '0'));
    }

    public function testTheNextChannelTakesOnlyAListTaggedNext(): void
    {
        PluginManager::$catalogChannelOverride = 'next';

        // A list signed before lists were tagged (no "channel") must not open the next channel,
        // whose watermark starts from zero the first time an installation switches to it.
        $this->publish('untagged-old', 500);
        $this->assertSame([], $this->listed());
        $this->assertSame('0', (string) getSystemSetting('plugins_catalog_next_min_generated', '0'));

        $this->publish('stable-list', 600, null, 'stable');
        $this->assertSame([], $this->listed());

        $this->publish('next-list', 700, null, 'next');
        $this->assertSame(['next-list'], $this->listed());
        $this->assertSame('700', (string) getSystemSetting('plugins_catalog_next_min_generated', '0'));
    }

    public function testTheStableChannelStillTakesUntaggedListsButNotNextOnes(): void
    {
        $this->publish('next-list', 500, null, 'next');
        $this->assertSame([], $this->listed());

        $this->publish('untagged-stable', 600);
        $this->assertSame(['untagged-stable'], $this->listed());

        $this->publish('tagged-stable', 700, null, 'stable');
        $this->assertSame(['tagged-stable'], $this->listed());
    }

    public function testASignedListWithoutExpiresIsRefusedOnBothChannels(): void
    {
        $this->publish('no-expiry', 500, null, null, null);
        $this->assertSame([], $this->listed());
        $this->assertSame('0', (string) getSystemSetting('plugins_catalog_min_generated', '0'));

        PluginManager::$catalogChannelOverride = 'next';
        $this->publish('no-expiry-next', 500, null, 'next', null);
        $this->assertSame([], $this->listed());
        $this->assertSame('0', (string) getSystemSetting('plugins_catalog_next_min_generated', '0'));
    }
}
