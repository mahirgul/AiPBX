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
