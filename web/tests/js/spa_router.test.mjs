import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

function loadRouter() {
    let initFn = null;
    const ctx = loadScripts(['spa_router.js'], {
        globals: {
            URL,
            HTMLFormElement: { prototype: { submit() {} } },
            document: {
                readyState: 'loading',
                body: { addEventListener() {}, appendChild() {} },
                createElement: () => ({ style: {}, classList: { add() {}, remove() {} } }),
                addEventListener(ev, fn) { if (ev === 'DOMContentLoaded') initFn = fn; },
                getElementById: () => null,
                querySelector: () => null,
                querySelectorAll: () => [],
            },
            history: { replaceState() {}, pushState() {} },
        },
    });
    if (initFn) initFn();
    return ctx;
}

const routerCtx = loadRouter();
const decide = routerCtx._decideSpaLinkAction;
const plain = v => ({ action: v.action, url: v.url, push: v.push });

test('same path and search with same hash is a no-op', () => {
    const cur = new URL('https://pbx.example/registrations');
    const tgt = new URL('https://pbx.example/registrations');
    assert.equal(decide(tgt, cur, null).action, 'noop');
});

test('same path and search with different #hash falls through to native anchor scroll', () => {
    const cur = new URL('https://pbx.example/vpn?log=client1');
    const tgt = new URL('https://pbx.example/vpn?log=client1#vpnLog');
    assert.equal(decide(tgt, cur, null).action, 'native');
});

test('data-spa-reload="true" reloads even when target URL matches current URL', () => {
    const cur = new URL('https://pbx.example/registrations');
    const tgt = new URL('https://pbx.example/registrations');
    assert.deepEqual(plain(decide(tgt, cur, 'true')), {
        action: 'load',
        url: 'https://pbx.example/registrations',
        push: false,
    });
});

test('data-spa-reload="current" reloads current URL preserving active query filters', () => {
    const cur = new URL('https://pbx.example/cdr-reports?start=2026-12-01&ext=19000');
    const tgt = new URL('https://pbx.example/cdr-reports');
    assert.deepEqual(plain(decide(tgt, cur, 'current')), {
        action: 'load',
        url: 'https://pbx.example/cdr-reports?start=2026-12-01&ext=19000',
        push: false,
    });
});

test('different path or query loads target URL and pushes history', () => {
    const cur = new URL('https://pbx.example/trunks');
    const tgt = new URL('https://pbx.example/queues');
    assert.deepEqual(plain(decide(tgt, cur, null)), {
        action: 'load',
        url: 'https://pbx.example/queues',
        push: true,
    });
});

test('hard fallback navigation is suppressed while an active call is in progress (#264)', () => {
    let notified = 0;
    routerCtx.notify = { error() { notified++; } };
    routerCtx.location = { href: 'https://pbx.example/dashboard' };

    routerCtx.headerHasActiveCall = () => true;
    assert.equal(routerCtx._spaHardNavigateOrKeepCall('/cc-agent'), false);
    assert.equal(routerCtx.location.href, 'https://pbx.example/dashboard');
    assert.equal(notified, 1);

    routerCtx.headerHasActiveCall = () => false;
    assert.equal(routerCtx._spaHardNavigateOrKeepCall('/cc-agent'), true);
    assert.equal(routerCtx.location.href, '/cc-agent');
});
