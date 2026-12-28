<?php

declare(strict_types=1);

use App\Services\Push\ApnsPushProvider;
use App\Services\Push\CompositePushProvider;
use App\Services\Push\FcmPushProvider;
use App\Services\Push\PushProviderInterface;
use App\Services\Push\WebPushProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/auth.php';
require_once dirname(__DIR__, 2) . '/src/core/LoopbackAuth.php';
require_once dirname(__DIR__, 2) . '/src/core/ApiTokenScopes.php';
require_once dirname(__DIR__, 2) . '/src/core/ApiRequestContext.php';
require_once dirname(__DIR__, 2) . '/src/core/ResourceNormalizer.php';
require_once dirname(__DIR__, 2) . '/src/services/ApiTokenService.php';
require_once dirname(__DIR__, 2) . '/src/services/MeetingService.php';
require_once dirname(__DIR__, 2) . '/src/services/MobileAuthService.php';
require_once dirname(__DIR__, 2) . '/src/services/WebWidgetService.php';
require_once dirname(__DIR__, 2) . '/src/services/ExternalDbService.php';
require_once dirname(__DIR__, 2) . '/src/services/WebhookService.php';
require_once dirname(__DIR__, 2) . '/src/services/DirectorySyncService.php';
require_once dirname(__DIR__, 2) . '/src/services/directory/LdapDirectoryProvider.php';
require_once dirname(__DIR__, 2) . '/src/services/MsTeamsService.php';
require_once dirname(__DIR__, 2) . '/src/services/push/PushService.php';
require_once dirname(__DIR__, 2) . '/src/repositories/CcBoardRepository.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncWidgets.php';

/**
 * Phase 7 regression & architectural layer tests covering external HTTP/API attack surfaces:
 * - LoopbackAuth strict proxy rejection & scope-bound dialplan HMAC
 * - MeetingService IDOR block, secret separation, invite guard, RFC 5545 ICS escaping
 * - safeLocalRedirect() open-redirect hardening
 * - WebWidgetService callback cooldown, strict Origin check, refusal log throttling & SyncWidgets GROUP()
 * - REST API v1 & ApiTokenService fail-closed expiry, ResourceNormalizer secret stripping, pagination bounds
 * - MobileAuthService & CcBoardRepository multi-role / read_only_admin / supervised scope invariants
 * - ExternalDbService SQL parser + SSRF + credential-reuse guard, WebhookService IMDS/userinfo guard
 * - DirectorySyncService local-admin takeover block + LDAP SSRF guard
 * - MsTeamsService Unicode PS escaping + custom cert confinement + webhook masking
 * - Push providers (WebPush port 443, FCM projectId, APNs DER bounds, Composite WebPush routing)
 * - Axiomatic Design layer boundary gate (no src/ -> api/ upward coupling, zero api/cc_actions PHPStan baseline)
 */
final class Phase7ExternalApiHardeningTest extends TestCase
{
    public function testLoopbackAuthRejectsProxyHeadersAndQueryTokens(): void
    {
        $this->assertTrue(LoopbackAuth::isStrictLoopback(['REMOTE_ADDR' => '127.0.0.1']));
        $this->assertTrue(LoopbackAuth::isStrictLoopback(['REMOTE_ADDR' => '::1']));
        $this->assertFalse(LoopbackAuth::isStrictLoopback(['REMOTE_ADDR' => '192.0.2.10']));

        foreach ([
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED_HOST',
            'HTTP_X_FORWARDED_PROTO',
            'HTTP_X_REAL_IP',
            'HTTP_FORWARDED',
            'HTTP_VIA',
        ] as $header) {
            $this->assertFalse(
                LoopbackAuth::isStrictLoopback(['REMOTE_ADDR' => '127.0.0.1', $header => '198.51.100.1']),
                "Proxy header {$header} must be rejected"
            );
        }

        $tok = LoopbackAuth::dialplanToken('phonebook_name');
        $otherTok = LoopbackAuth::dialplanToken('queue_survey');
        $this->assertNotSame($tok, $otherTok);

        // Header token accepted on strict loopback
        $this->assertTrue(LoopbackAuth::verifyDialplan('phonebook_name', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET',
            'HTTP_X_AIPBX_INTERNAL' => $tok,
        ], []));

        // POST _k body token accepted on strict loopback
        $this->assertTrue(LoopbackAuth::verifyDialplan('phonebook_name', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'POST',
        ], ['_k' => $tok]));

        // GET _k must NOT be accepted (query string never accepted)
        $this->assertFalse(LoopbackAuth::verifyDialplan('phonebook_name', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET',
        ], ['_k' => $tok]));

        // Wrong scope rejected
        $this->assertFalse(LoopbackAuth::verifyDialplan('phonebook_name', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'POST',
        ], ['_k' => $otherTok]));

        // Proxied loopback rejected even with valid token
        $this->assertFalse(LoopbackAuth::verifyDialplan('phonebook_name', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
        ], ['_k' => $tok]));
    }

    public function testSafeLocalRedirectRejectsControlCharsBackslashesAndExternalUrls(): void
    {
        $this->assertSame('/dashboard?tab=1', safeLocalRedirect('/dashboard?tab=1'));
        $this->assertSame('/dashboard', safeLocalRedirect('/%09/evil.com'));
        $this->assertSame('/dashboard', safeLocalRedirect("/\t/evil.com"));
        $this->assertSame('/dashboard', safeLocalRedirect('/\\evil.com'));
        $this->assertSame('/dashboard', safeLocalRedirect('//evil.com'));
        $this->assertSame('/dashboard', safeLocalRedirect('https://evil.com/path'));
        $this->assertSame('/dashboard', safeLocalRedirect("/ok\r\nSet-Cookie: a=1"));
        $this->assertSame('/dashboard', safeLocalRedirect('/%0aevil'));
    }

    public function testMeetingServiceBlocksNumericIdIdorAndSeparatesSecrets(): void
    {
        $db = getDB();
        $res = MeetingService::saveMeeting([
            'title' => 'Phase7 Security Test Meeting',
            'scheduled_start' => date('Y-m-d H:i:s', time() + 3600),
            'duration_minutes' => 30,
        ]);
        $this->assertTrue($res['success'], $res['error'] ?? '');
        $meetingId = (int) ($res['meeting_id'] ?? 0);
        $this->assertGreaterThan(0, $meetingId);

        try {
            $meeting = MeetingService::getMeeting($meetingId);
            $this->assertNotNull($meeting);
            $meetingToken = (string) ($meeting['meeting_token'] ?? '');
            $this->assertMatchesRegularExpression('/^m_[0-9a-f]{32}$/', $meetingToken);

            // C1: Numeric ID must NOT resolve via public token resolver
            $this->assertNull(MeetingService::getMeetingByToken((string) $meetingId));
            $this->assertNull(MeetingService::resolveToken((string) $meetingId));
            $this->assertNull(MeetingService::resolveToken('m_' . str_repeat('a', 32) . "\n"));

            // Valid meeting token resolves properly
            $resolved = MeetingService::resolveToken($meetingToken);
            $this->assertIsArray($resolved);
            $this->assertSame($meetingId, (int) $resolved['meeting']['id']);

            // C2: staffJoinKey uses PortalSecrets::mobileTokenSecret() (never derived from guest SIP secret)
            $expectedStaffKey = 's_' . substr(
                hash_hmac('sha256', 'staff|' . $meetingToken, PortalSecrets::mobileTokenSecret()),
                0,
                32
            );
            $this->assertSame($expectedStaffKey, MeetingService::staffJoinKey($meeting));
            $legacyGuestKey = 's_' . substr(
                hash_hmac('sha256', 'staff|' . $meetingToken, getMeetingGuestSipSecret()),
                0,
                32
            );
            $this->assertNotSame($legacyGuestKey, MeetingService::staffJoinKey($meeting));

            // ICS escaping handles UTF-8 titles without corrupting multi-byte characters or allowing CRLF injection
            $meeting['title'] = "Toplantı; Çağırma, Şube\r\nATTENDEE:mailto:evil@example.com";
            $ics = MeetingService::generateIcs($meeting, 'https://pbx.example.com/meet/' . $meetingToken);
            $this->assertStringNotContainsString("\r\nATTENDEE:mailto:evil@example.com", $ics);
            $this->assertStringContainsString('Toplantı\; Çağırma\, Şube', $ics);

            // Cancelling a meeting blocks new invites
            $this->assertTrue(MeetingService::cancelMeeting($meetingId));
            $invRes = MeetingService::addInvite($meetingId, 'late@example.com', 'Late User');
            $this->assertFalse($invRes['success']);
        } finally {
            $db->prepare('DELETE FROM pbx_meeting_invites WHERE meeting_id = ?')->execute([$meetingId]);
            $db->prepare('DELETE FROM pbx_meetings WHERE id = ?')->execute([$meetingId]);
            $db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'pbx_meetings'");
        }
    }

    public function testWebWidgetOriginValidationCooldownRefusalThrottleAndSyncGroup(): void
    {
        $db = getDB();
        $w = [
            'allowed_origins' => "example.com\n*.corp.test",
        ];
        $this->assertTrue(WebWidgetService::originAllowed($w, 'https://example.com'));
        $this->assertTrue(WebWidgetService::originAllowed($w, 'https://app.corp.test:8443'));
        $this->assertFalse(WebWidgetService::originAllowed($w, 'https://user@example.com'));
        $this->assertFalse(WebWidgetService::originAllowed($w, 'https://example.com/path'));
        $this->assertFalse(WebWidgetService::originAllowed($w, "https://example.com\r\nX-Inject: 1"));
        $this->assertFalse(WebWidgetService::originAllowed($w, 'https://example.com:99999'));

        // Insert a temporary widget directly to test refusal log throttling & per-number callback cooldown
        $publicId = 'w_' . bin2hex(random_bytes(8));
        $widgetNumber = '97' . random_int(1000, 9999);
        $db->prepare(
            "INSERT INTO pbx_web_widgets (
                public_id, name, number, sip_secret, dest_type, dest_id, external_number,
                call_enabled, callback_enabled, outbound_route_id, callback_prefixes,
                allowed_origins, ip_hourly_limit, daily_limit, max_concurrent, is_active
             ) VALUES (?, 'Phase7 Test Widget', ?, ?, 'extension', '100', '', 1, 1, 0, '90', 'widget.example.test', 50, 100, 2, 1)"
        )->execute([$publicId, $widgetNumber, bin2hex(random_bytes(16))]);
        $widgetId = (int) $db->lastInsertId();

        try {
            $row = WebWidgetService::getWidget($widgetId);
            $this->assertNotNull($row);
            $pubId = (string) $row['public_id'];

            // Flood denied_origin from same IP: log table must cap at 5 rows per minute
            for ($i = 0; $i < 10; $i++) {
                $ref = WebWidgetService::requestCall($pubId, 'https://evil.invalid', '198.51.100.77', 'UA', 'Attacker');
                $this->assertSame(403, $ref['status']);
            }
            $cntStmt = $db->prepare("SELECT COUNT(*) FROM pbx_web_widget_sessions WHERE widget_id = ? AND ip = '198.51.100.77' AND result = 'denied_origin'");
            $cntStmt->execute([$widgetId]);
            $this->assertLessThanOrEqual(5, (int) $cntStmt->fetchColumn());

            // Pre-seed a recent callback row for +905551234567 and verify a second request from a DIFFERENT IP & request_id is throttled (429 rate_number)
            $db->prepare(
                "INSERT INTO pbx_web_widget_sessions (widget_id, kind, token, result, ip, origin, user_agent, caller_name, caller_number)
                 VALUES (?, 'callback', NULL, 'callback', '198.51.100.1', 'https://widget.example.test', 'UA', 'User', '905551234567')"
            )->execute([$widgetId]);

            $cb = WebWidgetService::requestCallback(
                $pubId,
                'https://widget.example.test',
                '198.51.100.2',
                'UA2',
                '905551234567',
                'Caller2',
                bin2hex(random_bytes(16))
            );
            $this->assertSame(429, $cb['status']);
            $this->assertSame('rate_number', $cb['body']['error']);

            // Verify SyncWidgets emits GROUP(aipbx_widget_cb)=w<id> concurrent cap on callback outbound context
            $dialplan = buildWidgetDialplan([array_merge($row, ['outbound_route_id' => 1])]);
            $this->assertStringContainsString("GROUP(aipbx_widget_cb)=w{$widgetId}", $dialplan);
            $this->assertStringContainsString("GROUP_COUNT(w{$widgetId}@aipbx_widget_cb)", $dialplan);
        } finally {
            $db->prepare('DELETE FROM pbx_web_widget_sessions WHERE widget_id = ?')->execute([$widgetId]);
            $db->prepare('DELETE FROM pbx_web_widgets WHERE id = ?')->execute([$widgetId]);
            $db->exec("DELETE FROM sys_pending_sync WHERE entity_type = 'pbx_web_widgets'");
        }
    }

    public function testApiTokenScopesExpiryNormalizationResourceNormalizerAndPagination(): void
    {
        $this->assertTrue(ApiTokenScopes::matchesDedicatedScopes(['clientfence:orders'], 'clientfence:orders'));
        $this->assertFalse(ApiTokenScopes::matchesDedicatedScopes(['*'], 'clientfence:orders'));
        $this->assertFalse(ApiTokenScopes::matchesDedicatedScopes(['clientfence:orders', 'users:write'], 'clientfence:orders'));

        // ResourceNormalizer must strip all secret/PIN/encrypted/hash columns fail-closed
        $sanitized = ResourceNormalizer::sanitizeRow([
            'id' => 1,
            'name' => 'Test',
            'sip_password' => 'secret1',
            'pin_codes_encrypted' => 'sb1:abc',
            'password_encrypted' => 'sb1:def',
            'host_pin' => '1234',
            'pin' => '5678',
            'guest_token' => 'm_1234567890abcdef1234567890abcdef',
            'custom_secret' => 'hidden',
            'custom_token_hash' => 'deadbeef',
        ]);
        foreach ([
            'sip_password',
            'pin_codes_encrypted',
            'password_encrypted',
            'host_pin',
            'pin',
            'guest_token',
            'custom_secret',
            'custom_token_hash',
        ] as $col) {
            $this->assertArrayNotHasKey($col, $sanitized, "Column {$col} must be stripped");
        }
        $this->assertSame('Test', $sanitized['name']);

        // Pagination caps page <= 10000
        $origGet = $_GET;
        try {
            $_GET = ['page' => '9999999', 'per_page' => '500'];
            $p = ApiRequestContext::pagination(50, 200);
            $this->assertSame(10000, $p['page']);
            $this->assertSame(200, $p['per_page']);
        } finally {
            $_GET = $origGet;
        }

        // ApiTokenService::create rejects invalid or past expires_at (fail-closed)
        $csrf = getCSRFToken();
        $badExpiry = ApiTokenService::create([
            'name' => 'Phase7 Bad Expiry',
            'scopes' => ['pbx:read'],
            'expires_at' => 'not-a-date',
            'csrf_token' => $csrf,
        ]);
        $this->assertFalse($badExpiry['success'], 'Invalid expires_at must be rejected');

        $pastExpiry = ApiTokenService::create([
            'name' => 'Phase7 Past Expiry',
            'scopes' => ['pbx:read'],
            'expires_at' => '2020-01-01',
            'csrf_token' => $csrf,
        ]);
        $this->assertFalse($pastExpiry['success'], 'Past expires_at must be rejected');

        // Future YYYY-MM-DD normalizes to 23:59:59
        $futureDate = date('Y-m-d', time() + 86400 * 7);
        $created = ApiTokenService::create([
            'name' => 'Phase7 Future Expiry',
            'scopes' => ['pbx:read'],
            'expires_at' => $futureDate,
            'csrf_token' => $csrf,
        ]);
        try {
            $this->assertGreaterThan(0, (int) $created['id']);
            $stmt = getDB()->prepare('SELECT expires_at FROM sys_api_tokens WHERE id = ?');
            $stmt->execute([(int) $created['id']]);
            $this->assertSame($futureDate . ' 23:59:59', (string) $stmt->fetchColumn());
        } finally {
            getDB()->prepare('DELETE FROM sys_api_tokens WHERE id = ?')->execute([(int) $created['id']]);
        }
    }

    public function testMobileAuthAndCcBoardRepositoryMultiRoleReadOnlyIsolation(): void
    {
        $db = getDB();
        $uname = 'phase7_ro_' . bin2hex(random_bytes(4));
        $ext = '97' . random_int(100, 999);
        $db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, role, extension, is_active, is_device, must_reset_password, token_epoch)
             VALUES (?, ?, 'Phase7 RO User', 'read_only_admin', ?, 1, 0, 1, 2)"
        )->execute([$uname, password_hash('Secret#1234', PASSWORD_DEFAULT), $ext]);
        $uid = (int) $db->lastInsertId();

        try {
            $db->prepare('INSERT IGNORE INTO sys_user_roles (user_id, role_key) VALUES (?, ?)')->execute([$uid, 'user']);

            $tok = MobileAuthService::generateToken($uid, 300);
            $hydrated = MobileAuthService::validateToken($tok);
            $this->assertNotNull($hydrated);
            // Primary role must be preserved AND secondary role merged
            $this->assertSame('read_only_admin', $hydrated['role']);
            $this->assertContains('read_only_admin', $hydrated['roles']);
            $this->assertContains('user', $hydrated['roles']);
            $this->assertSame(1, (int) $hydrated['must_reset_password']);

            // read_only_admin alone cannot obtain write permissions even on admin modules
            $roOnly = ['role' => 'read_only_admin', 'roles' => ['read_only_admin']];
            $this->assertFalse(MobileAuthService::userHasPermission($roOnly, 'users', 'edit'));
            $this->assertFalse(MobileAuthService::userHasPermission($roOnly, 'cc_board', 'edit'));

            // CcBoardRepository: read_only_admin gets global view (null) on read, but NEVER on mutation ($forMutation=true)
            $savedSession = $_SESSION ?? [];
            try {
                $_SESSION['user_id'] = $uid;
                $_SESSION['user_role'] = 'read_only_admin';
                $_SESSION['user_roles'] = ['read_only_admin', 'user'];
                $multiRo = ['id' => $uid, 'role' => 'read_only_admin', 'roles' => ['read_only_admin', 'user']];
                $this->assertNull(CcBoardRepository::boardVisibleQueues($multiRo, $ext, false));
                $this->assertIsArray(CcBoardRepository::boardVisibleQueues($multiRo, $ext, true));
                $this->assertNull(CcBoardRepository::liveVisibleQueues($multiRo, $ext, false));
                $this->assertIsArray(CcBoardRepository::liveVisibleQueues($multiRo, $ext, true));
            } finally {
                $_SESSION = $savedSession;
            }

            // mobile/agent.php must NEVER touch $_SESSION
            $agentSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/api/mobile/agent.php');
            $this->assertStringNotContainsString('$_SESSION', $agentSrc);
        } finally {
            $db->prepare('DELETE FROM sys_user_roles WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM sys_users WHERE id = ?')->execute([$uid]);
        }
    }

    public function testExternalDbSqlParserSsrfAndCredentialReuseGuard(): void
    {
        // C-01: MariaDB conditional comments, nested /*, unquoted #, dangerous PostgreSQL/MSSQL functions
        $blockedQueries = [
            'SELECT 1 /*M!99999 ; DROP TABLE sys_users */',
            'SELECT /* outer /* nested */ still */ 1',
            "SELECT 1 # comment\n; DROP TABLE sys_users",
            "SELECT set_config('log_statement', 'none', false)",
            "SELECT dblink_connect('host=127.0.0.1')",
            "SELECT lo_from_bytea(0, decode('41', 'hex'))",
            'SELECT pg_terminate_backend(1234)',
            "SELECT xp_dirtree('C:\\\\')",
            "SELECT sp_executesql('DROP TABLE x')",
            "SELECT 1 WAITFOR DELAY '0:0:5'",
        ];
        foreach ($blockedQueries as $sql) {
            try {
                ExternalDbService::assertReadOnlyQuery($sql);
                $this->fail('Expected read-only validator to reject: ' . $sql);
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Valid SELECT with MSSQL bracketed identifier still allowed
        ExternalDbService::assertReadOnlyQuery('SELECT [customer_id], [name] FROM [dbo].[customers] WHERE [phone] = :phone');

        // C-03: SSRF host validation always blocks IMDS/link-local/unspecified, and blocks loopback when ALLOW_LOOPBACK_EXTERNAL_DB=0
        $origEnv = getenv('ALLOW_LOOPBACK_EXTERNAL_DB');
        putenv('ALLOW_LOOPBACK_EXTERNAL_DB=0');
        try {
            foreach (['169.254.169.254', '100.100.100.200', 'metadata.google.internal', '0.0.0.0', '127.0.0.1', 'localhost', '::1'] as $badHost) {
                try {
                    ExternalDbService::validateTargetHost($badHost, false);
                    $this->fail("Expected ExternalDbService::validateTargetHost to reject {$badHost}");
                } catch (InvalidArgumentException $e) {
                    $this->assertNotEmpty($e->getMessage());
                }
            }
        } finally {
            if ($origEnv === false) {
                putenv('ALLOW_LOOPBACK_EXTERNAL_DB');
            } else {
                putenv('ALLOW_LOOPBACK_EXTERNAL_DB=' . $origEnv);
            }
        }
    }

    public function testWebhookServiceAlwaysBlocksImdsAndUserinfo(): void
    {
        $orig = getenv('ALLOW_PRIVATE_WEBHOOKS');
        putenv('ALLOW_PRIVATE_WEBHOOKS=1');
        try {
            foreach ([
                'http://169.254.169.254/latest/meta-data/',
                'http://100.100.100.200/latest/meta-data/',
                'http://metadata.google.internal/computeMetadata/v1/',
                'http://metadata.goog/computeMetadata/v1/',
                'http://[fe80::1]/meta',
                'http://[fd00:ec2::254]/latest/meta-data/',
                'http://0.0.0.0/',
                'http://[::]/',
                'https://user:pass@example.com/hook',
            ] as $badUrl) {
                try {
                    WebhookService::validateTargetUrl($badUrl);
                    $this->fail("Expected WebhookService to reject {$badUrl} even when ALLOW_PRIVATE_WEBHOOKS=1");
                } catch (InvalidArgumentException $e) {
                    $this->assertNotEmpty($e->getMessage());
                }
            }
        } finally {
            if ($orig === false) {
                putenv('ALLOW_PRIVATE_WEBHOOKS');
            } else {
                putenv('ALLOW_PRIVATE_WEBHOOKS=' . $orig);
            }
        }
    }

    public function testDirectorySyncBlocksLocalAdminAutoLinkAndLdapSsrf(): void
    {
        // LDAP host SSRF guard
        foreach (['127.0.0.1', 'localhost', '::1', '169.254.169.254', '100.100.100.200', 'metadata.google.internal', '0.0.0.0'] as $badHost) {
            try {
                LdapDirectoryProvider::assertSafeLdapHost($badHost);
                $this->fail("Expected LdapDirectoryProvider::assertSafeLdapHost to reject {$badHost}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Unlinked local admin account must NOT be silently auto-linked by email/username match
        $existingUsers = [
            [
                'id' => 1,
                'username' => 'admin',
                'email' => 'admin@corp.test',
                'full_name' => 'Local Admin',
                'extension' => '100',
                'role' => 'admin',
                'is_active' => 1,
                'is_device' => 0,
            ],
        ];
        $upstreamUsers = [
            [
                'external_id' => 'ext-attacker-1',
                'username' => 'admin',
                'email' => 'admin@corp.test',
                'full_name' => 'Synced Admin',
                'enabled' => true,
                'groups' => [],
                'extension' => '100',
                'raw_hash' => 'hash1',
            ],
        ];
        $plan = DirectorySyncService::planSync($existingUsers, [], $upstreamUsers, [
            'auto_provision' => false,
            'deactivate_missing' => false,
        ]);
        $this->assertCount(0, $plan['update']);
        $this->assertNotEmpty($plan['skipped']);
        $this->assertSame('unlinked_admin_protected', $plan['skipped'][0]['reason']);
    }

    public function testMsTeamsHardeningUnicodePsEscapingCertConfinementAndWebhookMasking(): void
    {
        // Custom cert path confinement
        $this->assertTrue(MsTeamsService::isAllowedCustomCertPath('/etc/asterisk/keys/custom.pem'));
        $this->assertTrue(MsTeamsService::isAllowedCustomCertPath('/etc/ssl/aipbx/custom.crt'));
        $this->assertFalse(MsTeamsService::isAllowedCustomCertPath('/etc/shadow'));
        $this->assertFalse(MsTeamsService::isAllowedCustomCertPath('/etc/asterisk/keys/../../etc/shadow'));
        $this->assertFalse(MsTeamsService::isAllowedCustomCertPath("/etc/asterisk/keys/a.pem\n"));

        // Save rejects outside path
        $badCert = MsTeamsService::saveDirectRoutingSettings([
            'teams_enabled' => '1',
            'teams_domain' => 'sbc.example.com',
            'teams_sip_port' => '5061',
            'teams_tls_cert_source' => 'custom',
            'teams_tls_cert_path' => '/etc/passwd',
            'teams_tls_key_path' => '/etc/shadow',
        ]);
        $this->assertFalse($badCert['success']);

        // Masking hides secret webhook path
        $masked = MsTeamsService::maskWebhookUrl('https://contoso.webhook.office.com/webhookb2/secret-guid-1234');
        $this->assertStringStartsWith('https://contoso.webhook.office.com/', $masked);
        $this->assertStringNotContainsString('secret-guid-1234', $masked);

        // PowerShell script strips Unicode line terminators and curly quotes
        $script = MsTeamsService::generatePowerShellScript(
            ['teams_domain' => 'sbc.example.com', 'teams_sip_port' => '5061'],
            [[
                'extension' => '101',
                'teams_upn' => "user\u{2018};calc\u{2019}@example.com",
                'display_name' => "Alice\u{2028}Invoke-Expression calc\u{2029}Bob",
                'phone_number' => '+902125550101',
                'direct_routing_enabled' => 1,
            ]]
        );
        $this->assertStringNotContainsString("\u{2018}", $script);
        $this->assertStringNotContainsString("\u{2019}", $script);
        $this->assertStringNotContainsString("\u{2028}", $script);
        $this->assertStringNotContainsString("\u{2029}", $script);
        $this->assertDoesNotMatchRegularExpression('/^\s*Invoke-Expression/m', $script);
    }

    public function testPushProvidersHardening(): void
    {
        // WebPush rejects non-443 port
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://fcm.googleapis.com:8443/fcm/send/abc'));
        $this->assertTrue(WebPushProvider::isValidEndpoint('https://fcm.googleapis.com:443/fcm/send/abc'));

        // FcmPushProvider rejects path-traversal or malformed projectId
        $this->assertTrue(FcmPushProvider::isValidProjectId('my-pbx-project-1'));
        $this->assertFalse(FcmPushProvider::isValidProjectId('../evil'));
        $this->assertFalse(FcmPushProvider::isValidProjectId('UPPER_BAD'));
        $fcmBad = new FcmPushProvider('../evil', '{"client_email":"a@b.iam.gserviceaccount.com","private_key":"k"}');
        $this->assertFalse($fcmBad->isConfigured());

        // ApnsPushProvider::derToRawSignature rejects truncated/malformed DER
        foreach (['', "\x30\x02", "\x31\x06\x02\x01\x01\x02\x01\x02", "\x30\x06\x02\x20\x01"] as $badDer) {
            try {
                ApnsPushProvider::derToRawSignature($badDer);
                $this->fail('Expected derToRawSignature to reject malformed DER');
            } catch (Exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // CompositePushProvider routes JSON WebPush subscription to 'webpush' (not FCM!)
        $makeFake = static function (string $id): PushProviderInterface {
            return new class($id) implements PushProviderInterface {
                public function __construct(private string $id) {}
                public function getIdentifier(): string { return $this->id; }
                public function isConfigured(): bool { return true; }
                public function sendToExtension(string $extension, array $payload = []): array {
                    return ['success' => true, 'delivered' => 1, 'failed' => 0, 'errors' => []];
                }
                public function sendToToken(string $token, array $payload = []): array {
                    return ['success' => true, 'message' => $this->id];
                }
            };
        };
        $composite = new CompositePushProvider([$makeFake('fcm'), $makeFake('apns'), $makeFake('webpush')]);
        $webPushSub = (string) json_encode([
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
            'p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQ',
            'auth' => 'tBHItJI5svbpez7KI4CCXg',
        ]);
        $this->assertSame('webpush', $composite->sendToToken($webPushSub)['message']);
        $this->assertSame('apns', $composite->sendToToken(str_repeat('ab', 32))['message']);
        $this->assertSame('fcm', $composite->sendToToken('dGVzdA:APA91bHPRgkF')['message']);
    }

    public function testAxiomaticDesignLayerBoundariesHold(): void
    {
        $webRoot = dirname(__DIR__, 2);

        // 1. No file in web/src/ may require web/api/ (strict downward dependency;
        //    sibling web/src/controllers/api/ is allowed within src/controllers).
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webRoot . '/src'));
        $violations = [];
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            if (preg_match('/require(?:_once)?\s+[^\n;]*(?:\.\.|dirname\(__DIR__[^\)]*\))\s*\.\s*[\'"]\/api\//', $src)) {
                $violations[] = str_replace($webRoot . '/', '', $file->getPathname());
            }
        }
        $this->assertSame([], $violations, 'web/src/** must not depend upward on web/api/**');

        // 2. Zero api/cc_actions/* entries remain in phpstan-baseline.neon
        $baseline = (string) file_get_contents($webRoot . '/phpstan-baseline.neon');
        $this->assertStringNotContainsString('api/cc_actions/', $baseline);

        // 3. ApiTokenService (L2) does not couple back to ApiRequestContext (L1)
        $tokenSvc = (string) file_get_contents($webRoot . '/src/services/ApiTokenService.php');
        $this->assertStringNotContainsString('ApiRequestContext', $tokenSvc);
    }

    public function testLoopbackAuthHandlesNativeTlsVhostAndApacheScopesForwardedProto(): void
    {
        // Direct TLS loopback where an Apache 8443 vhost sets X-Forwarded-Proto: https
        $this->assertTrue(LoopbackAuth::isStrictLoopback([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        $this->assertTrue(LoopbackAuth::isStrictLoopback([
            'REMOTE_ADDR' => '::1',
            'HTTPS' => '1',
            'HTTP_X_FORWARDED_PROTO' => 'HTTPS',
        ]));

        // Plain HTTP behind a reverse proxy asserting X-Forwarded-Proto: https must stay rejected
        $this->assertFalse(LoopbackAuth::isStrictLoopback([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        $this->assertFalse(LoopbackAuth::isStrictLoopback([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTPS' => 'off',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        // Non-'https' or multi-hop values on TLS remain rejected
        $this->assertFalse(LoopbackAuth::isStrictLoopback([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
        $this->assertFalse(LoopbackAuth::isStrictLoopback([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'https, http',
        ]));

        // Any forwarding hop header alongside TLS + X-Forwarded-Proto remains rejected
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_VIA'] as $hdr) {
            $this->assertFalse(LoopbackAuth::isStrictLoopback([
                'REMOTE_ADDR' => '127.0.0.1',
                'HTTPS' => 'on',
                'HTTP_X_FORWARDED_PROTO' => 'https',
                $hdr => '203.0.113.5',
            ]), "{$hdr} must still reject loopback auth on TLS");
        }

        // Installer TLS vhost must unset X-Forwarded-Proto globally and set it only on proxied backends
        $webservers = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/install/08-webservers.sh');
        $this->assertStringContainsString('RequestHeader unset X-Forwarded-Proto', $webservers);
        $this->assertMatchesRegularExpression(
            '#<LocationMatch\s+"\^/\(\?:chat/\|ws\(\?:/\|\$\)\|api/plugins/\)">\s*RequestHeader set X-Forwarded-Proto "https"\s*</LocationMatch>#',
            $webservers
        );
    }

    public function testQueueControllerAndServiceLoadQueueHelper(): void
    {
        $webRoot = dirname(__DIR__, 2);
        foreach (['src/controllers/QueueController.php', 'src/services/QueueService.php'] as $rel) {
            $src = (string) file_get_contents($webRoot . '/' . $rel);
            $this->assertStringContainsString("require_once __DIR__ . '/../queue_helper.php';", $src, "{$rel} must load QueueHelper");
        }

        // Fresh subprocess check: requiring QueueService alone defines QueueHelper
        $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
            'require ' . var_export($webRoot . '/src/services/QueueService.php', true)
            . '; echo class_exists("QueueHelper") ? "OK" : "MISSING";'
        );
        $out = trim((string) shell_exec($cmd));
        $this->assertSame('OK', $out);
    }
}
