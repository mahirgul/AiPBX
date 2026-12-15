// Shared loader for the browser scripts under web/assets/js: runs a file in a
// vm context with small DOM/browser stubs, so plain `node --test` can exercise
// its functions without a browser or npm packages.
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const JS_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../assets/js');

export function fakeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...c) => c.forEach(x => set.add(x)),
        remove: (...c) => c.forEach(x => set.delete(x)),
        contains: c => set.has(c),
        toggle: (c, force) => {
            const on = force === undefined ? !set.has(c) : !!force;
            if (on) set.add(c); else set.delete(c);
            return on;
        },
        toArray: () => [...set],
    };
}

export function fakeElement(props = {}) {
    const el = {
        classList: fakeClassList(props.classes || []),
        dataset: props.dataset || {},
        style: {},
        attrs: {},
        innerHTML: '',
        children: [],
        offsetHeight: props.offsetHeight || 0,
        setAttribute(k, v) { this.attrs[k] = String(v); },
        getAttribute(k) { return this.attrs[k] ?? null; },
        querySelector() { return null; },
        appendChild(child) {
            const i = this.children.indexOf(child);
            if (i >= 0) this.children.splice(i, 1);
            this.children.push(child);
            return child;
        },
    };
    return el;
}

/** Loads the given asset files into one context; `extra` adds/overrides globals. */
export function loadScripts(files, extra = {}) {
    const elements = extra.elements || {};
    const storage = new Map(Object.entries(extra.storage || {}));
    const timers = [];
    const ctx = {
        console,
        JSON, Math, Date, Set, Map, Array, Object, String, Number, parseInt, parseFloat, encodeURIComponent,
        document: {
            hidden: false,
            getElementById: id => elements[id] || null,
            querySelectorAll: () => [],
            addEventListener() {},
        },
        localStorage: {
            getItem: k => (storage.has(k) ? storage.get(k) : null),
            setItem: (k, v) => storage.set(k, String(v)),
        },
        location: { protocol: 'https:', host: 'pbx.example' },
        innerWidth: 1400,
        addEventListener() {},
        requestAnimationFrame: () => 1,
        setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        clearTimeout: id => { if (timers[id - 1]) timers[id - 1].cleared = true; },
        __: (key, arg) => (arg === undefined ? key : key + '(' + arg + ')'),
        escapeHtml: s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;'),
        ...extra.globals,
    };
    ctx.window = ctx;
    vm.createContext(ctx);
    for (const f of files) {
        vm.runInContext(fs.readFileSync(path.join(JS_DIR, f), 'utf8'), ctx, { filename: f });
    }
    ctx.__timers = timers;
    ctx.__storage = storage;
    return ctx;
}
