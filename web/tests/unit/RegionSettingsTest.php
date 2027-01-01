<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/core/BaseController.php';
require_once __DIR__ . '/../../src/controllers/AsteriskSettingsController.php';
require_once __DIR__ . '/../../src/services/RegionSettingsService.php';

class RegionSettingsTest extends TestCase
{
    public function testZonesAndTonesAreOnlyFromTheLists(): void
    {
        $this->assertTrue(RegionSettingsService::validTimezone('America/Chicago'));
        $this->assertTrue(RegionSettingsService::validTimezone('UTC'));
        foreach (['', 'Mars/Base', '../../etc/passwd', 'Europe/Vienna; reboot'] as $bad) {
            $this->assertFalse(RegionSettingsService::validTimezone($bad), $bad);
        }
        $this->assertTrue(RegionSettingsService::validTone('tr'));
        $this->assertTrue(RegionSettingsService::validTone('us'));
        foreach (['', 'xx', 'TR', 'us; x'] as $bad) {
            $this->assertFalse(RegionSettingsService::validTone($bad), $bad);
        }
    }

    public function testASaveWithoutAValidTokenChangesNothing(): void
    {
        $r = RegionSettingsService::save(['csrf_token' => 'wrong', 'system_timezone' => 'UTC', 'tone_country' => 'us']);
        $this->assertFalse($r['success']);
    }

    public function testTheTonesOfTurkeyAreInTheRepository(): void
    {
        $conf = (string) file_get_contents(__DIR__ . '/../../../conf/asterisk/indications.conf');
        $this->assertStringContainsString('[tr]', $conf);
        $this->assertStringContainsString('busy = 450/500,0/500', $conf);
    }

    public function testResolveActiveTabWhitelistsKnownTabs(): void
    {
        foreach (AsteriskSettingsController::ALLOWED_TABS as $tab) {
            $this->assertSame($tab, AsteriskSettingsController::resolveActiveTab($tab));
        }
        $this->assertSame('pjsip', AsteriskSettingsController::resolveActiveTab(''));
        $this->assertSame('pjsip', AsteriskSettingsController::resolveActiveTab('invalid_tab'));
        $this->assertSame('pjsip', AsteriskSettingsController::resolveActiveTab('../lang'));
    }

    public function testSaveUnifiedSettingsPersistsRegionDateAndTimeFormat(): void
    {
        $prevDate = getDateFormatSetting();
        $prevTime = getTimeFormatSetting();
        $prevFake = PrivHelper::$fake;
        PrivHelper::$fake = static fn (array $args, ?string $input = null): array => ['success' => true, 'output' => ''];
        $db = getDB();
        $db->beginTransaction();
        try {
            $token = getCSRFToken();
            $res = AsteriskSettingsController::saveUnifiedSettings([
                'csrf_token' => $token,
                'system_timezone' => RegionSettingsService::systemTimezone(),
                'tone_country' => '',
                'date_format' => 'Y-m-d',
                'time_format' => '12h',
            ]);
            $this->assertTrue($res['success'], (string) ($res['error'] ?? ''));
            $this->assertSame('Y-m-d', getDateFormatSetting());
            $this->assertSame('12h', getTimeFormatSetting());
        } finally {
            PrivHelper::$fake = $prevFake;
            $db->rollBack();
            setSystemSetting('date_format', $prevDate);
            setSystemSetting('time_format', $prevTime);
        }
    }
}
