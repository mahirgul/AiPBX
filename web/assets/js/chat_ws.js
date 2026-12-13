/* WebSocket transport & connection lifecycle for templates/views/chat/index.php */

// Chat WebSocket & page state manager (singleton)
window._chatWsState = window._chatWsState || {
    ws: null,
    reconnectTimer: null,
    intentionalClose: false
};

function getChatWs() {
    return window._chatWsState ? window._chatWsState.ws : null;
}


function setChatWsBadge(statusCls, label) {
    const badge = document.getElementById('chat-ws-status-badge');
    if (!badge) return;
    badge.className = 'ui-status-icon-pill ' + statusCls;
    badge.setAttribute('data-tip', label);
    badge.setAttribute('aria-label', label);
    if (!badge.querySelector('i')) {
        badge.innerHTML = '<i class="fas fa-wifi" aria-hidden="true"></i>';
    }
}

// 1. WebSocket connection and lifecycle
function initChatWebSocket() {
    const badge = document.getElementById('chat-ws-status-badge');
    if (!badge) {
        return; // do nothing when the page has no badge
    }

    const state = window._chatWsState;

    // Already connected or connecting: do not open a duplicate socket!
    if (state.ws && (state.ws.readyState === WebSocket.OPEN || state.ws.readyState === WebSocket.CONNECTING)) {
        ws = state.ws;
        if (state.ws.readyState === WebSocket.OPEN) {
            setChatWsBadge('status-success', __('js.chat.connected'));
        }
        return;
    }

    // Clear the pending reconnect timer
    if (state.reconnectTimer) {
        clearTimeout(state.reconnectTimer);
        state.reconnectTimer = null;
    }

    state.intentionalClose = false;

    // Reset the previous socket's listeners so its close does not trigger a reconnect
    if (state.ws) {
        try {
            state.ws.onopen = null;
            state.ws.onclose = null;
            state.ws.onerror = null;
            state.ws.onmessage = null;
            state.ws.close();
        } catch(e) {}
        state.ws = null;
    }

    const wsProto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
    const wsUrl = `${wsProto}//${window.location.host}/chat/ws?token=${encodeURIComponent(window.CHAT_TOKEN)}&active=${document.hidden ? 0 : 1}`;

    setChatWsBadge('status-warning', __('js.chat.connecting'));

    try {
        state.ws = new WebSocket(wsUrl);
        ws = state.ws;
    } catch(err) {
        console.error('[Chat WS] WebSocket create error:', err);
        setChatWsBadge('status-danger', __('js.chat.conn_error'));
        scheduleChatReconnect();
        return;
    }

    state.ws.onopen = function() {
        ws = state.ws;
        sendChatActive();
        if (state.reconnectTimer) {
            clearTimeout(state.reconnectTimer);
            state.reconnectTimer = null;
        }
        setChatWsBadge('status-success', __('js.chat.connected'));
    };

    state.ws.onclose = function(ev) {
        ws = null;
        if (state.intentionalClose || !document.getElementById('chat-ws-status-badge')) {
            return;
        }
        setChatWsBadge('status-danger', __('js.chat.reconnecting'));
        scheduleChatReconnect();
    };

    state.ws.onerror = function(err) {
        console.warn('[Chat WS] socket warning/error:', err);
    };

    state.ws.onmessage = function(e) {
        try {
            const lines = (e.data || '').split('\n');
            for (const line of lines) {
                if (line.trim()) {
                    const data = JSON.parse(line);
                    handleWsEvent(data);
                }
            }
        } catch (ex) {
            console.error('[Chat WS] JSON parse error:', ex);
        }
    };
}

function scheduleChatReconnect() {
    const state = window._chatWsState;
    if (!state) return;
    if (state.reconnectTimer) {
        clearTimeout(state.reconnectTimer);
    }
    state.reconnectTimer = setTimeout(() => {
        state.reconnectTimer = null;
        if (document.getElementById('chat-ws-status-badge')) {
            initChatWebSocket();
        }
    }, 3000);
}

function cleanupChatWebSocket() {
    const state = window._chatWsState;
    if (!state) return;
    state.intentionalClose = true;
    if (state.reconnectTimer) {
        clearTimeout(state.reconnectTimer);
        state.reconnectTimer = null;
    }
    if (state.ws) {
        try {
            state.ws.onopen = null;
            state.ws.onclose = null;
            state.ws.onerror = null;
            state.ws.onmessage = null;
            state.ws.close();
        } catch(e) {}
        state.ws = null;
        ws = null;
    }
}


function sendChatActive() {
    if (ws && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify({ action: 'set_active', active: !document.hidden }));
    }
}
if (!window.__chatVisibilityHooked) {
    window.__chatVisibilityHooked = true;
    document.addEventListener('visibilitychange', function () { sendChatActive(); });
}

