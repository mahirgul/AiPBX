import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

const actions = [
    { slug: 'helpdesk-bridge', label: 'Open <b>ticket</b>', icon: 'fas fa-ticket-alt', href: '/apps/helpdesk-bridge' },
    { slug: 'evil', label: 'x', icon: 'a" onclick="alert(1)', href: 'https://evil.example/' }, // wrong href: dropped
    { slug: '../x', label: 'x', icon: 'fas fa-x', href: '/apps/../x' },                        // bad slug: dropped
    { slug: 'other', label: 'y', icon: 'x" onmouseover="alert(1)', href: '/apps/other' },     // bad icon: fallback
];
const ctx = loadScripts(['plugin_actions.js', 'chat_render.js'], {
    globals: { currentReceipts: { read: 0, delivered: 0 }, URLSearchParams, MY_EXT: '1000', CHAT_MESSAGE_ACTIONS: actions },
});
const PA = ctx.PluginActions;
const query = url => new URLSearchParams(url.split('?')[1]);

test('only server-shaped actions survive, and buttons escape label and icon', () => {
    assert.deepEqual(PA.chatActions().map(a => a.slug), ['helpdesk-bridge', 'other']);
    const html = ctx.chatMessageActionButtons({ id: 7, message: 'hi' });
    assert.ok(html.includes('class="chat-msg-action" data-plugin-action="0" data-item-id="7"'), html);
    assert.ok(!html.includes('<b>'), html);
    assert.ok(html.includes('Open &lt;b&gt;ticket&lt;/b&gt;'));
    assert.ok(!html.includes('onmouseover'), html);
    assert.ok(html.includes('<i class="fas fa-share-square">'), 'unsafe icon replaced');
    assert.equal(ctx.chatMessageActionButtons({ id: 7, is_deleted: true }), '');
    assert.equal(ctx.chatMessageActionButtons({ id: 7, msg_type: 'system' }), '');
    assert.equal(ctx.chatMessageActionButtons({ message: 'no id' }), '');
});

test('no actions at all when the server sent none or garbage', () => {
    const c = loadScripts(['plugin_actions.js'], { globals: { URLSearchParams, CHAT_MESSAGE_ACTIONS: '<script>' } });
    assert.equal(c.PluginActions.chatMessageButtons({ id: 1, message: 'x' }, 'chat-msg-action'), '');
    const many = Array.from({ length: 30 }, (_, i) => ({ slug: 'p' + i, label: 'L', href: '/apps/p' + i }));
    assert.equal(c.PluginActions.list(many).length, 10);
});

test('the URL carries the message, the author and the reference, on the plugin page only', () => {
    const url = PA.chatMessageUrl(PA.chatActions()[0], {
        id: 42, message: '\n  Printer on floor 2 is broken\nIt says E12', sender_ext: '1001', sender_name: 'Anna',
    }, '1000');
    assert.ok(url.startsWith('/apps/helpdesk-bridge?'));
    const q = query(url);
    assert.equal(q.get('title'), 'Printer on floor 2 is broken');
    assert.equal(q.get('description'), 'Printer on floor 2 is broken\nIt says E12');
    assert.equal(q.get('source'), 'chat');
    assert.equal(q.get('reference'), 'chat-msg-42');
    assert.equal(q.get('author'), 'Anna (1001)');
    assert.deepEqual([...q.keys()], ['title', 'description', 'source', 'reference', 'author']);
    const own = query(PA.chatMessageUrl(PA.chatActions()[0], { id: 1, message: 'x', sender_ext: '1000' }, '1000'));
    assert.equal(own.get('author'), null);
    const ctrl = query(PA.chatMessageUrl(PA.chatActions()[0], { id: 2, message: 'x', sender_ext: '1001', sender_name: 'A\u0000\nB' }, '1000'));
    assert.equal(ctrl.get('author'), 'A B (1001)', 'control characters removed from the author');
});

test('files use their name, long text is cut and the address stays short', () => {
    const file = query(PA.chatMessageUrl(PA.chatActions()[0], { id: 3, msg_type: 'file', file_name: 'log.txt', message: '' }, '1000'));
    assert.equal(file.get('title'), 'log.txt');
    assert.equal(file.get('description'), 'log.txt');
    const longUrl = PA.chatMessageUrl(PA.chatActions()[0], { id: 4, message: 'Ж'.repeat(5000) + '😀' }, '1000');
    assert.ok(longUrl.length <= 6000, String(longUrl.length));
    const q = query(longUrl);
    assert.ok(Array.from(q.get('title')).length <= 120);
    assert.ok(!q.get('description').includes('\uFFFD'));
    // The shortening always ends, even when only the description can shrink.
    assert.ok(PA.buildUrl('/apps/x', { description: '😀'.repeat(9000) }, 'description').length <= 6000);
});

test('a click only follows a known action on a live message', () => {
    const btn = n => ({ getAttribute: k => (k === 'data-plugin-action' ? String(n) : null) });
    const msg = { id: 5, message: 'Hello', sender_ext: '1001', sender_name: 'Anna' };
    assert.ok(PA.chatActionTarget(btn(0), msg, '1000').startsWith('/apps/helpdesk-bridge?'));
    assert.equal(PA.chatActionTarget(btn(1), msg, '1000').split('?')[0], '/apps/other');
    assert.equal(PA.chatActionTarget(btn(7), msg, '1000'), '', 'unknown index');
    assert.equal(PA.chatActionTarget(btn('x'), msg, '1000'), '', 'not a number');
    assert.equal(PA.chatActionTarget(btn(0), { ...msg, is_deleted: true }, '1000'), '', 'deleted message');
    assert.equal(PA.chatActionTarget(btn(0), { ...msg, msg_type: 'system' }, '1000'), '', 'system message');
    assert.equal(PA.chatActionTarget(btn(0), null, '1000'), '', 'message not shown');
});

/** A tiny DOM for operator_panel.js: elements by id, created elements, and closest() on fake targets. */
function operatorDom() {
    const byId = {};
    const el = (id, extra = {}) => {
        const e = {
            id, dataset: {}, style: {}, children: [], innerHTML: '', textContent: '', value: '', scrollTop: 0, scrollHeight: 0,
            listeners: {},
            classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
            addEventListener(t, fn) { (this.listeners[t] ||= []).push(fn); },
            appendChild(c) { this.children.push(c); return c; },
            querySelector() { return null; },
            scrollIntoView() {},
            focus() {},
            ...extra,
        };
        if (id) byId[id] = e;
        return e;
    };
    ['operator-panel', 'cc-agent-root', 'operator-chat', 'op-chat-title', 'op-chat-list', 'op-chat-input', 'op-chat-actions'].forEach(id => el(id));
    return {
        byId,
        document: {
            hidden: false,
            getElementById: id => byId[id] || null,
            querySelectorAll: () => [],
            addEventListener() {},
            createElement: () => el(null),
        },
    };
}

test('the operator panel mini chat shows the same actions and opens the same address', async () => {
    const dom = operatorDom();
    let listener = null;
    const assigned = [];
    const chat = {
        ext: '1000',
        conversations: [],
        on(fn) { listener = fn; },
        setViewing() {},
        markRead() {},
        openDirect: async () => ({ id: 9 }),
        messages: async () => [
            { id: 51, conversation_id: 9, sender_ext: '1001', msg_type: 'text', message: 'VPN is down\nsince 9:00', created_at: '2026-12-26T09:05:00' },
            { id: 52, conversation_id: 9, sender_ext: '1000', msg_type: 'text', message: 'Looking', created_at: '2026-12-26T09:06:00' },
            { id: 53, conversation_id: 9, sender_ext: '1001', msg_type: 'system', message: 'joined', created_at: '2026-12-26T09:07:00' },
        ],
    };
    const ctx = loadScripts(['plugin_actions.js', 'operator_panel.js'], {
        globals: {
            URLSearchParams,
            document: dom.document,
            CHAT_MESSAGE_ACTIONS: actions,
            AiPBXChat: chat,
            SYSTEM_EXTENSIONS: [{ extension: '1001', full_name: 'Anna Bianchi' }],
            fetch: () => new Promise(() => {}),
            UIHelper: { ccGet: () => new Promise(() => {}) },
            setInterval: () => 1,
            clearInterval() {},
            location: { assign: u => assigned.push(u) },
        },
    });
    assert.ok(ctx.AiPBXChat.openHandler, 'the panel hooked into the chat');
    ctx.AiPBXChat.openHandler('1001');
    await new Promise(r => setImmediate(r));
    await new Promise(r => setImmediate(r));
    const rows = dom.byId['op-chat-list'].children;
    assert.equal(rows.length, 3);
    assert.ok(rows[0].innerHTML.includes('class="op-msg-action" data-plugin-action="0" data-item-id="51"'), rows[0].innerHTML);
    assert.ok(rows[1].innerHTML.includes('data-item-id="52"'), 'own messages get the action too');
    assert.ok(!rows[2].innerHTML.includes('op-msg-action'), 'no action on system messages');
    assert.ok(!rows[0].innerHTML.includes('<b>'));

    const click = (index, id) => {
        const target = { dataset: { itemId: String(id) }, getAttribute: k => (k === 'data-plugin-action' ? String(index) : null) };
        const ev = { target: { closest: sel => (sel === '.op-msg-action' ? target : null) }, preventDefault() {} };
        dom.byId['cc-agent-root'].listeners.click.forEach(fn => fn(ev));
    };
    click(0, 51);
    assert.equal(assigned.length, 1);
    const q = query(assigned[0]);
    assert.ok(assigned[0].startsWith('/apps/helpdesk-bridge?'));
    assert.equal(q.get('title'), 'VPN is down');
    assert.equal(q.get('reference'), 'chat-msg-51');
    assert.equal(q.get('author'), 'Anna Bianchi (1001)', 'the colleague name comes from the panel');
    click(0, 52);
    assert.equal(query(assigned[1]).get('author'), null, 'own message: no author');
    click(5, 51);   // unknown action
    click(0, 999);  // message not in the mini chat
    assert.equal(assigned.length, 2);
    assert.equal(typeof listener, 'function');
});

test('PluginActions.navigate prefers loadSPAPage so active WebRTC calls survive', () => {
    const spaCalls = [];
    const fallbackCalls = [];
    const c = loadScripts(['plugin_actions.js'], {
        globals: {
            URLSearchParams,
            loadSPAPage: (u, push) => spaCalls.push([u, push]),
            location: { assign: u => fallbackCalls.push(u) },
        },
    });
    c.PluginActions.navigate('/apps/helpdesk-bridge?title=Hi');
    assert.deepEqual(spaCalls, [['/apps/helpdesk-bridge?title=Hi', true]]);
    assert.equal(fallbackCalls.length, 0);
    c.PluginActions.navigate('');
    assert.equal(spaCalls.length, 1);
});
