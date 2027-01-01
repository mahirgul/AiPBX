/*
 * Always-on chat connection, loaded on every portal page (app_footer.php) for
 * users who may use the chat.
 *
 * The chat page opened its WebSocket only while /chat was shown and closed it
 * when leaving. So, like a phone that only rings while you look at it:
 *   - a user was "online" in the chat only while on /chat, and only with the
 *     tab in front (set_active follows document.hidden);
 *   - a message arriving on any other page gave no sign at all.
 * This keeps one extra connection open on every page, the way the web phone
 * stays registered:
 *   - it reports the user as active while the portal is open, so presence
 *     follows the portal session like the extension's registration does;
 *   - on a new message from someone else that the user is not looking at, it
 *     shows a toast, a desktop notification when the tab is in the background
 *     (click opens the conversation) and plays a short sound outside /chat
 *     (chat.js already plays one there);
 *   - it keeps an unread counter on the sidebar Chat item and in the tab title.
 */
(() => {
    if (window._chatGlobal) return;
    const st = window._chatGlobal = {
        ws: null,
        token: '',
        ext: '',
        retry: 0,
        timer: null,
        unread: 0,
        unreadTimer: null,
        baseTitle: document.title,
        convs: [],
        listeners: [],
        viewing: null,
    };

    const onChatPage = () => window.location.pathname.startsWith('/chat');

    async function getToken() {
        try {
            const csrfMeta = document.querySelector('meta[name="csrf-token"]');
            const csrfToken = (csrfMeta && csrfMeta.getAttribute('content')) || (window.CSRF_TOKEN || '');
            const res = await fetch('/api/chat_token.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: csrfToken ? { 'X-CSRF-Token': csrfToken } : {},
            });
            if (!res.ok) return false;
            const json = await res.json();
            if (json && json.success && json.token) {
                st.token = json.token;
                st.ext = String((json.user && json.user.extension) || '');
                return true;
            }
        } catch (_) {}
        return false;
    }

    async function chatFetch(url, opts, retried = false) {
        if (!st.token && !(await getToken())) return null;
        const o = Object.assign({ cache: 'no-store' }, opts || {});
        o.headers = Object.assign(
            { Authorization: 'Bearer ' + st.token },
            o.body ? { 'Content-Type': 'application/json' } : {},
            o.headers || {}
        );
        const res = await fetch(url, o);
        if (res.status === 401 && !retried) {
            st.token = '';
            if (await getToken()) return chatFetch(url, opts, true);
        }
        return res;
    }

    async function connect() {
        clearTimeout(st.timer);
        if (!st.token && !(await getToken())) return schedule(60000);
        const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
        let ws;
        try {
            ws = new WebSocket(`${proto}//${window.location.host}/chat/ws?token=${encodeURIComponent(st.token)}&active=1`);
        } catch (_) {
            return schedule();
        }
        st.ws = ws;
        ws.onopen = () => { st.retry = 0; refreshUnread(); };
        ws.onmessage = (e) => {
            const lines = (e.data || '').split('\n');
            for (const line of lines) {
                if (!line.trim()) continue;
                let evt;
                try { evt = JSON.parse(line); } catch (_) { continue; }
                st.listeners.forEach(fn => { try { fn(evt); } catch (_) {} });
                if (evt.event === 'new_message' && evt.data) onMessage(evt.data);
                else if (evt.event === 'external_message' && evt.data) onExternalMessage(evt.data);
                else if (evt.event === 'messages_read' || evt.event === 'conversation_deleted') refreshUnreadSoon();
            }
        };
        ws.onclose = (e) => {
            st.ws = null;
            // An expired / rejected token: get a new one before the next try.
            if (e && (e.code === 1008 || e.code === 4001 || e.code === 4401)) st.token = '';
            schedule();
        };
        ws.onerror = () => {};
    }

    function schedule(ms) {
        clearTimeout(st.timer);
        st.retry = Math.min(st.retry + 1, 6);
        // A failed attempt may be a stale token: refresh it from the second try on.
        if (st.retry > 1) st.token = '';
        st.timer = setTimeout(connect, ms || Math.min(30000, 1000 * Math.pow(2, st.retry)));
    }

    // ---- new messages ------------------------------------------------------
    function preview(m) {
        if (m.msg_type === 'text' || !m.msg_type || m.system_event === 'app_notice') return String(m.message || '').slice(0, 120);
        return __('js.chat_global.attachment') + (m.file_name ? ' ' + m.file_name : '');
    }

    function onMessage(m) {
        // System messages stay quiet, except a notice from an app (PluginChat::notice).
        if (!m || String(m.sender_ext) === st.ext || (m.msg_type === 'system' && m.system_event !== 'app_notice')) {
            refreshUnreadSoon();
            return;
        }
        const looking = !document.hidden && ((onChatPage() && window.currentConvId === m.conversation_id) || st.viewing === m.conversation_id);
        refreshUnreadSoon();
        if (looking) return;
        const who = m.sender_name || m.sender_ext || '';
        const text = preview(m);
        if (window.notify) window.notify.info('💬 ' + __('js.chat_global.from', who) + (text ? ': ' + text : ''), 8000);
        if (!onChatPage()) beep();
        if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
            try {
                const n = new Notification('💬 ' + __('js.chat_global.from', who), { body: text, icon: '/favicon.ico', tag: 'aipbx_chat_' + m.conversation_id });
                n.onclick = () => {
                    window.focus();
                    openChat(m);
                    n.close();
                };
            } catch (_) {}
        }
    }

    function onExternalMessage(d) {
        if (!d) return;
        const channel = String(d.channel || '').trim();
        const threadId = String(d.thread_id || '').trim();
        if (!/^[a-z0-9][a-z0-9-]{1,47}$/.test(channel)) return;
        const viewingChannel = !document.hidden && window.location.pathname === '/apps/' + channel;
        if (viewingChannel) return;
        const who = String(d.title || channel);
        const text = String(d.text || '').slice(0, 120);
        if (window.notify) window.notify.info('💬 ' + __('js.chat_global.from', who) + (text ? ': ' + text : ''), 8000);
        if (!onChatPage()) beep();
        if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
            try {
                const safeTag = ('aipbx_ext_' + channel + '_' + threadId).replace(/[^A-Za-z0-9._:-]/g, '_');
                const n = new Notification('💬 ' + __('js.chat_global.from', who), { body: text, icon: '/favicon.ico', tag: safeTag });
                n.onclick = () => {
                    window.focus();
                    const href = '/apps/' + channel + (/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/.test(threadId) ? '?focus=' + encodeURIComponent(threadId) : '');
                    if (typeof window.loadSPAPage === 'function') window.loadSPAPage(href, true);
                    else window.location.href = href;
                    n.close();
                };
            } catch (_) {}
        }
    }

    function openChat(m) {
        const conv = m && m.conversation_id ? st.convs.find(c => c.id === m.conversation_id) : null;
        const isAppNotice = !!(m && m.system_event === 'app_notice');
        const isDirect = !isAppNotice && (!conv || conv.type === 'direct');
        // A page that can answer in place (the operator panel's mini chat) goes first for direct chats.
        if (isDirect && m && m.sender_ext && window.AiPBXChat && typeof window.AiPBXChat.openHandler === 'function'
            && window.AiPBXChat.openHandler(String(m.sender_ext))) return;
        const url = '/chat' + (isDirect && m && m.sender_ext ? '?ext=' + encodeURIComponent(m.sender_ext) : '');
        if (typeof window.loadSPAPage === 'function') window.loadSPAPage(url, true);
        else window.location.href = url;
    }

    let audioCtx = null;
    function beep() {
        try {
            audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
            if (audioCtx.state === 'suspended') audioCtx.resume();
            const osc = audioCtx.createOscillator(), gain = audioCtx.createGain();
            osc.connect(gain); gain.connect(audioCtx.destination);
            osc.type = 'sine';
            osc.frequency.setValueAtTime(587.33, audioCtx.currentTime);
            osc.frequency.setValueAtTime(880, audioCtx.currentTime + 0.08);
            gain.gain.setValueAtTime(0.12, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + 0.3);
            osc.start(); osc.stop(audioCtx.currentTime + 0.3);
        } catch (_) {}
    }

    // ---- unread counter ----------------------------------------------------
    function refreshUnreadSoon() {
        clearTimeout(st.unreadTimer);
        st.unreadTimer = setTimeout(refreshUnread, 600);
    }

    async function refreshUnread() {
        try {
            const res = await chatFetch('/chat/api/conversations', {});
            if (!res || !res.ok) return;
            const json = await res.json();
            const list = Array.isArray(json) ? json : (json.conversations || json.data || []);
            st.convs = list;
            st.listeners.forEach(fn => { try { fn({ event: 'conversations', data: list }); } catch (_) {} });
            st.unread = list.reduce((sum, c) => sum + (Number(c.unread_count) || 0), 0);
            showUnread();
        } catch (_) {}
    }

    function showUnread() {
        const link = document.querySelector('a[href="/chat"]');
        if (link) {
            let badge = link.querySelector('.chat-unread-badge');
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'badge badge-danger chat-unread-badge';
                link.appendChild(badge);
            }
            badge.textContent = st.unread > 99 ? '99+' : String(st.unread);
            badge.style.display = st.unread > 0 ? '' : 'none';
        }
        // The Chat item may sit in a closed sidebar group: repeat the counter on
        // the group header (hidden while the group is open and the item shows it).
        const group = link ? link.closest('.nav-group') : null;
        const toggle = group ? group.querySelector('.nav-toggle-btn .toggle-title') : null;
        if (toggle) {
            let gb = toggle.querySelector('.chat-unread-group');
            if (!gb) {
                gb = document.createElement('span');
                gb.className = 'badge badge-danger chat-unread-group';
                toggle.appendChild(gb);
            }
            gb.textContent = st.unread > 99 ? '99+' : String(st.unread);
            gb.style.display = st.unread > 0 ? '' : 'none';
        }
        // Sidebar split into Operations / Settings: repeat it on the section button
        // the Chat group belongs to, hidden while that section is the one shown.
        const secBtn = group ? document.getElementById('sb-sec-' + (group.getAttribute('data-section') || 'ops')) : null;
        if (secBtn) {
            let sb = secBtn.querySelector('.chat-unread-section');
            if (!sb) {
                sb = document.createElement('span');
                sb.className = 'badge badge-danger chat-unread-section';
                secBtn.appendChild(sb);
            }
            sb.textContent = st.unread > 99 ? '99+' : String(st.unread);
            sb.style.display = st.unread > 0 ? '' : 'none';
        }
        const base = document.title.replace(/^\(\d+\+?\)\s*/, '');
        document.title = st.unread > 0 ? '(' + (st.unread > 99 ? '99+' : st.unread) + ') ' + base : base;
    }

    // Small API for other page scripts (the operator panel's mini chat).
    async function api(path, opts) {
        const res = await chatFetch('/chat/api/' + path, opts);
        if (!res) throw new Error('no token');
        if (!res.ok) return null;
        try {
            return await res.json();
        } catch (_) {
            return null;
        }
    }

    window.AiPBXChat = {
        get ext() { return st.ext; },
        get conversations() { return st.convs; },
        on(fn) { st.listeners.push(fn); },
        off(fn) { st.listeners = st.listeners.filter(f => f !== fn); },
        // The conversation shown by a page script: no toast / notification for it.
        setViewing(convId) { st.viewing = convId || null; },
        async openDirect(ext) {
            const j = await api('conversations/direct', { method: 'POST', body: JSON.stringify({ target_extension: String(ext) }) });
            return j && j.success ? j.conversation : null;
        },
        async messages(convId, limit) {
            const j = await api('messages?conversation_id=' + encodeURIComponent(convId) + '&limit=' + (limit || 30));
            return j && j.success && Array.isArray(j.messages) ? j.messages : [];
        },
        async send(convId, text) {
            const payload = { action: 'send_message', conversation_id: convId, msg_type: 'text', message: text };
            if (st.ws && st.ws.readyState === WebSocket.OPEN) {
                st.ws.send(JSON.stringify(payload));
                return true;
            }
            const j = await api('messages', { method: 'POST', body: JSON.stringify(payload) });
            if (j && j.success) {
                if (j.message) {
                    const evt = { event: 'new_message', data: j.message };
                    st.listeners.forEach(fn => { try { fn(evt); } catch (_) {} });
                }
                refreshUnreadSoon();
                return true;
            }
            return false;
        },
        markRead(convId, lastId) {
            if (st.ws && st.ws.readyState === WebSocket.OPEN) {
                st.ws.send(JSON.stringify({ action: 'mark_read', conversation_id: convId, last_message_id: lastId || 0 }));
            } else {
                api('read', { method: 'POST', body: JSON.stringify({ conversation_id: convId, last_message_id: lastId || 0 }) }).catch(() => {});
            }
            refreshUnreadSoon();
        }
    };
    document.dispatchEvent(new CustomEvent('aipbx:chatReady'));

    // SPA navigation rebuilds the title (and possibly the sidebar): put the counter back.
    document.addEventListener('spa:pageLoaded', () => setTimeout(refreshUnread, 800));
    connect();
})();
