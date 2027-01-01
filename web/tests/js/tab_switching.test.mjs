import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { loadScripts, fakeClassList } from './harness.mjs';

function makeElement(tag, { classes = [], attrs = {}, dataset = {}, matchesSet = [] } = {}) {
    const listeners = new Map();
    const el = {
        tagName: tag.toUpperCase(),
        classList: fakeClassList(classes),
        dataset: { ...dataset },
        style: {},
        attrs: { ...attrs },
        hidden: false,
        tabIndex: 0,
        parentElement: null,
        children: [],
        id: attrs.id || '',
        setAttribute(k, v) {
            this.attrs[k] = String(v);
            if (k === 'id') this.id = String(v);
        },
        getAttribute(k) {
            return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null;
        },
        hasAttribute(k) {
            return Object.prototype.hasOwnProperty.call(this.attrs, k);
        },
        matches(sel) {
            return matchesSet.includes(sel);
        },
        closest(sel) {
            const parts = sel.split(',').map(s => s.trim());
            let cur = this;
            while (cur) {
                if (parts.some(p => cur.matches && cur.matches(p))) return cur;
                cur = cur.parentElement;
            }
            return null;
        },
        addEventListener(ev, fn) {
            if (!listeners.has(ev)) listeners.set(ev, []);
            listeners.get(ev).push(fn);
        },
        removeEventListener(ev, fn) {
            const list = listeners.get(ev);
            if (!list) return;
            const i = list.indexOf(fn);
            if (i >= 0) list.splice(i, 1);
        },
        dispatchEvent(ev) {
            const list = listeners.get(ev.type) || [];
            list.forEach(fn => fn(ev));
            if (ev.bubbles && this.parentElement) this.parentElement.dispatchEvent(ev);
            return true;
        },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        focus() { this._focused = true; },
        appendChild(child) {
            child.parentElement = this;
            this.children.push(child);
            return child;
        },
    };
    return el;
}

function loadUiHelper(initialHref = 'https://pbx.example/backup?tab=backups') {
    const docListeners = new Map();
    const historyCalls = [];
    const spaLoadCalls = [];
    const spaSyncedUrls = [];
    const polished = [];
    const enhanced = [];
    const urlObj = new URL(initialHref);

    const ctx = loadScripts(['ui_helper.js'], {
        globals: {
            URL,
            URLSearchParams,
            CustomEvent: class CustomEvent {
                constructor(type, init = {}) {
                    this.type = type;
                    this.bubbles = !!init.bubbles;
                    this.detail = init.detail;
                }
            },
            location: {
                href: urlObj.href,
                origin: urlObj.origin,
                pathname: urlObj.pathname,
                search: urlObj.search,
                hash: urlObj.hash,
            },
            history: {
                state: null,
                replaceState(state, _title, nextUrl) {
                    historyCalls.push({ state, url: nextUrl });
                    const parsed = new URL(nextUrl, urlObj.origin);
                    ctx.location.href = parsed.href;
                    ctx.location.pathname = parsed.pathname;
                    ctx.location.search = parsed.search;
                    ctx.location.hash = parsed.hash;
                },
            },
            loadSPAPage(url, push) { spaLoadCalls.push({ url, push }); },
            _spaSyncCurrentUrl(url) { spaSyncedUrls.push(url); },
            enhanceAllDataTables(scope) { enhanced.push(scope); },
            applySystemUiPolish(scope) { polished.push(scope); },
            document: {
                readyState: 'complete',
                body: { addEventListener() {}, appendChild() {} },
                documentElement: { addEventListener() {} },
                addEventListener(ev, fn) {
                    if (!docListeners.has(ev)) docListeners.set(ev, []);
                    docListeners.get(ev).push(fn);
                },
                removeEventListener() {},
                getElementById: () => null,
                querySelector: () => null,
                querySelectorAll: () => [],
            },
        },
    });

    return { ctx, docListeners, historyCalls, spaLoadCalls, spaSyncedUrls, polished, enhanced };
}

test('UIHelper.selectTab switches panes, polishes newly revealed pane synchronously, and fires tabchange', () => {
    const env = loadUiHelper();
    const card = makeElement('div', { classes: ['card'] });
    const bar = makeElement('div', { classes: ['ui-tabs'], matchesSet: ['.ui-tabs'] });
    const tabA = makeElement('button', { classes: ['ui-tab', 'active'], attrs: { 'data-tab': 'a', 'aria-selected': 'true' }, dataset: { tab: 'a' }, matchesSet: ['.ui-tab', 'button.ui-tab[data-tab]'] });
    const tabB = makeElement('button', { classes: ['ui-tab'], attrs: { 'data-tab': 'b', 'aria-selected': 'false' }, dataset: { tab: 'b' }, matchesSet: ['.ui-tab', 'button.ui-tab[data-tab]'] });
    const paneA = makeElement('div', { attrs: { 'data-tab-pane': 'a' }, dataset: { tabPane: 'a' }, matchesSet: ['[data-tab-pane]'] });
    const paneB = makeElement('div', { attrs: { 'data-tab-pane': 'b' }, dataset: { tabPane: 'b' }, matchesSet: ['[data-tab-pane]'] });
    paneB.hidden = true;

    bar.appendChild(tabA);
    bar.appendChild(tabB);
    card.appendChild(bar);
    card.appendChild(paneA);
    card.appendChild(paneB);

    bar.querySelectorAll = (sel) => sel === '.ui-tab' ? [tabA, tabB] : [];
    card.querySelectorAll = (sel) => sel === ':scope > [data-tab-pane]' ? [paneA, paneB] : [];

    const events = [];
    bar.addEventListener('tabchange', (e) => events.push(e.detail));
    const realPolish = env.ctx.applySystemUiPolish;
    env.ctx.applySystemUiPolish = (scope) => { env.polished.push(scope); return realPolish(scope); };

    vm.runInContext('UIHelper', env.ctx).selectTab(tabB);

    assert.equal(tabA.classList.contains('active'), false);
    assert.equal(tabB.classList.contains('active'), true);
    assert.equal(tabA.getAttribute('aria-selected'), 'false');
    assert.equal(tabB.getAttribute('aria-selected'), 'true');
    assert.equal(paneA.hidden, true);
    assert.equal(paneB.hidden, false);
    assert.deepEqual(env.enhanced, [paneB]);
    assert.deepEqual(env.polished, [paneB]);
    assert.deepEqual(events, ['b']);
});

test('clicking a page-level button.ui-tab updates ?tab= and syncs router URL without calling loadSPAPage', () => {
    const env = loadUiHelper('https://pbx.example/backup?tab=backups');
    const card = makeElement('div', { classes: ['card'] });
    const bar = makeElement('div', { classes: ['ui-tabs'], matchesSet: ['.ui-tabs'] });
    const tabSchedule = makeElement('button', { classes: ['ui-tab'], attrs: { 'data-tab': 'schedule' }, dataset: { tab: 'schedule' }, matchesSet: ['.ui-tab', 'button.ui-tab[data-tab]'] });
    const paneSchedule = makeElement('div', { attrs: { 'data-tab-pane': 'schedule' }, dataset: { tabPane: 'schedule' } });
    bar.appendChild(tabSchedule);
    card.appendChild(bar);
    card.appendChild(paneSchedule);
    card.querySelector = (sel) => sel === ':scope > [data-tab-pane]' ? paneSchedule : null;

    const clickHandlers = env.docListeners.get('click') || [];
    clickHandlers.forEach(fn => fn({ isTrusted: true, target: tabSchedule }));

    assert.equal(env.spaLoadCalls.length, 0, 'tab click must never trigger loadSPAPage');
    assert.equal(env.historyCalls.length, 1);
    assert.equal(env.historyCalls[0].url, '/backup?tab=schedule');
    assert.deepEqual(env.spaSyncedUrls, ['/backup?tab=schedule']);
});

test('clicking a button.ui-tab inside [data-plugin-settings-tabs] never triggers loadSPAPage or ?tab=', () => {
    const env = loadUiHelper('https://pbx.example/plugins/sms');
    const card = makeElement('div', { classes: ['card', 'tabbed-page'], attrs: { 'data-plugin-settings-tabs': '' }, matchesSet: ['[data-plugin-settings-tabs]'] });
    const barWrap = makeElement('div', { attrs: { 'data-plugin-tab-bar': '' } });
    const bar = makeElement('div', { classes: ['ui-tabs'], matchesSet: ['.ui-tabs'] });
    const tabNumbers = makeElement('button', { classes: ['ui-tab'], attrs: { 'data-tab': 'sms-numbers' }, dataset: { tab: 'sms-numbers' }, matchesSet: ['.ui-tab', 'button.ui-tab[data-tab]'] });
    const paneNumbers = makeElement('section', { attrs: { id: 'sms-numbers', 'data-tab-pane': 'sms-numbers' }, dataset: { tabPane: 'sms-numbers' } });
    bar.appendChild(tabNumbers);
    barWrap.appendChild(bar);
    card.appendChild(barWrap);
    card.appendChild(paneNumbers);
    card.querySelector = (sel) => sel === ':scope > [data-tab-pane]' ? paneNumbers : null;

    const clickHandlers = env.docListeners.get('click') || [];
    clickHandlers.forEach(fn => fn({ isTrusted: true, target: tabNumbers }));

    assert.equal(env.spaLoadCalls.length, 0, 'plugin tab click must never trigger loadSPAPage');
    assert.equal(env.historyCalls.length, 0, 'ui_helper must leave plugin #hash tabs to plugin-settings-tabs.js');
    assert.equal(env.spaSyncedUrls.length, 0);
});

test('initPluginSettingsTabs initializes pre-rendered <div data-plugin-tab-bar> idempotently and honors location.hash', () => {
    const card = makeElement('div', { classes: ['card', 'tabbed-page'], attrs: { 'data-plugin-settings-tabs': '' }, matchesSet: ['[data-plugin-settings-tabs]'] });
    const barWrap = makeElement('div', { attrs: { 'data-plugin-tab-bar': '' } });
    const bar = makeElement('div', { classes: ['ui-tabs'], matchesSet: ['.ui-tabs'] });
    const tabA = makeElement('button', { classes: ['ui-tab', 'active'], attrs: { 'data-tab': 'sec-a' }, dataset: { tab: 'sec-a' }, matchesSet: ['.ui-tab'] });
    const tabB = makeElement('button', { classes: ['ui-tab'], attrs: { 'data-tab': 'sec-b' }, dataset: { tab: 'sec-b' }, matchesSet: ['.ui-tab'] });
    const secA = makeElement('section', { attrs: { id: 'sec-a' } });
    const secB = makeElement('section', { attrs: { id: 'sec-b' } });
    secB.hidden = true;

    bar.appendChild(tabA);
    bar.appendChild(tabB);
    barWrap.appendChild(bar);
    card.appendChild(barWrap);
    card.appendChild(secA);
    card.appendChild(secB);

    card.querySelector = (sel) => sel === ':scope > [data-plugin-tab-bar] .ui-tabs' ? bar : null;
    card.querySelectorAll = (sel) => {
        if (sel === ':scope > section[id]') return [secA, secB];
        if (sel === ':scope > [data-tab-pane]') return [secA, secB];
        return [];
    };
    bar.querySelectorAll = (sel) => sel === '.ui-tab' ? [tabA, tabB] : [];
    bar.querySelector = (sel) => sel === '.ui-tab.active' ? tabA : null;

    const selected = [];
    const hashListeners = [];
    const ctx = loadScripts(['plugin-settings-tabs.js'], {
        globals: {
            URL,
            location: {
                origin: 'https://pbx.example',
                pathname: '/plugins/demo',
                search: '',
                hash: '#sec-b',
                href: 'https://pbx.example/plugins/demo#sec-b',
            },
            history: { state: null, replaceState() {} },
            UIHelper: {
                selectTab(tab) {
                    selected.push(tab.dataset.tab);
                    [tabA, tabB].forEach(t => t.classList.toggle('active', t === tab));
                    [secA, secB].forEach(p => { p.hidden = p.dataset.tabPane !== tab.dataset.tab; });
                },
            },
            addEventListener(ev, fn) { if (ev === 'hashchange') hashListeners.push(fn); },
            removeEventListener() {},
            document: {
                readyState: 'complete',
                addEventListener() {},
                querySelectorAll: (sel) => sel === '[data-plugin-settings-tabs]' ? [card] : [],
            },
        },
    });

    assert.equal(card.dataset.pluginTabsInit, '1');
    assert.deepEqual(selected, ['sec-b']);
    assert.equal(secA.hidden, true);
    assert.equal(secB.hidden, false);
    assert.equal(secA.dataset.tabPane, 'sec-a');
    assert.equal(secB.dataset.tabPane, 'sec-b');
    assert.equal(hashListeners.length, 1);

    // Re-running initPluginSettingsTabs on the same card must be a no-op.
    ctx.initPluginSettingsTabs(ctx.document);
    assert.deepEqual(selected, ['sec-b']);
    assert.equal(hashListeners.length, 1);
});
