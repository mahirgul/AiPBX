import test from 'node:test';
import assert from 'node:assert/strict';
import { fakeClassList, loadScripts } from './harness.mjs';

function makeNode({ text = '', attrs = {}, classes = [] } = {}) {
    const map = new Map(Object.entries(attrs));
    return {
        textContent: text,
        style: {},
        hidden: false,
        classList: fakeClassList(classes),
        getAttribute: k => (map.has(k) ? map.get(k) : null),
        setAttribute: (k, v) => map.set(k, String(v)),
        hasAttribute: k => map.has(k),
        removeAttribute: k => map.delete(k),
        querySelector: () => null,
        querySelectorAll: () => [],
    };
}

function buildSidebarHarness(groupsSpec) {
    const listeners = {};
    const input = {
        value: '',
        closest: sel => (sel === '.sidebar' ? sidebar : null),
        addEventListener(ev, fn) {
            listeners[ev] = fn;
        },
    };
    const groups = groupsSpec.map(g => {
        const items = g.items.map(item => {
            const link = makeNode({ text: item.label, attrs: item.attrs });
            const li = makeNode({ text: item.label });
            li.querySelector = sel => (sel === 'a' ? link : null);
            return { li, link };
        });
        const titleEl = makeNode({ text: g.title });
        const toggleBtn = makeNode({ attrs: g.btnAttrs || {} });
        const grp = makeNode({ classes: g.open ? ['nav-group', 'open'] : ['nav-group'] });
        grp.hidden = !!g.hidden;
        grp.querySelector = sel => {
            if (sel === '.toggle-title') return titleEl;
            if (sel === '.nav-toggle-btn') return toggleBtn;
            return null;
        };
        grp.querySelectorAll = sel => (sel === '.nav-submenu > li' ? items.map(i => i.li) : []);
        return { grp, items };
    });

    const sidebar = {
        querySelectorAll: sel => (sel === '.nav-menu > .nav-group' ? groups.map(g => g.grp) : []),
    };

    let applySectionCalls = 0;
    const ctx = loadScripts(['sidebar_search.js'], {
        elements: {
            'sidebar-menu-search': input,
            'app-sidebar': sidebar,
        },
        globals: {
            URLSearchParams,
            applySidebarSection() {
                applySectionCalls++;
            },
        },
    });

    return {
        ctx,
        groups,
        search(q) {
            input.value = q;
            listeners.input();
        },
        getApplySectionCalls: () => applySectionCalls,
    };
}

test('sidebar search matches promoted data-tip text after promoteNativeTitle strips title', () => {
    const h = buildSidebarHarness([
        {
            title: 'Integrations',
            open: false,
            hidden: true,
            items: [
                { label: 'Directory', attrs: { 'data-tip': 'Directory Sync', 'data-tip-from-title': '1' } },
                { label: 'Databases', attrs: { 'data-tip': 'External Database Connections', 'data-tip-from-title': '1' } },
                { label: 'PBX MCP', attrs: { title: 'PBX MCP Server' } },
            ],
        },
    ]);

    // Searching by promoted data-tip word ("sync") matches "Directory" and opens its group
    h.search('sync');
    const [g] = h.groups;
    assert.equal(g.grp.style.display, '');
    assert.equal(g.grp.hidden, false);
    assert.equal(g.grp.classList.contains('open'), true);
    assert.equal(g.items[0].li.style.display, '');
    assert.equal(g.items[1].li.style.display, 'none');
    assert.equal(g.items[2].li.style.display, 'none');

    // Searching by promoted data-tip word ("connections") matches "Databases"
    h.search('connections');
    assert.equal(g.items[0].li.style.display, 'none');
    assert.equal(g.items[1].li.style.display, '');
    assert.equal(g.items[2].li.style.display, 'none');

    // Native title attribute still matches before DOMContentLoaded promotion
    h.search('server');
    assert.equal(g.items[0].li.style.display, 'none');
    assert.equal(g.items[1].li.style.display, 'none');
    assert.equal(g.items[2].li.style.display, '');

    // Clearing the query restores initial closed state and reapplies sidebar section
    h.search('');
    assert.equal(g.grp.style.display, '');
    assert.equal(g.grp.classList.contains('open'), false);
    assert.equal(g.items[0].li.style.display, '');
    assert.equal(g.items[1].li.style.display, '');
    assert.equal(g.items[2].li.style.display, '');
    assert.equal(h.getApplySectionCalls(), 1);
});
