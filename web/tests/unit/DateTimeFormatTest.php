<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/services/RegionSettingsService.php';
require_once dirname(__DIR__, 2) . '/src/services/ReportExport.php';

final class DateTimeFormatTest extends TestCase
{
    private ?string $prevDateFormat = null;
    private ?string $prevTimeFormat = null;

    protected function setUp(): void
    {
        $db = getDB();
        $this->prevDateFormat = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'date_format' LIMIT 1")->fetchColumn() ?: null;
        $this->prevTimeFormat = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'time_format' LIMIT 1")->fetchColumn() ?: null;
        $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('date_format', 'time_format')");
        resetDateTimeFormatCache();
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('date_format', 'time_format')");
        if ($this->prevDateFormat !== null) {
            setSystemSetting('date_format', $this->prevDateFormat);
        }
        if ($this->prevTimeFormat !== null) {
            setSystemSetting('time_format', $this->prevTimeFormat);
        }
        resetDateTimeFormatCache();
    }

    public function testDefaultsPreserveDayFirstAnd24HourDisplay(): void
    {
        $ts = strtotime('2026-04-09 14:35:09');
        $this->assertSame('d.m.Y', getDateFormatSetting());
        $this->assertSame('24h', getTimeFormatSetting());
        $this->assertSame('09.04.2026', formatDate($ts));
        $this->assertSame('14:35', formatTime($ts));
        $this->assertSame('14:35:09', formatTime($ts, true));
        $this->assertSame('09.04.2026 14:35', formatDateTime($ts));
        $this->assertSame('09.04.2026 14:35:09', formatDateTime($ts, true));
        $this->assertSame('09.04', formatShortDate($ts));
        $this->assertSame('09.04 14:35', formatShortDateTime($ts));
        $this->assertSame('dd.mm.yyyy hh:mm:ss', xlsxDateTimeFormatCode());
        $this->assertSame(['date_format' => 'd.m.Y', 'time_format' => '24h', 'order' => 'dmy'], dateTimeFormatJsConfig());
    }

    public function testPresetsShortDatesAndJsConfig(): void
    {
        $ts = strtotime('2026-04-09 14:35:09');
        $cases = [
            ['Y-m-d',    '2026-04-09',   '04-09', 'ymd', 'yyyy-mm-dd hh:mm:ss'],
            ['d/m/Y',    '09/04/2026',   '09/04', 'dmy', 'dd/mm/yyyy hh:mm:ss'],
            ['m/d/Y',    '04/09/2026',   '04/09', 'mdy', 'mm/dd/yyyy hh:mm:ss'],
            ['Y年n月j日', '2026年4月9日', '4月9日', 'ymd', 'yyyy"年"m"月"d"日" hh:mm:ss'],
        ];
        foreach ($cases as [$fmt, $expectedDate, $expectedShort, $expectedOrder, $expectedXl]) {
            setSystemSetting('date_format', $fmt);
            $this->assertSame($expectedDate, formatDate($ts), $fmt);
            $this->assertSame($expectedShort, formatShortDate($ts), $fmt);
            $this->assertSame($expectedOrder, dateTimeFormatJsConfig()['order'], $fmt);
            $this->assertSame($expectedXl, xlsxDateTimeFormatCode(), $fmt);
        }
    }

    public function testTwelveHourFormattingEdges(): void
    {
        setSystemSetting('date_format', 'm/d/Y');
        setSystemSetting('time_format', '12h');

        $midnight = strtotime('2026-04-09 00:05:09');
        $noon = strtotime('2026-04-09 12:05:09');
        $afternoon = strtotime('2026-04-09 14:35:09');

        $this->assertSame('12:05 AM', formatTime($midnight));
        $this->assertSame('12:05 PM', formatTime($noon));
        $this->assertSame('04/09/2026 2:35:09 PM', formatDateTime($afternoon, true));
        $this->assertSame('mm/dd/yyyy h:mm:ss AM/PM', xlsxDateTimeFormatCode());
    }

    public function testCustomPatternCompilerAcceptsValidAndRejectsInjection(): void
    {
        $ts = strtotime('2026-04-09 09:05:00');
        $this->assertTrue(isValidDateFormat('YYYY.MM.DD'));
        $this->assertTrue(isValidDateFormat('M/D/YY'));
        setSystemSetting('date_format', 'M/D/YY');
        $this->assertSame('4/9/26', formatDate($ts));
        $this->assertSame('4/9', formatShortDate($ts));
        $this->assertSame('mdy', dateTimeFormatJsConfig()['order']);

        foreach (['', 'abc', 'YYYY', 'YYYY-MM', 'd.m.Y c', 'YmdHis', '<script>', 'DD/MM/YYYY\\n'] as $bad) {
            $this->assertFalse(isValidDateFormat($bad), "Expected rejection for: {$bad}");
        }
        $this->assertFalse(isValidTimeFormat('48h'));
        $this->assertTrue(isValidTimeFormat('12h'));
    }

    public function testStringAndEmptyTimestamps(): void
    {
        setSystemSetting('date_format', 'Y-m-d');
        setSystemSetting('time_format', '24h');
        $this->assertSame('2026-04-09 14:35', formatDateTime('2026-04-09 14:35:09'));
        $this->assertSame('', formatDate(''));
        $this->assertSame('', formatDate('0000-00-00 00:00:00'));
        $this->assertSame('', formatDateTime('not-a-valid-date'));
    }

    public function testRegionSettingsSavesFormatsWithoutRestartingTimezone(): void
    {
        $sessionBackup = $_SESSION;
        $prevTzEnv = getenv('TIMEZONE');
        $_SESSION['csrf_token'] = 'dt-fmt-test';
        $_SESSION['user_id'] = null;
        try {
            $zone = RegionSettingsService::systemTimezone();
            $this->assertSame('UTC', RegionSettingsService::normalizeTimezone('Etc/UTC'));
            $this->assertTrue(RegionSettingsService::validTimezone(RegionSettingsService::normalizeTimezone('Etc/UTC')));
            putenv('TIMEZONE=' . $zone);

            $bad = RegionSettingsService::save([
                'csrf_token' => 'dt-fmt-test',
                'system_timezone' => $zone,
                'date_format' => '__custom__',
                'date_format_custom' => 'YYYY-MM-invalid',
                'time_format' => '24h',
            ]);
            $this->assertFalse($bad['success']);
            $this->assertSame('d.m.Y', getDateFormatSetting());

            $badTime = RegionSettingsService::save([
                'csrf_token' => 'dt-fmt-test',
                'system_timezone' => $zone,
                'date_format' => 'Y-m-d',
                'time_format' => '99h',
            ]);
            $this->assertFalse($badTime['success']);
            $this->assertSame('d.m.Y', getDateFormatSetting(), 'invalid time_format must not persist date_format');

            $ok = RegionSettingsService::save([
                'csrf_token' => 'dt-fmt-test',
                'system_timezone' => $zone,
                'date_format' => 'm/d/Y',
                'time_format' => '12h',
            ]);
            $this->assertTrue($ok['success'], $ok['error'] ?? '');
            $this->assertSame('m/d/Y', getDateFormatSetting());
            $this->assertSame('12h', getTimeFormatSetting());

            $custom = RegionSettingsService::save([
                'csrf_token' => 'dt-fmt-test',
                'system_timezone' => $zone,
                'date_format' => '__custom__',
                'date_format_custom' => 'DD-MM-YY',
                'time_format' => '24h',
            ]);
            $this->assertTrue($custom['success'], $custom['error'] ?? '');
            $this->assertSame('DD-MM-YY', getDateFormatSetting());
            $this->assertSame('09-04-26', formatDate(strtotime('2026-04-09 14:35:09')));
        } finally {
            $_SESSION = $sessionBackup;
            if ($prevTzEnv === false) {
                putenv('TIMEZONE');
            } else {
                putenv('TIMEZONE=' . $prevTzEnv);
            }
        }
    }

    public function testReportExportRespectsConfiguredFormat(): void
    {
        setSystemSetting('date_format', 'Y-m-d');
        setSystemSetting('time_format', '12h');
        $ts = strtotime('2026-04-09 14:35:09');
        $this->assertSame('2026-04-09 2:35:09 PM', ReportExport::format($ts, 'datetime'));

        $w = new XlsxWriter();
        $w->addSheet('Test', [[['v' => XlsxWriter::serialDate($ts), 's' => XlsxWriter::S_DATETIME]]]);
        $file = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($file, $w->build());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $this->assertStringContainsString('formatCode="yyyy-mm-dd h:mm:ss AM/PM"', $styles);
        $zip->close();
        unlink($file);
    }
}
