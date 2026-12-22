<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/phones/PhoneTemplates.php';

/**
 * The keys written for each Grandstream model, against an extract of the vendor's own configuration
 * templates (tests/fixtures/grandstream-models.json): which P-values the model has, how many keys,
 * and which modes they take.
 */
final class GrandstreamKeysTest extends TestCase
{
    /** The sets of the key page, in its order: hotel phones have their own, Android phones use the list of the modules. */
    private const PAGE = ['mpk' => 'mpk', 'hotel' => 'hotel', 'vpk' => 'vpk', 'android' => 'ext', 'speed' => 'speed'];

    private const NAMES = ['mpk' => 'P323', 'vpk' => 'P1363', 'ext' => 'P23000'];

    /** @return array<string, mixed> */
    private static function templates(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/grandstream-models.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function models(): iterable
    {
        foreach (self::templates()['models'] as $name => $sets) {
            yield $name => ['grandstream-' . strtolower($name), $sets];
        }
    }

    /** @return array<string, string> P-value => value */
    private static function render(string $model, array $keys): array
    {
        $xml = simplexml_load_string((new GrandstreamTemplate())->render([
            'mac' => '000b82112233', 'model' => $model, 'extension' => '1001', 'display_name' => 'Jane Doe',
            'sip_password' => 'secret', 'server' => 'pbx.example.com', 'proxy' => '', 'port' => 5060, 'transport' => 'udp',
            'srtp' => 0, 'codecs' => ['pcma'], 'ntp' => 'pool.ntp.org', 'utc_offset' => 60, 'language' => 'en',
            'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => 'admin-1', 'keys' => $keys,
        ]));
        self::assertNotFalse($xml);
        $out = [];
        foreach ($xml->config->children() as $name => $value) {
            $out[$name] = (string) $value;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function key(int $page, int $position, string $type): array
    {
        return ['page' => $page, 'position' => $position, 'type' => $type, 'target' => $type === 'line' || $type === 'dnd' ? '' : "20{$position}", 'label' => "Key {$position}"];
    }

    /** The place of a key in the vendor's lists: [set, its table, index in it]. */
    private static function place(array $sets, int $page, int $position, int $perModule): array
    {
        if ($page > 0) {
            return ['ext', 'ext', ($page - 1) * $perModule + $position - 1];
        }
        foreach (self::PAGE as $set => $table) {
            $count = $sets[$set]['count'] ?? 0;
            if ($position <= $count) {
                return [$set, $table, $position - 1];
            }
            $position -= $count;
        }
        self::fail('more keys than the phone has');
    }

    #[DataProvider('models')]
    public function testThePageShowsAsManyKeysAsThePhoneHas(string $model, array $sets): void
    {
        $this->assertSame(array_sum(array_column(array_diff_key($sets, ['ext' => 1]), 'count')), PhoneModels::keysOnPage($model, 0));
    }

    /** The GRP260x templates list 80 keys as "virtual extensions", not as an extension board: no module pages for them. */
    #[DataProvider('models')]
    public function testModulePagesCoverTheVendorsList(string $model, array $sets): void
    {
        $modules = PhoneModels::pageCount($model) - 1;
        $listed = $sets['ext']['count'] ?? 0;
        $this->assertSame($listed === 160 ? 160 : 0, $modules * PhoneModels::keysOnPage($model, 1));
    }

    #[DataProvider('models')]
    public function testEveryKeyTypeReachesItsKeyWithTheModesOfTheModel(string $model, array $sets): void
    {
        $tables = self::templates()['tables'];
        foreach (['line', 'speeddial', 'blf', 'park', 'dnd'] as $type) {
            $keys = [];
            for ($page = 0; $page < PhoneModels::pageCount($model); $page++) {
                for ($i = 1; $i <= PhoneModels::keysOnPage($model, $page); $i++) {
                    $keys[] = self::key($page, $i, $type);
                }
            }
            $p = self::render($model, $keys);
            foreach ($keys as $k) {
                [$set, $table, $n] = self::place($sets, $k['page'], $k['position'], PhoneModels::keysOnPage($model, 1));
                $t = $tables[$table];
                $modes = $sets[$set]['modes'];
                $where = "{$type} on {$set} key " . ($n + 1);
                // A type the key does not take leaves it empty: "none", or the 0 of models without it.
                $this->assertSame((string) ($modes[$type] ?? $modes['none'] ?? 0), $p['P' . $t['mode'][$n]] ?? null, $where);
                $taken = isset($modes[$type]);
                $this->assertSame($taken ? $k['target'] : '', $p['P' . $t['value'][$n]] ?? null, $where);
                $this->assertSame($taken ? $k['label'] : '', $p['P' . $t['description'][$n]] ?? null, $where);
                $this->assertSame('0', $p['P' . $t['account'][$n]] ?? null, $where);
            }
        }
    }

    #[DataProvider('models')]
    public function testNoKeyIsWrittenThatTheModelLacks(string $model, array $sets): void
    {
        $p = self::render($model, [self::key(0, 1, 'speeddial')]);
        $all = $has = [];
        foreach (self::templates()['tables'] as $table => $t) {
            $count = max([0, ...array_map(static fn(string $set): int => $sets[$set]['count'] ?? 0, array_keys(self::PAGE + ['ext' => 'ext'], $table, true))]);
            foreach ($t as $list) {
                $all = [...$all, ...$list];
                $has = [...$has, ...array_slice($list, 0, $count)];
            }
        }
        foreach (array_diff($all, $has) as $n) {
            $this->assertArrayNotHasKey("P{$n}", $p);
        }
    }

    #[DataProvider('models')]
    public function testEmptyLineKeysStayLineKeysAndTheRestAreCleared(string $model, array $sets): void
    {
        if (($sets['vpk']['lines'] ?? 0) === 0) {
            $this->assertStringNotContainsString('gxp', $model);
            return; // no line keys to keep
        }
        $count = PhoneModels::keysOnPage($model, 0);
        $p = self::render($model, [self::key(0, $count, 'speeddial')]);
        $t = self::templates()['tables']['vpk'];
        $modes = $sets['vpk']['modes'];
        for ($n = 0; $n < $sets['vpk']['count'] - 1; $n++) {
            $line = $n < $sets['vpk']['lines'];
            $this->assertSame((string) ($line ? $modes['line'] : $modes['none']), $p['P' . $t['mode'][$n]]);
            $this->assertSame((string) ($line ? $n : 0), $p['P' . $t['account'][$n]], 'line key n is account n, as from the factory');
        }
    }

    #[DataProvider('models')]
    public function testThePageNamesTheTypesTheModelTakes(string $model, array $sets): void
    {
        $modes = [];
        foreach ($sets as $set) {
            $modes += $set['modes'];
        }
        unset($modes['none']);
        $this->assertEqualsCanonicalizing(array_keys($modes), GrandstreamKeys::types($model));
    }

    /** The speed dial list of the hotel phones starts at P324; its tenth entry is P323. */
    public function testHotelPhonesHaveTheirSpeedDialListAfterTheKeys(): void
    {
        $p = self::render('grandstream-ghp610', [self::key(0, 1, 'speeddial'), self::key(0, 4, 'speeddial'), self::key(0, 13, 'speeddial')]);
        $this->assertSame(['201', '204', '2013'], [$p['P368'], $p['P306'], $p['P303']]);
        $this->assertSame(['-1', '-1'], [$p['P369'], $p['P325']]);
    }

    public function testALayoutWithoutKeysLeavesThePhoneAlone(): void
    {
        $this->assertSame([], array_intersect(array_values(self::NAMES), array_keys(self::render('grandstream-grp2614', []))));
    }

    public function testALineKeyWithADeviceExtensionIsBoundToItsAccount(): void
    {
        $key = self::key(0, 5, 'line');
        $key['account'] = 3;
        $this->assertSame(['31', '2'], array_values(array_intersect_key(self::render('grandstream-grp2612', [$key]), ['P1371' => 1, 'P1372' => 1])));
    }

    /** Models without a template keep what they got before: seven keys on the older P-values. */
    public function testModelsWithoutATemplateAreUnchanged(): void
    {
        $p = self::render('grandstream-gxp1780', [self::key(0, 1, 'blf'), self::key(0, 8, 'blf')]);
        $this->assertSame(['1', '201', '0'], [$p['P323'], $p['P303'], $p['P329']]);
        $this->assertArrayNotHasKey('P353', $p);
        $this->assertArrayNotHasKey('P1363', $p);
    }
}
