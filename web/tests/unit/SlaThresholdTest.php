<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/QueueStats.php';
require_once __DIR__ . '/../../src/services/AsteriskSettingsService.php';
require_once __DIR__ . '/../../src/repositories/QueueReportRepository.php';

/**
 * Verifies Issue #323: cc_sla_threshold_seconds configuration, validation,
 * persistence, and consistency across Call Center Board, Queue Reports, and PBX Settings.
 */
final class SlaThresholdTest extends TestCase
{
    private ?string $originalSetting = null;
    private array $sessionBackup = [];

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION;
        $row = getDB()->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'cc_sla_threshold_seconds'")->fetchColumn();
        $this->originalSetting = ($row === false) ? null : (string) $row;
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        $db = getDB();
        if ($this->originalSetting === null) {
            $db->exec("DELETE FROM sys_settings WHERE setting_key = 'cc_sla_threshold_seconds'");
        } else {
            $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('cc_sla_threshold_seconds', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                ->execute([$this->originalSetting]);
        }
        $db->exec('DELETE FROM sys_pending_sync');
        resetSystemSettingsCache();
    }

    public function testClampSlaThresholdEnforcesValidBoundsAndDefault(): void
    {
        $this->assertSame(20, QueueStats::clampSlaThreshold(0));
        $this->assertSame(20, QueueStats::clampSlaThreshold(-15));
        $this->assertSame(5, QueueStats::clampSlaThreshold(1));
        $this->assertSame(5, QueueStats::clampSlaThreshold(5));
        $this->assertSame(45, QueueStats::clampSlaThreshold(45));
        $this->assertSame(300, QueueStats::clampSlaThreshold(300));
        $this->assertSame(300, QueueStats::clampSlaThreshold(999));
    }

    public function testSaveAndReadSlaThreshold(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key = 'cc_sla_threshold_seconds'");
        resetSystemSettingsCache();
        $this->assertSame(20, QueueStats::slaThreshold());

        $saved = QueueStats::saveSlaThreshold(45);
        $this->assertSame(45, $saved);
        $this->assertSame(45, QueueStats::slaThreshold());
        $this->assertSame('45', getSystemSetting('cc_sla_threshold_seconds', '20'));
    }

    public function testSaveSlaThresholdRejectsOutOfRangeValues(): void
    {
        foreach ([0, 4, 301, -10] as $bad) {
            try {
                QueueStats::saveSlaThreshold($bad);
                $this->fail("Expected InvalidArgumentException for SLA threshold {$bad}");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testBoardHistoryUsesConfiguredSlaThreshold(): void
    {
        if (!defined('CC_DISPATCH_ACTIVE')) {
            define('CC_DISPATCH_ACTIVE', true);
        }
        require_once __DIR__ . '/../../api/cc_actions/board.php';

        QueueStats::saveSlaThreshold(35);
        $history = ccBoardHistory(getDB(), null, 'today');
        $this->assertSame(35, $history['sla_threshold']);
    }

    public function testAsteriskSettingsPersistsOrPreservesSlaThreshold(): void
    {
        $_SESSION['csrf_token'] = 'sla-settings-csrf';
        $_SESSION['user_id'] = null;

        QueueStats::saveSlaThreshold(40);
        // Saving PBX settings without cc_sla_threshold_seconds preserves the stored value.
        $res1 = AsteriskSettingsService::saveSettings([
            'csrf_token' => 'sla-settings-csrf',
            'rtp_start' => '10000',
            'rtp_end' => '12999',
            'udptl_start' => '4100',
            'udptl_end' => '4999',
        ]);
        $this->assertTrue($res1['success'], $res1['error'] ?? '');
        resetSystemSettingsCache();
        $this->assertSame(40, QueueStats::slaThreshold());

        // Saving PBX settings with cc_sla_threshold_seconds updates and clamps it.
        $res2 = AsteriskSettingsService::saveSettings([
            'csrf_token' => 'sla-settings-csrf',
            'rtp_start' => '10000',
            'rtp_end' => '12999',
            'udptl_start' => '4100',
            'udptl_end' => '4999',
            'cc_sla_threshold_seconds' => '60',
        ]);
        $this->assertTrue($res2['success'], $res2['error'] ?? '');
        resetSystemSettingsCache();
        $this->assertSame(60, QueueStats::slaThreshold());
    }
}
