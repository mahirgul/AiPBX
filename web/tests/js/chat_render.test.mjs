import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

const ctx = loadScripts(['chat_render.js'], { globals: { currentReceipts: { read: 0, delivered: 0 } } });

test('sanitizeAttachmentUrl only allows the chat media paths', () => {
    assert.equal(ctx.sanitizeAttachmentUrl('/chat/media/a.png'), '/chat/media/a.png');
    assert.equal(ctx.sanitizeAttachmentUrl('  /media/b.jpg '), '/media/b.jpg');
    for (const bad of ['javascript:alert(1)', 'https://evil.example/x.png', '//evil.example/x', 'data:image/png;base64,AA', '', null, 42]) {
        assert.equal(ctx.sanitizeAttachmentUrl(bad), '', String(bad));
    }
});

test('formatFileSize', () => {
    assert.equal(ctx.formatFileSize(0), '0 B');
    assert.equal(ctx.formatFileSize(-5), '0 B');
    assert.equal(ctx.formatFileSize(512), '512 B');
    assert.equal(ctx.formatFileSize(1536), '1.5 KB');
    assert.equal(ctx.formatFileSize(5 * 1024 * 1024), '5 MB');
});

test('getSenderColor is stable per extension and has a default', () => {
    assert.equal(ctx.getSenderColor(''), '#3b82f6');
    assert.equal(ctx.getSenderColor('19000'), ctx.getSenderColor('19000'));
    assert.match(ctx.getSenderColor('19001'), /^#[0-9a-f]{6}$/);
});

test('statusFromReceipts: read wins over delivered, otherwise sent', () => {
    ctx.currentReceipts = { read: 10, delivered: 20 };
    assert.equal(ctx.statusFromReceipts(5), 'read');
    assert.equal(ctx.statusFromReceipts(15), 'delivered');
    assert.equal(ctx.statusFromReceipts(25), 'sent');
});

test('chatCallCardHtml escapes the caller name and ignores non-call messages', () => {
    assert.equal(ctx.chatCallCardHtml({ system_event: 'joined' }), '');
    const started = ctx.chatCallCardHtml({
        system_event: 'call_started', sender_name: '<img src=x onerror=alert(1)>',
        system_meta: JSON.stringify({ call_id: '7', video: '1' }),
    });
    assert.ok(!started.includes('<img'), started);
    assert.ok(started.includes('data-call-join="7"'));
    assert.ok(started.includes('fa-video'));
    const ended = ctx.chatCallCardHtml({ system_event: 'call_ended', system_meta: JSON.stringify({ call_id: '7', duration: '65' }) });
    assert.ok(ended.includes('data-call-ended="7"'));
    assert.ok(ended.includes('1:05'));
    // Broken meta must not throw.
    assert.ok(ctx.chatCallCardHtml({ system_event: 'call_ended', system_meta: '{bad' }).includes('0:00'));
});

test('openConversation switches cleanly from group chat to another group chat and back to direct chat', async () => {
    const mkEl = (id) => ({
        id,
        style: {},
        textContent: '',
        _innerHTML: '',
        classList: { add() {}, remove() {}, contains() { return false; }, toggle() {} },
        focus() {},
        get innerHTML() { return this._innerHTML; },
        set innerHTML(v) { this._innerHTML = String(v); },
    });

    const elements = new Map([
        ['chat-empty-state', mkEl('chat-empty-state')],
        ['chat-active-pane', mkEl('chat-active-pane')],
        ['active-target-name', mkEl('active-target-name')],
        ['active-target-ext', mkEl('active-target-ext')],
        ['active-target-status-text', mkEl('active-target-status-text')],
        ['active-target-call-btn', mkEl('active-target-call-btn')],
        ['active-group-info-btn', mkEl('active-group-info-btn')],
        ['chat-messages-scroll', mkEl('chat-messages-scroll')],
        ['chat-input-textarea', mkEl('chat-input-textarea')],
        ['chat-convs-list', mkEl('chat-convs-list')],
    ]);

    // Simulate #active-target-status-dot living inside #active-target-avatar:
    // setting avatarBox.innerHTML recreates or removes #active-target-status-dot.
    let statusDotEl = mkEl('active-target-status-dot');
    const avatarBox = mkEl('active-target-avatar');
    Object.defineProperty(avatarBox, 'innerHTML', {
        get() { return this._innerHTML; },
        set(v) {
            this._innerHTML = String(v);
            statusDotEl = this._innerHTML.includes('id="active-target-status-dot"')
                ? mkEl('active-target-status-dot')
                : null;
        },
    });
    elements.set('active-target-avatar', avatarBox);

    const chatCtx = loadScripts(['chat_render.js', 'chat.js'], {
        globals: {
            document: {
                readyState: 'complete',
                documentElement: { lang: 'en' },
                getElementById(id) {
                    if (id === 'active-target-status-dot') return statusDotEl;
                    return elements.get(id) || null;
                },
                querySelector() { return null; },
                querySelectorAll() { return []; },
                addEventListener() {},
                createElement() { return mkEl('div'); },
            },
            fetch: async () => ({ json: async () => ({ success: true, data: [] }) }),
            fetchGroupDetails() {},
            loadConversations() {},
            loadContacts() {},
            initChatWebSocket() {},
            cleanupChatWebSocket() {},
            renderConversationsList() {},
        },
    });

    await chatCtx.openConversation({ id: 10, type: 'group', title: 'Support', member_count: 3 }, false);
    assert.equal(statusDotEl, null, 'group chat removes direct presence dot from avatarBox');

    // Second group chat must not throw when #active-target-status-dot is already null.
    await chatCtx.openConversation({ id: 11, type: 'group', title: 'Sales', member_count: 2 }, false);

    // Switching back to a direct chat must recreate #active-target-status-dot and display it without throwing.
    await chatCtx.openConversation({ id: 20, type: 'direct', target_ext: '1001', target_name: '<Alice>', target_online: true }, false);
    assert.ok(statusDotEl !== null, 'direct chat recreates #active-target-status-dot');
    assert.equal(statusDotEl.style.display, 'block');
    assert.ok(!avatarBox.innerHTML.includes('<Alice'), 'direct avatar initial is HTML-escaped');
});
