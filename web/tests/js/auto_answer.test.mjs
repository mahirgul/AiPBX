import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

function loadAutoAnswer(videoAllowed = true) {
    return loadScripts(['header_phone_sip.js'], {
        globals: {
            Audio: class { constructor() {} play() { return Promise.resolve(); } pause() {} },
            setInterval: () => 1,
            clearInterval: () => {},
            headerVideoAllowed: () => videoAllowed,
        },
    });
}

const plain = v => (v ? { answer: v.answer, video: v.video } : v);

test('auto-answer off returns null', () => {
    const ctx = loadAutoAnswer(true);
    assert.equal(ctx.headerShouldAutoAnswer('19000', true, { mode: 'off', allowed: '' }), null);
    assert.equal(ctx.headerShouldAutoAnswer('19000', true, null), null);
});

test('audio mode answers audio-only even when caller offers video', () => {
    const ctx = loadAutoAnswer(true);
    assert.deepEqual(plain(ctx.headerShouldAutoAnswer('19000', true, { mode: 'audio', allowed: '' })), { answer: true, video: false });
});

test('video mode answers with video only when caller offers video and video is allowed', () => {
    const ctxOn = loadAutoAnswer(true);
    assert.deepEqual(plain(ctxOn.headerShouldAutoAnswer('19000', true, { mode: 'video', allowed: '' })), { answer: true, video: true });
    assert.deepEqual(plain(ctxOn.headerShouldAutoAnswer('19000', false, { mode: 'video', allowed: '' })), { answer: true, video: false });

    const ctxOff = loadAutoAnswer(false);
    assert.deepEqual(plain(ctxOff.headerShouldAutoAnswer('19000', true, { mode: 'video', allowed: '' })), { answer: true, video: false });
});

test('allowlist restricts auto-answer to listed extensions or trailing phone digits', () => {
    const ctx = loadAutoAnswer(true);
    const cfg = { mode: 'video', allowed: '19000, +905321234567' };
    assert.deepEqual(plain(ctx.headerShouldAutoAnswer('19000', true, cfg)), { answer: true, video: true });
    assert.deepEqual(plain(ctx.headerShouldAutoAnswer('05321234567', true, cfg)), { answer: true, video: true });
    assert.equal(ctx.headerShouldAutoAnswer('19001', true, cfg), null);
    assert.equal(ctx.headerShouldAutoAnswer('05329999999', true, cfg), null);
});
