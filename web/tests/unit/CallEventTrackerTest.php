<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/services/CallEventTracker.php';

/**
 * The live call events from AMI event sequences as Asterisk sends them: one call.completed
 * per call, no call.answered while a caller waits in a queue, one offer per extension
 * however many of its phones ring.
 */
final class CallEventTrackerTest extends TestCase
{
    private CallEventTracker $t;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $events = [];

    protected function setUp(): void
    {
        $book = ['+905321112233' => ['id' => 7, 'display_name' => 'Kemal']];
        $this->t = new CallEventTracker(['netgsm'], fn(string $n) => $book[$n] ?? null);
        $this->events = [];
    }

    private function feed(array $ev, int $at = 1000): void
    {
        foreach ($this->t->handle($ev, $at) as $e) {
            $this->events[] = $e;
        }
    }

    private function names(): array
    {
        return array_column($this->events, 0);
    }

    private function last(string $name): array
    {
        foreach (array_reverse($this->events) as [$n, $d]) {
            if ($n === $name) {
                return $d;
            }
        }
        $this->fail("no $name");
    }

    public function testInboundQueueCallAnsweredByAnAgent(): void
    {
        $L = '1700.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000001', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '+905321112233', 'CallerIDName' => '<unknown>', 'Exten' => '902125550000'], 1000);
        $this->feed(['Event' => 'QueueCallerJoin', 'Channel' => 'PJSIP/netgsm-00000001', 'Uniqueid' => $L, 'Linkedid' => $L, 'Queue' => 'sales'], 1002);
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'Local/19000@agents-00000001;1', 'Uniqueid' => '1700.2', 'Linkedid' => $L]);
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'Local/19000@agents-00000001;2', 'Uniqueid' => '1700.3', 'Linkedid' => $L]);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'Local/19000@agents-00000001;1', 'DestUniqueid' => '1700.2']);
        foreach (['sip' => '1700.4', 'webrtc' => '1700.5'] as $ep => $uid) {
            $this->feed(['Event' => 'Newchannel', 'Channel' => "PJSIP/19000-$ep-0000000" . substr($uid, -1), 'Uniqueid' => $uid, 'Linkedid' => $L]);
            $this->feed(['Event' => 'DialBegin', 'Uniqueid' => '1700.3', 'Linkedid' => $L, 'DestChannel' => "PJSIP/19000-$ep-0000000" . substr($uid, -1), 'DestUniqueid' => $uid], 1005);
        }
        $this->assertSame(['call.ringing', 'call.offered'], $this->names(), 'two phones of one extension: one offer');
        $ring = $this->events[0][1];
        $this->assertSame('inbound', $ring['direction']);
        $this->assertSame('902125550000', $ring['did']);
        $this->assertSame('Kemal', $ring['caller']['contact']['display_name']);
        $this->assertSame('', $ring['caller']['name'], '<unknown> is no name');
        $this->assertSame('19000', $this->events[1][1]['agent_extension']);
        $this->assertSame('sales', $this->events[1][1]['queue']);

        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '1700.5', 'DialStatus' => 'ANSWER'], 1010);
        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '1700.4', 'DialStatus' => 'CANCEL'], 1010);
        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '1700.2', 'DialStatus' => 'ANSWER'], 1010);
        $this->assertSame(['call.ringing', 'call.offered', 'call.answered'], $this->names(), 'the Local leg answering is no second answer');

        foreach (['1700.4', '1700.5', '1700.3', '1700.2'] as $uid) {
            $this->feed(['Event' => 'Hangup', 'Uniqueid' => $uid, 'Linkedid' => $L], 1070);
        }
        $this->assertNotContains('call.completed', $this->names(), 'the caller is still there');
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $L, 'Linkedid' => $L], 1070);
        $done = $this->last('call.completed');
        $this->assertSame('answered', $done['outcome']);
        $this->assertSame(10, $done['wait_seconds']);
        $this->assertSame(60, $done['talk_seconds']);
        $this->assertSame('19000', $done['agent_extension']);
        $this->assertSame(0, $this->t->openCalls());
    }

    public function testCallerWhoGivesUpInTheQueue(): void
    {
        $L = '1800.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000002', 'Uniqueid' => $L, 'Linkedid' => $L, 'CallerIDNum' => '02125551111', 'CallerIDName' => 'ACME', 'Exten' => '100'], 2000);
        $this->feed(['Event' => 'QueueCallerJoin', 'Uniqueid' => $L, 'Linkedid' => $L, 'Queue' => 'support']);
        $this->feed(['Event' => 'QueueCallerAbandon', 'Uniqueid' => $L, 'Linkedid' => $L, 'Queue' => 'support']);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $L, 'Linkedid' => $L], 2045);
        $this->assertSame(['call.ringing', 'call.completed'], $this->names());
        $done = $this->last('call.completed');
        $this->assertSame('abandoned', $done['outcome']);
        $this->assertSame(45, $done['wait_seconds']);
        $this->assertNull($done['caller']['contact']);
        $this->assertSame('ACME', $done['caller']['name']);
    }

    public function testOutboundCallAnsweredByTheOtherSide(): void
    {
        $L = '1900.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/19001-webrtc-0000000a', 'Uniqueid' => $L, 'Linkedid' => $L, 'CallerIDNum' => '19001', 'Exten' => '+905321112233'], 3000);
        $this->assertSame([], $this->names(), 'not ringing anyone yet');
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-0000000b', 'Uniqueid' => '1900.2', 'Linkedid' => $L]);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/netgsm-0000000b', 'DestUniqueid' => '1900.2', 'DestExten' => 's'], 3001);
        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '1900.2', 'DialStatus' => 'ANSWER'], 3008);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => '1900.2', 'Linkedid' => $L], 3030);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $L, 'Linkedid' => $L], 3030);
        $this->assertSame(['call.ringing', 'call.answered', 'call.completed'], $this->names(), 'no offer: nobody inside rings');
        $ring = $this->events[0][1];
        $this->assertSame('outbound', $ring['direction']);
        $this->assertSame('19001', $ring['from_extension']);
        $this->assertSame('Kemal', $ring['callee']['contact']['display_name'], 'the dialled number is looked up');
        $this->assertSame('19001', $this->last('call.answered')['agent_extension']);
        $this->assertSame(22, $this->last('call.completed')['talk_seconds']);
    }

    public function testAnsweredAndCompletedNameTheAgent(): void
    {
        $this->t->setExtensionNames(['19000' => 'Jane Doe']);
        $L = '1900.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000030', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '+905321112233', 'Exten' => '902125550000'], 1000);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/19000-sip-00000031', 'DestUniqueid' => '1900.2'], 1001);
        $this->assertSame('', $this->last('call.ringing')['agent_name'], 'nobody has it yet');
        $this->assertSame('Jane Doe', $this->last('call.offered')['agent_name']);
        $this->feed(['Event' => 'DialEnd', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/19000-sip-00000031', 'DestUniqueid' => '1900.2', 'DialStatus' => 'ANSWER'], 1003);
        $this->assertSame('Jane Doe', $this->last('call.answered')['agent_name']);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => '1900.2', 'Linkedid' => $L], 1010);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $L, 'Linkedid' => $L], 1010);
        $this->assertSame('Jane Doe', $this->last('call.completed')['agent_name']);

        // An extension without a user: empty, never another extension's name.
        $M = '1901.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000032', 'Uniqueid' => $M, 'Linkedid' => $M,
            'CallerIDNum' => '+905321112233', 'Exten' => '902125550000'], 1020);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $M, 'Linkedid' => $M, 'DestChannel' => 'PJSIP/19001-sip-00000033', 'DestUniqueid' => '1901.2'], 1021);
        $this->assertSame('19001', $this->last('call.offered')['agent_extension']);
        $this->assertSame('', $this->last('call.offered')['agent_name']);
    }

    public function testInternalCallNobodyAnswers(): void
    {
        $L = '2000.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/19000-sip-0000000c', 'Uniqueid' => $L, 'Linkedid' => $L, 'CallerIDNum' => '19000'], 4000);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/19001-sip-0000000d', 'DestUniqueid' => '2000.2', 'DestExten' => '19001']);
        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '2000.2', 'DialStatus' => 'NOANSWER']);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $L, 'Linkedid' => $L], 4020);
        $this->assertSame(['call.ringing', 'call.offered', 'call.completed'], $this->names());
        $this->assertSame('internal', $this->events[0][1]['direction']);
        $this->assertSame('missed', $this->last('call.completed')['outcome']);
    }

    public function testChannelsNotOnAKnownCallAreIgnored(): void
    {
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => 'x', 'Linkedid' => 'x']);
        $this->feed(['Event' => 'DialEnd', 'Linkedid' => 'y', 'DestUniqueid' => 'z', 'DialStatus' => 'ANSWER']);
        $this->feed(['Event' => 'Newchannel', 'Uniqueid' => 'a']);
        $this->assertSame([], $this->names());
        $this->assertSame(['trunk', 'netgsm'], $this->t->classify('PJSIP/netgsm-0000abcd'));
        $this->assertSame(['ext', '19000'], $this->t->classify('PJSIP/19000-mob-webrtc-0000abcd'));
        $this->assertSame(['ext', '19000'], $this->t->classify('Local/19000@cc-internal-00000001;1'));
        $this->assertSame(['other', ''], $this->t->classify('Local/19000@agents-00000001;1'));
    }

    public function testClickToCallOutboundThroughCcInternal(): void
    {
        $L = '2100.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'Local/19001@cc-internal-00000001;1', 'Uniqueid' => $L, 'Linkedid' => $L, 'Exten' => '+905321112233'], 5000);
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'Local/19001@cc-internal-00000001;2', 'Uniqueid' => '2100.2', 'Linkedid' => $L]);
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/19001-sip-00000002', 'Uniqueid' => '2100.3', 'Linkedid' => $L]);
        // Originating leg rings the agent's own phone first: must not ring/offer/answer prematurely
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => '2100.2', 'Linkedid' => $L, 'DestChannel' => 'PJSIP/19001-sip-00000002', 'DestUniqueid' => '2100.3', 'DestExten' => '19001'], 5001);
        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '2100.3', 'DialStatus' => 'ANSWER'], 5004);
        $this->assertSame([], $this->names(), 'picking up own phone for click-to-call must not fire call.ringing/offered/answered');

        // Now Local;1 dials the external target over the trunk
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000003', 'Uniqueid' => '2100.4', 'Linkedid' => $L]);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/netgsm-00000003', 'DestUniqueid' => '2100.4', 'DestExten' => 's'], 5005);
        $this->assertSame(['call.ringing'], $this->names());
        $ring = $this->events[0][1];
        $this->assertSame('outbound', $ring['direction']);
        $this->assertSame('19001', $ring['from_extension']);
        $this->assertSame('netgsm', $ring['trunk']);
        $this->assertSame('+905321112233', $ring['callee']['number']);
        $this->assertSame('Kemal', $ring['callee']['contact']['display_name']);

        $this->feed(['Event' => 'DialEnd', 'Linkedid' => $L, 'DestUniqueid' => '2100.4', 'DialStatus' => 'ANSWER'], 5012);
        $this->assertSame('19001', $this->last('call.answered')['agent_extension']);

        foreach (['2100.4', '2100.3', '2100.2', $L] as $uid) {
            $this->feed(['Event' => 'Hangup', 'Uniqueid' => $uid, 'Linkedid' => $L], 5040);
        }
        $done = $this->last('call.completed');
        $this->assertSame('answered', $done['outcome']);
        $this->assertSame('19001', $done['from_extension']);
        $this->assertSame(0, $this->t->openCalls());
    }

    public function testTransferHangupWithChangedLinkedidAndStaleCleanup(): void
    {
        $L1 = '2200.1';
        $L2 = '2300.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000010', 'Uniqueid' => $L1, 'Linkedid' => $L1, 'CallerIDNum' => '+905321112233', 'Exten' => '100'], 6000);
        // Missing Uniqueid on Newchannel must not throw warning
        $this->feed(['Event' => 'Newchannel', 'Linkedid' => $L1], 6001);
        // Simulate attended transfer: Hangup arrives with L1's Uniqueid under new Linkedid L2
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $L1, 'Linkedid' => $L2], 6015);
        $this->assertContains('call.completed', $this->names());
        $this->assertSame(0, $this->t->openCalls());

        // Stale call purged on idle purgeStale() and reset() clears open calls
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000011', 'Uniqueid' => '2400.1', 'Linkedid' => '2400.1', 'CallerIDNum' => '0212'], 7000);
        $this->assertSame(1, $this->t->openCalls());
        $this->t->purgeStale(7000 + 43201);
        $this->assertSame(0, $this->t->openCalls());

        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000012', 'Uniqueid' => '2500.1', 'Linkedid' => '2500.1', 'CallerIDNum' => '0212'], 8000);
        $this->assertSame(1, $this->t->openCalls());
        $this->t->reset();
        $this->assertSame(0, $this->t->openCalls());
    }
    public function testBrowserNoticesFollowDirectCallAndDoNotDuplicateRingingEndpoints(): void
    {
        $id = '2500.1';
        $callId = hash('sha256', $id);
        $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $id, 'Linkedid' => $id, 'Channel' => 'PJSIP/netgsm-00000001']);
        foreach (['2500.2', '2500.3'] as $leg) {
            $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $leg, 'Linkedid' => $id]);
            $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $id, 'Linkedid' => $id,
                'DestUniqueid' => $leg, 'DestChannel' => 'PJSIP/19000-webrtc-00000001']);
        }
        $this->assertSame([['extension' => '19000', 'event' => 'call-ringing', 'call_id' => $callId]],
            $this->t->takeBrowserNotices());
        foreach (['2500.2', '2500.3'] as $leg) {
            $this->feed(['Event' => 'DialEnd', 'Uniqueid' => $id, 'Linkedid' => $id,
                'DestUniqueid' => $leg, 'DialStatus' => 'NOANSWER']);
            $this->feed(['Event' => 'Hangup', 'Uniqueid' => $leg, 'Linkedid' => $id]);
        }
        $this->assertSame([['extension' => '19000', 'event' => 'call-ring-ended', 'call_id' => $callId]],
            $this->t->takeBrowserNotices());
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $id, 'Linkedid' => $id]);
        $this->assertSame([['extension' => '19000', 'event' => 'missed-call', 'call_id' => $callId]],
            $this->t->takeBrowserNotices());
    }

    public function testBrowserNoticesCloseOffersWhenAnotherExtensionAnswers(): void
    {
        $id = '2600.1';
        $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $id, 'Linkedid' => $id, 'Channel' => 'PJSIP/netgsm-00000002']);
        foreach (['2600.2' => '19000', '2600.3' => '19001'] as $leg => $extension) {
            $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $leg, 'Linkedid' => $id]);
            $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $id, 'Linkedid' => $id,
                'DestUniqueid' => $leg, 'DestChannel' => "PJSIP/{$extension}-sip-00000002"]);
        }
        $this->assertSame(['19000', '19001'], array_column($this->t->takeBrowserNotices(), 'extension'));
        $this->feed(['Event' => 'DialEnd', 'Uniqueid' => $id, 'Linkedid' => $id, 'DestUniqueid' => '2600.3', 'DialStatus' => 'ANSWER']);
        $closed = $this->t->takeBrowserNotices();
        $this->assertSame(['call-ring-ended', 'call-ring-ended'], array_column($closed, 'event'));
        $this->assertSame(['19001', '19000'], array_column($closed, 'extension'));
        foreach (['2600.2', '2600.3', $id] as $leg) {
            $this->feed(['Event' => 'Hangup', 'Uniqueid' => $leg, 'Linkedid' => $id]);
        }
        $this->assertSame([], $this->t->takeBrowserNotices());
    }

    public function testAnUnansweredQueueCallDoesNotMarkItsAgentAsMissed(): void
    {
        $id = '2700.1';
        $leg = '2700.2';
        $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $id, 'Linkedid' => $id, 'Channel' => 'PJSIP/netgsm-00000003']);
        $this->feed(['Event' => 'QueueCallerJoin', 'Uniqueid' => $id, 'Linkedid' => $id, 'Queue' => 'sales']);
        $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $leg, 'Linkedid' => $id]);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $id, 'Linkedid' => $id, 'DestUniqueid' => $leg, 'DestChannel' => 'PJSIP/19000-sip-00000003']);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $leg, 'Linkedid' => $id]);
        $this->feed(['Event' => 'Hangup', 'Uniqueid' => $id, 'Linkedid' => $id]);
        $this->assertSame(['call-ringing', 'call-ring-ended'], array_column($this->t->takeBrowserNotices(), 'event'));
    }

    public function testBrowserNoticesAcceptTwoToEightDigitExtensionsOnly(): void
    {
        $id = '2800.1';
        $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $id, 'Linkedid' => $id, 'Channel' => 'PJSIP/netgsm-00000004']);
        foreach ([['2800.2', '10'], ['2800.3', '12345678'], ['2800.4', '9'], ['2800.5', '123456789']] as [$leg, $ext]) {
            $this->feed(['Event' => 'Newchannel', 'Uniqueid' => $leg, 'Linkedid' => $id]);
            $this->feed([
                'Event' => 'DialBegin',
                'Uniqueid' => $id,
                'Linkedid' => $id,
                'DestUniqueid' => $leg,
                'DestChannel' => "PJSIP/{$ext}-sip-00000001",
            ]);
        }
        $notices = $this->t->takeBrowserNotices();
        $this->assertSame(['10', '12345678'], array_column($notices, 'extension'));
    }

    public function testInboundRingingWaitsForTheRoutedDidOfACallWithoutOne(): void
    {
        $L = '1800.1';
        // A registration trunk: the request line is "s", the DID came in the To header.
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000010', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '05321112233', 'CallerIDName' => '', 'Exten' => 's'], 1000);
        $this->assertSame([], $this->names(), 'call.ringing waits for the dialplan');
        $this->feed(['Event' => 'UserEvent', 'UserEvent' => 'AiPBXInbound', 'Channel' => 'PJSIP/netgsm-00000010', 'Uniqueid' => $L,
            'Linkedid' => $L, 'Did' => '902125550000', 'Caller' => '+905321112233'], 1000);
        $this->assertSame(['call.ringing'], $this->names());
        $ring = $this->last('call.ringing');
        $this->assertSame('902125550000', $ring['did'], 'the DID the call is routed by, not "s"');
        $this->assertSame('+905321112233', $ring['caller']['number'], 'the caller after the trunk\'s rules');
        $this->assertSame('Kemal', $ring['caller']['contact']['display_name'], 'looked up again with the normalised number');

        $this->feed(['Event' => 'Hangup', 'Channel' => 'PJSIP/netgsm-00000010', 'Uniqueid' => $L, 'Linkedid' => $L], 1004);
        $this->assertSame('902125550000', $this->last('call.completed')['did']);
    }

    public function testACallWithNoDidAnywhereKeepsTheRequestLine(): void
    {
        $L = '1801.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000011', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '05321112233', 'Exten' => 's'], 1000);
        $this->feed(['Event' => 'UserEvent', 'UserEvent' => 'AiPBXInbound', 'Uniqueid' => $L, 'Linkedid' => $L, 'Did' => '', 'Caller' => '05321112233'], 1000);
        $this->assertSame(['call.ringing'], $this->names(), 'sent at once, no timeout');
        $this->assertSame('s', $this->last('call.ringing')['did']);
    }

    public function testWithoutTheUserEventRingingGoesOutAfterTheGraceTime(): void
    {
        $L = '1802.1';
        // A trunk with a custom context: AiPBX's inbound dialplan, and its user event, never run.
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000012', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '05321112233', 'Exten' => '902125550000'], 1000);
        $this->assertSame([], $this->t->tick(1000 + CallEventTracker::RINGING_GRACE_SECONDS - 1));
        $due = $this->t->tick(1000 + CallEventTracker::RINGING_GRACE_SECONDS);
        $this->assertSame(['call.ringing'], array_column($due, 0));
        $this->assertSame('902125550000', $due[0][1]['did']);
        $this->assertSame([], $this->t->tick(1010), 'only once');
    }

    public function testWithoutTheUserEventRingingStillComesBeforeTheOfferAndTheEnd(): void
    {
        $L = '1803.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000013', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '05321112233', 'Exten' => '902125550000'], 1000);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/19000-sip-00000014', 'DestUniqueid' => '1803.2'], 1000);
        $this->assertSame(['call.ringing', 'call.offered'], $this->names());

        // A blocked caller is hung up before the event: ringing, then completed, as before.
        $B = '1804.1';
        $this->events = [];
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000015', 'Uniqueid' => $B, 'Linkedid' => $B,
            'CallerIDNum' => '05329998877', 'Exten' => '902125550000'], 1000);
        $this->feed(['Event' => 'Hangup', 'Channel' => 'PJSIP/netgsm-00000015', 'Uniqueid' => $B, 'Linkedid' => $B], 1000);
        $this->assertSame(['call.ringing', 'call.completed'], $this->names());
        $this->assertSame('missed', $this->last('call.completed')['outcome']);
    }

    public function testUserEventValuesAreCheckedAndOtherUserEventsIgnored(): void
    {
        $L = '1805.1';
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/netgsm-00000016', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '05321112233', 'Exten' => '902125550000'], 1000);
        $this->feed(['Event' => 'UserEvent', 'UserEvent' => 'SomethingElse', 'Uniqueid' => $L, 'Linkedid' => $L, 'Did' => '111'], 1000);
        $this->assertSame([], $this->names(), 'another user event is not ours');
        $this->feed(['Event' => 'UserEvent', 'UserEvent' => 'AiPBXInbound', 'Uniqueid' => $L, 'Linkedid' => $L,
            'Did' => "9021<script>", 'Caller' => "x\ny"], 1000);
        $ring = $this->last('call.ringing');
        $this->assertSame('902125550000', $ring['did'], 'a value that is not a number is not taken');
        $this->assertSame('05321112233', $ring['caller']['number']);
    }

    public function testOutboundCalleeIsTheNumberAfterTheRoute(): void
    {
        $L = '1806.1';
        // The phone dials 9 + the number; the route strips the 9.
        $this->feed(['Event' => 'Newchannel', 'Channel' => 'PJSIP/19000-sip-00000020', 'Uniqueid' => $L, 'Linkedid' => $L,
            'CallerIDNum' => '19000', 'Exten' => '905321112233'], 1000);
        $this->feed(['Event' => 'UserEvent', 'UserEvent' => 'AiPBXOutbound', 'Uniqueid' => $L, 'Linkedid' => $L, 'Number' => '+905321112233'], 1000);
        $this->feed(['Event' => 'DialBegin', 'Uniqueid' => $L, 'Linkedid' => $L, 'DestChannel' => 'PJSIP/netgsm-00000021',
            'DestUniqueid' => '1806.2', 'Exten' => '905321112233', 'DestExten' => 's'], 1001);
        $ring = $this->last('call.ringing');
        $this->assertSame('outbound', $ring['direction']);
        $this->assertSame('+905321112233', $ring['callee']['number']);
        $this->assertSame('Kemal', $ring['callee']['contact']['display_name']);
    }
}
