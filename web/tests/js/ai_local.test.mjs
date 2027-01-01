import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const JS_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../assets/js');
const AI_LOCAL_SRC = fs.readFileSync(path.join(JS_DIR, 'ai_local.js'), 'utf8');

function createEnv(opts = {}) {
    let nextTimerId = 1;
    const timers = new Map();
    const docListeners = new Map();
    let renderCount = 0;
    let statusCalls = 0;
    let onPage = true;
    const initialModels = opts.models || [{ id: 'm1', kind: 'tts', state: 'absent' }];
    let statusResponse = { success: true, models: initialModels, runtime: { state: 'installing' } };
    const piperVoices = opts.piperVoices || [];
    const tinyasrModels = opts.tinyasrModels || [];

    const makeBody = () => ({
        _html: '',
        set innerHTML(v) {
            this._html = v;
            renderCount++;
        },
        get innerHTML() {
            return this._html;
        },
        addEventListener() {},
    });
    const ttsBody = makeBody();
    const sttBody = makeBody();
    const card = {
        addEventListener() {},
        querySelector: () => null,
    };
    const badge = {
        dataset: { label: 'Runtime' },
        className: '',
        setAttribute() {},
        querySelector: () => ({ className: '' }),
    };

    const doc = {
        getElementById(id) {
            if (!onPage) return null;
            if (id === 'ail-tts-tbody') return ttsBody;
            if (id === 'ail-stt-tbody') return sttBody;
            if (id === 'ail-card') return card;
            if (id === 'ail-runtime-badge') return badge;
            return null;
        },
        addEventListener(ev, fn) {
            if (!docListeners.has(ev)) docListeners.set(ev, new Set());
            docListeners.get(ev).add(fn);
        },
        removeEventListener(ev, fn) {
            docListeners.get(ev)?.delete(fn);
        },
        dispatchEvent(ev) {
            for (const fn of [...(docListeners.get(ev.type) || [])]) fn(ev);
        },
    };

    const sandbox = {
        URLSearchParams,
        escapeHtml: s => String(s ?? ''),
        setInterval(fn) {
            const id = nextTimerId++;
            timers.set(id, fn);
            return id;
        },
        clearInterval(id) {
            timers.delete(id);
        },
        fetch(url) {
            if (String(url).includes('action=status')) {
                statusCalls++;
                return Promise.resolve({ json: () => Promise.resolve(statusResponse) });
            }
            if (String(url).includes('action=piper_catalog')) {
                return Promise.resolve({ json: () => Promise.resolve({ success: true, voices: piperVoices }) });
            }
            if (String(url).includes('action=tinyasr_catalog')) {
                return Promise.resolve({ json: () => Promise.resolve({ success: true, models: tinyasrModels }) });
            }
            return Promise.resolve({ json: () => Promise.resolve({ success: true, runtime_installing: true }) });
        },
        document: doc,
        AI_LOCAL: { csrf: 'tok', models: initialModels },
        enhanceAllDataTables() {},
    };
    sandbox.window = sandbox;
    const ctx = vm.createContext(sandbox);

    return {
        runPage() {
            vm.runInContext(AI_LOCAL_SRC, ctx);
        },
        setOnPage(v) {
            onPage = v;
        },
        setStatusResponse(r) {
            statusResponse = r;
        },
        tickAll() {
            for (const fn of [...timers.values()]) fn();
        },
        activeTimers: () => timers.size,
        renderCount: () => renderCount,
        statusCalls: () => statusCalls,
        ttsHtml: () => ttsBody.innerHTML,
        sttHtml: () => sttBody.innerHTML,
        spaListenerCount: () => (docListeners.get('spa:pageLoaded') || new Set()).size,
        fireSpaLoaded() {
            doc.dispatchEvent({ type: 'spa:pageLoaded' });
        },
        ctx,
    };
}

test('ai_local clears stale runtime poll timer across SPA revisits and skips unchanged re-renders', async () => {
    const env = createEnv();

    // Visit 1: start runtime install polling.
    env.runPage();
    await new Promise(r => setImmediate(r));
    await env.ctx.ailApi('runtime_install');
    await new Promise(r => setImmediate(r));
    assert.equal(env.activeTimers(), 1, 'one active poll timer while installing');
    const rendersAfterStart = env.renderCount();

    // Poll tick with identical models must NOT re-render the table (keeps DataTables search usable).
    env.tickAll();
    await new Promise(r => setImmediate(r));
    assert.equal(env.renderCount(), rendersAfterStart, 'unchanged models do not rebuild table');

    // Navigate away via SPA -> spa:pageLoaded cleans up timer & listener.
    env.setOnPage(false);
    env.fireSpaLoaded();
    assert.equal(env.activeTimers(), 0, 'timer cleared on SPA navigate away');
    assert.equal(env.spaListenerCount(), 0, 'cleanup listener removed');

    // Navigate back while runtime is still installing, then revisit again WITHOUT firing leave first:
    // re-executing ai_local.js must never leave duplicate timers or listeners behind.
    env.setOnPage(true);
    env.runPage();
    await env.ctx.ailApi('runtime_install');
    await new Promise(r => setImmediate(r));
    assert.equal(env.activeTimers(), 1);

    env.runPage();
    assert.equal(env.activeTimers(), 0, 're-entering page clears stale prior timer');
    assert.equal(env.spaListenerCount(), 1, 'single SPA cleanup listener');

    // Once runtime becomes installed, polling stops automatically.
    env.setStatusResponse({ success: true, models: [{ id: 'm1', kind: 'tts', state: 'absent' }], runtime: { state: 'installed' } });
    await env.ctx.ailApi('runtime_install');
    await new Promise(r => setImmediate(r));
    assert.equal(env.activeTimers(), 0, 'polling stopped once runtime is installed');
});

test('ai_local separates TTS voices and STT/detector models into distinct tab tables', async () => {
    const env = createEnv({
        models: [
            { id: 'ema-lightning', title: 'EMA Lightning', kind: 'tts', languages: ['tr'], download_mb: 34, state: 'ready', license: 'Apache-2.0' },
            { id: 'tinyasr-tr-az', title: 'TinyASR Turkish / Azerbaijani', kind: 'stt', languages: ['tr', 'az'], download_mb: 30, state: 'ready', license: 'GPL-3.0-or-later' },
            { id: 'silero-vad', title: 'Silero VAD', kind: 'vad', languages: [], download_mb: 3, state: 'installed', license: 'MIT' },
        ],
        piperVoices: [
            { key: 'en_US-amy-medium', name: 'amy', quality: 'medium', language_name: 'English', country: 'US', size_mb: 60, registered: false },
        ],
        tinyasrModels: [
            { key: 'pl-cs-sk', id: 'tinyasr-pl-cs-sk', title: 'TinyASR Polish / Czech / Slovak', language_names: 'Polish, Czech, Slovak', size_mb: 31, registered: false },
        ],
    });

    env.runPage();
    await new Promise(r => setImmediate(r));

    assert.ok(env.ttsHtml().includes('EMA Lightning'), 'TTS tab lists local TTS voice');
    assert.ok(env.ttsHtml().includes('Piper amy'), 'TTS tab lists Piper catalog voice');
    assert.ok(!env.ttsHtml().includes('TinyASR'), 'TTS tab excludes TinyASR STT models');
    assert.ok(!env.ttsHtml().includes('Silero VAD'), 'TTS tab excludes VAD detectors');

    assert.ok(env.sttHtml().includes('TinyASR Turkish / Azerbaijani'), 'STT tab lists built-in TinyASR model');
    assert.ok(env.sttHtml().includes('TinyASR Polish / Czech / Slovak'), 'STT tab lists TinyASR catalog model');
    assert.ok(env.sttHtml().includes('Silero VAD'), 'STT tab lists call detectors');
    assert.ok(!env.sttHtml().includes('EMA Lightning'), 'STT tab excludes TTS voices');
    assert.ok(!env.sttHtml().includes('Piper amy'), 'STT tab excludes Piper catalog');
});
