<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/services/AgentCallControl.php';

final class AgentCallControlTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
    }

    public function testAgentDialScopeResolvesOutboundContextAndPermissionGroup(): void
    {
        $db = getDB();
        $this->assertSame(['from-internal-web', 3], agentDialScope(['outbound_group' => 1, 'permission_group_id' => 3], $db));
        $this->assertSame(['from-internal-web-4', 2], agentDialScope(['outbound_group' => 4, 'permission_group_id' => 2], $db));
        // Clamps invalid/zero permission group to 1
        $this->assertSame(['from-internal-web', 1], agentDialScope(['outbound_group' => 0, 'permission_group_id' => 0], $db));

        // Falls back to DB lookup when permission_group_id is omitted from $user array
        $db->exec("DELETE FROM sys_users WHERE username = 'zz_acc_scope'");
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active, outbound_group, permission_group_id)
                VALUES ('zz_acc_scope', 'x', 'Scope User', 'cc_agent', '9851', 'sip', 1, 2, 7)");
            $uid = (int) $db->lastInsertId();
            $this->assertSame(['from-internal-web-2', 7], agentDialScope(['id' => $uid, 'outbound_group' => 2], $db));
        } finally {
            $db->exec("DELETE FROM sys_users WHERE username = 'zz_acc_scope'");
        }
    }

    public function testBuildOriginateCommandStandardAndCallbackAndRejectsCrlfInjection(): void
    {
        $cmd = buildOriginateCommand('3001', '05321112233', 'from-internal-web-2', 5);
        $this->assertStringContainsString("Action: Originate\r\n", $cmd);
        $this->assertStringContainsString("Channel: Local/3001@cc-internal\r\n", $cmd);
        $this->assertStringContainsString("Context: from-internal-web-2\r\n", $cmd);
        $this->assertStringContainsString("Exten: 05321112233\r\n", $cmd);
        $this->assertStringContainsString("Variable: __SAVED_DST=05321112233\r\n", $cmd);
        $this->assertStringContainsString("Variable: __PERMISSION_GROUP_ID=5\r\n", $cmd);

        $cbCmd = buildOriginateCommand('3001', '05321112233', 'from-internal-web', 2, 42, 3);
        $this->assertStringContainsString("Variable: __AIPBX_AUTO_CB_ID=42\r\n", $cbCmd);
        $this->assertStringContainsString("Variable: __AIPBX_AUTO_CB_ATTEMPT=3\r\n", $cbCmd);
        $this->assertStringContainsString("Variable: __AIPBX_AUTO_CB_CONTEXT=from-internal-web\r\n", $cbCmd);
        $this->assertStringContainsString("Timeout: 25000\r\n", $cbCmd);

        foreach ([
            ["3001\r\nAction: Command", '100', 'from-internal-web'],
            ['3001', "100\nAction: Logoff", 'from-internal-web'],
            ['3001', '100', "from-internal-web\0bad"],
        ] as [$ext, $to, $ctx]) {
            try {
                buildOriginateCommand($ext, $to, $ctx, 1);
                $this->fail('Control characters in AMI Originate must throw InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Control characters', $e->getMessage());
            }
        }
    }

    public function testBuildOriginateCommandRingsOnlyTheChosenDevice(): void
    {
        $all = buildOriginateCommand('3001', '05321112233', 'from-internal-web', 1);
        $this->assertStringNotContainsString('Timeout:', $all, 'Every device: unchanged command');

        $desk = buildOriginateCommand('3001', '05321112233', 'from-internal-web', 1, 0, 0, 'sip');
        $this->assertStringContainsString("Channel: Local/sip-3001@cc-device\r\n", $desk);
        $this->assertStringContainsString("Context: from-internal-web\r\n", $desk);
        $this->assertStringContainsString("Variable: __PERMISSION_GROUP_ID=1\r\n", $desk);
        $this->assertStringContainsString("Timeout: 65000\r\n", $desk);

        $app = buildOriginateCommand('3001', '05321112233', 'from-internal-web', 1, 0, 0, 'mob');
        $this->assertStringContainsString("Channel: Local/mob-3001@cc-device\r\n", $app);

        // An automatic queue callback keeps its own channel whatever the device.
        $cb = buildOriginateCommand('3001', '05321112233', 'from-internal-web', 1, 42, 1, 'sip');
        $this->assertStringNotContainsString('cc-device', $cb);

        foreach (['webrtc', 'SIP', "sip\r\nAction: Command", '../x', 'sip-3002'] as $bad) {
            try {
                buildOriginateCommand('3001', '100', 'from-internal-web', 1, 0, 0, $bad);
                $this->fail('An unknown device must be refused: ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Unknown device', $e->getMessage());
            }
        }
    }

    public function testCallFromDeviceContextDialsOneEndpointOnly(): void
    {
        require_once dirname(__DIR__, 2) . '/src/sync/DialplanBuilders.php';
        $conf = buildCallFromDeviceContext(getDB());
        $this->assertStringContainsString('[cc-device]', $conf);
        $this->assertStringContainsString('exten => _sip-X.,1,', $conf);
        $this->assertStringContainsString('exten => _mob-X.,1,', $conf);
        $this->assertStringContainsString('${PJSIP_DIAL_CONTACTS(${EXTEN:4}-sip)}', $conf);
        $this->assertStringContainsString('${PJSIP_DIAL_CONTACTS(${EXTEN:4}-mob-webrtc)}', $conf);
        $this->assertStringNotContainsString('-webrtc)}&', $conf);
        $this->assertDoesNotMatchRegularExpression('/PJSIP_DIAL_CONTACTS\(\$\{EXTEN:4\}-webrtc\)/', $conf,
            'The browser phone is never rung by a call placed from the desk phone or the app');

        $wakeConf = buildMobilePushWakeContext();
        $this->assertStringContainsString('[sub-mob-push-wake]', $wakeConf);
        $this->assertStringContainsString('Wait(0.5)', $wakeConf);
        $this->assertStringContainsString('${PJSIP_DIAL_CONTACTS(${W_EXT}-mob-webrtc)}', $wakeConf);
        $this->assertStringContainsString('Dial(${C_MOB},30,tTb(sub-callee-jb^s^1))', $wakeConf);
    }

    public function testUserAllowedCallDeviceEnforcesAllowedPhoneMode(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_users WHERE username IN ('ccdev_webonly', 'ccdev_sipmob')");
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, allowed_phone_mode, is_active) VALUES (?, '', ?, ?, 'user', ?, 'sip', 'Secret123!', ?, 1)")
            ->execute(['ccdev_webonly', 'Web Only', 'ccdev_webonly@example.com', '7891', 'web']);
        $webOnlyId = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, allowed_phone_mode, is_active) VALUES (?, '', ?, ?, 'user', ?, 'sip', 'Secret123!', ?, 1)")
            ->execute(['ccdev_sipmob', 'Sip Mob', 'ccdev_sipmob@example.com', '7892', 'web,sip,mobil']);
        $sipMobId = (int) $db->lastInsertId();
        try {
            $this->assertTrue(userAllowedCallDevice($db, $webOnlyId, ''));
            $this->assertFalse(userAllowedCallDevice($db, $webOnlyId, 'sip'));
            $this->assertFalse(userAllowedCallDevice($db, $webOnlyId, 'mob'));
            $this->assertTrue(userAllowedCallDevice($db, $sipMobId, 'sip'));
            $this->assertTrue(userAllowedCallDevice($db, $sipMobId, 'mob'));
            $this->assertFalse(userAllowedCallDevice($db, $sipMobId, 'evil'));
        } finally {
            $db->exec("DELETE FROM sys_users WHERE username IN ('ccdev_webonly', 'ccdev_sipmob')");
        }
    }

    public function testFindAgentChannelsMatchesExactExtensionAcrossAllEndpoints(): void
    {
        $lines = [
            'PJSIP/100-sip-00000001!from-internal!s!1!Up!Dial!!100!!!3!10!br-1!u1',
            'PJSIP/100-webrtc-00000002!from-internal!s!1!Up!Dial!!100!!!3!10!br-2!u2',
            'PJSIP/100-mob-webrtc-00000003!from-internal!s!1!Up!Dial!!100!!!3!10!br-3!u3',
            'Local/100@from-internal-pbx-00000004;2!from-internal!100!1!Up!Dial!!100!!!3!10!br-1!u4',
            'PJSIP/1000-sip-00000005!from-internal!s!1!Up!Dial!!1000!!!3!10!br-5!u5',
            'PJSIP/trunk-a-00000006!from-trunk!s!1!Up!Queue!!05321112233!!!3!10!br-1!u6',
        ];
        $found = findAgentChannels('100', $lines);
        $this->assertSame([
            'PJSIP/100-sip-00000001',
            'PJSIP/100-webrtc-00000002',
            'PJSIP/100-mob-webrtc-00000003',
            'Local/100@from-internal-pbx-00000004;2',
        ], $found);
        $this->assertSame([], findAgentChannels('', $lines));
    }

    public function testFindCallerChannelForAgentTraversesLocalBridgeAndRejectsConferenceBridge(): void
    {
        // Direct two-party bridge
        $direct = [
            'PJSIP/3002-webrtc-00000010!c!e!1!Up!Dial!!3002!!!3!10!bridge-direct!u1',
            'PJSIP/carrier-00000011!c!e!1!Up!Dial!!05321112233!!!3!10!bridge-direct!u2',
        ];
        $this->assertSame('PJSIP/carrier-00000011', findCallerChannelForAgent('3002', $direct));

        // Queue call with Local ;2 / ;1 pair in between
        $queued = [
            'PJSIP/3002-webrtc-00000020!c!e!1!Up!Dial!!3002!!!3!10!bridge-A!u1',
            'Local/3002@from-internal-pbx-00000021;2!c!e!1!Up!Dial!!3002!!!3!10!bridge-A!u2',
            'Local/3002@from-internal-pbx-00000021;1!c!e!1!Up!Queue!!3002!!!3!10!bridge-B!u3',
            'PJSIP/ccisgw-00000022!c!e!1!Up!Queue!!05329998877!!!3!10!bridge-B!u4',
        ];
        $this->assertSame('PJSIP/ccisgw-00000022', findCallerChannelForAgent('3002', $queued));

        // Exact agentChannel check rejects a 3-party bridge
        $conf = [
            'PJSIP/3002-webrtc-00000030!c!e!1!Up!ConfBridge!!3002!!!3!10!bridge-3!u1',
            'PJSIP/3003-sip-00000031!c!e!1!Up!ConfBridge!!3003!!!3!10!bridge-3!u2',
            'PJSIP/carrier-00000032!c!e!1!Up!ConfBridge!!05321112233!!!3!10!bridge-3!u3',
        ];
        $this->assertNull(findCallerChannelForAgent('3002', $conf, 'PJSIP/3002-webrtc-00000030'));
    }

    public function testRedirectAgentCallerSetsPermissionGroupFirstAndBlocksCrlf(): void
    {
        $db = getDB();
        $sent = [];
        $sender = static function (string $cmd) use (&$sent): string {
            $sent[] = $cmd;
            return "Response: Success\r\nMessage: OK\r\n\r\n";
        };

        $ok = redirectAgentCaller('PJSIP/carrier-00000011', '8915', ['outbound_group' => 1, 'permission_group_id' => 4], $db, $sender);
        $this->assertTrue($ok);
        $this->assertCount(2, $sent);
        $this->assertStringContainsString("Action: Setvar\r\nChannel: PJSIP/carrier-00000011\r\nVariable: __PERMISSION_GROUP_ID\r\nValue: 4\r\n", $sent[0]);
        $this->assertStringContainsString("Action: Redirect\r\nChannel: PJSIP/carrier-00000011\r\nContext: cc-internal\r\nExten: 8915\r\n", $sent[1]);

        // CRLF injection rejected before sending any AMI command
        $sent = [];
        $this->assertFalse(redirectAgentCaller("PJSIP/x\r\nAction: Command", '100', ['outbound_group' => 1, 'permission_group_id' => 1], $db, $sender));
        $this->assertFalse(redirectAgentCaller('PJSIP/x-0001', "100\nAction: Command", ['outbound_group' => 1, 'permission_group_id' => 1], $db, $sender));
        $this->assertSame([], $sent);

        // Fails closed when Setvar fails (never sends Redirect without permission group)
        $failSender = static function (string $cmd) use (&$sent): string {
            $sent[] = $cmd;
            return "Response: Error\r\nMessage: Denied\r\n\r\n";
        };
        $this->assertFalse(redirectAgentCaller('PJSIP/x-0001', '100', ['outbound_group' => 2, 'permission_group_id' => 3], $db, $failSender));
        $this->assertCount(1, $sent);
    }

    public function testParkedSlotForChannelParsesMatchingParkedCallEvent(): void
    {
        $events = "Response: Success\r\n\r\n"
            . "Event: ParkedCall\r\nParkeeChannel: PJSIP/other-0001\r\nParkingSpace: 701\r\n\r\n"
            . "Event: ParkedCall\r\nParkeeChannel: PJSIP/carrier-0009\r\nParkingSpace: 702\r\n\r\n"
            . "Event: ParkedCallsComplete\r\n\r\n";

        $this->assertSame('702', parkedSlotForChannel($events, 'PJSIP/carrier-0009'));
        $this->assertNull(parkedSlotForChannel($events, 'PJSIP/missing-0000'));
    }
}
