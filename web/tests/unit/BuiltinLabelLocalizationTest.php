<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/tests/ResetsSuperglobals.php';
require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/core/BaseRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/FeatureCodeRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/FeatureCodeService.php';
require_once dirname(__DIR__, 2) . '/src/repositories/PauseReasonRepository.php';

if (!defined('CC_DISPATCH_ACTIVE')) {
    define('CC_DISPATCH_ACTIVE', true);
}
require_once dirname(__DIR__, 2) . '/api/cc_actions/cc_lib.php';

final class BuiltinLabelLocalizationTest extends TestCase
{
    use ResetsSuperglobals;

    /** @var array<string, mixed>|null */
    private ?array $savedFeatureRow = null;

    protected function setUp(): void
    {
        parent::setUp();
        Fixtures::load();
        $_SESSION['user_id'] = 1;
        $_SESSION['csrf_token'] = 'i18n-262-csrf';
        $_SESSION['ui_language'] = 'en';
        unset($GLOBALS['AIPBX_REQUEST_LANGUAGE']);
        $this->savedFeatureRow = DBHelper::fetchOne("SELECT * FROM pbx_feature_codes WHERE feature_key = 'dnd_toggle' LIMIT 1") ?: null;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['AIPBX_REQUEST_LANGUAGE']);
        if ($this->savedFeatureRow !== null) {
            getDB()->prepare('UPDATE pbx_feature_codes SET title = ?, title_is_custom = ?, code = ?, allowed_roles = ?, is_active = ? WHERE id = ?')
                ->execute([
                    $this->savedFeatureRow['title'],
                    (int) ($this->savedFeatureRow['title_is_custom'] ?? 0),
                    $this->savedFeatureRow['code'],
                    $this->savedFeatureRow['allowed_roles'],
                    (int) $this->savedFeatureRow['is_active'],
                    (int) $this->savedFeatureRow['id'],
                ]);
        }
        getDB()->exec("DELETE FROM cc_pause_reasons WHERE code LIKE 'zz_262_%'");
        getDB()->exec("DELETE FROM cc_pause_logs WHERE agent_extension = '9899'");
        parent::tearDown();
    }

    public function testBuiltInFeatureCodesFollowLanguageAndPreserveRawTitle(): void
    {
        $row = [
            'feature_key' => 'queue_pause',
            'title' => 'Queue break (with break ID, *22<id>)',
            'title_is_custom' => 0,
        ];

        $_SESSION['ui_language'] = 'tr';
        $localizedTr = FeatureCodeRepository::localizeRow($row);
        $this->assertSame('Queue break (with break ID, *22<id>)', $localizedTr['title'], 'Raw DB title must never be mutated');
        $this->assertSame(t('fc.items.queue_pause'), $localizedTr['display_title']);
        $this->assertNotSame($localizedTr['title'], $localizedTr['display_title'], 'Turkish translation must differ from English default');

        $_SESSION['ui_language'] = 'de';
        $localizedDe = FeatureCodeRepository::localizeRow($row);
        $this->assertSame(t('fc.items.queue_pause'), $localizedDe['display_title']);
        $this->assertNotSame($localizedTr['display_title'], $localizedDe['display_title']);

        // Missing translation falls back to English via t()
        $_SESSION['ui_language'] = 'en';
        $this->assertSame('Queue break (with break ID, *22<id>)', FeatureCodeRepository::displayTitle($row));
    }

    public function testCustomFeatureCodeTitleSurvivesLanguageSwitchAndNonTitleEditsDoNotLockOutI18n(): void
    {
        $this->assertNotNull($this->savedFeatureRow, 'Expected dnd_toggle row in test DB');
        $id = (int) $this->savedFeatureRow['id'];
        $origCode = (string) $this->savedFeatureRow['code'];

        // Reset row to unmodified built-in default
        getDB()->prepare('UPDATE pbx_feature_codes SET title = ?, title_is_custom = 0 WHERE id = ?')
            ->execute([FeatureCodeRepository::BUILTIN_TITLES['dnd_toggle'], $id]);

        // Edit code only while active UI language is Turkish — must NOT write Turkish label back or set title_is_custom=1
        $_SESSION['ui_language'] = 'tr';
        $res1 = FeatureCodeService::saveFeatureCode([
            'csrf_token' => 'i18n-262-csrf',
            'feature_id' => $id,
            'title' => FeatureCodeRepository::BUILTIN_TITLES['dnd_toggle'],
            'code' => '*789',
            'allowed_roles' => '',
            'is_active' => 1,
        ], ['admin']);
        $this->assertTrue($res1['success']);

        $afterCodeEdit = DBHelper::fetchOne('SELECT feature_key, title, title_is_custom, code FROM pbx_feature_codes WHERE id = ?', [$id]);
        $this->assertSame(FeatureCodeRepository::BUILTIN_TITLES['dnd_toggle'], $afterCodeEdit['title']);
        $this->assertSame(0, (int) $afterCodeEdit['title_is_custom'], 'Non-title edit must keep title_is_custom=0');
        $this->assertSame(t('fc.items.dnd_toggle'), FeatureCodeRepository::displayTitle($afterCodeEdit));

        // Now admin sets a custom title — must stick in every language
        $res2 = FeatureCodeService::saveFeatureCode([
            'csrf_token' => 'i18n-262-csrf',
            'feature_id' => $id,
            'title' => 'Özel Rahatsız Etme',
            'code' => $origCode,
            'allowed_roles' => '',
            'is_active' => 1,
        ], ['admin']);
        $this->assertTrue($res2['success']);

        $afterTitleEdit = DBHelper::fetchOne('SELECT feature_key, title, title_is_custom FROM pbx_feature_codes WHERE id = ?', [$id]);
        $this->assertSame('Özel Rahatsız Etme', $afterTitleEdit['title']);
        $this->assertSame(1, (int) $afterTitleEdit['title_is_custom']);

        foreach (['en', 'tr', 'de'] as $lang) {
            $_SESSION['ui_language'] = $lang;
            $this->assertSame('Özel Rahatsız Etme', FeatureCodeRepository::displayTitle($afterTitleEdit));
        }
    }

    public function testPauseReasonLocalizationCustomPreservationAndApiCompatibility(): void
    {
        $db = getDB();
        // Verify seeded built-in rows received reason_key and name_is_custom = 0 from migration
        $seeded = $db->query("SELECT code, reason_key, name, name_is_custom FROM cc_pause_reasons WHERE reason_key IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $byKey = [];
        foreach ($seeded as $r) {
            $byKey[(string) $r['reason_key']] = $r;
        }
        $this->assertArrayHasKey('lunch', $byKey, 'Migration must backfill reason_key for unmodified built-in Lunch');
        $this->assertSame('Lunch', $byKey['lunch']['name']);
        $this->assertSame(0, (int) $byKey['lunch']['name_is_custom']);

        // Add a custom reason (new rows always get reason_key=NULL, name_is_custom=1)
        PauseReasonRepository::saveReason(0, 'zz_262_custom', 'Kaffeepause', '☕', 15, 95, 1, 1, 0);
        $customRow = $db->query("SELECT * FROM cc_pause_reasons WHERE code = 'zz_262_custom'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($customRow);
        $this->assertNull($customRow['reason_key']);
        $this->assertSame(1, (int) $customRow['name_is_custom']);

        // Check activeReasonPayload() in Turkish: legacy reasons stay raw, reason_options carry localized labels
        $_SESSION['ui_language'] = 'tr';
        $payload = PauseReasonRepository::activeReasonPayload();
        $this->assertContains('Lunch', $payload['reasons'], 'Legacy reasons array must keep raw values');
        $this->assertContains('Kaffeepause', $payload['reasons']);

        $optByVal = [];
        foreach ($payload['reason_options'] as $opt) {
            $optByVal[$opt['value']] = $opt;
        }
        $this->assertArrayHasKey('Lunch', $optByVal);
        $this->assertSame('lunch', $optByVal['Lunch']['reason_key']);
        $this->assertSame(t('pause_reasons.items.lunch'), $optByVal['Lunch']['label']);
        $this->assertNotSame('Lunch', $optByVal['Lunch']['label']);

        // Custom reason label stays unchanged across languages
        $this->assertSame('Kaffeepause', $optByVal['Kaffeepause']['label']);
        $this->assertNull($optByVal['Kaffeepause']['reason_key']);

        // ccAgentBreakStatus keeps raw pause_reason and adds localized pause_reason_label
        $db->exec("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status)
            VALUES ('9899', 'Agent 9899', 'Lunch', NOW(), 'PAUSED')");
        $status = ccAgentBreakStatus($db, '9899', []);
        $this->assertTrue($status['is_paused']);
        $this->assertSame('Lunch', $status['pause_reason']);
        $this->assertSame(t('pause_reasons.items.lunch'), $status['pause_reason_label']);
    }

    public function testPauseReasonNonNameEditPreservesLocalizationWhileRenameLocksCustom(): void
    {
        $db = getDB();
        $db->prepare("INSERT INTO cc_pause_reasons (code, reason_key, name, name_is_custom, icon, max_minutes, warn_on_exceed, auto_unpause, sort_order, is_active)
            VALUES ('zz_262_bi', NULL, 'Break', 0, '☕', 15, 1, 0, 96, 1)")->execute();
        $id = (int) $db->lastInsertId();

        // Non-name edit (only max_minutes changes) must NOT flip name_is_custom to 1
        PauseReasonRepository::saveReason($id, 'zz_262_bi', 'Break', '☕', 25, 96, 1, 1, 0);
        $after = $db->query("SELECT name, name_is_custom, max_minutes FROM cc_pause_reasons WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, (int) $after['name_is_custom']);
        $this->assertSame(25, (int) $after['max_minutes']);

        // Renaming flips name_is_custom to 1
        PauseReasonRepository::saveReason($id, 'zz_262_bi', 'Short Rest', '☕', 25, 96, 1, 1, 0);
        $renamed = $db->query("SELECT name, name_is_custom FROM cc_pause_reasons WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Short Rest', $renamed['name']);
        $this->assertSame(1, (int) $renamed['name_is_custom']);
    }
}
