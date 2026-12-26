<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/TimeConditionService.php';
require_once dirname(__DIR__, 2) . '/src/services/RouteService.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncTimeConditions.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncGeneralDialplan.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncOutboundDialplan.php';

final class DayNightAndPinRouteTest extends TestCase
{
    private PDO $db;
    private string $csrf = 'test-csrf-w4-dn-pin';
    /** @var list<int> */
    private array $tcIds = [];
    /** @var list<int> */
    private array $tgIds = [];

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $_SESSION['csrf_token'] = $this->csrf;
        $_SESSION['user_id'] = null;
        $this->tcIds = [];
        $this->tgIds = [];
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        foreach (glob(ASTERISK_PBX_DIR . '/pinsets/route_*.conf') ?: [] as $f) {
            @unlink($f);
        }
        @unlink(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
        @unlink(ASTERISK_PBX_DIR . '/extensions_general.conf');
    }

    private function cleanup(): void
    {
        $this->db->exec("DELETE FROM pbx_time_conditions WHERE title LIKE 'zz_w4_%'");
        $this->db->exec("DELETE FROM pbx_time_groups WHERE title LIKE 'zz_w4_%'");
        $this->db->exec("DELETE FROM pbx_outbound_routes WHERE route_name LIKE 'zz_w4_%'");
        $this->db->exec("DELETE FROM pbx_lamp_states WHERE name LIKE 'TC%'");
        foreach ($this->tcIds as $id) {
            @unlink(ASTERISK_PBX_DIR . "/extensions_timecondition_{$id}.conf");
        }
    }

    public function testDayNightOverrideCycleAndDialplanGeneration(): void
    {
        $this->db->exec(
            "INSERT INTO pbx_time_groups (title, time_start, time_end, days_of_week, is_active)
             VALUES ('zz_w4_hours', '09:00:00', '18:00:00', '1,2,3,4,5', 1)"
        );
        $tgId = (int) $this->db->lastInsertId();
        $this->tgIds[] = $tgId;

        $save = TimeConditionService::saveTimeCondition([
            'csrf_token' => $this->csrf,
            'title' => 'zz_w4_main_daynight',
            'time_group_id' => $tgId,
            'match_dest_type' => 'hangup',
            'match_dest_id' => '',
            'nomatch_dest_type' => 'hangup',
            'nomatch_dest_id' => '',
            'override_code' => '*2899',
            'is_active' => 1,
        ]);
        $this->assertTrue($save['success'], (string) ($save['error'] ?? ''));

        $tcId = (int) $this->db->query("SELECT id FROM pbx_time_conditions WHERE title = 'zz_w4_main_daynight'")->fetchColumn();
        $this->assertGreaterThan(0, $tcId);
        $this->tcIds[] = $tcId;

        // Duplicate override_code rejected
        $dupSave = TimeConditionService::saveTimeCondition([
            'csrf_token' => $this->csrf,
            'title' => 'zz_w4_main_daynight_2',
            'time_group_id' => $tgId,
            'match_dest_type' => 'hangup',
            'match_dest_id' => '',
            'nomatch_dest_type' => 'hangup',
            'nomatch_dest_id' => '',
            'override_code' => '*2899',
            'is_active' => 1,
        ]);
        $this->assertFalse($dupSave['success']);

        // Explicit mode transitions + BLF lamp state
        $r1 = TimeConditionService::setOverride($tcId, 'force_closed');
        $this->assertSame('force_closed', $r1['mode']);
        $this->assertSame('BUSY', $r1['lamp_state']);
        $this->assertSame('force_closed', $this->db->query("SELECT override_mode FROM pbx_time_conditions WHERE id = {$tcId}")->fetchColumn());

        $r2 = TimeConditionService::setOverride($tcId, 'force_open');
        $this->assertSame('force_open', $r2['mode']);
        $this->assertSame('RINGING', $r2['lamp_state']);

        $r3 = TimeConditionService::setOverride($tcId, 'auto');
        $this->assertSame('auto', $r3['mode']);
        $this->assertSame('NOT_INUSE', $r3['lamp_state']);

        // Toggle cycle: auto -> force_closed -> force_open -> auto
        $this->assertSame('force_closed', TimeConditionService::toggleOverride($tcId)['mode']);
        $this->assertSame('force_open', TimeConditionService::toggleOverride($tcId)['mode']);
        $this->assertSame('auto', TimeConditionService::toggleOverride($tcId)['mode']);

        // Sync dialplan and assert AstDB override + BLF hint + SHELL toggle (never System())
        // Dialed toggle codes (*28<id> and custom override_code) are gated inside [featurecodes-pbx].
        $this->assertTrue(syncTimeCondition($tcId));
        $tcConf = (string) file_get_contents(ASTERISK_PBX_DIR . "/extensions_timecondition_{$tcId}.conf");
        $this->assertStringContainsString("DB(TC_OVERRIDE/{$tcId})", $tcConf);
        $this->assertStringContainsString("[app-tc-toggle-{$tcId}]", $tcConf);
        $this->assertStringContainsString("exten => TC{$tcId},hint,Custom:TC{$tcId}", $tcConf);
        $this->assertStringNotContainsString("exten => *28{$tcId},1,Goto(s,1)", $tcConf);
        $this->assertStringNotContainsString("exten => *2899,1,Goto(s,1)", $tcConf);
        $this->assertStringContainsString("feature_code_action.php tc_toggle {$tcId}", $tcConf);
        $this->assertDoesNotMatchRegularExpression('/^\s*same => n,System/m', $tcConf);

        // Verify feature codes emit role-gated single/multi-digit patterns + custom override_code
        $this->assertTrue(syncFeatureCodes());
        $fcConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
        $this->assertStringContainsString('exten => _*28X,1,Set(TC_ID=', $fcConf);
        $this->assertStringContainsString('exten => _*28X.,1,Set(TC_ID=', $fcConf);
        $this->assertStringContainsString("exten => *2899,1,Set(TC_ID={$tcId})", $fcConf);
        $this->assertStringContainsString('exten => dnt_toggle_run,1,NoOp(', $fcConf);

        // Verify general dialplan includes [app-tc-toggle-<id>]
        $this->assertTrue(syncGeneralDialplan());
        $genConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
        $this->assertStringContainsString("include => app-tc-toggle-{$tcId}", $genConf);

        // The included context holds only the hint: nothing an extension can dial switches
        // day/night past the feature code's role gate.
        $this->assertMatchesRegularExpression("/\\[app-tc-toggle-{$tcId}\\]\\nexten => TC{$tcId},hint,Custom:TC{$tcId}\\n\\n\\[app-tc-toggle-run-{$tcId}\\]\\nexten => s,1,/", $tcConf);
        $this->assertStringNotContainsString("include => app-tc-toggle-run-", $genConf);
        $this->assertStringContainsString("app-tc-toggle-run-\${TC_ID},s,1", $fcConf);
        $this->assertStringNotContainsString("app-tc-toggle-\${TC_ID},s,1", $fcConf);
    }

    public function testInvalidOverrideModeThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TimeConditionService::setOverride(1, 'invalid_mode');
    }

    public function testOutboundRoutePinValidationEncryptionAndDialplanSync(): void
    {
        // Rejects PIN on emergency route
        $emg = RouteService::saveOutboundRoute([
            'csrf_token' => $this->csrf,
            'route_name' => 'zz_w4_emg_pin',
            'match_pattern' => '112',
            'trunk_name' => [Fixtures::TRUNK_NAME],
            'trunk_cid' => [''],
            'is_emergency' => '1',
            'pin_required' => '1',
            'pin_codes' => '1234',
        ]);
        $this->assertFalse($emg['success']);

        // Rejects invalid PIN format
        $badFmt = RouteService::saveOutboundRoute([
            'csrf_token' => $this->csrf,
            'route_name' => 'zz_w4_bad_pin',
            'match_pattern' => '_905XXXXXXXXX',
            'trunk_name' => [Fixtures::TRUNK_NAME],
            'trunk_cid' => [''],
            'pin_required' => '1',
            'pin_codes' => '12a4',
        ]);
        $this->assertFalse($badFmt['success']);

        // Rejects missing PIN when pin_required = 1 on create
        $missingPin = RouteService::saveOutboundRoute([
            'csrf_token' => $this->csrf,
            'route_name' => 'zz_w4_no_pin',
            'match_pattern' => '_905XXXXXXXXX',
            'trunk_name' => [Fixtures::TRUNK_NAME],
            'trunk_cid' => [''],
            'pin_required' => '1',
            'pin_codes' => '',
        ]);
        $this->assertFalse($missingPin['success']);

        // Valid save encrypts PINs via SecretBox
        $saved = RouteService::saveOutboundRoute([
            'csrf_token' => $this->csrf,
            'route_name' => 'zz_w4_pin_route',
            'match_pattern' => '_905XXXXXXXXX',
            'trunk_name' => [Fixtures::TRUNK_NAME],
            'trunk_cid' => [''],
            'pin_required' => '1',
            'pin_codes' => "1234, 5678\n901234",
            'is_active' => '1',
        ]);
        $this->assertTrue($saved['success'], (string) ($saved['error'] ?? ''));

        $row = $this->db->query("SELECT * FROM pbx_outbound_routes WHERE route_name = 'zz_w4_pin_route'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row);
        $routeId = (int) $row['id'];
        $this->assertSame(1, (int) $row['pin_required']);
        $this->assertStringNotContainsString('1234', (string) $row['pin_codes_encrypted']);
        $this->assertSame(['1234', '5678', '901234'], RouteService::decryptPinCodes((string) $row['pin_codes_encrypted']));

        // Blank edit keeps existing encrypted PINs intact
        $kept = RouteService::saveOutboundRoute([
            'csrf_token' => $this->csrf,
            'route_id' => $routeId,
            'route_name' => 'zz_w4_pin_route',
            'match_pattern' => '_905XXXXXXXXX',
            'trunk_name' => [Fixtures::TRUNK_NAME],
            'trunk_cid' => [''],
            'pin_required' => '1',
            'pin_codes' => '',
            'is_active' => '1',
        ]);
        $this->assertTrue($kept['success'], (string) ($kept['error'] ?? ''));
        $afterEditEnc = (string) $this->db->query("SELECT pin_codes_encrypted FROM pbx_outbound_routes WHERE id = {$routeId}")->fetchColumn();
        $this->assertSame(['1234', '5678', '901234'], RouteService::decryptPinCodes($afterEditEnc));

        // Sync dialplan and assert pinset file + fax bypass + Authenticate()
        $this->assertTrue(syncOutboundDialplan());
        $pinFile = ASTERISK_PBX_DIR . "/pinsets/route_{$routeId}.conf";
        $this->assertFileExists($pinFile);
        $this->assertSame("1234\n5678\n901234\n", file_get_contents($pinFile));

        $outConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
        $this->assertStringContainsString("GotoIf(\$[\"\${AIPBX_FAX}\" = \"1\"]?pinok_{$routeId})", $outConf);
        $this->assertStringContainsString("Authenticate({$pinFile},,6)", $outConf);
        $this->assertStringContainsString("same => n(pinok_{$routeId}),NoOp(", $outConf);

        // Disabling PIN cleans up stale pinset file on next sync
        $disabled = RouteService::saveOutboundRoute([
            'csrf_token' => $this->csrf,
            'route_id' => $routeId,
            'route_name' => 'zz_w4_pin_route',
            'match_pattern' => '_905XXXXXXXXX',
            'trunk_name' => [Fixtures::TRUNK_NAME],
            'trunk_cid' => [''],
            'pin_required' => '0',
            'pin_codes' => '',
            'is_active' => '1',
        ]);
        $this->assertTrue($disabled['success']);
        $this->assertTrue(syncOutboundDialplan());
        $this->assertFileDoesNotExist($pinFile);
    }
}
