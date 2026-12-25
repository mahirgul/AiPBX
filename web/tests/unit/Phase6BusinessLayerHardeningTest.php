<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';
require_once dirname(__DIR__, 2) . '/src/internal_numbers.php';
require_once dirname(__DIR__, 2) . '/src/text_fax_helper.php';
require_once dirname(__DIR__, 2) . '/src/services/XlsxWriter.php';
require_once dirname(__DIR__, 2) . '/src/services/FileStorageService.php';
require_once dirname(__DIR__, 2) . '/src/services/SftpArchiveDriver.php';
require_once dirname(__DIR__, 2) . '/src/services/DataSourceService.php';
require_once dirname(__DIR__, 2) . '/src/services/CustomDialplanService.php';
require_once dirname(__DIR__, 2) . '/src/services/MailTemplateService.php';
require_once dirname(__DIR__, 2) . '/src/services/NightGuardService.php';
require_once dirname(__DIR__, 2) . '/src/services/InboundNormService.php';
require_once dirname(__DIR__, 2) . '/src/services/PrivacyService.php';
require_once dirname(__DIR__, 2) . '/src/services/tts/TtsProviders.php';
require_once dirname(__DIR__, 2) . '/src/repositories/CcBoardRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/CdrReportRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/PauseReportRepository.php';
require_once dirname(__DIR__, 2) . '/src/repositories/QueueLogRepository.php';
require_once dirname(__DIR__, 2) . '/api/mobile/auth_helper.php';

use PBX\Destinations\DestinationRegistry;

final class Phase6BusinessLayerHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
        $_SESSION['csrf_token'] = 'p6-csrf';
        $_SESSION['user_id'] = 1;
    }

    public function testAxiomaticDesignDagHasNoPhase6CyclesOrUpwardLayerImports(): void
    {
        $root = dirname(__DIR__, 2);

        // 1. No upward Service -> api/ imports in FileStorageService & VoicemailAiService
        foreach (['src/services/FileStorageService.php', 'src/services/VoicemailAiService.php'] as $rel) {
            $code = (string) file_get_contents($root . '/' . $rel);
            $this->assertStringNotContainsString('api/mobile/auth_helper.php', $code, "{$rel} must use L0 PortalSecrets instead of api/");
        }

        // 2. No upward Repository -> Service imports across decoupled Phase 6 repositories
        foreach ([
            'src/repositories/DashboardRepository.php',
            'src/repositories/QueueReportRepository.php',
            'src/repositories/QueueLogRepository.php',
            'src/repositories/PauseReasonRepository.php',
            'src/repositories/MyPhoneRepository.php',
            'src/repositories/TimeConditionRepository.php',
            'src/repositories/MailSettingsRepository.php',
        ] as $rel) {
            $code = (string) file_get_contents($root . '/' . $rel);
            $this->assertDoesNotMatchRegularExpression('/require_once[^\n]*\/services\//', $code, "{$rel} must not depend upward on src/services/");
            $this->assertStringNotContainsString('DestinationRegistry.php', $code, "{$rel} must not depend on modules/");
        }
        $mailRepo = (string) file_get_contents($root . '/src/repositories/MailSettingsRepository.php');
        $this->assertDoesNotMatchRegularExpression('/\b(shell_exec|exec|proc_open)\s*\(/', $mailRepo, 'MailSettingsRepository must remain pure DB');

        // 3. Static require_once cycle check across all Phase 6 decoupled service pairs
        $targets = [
            'src/services/ai/CloudAiService.php',
            'src/services/AiTtsService.php',
            'src/services/PrivacyService.php',
            'src/services/privacy/PrivacyDataSubjectHelper.php',
            'src/services/privacy/PrivacyRecordingRemoval.php',
            'src/services/privacy/PiiRedactor.php',
            'src/services/CdrRecordingDeletion.php',
            'src/services/CdrAiService.php',
            'src/services/VoicemailService.php',
            'src/services/VoicemailAiService.php',
            'src/services/RecordingStorage.php',
            'src/services/DataSourceService.php',
            'src/services/ExternalDbQueryService.php',
            'src/services/PhonebookService.php',
            'src/services/SqlTemplateHelper.php',
        ];
        $adj = [];
        foreach ($targets as $rel) {
            $abs = realpath($root . '/' . $rel);
            $this->assertNotFalse($abs, $rel);
            $code = (string) file_get_contents($abs);
            $edges = [];
            if (preg_match_all('/require_once\s+([^;]+);/', $code, $m)) {
                foreach ($m[1] as $expr) {
                    $resolved = null;
                    if (preg_match("/__DIR__\s*\.\s*'([^']+)'/", $expr, $p)) {
                        $resolved = realpath(dirname($abs) . $p[1]);
                    } elseif (preg_match("/dirname\(__DIR__(?:,\s*(\d+))?\)\s*\.\s*'([^']+)'/", $expr, $p)) {
                        $levels = isset($p[1]) && $p[1] !== '' ? (int) $p[1] : 1;
                        $resolved = realpath(dirname($abs, $levels + 1) . $p[2]);
                    }
                    if ($resolved !== false && $resolved !== null) {
                        $edges[] = $resolved;
                    }
                }
            }
            $adj[$abs] = array_values(array_unique($edges));
        }

        $state = []; // 0=unvisited, 1=visiting, 2=done
        $hasCycle = false;
        $cyclePath = '';
        $dfs = static function (string $node, array $stack) use (&$dfs, &$state, &$hasCycle, &$cyclePath, $adj): void {
            $state[$node] = 1;
            $stack[] = basename($node);
            foreach ($adj[$node] ?? [] as $next) {
                if (!isset($adj[$next])) {
                    continue;
                }
                if (($state[$next] ?? 0) === 1) {
                    $hasCycle = true;
                    $cyclePath = implode(' -> ', array_merge($stack, [basename($next)]));
                    return;
                }
                if (($state[$next] ?? 0) === 0) {
                    $dfs($next, $stack);
                    if ($hasCycle) {
                        return;
                    }
                }
            }
            $state[$node] = 2;
        };
        foreach (array_keys($adj) as $node) {
            if (($state[$node] ?? 0) === 0) {
                $dfs($node, []);
            }
        }
        $this->assertFalse($hasCycle, 'Circular dependency detected: ' . $cyclePath);
    }

    public function testSsrfGuardsForStorageSftpDataSourceAndGoogleTts(): void
    {
        foreach ([
            'http://127.0.0.1:9000',
            'http://[::1]:9000',
            'http://localhost:9000',
            'http://169.254.169.254',
            'http://metadata.google.internal',
            'http://[fd00:ec2::254]',
            'http://0.0.0.0:9000',
            'http://100.64.0.1:9000',
        ] as $bad) {
            $this->assertFalse(FileStorageService::validEndpoint($bad), "S3 endpoint {$bad} must be rejected");
        }
        $this->assertTrue(FileStorageService::validEndpoint('https://192.168.1.50:9000'));
        $this->assertTrue(FileStorageService::validEndpoint('https://s3.eu-central-1.amazonaws.com'));

        foreach (['127.0.0.1', '::1', 'localhost', '169.254.169.254', 'metadata.google.internal', 'fd00:ec2::254'] as $badHost) {
            try {
                SftpArchiveDriver::validateConfig([
                    'host' => $badHost, 'port' => '22', 'user' => 'arch', 'password' => 'secret', 'base_path' => '/backups',
                ]);
                $this->fail("SFTP host {$badHost} must be rejected");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $validSftp = SftpArchiveDriver::validateConfig([
            'host' => '192.168.10.20',
            'port' => '22',
            'user' => 'arch',
            'password' => 'secret',
            'known_hosts' => '192.168.10.20 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
            'base_path' => '/backups',
        ]);
        $this->assertSame('192.168.10.20', $validSftp['host']);

        // DataSourceService must reject placeholders in scheme or host
        $badHostErr = DataSourceService::validate(['type' => 'http', 'url' => 'https://{caller_id}.example.com/hook', 'method' => 'GET']);
        $this->assertArrayHasKey('url', $badHostErr);
        $badSchemeErr = DataSourceService::validate(['type' => 'http', 'url' => '{input}://example.com/hook', 'method' => 'GET']);
        $this->assertArrayHasKey('url', $badSchemeErr);

        // Google TTS service account must reject non-Google token_uri
        $rogueSa = json_encode([
            'client_email' => 'bot@project.iam.gserviceaccount.com',
            'private_key' => "-----BEGIN PRIVATE KEY-----\nMIIBVQIBADANBgkqhkiG9w0BAQEFAASCAT8wggE7AgEAAkEA\n-----END PRIVATE KEY-----\n",
            'token_uri' => 'https://attacker.example/oauth/token',
        ]);
        try {
            GoogleTts::validateServiceAccount((string) $rogueSa);
            $this->fail('Rogue Google token_uri must be rejected');
        } catch (\Throwable $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function testXlsxFormulaNeutralizationAndStreamingBuild(): void
    {
        $this->assertSame("'=1+1", XlsxWriter::neutralizeFormula('=1+1'));
        $this->assertSame("'+cmd|' /C calc'!A0", XlsxWriter::neutralizeFormula("+cmd|' /C calc'!A0"));
        $this->assertSame("'-2+3", XlsxWriter::neutralizeFormula('-2+3'));
        $this->assertSame("'@SUM(1+1)", XlsxWriter::neutralizeFormula('@SUM(1+1)'));
        $this->assertSame("'  =HYPERLINK(\"http://evil\")", XlsxWriter::neutralizeFormula('  =HYPERLINK("http://evil")'));
        $this->assertSame("'\t=1+1", XlsxWriter::neutralizeFormula("\t=1+1"));
        $this->assertSame('+905321112233', XlsxWriter::neutralizeFormula('+905321112233'), 'E.164 numbers stay unquoted');
        $this->assertSame('-', XlsxWriter::neutralizeFormula('-'), 'Standalone dash stays intact');

        $w = new XlsxWriter();
        $w->addSheet('Audit', [['Header', 'Phone', 'Evil'], ['ok', '+905321112233', '=CMD()']]);
        $bytes = $w->build();
        $tmp = tempnam(sys_get_temp_dir(), 'p6xlsx');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $bytes);
        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('<t xml:space="preserve">+905321112233</t>', $sheet);
            $this->assertStringContainsString('<t xml:space="preserve">&apos;=CMD()</t>', $sheet);
            $zip->close();
        } finally {
            @unlink($tmp);
        }
    }

    public function testCustomDialplanDangerousCallsAndDestinationRegistryAndBatchOwners(): void
    {
        foreach ([
            'exten => s,1,Exec(System(id))',
            'exten => s,1,TryExec(AGI(evil.py))',
            'exten => s,1,AGI(/tmp/x.sh)',
            'exten => s,1,Monitor(wav,foo,m)',
            'exten => s,1,Set(X=${STAT(e,/etc/shadow)})',
            'exten => s,1,Set(X=${ENV(DB_PASS)})',
            'exten => s,1,Set(X=${FILE_COUNT_LINE(/etc/passwd)})',
            'exten => s,1,Set(X=${DB_KEYS(ampuser)})',
            'exten => s,1,MixMonitor(/tmp/a.wav,b(1,2),/bin/sh -c id)',
        ] as $danger) {
            $this->assertNotNull(CustomDialplanService::containsDangerousCall($danger), "Must block: {$danger}");
        }
        $this->assertNull(CustomDialplanService::containsDangerousCall('exten => s,1,MixMonitor(/tmp/a.wav,b(1,2))'));

        $this->assertArrayHasKey('pbx_parking', DestinationRegistry::DEST_COLUMNS);
        $this->assertContains('busy_dest', DestinationRegistry::DEST_COLUMNS['pbx_ivr_data_steps']);
        $this->assertSame(0, DestinationRegistry::usageCount('extension', []));

        // Batch internalNumberOwners matches single internalNumberOwner
        $db = getDB();
        $db->exec("DELETE FROM sys_users WHERE username = 'zz_batch_owner'");
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active)
                VALUES ('zz_batch_owner', 'x', 'Batch Owner', 'user', '9861', 'sip', 1)");
            $batch = internalNumberOwners(['9861', '9862']);
            $this->assertArrayHasKey('9861', $batch);
            $this->assertArrayNotHasKey('9862', $batch);
            $this->assertSame(internalNumberOwner('9861'), $batch['9861']);
        } finally {
            $db->exec("DELETE FROM sys_users WHERE username = 'zz_batch_owner'");
        }
    }

    public function testCallCenterRbacCdrEmptyExtGuardAndRemoteQueueRecording(): void
    {
        // cc_agent must NEVER get global queue access (null) from boardVisibleQueues even though seed grants cc_board.view/queue_monitor.view
        $db = getDB();
        $db->exec("DELETE FROM sys_users WHERE username = 'zz_cc_agent_rbac'");
        $prevSession = [
            'user_id' => $_SESSION['user_id'] ?? null,
            'role' => $_SESSION['role'] ?? null,
            'roles' => $_SESSION['roles'] ?? null,
            'user_role' => $_SESSION['user_role'] ?? null,
            'user_roles' => $_SESSION['user_roles'] ?? null,
            'extension' => $_SESSION['extension'] ?? null,
        ];
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active)
                VALUES ('zz_cc_agent_rbac', 'x', 'Restricted Agent', 'cc_agent', '9865', 'sip', 1)");
            $uid = (int) $db->lastInsertId();
            $_SESSION['user_id'] = $uid;
            $_SESSION['role'] = 'cc_agent';
            $_SESSION['roles'] = ['cc_agent'];
            $_SESSION['user_role'] = 'cc_agent';
            $_SESSION['user_roles'] = ['cc_agent'];
            $_SESSION['extension'] = '9865';

            $visible = CcBoardRepository::boardVisibleQueues(['id' => $uid, 'role' => 'cc_agent', 'roles' => ['cc_agent'], 'extension' => '9865'], '9865');
            $this->assertIsArray($visible, 'cc_agent must receive scoped queue list, never null (global access)');
        } finally {
            foreach ($prevSession as $k => $v) {
                if ($v === null) {
                    unset($_SESSION[$k]);
                } else {
                    $_SESSION[$k] = $v;
                }
            }
            $db->exec("DELETE FROM sys_users WHERE username = 'zz_cc_agent_rbac'");
        }

        // Non-admin with empty extension must see 0 CDRs and 0 pause records
        $this->assertSame([], CdrReportRepository::search(false, '', null, null, '', '', '', 1, 50));
        $this->assertSame([], PauseReportRepository::search(date('Y-m-d', strtotime('-7 days')), date('Y-m-d'), false, '', '', ''));

        // Mobile permission helper enforces read_only_admin write ban
        $this->assertTrue(mobileUserHasPermission(['role' => 'admin', 'roles' => ['admin']], 'my_phone', 'delete'));
        $this->assertFalse(mobileUserHasPermission(['role' => 'read_only_admin', 'roles' => ['read_only_admin']], 'my_phone', 'edit'));
        $this->assertFalse(mobileUserHasPermission(['role' => 'read_only_admin', 'roles' => ['read_only_admin']], 'my_phone', 'delete'));

        // QueueLogRepository marks remote s3:/sftp: recordings as has_recording=true
        $db->exec("DELETE FROM cc_queue_logs WHERE call_id = 'zz-remote-q-call'");
        $db->exec("DELETE FROM asteriskcdr WHERE uniqueid = 'zz-remote-q-call'");
        try {
            $now = time();
            $db->prepare("INSERT INTO cc_queue_logs (time_id, created_at, call_id, queue_name, agent, event, data1, data2)
                VALUES (?, NOW(), 'zz-remote-q-call', 'support', 'NONE', 'ENTERQUEUE', '', '05321112233')")->execute([$now]);
            $db->exec("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, linkedid, userfield)
                VALUES (NOW(), '05321112233', '05321112233', 'support', 'from-trunk', 'PJSIP/trunk-1', 'PJSIP/100-1', 'Queue', 'support', 10, 5, 'ANSWERED', 3, '100', 'zz-remote-q-call', 'zz-remote-q-call', 's3:recordings/2026/01/test.mp3')");
            $res = QueueLogRepository::searchGrouped($now - 60, $now + 60, '', '', 'zz-remote-q-call', [], 1, 10);
            $this->assertCount(1, $res['logs']);
            $this->assertTrue($res['logs'][0]['has_recording'], 'Remote s3: recording must report has_recording=true');
        } finally {
            $db->exec("DELETE FROM cc_queue_logs WHERE call_id = 'zz-remote-q-call'");
            $db->exec("DELETE FROM asteriskcdr WHERE uniqueid = 'zz-remote-q-call'");
        }
    }

    public function testSettingsCacheInvalidationAndMailAndTextFaxSanitizers(): void
    {
        // Warm cache, mutate via service, verify cache invalidated immediately
        $orig = getSystemSetting('inbound_norm_enabled', '1');
        try {
            InboundNormService::setEnabled(['csrf_token' => 'p6-csrf', 'enabled' => 0]);
            $this->assertSame('0', (string) getSystemSetting('inbound_norm_enabled', '1'));
            InboundNormService::setEnabled(['csrf_token' => 'p6-csrf', 'enabled' => 1]);
            $this->assertSame('1', (string) getSystemSetting('inbound_norm_enabled', '0'));
        } finally {
            setSystemSetting('inbound_norm_enabled', (string) $orig);
        }

        // MailTemplateService::sender() rejects leading-dash sendmail option injection
        $origFrom = getSystemSetting('portal_email_from_address', '');
        try {
            setSystemSetting('portal_email_from_address', '-oQ/tmp@example.com');
            [$addr] = MailTemplateService::sender('portal');
            $this->assertStringStartsNotWith('-', $addr);
        } finally {
            setSystemSetting('portal_email_from_address', (string) $origFrom);
        }

        // TextFaxHelper strips dangerous CSS url/position and caps oversized HTML to MAX_HTML_BYTES
        $clean = TextFaxHelper::sanitizeHtml('<p style="color: #112233; background: url(http://169.254.169.254/a); position: fixed; font-size: 14px">Hi</p>');
        $this->assertStringContainsString('font-size: 14px', $clean);
        $this->assertStringNotContainsString('url(', $clean);
        $this->assertStringNotContainsString('position', $clean);

        $capped = TextFaxHelper::sanitizeHtml('<p>' . str_repeat('A', TextFaxHelper::MAX_HTML_BYTES + 1024) . '</p>');
        $this->assertLessThanOrEqual(TextFaxHelper::MAX_HTML_BYTES + 32, strlen($capped));
    }
}
