import test from 'node:test';
import assert from 'node:assert/strict';
import { fakeElement, loadScripts } from './harness.mjs';

function loadAudioUnlockHarness({ playMode = 'resolve', initialVolume = 0.8, initialMuted = false } = {}) {
    const playSnapshots = [];
    let pauseCount = 0;
    let resolvePendingPlay = null;
    const clickHandlers = [];

    class FakeAudio {
        constructor(src) {
            this.src = src;
            this.loop = false;
            this.volume = initialVolume;
            this.muted = initialMuted;
            this.paused = true;
            this.currentTime = 0;
        }
        play() {
            playSnapshots.push({ volume: this.volume, muted: this.muted });
            this.paused = false;
            if (playMode === 'throw') {
                this.paused = true;
                throw new Error('autoplay blocked');
            }
            if (playMode === 'sync') {
                return undefined;
            }
            if (playMode === 'reject') {
                this.paused = true;
                return Promise.reject(new Error('NotAllowedError'));
            }
            if (playMode === 'pending') {
                return new Promise((resolve) => { resolvePendingPlay = resolve; });
            }
            return Promise.resolve();
        }
        pause() {
            pauseCount++;
            this.paused = true;
        }
    }

    const remoteAudio = fakeElement();
    remoteAudio.play = () => Promise.resolve();

    const ctx = loadScripts(['header_phone_sip.js', 'header_phone_call.js'], {
        globals: {
            Audio: FakeAudio,
            Notification: { permission: 'denied' },
            navigator: {},
            setInterval: () => 1,
            clearInterval: () => {},
            CustomEvent: class CustomEvent { constructor(t, o) { this.type = t; this.detail = o?.detail; } },
            document: {
                hidden: false,
                getElementById: (id) => (id === 'globalRemoteAudio' ? remoteAudio : null),
                querySelectorAll: () => [],
                addEventListener(type, fn) {
                    if (type === 'click') clickHandlers.push(fn);
                },
                removeEventListener() {},
                dispatchEvent() {},
            },
        },
    });

    assert.ok(clickHandlers.length >= 1, 'expected one-time click unlock handler');
    return {
        ctx,
        triggerFirstClick: () => clickHandlers[0](),
        playSnapshots,
        getPauseCount: () => pauseCount,
        resolvePending: () => { if (resolvePendingPlay) resolvePendingPlay(); },
    };
}

test('first-click audio unlock plays ringer silently and restores volume & muted on resolve (#332)', async () => {
    const { ctx, triggerFirstClick, playSnapshots, getPauseCount } = loadAudioUnlockHarness({
        playMode: 'resolve',
        initialVolume: 0.75,
        initialMuted: false,
    });

    triggerFirstClick();
    assert.equal(playSnapshots.length, 1);
    assert.deepEqual(playSnapshots[0], { volume: 0, muted: true });

    await new Promise((r) => setImmediate(r));
    assert.equal(getPauseCount(), 1);
    assert.equal(ctx.ringerAudio.currentTime, 0);
    assert.equal(ctx.ringerAudio.volume, 0.75);
    assert.equal(ctx.ringerAudio.muted, false);
});

test('first-click audio unlock restores volume & muted when play rejects, returns sync, or throws (#332)', async () => {
    for (const playMode of ['reject', 'sync', 'throw']) {
        const { ctx, triggerFirstClick, playSnapshots } = loadAudioUnlockHarness({
            playMode,
            initialVolume: 0.65,
            initialMuted: false,
        });
        assert.doesNotThrow(() => triggerFirstClick());
        await new Promise((r) => setImmediate(r));
        assert.equal(playSnapshots.length, 1);
        assert.deepEqual(playSnapshots[0], { volume: 0, muted: true });
        assert.equal(ctx.ringerAudio.volume, 0.65, `volume must restore on ${playMode}`);
        assert.equal(ctx.ringerAudio.muted, false, `muted must restore on ${playMode}`);
    }
});

test('incoming call during pending unlock plays audibly and is never paused by unlock completion (#332)', async () => {
    const { ctx, triggerFirstClick, playSnapshots, getPauseCount, resolvePending } = loadAudioUnlockHarness({
        playMode: 'pending',
        initialVolume: 0.85,
        initialMuted: false,
    });

    triggerFirstClick();
    assert.deepEqual(playSnapshots[0], { volume: 0, muted: true });

    // Real incoming call arrives before unlock promise resolves
    ctx._headerCallRinging = true;
    ctx.playRingtone();
    assert.equal(playSnapshots.length, 2);
    assert.deepEqual(playSnapshots[1], { volume: 0.85, muted: false });

    // Earlier unlock promise finishes — must NOT pause or mute the live call ringtone
    resolvePending();
    await new Promise((r) => setImmediate(r));
    assert.equal(getPauseCount(), 0);
    assert.equal(ctx.ringerAudio.volume, 0.85);
    assert.equal(ctx.ringerAudio.muted, false);
    assert.equal(ctx.ringerAudio.paused, false);
});

test('first click while already ringing leaves live ringtone untouched (#332)', () => {
    const { ctx, triggerFirstClick, playSnapshots, getPauseCount } = loadAudioUnlockHarness({
        playMode: 'resolve',
        initialVolume: 0.9,
        initialMuted: false,
    });
    ctx._headerCallRinging = true;
    ctx.ringerAudio.paused = false;

    triggerFirstClick();
    assert.equal(playSnapshots.length, 0);
    assert.equal(getPauseCount(), 0);
    assert.equal(ctx.ringerAudio.volume, 0.9);
    assert.equal(ctx.ringerAudio.muted, false);
});
