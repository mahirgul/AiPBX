<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

/** formatPct() / formatDuration() take their units and sign position from the language files. */
final class FormatHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION['ui_language'] = 'en';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['ui_language']);
    }

    public function testTurkishPutsSignFirstAndUsesCommaAndLocalUnits(): void
    {
        $_SESSION['ui_language'] = 'tr';
        $this->assertSame('%12,3', formatPct(12.34));
        $this->assertSame('%50', formatPct(50));
        $this->assertSame('1sa 0dk 0sn', formatDuration(3600));
    }

    public function testDurationDropsLeadingZeroUnitsAndSwitchesToHoursAtExactlyOneHour(): void
    {
        $this->assertSame('0s', formatDuration(0));
        $this->assertSame('5s', formatDuration(5));
        $this->assertSame('20min 5s', formatDuration(1205));
        $this->assertSame('1h 0min 0s', formatDuration(3600));
        $this->assertSame('1h 20min 5s', formatDuration(4805));
        $this->assertSame('0s', formatDuration(-3));
    }

    public function testPercentTrimsTrailingZeroAndUsesOneDecimal(): void
    {
        $this->assertSame('50%', formatPct(50));
        $this->assertSame('12.3%', formatPct(12.34));
        $this->assertSame('75.3%', formatPct('75.3'));
        $this->assertSame('0%', formatPct(null));
        $this->assertSame('40%', formatPct(40, 0));
        $this->assertSame('12,345.60', formatNumber(12345.6, 2));
    }

    public function testEveryLanguageHasUnitAndPercentKeys(): void
    {
        foreach (glob(__DIR__ . '/../../lang/*.php') ?: [] as $file) {
            $lang = require $file;
            foreach (['common.hour_short', 'common.day_short', 'common.pct_fmt'] as $key) {
                $this->assertArrayHasKey($key, $lang, basename($file) . ' lacks ' . $key);
            }
            $this->assertStringContainsString('%s', $lang['common.pct_fmt'], basename($file));
        }
    }
}
