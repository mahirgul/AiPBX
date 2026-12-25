<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ScheduledTasksTest extends TestCase
{
    private ?int $taskId = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Make sure table exists
        $db = getDB();
        $db->exec('DELETE FROM pbx_scheduled_task_versions');
        $db->exec('DELETE FROM pbx_scheduled_task_runs');
        $db->exec('DELETE FROM pbx_scheduled_tasks');
    }

    protected function tearDown(): void
    {
        if ($this->taskId !== null) {
            ScheduledTaskService::deleteTask($this->taskId);
        }
        parent::tearDown();
    }

    public function testSaveValidation(): void
    {
        // Invalid name and cron
        $res = ScheduledTaskService::saveTask([
            'name' => '',
            'cron_expression' => 'bad cron',
            'script_type' => 'ruby', // unsupported
            'script_content' => '',
        ]);

        $this->assertFalse($res['ok']);
        $this->assertArrayHasKey('name', $res['errors']);
        $this->assertArrayHasKey('cron_expression', $res['errors']);
        $this->assertArrayHasKey('script_type', $res['errors']);
        $this->assertArrayHasKey('script_content', $res['errors']);
    }

    public function testCreateAndEditTask(): void
    {
        $save = ScheduledTaskService::saveTask([
            'name' => 'CDR Export Daily',
            'description' => 'Exports daily CDR to backup directory',
            'is_active' => 1,
            'cron_expression' => '0 3 * * *',
            'script_type' => 'shell',
            'script_content' => 'echo "Exporting CDRs..."',
            'timeout_sec' => 120,
            'memory_limit_mb' => 128,
            'cpu_limit_pct' => 40,
        ], 1);

        $this->assertTrue($save['ok']);
        $this->taskId = (int)$save['id'];
        $this->assertGreaterThan(0, $this->taskId);

        // Check details
        $details = ScheduledTaskService::getTaskDetails($this->taskId);
        $this->assertNotNull($details);
        $this->assertSame('CDR Export Daily', $details['name']);
        $this->assertSame(1, (int)$details['is_active']);
        $this->assertCount(1, $details['versions']);

        // Update task with new content
        $update = ScheduledTaskService::saveTask([
            'id' => $this->taskId,
            'name' => 'CDR Export Daily v2',
            'cron_expression' => '*/15 * * * *',
            'script_type' => 'shell',
            'script_content' => 'echo "Exporting CDRs v2..."',
        ], 1);

        $this->assertTrue($update['ok']);
        $details2 = ScheduledTaskService::getTaskDetails($this->taskId);
        $this->assertSame('CDR Export Daily v2', $details2['name']);
        $this->assertCount(2, $details2['versions']);
    }

    public function testThePortalNeverRunsATaskItself(): void
    {
        // Tests run as an ordinary user, like the portal (www-data): there is no
        // unsandboxed fallback, the run is refused and recorded as failed.
        $save = ScheduledTaskService::saveTask(['name' => 'Refused', 'is_active' => 1, 'cron_expression' => '* * * * *',
            'script_type' => 'shell', 'script_content' => 'touch /tmp/aipbx_task_must_not_run']);
        $this->assertTrue($save['ok']);
        $this->taskId = (int) $save['id'];
        @unlink('/tmp/aipbx_task_must_not_run');

        $result = ScheduledTaskRunner::run($this->taskId, 'manual');
        $this->assertFalse($result['ok']);
        $this->assertSame(t('scheduled_tasks.err_not_root'), $result['error']);
        $this->assertFileDoesNotExist('/tmp/aipbx_task_must_not_run');
        $details = ScheduledTaskService::getTaskDetails($this->taskId);
        $this->assertSame('failed', $details['runs'][0]['status']);
        $this->assertContains('notice:scheduled_task_' . $this->taskId, array_column(NoticeService::forUser(1)['open'], 'key'), 'a failed run is an alert');
    }

    public function testSandboxRunsAsTheTaskUserWithOnlyItsFolderWritable(): void
    {
        $cmd = ScheduledTaskRunner::sandboxCommand(['id' => 7, 'timeout_sec' => 60, 'memory_limit_mb' => 128, 'cpu_limit_pct' => 20, 'network_access' => 0],
            3, '/var/lib/aipbx-tasks/7', '/run/aipbx-tasks/x.sh', '/bin/bash');
        foreach (["--uid=aipbx-task", "'ProtectSystem=strict'", "'ReadWritePaths=/var/lib/aipbx-tasks/7'", "'TemporaryFileSystem=/var/lib/aipbx-tasks'", "'BindPaths=/var/lib/aipbx-tasks/7'", "'InaccessiblePaths=-/etc/asterisk'", "'InaccessiblePaths=-/var/www'", "'InaccessiblePaths=-/var/lib/aipbx'", "'ProtectHome=yes'",
                  "'NoNewPrivileges=yes'", "'MemoryMax=128M'", "'CPUQuota=20%'", "'RuntimeMaxSec=60'", "'PrivateNetwork=yes'"] as $part) {
            $this->assertStringContainsString($part, $cmd);
        }
        $net = ScheduledTaskRunner::sandboxCommand(['id' => 7, 'network_access' => 1], 3, '/d', '/d/s.sh', '/bin/bash');
        $this->assertStringNotContainsString('PrivateNetwork', $net, 'network access asked for');

        $withEnv = ScheduledTaskRunner::sandboxCommand(['id' => 7, 'network_access' => 1], 3, '/d', '/d/s.sh', '/bin/bash', 'aipbx-task-', '/run/aipbx-tasks/test.env');
        $this->assertStringContainsString("'EnvironmentFile=/run/aipbx-tasks/test.env'", $withEnv);

        $bad = ScheduledTaskService::saveTask(['name' => 'BadDB', 'cron_expression' => '0 3 * * *', 'script_type' => 'shell', 'script_content' => 'true', 'external_db_id' => 999999]);
        $this->assertFalse($bad['ok']);
        $this->assertArrayHasKey('external_db_id', $bad['errors']);
    }

    public function testRunNowIsOnlyARequest(): void
    {
        $save = ScheduledTaskService::saveTask(['name' => 'Queued', 'cron_expression' => '0 3 * * *', 'script_type' => 'shell', 'script_content' => 'true']);
        $this->taskId = (int) $save['id'];
        $this->assertTrue(ScheduledTaskRepository::requestRun($this->taskId));
        $taken = array_column(ScheduledTaskRepository::takeRunRequests(), 'id');
        $this->assertContains((string) $this->taskId, array_map('strval', $taken));
        $this->assertSame([], ScheduledTaskRepository::takeRunRequests(), 'taken once');
    }

    public function testRootNeverWorksInAFolderTheTaskOrThePortalCanWrite(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/ScheduledTaskRunner.php');
        $this->assertStringNotContainsString('/var/lib/aipbx/tasks', $src);
        $this->assertStringNotContainsString("'.run_'", $src, 'the script must not be written into the task folder');
        $this->assertStringStartsNotWith('/var/lib/aipbx/', ScheduledTaskRunner::BASE_DIR . '/');

        $install = (string) file_get_contents(dirname(__DIR__, 3) . '/install.sh');
        foreach (glob(dirname(__DIR__, 3) . '/scripts/install/*.sh') ?: [] as $step) {
            $install .= "\n" . (string) file_get_contents($step);
        }
        $this->assertStringContainsString('install -d -o root -g root -m 0755 /var/lib/aipbx-tasks', $install);
    }

    public function testEncryptedEnvVarsAreStoredEncryptedMaskedInUiAndDecryptedForRunner(): void
    {
        $save = ScheduledTaskService::saveTask([
            'name' => 'Env Secret Task',
            'cron_expression' => '0 3 * * *',
            'script_type' => 'shell',
            'script_content' => 'echo ok',
            'env_vars' => "API_TOKEN=super-secret-123\nLD_PRELOAD=/tmp/evil.so\nAIPBX_DB_PASS=override\nSFTP_HOST=sftp.example.com",
        ], 1);
        $this->assertTrue($save['ok']);
        $this->taskId = (int) $save['id'];

        $rawRow = ScheduledTaskRepository::findById($this->taskId);
        $this->assertIsArray($rawRow);
        $storedJson = (string) ($rawRow['env_vars'] ?? '');
        $this->assertStringNotContainsString('super-secret-123', $storedJson);
        $this->assertStringNotContainsString('LD_PRELOAD', $storedJson);
        $this->assertStringNotContainsString('AIPBX_DB_PASS', $storedJson);

        // UI details mask secrets while preserving keys
        $details = ScheduledTaskService::getTaskDetails($this->taskId);
        $this->assertSame("API_TOKEN=********\nSFTP_HOST=********", $details['env_vars'] ?? '');

        // Decryption for runner restores original plaintext
        $decrypted = ScheduledTaskService::decodeEnvVars($storedJson, false);
        $this->assertSame([
            'API_TOKEN' => 'super-secret-123',
            'SFTP_HOST' => 'sftp.example.com',
        ], $decrypted);

        // Updating with ******** preserves existing secret, while changing SFTP_HOST updates it
        $upd = ScheduledTaskService::saveTask([
            'id' => $this->taskId,
            'name' => 'Env Secret Task',
            'cron_expression' => '0 3 * * *',
            'script_type' => 'shell',
            'script_content' => 'echo ok',
            'env_vars' => "API_TOKEN=********\nSFTP_HOST=new.example.com\nAIPBX_API_TOKEN=forged\nAIPBX_EXPORT_DB_USER=forged",
        ], 1);
        $this->assertTrue($upd['ok']);
        $updatedRow = ScheduledTaskRepository::findById($this->taskId);
        $this->assertSame([
            'API_TOKEN' => 'super-secret-123',
            'SFTP_HOST' => 'new.example.com',
        ], ScheduledTaskService::decodeEnvVars((string) ($updatedRow['env_vars'] ?? ''), false));
    }

    public function testDataScopesPersonalDataAndAllowedViews(): void
    {
        $noPii = ScheduledTaskService::allowedViewsForTask([
            'data_scopes' => json_encode(['cdrs', 'extensions', 'phonebook', 'faxes', 'voicemail', 'queue_logs']),
            'allow_personal_data' => 0,
        ]);
        $this->assertSame(
            ['v_export_cdrs', 'v_export_queue_logs', 'v_export_extensions', 'v_export_faxes', 'v_export_voicemail'],
            $noPii
        );
        $this->assertNotContains('v_export_cdrs_pii', $noPii);
        $this->assertNotContains('v_export_extensions_pii', $noPii);
        $this->assertNotContains('v_export_phonebook_pii', $noPii);

        $withPii = ScheduledTaskService::allowedViewsForTask([
            'data_scopes' => json_encode(['cdrs', 'extensions', 'phonebook']),
            'allow_personal_data' => 1,
        ]);
        $this->assertSame(
            ['v_export_cdrs', 'v_export_cdrs_pii', 'v_export_extensions', 'v_export_extensions_pii', 'v_export_phonebook_pii'],
            $withPii
        );

        // Saving phonebook scope without allow_personal_data is rejected.
        $badPii = ScheduledTaskService::saveTask([
            'name' => 'Phonebook Missing PII Flag',
            'cron_expression' => '0 3 * * *',
            'script_type' => 'shell',
            'script_content' => 'echo hi',
            'data_scopes' => ['phonebook'],
            'allow_personal_data' => 0,
        ]);
        $this->assertFalse($badPii['ok']);
        $this->assertArrayHasKey('data_scopes', $badPii['errors']);

        // Disallowed wildcard API scope is rejected.
        $badApi = ScheduledTaskService::saveTask([
            'name' => 'Wildcard API Forbidden',
            'cron_expression' => '0 3 * * *',
            'script_type' => 'shell',
            'script_content' => 'echo hi',
            'api_scopes' => ['*'],
        ]);
        $this->assertFalse($badApi['ok']);
        $this->assertArrayHasKey('api_scopes', $badApi['errors']);

        // Valid scopes persist and restore cleanly.
        $ok = ScheduledTaskService::saveTask([
            'name' => 'Scoped Analytics Task',
            'cron_expression' => '0 4 * * *',
            'script_type' => 'python',
            'script_content' => 'print("ok")',
            'data_scopes' => ['cdrs', 'queue_logs'],
            'allow_personal_data' => 0,
            'api_scopes' => ['calls:read', 'queues:read'],
        ], 1);
        $this->assertTrue($ok['ok']);
        $this->taskId = (int) $ok['id'];
        $details = ScheduledTaskService::getTaskDetails($this->taskId);
        $this->assertSame(['cdrs', 'queue_logs'], $details['data_scopes_list']);
        $this->assertSame(['calls:read', 'queues:read'], $details['api_scopes_list']);
    }

    public function testLoopbackSandboxAndExportDbStatements(): void
    {
        $loopbackCmd = ScheduledTaskRunner::sandboxCommand([
            'id' => 9,
            'network_access' => 0,
            'api_scopes' => json_encode(['calls:read']),
        ], 4, '/var/lib/aipbx-tasks/9', '/run/aipbx-tasks/x.sh', '/bin/bash');

        $this->assertStringContainsString("'IPAddressDeny=any'", $loopbackCmd);
        $this->assertStringContainsString("'IPAddressAllow=localhost'", $loopbackCmd);
        $this->assertStringNotContainsString('PrivateNetwork=yes', $loopbackCmd);
        $this->assertStringNotContainsString('MemoryDenyWriteExecute', $loopbackCmd);

        foreach ([
            'CapabilityBoundingSet=',
            'AmbientCapabilities=',
            'RestrictNamespaces=yes',
            'ProtectKernelLogs=yes',
            'ProtectClock=yes',
            'ProtectHostname=yes',
            'SystemCallArchitectures=native',
            'UMask=0077',
            'InaccessiblePaths=-/etc/ai-pbx.env',
            'InaccessiblePaths=-/var/lib/mysql',
            'InaccessiblePaths=-/run/aipbx-plugins',
        ] as $prop) {
            $this->assertStringContainsString("'" . $prop . "'", $loopbackCmd);
        }
        $this->assertStringNotContainsString('InaccessiblePaths=-/run/mysqld', $loopbackCmd);
        $this->assertStringNotContainsString('InaccessiblePaths=-/run/aipbx-tasks', $loopbackCmd);

        $stmts = ScheduledTaskRunner::buildExportGrantStatements(
            'asterisk_test',
            'aipbx_exp_0123456789',
            'deadbeef1234',
            ['v_export_cdrs', 'v_export_faxes'],
            getDB()
        );
        $joined = implode("\n", $stmts);
        $this->assertStringContainsString("CREATE USER 'aipbx_exp_0123456789'@'localhost'", $joined);
        $this->assertStringContainsString("GRANT SELECT ON `asterisk_test`.`v_export_cdrs`", $joined);
        $this->assertStringContainsString("GRANT SELECT ON `asterisk_test`.`v_export_faxes`", $joined);
        $this->assertStringNotContainsString('asterisk_test.*', $joined);

        $drops = ScheduledTaskRunner::buildExportDropStatements('aipbx_exp_0123456789', getDB());
        $this->assertCount(2, $drops);
        $this->assertStringContainsString("DROP USER IF EXISTS 'aipbx_exp_0123456789'@'localhost'", $drops[0]);
    }

    public function testIssueAndRevokeScheduledTaskApiTokenAndViewsExist(): void
    {
        $issued = ApiTokenService::issueScheduledTaskToken(42, 'Nightly Report', ['calls:read', 'system:write', '*'], 900);
        try {
            $this->assertGreaterThan(0, $issued['id']);
            $this->assertSame(['calls:read'], $issued['scopes']);
            $row = DBHelper::fetchOne('SELECT allowed_ips, scopes_json, is_active FROM sys_api_tokens WHERE id = ?', [$issued['id']]);
            $this->assertIsArray($row);
            $this->assertSame('127.0.0.1, ::1', $row['allowed_ips']);
            $this->assertSame(['calls:read'], json_decode((string) $row['scopes_json'], true));
        } finally {
            ApiTokenService::revokeTokenById((int) $issued['id']);
        }
        $afterRevoke = DBHelper::fetchOne('SELECT id FROM sys_api_tokens WHERE id = ?', [$issued['id']]);
        $this->assertFalse($afterRevoke);

        // Verify least-privilege export SQL views exist in test DB and exclude password_hash / sip_password.
        $db = getDB();
        $views = $db->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (ScheduledTaskService::ALL_EXPORT_VIEWS as $v) {
            $this->assertContains($v, $views, "Missing SQL view {$v}");
        }
        $extCols = $db->query('SHOW COLUMNS FROM `v_export_extensions`')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotContains('password_hash', $extCols);
        $this->assertNotContains('sip_password', $extCols);
        $this->assertNotContains('email', $extCols);

        $extPiiCols = $db->query('SHOW COLUMNS FROM `v_export_extensions_pii`')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('email', $extPiiCols);
        $this->assertNotContains('password_hash', $extPiiCols);
        $this->assertNotContains('sip_password', $extPiiCols);
    }

    public function testCleanupStaleExportDbUsersRespectsRunningTasksAndUsernamePattern(): void
    {
        $executed = [];
        $fakePdo = new class($executed) extends PDO {
            /** @var list<string> */
            private array $log;
            public function __construct(array &$log)
            {
                $this->log = &$log;
            }
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return new class extends PDOStatement {
                    public function __construct() {}
                    /** @return list<string> */
                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return ['aipbx_exp_0123456789', 'aipbx_exp_invalid', 'root'];
                    }
                };
            }
            public function quote(string $string, int $type = PDO::PARAM_STR): string|false
            {
                return "'" . str_replace("'", "''", $string) . "'";
            }
            public function exec(string $statement): int|false
            {
                $this->log[] = $statement;
                return 0;
            }
        };

        $this->assertSame(0, ScheduledTaskRunner::cleanupStaleExportDbUsers($fakePdo, static fn(): bool => true));
        $this->assertSame([], $executed);

        $this->assertSame(1, ScheduledTaskRunner::cleanupStaleExportDbUsers($fakePdo, static fn(): bool => false));
        $this->assertCount(2, $executed);
        $this->assertStringContainsString('aipbx_exp_0123456789', $executed[0]);
        $this->assertStringContainsString('aipbx_exp_0123456789', $executed[1]);
    }

    public function testNonPiiExportViewsMaskExternalNumbersInCdrsAndQueueLogs(): void
    {
        $db = getDB();
        $uidOut = 'zz-export-out-' . bin2hex(random_bytes(4));
        $uidInt = 'zz-export-int-' . bin2hex(random_bytes(4));
        $qCall = 'zz-export-ql-' . bin2hex(random_bytes(4));
        try {
            // Outbound external call: src=1001, dst=+905321234567 -> agent_extension must be masked in v_export_cdrs
            $db->prepare(
                "INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, lastapp, duration, billsec, disposition, uniqueid, linkedid)
                 VALUES (NOW(), '1001', '1001', '+905321234567', 'from-internal', 'PJSIP/1001-01', 'Dial', 30, 20, 'ANSWERED', ?, ?),
                        (NOW(), '05559998877', '05559998877', '1001', 'from-external', 'PJSIP/tr-01', 'Dial', 20, 15, 'ANSWERED', ?, ?)"
            )->execute([$uidOut, $uidOut, $uidInt, $uidInt]);

            $outRow = $db->prepare('SELECT caller_num_masked, agent_extension FROM v_export_cdrs WHERE call_id = ?');
            $outRow->execute([$uidOut]);
            $out = $outRow->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($out);
            $this->assertSame('****', $out['caller_num_masked']);
            $this->assertSame('*********4567', $out['agent_extension'], 'external destination must be masked in non-PII v_export_cdrs');

            $intRow = $db->prepare('SELECT caller_num_masked, agent_extension FROM v_export_cdrs WHERE call_id = ?');
            $intRow->execute([$uidInt]);
            $int = $intRow->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($int);
            $this->assertSame('*******8877', $int['caller_num_masked']);
            $this->assertSame('1001', $int['agent_extension'], 'internal extension should remain visible');

            // Queue log ENTERQUEUE data2 holds raw caller phone -> must be masked; CONNECT metrics stay intact
            $db->prepare(
                "INSERT INTO cc_queue_logs (created_at, time_id, call_id, queue_name, agent, event, data1, data2, data3)
                 VALUES (NOW(), 1700000000, ?, 'support', 'NONE', 'ENTERQUEUE', '', '05329876543', '1'),
                        (NOW(), 1700000005, ?, 'support', 'Local/1001', 'CONNECT', '5', '1700000000.9', '3'),
                        (NOW(), 1700000010, ?, 'support', 'Local/1001', 'TRANSFER', '+905331112233', 'from-internal', '5'),
                        (NOW(), 1700000012, ?, 'support', 'Local/1001', 'TRANSFER', '1002', 'from-internal', '5')"
            )->execute([$qCall, $qCall, $qCall, $qCall]);

            $qStmt = $db->prepare('SELECT event, data1, data2 FROM v_export_queue_logs WHERE call_id = ? ORDER BY time_id ASC');
            $qStmt->execute([$qCall]);
            $qRows = $qStmt->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(4, $qRows);
            $this->assertSame('*******6543', $qRows[0]['data2'], 'ENTERQUEUE caller number must be masked in v_export_queue_logs');
            $this->assertSame('1700000000.9', $qRows[1]['data2'], 'CONNECT bridge ID must remain intact');
            $this->assertSame('*********2233', $qRows[2]['data1'], 'External TRANSFER destination must be masked');
            $this->assertSame('1002', $qRows[3]['data1'], 'Internal TRANSFER extension must remain visible');
        } finally {
            $db->prepare('DELETE FROM asteriskcdr WHERE uniqueid IN (?, ?)')->execute([$uidOut, $uidInt]);
            $db->prepare('DELETE FROM cc_queue_logs WHERE call_id = ?')->execute([$qCall]);
        }
    }
}
