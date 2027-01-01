<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/phones/PhoneTemplates.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';

/**
 * Accounts, language and time of each Grandstream model, against an extract of the vendor's own
 * configuration templates (tests/fixtures/grandstream-settings.json): nothing is written that a
 * model lacks, and every value is one it takes.
 */
final class GrandstreamSettingsTest extends TestCase
{
    private const FIELDS = [
        'active' => '1', 'server' => 'pbx.example.com:5061', 'proxy' => 'proxy.example.com:5061',
        'voicemail' => '*97', 'transport' => '2', 'srtp' => '1', 'pickup' => '*21',
    ];

    /** Interface languages => how the templates call them. */
    private const NAMES = [
        'cs' => ['Czech', 'Čeština'], 'da' => ['Dansk'], 'el' => ['Greek'], 'en' => ['English'], 'es' => ['Spanish', 'Español'],
        'hr' => ['Hrvatski'], 'sv' => ['Svenska'], 'uk' => ['Ukrainian'],
    ];

    /** @return array<string, mixed> */
    private static function templates(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/grandstream-settings.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function models(): iterable
    {
        foreach (self::templates()['models'] as $name => $model) {
            yield $name => ['grandstream-' . strtolower($name), $model];
        }
    }

    /** @return array<string, string> P-value => value */
    private static function render(string $model, array $more = []): array
    {
        $accounts = [];
        for ($n = 2; $n <= PhoneModels::accountCount($model); $n++) {
            $accounts[$n] = ['extension' => "20{$n}", 'display_name' => "Line {$n}", 'sip_password' => "secret-{$n}"];
        }
        $xml = simplexml_load_string((new GrandstreamTemplate())->render($more + [
            'mac' => '000b82112233', 'model' => $model, 'extension' => '1001', 'display_name' => 'Jane Doe',
            'sip_password' => 'secret-1', 'server' => 'pbx.example.com', 'proxy' => 'proxy.example.com', 'port' => 5061, 'transport' => 'tls',
            'srtp' => 1, 'codecs' => ['opus', 'g722', 'pcma', 'pcmu', 'g729'], 'ntp' => 'pool.ntp.org', 'utc_offset' => 60,
            'timezone' => 'Europe/Madrid', 'language' => 'es', 'voicemail' => '*97', 'pickup_prefix' => '*21',
            'admin_password' => 'admin-1', 'keys' => [], 'accounts' => $accounts,
        ]));
        self::assertNotFalse($xml);
        $out = [];
        foreach ($xml->config->children() as $name => $value) {
            $out[$name] = (string) $value;
        }
        return $out;
    }

    #[DataProvider('models')]
    public function testEveryAccountIsWrittenWhereTheModelKeepsIt(string $model, array $template): void
    {
        if ($template['table'] === null) {
            $this->assertStringStartsWith('grandstream-dp75', $model);
            return; // see testTheDp750KeepsServerAndAccountApart
        }
        $dectSingle = in_array($model, ['grandstream-dp750', 'grandstream-dp752'], true);
        $this->assertSame($dectSingle ? 1 : $template['accounts'], PhoneModels::accountCount($model));
        $table = self::templates()['tables'][$template['table']];
        $written = self::render($model);
        $allowed = array_map(strval(...), array_keys($template['settings']));
        $allowed[] = isset($template['languages']) ? '1362' : '';
        for ($n = 1; $n <= PhoneModels::accountCount($model); $n++) {
            $number = $n === 1 ? '1001' : "20{$n}";
            $expected = self::FIELDS + ['name' => $number, 'user' => $number, 'auth' => $number, 'password' => "secret-{$n}", 'display' => $n === 1 ? 'Jane Doe' : "Line {$n}"];
            foreach ($table as $field => $places) {
                $name = 'P' . $places[$n - 1];
                if (in_array($field, $template['lacks'], true)) {
                    $this->assertArrayNotHasKey($name, $written, "{$field} of account {$n}");
                    continue;
                }
                $allowed[] = (string) $places[$n - 1];
                if (isset($expected[$field])) {
                    $this->assertSame($expected[$field], $written[$name] ?? null, "{$field} of account {$n}");
                } elseif (isset($written[$name])) {
                    $this->assertContains((int) $written[$name], $template['codecs'], "{$field} of account {$n}");
                }
            }
            $opus = in_array(123, $template['codecs'], true);
            $this->assertSame($opus ? '123' : '9', $written['P' . $table['codec1'][$n - 1]]);
        }
        $this->assertSame([], array_diff(array_map(static fn(string $p): string => substr($p, 1), array_keys($written)), $allowed), 'settings the model does not have');
    }

    #[DataProvider('models')]
    public function testEveryListedValueIsOneTheModelTakes(string $model, array $template): void
    {
        $written = self::render($model);
        foreach ($template['settings'] as $number => $values) {
            if (is_array($values) && isset($written['P' . $number])) {
                $this->assertContains($written['P' . $number], $values, "P{$number}");
            }
        }
        if ($template['settings']['64'] === 'rule') {
            $this->assertSame(['customize', 'UTC-1'], [$written['P64'], $written['P246']]);
        } else {
            $this->assertSame('Europe/Madrid', $written['P64']);
            $this->assertArrayNotHasKey('P246', $written);
        }
    }

    #[DataProvider('models')]
    public function testEveryInterfaceLanguageIsOneTheModelTakes(string $model, array $template): void
    {
        $codes = isset($template['languages']) ? self::templates()['languages'][$template['languages']] : null;
        foreach (glob(__DIR__ . '/../../lang/*.php') ?: [] as $file) {
            $language = basename($file, '.php');
            $code = self::render($model, ['language' => $language])['P1362'] ?? null;
            if ($codes === null) {
                $this->assertNull($code);
                continue;
            }
            $this->assertArrayHasKey((string) $code, $codes, $language);
            if ($codes[$code] === '') {
                $this->assertStringStartsWith($language, (string) $code);
            } elseif ($code !== 'en') {
                $this->assertContains($codes[$code], self::NAMES[$language] ?? [$codes[$code]], $language);
            } else {
                $this->assertSame([], array_intersect($codes, array_diff(self::NAMES[$language] ?? [], ['English'])), "{$language} is there under another code");
            }
        }
    }

    public function testTheDp750KeepsServerAndAccountApart(): void
    {
        foreach (['DP750', 'DP752'] as $name) {
            $written = self::render('grandstream-' . strtolower($name));
            $known = array_map(strval(...), array_keys(self::templates()['models'][$name]['settings']));
            $this->assertSame([], array_diff(array_map(static fn(string $p): string => substr($p, 1), array_keys($written)), $known));
            $this->assertSame(['pbx.example.com:5061', 'proxy.example.com:5061', '2', '1', '125', '*97'],
                [$written['P47'], $written['P48'], $written['P130'], $written['P183'], $written['P57'], $written['P27680']], 'profile 1');
            $this->assertSame(['1', '1001', '1001', 'secret-1', 'Jane Doe', '0', '103'],
                [$written['P4595'], $written['P4060'], $written['P4090'], $written['P4120'], $written['P4180'], $written['P4150'], $written['P27080']], 'account 1');
            foreach (['P4300', 'P4310', 'P4320', 'P4250', 'P21328'] as $line) {
                $this->assertSame('1', $written[$line], "line 1 of every handset: {$line}");
            }
        }
    }

    public function testTheDp755RingsAllHandsets(): void
    {
        $written = self::render('grandstream-dp755');
        $this->assertSame('103', $written['P27080']);
        for ($handset = 1; $handset <= 10; $handset++) {
            $this->assertSame('1', $written['P' . (31680 + 20 * $handset)], "handset {$handset}");
        }
    }

    public function testTheLastKeyOfEveryModelCanBeSaved(): void
    {
        foreach (array_keys(PhoneModels::MODELS) as $model) {
            for ($page = 0; $page < PhoneModels::pageCount($model); $page++) {
                $last = PhoneModels::keysOnPage($model, $page);
                if ($last > 0) {
                    $key = ['page' => $page, 'position' => $last, 'type' => 'speeddial', 'target' => '200', 'label' => ''];
                    $this->assertCount(1, PhoneKeyAndTftpHelper::validateKeys([$key]), "{$model}, page {$page}");
                }
            }
        }
    }

    /** What the CSV import accepts for the models whose name ends in a letter or a word. */
    public function testTheImportTellsTheVariantsApart(): void
    {
        foreach (['GRP2612' => 'grp2612', 'GRP2612W' => 'grp2612w', 'Grandstream GRP2624 Pro' => 'grp2624pro', 'grandstream-grp2624' => 'grp2624', 'GHP621W' => 'ghp621w', 'GXP1610P' => 'gxp1610p'] as $text => $key) {
            $this->assertSame('grandstream-' . $key, PhoneProvisionService::modelFromText($text));
        }
    }

    public function testAZoneAndroidPhonesDoNotListBecomesOneWithTheSameTime(): void
    {
        $zone = static fn(string $name): ?string => self::render('grandstream-gxv3370', ['timezone' => $name])['P64'] ?? null;
        $listed = self::templates()['zones'];
        foreach ($listed as $name) {
            $this->assertSame($name, $zone($name));
        }
        $this->assertSame('Asia/Calcutta', $zone('Asia/Kolkata'));
        $this->assertSame('Europe/Amsterdam', $zone('Europe/Berlin'));
        $this->assertContains($zone('America/Toronto'), $listed);
        $this->assertNull($zone('Not/AZone'));
        // UTC stays unset only while no listed zone keeps its time all year round. Since
        // tzdata 2026f Africa/Casablanca sits at UTC permanently, so UTC may map to it; on
        // older tzdata no listed zone matches and the phone keeps its own.
        $utc = $zone('UTC');
        $this->assertContains($utc, array_merge([null], $listed), 'UTC is unset or mapped to a listed zone');
        if ($utc !== null) {
            $this->assertSame(self::yearOffsets('UTC'), self::yearOffsets($utc), 'the mapped zone keeps UTC time all year');
        }
    }

    /** @return list<int> offset at noon on the first day of each month of this year */
    private static function yearOffsets(string $zone): array
    {
        $tz = new DateTimeZone($zone);
        return array_map(static fn(int $month): int => (new DateTimeImmutable(date('Y') . "-{$month}-01 12:00", $tz))->getOffset(), range(1, 12));
    }

    /** No vendor template: the same language code, time rule and account P-values as before. */
    public function testModelsWithoutTemplateKeepTheirSettings(): void
    {
        foreach (['grandstream-gxp1780', 'grandstream-gac2500'] as $model) {
            $written = self::render($model, ['language' => 'sv']);
            $this->assertSame(['sv', 'customize', '*21', '1001', '202'], [$written['P1362'], $written['P64'], $written['P1347'], $written['P35'], $written['P404']]);
        }
    }
}
