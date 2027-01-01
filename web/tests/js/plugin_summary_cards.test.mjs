import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

function el(tag) {
    return {
        tag, className: '', textContent: '', href: '', children: [], classList: { toggle() {}, add() {}, remove() {} },
        appendChild(c) { this.children.push(c); return c; },
        replaceChildren() { this.children = []; },
        querySelector() { return null; },
    };
}

const ctx = loadScripts(['plugin_summary_cards.js'], {
    globals: {
        decodeURIComponent,
        fetch: () => new Promise(() => {}),
        document: { readyState: 'complete', hidden: false, querySelectorAll: () => [], addEventListener() {}, createElement: el, body: { contains: () => true } },
    },
});
const { safeHref, render } = ctx.PluginSummaryCards;

test('summary cards only follow links to the plugin page', () => {
    assert.equal(safeHref('helpdesk-bridge', '/apps/helpdesk-bridge'), '/apps/helpdesk-bridge');
    assert.equal(safeHref('helpdesk-bridge', '/apps/helpdesk-bridge?focus=LAB-1'), '/apps/helpdesk-bridge?focus=LAB-1');
    for (const bad of ['https://evil.example/', '//evil.example', '/apps/helpdesk-bridgeX?focus=1', '/apps/helpdesk-bridge?focus=../x',
        '/apps/helpdesk-bridge?focus=1&next=//evil', 'javascript:alert(1)', '/apps/other?focus=1', null]) {
        assert.equal(safeHref('helpdesk-bridge', bad), '/apps/helpdesk-bridge', String(bad));
    }
});

test('items are drawn as text, at most 10, with checked links', () => {
    const list = el('div');
    const badge = el('span');
    const card = { querySelector: sel => (sel === '[data-plugin-list]' ? list : sel === '[data-plugin-count]' ? badge : null) };
    const items = [{ title: '<img src=x onerror=alert(1)>', subtitle: 'open', badge: 'Chat', href: 'https://evil.example/' }]
        .concat(Array.from({ length: 15 }, (_, i) => ({ title: 'T' + i, href: '/apps/helpdesk-bridge?focus=K-' + i })));
    render(card, 'helpdesk-bridge', { success: true, count: 1234, items });
    assert.equal(list.children.length, 10);
    const first = list.children[0];
    assert.equal(first.href, '/apps/helpdesk-bridge', 'foreign link replaced by the plugin page');
    assert.equal(first.children[0].children[0].textContent, '<img src=x onerror=alert(1)>', 'title kept as plain text');
    assert.equal(first.children[1].textContent, 'Chat');
    assert.equal(list.children[1].href, '/apps/helpdesk-bridge?focus=K-0');
    assert.equal(badge.textContent, '999+');
});
