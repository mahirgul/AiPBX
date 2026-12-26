import test from 'node:test';
import assert from 'node:assert/strict';
import { fakeElement, loadScripts } from './harness.mjs';

function loadPhoneHarness(opts = {}) {
    const elements = {
        'header-idle-controls': fakeElement(),
        'header-incoming-controls': fakeElement(),
        'header-active-controls': fakeElement(),
        'header-phone-state': fakeElement(),
        'header-status-text': fakeElement(),
        'header-status-dot': fakeElement(),
        'header-phone-status-pill': fakeElement(),
        'header-call-timer': fakeElement(),
        'header-phone-drawer-call': fakeElement(),
        'header-phone-drawer-video-call': fakeElement(),
        'header-video-call-btn': fakeElement(),
        'header-quick-dial-input': fakeElement(),
        'headerSoftphoneDrawer': fakeElement(),
        'my-phone-webrtc-text': fakeElement(),
        'my-phone-webrtc-pill': fakeElement(),
    };
    elements['header-idle-controls'].style.display = 'flex';
    elements['header-incoming-controls'].style.display = 'none';
    elements['header-active-controls'].style.display = 'none';
    elements['header-quick-dial-input'].value = '';
    elements['headerSoftphoneDrawer'].style.display = 'none';

    const quickDialCalls = [];
    const intervals = [];
    let nowMs = 1_700_000_000_000;
    const FakeDate = class extends Date {
        static now() { return nowMs; }
    };

    const ctx = loadScripts(['header_phone.js'], {
        elements,
        globals: {
            Date: FakeDate,
            CURRENT_USER_EXT: '1001',
            VIDEO_CALLS: { enabled: opts.videoEnabled ?? true },
            headerSipRegistered: true,
            headerJsSipSession: null,
            headerConsult: null,
            headerIsOnHold: false,
            headerCallInProgress: false,
            headerIncomingVideo: false,
            _headerCallRinging: false,
            _headerCallerCardSeq: 0,
            headerPhoneDigits: '',
            setInterval: (fn, ms) => { intervals.push({ fn, ms, cleared: false }); return intervals.length; },
            clearInterval: id => { if (intervals[id - 1]) intervals[id - 1].cleared = true; },
            initHeaderWebRTCPhone() {},
            applyRingVolume() {},
            applySavedSpeakerDevice() {},
            syncAgentAutoLogin() {},
            headerQuickDialCall(withVideo) { quickDialCalls.push(!!withVideo); },
        },
    });

    return {
        ctx,
        elements,
        intervals,
        quickDialCalls,
        advanceMs(delta) { nowMs += delta; },
    };
}

test('SIP re-registration and reconnect events never hide active WebRTC call controls (#264)', () => {
    const { ctx, elements } = loadPhoneHarness();
    ctx.headerJsSipSession = {
        direction: 'outgoing',
        isEnded: () => false,
        isEstablished: () => true,
    };

    ctx.updateHeaderPhoneStatus('in_call', 'var(--success)');
    assert.equal(elements['header-active-controls'].style.display, 'flex');
    assert.equal(elements['header-idle-controls'].style.display, 'none');
    assert.equal(ctx.headerPhoneCurrentState, 'in_call');
    assert.equal(ctx.headerHasActiveCall(), true);

    // Simulate WS drop -> reconnect -> re-register mid-call
    ctx.headerSipRegistered = false;
    ctx.updateHeaderPhoneStatus('offline', 'var(--danger)');
    assert.equal(elements['header-active-controls'].style.display, 'flex');
    assert.equal(elements['header-idle-controls'].style.display, 'none');
    assert.equal(ctx.headerPhoneCurrentState, 'in_call');

    ctx.updateHeaderPhoneStatus('connecting', 'var(--warning)');
    assert.equal(elements['header-active-controls'].style.display, 'flex');
    assert.equal(elements['header-idle-controls'].style.display, 'none');

    ctx.headerSipRegistered = true;
    ctx.updateHeaderPhoneStatus('online', 'var(--success)');
    assert.equal(elements['header-active-controls'].style.display, 'flex');
    assert.equal(elements['header-idle-controls'].style.display, 'none');
    assert.equal(ctx.headerPhoneCurrentState, 'in_call');
    assert.equal(elements['my-phone-webrtc-text'].textContent, 'js.phone.online');
});

test('syncHeaderCallControls restores active call bar after SPA navigation', () => {
    const { ctx, elements } = loadPhoneHarness();
    ctx.headerJsSipSession = {
        direction: 'incoming',
        isEnded: () => false,
        isEstablished: () => true,
    };
    ctx.updateHeaderPhoneStatus('in_call', 'var(--success)');

    // Simulate controls accidentally hidden
    elements['header-active-controls'].style.display = 'none';
    elements['header-idle-controls'].style.display = 'flex';

    ctx.syncHeaderCallControls();
    assert.equal(elements['header-active-controls'].style.display, 'flex');
    assert.equal(elements['header-idle-controls'].style.display, 'none');
});

test('call duration timer formats MM:SS / HH:MM:SS, stays idempotent across accepted+confirmed, and resets on hangup', () => {
    const { ctx, elements, intervals, advanceMs } = loadPhoneHarness();

    assert.equal(ctx.formatHeaderCallDuration(0), '00:00');
    assert.equal(ctx.formatHeaderCallDuration(5), '00:05');
    assert.equal(ctx.formatHeaderCallDuration(65), '01:05');
    assert.equal(ctx.formatHeaderCallDuration(3661), '01:01:01');

    ctx.headerJsSipSession = {
        direction: 'outgoing',
        isEnded: () => false,
        isEstablished: () => false,
    };

    // Dialing shows 00:00 standby without ticking
    ctx.updateHeaderPhoneStatus('calling', 'var(--warning)');
    assert.equal(elements['header-call-timer'].textContent, '00:00');
    assert.equal(elements['header-call-timer'].classList.contains('is-live'), false);
    assert.equal(intervals.length, 0);

    // Accepted starts timer
    ctx.headerJsSipSession.isEstablished = () => true;
    ctx.updateHeaderPhoneStatus('in_call', 'var(--success)');
    assert.equal(elements['header-call-timer'].textContent, '00:00');
    assert.equal(elements['header-call-timer'].classList.contains('is-live'), true);
    assert.equal(intervals.length, 1);

    // 75 seconds pass; confirmed fires again -> must NOT reset start time or spawn a second interval
    advanceMs(75_000);
    ctx.updateHeaderPhoneStatus('in_call', 'var(--success)');
    assert.equal(elements['header-call-timer'].textContent, '01:15');
    assert.equal(intervals.length, 1);

    // Hangup resets UI, clears timer interval, restores idle bar
    ctx.headerPhoneResetUI();
    assert.equal(elements['header-call-timer'].textContent, '00:00');
    assert.equal(elements['header-call-timer'].classList.contains('is-live'), false);
    assert.equal(intervals[0].cleared, true);
    assert.equal(elements['header-idle-controls'].style.display, 'flex');
    assert.equal(elements['header-active-controls'].style.display, 'none');
    assert.equal(ctx.headerHasActiveCall(), false);
});

test('PBX AMI call state resets cleanly on hangup', () => {
    const { ctx, elements } = loadPhoneHarness();
    ctx.updateHeaderPhoneStatus('in_call_pbx', 'var(--success)');
    assert.equal(ctx.headerHasActiveCall(), true);
    assert.equal(ctx.headerHasLiveWebRtcSession(), false);
    assert.equal(elements['header-active-controls'].style.display, 'flex');

    // Background registered event must not hide PBX call controls either
    ctx.updateHeaderPhoneStatus('online', 'var(--success)');
    assert.equal(elements['header-active-controls'].style.display, 'flex');

    ctx.headerPhoneResetUI();
    assert.equal(ctx.headerHasActiveCall(), false);
    assert.equal(elements['header-idle-controls'].style.display, 'flex');
    assert.equal(elements['header-active-controls'].style.display, 'none');
});

test('keypad drawer supports separate voice and video call buttons and respects video/call state', () => {
    const { ctx, elements, quickDialCalls } = loadPhoneHarness({ videoEnabled: true });

    // Opening drawer while idle shows both voice and video buttons when video is enabled
    ctx.toggleHeaderSoftphoneDrawer();
    assert.equal(elements['headerSoftphoneDrawer'].style.display, 'flex');
    assert.equal(elements['header-phone-drawer-call'].style.display, '');
    assert.equal(elements['header-phone-drawer-video-call'].style.display, '');

    // Voice call button dials audio and closes drawer
    elements['header-quick-dial-input'].value = '2001';
    ctx.headerPhoneDrawerCall(false);
    assert.deepEqual(quickDialCalls, [false]);
    assert.equal(elements['headerSoftphoneDrawer'].style.display, 'none');

    // Video call button dials with video and closes drawer
    ctx.toggleHeaderSoftphoneDrawer();
    elements['header-quick-dial-input'].value = '2002';
    ctx.headerPhoneDrawerCall(true);
    assert.deepEqual(quickDialCalls, [false, true]);
    assert.equal(elements['headerSoftphoneDrawer'].style.display, 'none');

    // During an active call, both drawer call buttons hide (DTMF-only mode)
    ctx.updateHeaderPhoneStatus('in_call_pbx', 'var(--success)');
    assert.equal(elements['header-phone-drawer-call'].style.display, 'none');
    assert.equal(elements['header-phone-drawer-video-call'].style.display, 'none');

    // After hangup, both restore
    ctx.headerPhoneResetUI();
    assert.equal(elements['header-phone-drawer-call'].style.display, '');
    assert.equal(elements['header-phone-drawer-video-call'].style.display, '');

    // Switching to SIP mode hides both topbar and drawer video buttons
    ctx.localStorage.setItem('phone_mode', 'sip');
    ctx.updateHeaderPhoneModeUI();
    assert.equal(elements['header-phone-drawer-video-call'].style.display, 'none');
    assert.equal(elements['header-video-call-btn'].style.display, 'none');

    // Even if called directly while video is disallowed, video flag downgrades to false
    elements['header-quick-dial-input'].value = '2003';
    ctx.headerPhoneDrawerCall(true);
    assert.deepEqual(quickDialCalls, [false, true, false]);
});

test('keypad drawer hides video call button when server video calls are disabled', () => {
    const { ctx, elements, quickDialCalls } = loadPhoneHarness({ videoEnabled: false });
    ctx.toggleHeaderSoftphoneDrawer();
    assert.equal(elements['header-phone-drawer-call'].style.display, '');
    assert.equal(elements['header-phone-drawer-video-call'].style.display, 'none');

    elements['header-quick-dial-input'].value = '2004';
    ctx.headerPhoneDrawerCall(true);
    assert.deepEqual(quickDialCalls, [false]);
});
