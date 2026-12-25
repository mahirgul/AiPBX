#!/usr/bin/env node
// Verifies WebPhone transfer, hold, busy guard, and attended consultation flows
// against a live AiPBX Asterisk WebSocket (#189, #191, #192, #193, #194):
//   1. Hold / Unhold settles via hold & unhold SIP signaling (#191)
//   2. Second incoming call while in a call is rejected with 486 Busy Here (#193, #194)
//   3. Blind transfer to non-existent target -> 202 + NOTIFY 404, call stays alive (#189)
//   4. Attended consult to non-existent target -> fails fast, unholds caller cleanly (#192)
//   5. Attended consult to valid extension -> Back to caller resumes original call (#192)
//   6. Attended consult to valid extension -> Complete (REFER + Replaces + Contact)
//      receives NOTIFY 200 OK and bridges A <-> C while B drops both legs (#192)
//   7. Blind transfer to valid extension connects caller to target (#189)
//
// Usage:
//   NODE_TLS_REJECT_UNAUTHORIZED=0 node scripts/e2e/webphone_transfer.mjs <host> <extA> <extB> <extC> <sipPass> [missingExt]

import fs from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const [host, extA, extB, extC, sipPass, missingExt = '9999'] = process.argv.slice(2);
if (!host || !extA || !extB || !extC || !sipPass) {
    console.error('usage: webphone_transfer.mjs <host> <extA> <extB> <extC> <sipPass> [missingExt]');
    process.exit(2);
}

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const require = createRequire(import.meta.url);
const JsSIP = require(resolve(root, 'web/assets/js/jssip.min.js'));

const FAKE_SDP = (ip = '127.0.0.1') => [
    'v=0',
    `o=- ${Date.now()} 2 IN IP4 ${ip}`,
    's=-',
    't=0 0',
    'a=group:BUNDLE 0',
    'a=msid-semantic: WMS',
    'm=audio 49170 UDP/TLS/RTP/SAVPF 111 0 8 101',
    `c=IN IP4 ${ip}`,
    'a=rtcp:9 IN IP4 0.0.0.0',
    'a=ice-ufrag:testufrag1234',
    'a=ice-pwd:testpassword1234567890abcd',
    'a=ice-options:trickle',
    'a=fingerprint:sha-256 00:11:22:33:44:55:66:77:88:99:AA:BB:CC:DD:EE:FF:00:11:22:33:44:55:66:77:88:99:AA:BB:CC:DD:EE:FF',
    'a=setup:actpass',
    'a=mid:0',
    'a=sendrecv',
    'a=rtcp-mux',
    'a=rtpmap:111 opus/48000/2',
    'a=rtpmap:0 PCMU/8000',
    'a=rtpmap:8 PCMA/8000',
    'a=rtpmap:101 telephone-event/8000',
    'a=fmtp:101 0-16',
    ''
].join('\r\n');

class FakeRTCPeerConnection {
    constructor() {
        this.iceGatheringState = 'complete';
        this.iceConnectionState = 'connected';
        this.signalingState = 'stable';
        this.localDescription = null;
        this.remoteDescription = null;
    }
    addEventListener(type, fn) { if (type === 'icegatheringstatechange') setTimeout(() => fn(), 10); }
    removeEventListener() {}
    addTrack() {}
    addStream() {}
    getLocalStreams() { return []; }
    getRemoteStreams() { return []; }
    getSenders() { return []; }
    getReceivers() { return []; }
    async addIceCandidate() {}
    close() {}
    async createOffer() { return { type: 'offer', sdp: FAKE_SDP() }; }
    async createAnswer() { return { type: 'answer', sdp: FAKE_SDP().replace('a=setup:actpass', 'a=setup:active') }; }
    async setLocalDescription(d) {
        this.localDescription = d;
        if (typeof this.onicecandidate === 'function') setTimeout(() => this.onicecandidate({ candidate: null }), 10);
    }
    async setRemoteDescription(d) { this.remoteDescription = d; }
}

globalThis.RTCPeerConnection = FakeRTCPeerConnection;
globalThis.RTCSessionDescription = class { constructor(o) { Object.assign(this, o); } };
globalThis.window = {
    location: { hostname: host },
    navigator: { mediaDevices: { getUserMedia: async () => ({ getTracks: () => [], getAudioTracks: () => [] }) } },
    RTCPeerConnection: FakeRTCPeerConnection,
};
Object.defineProperty(globalThis, 'navigator', { value: globalThis.window.navigator, configurable: true });
globalThis.document = { createElement: () => ({}), getElementById: () => null };

function createPhone(ext) {
    const socket = new JsSIP.WebSocketInterface(`wss://${host}/ws`);
    const ua = new JsSIP.UA({
        sockets: [socket],
        uri: `sip:${ext}-webrtc@${host}`,
        authorization_user: `${ext}-webrtc`,
        password: sipPass,
        register: true,
        contact_uri: `sip:${ext}-webrtc@192.0.2.1;transport=ws`,
    });
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error(`${ext} register timeout`)), 10000);
        ua.on('registered', () => { clearTimeout(timer); resolve(ua); });
        ua.on('registrationFailed', (e) => { clearTimeout(timer); reject(new Error(`${ext} reg failed: ${e.cause}`)); });
        ua.start();
    });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const fakeStream = { getTracks: () => [], getAudioTracks: () => [], getVideoTracks: () => [] };
let failures = 0;
const assert = (ok, msg, extra = '') => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}${extra ? ' :: ' + extra : ''}`);
    if (!ok) failures++;
};

async function waitUntil(pred, timeoutMs = 8000, stepMs = 150) {
    const end = Date.now() + timeoutMs;
    while (Date.now() < end) {
        if (pred()) return true;
        await sleep(stepMs);
    }
    return !!pred();
}

// Static contract checks on web UI
const hpSrc = [
    'web/assets/js/header_phone.js',
    'web/assets/js/header_phone_sip.js',
    'web/assets/js/header_phone_call.js',
    'web/assets/js/header_phone_transfer.js',
].map((rel) => fs.readFileSync(resolve(root, rel), 'utf8')).join('\n');
assert(hpSrc.includes('@192.0.2.1;transport=ws'), 'header_phone.js sets literal contact_uri to avoid Asterisk .invalid DNS errors');
assert(hpSrc.includes('extraHeaders: contact ? ["Contact: " + contact] : []'), 'header_phone.js sends Contact header on REFER');
assert(hpSrc.includes('failed: (e) => {'), 'header_phone.js handles ReferSubscriber failed NOTIFY events');
assert(hpSrc.includes('headerSetHoldBusy') && hpSrc.includes(', onDone)'), 'header_phone.js locks hold button until JsSIP re-offer callback settles (#191)');
assert(hpSrc.includes('status_code: 486, reason_phrase: "Busy Here"'), 'header_phone.js rejects second call with 486 (#194)');
assert(hpSrc.includes('function headerConsultComplete()') && hpSrc.includes('replaces: replaces'), 'header_phone.js includes attended transfer (#192)');

const uaA = await createPhone(extA);
const uaB = await createPhone(extB);
const uaC = await createPhone(extC);

let onBIncoming = null;
let onCIncoming = null;
let bBusyCount = 0;
uaB.on('newRTCSession', (e) => { if (e.originator === 'remote' && onBIncoming) onBIncoming(e.session); });
uaC.on('newRTCSession', (e) => { if (e.originator === 'remote' && onCIncoming) onCIncoming(e.session); });

async function establishCall(callerUA, calleeExt, setCalleeSession) {
    let calleeSess = null;
    const prevHandler = calleeExt === extB ? onBIncoming : onCIncoming;
    const setter = (s) => {
        if (calleeSess && !calleeSess.isEnded()) {
            bBusyCount++;
            try { s.terminate({ status_code: 486, reason_phrase: 'Busy Here' }); } catch {}
            return;
        }
        calleeSess = s;
        setCalleeSession(s);
        s.answer({ mediaStream: fakeStream, pcConfig: { iceServers: [] } });
    };
    if (calleeExt === extB) onBIncoming = setter;
    else onCIncoming = setter;
    const callerSess = callerUA.call(`sip:${calleeExt}@${host}`, { mediaStream: fakeStream, pcConfig: { iceServers: [] } });
    const ok = await waitUntil(() => callerSess.isEstablished() && calleeSess?.isEstablished(), 10000);
    return { callerSess, calleeSess, ok, restore: () => { if (calleeExt === extB) onBIncoming = prevHandler; else onCIncoming = prevHandler; } };
}

// --- 1..5 on call A <-> B ---
let sessB = null;
let aEnded = false, bEnded = false;
const call1 = await establishCall(uaA, extB, (s) => { sessB = s; s.on('ended', () => { bEnded = true; }); });
const sessA = call1.callerSess;
sessA.on('ended', () => { aEnded = true; });
assert(call1.ok, `${extA} <-> ${extB} call established`);
await sleep(300);

// 1. Hold & Unhold (#191)
let holdEv = false, holdDone = false, unholdEv = false, unholdDone = false;
sessB.on('hold', () => { holdEv = true; });
sessB.on('unhold', () => { unholdEv = true; });
const hSent = sessB.hold({ useUpdate: true }, () => { holdDone = true; });
const prematureUnhold = sessB.unhold({ useUpdate: true });
assert(hSent !== false && holdEv && prematureUnhold === false, 'JsSIP rejects unhold while hold re-offer is in flight (#191)');
await waitUntil(() => holdDone, 5000);
assert(holdDone && sessB.isOnHold().local === true, 'Hold SIP transaction completed (#191)');
const uSent = sessB.unhold({ useUpdate: true }, () => { unholdDone = true; });
await waitUntil(() => unholdDone, 5000);
assert(uSent !== false && unholdEv && unholdDone && sessB.isOnHold().local === false, 'Unhold SIP transaction completed cleanly (#191)');

// 2. Second incoming call -> 486 Busy Here (#193, #194)
let secondFailed = null;
const sessSecond = uaC.call(`sip:${extB}@${host}`, { mediaStream: fakeStream, pcConfig: { iceServers: [] } });
sessSecond.on('failed', (e) => {
    secondFailed = e?.message?.status_code ? `${e.message.status_code}` : (e?.cause || 'failed');
});
await waitUntil(() => secondFailed !== null, 6000);
assert(bBusyCount === 1 && secondFailed !== null && !aEnded && !bEnded && sessA.isEstablished() && sessB.isEstablished(),
    'Second incoming call refused with 486 Busy Here without dropping active call', `failed=${secondFailed}`);

// 3. Blind transfer to missing extension -> 202 + NOTIFY 404, call stays alive (#189)
const contactB = sessB._contact || (uaB.contact ? uaB.contact.toString() : '');
let refer202 = false, notifyFailed = null, referReqFailed = null;
sessB.refer(`sip:${missingExt}@${host}`, {
    extraHeaders: contactB ? [`Contact: ${contactB}`] : [],
    eventHandlers: {
        requestSucceeded: () => { refer202 = true; },
        failed: (e) => {
            const line = e?.status_line;
            notifyFailed = line ? `${line.status_code} ${line.reason_phrase || ''}`.trim() : 'unknown';
        },
        requestFailed: (e) => {
            referReqFailed = e?.response ? `${e.response.status_code} ${e.response.reason_phrase}` : (e?.cause || 'no-response');
        }
    }
});
await waitUntil(() => notifyFailed || referReqFailed, 6000);
assert(refer202 === true && referReqFailed === null, `REFER to ${missingExt} accepted with 202 (no 400 Missing Contact)`);
assert(notifyFailed && notifyFailed.includes('404'), 'NOTIFY sipfrag parsed 404 failure', String(notifyFailed));
await sleep(500);
assert(!aEnded && !bEnded && sessA.isEstablished() && sessB.isEstablished(), 'Call stayed established after 404 blind transfer');

// 4. Attended consult to missing extension -> auto-resumes caller (even during in-flight hold) (#192)
sessB.hold({ useUpdate: true });
let consultMissFailed = null;
const legMiss = uaB.call(`sip:${missingExt}@${host}`, {
    mediaStream: fakeStream,
    pcConfig: { iceServers: [] },
    eventHandlers: {
        failed: (e) => { consultMissFailed = e?.cause || 'failed'; }
    }
});
await waitUntil(() => consultMissFailed !== null, 6000);
let unheldAfterMiss = false;
for (let attempt = 0; attempt < 8 && !unheldAfterMiss; attempt++) {
    if (!sessB.isOnHold().local) { unheldAfterMiss = true; break; }
    try {
        if (sessB.unhold({ useUpdate: true }) !== false) {
            await waitUntil(() => !sessB.isOnHold().local, 2000);
            if (!sessB.isOnHold().local) { unheldAfterMiss = true; break; }
        }
    } catch {}
    await sleep(250);
}
assert(consultMissFailed !== null && unheldAfterMiss && sessA.isEstablished() && sessB.isEstablished(),
    `Attended consult to ${missingExt} failed and caller unheld cleanly`, `cause=${consultMissFailed}`);

// 5. Attended consult to valid C -> Back to caller (#192)
let sessC1 = null, c1Ended = false;
onCIncoming = (s) => {
    sessC1 = s;
    s.on('ended', () => { c1Ended = true; });
    s.answer({ mediaStream: fakeStream, pcConfig: { iceServers: [] } });
};
sessB.hold({ useUpdate: true });
await waitUntil(() => sessB.isOnHold().local, 4000);
const legC1 = uaB.call(`sip:${extC}@${host}`, { mediaStream: fakeStream, pcConfig: { iceServers: [] } });
await waitUntil(() => legC1.isEstablished() && sessC1?.isEstablished(), 8000);
assert(legC1.isEstablished() && sessC1?.isEstablished(), `Attended consult leg ${extB} <-> ${extC} established for Back test`);
legC1.terminate();
await waitUntil(() => c1Ended, 5000);
sessB.unhold({ useUpdate: true });
await waitUntil(() => !sessB.isOnHold().local, 4000);
assert(c1Ended && !sessB.isOnHold().local && sessA.isEstablished() && sessB.isEstablished(),
    'Back to caller ended consult leg and resumed original caller (#192)');

// 6. Attended consult to valid C -> Complete (REFER + Replaces + Contact) (#192)
let sessC2 = null, c2Ended = false;
onCIncoming = (s) => {
    sessC2 = s;
    s.on('ended', () => { c2Ended = true; });
    s.answer({ mediaStream: fakeStream, pcConfig: { iceServers: [] } });
};
sessB.hold({ useUpdate: true });
await waitUntil(() => sessB.isOnHold().local, 4000);
const legC2 = uaB.call(`sip:${extC}@${host}`, { mediaStream: fakeStream, pcConfig: { iceServers: [] } });
await waitUntil(() => legC2.isEstablished() && sessC2?.isEstablished(), 8000);
const dialog = legC2._dialog && legC2._dialog.id;
let atxferAccepted = false, atxferFailed = null;
const replaces = { request: { call_id: dialog.call_id }, to_tag: dialog.remote_tag, from_tag: dialog.local_tag };
sessB.refer(legC2.remote_identity.uri.toString(), {
    replaces,
    extraHeaders: contactB ? [`Contact: ${contactB}`] : [],
    eventHandlers: {
        requestFailed: (e) => { atxferFailed = e?.response ? `${e.response.status_code}` : (e?.cause || 'reqFailed'); },
        failed: (e) => { atxferFailed = e?.status_line ? `${e.status_line.status_code}` : 'notifyFailed'; },
        accepted: () => { atxferAccepted = true; },
    }
});
await waitUntil(() => atxferAccepted || atxferFailed, 8000);
if (atxferAccepted) {
    try { legC2.terminate(); } catch {}
    try { sessB.terminate(); } catch {}
}
await sleep(800);
assert(atxferAccepted === true && atxferFailed === null && !aEnded && !c2Ended && sessA.isEstablished() && sessC2?.isEstablished(),
    `Attended transfer Complete (${extA} <-> ${extC}) succeeded via REFER+Replaces (#192)`, `err=${atxferFailed}`);
try { sessA.terminate(); } catch {}
try { sessC2?.terminate(); } catch {}
await sleep(500);

// 7. Blind transfer to valid extension on a fresh call (#189)
let sessB2 = null, sessC3 = null, a2Ended = false;
onCIncoming = (s) => { sessC3 = s; s.answer({ mediaStream: fakeStream, pcConfig: { iceServers: [] } }); };
const call2 = await establishCall(uaA, extB, (s) => { sessB2 = s; });
const sessA2 = call2.callerSess;
sessA2.on('ended', () => { a2Ended = true; });
assert(call2.ok, `Fresh ${extA} <-> ${extB} call established for valid blind transfer`);
const contactB2 = sessB2._contact || contactB;
let refer202Good = false;
sessB2.refer(`sip:${extC}@${host}`, {
    extraHeaders: contactB2 ? [`Contact: ${contactB2}`] : [],
    eventHandlers: { requestSucceeded: () => { refer202Good = true; } }
});
await waitUntil(() => sessC3?.isEstablished(), 8000);
assert(refer202Good === true && sessC3?.isEstablished() && !a2Ended && sessA2.isEstablished(),
    `Blind transfer to valid ${extC} succeeded (#189)`);

try { sessA2.terminate(); } catch {}
try { sessC3?.terminate(); } catch {}
uaA.stop(); uaB.stop(); uaC.stop();
process.exit(failures ? 1 : 0);
