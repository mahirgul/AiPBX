import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

const actions = [
    { slug: 'helpdesk-bridge', label: 'Open <b>ticket</b>', icon: 'fas fa-ticket-alt', href: '/apps/helpdesk-bridge' },
    { slug: 'evil', label: 'x', icon: 'fas fa-x', href: '//evil.example/' }, // wrong href: dropped
];
const query = url => new URLSearchParams(url.split('?')[1]);
const btn = n => ({ getAttribute: k => (k === 'data-plugin-action' ? String(n) : null) });

test('call actions: server-shaped list, escaped buttons, none without a number', () => {
    const c = loadScripts(['plugin_actions.js'], { globals: { URLSearchParams, CALL_ACTIONS: actions } });
    const PA = c.PluginActions;
    assert.deepEqual(PA.callActions().map(a => a.slug), ['helpdesk-bridge']);
    const html = PA.callButtons({ number: '+390811234567' }, 'btn cc-call-action', 12);
    assert.ok(html.includes('class="btn cc-call-action" data-plugin-action="0" data-item-id="12"'), html);
    assert.ok(!html.includes('<b>'));
    assert.equal(PA.callButtons({ number: '' }, 'x', 1), '');
    assert.equal(PA.callButtons({ number: '<script>' }, 'x', 1), '');
    assert.equal(PA.callButtons(null, 'x', 1), '');
    const none = loadScripts(['plugin_actions.js'], { globals: { URLSearchParams } });
    assert.equal(none.PluginActions.callButtons({ number: '123' }, 'x', 1), '', 'no actions from the server: no buttons');
});

test('a recent call opens the plugin page with the call data', () => {
    const c = loadScripts(['plugin_actions.js'], { globals: { URLSearchParams, CALL_ACTIONS: actions } });
    const url = c.PluginActions.callActionTarget(btn(0), {
        number: '+390811234567', name: 'Mario Rossi', direction: 'in', queue: 'Support', started_at: '2026-12-26 09:15:02',
        duration: 184, call_id: '1766740502.1234',
    });
    assert.ok(url.startsWith('/apps/helpdesk-bridge?'));
    const q = query(url);
    assert.equal(q.get('source'), 'call');
    assert.equal(q.get('reference'), 'call-1766740502.1234');
    assert.equal(q.get('number'), '+390811234567');
    assert.equal(q.get('name'), 'Mario Rossi');
    assert.equal(q.get('direction'), 'in');
    assert.equal(q.get('queue'), 'Support');
    assert.equal(q.get('started_at'), '2026-12-26 09:15:02');
    assert.equal(q.get('duration'), '184');
    assert.equal(q.get('call_id'), '1766740502.1234');
});

test('hostile or odd call data is cut or left out', () => {
    const c = loadScripts(['plugin_actions.js'], { globals: { URLSearchParams, CALL_ACTIONS: actions } });
    const PA = c.PluginActions;
    const q = query(PA.callUrl(PA.callActions()[0], {
        number: '1001', name: 'Eve\u0000\n<script>alert(1)</script>' + 'x'.repeat(300), direction: 'sideways',
        queue: 'Q\r\nX-Injected: 1', started_at: 'yesterday', duration: -5, call_id: '../../etc/passwd',
    }));
    assert.equal(q.get('reference'), null, 'bad call id: no reference');
    assert.equal(q.get('call_id'), null);
    assert.equal(q.get('direction'), null);
    assert.equal(q.get('started_at'), null);
    assert.equal(q.get('duration'), null);
    assert.equal(q.get('queue'), 'Q X-Injected: 1', 'control characters removed');
    assert.ok(Array.from(q.get('name')).length <= 120);
    assert.ok(!/[\u0000-\u001F]/.test(q.get('name')));
    assert.equal(PA.callActionTarget(btn(0), { number: 'a b' }), '', 'not a phone number');
    assert.equal(PA.callActionTarget(btn(3), { number: '1001' }), '', 'unknown action');
    assert.equal(PA.callActionTarget(btn(0), null), '', 'no call');
    // The call in progress has no Asterisk id yet: its reference is the start time.
    const live = query(PA.callUrl(PA.callActions()[0], { number: '1001', live_id: '1766740502123', started_at: PA.localDateTime(1766740502123) }));
    assert.equal(live.get('reference'), 'call-live-1766740502123');
    assert.match(live.get('started_at'), /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/);
});

test('recent calls in agent_ui.js get the buttons and a click opens the plugin page', async () => {
    const tbody = { innerHTML: '' };
    let clickHandler = null;
    const assigned = [];
    const c = loadScripts(['plugin_actions.js', 'agent_ui.js'], {
        globals: {
            URLSearchParams,
            CALL_ACTIONS: actions,
            escapeJsAttr: s => String(s).replace(/'/g, "\\'"),
            location: { assign: u => assigned.push(u) },
            document: {
                hidden: false,
                getElementById: id => (id === 'agent-cdr-table' ? tbody : null),
                querySelectorAll: () => [],
                addEventListener: (t, fn) => { if (t === 'click') clickHandler = fn; },
            },
            UIHelper: {
                ccGet: async () => ({
                    success: true, page: 1, total_pages: 1, cdrs: [
                        { id: 7, call_id: '1766740502.1234', start_time: '2026-12-26 09:15:02', caller_num: '+390811234567', duration: 184,
                            status: 'ANSWERED', peer: '+390811234567', peer_name: 'Mario Rossi', direction: 'in', queue_title: 'Support' },
                        { id: 8, call_id: '', start_time: '2026-12-26 09:20:00', caller_num: '', duration: 0, status: 'NO ANSWER', peer: '' },
                    ],
                }),
            },
        },
    });
    c.loadCdrs(1);
    await new Promise(r => setImmediate(r));
    assert.ok(tbody.innerHTML.includes('class="btn btn-secondary btn-xs cc-call-action" data-plugin-action="0" data-item-id="7"'), tbody.innerHTML);
    assert.ok(!tbody.innerHTML.includes('data-item-id="8"'), 'no number: no button');
    const target = { getAttribute: k => ({ 'data-plugin-action': '0', 'data-item-id': '7' })[k] ?? null };
    clickHandler({ target: { closest: sel => (sel === '.cc-call-action' ? target : null) }, preventDefault() {} });
    assert.equal(assigned.length, 1);
    const q = query(assigned[0]);
    assert.equal(q.get('reference'), 'call-1766740502.1234');
    assert.equal(q.get('name'), 'Mario Rossi');
    assert.equal(q.get('queue'), 'Support');
    const unknown = { getAttribute: k => ({ 'data-plugin-action': '0', 'data-item-id': '99' })[k] ?? null };
    clickHandler({ target: { closest: () => unknown }, preventDefault() {} });
    assert.equal(assigned.length, 1, 'a row that is not shown opens nothing');
});

test('the call in progress on the operator panel gets the button, filled from the web phone', () => {
    const byId = {};
    const el = id => (byId[id] = {
        id, dataset: {}, innerHTML: '', listeners: {}, classList: { toggle() {}, add() {}, remove() {} },
        addEventListener(t, fn) { (this.listeners[t] ||= []).push(fn); }, appendChild() {}, querySelector() { return null; },
    });
    ['operator-panel', 'cc-agent-root', 'operator-favorites', 'operator-incall-hint', 'operator-incall-actions'].forEach(el);
    const assigned = [];
    let call = { number: '+390811234567', name: '', direction: 'in', queue: 'q-support', connectedAt: 1766740502123 };
    loadScripts(['plugin_actions.js', 'operator_panel.js'], {
        globals: {
            URLSearchParams,
            CALL_ACTIONS: actions,
            CC_QUEUE_TITLES: { 'q-support': 'Support' },
            headerPhoneCanTransfer: () => call !== null,
            headerPhoneCurrentCall: () => call,
            fetch: () => new Promise(() => {}),
            UIHelper: { ccGet: () => new Promise(() => {}) },
            setInterval: () => 1,
            clearInterval() {},
            // The call is still up: the page must change without a reload, or the web phone hangs up.
            loadSPAPage: (u, push) => { assert.equal(push, true); assigned.push(u); },
            location: { assign: () => assert.fail('a full page load would drop the call in progress') },
            document: { hidden: false, getElementById: id => byId[id] || null, querySelectorAll: () => [], addEventListener() {} },
        },
    });
    const box = byId['operator-incall-actions'];
    assert.ok(box.innerHTML.includes('class="op-btn op-call-action" data-plugin-action="0" data-item-id="live"'), box.innerHTML);
    const target = { getAttribute: k => (k === 'data-plugin-action' ? '0' : null) };
    const click = () => byId['cc-agent-root'].listeners.click.forEach(fn => fn({ target: { closest: s => (s === '.op-call-action' ? target : null) }, preventDefault() {} }));
    click();
    assert.equal(assigned.length, 1);
    const q = query(assigned[0]);
    assert.equal(q.get('number'), '+390811234567');
    assert.equal(q.get('queue'), 'Support', 'queue name shown as its title');
    assert.equal(q.get('reference'), 'call-live-1766740502123');
    assert.equal(q.get('direction'), 'in');
    call = null; // the call ended before the click
    click();
    assert.equal(assigned.length, 1);
});
