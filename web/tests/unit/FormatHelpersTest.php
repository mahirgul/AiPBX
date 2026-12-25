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

    public function testDomainPhoneModeHelpersAvailableWithoutUiHelpersInCli(): void
    {
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/config.php', true) . ';'
            . ' require_once ' . var_export($root . '/src/services/UserService.php', true) . ';'
            . ' echo formatPhoneModes(parsePhoneModes("both")) . "|" . (function_exists("uiTabs") ? "ui" : "no-ui");';
        $out = (string) shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
        $this->assertSame('web,mobil,sip,video|no-ui', trim($out));
    }

    public function testStandaloneMeetingLobbyRendersWithoutUiHelpers(): void
    {
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/config.php', true) . ';'
            . ' require_once ' . var_export($root . '/src/helpers.php', true) . ';'
            . ' $meeting = ["title" => "E2E <Meet>", "room_number" => "8899", "video_mode" => "sfu", "pin" => ""];'
            . ' $token = "m_test123"; $joinToken = "jt_test"; $role = "guest"; $defaultName = "Alice";'
            . ' ob_start(); require ' . var_export($root . '/templates/views/meetings/lobby.php', true) . '; $html = ob_get_clean();'
            . ' echo (str_contains($html, "id=\"btnJoinRoom\"") && str_contains($html, "window.MEETING_CONFIG") && str_contains($html, "SFU")) ? "OK" : "BROKEN:" . substr($html, -300);';
        $env = 'TURN_SECRET=e2e-test-turn-secret ';
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'AIPBX_SETTINGS_KEY'] as $k) {
            $v = getenv($k);
            if ($v !== false && $v !== '') {
                $env .= $k . '=' . escapeshellarg($v) . ' ';
            }
        }
        $out = (string) shell_exec($env . 'php -r ' . escapeshellarg($code) . ' 2>&1');
        $this->assertSame('OK', trim($out), $out);
    }
}
