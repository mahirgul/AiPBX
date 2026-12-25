import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { loadScripts, fakeElement } from './harness.mjs';

const JS_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../assets/js');

test('SPA page scripts can be evaluated twice in the same VM context without redeclaration SyntaxError', () => {
    const scripts = [
        'system_users.js',
        'ai_cloud.js',
        'dynamic_routing.js',
        'cdr_reports.js',
        'sound_packs.js',
        'time_conditions.js',
        'dialplan_rules.js',
        'ai_knowledge.js',
        'cc_board.js',
        'extensions.js',
        'my_phone.js',
        'backup.js',
        'system_update.js',
        'qr_login.js',
        'ms_teams.js',
        'push_settings.js',
        'security.js',
        'did_routes.js',
        'ivrs.js',
        'sounds.js',
        'phone_keys.js',
        'certificates.js',
        'phone_regions.js',
    ];

    for (const file of scripts) {
        const src = fs.readFileSync(path.join(JS_DIR, file), 'utf8');
        const ctx = loadScripts([], {
            globals: {
                URL,
                URLSearchParams,
                CustomEvent: class CustomEvent { constructor(t, o) { this.type = t; this.detail = o?.detail; } },
                MutationObserver: class MutationObserver { observe() {} disconnect() {} },
                ResizeObserver: class ResizeObserver { observe() {} disconnect() {} },
                navigator: { clipboard: { writeText: async () => {} } },
                fetch: async () => ({ ok: true, json: async () => ({ success: true }) }),
                setInterval: () => 1,
                clearInterval: () => {},
                UIHelper: {
                    pollDelay: () => 5000,
                    openOverlayModal() {},
                    closeOverlayModal() {},
                    enableRowReorder() {},
                    watchCcLive() {},
                },
                document: {
                    readyState: 'complete',
                    hidden: false,
                    body: {
                        addEventListener() {},
                        appendChild() {},
                        querySelector: () => null,
                        querySelectorAll: () => [],
                        dataset: {},
                        classList: { add() {}, remove() {}, contains: () => false },
                    },
                    documentElement: { dataset: {}, style: {} },
                    getElementById: () => null,
                    querySelector: () => null,
                    querySelectorAll: () => [],
                    addEventListener() {},
                    removeEventListener() {},
                    dispatchEvent() {},
                    createElement: () => fakeElement(),
                },
                location: { protocol: 'https:', host: 'pbx.example', hostname: 'pbx.example', origin: 'https://pbx.example', href: 'https://pbx.example/dashboard', pathname: '/dashboard', search: '' },
                history: { replaceState() {}, pushState() {} },
                registerSpaCleanup() {},
            },
        });
        assert.doesNotThrow(() => {
            vm.runInContext(src, ctx, { filename: file + '#1' });
            vm.runInContext(src, ctx, { filename: file + '#2' });
        }, `${file} must survive double SPA script execution`);
    }
});

test('ui_helper URL sanitizers and ensureSystemExtensions deduplication work safely', async () => {
    let fetchCalls = 0;
    const ctx = loadScripts(['ui_helper.js'], {
        globals: {
            URL,
            URLSearchParams,
            CSS: { escape: s => s },
            location: { protocol: 'https:', host: 'pbx.example', origin: 'https://pbx.example', href: 'https://pbx.example/dashboard', pathname: '/dashboard' },
            history: { replaceState() {} },
            document: {
                readyState: 'complete',
                hidden: false,
                body: { appendChild() {}, querySelector: () => null, querySelectorAll: () => [] },
                getElementById: () => null,
                querySelector: () => null,
                querySelectorAll: () => [],
                addEventListener() {},
                createElement: () => fakeElement(),
            },
            fetch: async (url) => {
                fetchCalls++;
                assert.equal(url, '/api/extensions_lookup.php');
                return {
                    ok: true,
                    json: async () => ({
                        success: true,
                        extensions: [{ extension: '1001', full_name: 'Alice' }],
                    }),
                };
            },
        },
    });

    assert.equal(ctx.safeSameOriginUrl('/my-phone?tab=1', '/'), '/my-phone?tab=1');
    assert.equal(ctx.safeSameOriginUrl('https://pbx.example/chat#bottom', '/'), '/chat#bottom');
    assert.equal(ctx.safeSameOriginUrl('https://evil.example/phish', '/'), '/');
    assert.equal(ctx.safeSameOriginUrl('javascript:alert(1)', '/'), '/');
    assert.equal(ctx.safeSameOriginUrl('//evil.example/x', '/'), '/');

    assert.equal(ctx.safeHttpUrl('https://crm.example/c/1'), 'https://crm.example/c/1');
    assert.equal(ctx.safeHttpUrl('http://crm.example/c/1'), 'http://crm.example/c/1');
    assert.equal(ctx.safeHttpUrl('javascript:alert(1)'), '');
    assert.equal(ctx.safeHttpUrl('data:text/html,boom'), '');

    assert.equal(ctx.safeDataImageUrl('data:image/png;base64,iVBORw0KGgo='), 'data:image/png;base64,iVBORw0KGgo=');
    assert.equal(ctx.safeDataImageUrl('data:image/svg+xml,<svg onload=alert(1)>'), '');
    assert.equal(ctx.safeDataImageUrl('javascript:alert(1)'), '');

    // Concurrent calls share one in-flight request and cache result
    ctx.SYSTEM_EXTENSIONS = [];
    const [a, b] = await Promise.all([ctx.ensureSystemExtensions(), ctx.ensureSystemExtensions()]);
    const c = await ctx.ensureSystemExtensions();
    assert.equal(fetchCalls, 1);
    assert.equal(a.length, 1);
    assert.equal(a[0].extension, '1001');
    assert.equal(b.length, 1);
    assert.equal(c.length, 1);
});

test('cdr_reports toggleCdrMute uses WaveSurfer v7 getMuted/setMuted without crashing', () => {
    const icon = fakeElement();
    icon.className = 'fas fa-volume-up';
    let muted = false;
    const ctx = loadScripts(['cdr_reports.js'], {
        elements: { cdrMuteIcon: icon },
        globals: {
            UIHelper: { closeOverlayModal() {} },
            document: {
                readyState: 'complete',
                hidden: false,
                getElementById: id => (id === 'cdrMuteIcon' ? icon : null),
                querySelectorAll: () => [],
                addEventListener() {},
            },
        },
    });
    ctx.wavesurferCdr = {
        getMuted: () => muted,
        setMuted: (val) => { muted = !!val; },
    };

    ctx.toggleCdrMute();
    assert.equal(muted, true);
    assert.equal(icon.className, 'fas fa-volume-mute');

    ctx.toggleCdrMute();
    assert.equal(muted, false);
    assert.equal(icon.className, 'fas fa-volume-up');
});

test('header_phone_transfer guards SIP URI injection, consult re-entry, 15s timeout, and headerConsultBack', () => {
    const completeBtn = fakeElement();
    completeBtn.disabled = false;
    const errors = [];
    let referredUri = null;
    let referCalls = 0;

    const ctx = loadScripts(['header_phone_transfer.js'], {
        elements: { 'header-consult-complete-btn': completeBtn },
        globals: {
            location: { hostname: 'pbx.example', protocol: 'https:', host: 'pbx.example' },
            notify: {
                error(m) { errors.push(m); },
                info() {},
                warning() {},
                success() {},
            },
            headerPhoneCallStateChanged() {},
            headerPhoneResetUI() {},
            headerStopLocalAudioTracks() {},
            stopRingback() {},
            headerJsSipUA: { contact: { toString: () => '<sip:1001@pbx.example>' } },
            headerJsSipSession: {
                _contact: '<sip:1001@pbx.example>',
                isEnded: () => false,
                refer(uri) {
                    referCalls++;
                    referredUri = uri;
                },
            },
        },
    });

    // 1. SIP URI injection characters are stripped from blind transfer target
    ctx.headerPhoneTransfer('1002\r\nX-Injected: 1;<>@"');
    assert.equal(referCalls, 1);
    assert.equal(referredUri, 'sip:1002X-Injected:1@pbx.example');

    // 2. Consult complete re-entry guard + 15s timeout calls fail('timeout') and unlocks button
    let consultReferCalls = 0;
    const leg = {
        _dialog: { id: { call_id: 'cid-1', remote_tag: 'rtag', local_tag: 'ltag' } },
        remote_identity: { uri: { toString: () => 'sip:1002@pbx.example' } },
        isEnded: () => false,
        terminated: false,
        terminate() { this.terminated = true; },
    };
    const main = {
        _contact: '<sip:1001@pbx.example>',
        isEnded: () => false,
        refer() { consultReferCalls++; },
        unhold() { return true; },
    };

    vm.runInContext('headerConsult = __testConsult;', Object.assign(ctx, {
        __testConsult: { main, leg, target: '1002', answered: true, completing: false, timer: null, completeTimer: null },
    }));

    ctx.headerConsultComplete();
    ctx.headerConsultComplete(); // re-entry must be ignored while completing
    assert.equal(consultReferCalls, 1);
    assert.equal(completeBtn.disabled, true);

    // Fire the 15s timeout timer
    const timeoutEntry = ctx.__timers.find(t => t.ms === 15000 && !t.cleared);
    assert.ok(timeoutEntry, '15s consult complete timeout must be scheduled');
    timeoutEntry.fn();
    assert.equal(completeBtn.disabled, false);
    assert.ok(errors.some(m => m.includes('timeout')), 'timeout error must notify user');

    // 3. headerConsultBack clears completing flag and terminates consult leg
    ctx.headerConsultComplete();
    assert.equal(completeBtn.disabled, true);
    ctx.headerConsultBack();
    assert.equal(leg.terminated, true);
    const stillCompleting = vm.runInContext('headerConsult ? headerConsult.completing : false', ctx);
    assert.equal(stillCompleting, false);
});

test('spa_router registers and runs page cleanup callbacks and blocks cross-origin hard navigation', () => {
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
                dispatchEvent() {},
                getElementById: () => null,
                querySelector: () => null,
                querySelectorAll: () => [],
            },
            history: { replaceState() {}, pushState() {} },
            location: { href: 'https://pbx.example/dashboard', origin: 'https://pbx.example' },
        },
    });
    if (initFn) initFn();

    assert.equal(typeof ctx.registerSpaCleanup, 'function');
    assert.equal(ctx._spaHardNavigateOrKeepCall('https://evil.example/steal'), false);
    assert.equal(ctx.location.href, 'https://pbx.example/dashboard');
});
