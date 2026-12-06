<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/asterisk_helper.php';

/**
 * One `pjsip show endpoints` snapshot, one endpoint-key convention.
 *
 * My Phone, the browser phone and the mobile directory used to build
 * "3001-sip" / "3001-webrtc" / "3001-mob-webrtc" keys by hand. They keep
 * their own labels and priority; only the raw lookup is shared.
 */
final class AsteriskHelperPresenceTest extends TestCase
{
    private const SNAPSHOT = [
        '3001-sip' => 'Not in use',
        '3001-webrtc' => 'In use',
        '3001-mob-webrtc' => 'Unavailable',
        '3002-sip' => 'Ringing',
    ];

    public function testTheSnapshotIsResolvedToTheThreeUserEndpoints(): void
    {
        $this->assertSame([
            'sip' => 'Not in use',
            'webrtc' => 'In use',
            'mobile' => 'Unavailable',
            'available' => true,
        ], AsteriskHelper::endpointStatuses(self::SNAPSHOT, '3001'));

        // A known user with no registered device: the data source is up, the
        // endpoints are simply absent (callers decide between offline/unknown).
        $this->assertSame([
            'sip' => null, 'webrtc' => null, 'mobile' => null, 'available' => true,
        ], AsteriskHelper::endpointStatuses(self::SNAPSHOT, '3999'));
        $this->assertNull(AsteriskHelper::endpointStatuses(self::SNAPSHOT, ' ')['sip']);
    }

    public function testAnEmptySnapshotMeansTheDataSourceIsUnavailable(): void
    {
        $this->assertFalse(AsteriskHelper::endpointStatuses([], '3001')['available']);
        $this->assertNull(AsteriskHelper::endpointStatuses([], '3001')['webrtc']);
    }

    public function testRawStatesAreClassifiedTheSameWayEverywhere(): void
    {
        $expected = [
            'Not in use' => 'idle',
            'In use' => 'busy',
            'Ring+InUse' => 'busy',
            'Busy' => 'busy',
            'On hold' => 'busy',
            'Unavailable' => 'down',
            'Unreachable' => 'down',
            'Ringing' => 'unknown',   // the browser checks "Ringing" on the raw value
        ];
        foreach ($expected as $raw => $class) {
            $this->assertSame($class, AsteriskHelper::classifyStatus($raw), $raw);
        }
        $this->assertNull(AsteriskHelper::classifyStatus(''));
        $this->assertNull(AsteriskHelper::classifyStatus(null));
    }

    public function testMyPhoneShowsOnlyTheIdleStateAsOnline(): void
    {
        $this->assertTrue(AsteriskHelper::isEndpointIdle('Not in use'));
        $this->assertTrue(AsteriskHelper::isEndpointIdle('not in use'));
        // Registered but currently on a call: the directory/browser show it as
        // online, My Phone deliberately shows the idle state only.
        $this->assertFalse(AsteriskHelper::isEndpointIdle('In use'));
        $this->assertFalse(AsteriskHelper::isEndpointIdle('Unavailable'));
        $this->assertFalse(AsteriskHelper::isEndpointIdle(''));
        $this->assertFalse(AsteriskHelper::isEndpointIdle(null));
    }
}
