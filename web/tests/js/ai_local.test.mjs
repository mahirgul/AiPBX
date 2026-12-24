import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const JS_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../assets/js');
const AI_LOCAL_SRC = fs.readFileSync(path.join(JS_DIR, 'ai_local.js'), 'utf8');

function createEnv() {
    let nextTimerId = 1;
    const timers = new Map();
    const docListeners = new Map();
    let renderCount = 0;
    let statusCalls = 0;
    let onPage = true;
    let statusResponse = { success: true, models: [{ id: 'm1', kind: 'tts', state: 'absent' }], runtime: { state: 'installing' } };

    const tbody = {
        _html: '',
        set innerHTML(v) {
            this._html = v;
            renderCount++;
        },
        get innerHTML() {
            return this._html;
        },
        addEventListener() {},
    };
    const badge = {
        dataset: { label: 'Runtime' },
        className: '',
        setAttribute() {},
        querySelector: () => ({ className: '' }),
    };

    const doc = {
        getElementById(id) {
            if (id === 'ail-tbody') return onPage ? tbody : null;
            if (id === 'ail-runtime-badge') return onPage ? badge : null;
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
                return Promise.resolve({ json: () => Promise.resolve({ success: true, voices: [] }) });
            }
            return Promise.resolve({ json: () => Promise.resolve({ success: true, runtime_installing: true }) });
        },
        document: doc,
        AI_LOCAL: { csrf: 'tok', models: [{ id: 'm1', kind: 'tts', state: 'absent' }] },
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
