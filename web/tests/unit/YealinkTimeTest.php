<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/PhoneProvisionService.php';

/** Time zone and daylight saving time in the files of Yealink phones. */
final class YealinkTimeTest extends TestCase
{
    /** @return array<string, array{string, string, string, string, string}> */
    public static function weeklyRules(): array
    {
        return [
            'last Sunday' => ['Europe/Madrid', '+1', '3/5/7/2', '10/5/7/3', '60'],
            'second and first Sunday' => ['America/New_York', '-5', '3/2/7/2', '11/1/7/2', '60'],
            'southern half' => ['Australia/Sydney', '+10', '10/1/7/2', '4/1/7/3', '60'],
            'half an hour' => ['Australia/Lord_Howe', '+10:30', '10/1/7/2', '4/1/7/2', '30'],
        ];
    }

    /** The file is the same in winter and in summer: standard time and the rule. */
    #[DataProvider('weeklyRules')]
    public function testWeeklyRule(string $zone, string $standard, string $start, string $end, string $minutes): void
    {
        foreach (['2026-01-15', '2026-07-15'] as $day) {
            $this->assertSame([
                'local_time.time_zone' => $standard,
                'local_time.summer_time' => '1',
                'local_time.dst_time_type' => '1',
                'local_time.start_time' => $start,
                'local_time.end_time' => $end,
                'local_time.offset_time' => $minutes,
            ], YealinkTime::settings($zone, 0, (int) strtotime($day)), $day);
        }
    }

    /** Israel starts on the Friday before the last Sunday of March: no week number says that. */
    public function testDatesWhereNoWeeklyRuleFits(): void
    {
        $out = YealinkTime::settings('Asia/Jerusalem', 0, (int) strtotime('2026-01-15'));
        $this->assertSame(['+2', '1', '0', '3/27/2', '10/25/2', '60'], array_values($out));
    }

    public function testNoDaylightSavingTime(): void
    {
        $expected = ['local_time.time_zone' => '+5:30', 'local_time.summer_time' => '0'];
        $this->assertSame($expected, YealinkTime::settings('Asia/Kolkata', 330));
        $this->assertSame($expected, YealinkTime::settings('No/Such_Zone', 330), 'unknown zone: the offset of today');
    }

    public function testTheTemplateWritesTheRule(): void
    {
        $out = (new YealinkTemplate())->render([
            'mac' => '001565aabbcc', 'model' => 'yealink-t46u', 'extension' => '7701', 'display_name' => 'Jane Doe',
            'sip_password' => 'x', 'server' => 'pbx.example.com', 'proxy' => '', 'port' => 5060, 'transport' => 'udp',
            'srtp' => 0, 'codecs' => ['g722'], 'ntp' => 'pool.ntp.org', 'utc_offset' => 120, 'timezone' => 'Europe/Madrid',
            'language' => 'es', 'voicemail' => '*97', 'pickup_prefix' => '*21', 'admin_password' => 'x', 'keys' => [],
        ]);
        $this->assertStringContainsString("\nlocal_time.time_zone = +1\nlocal_time.summer_time = 1\nlocal_time.dst_time_type = 1\n"
            . "local_time.start_time = 3/5/7/2\nlocal_time.end_time = 10/5/7/3\nlocal_time.offset_time = 60\n", $out);
    }
}
