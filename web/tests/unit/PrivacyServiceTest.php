<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/services/PrivacyService.php';
require_once dirname(__DIR__, 2) . '/src/services/ai/CloudAiService.php';

final class PrivacyServiceTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION['csrf_token'] = 'priv';
        if (DB_NAME !== 'asterisk_test') {
            $this->fail('tests must run only on asterisk_test');
        }
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'privacy_%'");
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'privacy'");
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'privacy_%'");
        $db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'privacy'");
    }

    public function testSaveRetentionAndRunPurge(): void
    {
        $res = PrivacyService::saveRetention([
            'csrf_token'          => 'priv',
            'retention_enabled'   => '1',
            'ret_recordings_days' => '90',
            'ret_voicemail_days'  => '60',
            'ret_fax_days'        => '120',
            'ret_chat_days'       => '180',
            'ret_cdr_days'        => '365',
            'ret_cdr_action'      => 'anonymize',
        ]);
        $this->assertTrue($res['success']);
        $this->assertArrayHasKey('message', $res);

        $badCsrf = PrivacyService::saveRetention([
            'csrf_token'          => 'invalid-token',
            'retention_enabled'   => '0',
        ]);
        $this->assertFalse($badCsrf['success']);
        $this->assertArrayHasKey('error', $badCsrf);

        $cfg = PrivacyService::settings();
        $this->assertTrue($cfg['retention_enabled']);
        $this->assertSame(90, $cfg['ret_recordings_days']);
        $this->assertSame(365, $cfg['ret_cdr_days']);
        $this->assertSame('anonymize', $cfg['ret_cdr_action']);

        $purge = PrivacyService::runRetentionPurge();
        $this->assertArrayHasKey('counts', $purge);
        $this->assertNotEmpty(PrivacyService::settings()['last_purge_at']);
    }

    public function testRetentionScrubsOldSurveyCallersAndKeepsScores(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO queue_survey_results (queue_name, caller, score, uniqueid, created_at)
                VALUES ('zz-retention', '+15550100001', 4, 'survey-ret-old', NOW() - INTERVAL 3 DAY),
                       ('zz-retention', '+15550100002', 5, 'survey-ret-new', NOW())");
            PrivacyDataSubjectHelper::runRetentionPurge([
                'ret_recordings_days' => 0, 'ret_voicemail_days' => 0, 'ret_fax_days' => 0,
                'ret_chat_days' => 0, 'ret_cdr_days' => 1, 'ret_cdr_action' => 'delete',
            ], static function (): void {});
            $old = $db->query("SELECT caller, score FROM queue_survey_results WHERE uniqueid = 'survey-ret-old'")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame('', $old['caller']);
            $this->assertSame(4, (int) $old['score']);
            $this->assertSame('+15550100002', $db->query("SELECT caller FROM queue_survey_results
                WHERE uniqueid = 'survey-ret-new'")->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }

    /** A transcript is the recording written down: it is deleted with the recording, not with the CDR. */
    public function testExpiredRecordingTakesItsTranscriptAlong(): void
    {
        $db = getDB();
        $ids = [];
        foreach (['old' => 200, 'new' => 1] as $tag => $days) {
            $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, billsec, duration, disposition, linkedid, uniqueid, userfield)
                VALUES (NOW() - INTERVAL ? DAY, '', '05051234567', '100', 'from-internal-pbx', 'PJSIP/tr1-01', 'PJSIP/100-01', 'Dial', 'PJSIP/100', 42, 45, 'ANSWERED', ?, ?, '')")
                ->execute([$days, "test-ret-ai-$tag", "test-ret-ai-$tag"]);
            $ids[$tag] = (int) $db->lastInsertId();
            $db->prepare("INSERT INTO cdr_ai (cdr_id, call_id, transcript) VALUES (?, ?, 'hello')")->execute([$ids[$tag], "test-ret-ai-$tag"]);
        }
        try {
            PrivacyService::saveRetention(['csrf_token' => 'priv', 'retention_enabled' => '1', 'ret_recordings_days' => '90',
                'ret_voicemail_days' => '0', 'ret_fax_days' => '0', 'ret_chat_days' => '0', 'ret_cdr_days' => '0', 'ret_cdr_action' => 'anonymize']);
            PrivacyService::runRetentionPurge();
            $left = $db->query("SELECT call_id FROM cdr_ai WHERE call_id LIKE 'test-ret-ai-%'")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['test-ret-ai-new'], $left);
            $this->assertSame(2, (int) $db->query("SELECT COUNT(*) FROM asteriskcdr WHERE linkedid LIKE 'test-ret-ai-%'")->fetchColumn());
        } finally {
            $db->exec("DELETE FROM cdr_ai WHERE call_id LIKE 'test-ret-ai-%'");
            $db->exec("DELETE FROM asteriskcdr WHERE linkedid LIKE 'test-ret-ai-%'");
        }
    }

    public function testRetentionPreservesPendingRecordingAndItsCdrReference(): void
    {
        $db = getDB();
        $path = 's3:recordings/retention-' . bin2hex(random_bytes(5)) . '.mp3';
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO asteriskcdr (calldate, src, dst, userfield)
                VALUES (NOW() - INTERVAL 3 DAY, '48210199001', '48210199002', ?)")->execute([$path]);
            $id = (int) $db->lastInsertId();

            $result = PrivacyDataSubjectHelper::runRetentionPurge([
                'ret_recordings_days' => 1, 'ret_voicemail_days' => 0, 'ret_fax_days' => 0,
                'ret_chat_days' => 0, 'ret_cdr_days' => 1, 'ret_cdr_action' => 'delete',
            ], static function (): void {});
            $row = $db->query("SELECT src, userfield FROM asteriskcdr WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['src' => 'REDACTED', 'userfield' => $path], $row);
            $this->assertGreaterThanOrEqual(1, $result['counts']['recordings_pending']);
            $this->assertStringContainsString('recordings_pending=', $result['summary']);
            $stmt = $db->prepare('SELECT recording_path FROM privacy_recording_removals WHERE path_hash = ?');
            $stmt->execute([hash('sha256', $path)]);
            $this->assertSame($path, $stmt->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }

    public function testSubjectErasureRetriesBucketFailureAndKeepsItsPendingStatus(): void
    {
        $db = getDB();
        $path = 's3:recordings/subject-' . bin2hex(random_bytes(5)) . '.mp3';
        $key = hash('sha256', $path);
        $mock = <<<'MOCK'
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
foreach (['502 Bad Gateway', '200 OK'] as $status) {
    $request = stream_socket_accept($server, 15);
    if ($request === false) exit(1);
    stream_set_timeout($request, 3);
    if (!str_starts_with((string) fgets($request), 'DELETE /api/internal/files?key=recordings%2Fsubject-')) exit(2);
    while (($line = fgets($request)) !== false && trim($line) !== '') {}
    fwrite($request, "HTTP/1.1 {$status}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($request);
}
MOCK;
        $server = proc_open([PHP_BINARY, '-r', $mock], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($server);
        $previousPort = getenv('CHAT_PORT');
        $db->beginTransaction();
        try {
            stream_set_timeout($pipes[1], 3);
            $address = (string) fgets($pipes[1]);
            $this->assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/', trim($address));
            putenv('CHAT_PORT=' . substr(trim($address), strlen('127.0.0.1:')));

            $number = '48210199327';
            $db->prepare("INSERT INTO asteriskcdr (calldate, src, dst, userfield) VALUES (NOW(), ?, '3000', ?)")
                ->execute([$number, $path]);
            $id = (int) $db->lastInsertId();
            $first = PrivacyService::eraseSubject($number);
            $this->assertFalse($first['success']);
            $this->assertSame(0, $first['recordings_deleted']);
            $this->assertSame(1, $first['recordings_pending']);
            $this->assertSame('REDACTED', $db->query("SELECT src FROM asteriskcdr WHERE id = {$id}")->fetchColumn());
            $this->assertSame(1, PrivacyService::eraseSubject('+' . $number)['recordings_pending']);

            $this->assertTrue(PrivacyRecordingRemoval::acquire($db));
            try {
                PrivacyRecordingRemoval::processDue($db);
                $this->assertSame($path, $db->query("SELECT userfield FROM asteriskcdr WHERE id = {$id}")->fetchColumn());
                $stmt = $db->prepare('SELECT attempts FROM privacy_recording_removals WHERE path_hash = ?');
                $stmt->execute([$key]);
                $this->assertSame(1, (int) $stmt->fetchColumn());
                $db->prepare('UPDATE privacy_recording_removals SET next_attempt_at = NOW() WHERE path_hash = ?')->execute([$key]);
                PrivacyRecordingRemoval::processDue($db);
            } finally {
                PrivacyRecordingRemoval::release($db);
            }
            $this->assertSame('', $db->query("SELECT userfield FROM asteriskcdr WHERE id = {$id}")->fetchColumn());
            $stmt->execute([$key]);
            $this->assertFalse($stmt->fetchColumn());
            $this->assertTrue(PrivacyService::eraseSubject($number)['success']);
        } finally {
            $db->rollBack();
            putenv($previousPort === false ? 'CHAT_PORT' : 'CHAT_PORT=' . $previousPort);
            fclose($pipes[1]);
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testApplyGlobalJurisdictionPresetsAndPeriodicBeep(): void
    {
        $res = PrivacyService::applyProfile(['csrf_token' => 'priv', 'jurisdiction_profile' => 'us_two_party']);
        $this->assertArrayHasKey('message', $res);
        $cfg = PrivacyService::settings();
        $this->assertSame('us_two_party', $cfg['jurisdiction_profile']);
        $this->assertSame(15, $cfg['recording_beep_sec']);
        $this->assertSame(',B(15)', PrivacyService::mixMonitorOptionSuffix());

        $hipaa = PrivacyService::applyProfile(['csrf_token' => 'priv', 'jurisdiction_profile' => 'hipaa']);
        $this->assertArrayHasKey('message', $hipaa);
        $this->assertTrue(PrivacyService::settings()['block_cloud_ai']);
        $this->assertFalse(CloudAiService::configured('openai'));
    }

    public function testSubjectLookupAndRightToErasureAnonymizesCdrs(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM asteriskcdr WHERE uniqueid = 'test-privacy-sar-1'");
        $stmt = $db->prepare(
            "INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, userfield)
             VALUES (NOW(), '\"Test Caller\" <05329998877>', '05329998877', '1000', 'from-trunk-inbound', 'PJSIP/trunk-1', 'PJSIP/1000-1', 'Dial', 'PJSIP/1000', 45, 40, 'ANSWERED', 3, '', 'test-privacy-sar-1', '')"
        );
        $stmt->execute();

        $lookup = PrivacyService::lookupSubject('05329998877');
        $this->assertNotNull($lookup);
        $this->assertGreaterThanOrEqual(1, $lookup['cdr_count']);

        $erased = PrivacyService::eraseSubject('05329998877');
        $this->assertArrayHasKey('message', $erased);

        $row = $db->query("SELECT src, clid FROM asteriskcdr WHERE uniqueid = 'test-privacy-sar-1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('REDACTED', $row['src']);
        $this->assertSame('REDACTED', $row['clid']);

        $db->exec("DELETE FROM asteriskcdr WHERE uniqueid = 'test-privacy-sar-1'");
    }

    public function testCrossBorderCloudAiLockBlocksCloudProviders(): void
    {
        PrivacyService::saveCompliance(['csrf_token' => 'priv', 'block_cloud_ai' => '1']);
        $this->assertTrue(PrivacyService::settings()['block_cloud_ai']);
        $this->assertFalse(CloudAiService::configured('openai'));

        PrivacyService::saveCompliance(['csrf_token' => 'priv']);
        $this->assertFalse(PrivacyService::settings()['block_cloud_ai']);
    }

    public function testAllRulesOffByDefaultAndTranscriptRedaction(): void
    {
        $cfg = PrivacyService::settings();
        $this->assertSame('off', $cfg['jurisdiction_profile']);
        $this->assertSame('off', $cfg['notice_mode']);
        $this->assertFalse($cfg['pci_pause_enabled']);
        $this->assertFalse($cfg['retention_enabled']);
        $this->assertFalse($cfg['block_cloud_ai']);
        $this->assertSame(0, $cfg['recording_beep_sec']);

        $raw = 'My card is 4532 0151 1283 0366, TCKN 12345678901, IBAN TR330006100519786457841326 and email test@example.com.';
        // When profile is 'off' and pci_pause_enabled is false, transcript is untouched
        $this->assertSame($raw, PrivacyService::redactTranscriptIfEnabled($raw));

        // Enable KVKK or PCI-DSS -> transcript is automatically redacted
        PrivacyService::applyProfile(['csrf_token' => 'priv', 'jurisdiction_profile' => 'kvkk']);
        $redacted = PrivacyService::redactTranscriptIfEnabled($raw);
        $this->assertStringContainsString('[REDACTED-CARD]', $redacted);
        $this->assertStringContainsString('[REDACTED-ID]', $redacted);
        $this->assertStringContainsString('[REDACTED-IBAN]', $redacted);
        $this->assertStringContainsString('[REDACTED-EMAIL]', $redacted);
        $this->assertStringNotContainsString('4532 0151 1283 0366', $redacted);
    }

    public function testDialplanNoticeConfigAndComplianceOverviewUsePbxAnnouncementsAndTwoFactorEnabled(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM pbx_announcements WHERE title = 'Privacy Test Notice'");
        $stmt = $db->prepare("INSERT INTO pbx_announcements (title, audio_file, is_active) VALUES (?, ?, 1)");
        $stmt->execute(['Privacy Test Notice', 'custom/privacy_test_notice']);
        $soundId = (int)$db->lastInsertId();

        $res = PrivacyService::saveNotice([
            'csrf_token' => 'priv',
            'notice_mode'      => 'optout',
            'notice_sound_id'  => (string)$soundId,
            'optout_digit'     => '9',
            'optout_timeout'   => '4',
            'recording_beep_sec' => '15',
            'pci_pause_enabled'  => '1',
        ]);
        $this->assertTrue($res['success']);

        $cfg = PrivacyService::dialplanNoticeConfig();
        $this->assertNotNull($cfg);
        $this->assertSame('optout', $cfg['mode']);
        $this->assertSame('custom/privacy_test_notice', $cfg['sound_path']);
        $this->assertSame('9', $cfg['optout_digit']);
        $this->assertSame(4, $cfg['optout_timeout']);

        $db->exec("DELETE FROM sys_users WHERE username = 'privacy_test_admin'");
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, role, is_active, two_factor_enabled) VALUES ('privacy_test_admin', 'x', 'Privacy Admin', 'admin', 1, 1)")->execute();

        $overview = PrivacyService::complianceOverview();
        $this->assertGreaterThanOrEqual(1, count($overview['sounds']));
        $this->assertGreaterThanOrEqual(1, $overview['admin_total_count']);
        $this->assertGreaterThanOrEqual(1, $overview['admin_2fa_count']);

        $db->exec("DELETE FROM sys_users WHERE username = 'privacy_test_admin'");
        $db->prepare("DELETE FROM pbx_announcements WHERE id = ?")->execute([$soundId]);
    }

    /** A caller that sends no token at all is refused too (it used to skip the check). */
    public function testMissingCsrfTokenIsRefused(): void
    {
        foreach (['applyProfile', 'saveNotice', 'saveRetention', 'saveCompliance'] as $fn) {
            $this->assertFalse(PrivacyService::$fn(['jurisdiction_profile' => 'off'])['success'], $fn);
        }
    }
}
