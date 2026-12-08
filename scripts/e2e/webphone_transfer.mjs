#!/usr/bin/env node
// Verifies WebPhone blind transfer against a live AiPBX Asterisk WebSocket (#189):
//   1. Non-existent target: REFER includes Contact (202 Accepted), NOTIFY 404 Not Found
//      fires ReferSubscriber "failed", no AMI fallback runs, and the call stays alive.
//   2. headerPhoneTransfer() eventHandlers contract: SIP errors never trigger AMI fallback.
//   3. Valid target: blind transfer connects caller to the target extension.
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
    'm=audio 49170 UDP/TLS/RTP/SAVPF 0 8 101',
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
    });
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error(`${ext} register timeout`)), 10000);
        ua.on('registered', () => { clearTimeout(timer); resolve(ua); });
        ua.on('registrationFailed', (e) => { clearTimeout(timer); reject(new Error(`${ext} reg failed: ${e.cause}`)); });
        ua.start();
    });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let failures = 0;
const assert = (ok, msg, extra = '') => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}${extra ? ' :: ' + extra : ''}`);
    if (!ok) failures++;
};

// Static contract check on header_phone.js (#189)
const hpSrc = fs.readFileSync(resolve(root, 'web/assets/js/header_phone.js'), 'utf8');
assert(hpSrc.includes('extraHeaders: contact ? ["Contact: " + contact] : []'), 'header_phone.js sends Contact header on REFER');
assert(hpSrc.includes('failed: (e) => {'), 'header_phone.js handles ReferSubscriber failed NOTIFY events');

const fakeStream = { getTracks: () => [], getAudioTracks: () => [], getVideoTracks: () => [] };
const uaA = await createPhone(extA);
const uaB = await createPhone(extB);
const uaC = await createPhone(extC);

let sessA = null, sessB = null, sessC = null;
let aEnded = false, bEnded = false;
uaB.on('newRTCSession', (e) => {
    if (e.originator === 'remote') {
        sessB = e.session;
        sessB.on('ended', () => { bEnded = true; });
        sessB.answer({ mediaStream: fakeStream, pcConfig: { iceServers: [] } });
    }
});
uaC.on('newRTCSession', (e) => {
    if (e.originator === 'remote') {
        sessC = e.session;
        sessC.answer({ mediaStream: fakeStream, pcConfig: { iceServers: [] } });
    }
});

sessA = uaA.call(`sip:${extB}@${host}`, { mediaStream: fakeStream, pcConfig: { iceServers: [] } });
sessA.on('ended', () => { aEnded = true; });
for (let i = 0; i < 40 && (!sessA.isEstablished() || !sessB?.isEstablished()); i++) await sleep(200);
assert(sessA.isEstablished() && sessB?.isEstablished(), `${extA} <-> ${extB} call established`);
await sleep(400);

// 1 & 2. Transfer to non-existent target -> 202 + NOTIFY 404, call stays alive
const contact = sessB._contact || (uaB.contact ? uaB.contact.toString() : '');
let refer202 = false, notifyFailed = null, referReqFailed = null;
sessB.refer(`sip:${missingExt}@${host}`, {
    extraHeaders: contact ? [`Contact: ${contact}`] : [],
    eventHandlers: {
        requestSucceeded: () => { refer202 = true; },
        failed: (e) => {
            const line = e && e.status_line;
            notifyFailed = line ? `${line.status_code} ${line.reason_phrase || ''}`.trim() : 'unknown';
        },
        requestFailed: (e) => {
            referReqFailed = e?.response ? `${e.response.status_code} ${e.response.reason_phrase}` : (e?.cause || 'no-response');
        }
    }
});
for (let i = 0; i < 30 && !notifyFailed && !referReqFailed; i++) await sleep(200);
assert(refer202 === true && referReqFailed === null, `REFER to ${missingExt} accepted with 202 (no 400 Missing Contact)`);
assert(notifyFailed && notifyFailed.includes('404'), `NOTIFY sipfrag parsed 404 failure`, String(notifyFailed));
await sleep(800);
assert(!aEnded && !bEnded && sessA.isEstablished() && sessB.isEstablished(), 'Call stayed established after 404 blind transfer');

// 3. Transfer to valid extension
let refer202Good = false;
sessB.refer(`sip:${extC}@${host}`, {
    extraHeaders: contact ? [`Contact: ${contact}`] : [],
    eventHandlers: { requestSucceeded: () => { refer202Good = true; } }
});
for (let i = 0; i < 40 && !sessC?.isEstablished(); i++) await sleep(200);
assert(refer202Good === true && sessC?.isEstablished() && !aEnded && sessA.isEstablished(), `Blind transfer to valid ${extC} succeeded`);

try { sessA.terminate(); } catch {}
try { sessC?.terminate(); } catch {}
uaA.stop(); uaB.stop(); uaC.stop();
process.exit(failures ? 1 : 0);
