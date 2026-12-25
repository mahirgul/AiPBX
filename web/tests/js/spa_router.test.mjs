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

test('buildExpiredLoginUrl preserves safe portal target and strips loop/auth/transient params (#204)', () => {
    const build = routerCtx._buildExpiredLoginUrl;
    assert.equal(
        build({ pathname: '/extensions', search: '?page=2&spa=1&timeout=1&return_to=%2Fevil' }, true),
        '/login?timeout=1&return_to=%2Fextensions%3Fpage%3D2'
    );
    assert.equal(
        build({ pathname: '/cdr-reports/', search: '?start=2026-12-01&ext=1001' }, false),
        '/login?return_to=%2Fcdr-reports%3Fstart%3D2026-12-01%26ext%3D1001'
    );
    assert.equal(build({ pathname: '/', search: '' }, true), '/login?timeout=1');
    assert.equal(build({ pathname: '/login', search: '?timeout=1' }, true), '/login?timeout=1');
    assert.equal(build({ pathname: '/auth/oidc', search: '' }, true), '/login?timeout=1');
    assert.equal(build({ pathname: '/api/notices.php', search: '' }, true), '/login?timeout=1');
});

test('handleSessionExpired redirects cleanly, prevents loops on auth pages, and defers during active calls (#204)', () => {
    routerCtx._spaResetSessionStateForTest();
    routerCtx.headerHasActiveCall = () => false;

    // Never redirect if already on an auth page (loop guard).
    routerCtx.location = { href: 'https://pbx.example/login', pathname: '/login', search: '?timeout=1', origin: 'https://pbx.example' };
    assert.equal(routerCtx.handleSessionExpired(true), false);
    assert.equal(routerCtx.location.href, 'https://pbx.example/login');

    // Defer while a call is active (never drop live audio) and re-check after call ends.
    routerCtx.location = { href: 'https://pbx.example/extensions?page=2', pathname: '/extensions', search: '?page=2', origin: 'https://pbx.example' };
    routerCtx.headerHasActiveCall = () => true;
    assert.equal(routerCtx.handleSessionExpired(true), false);
    assert.equal(routerCtx.location.href, 'https://pbx.example/extensions?page=2');

    // Once call ends, deferred check completes the redirect exactly once (idempotent).
    routerCtx.headerHasActiveCall = () => false;
    assert.equal(routerCtx.handleSessionExpired(true), true);
    assert.equal(routerCtx.location.href, '/login?timeout=1&return_to=%2Fextensions%3Fpage%3D2');
    assert.equal(routerCtx.handleSessionExpired(true), false);
});

test('passive session status check redirects on HTTP 401 and ignores network/200 responses (#204)', async () => {
    routerCtx._spaResetSessionStateForTest();
    routerCtx.headerHasActiveCall = () => false;
    routerCtx.location = { href: 'https://pbx.example/trunks?tab=1', pathname: '/trunks', search: '?tab=1', origin: 'https://pbx.example' };

    routerCtx.fetch = async () => ({
        status: 200,
        ok: true,
        json: async () => ({ success: true, authenticated: true, expires_in: 1200 }),
    });
    assert.equal(await routerCtx._spaCheckSessionStatus(true), true);
    assert.equal(routerCtx.location.href, 'https://pbx.example/trunks?tab=1');

    routerCtx.fetch = async () => { throw new Error('offline'); };
    assert.equal(await routerCtx._spaCheckSessionStatus(true), null);
    assert.equal(routerCtx.location.href, 'https://pbx.example/trunks?tab=1');

    routerCtx.fetch = async () => ({ status: 401, ok: false });
    assert.equal(await routerCtx._spaCheckSessionStatus(true), false);
    assert.equal(routerCtx.location.href, '/login?timeout=1&return_to=%2Ftrunks%3Ftab%3D1');
});
