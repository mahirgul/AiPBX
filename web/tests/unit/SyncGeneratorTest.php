<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';

/**
 * Checks the .conf content the sync generators produce from fixture data.
 *
 * The RISKIEST layer of the system: it generates Asterisk config from the DB
 * and writes it to disk. A regression here hits phone traffic directly.
 *
 * SAFETY: bootstrap.php sets two locks —
 *  - ASTERISK_PBX_DIR points to a temp directory (no writes to the live /etc/asterisk)
 *  - AIPBX_NO_ASTERISK=1 (no reload command reaches the live Asterisk)
 * The first two tests below check that these locks are really in place;
 * without them the other tests would touch production.
 */
final class SyncGeneratorTest extends TestCase
{
    use \ResetsSuperglobals;

    protected function setUp(): void
    {
        Fixtures::load();
    }

    private function trunkConf(): string
    {
        $p = ASTERISK_PBX_DIR . '/pjsip_trunks.conf';
        $this->assertFileExists($p, 'trunk config was not generated');
        return (string) file_get_contents($p);
    }

    // --- Safety locks first -------------------------------------------------

    public function testNothingIsWrittenToTheLiveConfigDirectory(): void
    {
        $this->assertNotSame(
            '/etc/asterisk/pbx',
            ASTERISK_PBX_DIR,
            'SAFETY: tests point at the LIVE config directory!'
        );
        $this->assertStringStartsWith(sys_get_temp_dir(), ASTERISK_PBX_DIR);
        // rtp.conf / udptl.conf / voicemail.conf / asterisk.conf writers use this one.
        $this->assertNotSame('/etc/asterisk', ASTERISK_CONF_DIR, 'SAFETY: the tests write into the LIVE /etc/asterisk!');
        $this->assertStringStartsWith(sys_get_temp_dir(), ASTERISK_CONF_DIR);
    }

    public function testNoCommandReachesTheLiveAsterisk(): void
    {
        $this->assertSame('1', getenv('AIPBX_NO_ASTERISK'),
            'SAFETY: the Asterisk CLI lock is not set; tests could trigger a live reload!');

        $r = AsteriskHelper::execCLI('core show version');
        $this->assertStringContainsString('[test-modu]', $r['output'],
            'execCLI really sends commands to the live Asterisk!');
    }

    // --- Generated content ---------------------------------------------------

    public function testTrunkConfHasTheExpectedDirectives(): void
    {
        syncAllTrunks();
        $conf = $this->trunkConf();

        $this->assertStringContainsString('[' . Fixtures::TRUNK_NAME . ']', $conf);
        $this->assertStringContainsString('type=endpoint', $conf);
        $this->assertStringContainsString('type=aor', $conf);
        $this->assertStringContainsString('type=identify', $conf);
        $this->assertStringContainsString('allow=alaw,ulaw', $conf);
        $this->assertStringContainsString('t38_udptl=yes', $conf);
        $this->assertStringContainsString('192.0.2.10', $conf);
        // a lost OPTIONS probe must not take the trunk down for a minute
        $this->assertStringContainsString("qualify_frequency=60\nqualify_timeout=8\n", $conf);
    }

    /** With a From domain the registration went to port 5060 whatever the trunk's port was. */
    public function testRegistrationKeepsTheTrunkPortWithAFromDomain(): void
    {
        $db = getDB();
        $db->prepare("UPDATE pbx_trunks SET port = 5080, registration_enabled = 1, auth_username = 'reguser', auth_password = 'Reg-Pass-1', from_domain = 'sip.example.net' WHERE trunk_name = ?")
            ->execute([Fixtures::TRUNK_NAME]);
        SIPHelper::deleteSettings(Fixtures::TRUNK_NAME);
        syncAllTrunks();
        $conf = $this->trunkConf();
        $this->assertStringContainsString("server_uri=sip:sip.example.net:5080\n", $conf);
        $this->assertStringContainsString("client_uri=sip:reguser@sip.example.net\n", $conf);
    }

    public function testT38IsNotWrittenWhenOff(): void
    {
        getDB()->prepare('UPDATE pbx_trunks SET t38_support = 0 WHERE trunk_name = ?')
               ->execute([Fixtures::TRUNK_NAME]);
        syncAllTrunks();
        $conf = $this->trunkConf();

        // SyncTrunks prints no lines at all while T.38 is off (it does not
        // write "t38_udptl=no") — correct, since it is off by default in
        // Asterisk. What matters is that no "yes" leaks in.
        $this->assertStringNotContainsString('t38_udptl=yes', $conf,
            'T.38 is written as on although it is off');
        $this->assertStringNotContainsString('t38_udptl_ec', $conf);
    }

    public function testGenerationIsIdempotent(): void
    {
        syncAllTrunks();
        $a = md5($this->trunkConf());
        syncAllTrunks();
        $b = md5($this->trunkConf());

        $this->assertSame($a, $b, 'the same data gives two different outputs');
    }

    // --- Enjeksiyon direnci ------------------------------------------------

    public function testMaliciousTitleCannotOpenAConfigSection(): void
    {
        getDB()->prepare('UPDATE pbx_trunks SET title = ? WHERE trunk_name = ?')
               ->execute(["Evil\n[hacked]\ntype=endpoint\ncontext=from-internal", Fixtures::TRUNK_NAME]);
        syncAllTrunks();
        $conf = $this->trunkConf();

        // The real security property: no new PJSIP SECTION can be opened. The
        // text appearing as plain text inside a comment line is harmless —
        // line breaks are removed, so "[hacked]" is squeezed into a one-line
        // comment.
        $this->assertDoesNotMatchRegularExpression('/^\[hacked\]/m', $conf,
            'the title field can open a new config SECTION!');
        $this->assertDoesNotMatchRegularExpression('/^type=endpoint\s*$/m',
            preg_replace('/^\[' . Fixtures::TRUNK_NAME . '\]\ntype=endpoint\n/m', '', $conf),
            'the title field can inject an extra type=endpoint line!');
    }

    public function testMaliciousCodecListCannotAddADirective(): void
    {
        getDB()->prepare('UPDATE pbx_trunks SET codecs = ? WHERE trunk_name = ?')
               ->execute(["alaw\nmax_contacts=99", Fixtures::TRUNK_NAME]);
        syncAllTrunks();
        $conf = $this->trunkConf();

        $this->assertDoesNotMatchRegularExpression('/^max_contacts=99$/m', $conf,
            'an arbitrary PJSIP directive can be injected through the codec field!');
    }

    public function testMaliciousIpAddressCannotBreakALine(): void
    {
        getDB()->prepare('UPDATE pbx_trunks SET ip_address = ? WHERE trunk_name = ?')
               ->execute(["192.0.2.10\ncontext=from-internal", Fixtures::TRUNK_NAME]);
        syncAllTrunks();
        $conf = $this->trunkConf();

        $this->assertDoesNotMatchRegularExpression('/^context=from-internal$/m', $conf,
            'an arbitrary directive can be injected through the IP field!');
    }

    private function endpointsConf(): string
    {
        $p = ASTERISK_PBX_DIR . '/pjsip_endpoints.conf';
        $this->assertFileExists($p, 'endpoints config was not generated');
        return (string) file_get_contents($p);
    }

    public function testTheCallerHeaderFollowsTheExtension(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $ins = $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, role, is_active, sip_send_pai) VALUES (?, 'x', ?, ?, 'secret123', 1, 'sip', 'user', 1, ?)");
            $ins->execute(['pai_on', 'Pai On', '7011', 1]);
            $ins->execute(['pai_off', 'Pai Off', '7012', 0]);
            syncAllExtensions();
            $conf = $this->endpointsConf();
            $this->assertStringContainsString('send_pai=yes', $conf, 'the template');
            $section = fn(string $ext): string => (string) preg_replace('/\n\[.*/s', '', substr($conf, (int) strpos($conf, "[{$ext}-sip](endpoint-sip)") + 1));
            $this->assertStringNotContainsString('send_pai', $section('7011'));
            $this->assertStringContainsString('send_pai=no', $section('7012'));
        } finally {
            $db->exec("DELETE FROM sys_users WHERE extension IN ('7011', '7012')");
        }
    }

    public function testADoubleQuoteInTheNameDoesNotBreakTheCallerId(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role) VALUES ('testextq', '', ?, '7009', ?, 1, 'sip', 1, 'user')")->execute(['Ali "Bey" Veli', 'S' . bin2hex(random_bytes(8))]);
            syncAllExtensions();
            $this->assertStringContainsString('callerid="Ali Bey Veli" <7009>', $this->endpointsConf());
        } finally {
            $db->prepare("DELETE FROM sys_users WHERE extension = '7009'")->execute();
        }
    }

    public function testExtensionAuthDigestOn(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role) VALUES ('testext1', '', 'Test User 1', '7001', ?, 1, 'sip', 1, 'user')")->execute(['S' . bin2hex(random_bytes(8))]);
            syncAllExtensions();
            $conf = $this->endpointsConf();

            $this->assertStringContainsString('[7001-sip](endpoint-sip)', $conf);
            $template = (string) strstr((string) strstr($conf, '[endpoint-sip](!)'), '[endpoint-wss](!)', true);
            $this->assertStringContainsString('send_pai=yes', $template, 'desk phones show "asterisk" as the caller without it');
            $this->assertStringNotContainsString('trust_id_outbound', $template, 'a hidden number must stay hidden');
            $this->assertStringContainsString('auth=auth7001-sip', $conf);
            $this->assertStringContainsString('[auth7001-sip](auth-userpass)', $conf);
            $this->assertStringContainsString('[7001-sip-identify]', $conf);
            $this->assertStringContainsString('aors=7001-sip,7001', $conf);
            $this->assertStringContainsString('[7001](aor-dual)', $conf);
        } finally {
            $db->prepare("DELETE FROM sys_users WHERE extension = '7001'")->execute();
        }
    }

    /** A BLF key dials <pickup code><extension> (e.g. *211001) to take the call ringing there. */
    public function testDirectedPickupAcceptsCodePlusExtension(): void
    {
        require_once dirname(__DIR__, 2) . '/src/sync/SyncFeatureCodes.php';
        $db = getDB();
        $had = (bool) $db->query("SELECT COUNT(*) FROM pbx_feature_codes WHERE feature_key = 'pickup_directed'")->fetchColumn();
        try {
            if (!$had) {
                $db->exec("INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active) VALUES ('pickup_directed', 'Directed call pickup', '*21', NULL, 1)");
            }
            syncFeatureCodes();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
            $this->assertStringContainsString('exten => _*21X.,1,', $conf);
            $this->assertStringContainsString('Set(PICKTARGET=${FILTER(0123456789,${EXTEN:3})})', $conf);
            $this->assertStringContainsString('GotoIf($["${PICKTARGET}" != ""]?pickdir_go)', $conf);
        } finally {
            if (!$had) {
                $db->exec("DELETE FROM pbx_feature_codes WHERE feature_key = 'pickup_directed'");
            }
        }
    }

    /**
     * Star codes hand values to a shell (System). Every one must be digits only:
     * a "." pattern also matches other characters, so "*81;rm -rf /" would
     * otherwise reach the shell as the asterisk user (review of 2026-10-16).
     */
    public function testFeatureCodeShellArgumentsAreDigitsOnly(): void
    {
        require_once dirname(__DIR__, 2) . '/src/sync/SyncFeatureCodes.php';
        $db = getDB();
        $added = [];
        try {
            foreach ([['queue_login', '*81'], ['queue_logout', '*80'], ['queue_pause', '*22'], ['cf_set', '*72'], ['dnd_toggle', '*76'], ['dnd_on', '*78'], ['dnd_off', '*79']] as [$key, $code]) {
                if (!(bool) $db->query("SELECT COUNT(*) FROM pbx_feature_codes WHERE feature_key = " . $db->quote($key))->fetchColumn()) {
                    $db->prepare('INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active) VALUES (?, ?, ?, NULL, 1)')->execute([$key, $key, $code]);
                    $added[] = $key;
                }
            }
            syncFeatureCodes();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
            $this->assertStringContainsString('System(', $conf);
            foreach (explode("\n", $conf) as $line) {
                if (!str_contains($line, 'System(')) {
                    continue;
                }
                $bare = (string) preg_replace('/\$\{FILTER\(0-9,\$\{[^}]+\}\)\}/', '', $line);
                $this->assertDoesNotMatchRegularExpression('/\$\{(CALLERID|EXTEN)/', $bare, 'unfiltered value in: ' . $line);
            }
            $this->assertStringContainsString('Set(QID=${FILTER(0-9,${EXTEN:3})})', $conf);
            $this->assertStringContainsString('Set(CFTARGET=${FILTER(0-9,${CFTARGET})})', $conf);
        } finally {
            foreach ($added as $key) {
                $db->prepare('DELETE FROM pbx_feature_codes WHERE feature_key = ?')->execute([$key]);
            }
        }
    }

    /** Desk phones get the voicemail lamp (MWI) when the box is enabled, only on the -sip endpoint. */
    public function testDeskPhoneEndpointHasVoicemailLamp(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $ins = $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role, voicemail_enabled) VALUES (?, '', ?, ?, ?, 1, 'sip', 1, 'user', ?)");
            $ins->execute(['testmwi1', 'MWI On', '7011', 'S' . bin2hex(random_bytes(8)), 1]);
            $ins->execute(['testmwi2', 'MWI Off', '7012', 'S' . bin2hex(random_bytes(8)), 0]);
            syncAllExtensions();
            $conf = $this->endpointsConf();
            $section = fn(string $name) => preg_match('/^\[' . preg_quote($name, '/') . '\][^\n]*\n(.*?)(?=^\[|\z)/ms', $conf, $m) ? $m[1] : '';

            $this->assertStringContainsString('mailboxes=7011@default', $section('7011-sip'));
            $this->assertStringNotContainsString('mailboxes=', $section('7011-webrtc'));
            $this->assertStringNotContainsString('mailboxes=', $section('7012-sip'));
        } finally {
            $db->exec("DELETE FROM sys_users WHERE extension IN ('7011', '7012')");
        }
    }

    public function testExtensionAuthDigestOffGeneratesIdentify(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role) VALUES ('testext2', '', 'Test User 2', '7002', '', 0, 'sip', 1, 'user')")->execute();
            syncAllExtensions();
            $conf = $this->endpointsConf();

            $this->assertStringContainsString('[7002-sip](endpoint-sip)', $conf);
            $this->assertStringNotContainsString('auth=auth7002-sip', $conf);
            $this->assertStringNotContainsString('[auth7002-sip](auth-userpass)', $conf);
            $this->assertStringContainsString('[7002-sip-identify]', $conf);
            $this->assertStringContainsString('type=identify', $conf);
            $this->assertStringContainsString('endpoint=7002-sip', $conf);
            // The host part must be limited to the PBX's own addresses (bulgu2.md B2-3).
            // The old pattern (<?sip:7002[@:]) never checked the host; a From header
            // from a foreign host still matched this endpoint.
            $this->assertStringContainsString('match_header=From: /<?sip:7002@(', $conf);
            $this->assertStringNotContainsString('match_header=From: /<?sip:7002[@:]/', $conf);
        } finally {
            $db->prepare("DELETE FROM sys_users WHERE extension = '7002'")->execute();
        }
    }

    /**
     * Two `sys_users` rows can share one extension (an imported account plus one
     * re-created by hand). One object per row makes PJSIP reject the whole file —
     * "configuration contains a duplicate object" — so the reload fails and the box
     * comes up with no endpoints at all: every phone unregisters, not just the
     * duplicated extension. The generator keeps the first row (id ASC, so the
     * winner is stable) and logs the row it skipped.
     */
    public function testDuplicateUserRowsForOneExtensionGenerateOneBlock(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $ins = $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role) VALUES (?, '', ?, '7199', ?, 1, 'sip', 1, 'user')");
            $ins->execute(['dupext1', 'Dup Winner', 'S' . bin2hex(random_bytes(8))]);
            $ins->execute(['dupext2', 'Dup Loser', 'S' . bin2hex(random_bytes(8))]);

            syncAllExtensions();
            $conf = $this->endpointsConf();

            $this->assertSame(1, substr_count($conf, '[7199-sip](endpoint-sip)'),
                'the endpoint block was generated more than once');
            $this->assertSame(1, substr_count($conf, '[auth7199-sip](auth-userpass)'),
                'the auth block was generated more than once');
            $this->assertSame(1, substr_count($conf, '[7199-sip-identify]'),
                'the identify block was generated more than once');
            $this->assertSame(1, substr_count($conf, '[7199](aor-dual)'),
                'the AOR was generated more than once');
            // The earliest row wins, so the output does not depend on row order.
            $this->assertStringContainsString('Dup Winner', $conf);
            $this->assertStringNotContainsString('Dup Loser', $conf);
        } finally {
            $db->prepare("DELETE FROM sys_users WHERE extension = '7199'")->execute();
        }
    }

    public function testEmptyIdentifyHostListFallsBackToTheOldWidePattern(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role) VALUES ('testext3', '', 'Test User 3', '7003', '', 0, 'sip', 1, 'user')")->execute();

            // An empty list cannot be forced (the automatic sources always yield
            // localhost), so at least we check the list is really filled and
            // reaches the regex — if it stayed empty the generator would fall
            // back to the old pattern and the test above would turn red, so the
            // two tests complement each other.
            $hosts = pjsipIdentifyHosts();
            $this->assertNotEmpty($hosts, 'with an empty host list the narrowing is never applied');
            $this->assertContains('localhost', $hosts);

            syncAllExtensions();
            $conf = $this->endpointsConf();
            $this->assertMatchesRegularExpression(
                '/match_header=From: \/<\?sip:7003@\([^)]+\)\//',
                $conf
            );
        } finally {
            $db->prepare("DELETE FROM sys_users WHERE extension = '7003'")->execute();
        }
    }

    public function testCallForwardingDialplanGeneration(): void
    {
        $db = getDB();
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, extension_type, is_active, role, cf_busy_number, cf_noanswer_number, cf_noanswer_timeout) VALUES ('testcf1', '', 'Test CF 1', '7003', 'sip', 1, 'user', '7004', '05551234567', 15)")->execute();

            syncGeneralDialplan();
            $conf = (string)file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');

            $this->assertStringContainsString('exten => 7003,1,NoOp(Direct Call to Extension 7003', $conf);
            $this->assertStringContainsString('Dial(${DIAL_CONTACTS},15,tTb(sub-callee-jb^s^1)U(aipbx-callback-answered^${FILTER(0-9+,${CALLERID(num)})}^7003^${AIPBX_AGENT_ANNOUNCE}))', $conf);
            $this->assertStringContainsString('Goto(from-internal-desktop,7004,1)', $conf);
            $this->assertStringContainsString('Goto(from-internal-desktop,05551234567,1)', $conf);
            $this->assertStringContainsString('Call forwarding loop blocked - 7003', $conf);
        } finally {
            $db->prepare("DELETE FROM sys_users WHERE extension = '7003'")->execute();
        }
    }

    public function testIncomingFaxHandsTheFailureReasonToTheProcessor(): void
    {
        syncGeneralDialplan();
        $conf = (string)file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');

        // Filtered: the reason goes into a shell command.
        $this->assertStringContainsString('Set(FAX_ERR=${FILTER(A-Za-z0-9_ .:/,${FAXOPT(error)}: ${FAXOPT(statusstr)})})', $conf);
        $this->assertStringContainsString('"${FAXOPT(status)}" "${FAX_ERR}"))', $conf);
    }

    /**
     * A fax that failed before its first page has no file. The processor used
     * to stop there without a trace; it now records the call as FAILED with
     * the reason. `mysql` is a stub that keeps the SQL it is given.
     */
    public function testFailedFaxWithoutAFileIsRecorded(): void
    {
        $dir = sys_get_temp_dir() . '/aipbx-fax-test-' . getmypid();
        @mkdir($dir);
        file_put_contents("$dir/mysql", "#!/bin/sh\ncat >> \"$dir/sql\"\n");
        chmod("$dir/mysql", 0755);
        @unlink("$dir/sql");

        $script = dirname(__DIR__, 2) . '/bin/process_incoming_fax.sh';
        $cmd = 'PATH=' . escapeshellarg($dir) . ':/usr/bin:/bin bash ' . escapeshellarg($script)
            . ' /var/spool/asterisk/fax/20261022_104943_05427821260_1.494.tif 9399 05427821260 0 FAILED '
            . escapeshellarg('NO_FAX: no fax tone; $(id)') . ' 2>/dev/null';
        exec($cmd, $out, $rc);
        $sql = (string)@file_get_contents("$dir/sql");
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);

        $this->assertSame(0, $rc);
        $this->assertStringContainsString("VALUES ('9399', '05427821260', 0, '', '', 0, 'FAILED', 'NO_FAX: no fax tone id', 1, 0);", $sql);
    }

    public function testOutboundFaxDialplanFiltersErrorAndStatusstr(): void
    {
        syncGeneralDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
        $outbound = (string) strstr($conf, '[outbound-fax]');
        $this->assertStringContainsString('Set(FAX_ERR=${FILTER(A-Za-z0-9_ .:/,${FAXOPT(error)}: ${FAXOPT(statusstr)})})', $outbound);
        $this->assertStringContainsString('process_outgoing_fax_result.sh "${FAX_ID}" "${FAXOPT(status)}" "${FAX_ERR}" "${FAXOPT(pages)}"', $outbound);
    }

    public function testPendingSweepRespectsActiveCallFileAndDynamicRetryThreshold(): void
    {
        $dir = sys_get_temp_dir() . '/aipbx-sweep-test-' . getmypid();
        $spool = "$dir/outgoing";
        @mkdir($spool, 0777, true);
        touch("$spool/fax_901.call");

        // Stub mysql: answer settings (10 retries, 300s retry, 120s wait -> >15m), return IDs 901 & 902, log queries.
        $mysqlStub = <<<SH
#!/bin/sh
q=""
for arg in "\$@"; do
    q="\$arg"
done
echo "\$q" >> "$dir/queries.log"
case "\$q" in
    *"fax_max_retries"*) echo "10" ;;
    *"fax_retry_time"*) echo "300" ;;
    *"fax_wait_time"*) echo "120" ;;
    *"SELECT id FROM fax_sent"*) printf "901\n902\n" ;;
esac
SH;
        file_put_contents("$dir/mysql", $mysqlStub);
        chmod("$dir/mysql", 0755);

        $script = dirname(__DIR__, 2) . '/bin/fax_pending_sweep.sh';
        $cmd = 'ASTERISK_CALL_SPOOL=' . escapeshellarg($spool) . ' PATH=' . escapeshellarg($dir) . ':/usr/bin:/bin bash ' . escapeshellarg($script) . ' 2>/dev/null';
        exec($cmd, $out, $rc);
        $queries = (string) @file_get_contents("$dir/queries.log");

        array_map('unlink', glob("$spool/*") ?: []);
        @rmdir($spool);
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);

        $this->assertSame(0, $rc);
        $this->assertStringContainsString('INTERVAL 82 MINUTE', $queries, 'threshold must scale with retry/wait settings');
        $this->assertStringNotContainsString('WHERE id = 901', $queries, 'fax with call file still in spool must not be closed');
        $this->assertStringContainsString('WHERE id = 902', $queries, 'orphan stale fax without call file must be closed');
    }

    public function testOutgoingFaxResultNormalizesDuplicateErrorText(): void
    {
        $dir = sys_get_temp_dir() . '/aipbx-tx-test-' . getmypid();
        @mkdir($dir, 0777, true);
        file_put_contents("$dir/mysql", "#!/bin/sh\ncase \" \$* \" in\n  *\" -e \"*) exit 0 ;;\n  *) cat >> \"$dir/sql\" ;;\nesac\n");
        chmod("$dir/mysql", 0755);

        $script = dirname(__DIR__, 2) . '/bin/process_outgoing_fax_result.sh';
        $cmd = 'PATH=' . escapeshellarg($dir) . ':/usr/bin:/bin bash ' . escapeshellarg($script)
            . ' 42 FAILED ' . escapeshellarg('NO_FAX: NO_FAX') . ' 0 </dev/null 2>/dev/null';
        exec($cmd, $out, $rc);
        $sql = (string) @file_get_contents("$dir/sql");

        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);

        $this->assertSame(0, $rc);
        $this->assertStringContainsString("error_message = 'NO_FAX'", $sql);
    }

    // --- Internal destination numbers ---------------------------------------

    private function internalConf(): string
    {
        $p = ASTERISK_PBX_DIR . '/extensions_internalnumbers.conf';
        $this->assertFileExists($p, 'internal target numbers config was not generated');
        return (string) file_get_contents($p);
    }

    public function testInternalTargetNumberContextIsGenerated(): void
    {
        syncInternalNumbers();
        $c = $this->internalConf();
        $this->assertStringContainsString('[internal-numbers-pbx]', $c);
        $this->assertStringContainsString('exten => 1010,1,NoOp(', $c);
        $this->assertStringContainsString('Set(CDR(direction)=internal)', $c);
    }

    public function testIvrNumberGoesToTheIvrContext(): void
    {
        syncInternalNumbers();
        $ivrId = (int) getDB()->query("SELECT id FROM pbx_ivrs WHERE internal_number = '1010'")->fetchColumn();
        $this->assertStringContainsString("Goto(app-ivr-{$ivrId},s,1)", $this->internalConf());
    }

    public function testHangupActionNumberAppliesItsActionType(): void
    {
        syncInternalNumbers();
        $c = $this->internalConf();
        $this->assertStringContainsString('exten => 1020,1,NoOp(', $c);
        $this->assertStringContainsString('Busy(10)', $c,
            'if it was looked up by id instead of action_key this becomes a plain Hangup()');
    }

    public function testHangupActionWithoutAnnouncementIsNotAnswered(): void
    {
        syncInternalNumbers();
        $c = $this->internalConf();
        $blok = substr($c, strpos($c, 'exten => 1020,1,'));
        $this->assertStringNotContainsString('Answer()', $blok,
            'Answer() on a destination without an announcement means an in-band tone instead of SIP 486');
    }

    public function testAnnouncementTargetIsAnsweredQueueIsNot(): void
    {
        $entries = [
            ['number' => '1091', 'source' => 'announcement', 'dest_type' => 'announcement', 'dest_id' => '1', 'label' => 'Anons', 'row_id' => 1],
            ['number' => '1092', 'source' => 'queue', 'dest_type' => 'queue', 'dest_id' => '1', 'label' => 'Kuyruk', 'row_id' => 1],
        ];
        $c = buildInternalNumbersConf($entries);
        $announcementBlock = substr($c, strpos($c, 'exten => 1091,'), strpos($c, 'exten => 1092,') - strpos($c, 'exten => 1091,'));
        $queueBlock = substr($c, strpos($c, 'exten => 1092,'));
        $this->assertStringContainsString('Answer()', $announcementBlock);
        $this->assertStringContainsString('ExecIf($["${CHANNEL(state)}" != "Up"]?Answer())', $queueBlock,
            'K1: Queue() answers unanswered callers so hold music and announcements play');
    }

    public function testItemWithoutNumberIsNotInTheContext(): void
    {
        getDB()->exec("UPDATE pbx_ivrs SET internal_number = NULL");
        syncInternalNumbers();
        $this->assertStringNotContainsString('exten => 1010,', $this->internalConf());
    }

    public function testContextIsWrittenEvenWithoutNumbers(): void
    {
        getDB()->exec("UPDATE pbx_ivrs SET internal_number = NULL");
        getDB()->exec("UPDATE pbx_hangup_actions SET internal_number = NULL");
        syncInternalNumbers();
        $this->assertStringContainsString('[internal-numbers-pbx]', $this->internalConf(),
            'the context must be written even when empty; otherwise from-internal-pbx-ortak includes a context that does not exist');
    }

    public function testGeneralDialplanIncludesTheNumbersContext(): void
    {
        syncGeneralDialplan();
        $g = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
        $bas = strpos($g, '[from-internal-pbx-ortak]');
        $son = strpos($g, '[from-internal-pbx]');
        $this->assertNotFalse($bas);
        $this->assertNotFalse($son);
        $ortak = substr($g, $bas, $son - $bas);
        $this->assertStringContainsString('include => internal-numbers-pbx', $ortak,
            'the include must be INSIDE the common context BLOCK');
    }

    // --- rtp.conf: bloke eden stunaddr regresyonu -------------------------

    public function testRtpConfHasNoStunaddrByDefault(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key = 'rtp_stunaddr_enabled'");
        $conf = buildRtpConf();

        // With stunaddr on, Asterisk hit a 3x3 s STUN timeout on every RTP
        // session and WebRTC calls were blocked for ~6 s (measured
        // 2026-09-05, log: stun.c "Attempt 3 ... timed out" 09:16:46, the
        // dialplan starts in the same second).
        $this->assertStringNotContainsString('stunaddr=', $conf,
            'stunaddr must be OFF by default: it blocks WebRTC calls');

    }

    /**
     * The NAT mapping must be its own [ice_host_candidates] section: under
     * [general] Asterisk ignored it and remote WebRTC clients had no audio.
     */
    public function testRtpConfMapsThePublicAddressInItsOwnSection(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('server_ip', 'pjsip_external_ip')");
        $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('server_ip', '10.77.0.12'), ('pjsip_external_ip', '203.0.113.7')")->execute();
        try {
            $conf = buildRtpConf();
            $this->assertMatchesRegularExpression('/^\[ice_host_candidates\]\n10\.77\.0\.12 => 203\.0\.113\.7,include_local_address$/m', $conf);
            $general = substr($conf, 0, (int) strpos($conf, '[ice_host_candidates]'));
            $this->assertStringNotContainsString('ice_host_candidates', $general, 'Asterisk ignores it under [general]');

            // No public address configured: no mapping at all (it used to map to 198.51.100.1).
            $db->exec("DELETE FROM sys_settings WHERE setting_key = 'pjsip_external_ip'");
            $db->exec("DELETE FROM pjsipsettings WHERE keyword = 'externip_val'");
            if (portalEnv('EXTERNAL_IP', '') === '') {
                $this->assertStringNotContainsString('[ice_host_candidates]', buildRtpConf());
            }
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('server_ip', 'pjsip_external_ip')");
        }
    }

    public function testRtpPrimaryIpIsARealAddress(): void
    {
        $ip = rtpPrimaryIp();
        $this->assertTrue($ip === '' || (filter_var($ip, FILTER_VALIDATE_IP) && $ip !== '127.0.0.1'), $ip);
    }

    public function testRtpStunaddrCanBeSwitchedOn(): void
    {
        $db = getDB();
        $origServerIp = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'server_ip'")->fetchColumn();
        $origExternIp = $db->query("SELECT setting_value FROM sys_settings WHERE setting_key = 'pjsip_external_ip'")->fetchColumn();
        $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('rtp_stunaddr_enabled', 'server_ip', 'pjsip_external_ip')");
        $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('rtp_stunaddr_enabled', '1'), ('server_ip', '10.77.0.12'), ('pjsip_external_ip', 'pbx.offline.test')")->execute();
        try {
            $resolvedHost = null;
            $conf = buildRtpConf(static function (string $host) use (&$resolvedHost): string {
                $resolvedHost = $host;
                return '203.0.113.9';
            });
            $this->assertSame('pbx.offline.test', $resolvedHost, 'hostname resolution must use the offline stub without live DNS');
            $this->assertStringContainsString('stunaddr=10.77.0.12:', $conf,
                'with the setting at 1, stunaddr must be generated again');
            $this->assertStringContainsString('10.77.0.12 => 203.0.113.9,include_local_address', $conf);
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key IN ('rtp_stunaddr_enabled', 'server_ip', 'pjsip_external_ip')");
            if ($origServerIp !== false) {
                $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('server_ip', ?)")->execute([(string) $origServerIp]);
            }
            if ($origExternIp !== false) {
                $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('pjsip_external_ip', ?)")->execute([(string) $origExternIp]);
            }
        }
    }

    // --- Mobile push notification hook tests (layer 1) ----------------------

    public function testPushOffDialplanHasNoPushLines(): void
    {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute(['push_provider', 'none']);
        $stmt->execute(['push_enabled', '0']);

        syncGeneralDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');

        $this->assertStringNotContainsString('push_dispatcher.php', $conf,
            'with push off the dialplan must not contain push_dispatcher.php');
        $this->assertStringNotContainsString('push_loop', $conf,
            'with push off the dialplan must not contain push_loop');
    }

    public function testPushOnWithMobileDeviceDialplanHasPushLines(): void
    {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute(['push_provider', 'fcm']);
        $stmt->execute(['push_enabled', '1']);

        $ext = '3001';
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, extension_type, is_active, role) VALUES ('user_push_test', 'testhash', 'Push Test User', ?, 'sip', 1, 'user')")->execute([$ext]);
        $userId = (int)$db->lastInsertId();

        $db->prepare("INSERT INTO sys_mobile_devices (user_id, extension, fcm_token, push_type, device_id, platform, is_active, created_at, updated_at) VALUES (?, ?, 'valid_fcm_token_unit_test', 'fcm', 'test_dev_01', 'android', 1, NOW(), NOW())")->execute([$userId, $ext]);

        try {
            syncGeneralDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');

            $this->assertStringContainsString('push_dispatcher.php', $conf,
                'with push on and a mobile device, push_dispatcher must be called');
            $this->assertStringContainsString('push_loop', $conf,
                'the push wait loop must be generated');
        } finally {
            $db->exec("DELETE FROM sys_mobile_devices WHERE fcm_token = 'valid_fcm_token_unit_test'");
            $db->exec("DELETE FROM sys_users WHERE id = {$userId}");
            $stmt->execute(['push_provider', 'none']);
            $stmt->execute(['push_enabled', '0']);
        }
    }

    public function testPushOnDeviceWithoutTokenGetsNoPushLines(): void
    {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute(['push_provider', 'fcm']);
        $stmt->execute(['push_enabled', '1']);

        $ext = '3002';
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, extension_type, is_active, role) VALUES ('user_push_none', 'testhash', 'Push None User', ?, 'sip', 1, 'user')")->execute([$ext]);
        $userId = (int)$db->lastInsertId();

        // push_type='none' and fcm_token=NULL (case T-16)
        $db->prepare("INSERT INTO sys_mobile_devices (user_id, extension, fcm_token, push_type, device_id, platform, is_active, created_at, updated_at) VALUES (?, ?, NULL, 'none', 'test_dev_02', 'android', 1, NOW(), NOW())")->execute([$userId, $ext]);

        try {
            syncGeneralDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');

            $this->assertStringNotContainsString('push_dispatcher.php', $conf,
                'even with push on, push_dispatcher must not be called for a device without token');
            $this->assertStringNotContainsString('push_loop', $conf,
                'even with push on, no push loop for a device without token');
        } finally {
            $db->exec("DELETE FROM sys_mobile_devices WHERE device_id = 'test_dev_02'");
            $db->exec("DELETE FROM sys_users WHERE id = {$userId}");
            $stmt->execute(['push_provider', 'none']);
            $stmt->execute(['push_enabled', '0']);
        }
    }

    public function testOutboundRouteDialHasNoROption(): void
    {
        syncOutboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');

        // D-1: Dial(...) must not have the 'r' option (so early media is not suppressed)
        $this->assertMatchesRegularExpression('/Dial\(PJSIP\/[^,\)]+,\d+,Tb\(sub-callee-jb\^s\^1\)U\(aipbx-callback-answered\^/', $conf,
            'outbound Dial keeps T and jitter buffering, and tracks answered callback conversations');
        $this->assertDoesNotMatchRegularExpression('/Dial\([^,\)]+,\d+,[a-zA-Z]*r[a-zA-Z]*(?:\(|\))/', $conf,
            'the outbound dialplan must not have the r option, which fakes ringing and drowns early media (D-1)');
    }

    public function testInboundTrunkTellsTheCallEventsTheRoutedNumbers(): void
    {
        syncInboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
        $t = Fixtures::TRUNK_NAME;
        $ctx = substr($conf, strpos($conf, "[from-trunk-{$t}]\n"));
        $ctx = substr($ctx, 0, strpos($ctx, "[from-trunk-{$t}-route]"));
        $event = ' same => n,UserEvent(AiPBXInbound,Did: ${FILTER(0-9+*#,${NORMALIZED_DID})},Caller: ${FILTER(0-9A-Za-z+*#._,${CALLERID(num)})})';
        $this->assertStringContainsString($event, $ctx, 'a call with a DID tells call_events.php the routed DID and caller');

        // The DID is known before the lookups, so a slow CNAM lookup does not hold call.ringing back.
        $block = substr($ctx, strpos($ctx, 'exten => _[0-9+*#].,1'));
        $this->assertLessThan(strpos($block, 'Gosub(sub-inbound-blacklist'), strpos($block, 'Set(CDR(did)=${NORMALIZED_DID})'));
        $this->assertLessThan(strpos($block, 'Gosub(sub-inbound-blacklist'), strpos($block, 'UserEvent(AiPBXInbound'));
        $this->assertLessThan(strpos($block, 'UserEvent(AiPBXInbound'), strpos($block, 'Set(CDR(did)=${NORMALIZED_DID})'));

        // A call without a DID anywhere says so (Did empty) instead of leaving call.ringing to the timeout.
        $sBlock = substr($ctx, strpos($ctx, 'exten => s,1'));
        $this->assertStringContainsString(' same => n,UserEvent(AiPBXInbound,Did: ,Caller: ${FILTER(0-9A-Za-z+*#._,${CALLERID(num)})})', $sBlock);
        // ... after its header lookup, which jumps back into the DID path (and its event) when it finds one
        $this->assertLessThan(strpos($sBlock, 'UserEvent(AiPBXInbound'), strpos($sBlock, 'PJSIP_HEADER(read,To)'));
        $this->assertSame(count(CATCH_ALL_EXTEN_PATTERNS) + 1, substr_count($ctx, 'UserEvent(AiPBXInbound'), 'one per catch-all pattern and one for s');
    }

    public function testOutboundRouteTellsTheCallEventsTheNumberItDials(): void
    {
        syncOutboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
        $block = substr($conf, strpos($conf, 'exten => _05XXXXXXXXX,1'));
        $line = ' same => n,UserEvent(AiPBXOutbound,Number: ${FILTER(0-9+*#,${AIPBX_DIAL_TARGET})})';
        $this->assertStringContainsString($line, $block);
        $this->assertLessThan(strpos($block, $line), strpos($block, 'Set(AIPBX_DIAL_TARGET='));
        $this->assertLessThan(strpos($block, 'Dial(PJSIP/'), strpos($block, $line));
    }

    public function testOutboundRouteShowsTheAddressBookNameOfTheNumberCalled(): void
    {
        syncOutboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
        $block = substr($conf, strpos($conf, 'exten => _05XXXXXXXXX,1'));
        $block = substr($block, 0, strpos($block, "\n\n"));
        $gosub = ' same => n,GosubIf($["${AIPBX_FAX}" != "1"]?sub-callee-name,s,1(${EXTEN}))';
        $this->assertStringContainsString($gosub, $block, 'the name lookup runs on every outside call but a fax');
        // After the permission check (a barred number gets no lookup), before the trunk is dialled.
        $this->assertLessThan(strpos($block, $gosub), strpos($block, 'sub-check-dial-permission'));
        $this->assertLessThan(strpos($block, 'Dial(PJSIP/'), strpos($block, $gosub));
        $this->assertMatchesRegularExpression('/Dial\(PJSIP\/[^\n]*\)\$\{AIPBX_CL_KEEP\}\)\n/', $block,
            'once the name is shown, the trunk\'s bare number does not replace it');

        $sub = substr($conf, strpos($conf, "[sub-callee-name]\n"));
        $sub = substr($sub, 0, strpos($sub, "\n\n"));
        $this->assertStringContainsString('exten => s,1,Set(AIPBX_CL_KEEP=)', $sub, 'stale connected-line keep flag is cleared on entry');
        $this->assertStringContainsString('http://127.0.0.1/api/phonebook_name.php?num=${URIENCODE(${FILTER(0-9+,${ARG1})})},_k=', $sub);
        $this->assertStringContainsString('Set(CURLOPT(httptimeout)=1)', $sub, 'fail-open within a second');
        $this->assertStringContainsString('GotoIf($["${FILTER(A-Z:,${PB_ANSWER:0:5})}" != "NAME:"]?done)', $sub,
            'an error page never reaches a display');
        $this->assertLessThan(strpos($sub, 'CONNECTEDLINE(name)'), strpos($sub, 'CONNECTEDLINE(num,i)'));
        $this->assertStringNotContainsString('CALLERID(', $sub, 'the caller\'s own caller ID is left alone');
        $this->assertStringContainsString(' same => n(done),Set(CURLOPT(conntimeout)=5)', $sub, 'the next CURL() calls get their usual timeouts back');
    }

    public function testEmergencyRouteSkipsTheCalleeNameLookup(): void
    {
        $db = getDB();
        $db->prepare("INSERT INTO pbx_outbound_routes (route_name, match_pattern, is_active, is_emergency, route_group, trunks_json) VALUES ('Emerg', '_11[2358]', 1, 1, 1, ?)")
           ->execute([json_encode([['trunk_name' => Fixtures::TRUNK_NAME, 'callerid_override' => '']])]);
        try {
            syncOutboundDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
            $block = substr($conf, strpos($conf, 'exten => _11[2358],1'));
            $block = substr($block, 0, strpos($block, "\n\n"));
            $this->assertStringContainsString('Dial(PJSIP/', $block);
            $this->assertStringNotContainsString('sub-callee-name', $block);
        } finally {
            $db->exec("DELETE FROM pbx_outbound_routes WHERE route_name = 'Emerg'");
        }
    }

    public function testCallFromATrunkIsNotSentBackThroughIt(): void
    {
        // A number the PBX behind a trunk routes to us and we route back looped
        // (thousands of calls an hour on production, October 2026).
        $db = getDB();
        $db->prepare("INSERT INTO pbx_outbound_routes (route_name, match_pattern, is_active, route_group, trunks_json) VALUES ('Loop', '_5XXX', 1, 1, ?)")
           ->execute([json_encode([['trunk_name' => Fixtures::TRUNK_NAME, 'callerid_override' => '']])]);
        try {
            syncOutboundDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
            $t = Fixtures::TRUNK_NAME;
            $this->assertStringContainsString(
                ' same => n,GotoIf($["${CF_HOPS}" = "" & ${REGEX("^PJSIP/' . preg_quote($t, '/') . '-[0-9a-f]+$" ${CHANNEL(name)})}]?hairpin1)', $conf);
            $this->assertMatchesRegularExpression('/n\(hairpin1\),NoOp\([^\n]*\)\n same => n,Set\(DIALSTATUS=CONGESTION\)\n same => n\(afterhp1\),NoOp\(\)/', $conf);
            // the guard comes before the Dial it skips
            $block = substr($conf, strpos($conf, 'exten => _5XXX,1'));
            $this->assertLessThan(strpos($block, 'Dial(PJSIP/'), strpos($block, '?hairpin1)'));
        } finally {
            $db->exec("DELETE FROM pbx_outbound_routes WHERE route_name = 'Loop'");
        }
    }

    public function testACallToTheTrunksOwnUserLooksForTheDidInTheHeaders(): void
    {
        $db = getDB();
        $t = Fixtures::TRUNK_NAME;
        $db->prepare('UPDATE pbx_trunks SET auth_username = ?, from_user = ? WHERE trunk_name = ?')->execute(['881000123', 's', $t]);
        try {
            syncInboundDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
            $ctx = substr($conf, strpos($conf, "[from-trunk-{$t}]\n"));
            $ctx = substr($ctx, 0, strpos($ctx, "[from-trunk-{$t}-route]"));
            $this->assertStringContainsString("exten => 881000123,1,NoOp(Inbound call to the trunk's own user [{$t}]", $ctx);
            $this->assertStringNotContainsString('exten => s,1,NoOp(Inbound call to the trunk', $ctx, '"s" is never an own user');

            $own = substr($ctx, strpos($ctx, 'exten => 881000123,1'));
            $own = substr($own, 0, strpos($own, "\nexten => s,1"));
            // With a route of its own the number stays a DID, before any header is read.
            $routeCheck = strpos($own, 'GotoIf($[${DIALPLAN_EXISTS(from-trunk-inbound,${NORMALIZED_DID},1)}]?own_user_did)');
            $this->assertNotFalse($routeCheck);
            $this->assertLessThan(strpos($own, 'PJSIP_HEADER(read,To)'), $routeCheck);
            $this->assertLessThan(strpos($own, 'Goto(from-trunk-' . $t . '-route,${NORMALIZED_DID},1)'), strpos($own, 'n(own_user_did),NoOp()'));
            // A header with the same number does not jump back to itself, and the headers are read
            // once per call, so two own users cannot send the call back and forth.
            $this->assertStringContainsString('& "${AIPBX_DIALED}" != "${EXTEN}"', $own);
            $guard = strpos($own, 'GotoIf($["${AIPBX_OWN_USER_HEADERS}" = "1"]?own_user_did)');
            $this->assertNotFalse($guard);
            $this->assertLessThan(strpos($own, 'Set(AIPBX_OWN_USER_HEADERS=1)'), $guard);
            $this->assertLessThan(strpos($own, 'PJSIP_HEADER(read,To)'), strpos($own, 'Set(AIPBX_OWN_USER_HEADERS=1)'));
        } finally {
            $db->prepare('UPDATE pbx_trunks SET auth_username = NULL, from_user = NULL WHERE trunk_name = ?')->execute([$t]);
        }
    }

    public function testDidlessHeaderExtractionAvoidsQuoteInjectionAndFiltersUserinfo(): void
    {
        $lines = didlessHeaderLines('testquote', 0, false);

        // Must never interpolate raw SIP headers or unstripped AIPBX_DIALED into ast_expr2 "$[...]".
        $this->assertStringNotContainsString('"${AIPBX_DIALED}" : ".*<"', $lines);
        $this->assertStringNotContainsString('"${PJSIP_HEADER(read,', $lines);

        // Uses variable-name FIELDQTY checks so quoted display names ("Fwd: Sales" <sip:...>) cannot break ast_expr2.
        $this->assertSame(3, substr_count($lines, 'GotoIf($[${FIELDQTY(AIPBX_DIALED,:)} < 2]?didless_'));
        $this->assertSame(3, substr_count($lines, 'ExecIf($[${FIELDQTY(AIPBX_DIALED,<)} > 1]?Set(AIPBX_DIALED=${CUT(AIPBX_DIALED,<,2)}))'));

        // Filters extracted URI userinfo before GotoIf / DIALPLAN_EXISTS interpolation.
        $filterLine = ' same => n,Set(AIPBX_DIALED=${FILTER(0-9A-Za-z+*#._-,${AIPBX_DIALED})})';
        $this->assertSame(3, substr_count($lines, $filterLine));
        $this->assertLessThan(
            strpos($lines, 'DIALPLAN_EXISTS(from-trunk-testquote,${AIPBX_DIALED},1)'),
            strpos($lines, $filterLine),
            'FILTER must run before AIPBX_DIALED is evaluated in GotoIf / DIALPLAN_EXISTS'
        );
    }

    public function testOnlyPlainUserNamesBecomeOwnUserExtensions(): void
    {
        $this->assertSame(['881000123', 'acme01'], trunkOwnUsers(['auth_username' => '881000123', 'from_user' => 'acme01']));
        $this->assertSame(['881000123'], trunkOwnUsers(['auth_username' => '881000123', 'from_user' => '881000123']));
        $this->assertSame(['Acme01'], trunkOwnUsers(['auth_username' => 'Acme01', 'from_user' => 'acme01']));
        $this->assertSame([], trunkOwnUsers(['auth_username' => 's', 'from_user' => '']));
        foreach (['S', 'h', 'H', 'i', 't', 'T', 'e', 'o', 'a', 'fax', 'FAX', 'talk', 'TALK'] as $special) {
            $this->assertSame([], trunkOwnUsers(['auth_username' => $special]), "{$special} is Asterisk's own extension");
        }
        $this->assertSame([], trunkOwnUsers(['auth_username' => "a,b\nexten => x", 'from_user' => '_X.']));
        $this->assertSame([], trunkOwnUsers(['auth_username' => 'user@example.com', 'from_user' => null]));
    }

    public function testSignalingCaptureSwitchAndTheOldPluginFileIsRemoved(): void
    {
        $db = getDB();
        $set = $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('signaling_capture', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        // The retired plugin's file sent the capture to 127.0.0.1:9060, where nothing listens.
        file_put_contents(ASTERISK_PBX_DIR . '/hep_plugin_signaling-capture.conf', "[general]\ncapture_address = 127.0.0.1:9060\n");
        try {
            $set->execute(['1']);
            syncSignalingCapture();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/hep_aipbx.conf');
            $this->assertStringContainsString("[general]\nenabled = yes\n", $conf);
            $this->assertStringNotContainsString('capture_address', $conf, 'always the local daemon of hep.conf');
            $this->assertFileDoesNotExist(ASTERISK_PBX_DIR . '/hep_plugin_signaling-capture.conf');

            $set->execute(['0']);
            syncSignalingCapture();
            $this->assertStringContainsString('enabled = no', (string) file_get_contents(ASTERISK_PBX_DIR . '/hep_aipbx.conf'));
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key = 'signaling_capture'");
        }
    }

    public function testSignalingCaptureLoadsDeclinedHepModulesOnEnable(): void
    {
        $notRunning = "Module                         Description                              Use Count  Status      Support Level\n"
            . "res_hep_pjsip.so               PJSIP HEPv3 Logger                       0          Not Running          core\n";
        $runningPjsip = "res_hep_pjsip.so               PJSIP HEPv3 Logger                       0          Running              core\n";
        $notRunningRtcp = "res_hep_rtcp.so                RTCP HEPv3 Logger                        0          Not Running          core\n";
        $runningRtcp = "res_hep_rtcp.so                RTCP HEPv3 Logger                        0          Running              core\n";

        $this->assertFalse(signalingModuleIsRunning('res_hep_pjsip.so', $notRunning));
        $this->assertTrue(signalingModuleIsRunning('res_hep_pjsip.so', $runningPjsip));

        $cmds = [];
        signalingApplyAsterisk(true, static function (string $cmd) use (&$cmds, $notRunning, $notRunningRtcp): array {
            $cmds[] = $cmd;
            if ($cmd === 'module show like res_hep_pjsip.so') {
                return ['success' => true, 'output' => $notRunning];
            }
            if ($cmd === 'module show like res_hep_rtcp.so') {
                return ['success' => true, 'output' => $notRunningRtcp];
            }
            return ['success' => true, 'output' => ''];
        });
        $this->assertSame([
            'module reload res_hep.so',
            'module show like res_hep_pjsip.so',
            'module load res_hep_pjsip.so',
            'module show like res_hep_rtcp.so',
            'module load res_hep_rtcp.so',
        ], $cmds);

        $cmdsAlreadyRunning = [];
        signalingApplyAsterisk(true, static function (string $cmd) use (&$cmdsAlreadyRunning, $runningPjsip, $runningRtcp): array {
            $cmdsAlreadyRunning[] = $cmd;
            if ($cmd === 'module show like res_hep_pjsip.so') {
                return ['success' => true, 'output' => $runningPjsip];
            }
            if ($cmd === 'module show like res_hep_rtcp.so') {
                return ['success' => true, 'output' => $runningRtcp];
            }
            return ['success' => true, 'output' => ''];
        });
        $this->assertSame([
            'module reload res_hep.so',
            'module show like res_hep_pjsip.so',
            'module show like res_hep_rtcp.so',
        ], $cmdsAlreadyRunning);

        $cmdsDisable = [];
        signalingApplyAsterisk(false, static function (string $cmd) use (&$cmdsDisable): array {
            $cmdsDisable[] = $cmd;
            return ['success' => true, 'output' => ''];
        });
        $this->assertSame(['module reload res_hep.so'], $cmdsDisable);
    }

    public function testTrunkLimitsAreCheckedInboundAndOutbound(): void
    {
        $db = getDB();
        $t = Fixtures::TRUNK_NAME;
        $db->prepare('UPDATE pbx_trunks SET max_channels = 4, max_calls_per_minute = 30 WHERE trunk_name = ?')->execute([$t]);
        $db->prepare("INSERT INTO pbx_outbound_routes (route_name, match_pattern, is_active, route_group, trunks_json) VALUES ('Lim', '_6XXX', 1, 1, ?)")
           ->execute([json_encode([['trunk_name' => $t, 'callerid_override' => '']])]);
        try {
            syncInboundDialplan();
            $in = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
            $this->assertStringContainsString('[sub-trunk-limit]', $in);
            $this->assertStringContainsString(" same => n,Gosub(sub-trunk-limit,s,1({$t},4,30,trunkin))\n same => n,ExecIf(\$[\"\${TRUNK_LIMIT}\" != \"\"]?Hangup(34))", $in);

            syncOutboundDialplan();
            $out = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
            $this->assertStringContainsString(" same => n,Gosub(sub-trunk-limit,s,1({$t},4,30,trunk))", $out);
            $this->assertStringContainsString('?trunkfull1)', $out);
            $this->assertStringNotContainsString('Set(GROUP(trunk)=', $out, 'the subroutine sets the group');

            // No limit: no check at all.
            $db->prepare('UPDATE pbx_trunks SET max_channels = 0, max_calls_per_minute = 0 WHERE trunk_name = ?')->execute([$t]);
            syncInboundDialplan();
            $this->assertStringNotContainsString("Gosub(sub-trunk-limit,s,1({$t},", (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf'));
        } finally {
            $db->prepare('UPDATE pbx_trunks SET max_channels = 0, max_calls_per_minute = 0 WHERE trunk_name = ?')->execute([$t]);
            $db->exec("DELETE FROM pbx_outbound_routes WHERE route_name = 'Lim'");
        }
    }

    public function testSpokenStatusIsPlayedOnlyWhenSwitchedOn(): void
    {
        $db = getDB();
        $set = $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, is_active, role, voicemail_enabled) VALUES ('sptest', '', 'Status Prompt', '7088', ?, 1, 'sip', 1, 'user', 0)")->execute(['S' . bin2hex(random_bytes(8))]);
        try {
            syncGeneralDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
            $this->assertStringContainsString('[sub-status-prompt]', $conf);
            $this->assertStringNotContainsString('Gosub(sub-status-prompt', $conf, 'off by default: tones only');

            foreach (['busy', 'noanswer', 'unavail'] as $case) {
                $set->execute(['status_prompt_' . $case, '1']);
            }
            syncGeneralDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
            $this->assertStringContainsString("Gosub(sub-status-prompt,s,1(busy,7088))\n same => n,Hangup(17)", $conf);
            $this->assertStringContainsString("Gosub(sub-status-prompt,s,1(noanswer,7088))\n same => n,Hangup()", $conf);
            $this->assertStringContainsString("Gosub(sub-status-prompt,s,1(unavail,7088))\n same => n,Hangup()", $conf);
            $this->assertStringContainsString('ExecIf($["${CHANNEL(state)}" != "Up"]?Progress())', $conf, 'early media: a trunk call is not answered');
        } finally {
            $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'status_prompt_%'");
            $db->exec("DELETE FROM sys_users WHERE username = 'sptest'");
        }
    }

    public function testFaxCallsAreNotRecordedAndGetNoJitterBuffer(): void
    {
        // A fax sent from the portal goes through the outbound route like a
        // call. Recording it stores modem noise, and a jitter buffer reshapes
        // the modem's timing; the call file marks it with __AIPBX_FAX=1.
        syncOutboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
        if (str_contains($conf, 'MixMonitor(${REC_FILE})')) {
            $this->assertStringContainsString('GotoIf($["${AIPBX_FAX}" = "1" | "${PRIVACY_NO_RECORD}" = "1" | "${MIXMONITOR_FILENAME}" != "" | "${AIPBX_REC_POLICY}"', $conf);
            $this->assertStringContainsString(' same => n(norec),NoOp()', $conf);
        }
        $this->assertStringNotContainsString(" same => n,Set(JITTERBUFFER(adaptive)=default)\n", $conf);

        syncGeneralDialplan();
        $general = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_general.conf');
        $this->assertStringContainsString('ExecIf($["${AIPBX_FAX}" != "1"]?Set(JITTERBUFFER(adaptive)=default))', $general);
    }

    public function testFaxNumberIsNeverRecorded(): void
    {
        $_SESSION['csrf_token'] = 'test-csrf';
        $res = RouteService::saveDIDRoute([
            'csrf_token' => 'test-csrf',
            'route_id' => 0,
            'did_number' => '7999',
            'title' => 'Recorded fax test',
            'dest_type' => 'fax',
            'dest_id' => '',
            'record_call' => 1,
            'is_active' => 1,
        ]);
        try {
            $this->assertEmpty($res['error'] ?? '');
            syncInboundDialplan();
            $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');
            $start = strpos($conf, 'exten => 7999,1,');
            $this->assertNotFalse($start);
            $end = strpos($conf, "\n\n", $start);
            $block = substr($conf, $start, $end === false ? null : $end - $start);
            $this->assertStringNotContainsString('MixMonitor', $block);
        } finally {
            getDB()->exec("DELETE FROM pbx_dids WHERE did_number = '7999' AND title = 'Recorded fax test'");
        }
    }

    public function testOutboundRouteHasStatusHandlingAndHangupCause(): void
    {
        syncOutboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');

        // D-2: after Dial there must be a sub-outbound-status jump instead of a bare Hangup
        $this->assertStringContainsString('sub-outbound-status', $conf,
            'the outbound dialplan must have the sub-outbound-status context (D-2)');
        $this->assertStringContainsString('exten => BUSY,1,NoOp(Outbound Status: BUSY', $conf,
            'sub-outbound-status must handle BUSY');
        $this->assertStringContainsString('same => n,Hangup(17)', $conf,
            'BUSY must hang up at once with ISDN cause 17');
        $this->assertDoesNotMatchRegularExpression('/BUSY,1[^\n]+\n\s*same => n,Busy\(/', $conf,
            'BUSY must not call Busy(), which causes a 10 second delay');
        $this->assertStringContainsString('exten => CONGESTION,1,NoOp(Outbound Status: CONGESTION', $conf,
            'CONGESTION must be handled');
        $this->assertStringContainsString('exten => CHANUNAVAIL,1,NoOp(Outbound Status: CHANUNAVAIL', $conf,
            'CHANUNAVAIL must be handled');
        $this->assertStringContainsString('exten => NOANSWER,1,NoOp(Outbound Status: NOANSWER', $conf,
            'NOANSWER must be handled');
    }

    public function testTrunkInboundDialplanGenerationAndDidTrimming(): void
    {
        $db = getDB();
        $db->prepare('UPDATE pbx_trunks SET did_trim_digits = 4, allow_outbound_routing = 1, outbound_route_group = 1 WHERE trunk_name = ?')
           ->execute([Fixtures::TRUNK_NAME]);

        syncInboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');

        // Does the trunk inbound context exist
        $this->assertStringContainsString('[from-trunk-' . Fixtures::TRUNK_NAME . ']', $conf);
        // Is the DID trimming formula right
        $this->assertStringContainsString('same => n,Set(NORMALIZED_DID=${IF($[${LEN(${EXTEN})} >= 4]?${EXTEN:-4}:${EXTEN})})', $conf);
        $this->assertStringContainsString('same => n,Goto(from-trunk-' . Fixtures::TRUNK_NAME . '-route,${NORMALIZED_DID},1)', $conf);

        // Are the transit outbound route and the internal subscribers included in the route context
        $this->assertStringContainsString('[from-trunk-' . Fixtures::TRUNK_NAME . '-route]', $conf);
        $this->assertStringContainsString('include => from-trunk-inbound', $conf);
        $this->assertStringContainsString('include => from-internal-outbound-1', $conf);
        $this->assertStringContainsString('include => from-internal-pbx-ortak', $conf);
        $this->assertStringContainsString('include => from-trunk-notfound', $conf);
    }

    public function testOutboundDialplanKeepsCallerIdOnTransitCalls(): void
    {
        $db = getDB();
        $db->prepare('UPDATE pbx_trunks SET outbound_caller_id = "08501234567" WHERE trunk_name = ?')
           ->execute([Fixtures::TRUNK_NAME]);

        syncOutboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');

        // ExecIf condition that keeps the caller number on transit inbound calls and checks the internal CID_EXTERNAL priority
        $this->assertStringContainsString('ExecIf($["${CDR(inbound_trunk)}" = ""]?Set(CALLERID(num)=${IF($["${CID_EXTERNAL}" != ""]?${CID_EXTERNAL}:08501234567)}))', $conf,
            'on trunk-to-trunk transit calls the incoming mobile number must not be replaced by the trunk default CID');
    }

    public function testInboundDidPatternAutoExtensionMatching(): void
    {
        $_SESSION['csrf_token'] = 'test-csrf';
        $res = RouteService::saveDIDRoute([
            'csrf_token' => 'test-csrf',
            'route_id' => 0,
            'did_number' => '98xx',
            'title' => '98XX Extensions',
            'dest_type' => 'extension',
            'dest_id' => '__did__',
            'record_call' => 1,
            'is_active' => 1,
        ]);
        $this->assertEmpty($res['error'] ?? '');

        $saved = getDB()->query("SELECT * FROM pbx_dids WHERE title = '98XX Extensions'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($saved);
        $this->assertSame('98XX', $saved['did_number']);

        $res2 = RouteService::saveDIDRoute([
            'csrf_token' => 'test-csrf',
            'route_id' => 0,
            'did_number' => '78xxx',
            'title' => '78XXX Extensions',
            'dest_type' => 'extension',
            'dest_id' => '__did__',
            'record_call' => 0,
            'is_active' => 1,
        ]);
        $this->assertEmpty($res2['error'] ?? '');

        syncInboundDialplan();
        $conf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_inbound.conf');

        $this->assertStringContainsString('exten => _98XX,1,NoOp(Inbound call for DID _98XX - 98XX Extensions)', $conf);
        $this->assertStringContainsString('exten => _78XXX,1,NoOp(Inbound call for DID _78XXX - 78XXX Extensions)', $conf);
        $this->assertStringContainsString('same => n,Set(CDR(did)=${EXTEN})', $conf);
        $this->assertStringContainsString('same => n,GotoIf($[${DIALPLAN_EXISTS(from-internal-pbx-ortak,${EXTEN},1)}]?from-internal-pbx-ortak,${EXTEN},1)', $conf);
        $this->assertStringContainsString('same => n,GotoIf($[$[${LEN(${EXTEN})} > 4] & $[${DIALPLAN_EXISTS(from-trunk-inbound,${EXTEN:-4},1)}]]?from-trunk-inbound,${EXTEN:-4},1)', $conf);
        $this->assertStringContainsString('same => n,GotoIf($[$[${LEN(${EXTEN})} > 5] & $[${DIALPLAN_EXISTS(from-trunk-inbound,${EXTEN:-5},1)}]]?from-trunk-inbound,${EXTEN:-5},1)', $conf);
    }

    public function testUsePtimeAndEqualCodecPlcConfiguration(): void
    {
        require_once __DIR__ . '/../../src/sync/SyncRtpSettings.php';

        $db = getDB();
        $prevPtime = getSystemSetting('pjsip_use_ptime', 'no');
        try {
            $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('pjsip_use_ptime', 'yes') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
               ->execute();
            syncAllExtensions();
            $extConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_endpoints.conf');
            $this->assertStringContainsString("use_ptime=yes\n", $extConf);

            syncAllTrunks();
            $trunkConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_trunks.conf');
            $this->assertStringContainsString("use_ptime=yes\n", $trunkConf);
        } finally {
            $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES ('pjsip_use_ptime', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
               ->execute([$prevPtime]);
        }

        $sample = "[plc]\ngenericplc => true\ngenericplc_on_equal_codecs => false\n\n[opus]\ntype=opus\n";
        $enabled = updateCodecsPlcConf($sample, true);
        $this->assertStringContainsString("genericplc => true\ngenericplc_on_equal_codecs => true", $enabled);
        $this->assertStringContainsString("[opus]\ntype=opus", $enabled);

        $disabled = updateCodecsPlcConf($enabled, false);
        $this->assertStringContainsString("genericplc => true\ngenericplc_on_equal_codecs => false", $disabled);
    }

    public function testBlankInternalCidDefaultsToExtensionAndExternalCidAllowsTrunkFallback(): void
    {
        $_SESSION['csrf_token'] = 'test-csrf';
        $db = getDB();
        $uname = 'cid_default_test_' . substr(uniqid(), -5);
        $ext = '97' . random_int(10, 89);

        try {
            $res = UserService::saveUser([
                'csrf_token' => 'test-csrf',
                'username' => $uname,
                'full_name' => 'CID Default Test',
                'extension' => $ext,
                'cid_internal' => '',
                'cid_external' => '',
                'role' => 'user',
            ]);
            $this->assertTrue((bool) ($res['success'] ?? false), $res['error'] ?? '');

            $row = $db->prepare('SELECT id, cid_internal, cid_external FROM sys_users WHERE username = ?');
            $row->execute([$uname]);
            $u = $row->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame($ext, $u['cid_internal']);
            $this->assertSame('', $u['cid_external']);

            $resExt = ExtensionService::saveExtension([
                'csrf_token' => 'test-csrf',
                'user_id' => $u['id'],
                'extension' => $ext,
                'full_name' => 'CID Default Test',
                'sip_password' => 'StrongPass!99',
                'cid_internal' => '',
                'cid_external' => '',
                'is_active' => 1,
            ]);
            $this->assertTrue((bool) ($resExt['success'] ?? false), $resExt['error'] ?? '');

            $row->execute([$uname]);
            $u2 = $row->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame($ext, $u2['cid_internal']);
            $this->assertSame('', $u2['cid_external']);
        } finally {
            if (!empty($u['id'])) {
                $db->prepare('DELETE FROM sys_pending_sync WHERE entity_type IN ("user_account", "extension") AND entity_id = ?')->execute([(string) $u['id']]);
            }
            $db->prepare('DELETE FROM sys_users WHERE username = ?')->execute([$uname]);
        }
    }

    public function testNecDt800ExtensionUsesSingleSipContactWithRemoveExisting(): void
    {
        $db = getDB();
        $ids = [];
        try {
            $db->exec("INSERT IGNORE INTO sys_roles (role_key, role_name, is_system) VALUES ('user', 'User', 0)");
            $ins = $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, role, is_active) VALUES (?, 'x', ?, ?, ?, 1, 'sip', 'user', 1)");
            foreach ([['dt820_u', 'DT820 User', '7091'], ['dt710_u', 'DT710 User', '7092'], ['one_c_u', 'Single Contact', '7093'], ['dt920_u', 'DT920 User', '7094']] as [$uname, $fname, $ext]) {
                $ins->execute([$uname, $fname, $ext, 'S' . bin2hex(random_bytes(8))]);
                $ids[$ext] = (int) $db->lastInsertId();
                SIPHelper::setSettings($ext, ['max_contacts' => $ext === '7093' ? '1' : '10']);
            }
            $insPhone = $db->prepare('INSERT INTO pbx_phones (mac, model, user_id, token, admin_password) VALUES (?, ?, ?, ?, ?)');
            $insPhone->execute(['0060b9aa0001', 'nec-dt820', $ids['7091'], bin2hex(random_bytes(20)), 'enc']);
            $insPhone->execute(['0060b9aa0002', 'nec-dt710', $ids['7092'], bin2hex(random_bytes(20)), 'enc']);
            $insPhone->execute(['0060b9aa0004', 'nec-dt920', $ids['7094'], bin2hex(random_bytes(20)), 'enc']);

            syncAllExtensions();
            $conf = $this->endpointsConf();
            $section = static function (string $header) use ($conf): string {
                $pos = strpos($conf, $header);
                if ($pos === false) {
                    return '';
                }
                return (string) preg_replace('/\n\[.*/s', '', substr($conf, $pos + 1));
            };

            // NEC DT820 / DT920: SIP AORs capped to 1 with remove_existing=yes; WebRTC stays at 10.
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7091-sip](aor-dual)'));
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7091](aor-dual)'));
            $this->assertStringContainsString("max_contacts=10\n", $section('[7091-webrtc](aor-dual)'));
            $this->assertStringNotContainsString('remove_existing=yes', $section('[7091-webrtc](aor-dual)'));
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7094-sip](aor-dual)'));
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7094](aor-dual)'));
            $this->assertStringContainsString("max_contacts=10\n", $section('[7094-webrtc](aor-dual)'));

            // NEC DT710: multi-contact SIP AORs unchanged.
            $this->assertStringContainsString("max_contacts=10\n", $section('[7092-sip](aor-dual)'));
            $this->assertStringNotContainsString('remove_existing=yes', $section('[7092-sip](aor-dual)'));

            // Explicit max_contacts=1 also emits remove_existing=yes so reboots do not hit 403.
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7093-sip](aor-dual)'));
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7093](aor-dual)'));
            $this->assertStringContainsString("max_contacts=1\nremove_existing=yes", $section('[7093-webrtc](aor-dual)'));

            // Assigning a second desk phone to the same user keeps multi-contact.
            $insPhone->execute(['001565aa0003', 'yealink-t46u', $ids['7091'], bin2hex(random_bytes(20)), 'enc']);
            syncAllExtensions();
            $conf2 = $this->endpointsConf();
            $pos = (int) strpos($conf2, '[7091-sip](aor-dual)');
            $sec2 = (string) preg_replace('/\n\[.*/s', '', substr($conf2, $pos + 1));
            $this->assertStringContainsString("max_contacts=10\n", $sec2);
            $this->assertStringNotContainsString('remove_existing=yes', $sec2);
        } finally {
            $db->exec("DELETE FROM pbx_phones WHERE mac IN ('0060b9aa0001', '0060b9aa0002', '0060b9aa0004', '001565aa0003')");
            $db->exec("DELETE FROM sip WHERE id IN ('7091', '7092', '7093', '7094')");
            $db->exec("DELETE FROM sys_users WHERE extension IN ('7091', '7092', '7093', '7094')");
        }
    }

    /**
     * Issue #329: DND is checked live via Custom:DND<ext> (no dialplan reload / pending sync
     * on DND toggles), and dedicated *78 (on), *79 (off), *76 (toggle) codes are generated cleanly.
     */
    public function testDndRuntimeDialplanAndDedicatedFeatureCodes(): void
    {
        require_once dirname(__DIR__, 2) . '/src/sync/DialplanExtensionBuilder.php';
        require_once dirname(__DIR__, 2) . '/src/sync/SyncFeatureCodes.php';
        $db = getDB();
        $db->exec("DELETE FROM sys_users WHERE extension = '7098'");
        $added = [];
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, extension, sip_password, sip_auth_digest, extension_type, role, is_active, dnd_enabled)
                       VALUES ('zz_dnd_7098', 'x', 'DND Test', '7098', 'Pass7098!', 1, 'sip', 'user', 1, 0)");

            // Dialplan checks live Custom:DND7098 regardless of static DB flag (no reload needed).
            $dial = buildExtensionDialLines('7098', $db, 'direct');
            $joined = implode("\n", $dial['lines']);
            $this->assertStringContainsString('DEVICE_STATE(Custom:DND7098)', $joined);
            $this->assertStringContainsString('NoOp(DND on - 7098)', $joined);

            // Dedicated dnd_toggle, dnd_on, dnd_off feature codes generate distinct handlers and deny labels.
            foreach ([['dnd_toggle', '*76'], ['dnd_on', '*78'], ['dnd_off', '*79']] as [$key, $code]) {
                if (!(bool) $db->query("SELECT COUNT(*) FROM pbx_feature_codes WHERE feature_key = " . $db->quote($key))->fetchColumn()) {
                    $db->prepare('INSERT INTO pbx_feature_codes (feature_key, title, code, allowed_roles, is_active) VALUES (?, ?, ?, NULL, 1)')->execute([$key, $key, $code]);
                    $added[] = $key;
                }
            }
            syncFeatureCodes();
            $fcConf = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_featurecodes.conf');
            $this->assertStringContainsString('feature_code_action.php dnd_toggle ${FC_EXT} &', $fcConf);
            $this->assertStringContainsString('feature_code_action.php dnd_on ${FC_EXT} &', $fcConf);
            $this->assertStringContainsString('feature_code_action.php dnd_off ${FC_EXT} &', $fcConf);
            $this->assertStringContainsString('same => n(dnd_on_deny),Answer()', $fcConf);
            $this->assertStringContainsString('same => n(dnd_off_deny),Answer()', $fcConf);
        } finally {
            foreach ($added as $key) {
                $db->prepare('DELETE FROM pbx_feature_codes WHERE feature_key = ?')->execute([$key]);
            }
            $db->exec("DELETE FROM sys_users WHERE extension = '7098'");
        }
    }
}


