/*
 * Operator panel on the call center agent page (templates/views/cc_agent/index.php).
 *
 * The page opens by itself when an agent answers, so a receptionist who is a
 * queue member lands here with the caller on the line. From here she can:
 *   - search an extension, a number or a name (extensions + phone book) and
 *   - press a favourite colleague (live presence, from Contacts & favourites)
 * to transfer the call (blind) or consult first; with no call, to call them.
 * "Consult" appears when the web phone supports attended transfer
 * (headerConsultStart); the call state comes from the web phone through
 * headerPhoneCanTransfer() and the "phone:callstate" event.
 */
(() => {
    if (window._operatorPanelLoaded) return;
    window._operatorPanelLoaded = true;

    const POLL_MS = 5000;
    const PAGE_SIZE = 10;
    let pollTimer = null;
    let pagerState = { fav: 1, rc: 1, rchat: 1 };

    function paginateItems(prefix, items) {
        const total = items.length;
        const totalPages = Math.max(1, Math.ceil(total / PAGE_SIZE));
        let cur = Math.max(1, Math.min(totalPages, pagerState[prefix] || 1));
        pagerState[prefix] = cur;
        const wrap = document.getElementById(prefix + '-pager');
        if (wrap) wrap.classList.toggle('op-hidden', total <= PAGE_SIZE);
        const info = document.getElementById(prefix + '-page-info');
        if (info) info.textContent = cur + ' / ' + totalPages;
        const prev = document.getElementById(prefix + '-prev-btn');
        if (prev) prev.disabled = cur <= 1;
        const next = document.getElementById(prefix + '-next-btn');
        if (next) next.disabled = cur >= totalPages;
        const start = (cur - 1) * PAGE_SIZE;
        return items.slice(start, start + PAGE_SIZE);
    }
    let allPresenceContacts = [];
    let contactByExt = {};
    let favorites = [];
    let externalFavorites = [];
    let extFavMap = {};
    let presenceByExt = {};
    let recentContacts = [];
    let results = [];
    let resultIndex = -1;
    let searchTimer = null;
    let searchSeq = 0;

    const root = () => document.getElementById('operator-panel');
    const cardsRoot = () => document.getElementById('cc-agent-root') || document.getElementById('cc-agent-cards') || root();
    const inCall = () => typeof window.headerPhoneCanTransfer === 'function' && window.headerPhoneCanTransfer();
    const canConsult = () => typeof window.headerConsultStart === 'function';
    const canChat = () => !!window.AiPBXChat;
    let chatUnread = {};   // extension -> unread messages from that colleague
    let mini = null;       // open mini chat: { ext, name, convId, lastId }
    let miniMsgs = new Map(); // id -> message shown in the mini chat (for plugin actions)
    let recentChats = [];  // direct conversations, unread first, then the latest
    let sendingMini = false;

    function act(action, number) {
        if (!number) return;
        if (action === 'chat') {
            openMini(number);
            return;
        }
        if (action === 'transfer' && typeof window.headerPhoneTransfer === 'function') {
            window.headerPhoneTransfer(number);
        } else if (action === 'consult' && canConsult()) {
            window.headerConsultStart(number);
        } else if (action === 'call') {
            const input = document.getElementById('header-quick-dial-input');
            if (input) input.value = number;
            if (typeof window.headerPhoneMakeCall === 'function') window.headerPhoneMakeCall(false);
        }
        const search = document.getElementById('operator-search');
        if (search) search.value = '';
        renderResults([], '');
    }

    function normNum(num) {
        return String(num || '').replace(/[^0-9+*#]/g, '');
    }

    function starButton(contact) {
        if (!contact || !contact.id) return '';
        const isFav = !!contact.is_favorite;
        const tip = __(isFav ? 'js.contacts.unfavorite' : 'js.contacts.favorite');
        return `<button type="button" class="op-btn op-btn-star${isFav ? ' is-favorite' : ''}" data-op="favorite" data-user-id="${Number(contact.id)}" data-tip="${escapeHtml(tip)}" aria-label="${escapeHtml(tip)}"><i class="${isFav ? 'fas' : 'far'} fa-star"></i></button>`;
    }

    function externalStarButton(number, label) {
        const clean = normNum(number);
        if (clean.length < 2) return '';
        const isFav = !!extFavMap[clean];
        const tip = __(isFav ? 'js.contacts.unfavorite' : 'js.contacts.favorite');
        return `<button type="button" class="op-btn op-btn-star${isFav ? ' is-favorite' : ''}" data-op="favorite_ext" data-number="${escapeHtml(clean)}" data-label="${escapeHtml(label || '')}" data-tip="${escapeHtml(tip)}" aria-label="${escapeHtml(tip)}"><i class="${isFav ? 'fas' : 'far'} fa-star"></i></button>`;
    }

    async function toggleExternalFavorite(number, label, btn) {
        const clean = normNum(number);
        if (clean.length < 2) return;
        if (btn) btn.disabled = true;
        try {
            const body = new FormData();
            body.append('csrf_token', window.CSRF_TOKEN || '');
            body.append('action', 'toggle_external_favorite');
            body.append('number', clean);
            body.append('label', label || '');
            const res = await fetch('/api/contacts_presence.php', { method: 'POST', body, credentials: 'same-origin' });
            const json = await res.json();
            if (!json.success) {
                if (window.notify) window.notify.error(json.error || __('js.common.connection_error'));
                return;
            }
            if (json.is_favorite) {
                if (!extFavMap[clean]) {
                    const entry = { number: clean, label: json.label || label || '' };
                    externalFavorites.push(entry);
                    extFavMap[clean] = entry;
                }
            } else {
                delete extFavMap[clean];
                externalFavorites = externalFavorites.filter(x => normNum(x.number) !== clean);
            }
            renderFavorites();
            renderRecentContacts();
            const search = document.getElementById('operator-search');
            if (search && search.value.trim() && results.length) {
                renderResults(results, search.value.trim());
            }
        } catch (_) {
            if (window.notify) window.notify.error(__('js.common.connection_error'));
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function toggleFavorite(userId, btn) {
        if (!userId) return;
        if (btn) btn.disabled = true;
        try {
            const body = new FormData();
            body.append('csrf_token', window.CSRF_TOKEN || '');
            body.append('action', 'toggle_favorite');
            body.append('target_user_id', String(userId));
            const res = await fetch('/api/contacts_presence.php', { method: 'POST', body, credentials: 'same-origin' });
            const json = await res.json();
            if (!json.success) {
                if (window.notify) window.notify.error(json.error || __('js.common.connection_error'));
                return;
            }
            const item = allPresenceContacts.find(c => Number(c.id) === Number(userId));
            if (item) {
                item.is_favorite = !!json.is_favorite;
                favorites = allPresenceContacts.filter(c => c.is_favorite);
            }
            renderFavorites();
            const search = document.getElementById('operator-search');
            if (search && search.value.trim() && results.length) {
                renderResults(results, search.value.trim());
            }
        } catch (_) {
            if (window.notify) window.notify.error(__('js.common.connection_error'));
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function chatButton(ext) {
        if (!canChat() || !ext || String(ext) === String(window.AiPBXChat.ext)) return '';
        const dot = chatUnread[ext] ? `<span class="op-chat-dot">${chatUnread[ext] > 9 ? '9+' : chatUnread[ext]}</span>` : '';
        return `<button type="button" class="op-btn op-btn-chat" data-op="chat" data-number="${escapeHtml(ext)}" title="${escapeHtml(__('js.operator.chat'))}"><i class="fas fa-comment-dots"></i>${dot}</button>`;
    }

    function buttons(number) {
        const n = escapeHtml(number);
        if (!inCall()) {
            return `<button type="button" class="op-btn" data-op="call" data-number="${n}" title="${escapeHtml(__('js.operator.call'))}"><i class="fas fa-phone"></i></button>`;
        }
        let html = `<button type="button" class="op-btn op-btn-go" data-op="transfer" data-number="${n}" title="${escapeHtml(__('js.operator.transfer'))}"><i class="fas fa-exchange-alt"></i></button>`;
        if (canConsult()) {
            html += `<button type="button" class="op-btn op-btn-go" data-op="consult" data-number="${n}" title="${escapeHtml(__('js.operator.consult'))}"><i class="fas fa-people-arrows"></i></button>`;
        }
        return html;
    }

    // Plugin actions on the call in progress ("Open ticket"), from the web phone (plugin_actions.js).
    function currentCall() {
        const c = inCall() && typeof window.headerPhoneCurrentCall === 'function' ? window.headerPhoneCurrentCall() : null;
        if (!c) return null;
        const titles = window.CC_QUEUE_TITLES || {};
        return {
            number: c.number,
            name: c.name || (contactByExt[c.number] ? contactByExt[c.number].name : ''),
            direction: c.direction,
            queue: (c.queue && Object.prototype.hasOwnProperty.call(titles, c.queue) ? titles[c.queue] : c.queue) || '',
            started_at: c.connectedAt ? window.PluginActions.localDateTime(c.connectedAt) : '',
            live_id: c.connectedAt ? String(c.connectedAt) : '',
        };
    }

    function renderCallActions() {
        const box = document.getElementById('operator-incall-actions');
        if (!box) return;
        const call = window.PluginActions ? currentCall() : null;
        box.innerHTML = call ? window.PluginActions.callButtons(call, 'op-btn op-call-action', 'live') : '';
    }

    // ---- favourites with presence ----------------------------------------
    function renderFavorites() {
        const box = document.getElementById('operator-favorites');
        if (!box) return;
        const hint = document.getElementById('operator-incall-hint');
        if (hint) hint.classList.toggle('op-hidden', !inCall());
        renderCallActions();
        if (!favorites.length && !externalFavorites.length) {
            paginateItems('fav', []);
            box.innerHTML = `<div class="op-empty">${escapeHtml(__('js.operator.no_favorites'))}</div>`;
            return;
        }
        const combined = favorites.map(c => ({ kind: 'internal', data: c }))
            .concat(externalFavorites.map(ef => ({ kind: 'external', data: ef })));
        const pageItems = paginateItems('fav', combined);
        box.innerHTML = pageItems.map(item => {
            if (item.kind === 'internal') {
                const c = item.data;
                const p = c.presence || 'unknown';
                const dim = inCall() && p !== 'available' && p !== 'standby' ? ' is-not-available' : '';
                const ext = String(c.extension || '');
                const display = c.name || ext;
                const fullTip = c.name && ext && c.name !== ext ? `${c.name} (${ext})` : display;
                return `<div class="op-fav${dim}">
                    <span class="op-dot is-${escapeHtml(p)}"></span>
                    <div class="op-fav-text"><div class="op-fav-name" data-tip="${escapeHtml(fullTip)}">${escapeHtml(display)}</div></div>
                    <div class="op-actions">${starButton(c)}${chatButton(ext)}${buttons(ext)}</div>
                </div>`;
            }
            const ef = item.data;
            const num = String(ef.number || '');
            const display = ef.label || num;
            const fullTip = ef.label && num && ef.label !== num ? `${ef.label} (${num})` : num;
            return `<div class="op-fav">
                <i class="fas fa-globe op-ext-ico" aria-hidden="true"></i>
                <div class="op-fav-text"><div class="op-fav-name" data-tip="${escapeHtml(fullTip)}">${escapeHtml(display)}</div></div>
                <div class="op-actions">${externalStarButton(num, ef.label || '')}${buttons(num)}</div>
            </div>`;
        }).join('');
    }

    // ---- recent contacts (CDR + phonebook/extension match) ---------------
    function renderRecentContacts() {
        const box = document.getElementById('operator-recent-contacts');
        if (!box) return;
        if (!recentContacts.length) {
            paginateItems('rc', []);
            box.innerHTML = `<div class="op-empty">${escapeHtml(__('js.operator.no_recent_contacts'))}</div>`;
            return;
        }
        const pageItems = paginateItems('rc', recentContacts);
        box.innerHTML = pageItems.map(c => {
            const num = String(c.number || '');
            const isExt = !!c.is_ext;
            const p = isExt ? (presenceByExt[num] || 'unknown') : 'unknown';
            const dot = isExt ? `<span class="op-dot is-${escapeHtml(p)}"></span>` : '';
            const display = c.name || num;
            const fullTip = c.sub && c.sub !== display
                ? `${display} (${c.sub})`
                : (num && num !== display ? `${display} (${num})` : display);
            const contact = isExt ? contactByExt[num] : null;
            const star = isExt ? starButton(contact) : externalStarButton(num, display !== num ? display : '');
            return `<div class="op-fav">
                ${dot}
                <div class="op-fav-text">
                    <div class="op-fav-name" data-tip="${escapeHtml(fullTip)}">${escapeHtml(display)}</div>
                </div>
                <div class="op-actions">${star}${isExt ? chatButton(num) : ''}${buttons(num)}</div>
            </div>`;
        }).join('');
    }

    async function refreshRecentContacts() {
        if (!root() || document.hidden) return;
        if (!document.getElementById('operator-recent-contacts')) return;
        try {
            const json = await UIHelper.ccGet('recent_contacts');
            if (!json || !json.success || !Array.isArray(json.contacts)) return;
            recentContacts = json.contacts;
            renderRecentContacts();
        } catch (_) { /* next refresh retries */ }
    }

    async function refreshFavorites() {
        ensureChat();
        if (!root() || document.hidden) return;
        try {
            const res = await fetch('/api/contacts_presence.php', { cache: 'no-store', credentials: 'same-origin' });
            if (!res.ok) return;
            const json = await res.json();
            if (!json.success || !Array.isArray(json.contacts)) return;
            allPresenceContacts = json.contacts;
            const map = {};
            const byExt = {};
            json.contacts.forEach(c => {
                if (c.extension) {
                    const ext = String(c.extension);
                    map[ext] = c.presence || 'unknown';
                    byExt[ext] = c;
                }
            });
            presenceByExt = map;
            contactByExt = byExt;
            favorites = json.contacts.filter(c => c.is_favorite);
            externalFavorites = Array.isArray(json.external_favorites) ? json.external_favorites : [];
            const efMap = {};
            externalFavorites.forEach(ef => {
                const n = normNum(ef.number);
                if (n) efMap[n] = ef;
            });
            extFavMap = efMap;
            renderFavorites();
            if (recentContacts.length) renderRecentContacts();
        } catch (_) { /* next poll retries */ }
    }

    // ---- search: extensions + phone book --------------------------------
    function renderResults(items, q) {
        results = items;
        resultIndex = items.length ? 0 : -1;
        const box = document.getElementById('operator-results');
        if (!box) return;
        if (!items.length) {
            box.innerHTML = q && !/^[0-9+*#\s]+$/.test(q) ? `<div class="op-empty">${escapeHtml(__('js.operator.no_results'))}</div>` : '';
            return;
        }
        let html = '', last = '';
        items.forEach((it, i) => {
            if (it.group !== last) {
                last = it.group;
                html += `<div class="op-group">${escapeHtml(__(it.group === 'ext' ? 'js.operator.group_extensions' : 'js.operator.group_phonebook'))}</div>`;
            }
            const contact = it.group === 'ext' ? contactByExt[String(it.number)] : null;
            const dot = it.group === 'ext'
                ? `<span class="op-dot is-${escapeHtml((contact && contact.presence) || presenceByExt[String(it.number)] || 'unknown')}"></span>`
                : '<i class="fas fa-globe op-ext-ico" aria-hidden="true"></i>';
            const star = it.group === 'ext'
                ? (contact ? starButton(contact) : '')
                : externalStarButton(it.number, it.name !== it.number ? it.name : '');
            html += `<div class="op-result${i === resultIndex ? ' selected' : ''}" data-i="${i}">
                ${dot}
                <div class="op-fav-text"><div class="op-fav-name">${escapeHtml(it.name)}</div>${it.sub ? `<div class="op-fav-ext">${escapeHtml(it.sub)}</div>` : ''}</div>
                <span class="op-number">${escapeHtml(it.number)}</span>
                <div class="op-actions">${star}${it.group === 'ext' ? chatButton(it.number) : ''}${buttons(it.number)}</div>
            </div>`;
        });
        box.innerHTML = html;
    }

    function onSearch(val, showBrowse) {
        const q = val.trim();
        const ql = q.toLowerCase();
        if ((!window.SYSTEM_EXTENSIONS || !window.SYSTEM_EXTENSIONS.length) && typeof window.ensureSystemExtensions === 'function') {
            window.ensureSystemExtensions().then(list => {
                const inp = document.getElementById('operator-search');
                if (root() && inp && inp.value.trim() === q && Array.isArray(list) && list.length && (q || showBrowse)) {
                    onSearch(inp.value, showBrowse);
                }
            });
        }
        const exts = window.SYSTEM_EXTENSIONS ? window.SYSTEM_EXTENSIONS.filter(e =>
            !q ||
            (e.extension && String(e.extension).toLowerCase().includes(ql)) ||
            (e.full_name && e.full_name.toLowerCase().includes(ql))
        ).slice(0, 6).map(e => ({ group: 'ext', name: e.full_name || e.extension, sub: '', number: String(e.extension) })) : [];
        if (!q && !showBrowse) {
            clearTimeout(searchTimer);
            renderResults([], '');
            return;
        }
        const typedNum = (/^[0-9+*#\s()./-]+$/.test(q) && /[0-9]/.test(q)) ? normNum(q) : '';
        const directItem = (typedNum.length >= 2 && !contactByExt[typedNum])
            ? [{ group: 'book', name: typedNum, sub: '', number: typedNum }]
            : [];
        renderResults(exts.concat(directItem), q);
        clearTimeout(searchTimer);
        const seq = ++searchSeq;
        const url = q
            ? '/api/phonebook_search.php?q=' + encodeURIComponent(q)
            : '/api/phonebook_search.php?list=1';
        searchTimer = setTimeout(() => {
            fetch(url, { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    if (seq !== searchSeq || !root()) return;
                    const book = [];
                    ((data && data.contacts) || []).forEach(c => (c.numbers || []).forEach(n => book.push({
                        group: 'book', name: c.name, sub: [c.company, n.label].filter(Boolean).join(' · '), number: n.number
                    })));
                    const hasTypedInBook = typedNum && book.some(b => normNum(b.number) === typedNum);
                    const tail = book.slice(0, 12).concat(hasTypedInBook ? [] : directItem);
                    renderResults(exts.concat(tail), q);
                })
                .catch(() => {});
        }, q ? 200 : 0);
    }

    // Enter: a typed number is used as it is, otherwise the highlighted match.
    // In a call it consults (the caller comes back if nobody answers), else it calls.
    function onSearchKey(e) {
        const n = results.length;
        if (e.key === 'ArrowDown' && n) {
            e.preventDefault(); resultIndex = (resultIndex + 1) % n; highlight();
        } else if (e.key === 'ArrowUp' && n) {
            e.preventDefault(); resultIndex = (resultIndex - 1 + n) % n; highlight();
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const typed = e.target.value.trim();
            let number = '';
            if (/^[0-9+*#\s()./-]+$/.test(typed) && /[0-9]/.test(typed)) number = typed.replace(/[\s()./-]/g, '');
            else if (resultIndex >= 0) number = results[resultIndex].number;
            if (!number) return;
            act(inCall() ? (canConsult() ? 'consult' : 'transfer') : 'call', number);
        } else if (e.key === 'Escape') {
            e.target.value = ''; renderResults([], '');
        }
    }

    function highlight() {
        document.querySelectorAll('#operator-results .op-result').forEach(el => {
            const on = Number(el.dataset.i) === resultIndex;
            el.classList.toggle('selected', on);
            if (on) el.scrollIntoView({ block: 'nearest' });
        });
    }

    // ---- mini chat with one colleague ----------------------------------------
    function nameOf(ext) {
        const f = favorites.find(c => String(c.extension) === String(ext));
        if (f) return f.name;
        const rc = recentChats.find(c => String(c.target_ext) === String(ext));
        if (rc && rc.target_name) return rc.target_name;
        const e = (window.SYSTEM_EXTENSIONS || []).find(x => String(x.extension) === String(ext));
        return e ? (e.full_name || ext) : ext;
    }

    function renderMiniActions() {
        const box = document.getElementById('op-chat-actions');
        if (box && mini) box.innerHTML = buttons(mini.ext);
    }

    function appendMini(m) {
        const list = document.getElementById('op-chat-list');
        if (!list || !m) return;
        if (m.id && list.querySelector('[data-msg-id="' + Number(m.id) + '"]')) return;
        const empty = list.querySelector('.op-empty');
        if (empty) empty.remove();
        const mine = String(m.sender_ext) === String(window.AiPBXChat.ext);
        const text = m.msg_type === 'text' || !m.msg_type ? String(m.message || '') : '📎 ' + (m.file_name || '');
        const time = m.created_at ? String(m.created_at).replace('T', ' ').slice(11, 16) : '';
        const el = document.createElement('div');
        el.className = 'op-msg' + (mine ? ' is-mine' : '');
        if (m.id) el.dataset.msgId = String(m.id);
        // Plugin actions on the message ("Open ticket"), the same as on the chat page (plugin_actions.js).
        const msg = Object.assign({}, m, { sender_name: m.sender_name || nameOf(m.sender_ext) });
        if (m.id) miniMsgs.set(Number(m.id), msg);
        const actions = window.PluginActions ? window.PluginActions.chatMessageButtons(msg, 'op-msg-action') : '';
        el.innerHTML = `<div class="op-msg-text">${escapeHtml(text)}</div><div class="op-msg-time">${actions}${escapeHtml(time)}</div>`;
        list.appendChild(el);
        list.scrollTop = list.scrollHeight;
        if (mini && m.id) mini.lastId = Math.max(mini.lastId || 0, Number(m.id));
    }

    async function openMini(ext) {
        if (!canChat()) return;
        const box = document.getElementById('operator-chat');
        if (!box) return;
        mini = { ext: String(ext), name: nameOf(ext), convId: null, lastId: 0 };
        miniMsgs = new Map();
        box.classList.remove('op-hidden');
        document.getElementById('op-chat-title').textContent = __('js.operator.chat_with', mini.name + ' (' + mini.ext + ')');
        const list = document.getElementById('op-chat-list');
        list.innerHTML = `<div class="op-empty">${escapeHtml(__('js.common.loading'))}</div>`;
        renderMiniActions();
        const input = document.getElementById('op-chat-input');
        if (input) { input.value = ''; input.focus(); }
        try {
            const conv = await window.AiPBXChat.openDirect(ext);
            if (!mini || mini.ext !== String(ext)) return;
            if (!conv) throw new Error('no conversation');
            mini.convId = conv.id;
            window.AiPBXChat.setViewing(conv.id);
            const msgs = await window.AiPBXChat.messages(conv.id, 30);
            if (!mini || mini.convId !== conv.id) return;
            list.innerHTML = msgs.length ? '' : `<div class="op-empty">${escapeHtml(__('js.operator.chat_empty'))}</div>`;
            msgs.forEach(appendMini);
            window.AiPBXChat.markRead(conv.id, mini.lastId);
            chatUnread[mini.ext] = 0;
            renderFavorites();
            renderRecent();
        } catch (_) {
            list.innerHTML = `<div class="op-empty">${escapeHtml(__('js.operator.chat_unavailable'))}</div>`;
        }
    }

    function closeMini() {
        mini = null;
        miniMsgs = new Map();
        if (window.AiPBXChat) window.AiPBXChat.setViewing(null);
        const box = document.getElementById('operator-chat');
        if (box) box.classList.add('op-hidden');
    }

    async function sendMini() {
        const input = document.getElementById('op-chat-input');
        const text = input ? input.value.trim() : '';
        if (sendingMini || !text || !mini || !mini.convId) return;
        sendingMini = true;
        input.value = '';
        let ok = false;
        try {
            ok = await window.AiPBXChat.send(mini.convId, text);
        } catch (_) {
            ok = false;
        } finally {
            sendingMini = false;
        }
        if (!ok) {
            if (input && !input.value) input.value = text;
            if (window.notify) window.notify.error(__('js.operator.chat_unavailable'));
        }
    }

    // Recent direct chats: anyone who wrote, favourite or not, can be answered here.
    function renderRecent() {
        const wrap = document.getElementById('operator-recent-wrap');
        const box = document.getElementById('operator-recent');
        if (!wrap || !box) return;
        wrap.classList.toggle('op-hidden', !canChat());
        if (!recentChats.length) {
            paginateItems('rchat', []);
            box.innerHTML = `<div class="op-empty">${escapeHtml(__('js.operator.no_recent_chats'))}</div>`;
            return;
        }
        const pageItems = paginateItems('rchat', recentChats);
        box.innerHTML = pageItems.map(c => {
            const ext = String(c.target_ext);
            const unread = chatUnread[ext] || 0;
            const display = c.target_name || ext;
            const fullTip = c.target_name && ext && c.target_name !== ext ? `${c.target_name} (${ext})` : display;
            const preview = String(c.last_message_text || '').replace(/\s+/g, ' ').trim();
            const previewTip = preview ? ` data-tip="${escapeHtml(preview)}"` : '';
            return `<div class="op-fav op-recent${unread ? ' has-unread' : ''}">
                <span class="op-dot ${c.target_online ? 'is-available' : 'is-offline'}"></span>
                <div class="op-fav-text"><div class="op-fav-name" data-tip="${escapeHtml(fullTip)}">${escapeHtml(display)}</div>
                <div class="op-fav-sub"${previewTip}>${escapeHtml(preview)}</div></div>
                <div class="op-actions">${chatButton(ext)}${buttons(ext)}</div>
            </div>`;
        }).join('');
    }

    function onChatEvent(evt) {
        if (!root()) return;
        if (evt.event === 'conversations') {
            const map = {};
            const direct = (evt.data || []).filter(c => c.type === 'direct' && c.target_ext);
            direct.forEach(c => { map[String(c.target_ext)] = Number(c.unread_count) || 0; });
            if (mini) map[mini.ext] = 0;
            chatUnread = map;
            recentChats = direct
                .filter(c => c.last_message_at)
                .sort((a, b) => ((map[b.target_ext] > 0) - (map[a.target_ext] > 0)) || String(b.last_message_at).localeCompare(String(a.last_message_at)))
                .slice(0, 50);
            renderRecent();
            renderFavorites();
        } else if (evt.event === 'new_message' && evt.data) {
            const m = evt.data;
            if (mini && m.conversation_id === mini.convId) {
                appendMini(m);
                if (String(m.sender_ext) !== String(window.AiPBXChat.ext) && !document.hidden) window.AiPBXChat.markRead(mini.convId, m.id);
            }
        } else if (evt.event === 'presence' && evt.extension) {
            let changed = false;
            recentChats.forEach(c => {
                if (String(c.target_ext) === String(evt.extension)) {
                    const next = !!evt.is_online;
                    if (!!c.target_online !== next) {
                        c.target_online = next;
                        changed = true;
                    }
                }
            });
            if (changed) renderRecent();
        } else if (evt.event === 'presence_snapshot' && Array.isArray(evt.extensions)) {
            const online = new Set(evt.extensions.map(String));
            let changed = false;
            recentChats.forEach(c => {
                const next = online.has(String(c.target_ext));
                if (!!c.target_online !== next) {
                    c.target_online = next;
                    changed = true;
                }
            });
            if (changed) renderRecent();
        }
    }

    // chat_global.js loads after this page script on a full page load: hook in when it is there.
    let chatHooked = false;
    function ensureChat() {
        if (chatHooked || !window.AiPBXChat) return;
        chatHooked = true;
        window.AiPBXChat.on(onChatEvent);
        // A desktop notification clicked while this page is open opens the mini chat.
        window.AiPBXChat.openHandler = (ext) => {
            if (!root()) return false;
            openMini(ext);
            const box = document.getElementById('operator-chat');
            if (box) box.scrollIntoView({ block: 'nearest' });
            return true;
        };
        if (window.AiPBXChat.conversations.length) onChatEvent({ event: 'conversations', data: window.AiPBXChat.conversations });
        renderFavorites();
        renderRecent();
    }

    function rerender() {
        renderMiniActions();
        renderFavorites();
        renderRecentContacts();
        renderRecent();
        const search = document.getElementById('operator-search');
        if (search && search.value.trim()) renderResults(results, search.value.trim());
    }

    function init() {
        const r = root();
        const host = cardsRoot();
        if (!r || !host) {
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
            clearTimeout(searchTimer);
            return;
        }
        if (r.dataset.opInit === '1') return;
        r.dataset.opInit = '1';
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        if (typeof window.registerSpaCleanup === 'function') {
            window.registerSpaCleanup(() => {
                if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
                clearTimeout(searchTimer);
            });
        }
        if (typeof window.ensureSystemExtensions === 'function') {
            window.ensureSystemExtensions();
        }
        if (!host.dataset.bound) {
            host.dataset.bound = '1';
            host.addEventListener('click', (e) => {
                const ca = e.target.closest('.op-call-action');
                if (ca) {
                    e.preventDefault();
                    const url = window.PluginActions ? window.PluginActions.callActionTarget(ca, currentCall()) : '';
                    if (url) window.PluginActions.navigate(url);
                    return;
                }
                const pa = e.target.closest('.op-msg-action');
                if (pa) {
                    e.preventDefault();
                    const url = window.PluginActions && window.AiPBXChat
                        ? window.PluginActions.chatActionTarget(pa, miniMsgs.get(Number(pa.dataset.itemId)), window.AiPBXChat.ext)
                        : '';
                    if (url) window.PluginActions.navigate(url);
                    return;
                }
                const btn = e.target.closest('button[data-op]');
                if (!btn) return;
                if (btn.dataset.op === 'page') {
                    e.stopPropagation();
                    const p = btn.dataset.pager;
                    const delta = Number(btn.dataset.delta) || 0;
                    if (p && pagerState[p] !== undefined) {
                        pagerState[p] = Math.max(1, (pagerState[p] || 1) + delta);
                        if (p === 'fav') renderFavorites();
                        else if (p === 'rc') renderRecentContacts();
                        else if (p === 'rchat') renderRecent();
                    }
                    return;
                }
                if (btn.dataset.op === 'favorite') {
                    e.stopPropagation();
                    toggleFavorite(Number(btn.dataset.userId), btn);
                    return;
                }
                if (btn.dataset.op === 'favorite_ext') {
                    e.stopPropagation();
                    toggleExternalFavorite(btn.dataset.number, btn.dataset.label || '', btn);
                    return;
                }
                act(btn.dataset.op, btn.dataset.number);
            });
            const rcRefresh = document.getElementById('op-recent-contacts-refresh');
            if (rcRefresh) rcRefresh.addEventListener('click', refreshRecentContacts);
            const chatInput = document.getElementById('op-chat-input');
            if (chatInput) {
                chatInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMini(); }
                    else if (e.key === 'Escape') closeMini();
                });
            }
            const sendBtn = document.getElementById('op-chat-send');
            if (sendBtn) sendBtn.addEventListener('click', sendMini);
            const closeBtn = document.getElementById('op-chat-close');
            if (closeBtn) closeBtn.addEventListener('click', closeMini);
            const search = document.getElementById('operator-search');
            if (search) {
                search.addEventListener('focus', () => onSearch(search.value, true));
                search.addEventListener('input', () => onSearch(search.value, true));
                search.addEventListener('keydown', onSearchKey);
            }
        }
        closeMini();
        ensureChat();
        setTimeout(ensureChat, 300);
        renderFavorites();
        renderRecentContacts();
        refreshFavorites();
        refreshRecentContacts();
        pollTimer = setInterval(refreshFavorites, POLL_MS);
    }

    if (!window._operatorPanelHooks) {
        window._operatorPanelHooks = true;
        document.addEventListener('phone:callstate', () => { if (root()) rerender(); });
        // Leaving the page: the mini chat is gone, notices for it come back.
        document.addEventListener('spa:pageLoaded', () => { if (!root() && window.AiPBXChat) window.AiPBXChat.setViewing(null); });
        document.addEventListener('aipbx:chatReady', ensureChat);
        document.addEventListener('spa:pageLoaded', init);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && root()) refreshFavorites(); });
        document.addEventListener('click', (e) => {
            const wrap = document.getElementById('operator-search-wrap');
            if (wrap && !wrap.contains(e.target) && results.length) {
                renderResults([], '');
            }
        });
    }
    init();
})();
