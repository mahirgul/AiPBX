<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/services/CdrRecordingDeletion.php';
require_once dirname(__DIR__, 2) . '/src/services/CdrReportService.php';

final class CdrRecordingDeletionTest extends TestCase
{
    private string $tempRec = '';
    private string $sharedRec = '';

    protected function setUp(): void
    {
        Fixtures::load();
        $_SESSION['user_id'] = 1;
        $_SESSION['csrf_token'] = 'cdr-del-csrf';
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM cdr_recording_deletions WHERE linked_id LIKE 'zz-del-%'");
        $db->exec("DELETE FROM cdr_ai WHERE call_id LIKE 'zz-del-%'");
        $db->exec("DELETE FROM callcenter_notes WHERE call_id LIKE 'zz-del-%'");
        $db->exec("DELETE FROM asteriskcdr WHERE linkedid LIKE 'zz-del-%' OR uniqueid LIKE 'zz-del-%'");
        if ($this->tempRec !== '' && is_file($this->tempRec)) {
            @unlink($this->tempRec);
        }
        if ($this->sharedRec !== '' && is_file($this->sharedRec)) {
            @unlink($this->sharedRec);
        }
    }

    public function testProcessDeletesMultiLegCdrAiNotesAndLocalRecording(): void
    {
        $db = getDB();
        $linked = 'zz-del-linked-1';
        $u1 = 'zz-del-u1';
        $u2 = 'zz-del-u2';
        $recPath = '';
        if (is_dir(MONITOR_STORAGE_PATH) && is_writable(MONITOR_STORAGE_PATH)) {
            $recPath = rtrim(MONITOR_STORAGE_PATH, '/') . '/zz-del-test-' . bin2hex(random_bytes(4)) . '.wav';
            file_put_contents($recPath, str_repeat('R', 128));
            $this->tempRec = $recPath;
        }

        $ins = $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, linkedid, userfield)
            VALUES (NOW(), '\"100\" <100>', '100', '200', 'from-internal', 'PJSIP/100-sip-0001', 'PJSIP/200-sip-0002', 'Dial', '', 20, 15, 'ANSWERED', 3, '100', ?, ?, ?)");
        $ins->execute([$u1, $linked, $recPath]);
        $id1 = (int) $db->lastInsertId();
        $ins->execute([$u2, $linked, '']);
        $id2 = (int) $db->lastInsertId();

        // Seed cdr_ai on the secondary leg id AND callcenter_notes on secondary uniqueid
        $db->prepare("INSERT INTO cdr_ai (cdr_id, call_id, transcript, summary, engine) VALUES (?, ?, 'hello', 'sum', 'local')")
            ->execute([$id2, $u2]);
        $db->prepare("INSERT INTO callcenter_notes (call_id, agent_extension, notes, disposition) VALUES (?, '100', 'test note', 'ok')")
            ->execute([$u2]);

        CdrRecordingDeletion::enqueue($db, $id1, $linked, 1);
        $this->assertTrue(CdrRecordingDeletion::process($db, $id1));

        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM asteriskcdr WHERE linkedid = '{$linked}'")->fetchColumn());
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM cdr_ai WHERE cdr_id IN ({$id1}, {$id2}) OR call_id = '{$u2}'")->fetchColumn());
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM callcenter_notes WHERE call_id = '{$u2}'")->fetchColumn());
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM cdr_recording_deletions WHERE cdr_id = {$id1}")->fetchColumn());
        if ($recPath !== '') {
            $this->assertFileDoesNotExist($recPath);
        }
    }

    public function testSharedRecordingIsPreservedWhenReferencedByAnotherCall(): void
    {
        if (!is_dir(MONITOR_STORAGE_PATH) || !is_writable(MONITOR_STORAGE_PATH)) {
            $this->markTestSkipped('MONITOR_STORAGE_PATH not writable in test environment');
        }
        $db = getDB();
        $shared = rtrim(MONITOR_STORAGE_PATH, '/') . '/zz-del-shared-' . bin2hex(random_bytes(4)) . '.wav';
        file_put_contents($shared, str_repeat('S', 128));
        $this->sharedRec = $shared;

        $ins = $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, linkedid, userfield)
            VALUES (NOW(), '\"100\" <100>', '100', '200', 'from-internal', 'PJSIP/100-sip-0001', 'PJSIP/200-sip-0002', 'Dial', '', 20, 15, 'ANSWERED', 3, '100', ?, ?, ?)");
        $ins->execute(['zz-del-sh1', 'zz-del-sh-link1', $shared]);
        $id1 = (int) $db->lastInsertId();
        $ins->execute(['zz-del-sh2', 'zz-del-sh-link2', $shared]);

        CdrRecordingDeletion::enqueue($db, $id1, 'zz-del-sh-link1', 1);
        $this->assertTrue(CdrRecordingDeletion::process($db, $id1));

        $this->assertFileExists($shared, 'Shared recording referenced by another linkedid must not be deleted');
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM asteriskcdr WHERE id = {$id1}")->fetchColumn());
    }

    public function testNonAdminCannotDeleteMultiLegCallAnsweredByOtherExtension(): void
    {
        $db = getDB();
        $linked = 'zz-del-multileg-guard';
        $ins = $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, linkedid, userfield)
            VALUES (NOW(), ?, ?, ?, 'from-internal', ?, ?, 'Dial', '', 20, 15, ?, 3, ?, ?, ?, '')");
        // Leg 1: extension 3001 rang (NO ANSWER)
        $ins->execute(['"05321112233" <05321112233>', '05321112233', '3001', 'PJSIP/trunk-0001', 'PJSIP/3001-sip-0001', 'NO ANSWER', '3001', 'zz-del-ml1', $linked]);
        $leg1 = (int) $db->lastInsertId();
        // Leg 2: extension 3002 answered the transferred/queue call
        $ins->execute(['"05321112233" <05321112233>', '05321112233', '3002', 'PJSIP/trunk-0001', 'PJSIP/3002-sip-0002', 'ANSWERED', '3002', 'zz-del-ml2', $linked]);

        $deleted = CdrReportService::deleteCdr($leg1, 'cdr-del-csrf', true, false, '3001');
        $this->assertFalse($deleted, 'Non-admin user must not delete a linkedid containing an answered sibling leg belonging to another extension');
        $this->assertSame(2, (int) $db->query("SELECT COUNT(*) FROM asteriskcdr WHERE linkedid = '{$linked}'")->fetchColumn());
    }

    public function testUnwritableLocalRecordingLeavesJobImmediatelyDueWithoutBackoff(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root bypasses directory write permission checks');
        }
        if (!is_dir(MONITOR_STORAGE_PATH) || !is_writable(MONITOR_STORAGE_PATH)) {
            $this->markTestSkipped('MONITOR_STORAGE_PATH not writable in test environment');
        }
        $db = getDB();
        $subDir = rtrim(MONITOR_STORAGE_PATH, '/') . '/zz-del-ro-' . bin2hex(random_bytes(4));
        mkdir($subDir, 0755);
        $recPath = $subDir . '/call.wav';
        file_put_contents($recPath, str_repeat('R', 128));
        chmod($subDir, 0555);
        clearstatcache(true, $subDir);
        $linked = 'zz-del-ro-link';
        $id = 0;

        try {
            $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, linkedid, userfield)
                VALUES (NOW(), '\"100\" <100>', '100', '200', 'from-internal', 'PJSIP/100-01', 'PJSIP/200-01', 'Dial', '', 20, 15, 'ANSWERED', 3, '100', 'zz-del-ro-u1', ?, ?)")
                ->execute([$linked, $recPath]);
            $id = (int) $db->lastInsertId();

            CdrRecordingDeletion::enqueue($db, $id, $linked, 1);
            $this->assertFalse(CdrRecordingDeletion::process($db, $id));

            $row = $db->query("SELECT attempts, next_attempt_at <= NOW() AS is_due FROM cdr_recording_deletions WHERE cdr_id = {$id}")->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($row);
            $this->assertSame(0, (int) $row['attempts'], 'Unwritable local spool dir must not increment attempts');
            $this->assertSame(1, (int) $row['is_due'], 'Job must remain immediately due for the privileged worker');
            $this->assertFileExists($recPath);

            // Once writable (simulating the root worker), the job finishes cleanly.
            chmod($subDir, 0755);
            clearstatcache(true, $subDir);
            $this->assertTrue(CdrRecordingDeletion::process($db, $id));
            $this->assertFileDoesNotExist($recPath);
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM cdr_recording_deletions WHERE cdr_id = {$id}")->fetchColumn());
        } finally {
            @chmod($subDir, 0755);
            if (is_file($recPath)) {
                @unlink($recPath);
            }
            if (is_dir($subDir)) {
                @rmdir($subDir);
            }
            if ($id > 0) {
                $db->exec("DELETE FROM cdr_recording_deletions WHERE cdr_id = {$id}");
                $db->exec("DELETE FROM asteriskcdr WHERE id = {$id}");
            }
        }
    }

    public function testDeferAfterErrorRecordsLastErrorAndAdvancesNextAttempt(): void
    {
        $db = getDB();
        $linked = 'zz-del-corrupt-json';
        $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, linkedid, userfield)
            VALUES (NOW(), '\"100\" <100>', '100', '200', 'from-internal', 'PJSIP/100-01', 'PJSIP/200-01', 'Dial', '', 10, 5, 'ANSWERED', 3, '100', 'zz-del-err-u1', ?, '')")
            ->execute([$linked]);
        $id = (int) $db->lastInsertId();

        CdrRecordingDeletion::enqueue($db, $id, $linked, 1);
        $db->prepare('UPDATE cdr_recording_deletions SET recordings = ? WHERE cdr_id = ?')
            ->execute(['{not valid json', $id]);

        $caught = null;
        try {
            CdrRecordingDeletion::process($db, $id);
        } catch (Throwable $e) {
            $caught = $e;
            CdrRecordingDeletion::deferAfterError($db, $id, $e);
        }

        $this->assertInstanceOf(JsonException::class, $caught);
        $row = $db->query("SELECT attempts, last_error, next_attempt_at > NOW() AS is_deferred FROM cdr_recording_deletions WHERE cdr_id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertNotSame('', trim((string) $row['last_error']));
        $this->assertSame(1, (int) $row['is_deferred'], 'Failed job must be deferred so the worker does not crash-loop');
    }
}
