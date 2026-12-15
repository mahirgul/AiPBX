import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts, fakeElement } from './harness.mjs';

class FakeWebSocket {
    static CONNECTING = 0;
    static OPEN = 1;
    static instances = [];
    constructor(url) { this.url = url; this.readyState = FakeWebSocket.CONNECTING; this.closed = false; FakeWebSocket.instances.push(this); }
    close() { this.closed = true; }
    send() {}
}

function setup(withBadge = true) {
    FakeWebSocket.instances = [];
    const badge = fakeElement();
    return loadScripts(['chat_ws.js'], {
        elements: withBadge ? { 'chat-ws-status-badge': badge } : {},
        globals: { WebSocket: FakeWebSocket, CHAT_TOKEN: 'tok&en', ws: null },
    });
}

test('no badge on the page: no socket is opened', () => {
    const ctx = setup(false);
    ctx.initChatWebSocket();
    assert.equal(FakeWebSocket.instances.length, 0);
});

test('opens one socket with an encoded token and does not duplicate while connecting', () => {
    const ctx = setup();
    ctx.initChatWebSocket();
    ctx.initChatWebSocket();
    assert.equal(FakeWebSocket.instances.length, 1);
    assert.equal(FakeWebSocket.instances[0].url, 'wss://pbx.example/chat/ws?token=tok%26en&active=1');
});

test('reconnect is scheduled once (3 s) and a new schedule replaces the old timer', () => {
    const ctx = setup();
    ctx.scheduleChatReconnect();
    ctx.scheduleChatReconnect();
    const live = ctx.__timers.filter(t => !t.cleared);
    assert.equal(live.length, 1);
    assert.equal(live[0].ms, 3000);
});

test('cleanup closes the socket, detaches handlers and cancels the reconnect', () => {
    const ctx = setup();
    ctx.initChatWebSocket();
    const sock = FakeWebSocket.instances[0];
    sock.onclose = () => { throw new Error('must be detached'); };
    ctx.scheduleChatReconnect();
    ctx.cleanupChatWebSocket();
    assert.ok(sock.closed);
    assert.equal(sock.onclose, null);
    assert.equal(ctx._chatWsState.ws, null);
    assert.equal(ctx._chatWsState.intentionalClose, true);
    assert.ok(ctx.__timers.every(t => t.cleared));
});
