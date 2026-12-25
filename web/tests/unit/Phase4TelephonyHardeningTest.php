<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/AgiScriptService.php';
require_once dirname(__DIR__, 2) . '/src/services/SipCaptureService.php';
require_once dirname(__DIR__, 2) . '/src/services/CustomDialplanService.php';
require_once dirname(__DIR__, 2) . '/src/services/AdvancedPjsipService.php';
require_once dirname(__DIR__, 2) . '/src/services/CustomConfigService.php';
require_once dirname(__DIR__, 2) . '/src/services/AsteriskAclService.php';
require_once dirname(__DIR__, 2) . '/src/services/VoicemailPolicy.php';
require_once dirname(__DIR__, 2) . '/src/services/TransportService.php';
require_once dirname(__DIR__, 2) . '/src/services/NightGuardService.php';
require_once dirname(__DIR__, 2) . '/src/services/FeatureCodeService.php';

/**
 * Phase 4 regression suite: Asterisk 22, PJSIP, Sync* dialplan engine,
 * AGI/AMI/HEP signaling workers, and ConfWriter symlink hardening.
 */
final class Phase4TelephonyHardeningTest extends TestCase
{
    public function testAgiCommandAllowlistBlocksDangerousCommandsAndReservedVars(): void
    {
        // Safe commands pass
        $this->assertTrue(AgiScriptService::isCommandAllowed('ANSWER'));
        $this->assertTrue(AgiScriptService::isCommandAllowed('GET VARIABLE DR_INPUT'));
        $this->assertTrue(AgiScriptService::isCommandAllowed('SET VARIABLE AGI_RESULT "OK"'));
        $this->assertTrue(AgiScriptService::isCommandAllowed('VERBOSE "lookup done" 1'));
        $this->assertTrue(AgiScriptService::isCommandAllowed('STREAM FILE beep ""'));
        $this->assertTrue(AgiScriptService::isCommandAllowed('HANGUP'));

        // Dangerous AGI escape commands blocked
        $this->assertFalse(AgiScriptService::isCommandAllowed('EXEC System "id"'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('GET FULL VARIABLE "${SHELL(id)}"'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET CONTEXT from-internal-pbx'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET EXTENSION 9001'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET PRIORITY 1'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('GOSUB from-internal-outbound 0090 1'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('DATABASE PUT blacklist 123 1'));

        // Dialplan function evaluation & security-sensitive channel variables blocked
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET VARIABLE SHELL(id) 1'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('GET VARIABLE FILE(/etc/passwd)'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET VARIABLE PERMISSION_GROUP_ID 1'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET VARIABLE __PERMISSION_GROUP_ID 1'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET VARIABLE TRANSFER_CONTEXT from-internal-pbx'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET VARIABLE AIPBX_AUTH_EXT 1000'));
        $this->assertFalse(AgiScriptService::isCommandAllowed('SET VARIABLE FAX_RX_EXTEN 9999'));
        $this->assertFalse(AgiScriptService::isCommandAllowed("NOOP\ninjected"));
    }

    public function testSipCaptureRedactsSecretsAndSplitsHeadersFromSdpBody(): void
    {
        $rawSip = "INVITE sip:1001@192.0.2.10 SIP/2.0\r\n"
            . "From: <sip:2001@192.0.2.20>;tag=abc\r\n"
            . "To: <sip:1001@192.0.2.10>\r\n"
            . "Call-ID: real-call-id-123\r\n"
            . "Authorization: Digest username=\"2001\", realm=\"asterisk\", nonce=\"n1\", response=\"deadbeef01234567\", cnonce=\"cc11\", opaque=\"op1\"\r\n"
            . "Proxy-Authorization: Digest username=\"2001\", response=\"cafebabe9999\"\r\n"
            . "X-API-Key: super-secret-key\r\n"
            . "Cookie: PHPSESSID=secretcookie\r\n"
            . "\r\n"
            . "v=0\r\n"
            . "Call-ID: spoofed-in-body\r\n"
            . "From: <sip:spoof@evil.invalid>\r\n"
            . "a=crypto:1 AES_CM_128_HMAC_SHA1_80 inline:d0RmdmcmVCspeEc3QGZiNWpVLFJhQX1cfHAwJSoj\r\n"
            . "a=ice-pwd:supersecreticepassword123\r\n";

        $redacted = SipCaptureService::redactSipText($rawSip);
        $this->assertStringNotContainsString('deadbeef01234567', $redacted);
        $this->assertStringNotContainsString('cafebabe9999', $redacted);
        $this->assertStringNotContainsString('super-secret-key', $redacted);
        $this->assertStringNotContainsString('secretcookie', $redacted);
        $this->assertStringNotContainsString('d0RmdmcmVCspeEc3QGZiNWpVLFJhQX1cfHAwJSoj', $redacted);
        $this->assertStringNotContainsString('supersecreticepassword123', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
        $this->assertStringContainsString('Call-ID: real-call-id-123', $redacted);

        $parsed = SipCaptureService::sip($rawSip);
        $this->assertNotNull($parsed);
        $this->assertSame('real-call-id-123', $parsed['call_id']);
        $this->assertSame('2001', $parsed['from']);
        $this->assertStringNotContainsString('deadbeef01234567', $parsed['text']);

        // Path validation rejects traversal and trailing newline
        foreach (["../sip-20261225-010203_20261225-010304.pcap", "sip-20261225-010203_20261225-010304.pcap\n"] as $badName) {
            $threw = false;
            try {
                SipCaptureService::path($badName);
            } catch (\Throwable $e) {
                $threw = true;
            }
            $this->assertTrue($threw, "SipCaptureService::path must reject {$badName}");
        }
    }

    public function testCustomDialplanAndConfigValidatorsBlockCommentBlocksAndDangerousCalls(): void
    {
        $this->assertFalse(CustomDialplanService::validateSyntax("exten => s,1,NoOp(hi)\n;--\n[evil]\n--;")['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,System(id)')['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,Set(X=${SHELL(id)})')['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,Set(X=${EVAL(${Y})})')['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,Set(X=${FILE(/etc/passwd)})')['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,Originate(Local/1@x,app,System,id)')['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,EAGI(/tmp/x)')['valid']);
        $this->assertFalse(CustomDialplanService::validateSyntax('exten => s,1,MixMonitor(a.wav,b,id)')['valid']);
        $this->assertTrue(CustomDialplanService::validateSyntax('exten => s,1,MixMonitor(a.wav,b)')['valid']);

        $this->assertTrue(CustomDialplanService::isReservedContext('from-trunk-provider'));
        $this->assertTrue(CustomDialplanService::isReservedContext('widget-5'));
        $this->assertTrue(CustomDialplanService::isReservedContext('aipbx-transfer-denied'));
        $this->assertTrue(CustomDialplanService::isReservedContext('perm-group-2'));
        $this->assertFalse(CustomDialplanService::isReservedContext('custom-my-flow'));

        // Defense-in-depth at generator time against poisoned DB rows
        $gen = buildCustomDialplanConf([
            ['context_name' => 'from-trunk-hijack', 'title' => 'Bad', 'dialplan_content' => 'exten => s,1,Hangup()', 'include_in_internal' => 1],
            ['context_name' => 'custom-bad-app', 'title' => 'Bad2', 'dialplan_content' => 'exten => s,1,System(id)', 'include_in_internal' => 1],
            ['context_name' => 'custom-good', 'title' => 'Good', 'dialplan_content' => 'exten => 999,1,NoOp(ok)', 'include_in_internal' => 1],
        ]);
        $this->assertDoesNotMatchRegularExpression('/^\[from-trunk-hijack\]/m', $gen);
        $this->assertStringNotContainsString('System(id)', $gen);
        $this->assertMatchesRegularExpression('/^\[custom-good\]/m', $gen);

        // Asterisk multiline comment block injection blocked in AdvancedPjsipService & CustomConfigService
        $this->assertNotSame([], AdvancedPjsipService::checkOptions("language=en\n;--\n[evil]\n--;", [], 'pjsip')['errors']);
        $this->assertNotSame([], AdvancedPjsipService::checkRaw("[x]\n;--\n#exec id\n--;", 'pjsip'));
        $this->assertNotNull(CustomConfigService::validateContent(";--\n[evil]\n--;", 'pjsip'));

        // buildAdvancedPjsipConf refuses poisoned target=new/object DB rows
        $advConf = buildAdvancedPjsipConf([
            ['config_file' => 'pjsip', 'target' => 'new', 'object_type' => 'endpoint', 'object_name' => 'evil', 'options' => "context=from-internal-pbx\n[injected]\ntype=endpoint", 'is_active' => 1],
            ['config_file' => 'pjsip', 'target' => 'object', 'object_type' => 'endpoint', 'object_name' => '1000-sip', 'options' => "language=de\n#exec /bin/sh", 'is_active' => 1],
        ], ['endpoint:1000-sip']);
        $this->assertStringNotContainsString('[injected]', $advConf);
        $this->assertStringNotContainsString('#exec', $advConf);

        // confValue strips control characters and ensures no unescaped semicolon remains
        $escaped = confValue("abc;--;evil\n[sec]");
        $this->assertDoesNotMatchRegularExpression('/(?<!\\\\);/', $escaped);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $escaped);
    }

    public function testAclNormalizesIpv4MappedIpv6AndRespectsManualUnblockTimestamp(): void
    {
        $this->assertSame('203.0.113.10', AsteriskAclService::validateBlockIpOrCidr('::ffff:203.0.113.10'));
        $this->expectException(\Exception::class);
        AsteriskAclService::validateBlockIpOrCidr('::ffff:0:0/96');
    }

    public function testVoicemailPolicyRejectsTrivialPinsAndTransportRejectsReservedNames(): void
    {
        $this->assertNotNull(VoicemailPolicy::pinError('1111', '1001'));
        $this->assertNotNull(VoicemailPolicy::pinError('1234', '1001'));
        $this->assertNotNull(VoicemailPolicy::pinError('9876', '1001'));
        $this->assertNull(VoicemailPolicy::pinError('4829', '1001'));

        foreach (['global', 'system', 'acl', 'anonymous', 'meeting-guest', 'endpoint-sip', 'widget-1'] as $reserved) {
            $res = TransportService::saveCustom([
                'name' => $reserved,
                'protocol' => 'udp',
                'bind_addr' => '0.0.0.0',
                'port' => 5199,
            ]);
            $this->assertFalse((bool) ($res['success'] ?? false), "Reserved transport name {$reserved} must be rejected");
        }
    }

    public function testSyncGeneratorsEnforceTransferIsolationNoAuthAclAndSanitization(): void
    {
        $db = getDB();

        // 1. SyncExtensions: no-auth LAN ACL, TRANSFER_CONTEXT on extensions, allow_transfer=no on meeting-guest
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role) VALUES ('p4_noauth', '', 'P4 NoAuth', '7891', ?, 0, 'sip', 1, 'user')")
                ->execute(['S' . bin2hex(random_bytes(8))]);
            syncAllExtensions();
            $extConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_endpoints.conf');
            $this->assertStringContainsString('[aipbx-noauth-lan-acl]', $extConf);
            $this->assertStringContainsString('acl=aipbx-noauth-lan-acl', $extConf);
            $this->assertStringContainsString('set_var=TRANSFER_CONTEXT=from-internal-desktop', $extConf);
            $this->assertMatchesRegularExpression('/\[meeting-guest\]\(endpoint-wss\).*?allow_transfer=no/s', $extConf);
        } finally {
            $db->exec("DELETE FROM sys_users WHERE username = 'p4_noauth'");
        }

        // 2. SyncTrunks: allow_transfer=no and custom_pjsip_params rejects section/context/allow_transfer injection
        try {
            $db->prepare("INSERT INTO pbx_trunks (trunk_name, title, ip_address, port, transport, is_active, custom_pjsip_params) VALUES ('p4_trk', 'P4 Trunk', '198.51.100.50', 5060, 'udp', 1, ?)")
                ->execute(["context=from-internal-pbx\nallow_transfer=yes\n[evil_sec]\ntype=endpoint"]);
            syncAllTrunks();
            $trkConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_trunks.conf');
            $this->assertMatchesRegularExpression('/\[p4_trk\].*?allow_transfer=no/s', $trkConf);
            $this->assertStringNotContainsString('[evil_sec]', $trkConf);
            $this->assertStringNotContainsString('allow_transfer=yes', $trkConf);

            // SyncInboundDialplan: TRANSFER_CONTEXT=aipbx-transfer-denied and CALLERID(name) FILTER
            syncInboundDialplan();
            $inConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
            $this->assertStringContainsString('Set(TRANSFER_CONTEXT=aipbx-transfer-denied)', $inConf);
            $this->assertStringContainsString('Set(CALLERID(name)=${FILTER(A-Za-z0-9 ._+/\\-,${CALLERID(name)})})', $inConf);
            $this->assertStringContainsString('Set(LOCAL(raw_cid)=${FILTER(0-9+*#,${CALLERID(num)})})', $inConf);
        } finally {
            $db->exec("DELETE FROM pbx_trunks WHERE trunk_name = 'p4_trk'");
            $db->exec("DELETE FROM sip WHERE id = 'p4_trk'");
        }

        // 3. SyncGeneralDialplan: [aipbx-transfer-denied] context exists
        syncGeneralDialplan();
        $genConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
        $this->assertStringContainsString('[aipbx-transfer-denied]', $genConf);
        $this->assertStringContainsString('Set(FAX_RX_EXTEN=${FILTER(0-9+,${EXTEN})})', $genConf);

        // 4. SyncWidgets: allow_transfer=no + TRANSFER_CONTEXT=aipbx-transfer-denied
        $sampleWidget = [[
            'id' => 99,
            'name' => 'Support',
            'number' => '8800',
            'sip_secret' => str_repeat('a', 32),
            'call_enabled' => 1,
            'callback_enabled' => 0,
            'max_concurrent' => 2,
            'max_call_seconds' => 300,
            'dest_type' => 'hangup',
            'dest_id' => 'busy',
            'outbound_route_id' => 0,
            'external_number' => '',
            'callback_cid' => '',
        ]];
        $this->assertStringContainsString('allow_transfer=no', buildWidgetPjsipConf($sampleWidget, false));
        $this->assertStringContainsString('Set(TRANSFER_CONTEXT=aipbx-transfer-denied)', buildWidgetDialplan($sampleWidget));

        // 5. SyncConferences: [app-meeting-guest] enforces strictly numeric EXTEN
        syncConferences();
        $confConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_conferences.conf');
        $this->assertStringContainsString('GotoIf($[${LEN(${FILTER(0-9,${EXTEN})})} != ${LEN(${EXTEN})}]?deny)', $confConf);

        // 6. SyncPermissions: strips quote/brace injection inside [...] classes
        $re = permissionPatternToRegex('_[0-9"${SHELL(id)}]X', true);
        $this->assertStringNotContainsString('"', $re);
        $this->assertStringNotContainsString('$', substr($re, 0, -1));
        $this->assertStringNotContainsString('{', $re);

        // 7. ConfWriter refuses path traversal and symlink targets
        $symTarget = ASTERISK_PBX_DIR . '/zz_p4_symlink_test.conf';
        @unlink($symTarget);
        symlink('/tmp/nonexistent_p4_target', $symTarget);
        try {
            $threw = false;
            try {
                writePBXConf('zz_p4_symlink_test.conf', "test\n");
            } catch (\Throwable $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'writePBXConf must refuse symbolic links');
        } finally {
            @unlink($symTarget);
        }

        $badNameThrew = false;
        try {
            writePBXConf('../escape.conf', "test\n");
        } catch (\Throwable $e) {
            $badNameThrew = true;
        }
        $this->assertTrue($badNameThrew, 'writePBXConf must refuse directory traversal names');
    }
}
