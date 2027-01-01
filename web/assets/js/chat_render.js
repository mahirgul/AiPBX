/* DOM rendering, receipts, lightbox, audio & formatting helpers for templates/views/chat/index.php */

// 4. List render functions
function renderConversationsList() {
    const listEl = document.getElementById('chat-convs-list');
    listEl.innerHTML = '';

    if (conversations.length === 0) {
        listEl.innerHTML = '<div class="u-p-24 u-ta-center u-muted u-fs-13">' + __('js.chat.no_chats') + '</div>';
        return;
    }

    conversations.forEach(c => {
        const isSelected = currentConvId === c.id;
        const isGroup = c.type === 'group';
        const isApp = isAppNoticeConversation(c);
        const item = document.createElement('div');
        item.className = isSelected ? 'chat-list-item is-selected' : 'chat-list-item';
        item.onclick = () => openConversation(c);

        let avatarHtml = '';
        if (isGroup) {
            if (c.avatar_url) {
                avatarHtml = `<img src="${escapeHtml(sanitizeAttachmentUrl(c.avatar_url))}" class="chat-list-avatar">`;
            } else {
                avatarHtml = `
                    <div class="u-w-40 u-h-40 u-r-50pc u-bg-linear-gradient-135deg-6366f1-8b5cf6 u-c-fff u-d-flex u-ai-center u-jc-center u-fs-16 u-flex-shrink-0">
                        <i class="fas ${isApp ? 'fa-bell' : 'fa-users'}"></i>
                    </div>
                `;
            }
        } else {
            const initial = (c.target_name || c.target_ext || 'U').charAt(0).toUpperCase();
            avatarHtml = `
                <div class="u-relative u-w-40 u-h-40 u-r-50pc chat-avatar-primary u-d-flex u-ai-center u-jc-center u-fw-700 u-flex-shrink-0">
                    ${escapeHtml(initial)}
                    <span class="chat-presence${c.target_online ? ' is-online' : ''}"></span>
                </div>
            `;
        }

        const titleText = isGroup ? (c.title || __('js.chat.group')) : (c.target_name || c.target_ext);
        const localizedSys = c.last_system_event
            ? formatChatSystemEvent(c.last_system_event, c.last_system_meta, c.last_message_text, '')
            : '';
        const subtitleText = localizedSys || c.last_message_text || (isGroup ? `${c.member_count || 0} ${__('js.chat.members')}` : __('js.chat.started'));

        item.innerHTML = `
            ${avatarHtml}
            <div class="u-flex-1 u-minw-0">
                <div class="u-d-flex u-jc-space-between u-ai-baseline">
                    <span class="u-fs-13-5 u-fw-600 u-text-main u-nowrap u-of-hidden u-text-overflow-ellipsis u-d-flex u-ai-center u-gap-6">
                        ${isGroup ? `<i class="fas ${isApp ? 'fa-bell' : 'fa-users'} u-fs-11 u-c-6366f1"></i> ` : ''}${escapeHtml(titleText)}
                    </span>
                    <span class="u-fs-11 u-muted u-ml-6 u-flex-shrink-0">
                        ${c.last_message_at ? formatTime(c.last_message_at) : ''}
                    </span>
                </div>
                <div class="u-d-flex u-jc-space-between u-ai-center u-mt-2">
                    <span class="u-fs-12 u-muted u-nowrap u-of-hidden u-text-overflow-ellipsis u-flex-1 u-minw-0">
                        ${escapeHtml(subtitleText)}
                    </span>
                    ${Number(c.unread_count) > 0 ? `<span class="badge chat-unread-badge">${Number(c.unread_count)}</span>` : ''}
                </div>
            </div>
        `;
        listEl.appendChild(item);
    });
}

function renderContactsList() {
    const listEl = document.getElementById('chat-contacts-list');
    listEl.innerHTML = '';

    contacts.forEach(u => {
        const item = document.createElement('div');
        item.className = 'chat-list-item';
        item.onclick = () => startDirectChatWith(u.extension, u.full_name);

        const initial = (u.full_name || u.extension).charAt(0).toUpperCase();

        item.innerHTML = `
            <div class="u-relative u-w-38 u-h-38 u-r-50pc chat-avatar-primary u-d-flex u-ai-center u-jc-center u-fw-700 u-flex-shrink-0">
                ${escapeHtml(initial)}
                <span id="contact-dot-${escapeHtml(u.extension)}" class="chat-presence${u.is_online ? ' is-online' : ''}"></span>
            </div>
            <div class="u-flex-1 u-minw-0">
                <div class="u-fs-13-5 u-fw-600 u-text-main u-nowrap u-of-hidden u-text-overflow-ellipsis">
                    ${escapeHtml(u.full_name)}
                </div>
                <div class="u-fs-12 u-muted u-d-flex u-gap-6">
                    <span>#${escapeHtml(u.extension)}</span>
                    <span>•</span>
                    <span>${escapeHtml(u.role)}</span>
                </div>
            </div>
        `;
        listEl.appendChild(item);
    });
}


// 8. Append a message to the screen
// A hidden portal tab does not make the user look online.
function appendMessageToUI(msg, replaceEl) {
    const scrollEl = document.getElementById('chat-messages-scroll');
    chatMessagesById[msg.id] = msg;

    // System message view
    if (msg.msg_type === 'system') {
        const sysRow = document.createElement('div');
        sysRow.id = `chat-msg-${msg.id}`;
        sysRow.className = 'chat-system-message';
        const sysText = formatChatSystemEvent(msg.system_event, msg.system_meta, msg.message, msg.sender_name || msg.sender_ext || '');
        sysRow.innerHTML = chatCallCardHtml(msg) || appNoticeHtml(msg) || `<i class="fas fa-info-circle u-mr-4"></i> ${escapeHtml(sysText || msg.message)}`;
        scrollEl.appendChild(sysRow);
        markEndedChatCalls();
        return;
    }

    const isMe = msg.is_me || msg.sender_ext === window.MY_EXT;

    const msgRow = document.createElement('div');
    msgRow.id = `chat-msg-${msg.id}`;
    msgRow.className = isMe ? 'chat-message is-own' : 'chat-message';

    let contentHtml = '';
    if (msg.is_deleted) {
        contentHtml = `<div class="chat-msg-deleted"><i class="fas fa-ban"></i> ${escapeHtml(__('js.chat.msg_deleted'))}</div>`;
    } else if (msg.msg_type === 'image') {
        const safeUrl = sanitizeAttachmentUrl(msg.attachment_url);
        contentHtml = `
            <div onclick="openSafeLightbox(this)" data-url="${escapeHtml(safeUrl)}" class="u-pointer">
                <img src="${escapeHtml(safeUrl)}" alt="${escapeHtml(__('js.chat.photo'))}" class="chat-photo">
            </div>
            ${msg.message ? `<div class="u-mt-6 u-fs-13-5">${escapeHtml(msg.message)}</div>` : ''}
        `;
    } else if (msg.msg_type === 'audio') {
        const safeUrl = sanitizeAttachmentUrl(msg.attachment_url);
        contentHtml = `
            <audio controls preload="metadata" src="${escapeHtml(safeUrl)}" class="chat-audio"></audio>
            ${msg.message ? `<div class="u-mt-6 u-fs-13-5">${escapeHtml(msg.message)}</div>` : ''}
        `;
    } else if (msg.msg_type === 'file') {
        const fileSizeStr = formatFileSize(msg.file_size);
        const safeUrl = sanitizeAttachmentUrl(msg.attachment_url);
        const safeName = escapeHtml(msg.file_name || __('js.chat.document'));
        contentHtml = `
            <div class="u-d-flex u-ai-center u-gap-10 u-bg-rgba-0-0-0-0-05 u-p-8-12 u-r-8">
                <i class="fas fa-file-alt u-fs-24 u-primary"></i>
                <div class="chat-file-details">
                    <div class="u-fs-13 u-fw-600 u-text-overflow-ellipsis u-of-hidden u-nowrap">${safeName}</div>
                    <div class="u-fs-11 u-opacity-0-8">${fileSizeStr}</div>
                </div>
                <a href="${escapeHtml(safeUrl)}" download="${safeName}" target="_blank" rel="noopener noreferrer" class="chat-attachment-download">
                    <i class="fas fa-download"></i>
                </a>
            </div>
            ${msg.message ? `<div class="u-mt-6 u-fs-13-5">${escapeHtml(msg.message)}</div>` : ''}
        `;
    } else {
        contentHtml = `<div class="u-fs-13-5 u-lh-1-45 u-word-break-break-word">${escapeHtml(msg.message)}</div>`;
    }


    const senderHeader = (currentConv && currentConv.type === 'group' && !isMe) ? `
        <div class="chat-message-sender">
            ${escapeHtml(msg.sender_name || ('#' + msg.sender_ext))}
        </div>
    ` : '';

    const winMin = Number(window.CHAT_DELETE_WINDOW || 0);
    let withinDeleteWindow = true;
    if (winMin > 0 && msg.created_at) {
        const sentMs = Date.parse(String(msg.created_at).replace(' ', 'T'));
        if (!Number.isNaN(sentMs)) {
            withinDeleteWindow = (Date.now() - sentMs) <= (winMin * 60 * 1000);
        }
    }

    msgRow.innerHTML = `
        <div class="chat-bubble${isMe ? ' is-own' : ''}">
            ${senderHeader}
            ${contentHtml}
            <div class="u-d-flex u-ai-center u-jc-flex-end u-gap-4 u-mt-4 u-fs-10-5 u-opacity-0-8">
                ${chatMessageActionButtons(msg)}
                ${isMe && !msg.is_deleted && msg.id && withinDeleteWindow ? `<button type="button" class="chat-msg-delete" data-tip="${escapeHtml(__('js.chat.delete_msg'))}" aria-label="${escapeHtml(__('js.chat.delete_msg'))}" onclick="deleteChatMessage(${Number(msg.id)})"><i class="fas fa-trash-alt"></i></button>` : ''}
                <span>${formatTime(msg.created_at)}</span>
                ${isMe && !msg.is_deleted ? `<span class="msg-tick" data-msg-id="${Number(msg.id)}">${tickHtml(msg.status || statusFromReceipts(msg.id))}</span>` : ''}
            </div>
        </div>
    `;

    const sender = msgRow.querySelector('.chat-message-sender');
    if (sender) sender.style.color = getSenderColor(msg.sender_ext);

    if (replaceEl) {
        replaceEl.replaceWith(msgRow);
    } else {
        scrollEl.appendChild(msgRow);
    }
}


// ---------------------------------------------------------------- plugin message actions
// window.CHAT_MESSAGE_ACTIONS comes from the server (PluginManager::chatMessageActions()):
// [{slug, label, icon, href}]. plugin_actions.js (shared with the operator panel's mini chat)
// checks the list and builds the address: the plugin's own page with the message in the query
// string. No plugin code runs here.
function chatMessageActionButtons(msg) {
    return window.PluginActions ? window.PluginActions.chatMessageButtons(msg, 'chat-msg-action') : '';
}

if (!window.__chatMessageActionsBound) {
    window.__chatMessageActionsBound = true;
    document.addEventListener('click', function (ev) {
        const btn = ev.target && ev.target.closest ? ev.target.closest('.chat-msg-action') : null;
        if (!btn || !window.PluginActions) return;
        ev.preventDefault();
        const msg = typeof chatMessagesById !== 'undefined' ? chatMessagesById[Number(btn.getAttribute('data-item-id'))] : null;
        const url = window.PluginActions.chatActionTarget(btn, msg, window.MY_EXT);
        if (url) window.PluginActions.navigate(url);
    });
}

function showMessageDeleted(msgId) {
    const el = document.getElementById(`chat-msg-${msgId}`);
    const msg = chatMessagesById[msgId];
    if (!el || !msg || msg.is_deleted) return;
    msg.is_deleted = true;
    msg.message = '';
    msg.attachment_url = '';
    msg.file_name = '';
    appendMessageToUI(msg, el);
}


function showTypingIndicator(name, isTyping) {
    const el = document.getElementById('chat-typing-indicator');
    const textEl = document.getElementById('chat-typing-text');
    if (isTyping) {
        textEl.textContent = __('js.chat.typing', name);
        el.style.display = 'block';
    } else {
        el.style.display = 'none';
    }
}


function statusFromReceipts(id) {
    if (currentReceipts.read && id <= currentReceipts.read) return 'read';
    if (currentReceipts.delivered && id <= currentReceipts.delivered) return 'delivered';
    return 'sent';
}

function tickHtml(status) {
    if (status === 'read') return '<i class="fas fa-check-double u-fs-10 chat-read-receipt" title="' + __('js.chat.read') + '"></i>';
    if (status === 'delivered') return '<i class="fas fa-check-double u-fs-10" title="' + __('js.chat.delivered') + '"></i>';
    return '<i class="fas fa-check u-fs-10" title="' + __('js.chat.sent') + '"></i>';
}

function applyReceipts(readUpto, deliveredUpto) {
    currentReceipts = { read: readUpto || 0, delivered: deliveredUpto || 0 };
    document.querySelectorAll('#chat-messages-scroll .msg-tick').forEach(function (el) {
        el.innerHTML = tickHtml(statusFromReceipts(parseInt(el.dataset.msgId, 10)));
    });
}

function markUiMessagesAsRead(lastMsgId) {
    // Superseded by the "receipts" event, which also covers delivery and groups.
}

// 13. Presence and status update
window.chatLastSeen = window.chatLastSeen || {};

function lastSeenText(extension) {
    const iso = chatLastSeen[extension];
    if (!iso) return __('js.chat.offline');
    const d = new Date(iso);
    const sameDay = d.toDateString() === new Date().toDateString();
    const hm = d.toLocaleTimeString(document.documentElement.lang || undefined, { hour: '2-digit', minute: '2-digit' });
    return __('js.chat.last_seen', sameDay ? hm : d.toLocaleDateString(document.documentElement.lang || undefined) + ' ' + hm);
}

function updateUserPresence(extension, isOnline) {
    // Update the dot in the directory
    const dot = document.getElementById(`contact-dot-${extension}`);
    if (dot) {
        dot.classList.toggle('is-online', Boolean(isOnline));
    }
    // If it is the conversation open right now
    if (currentTargetExt === extension) {
        document.getElementById('active-target-status-dot')?.classList.toggle('is-online', Boolean(isOnline));
        const statusEl = document.getElementById('active-target-status-text');
        if (statusEl) {
            statusEl.textContent = isOnline ? __('js.chat.online') : lastSeenText(extension);
            statusEl.style.color = isOnline ? '#10b981' : 'var(--text-muted)';
        }
    }
}


function setGroupCallButtons(show) {
    const voice = document.getElementById('active-group-voice-btn');
    const video = document.getElementById('active-group-video-btn');
    if (voice) voice.style.display = show ? 'inline-flex' : 'none';
    if (video) video.style.display = show && typeof headerVideoAllowed === 'function' && headerVideoAllowed() ? 'inline-flex' : 'none';
}

// An app's notice conversation (PluginChat::notice): the user only reads there.
function isAppNoticeConversation(conv) {
    return !!conv && conv.type === 'group' && String(conv.direct_key || '').startsWith('app:');
}

// A notice from an app, with a link to the app's page when it has one (and to the item, with a
// reference). The address is built here from a checked slug and reference, never taken from the message.
function appNoticeHtml(msg) {
    if (msg.system_event !== 'app_notice') return '';
    const meta = chatCallMeta(msg);
    const app = String(meta.app || '');
    const focus = String(meta.focus || '');
    let link = '';
    if (meta.page === '1' && /^[a-z0-9][a-z0-9-]{1,47}$/.test(app)) {
        const href = '/apps/' + app + (/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/.test(focus) ? '?focus=' + encodeURIComponent(focus) : '');
        link = ` <a href="${escapeHtml(href)}" class="u-fw-600 u-ml-6">${escapeHtml(__('js.chat.app_notice_open'))}</a>`;
    }
    return `<i class="fas fa-bell u-mr-4"></i> ${escapeHtml(msg.message)}${link}`;
}

function chatCallMeta(msg) {
    try { return JSON.parse(msg.system_meta || '{}') || {}; } catch (e) { return {}; }
}

// Localized rendering for group & call system events so each viewer sees their own UI language
// (including legacy messages stored before client-side rendering).
function formatChatSystemEvent(event, metaStr, fallbackText, fallbackActor) {
    if (!event) return '';
    let meta = {};
    try { meta = JSON.parse(metaStr || '{}') || {}; } catch (_) { meta = {}; }
    const actor = String(meta.actor_name || fallbackActor || meta.actor || '').trim();
    const target = String(meta.target_name || meta.target || '').trim();
    const value = String(meta.value || '').trim();
    switch (event) {
        case 'group_created':
            if (actor && value) return __('js.chat.sys_group_created', actor, value);
            break;
        case 'member_added':
            if (actor && target) return __('js.chat.sys_member_added', actor, target);
            break;
        case 'member_removed':
            if (actor && target) return __('js.chat.sys_member_removed', actor, target);
            break;
        case 'member_left':
            if (actor) return __('js.chat.sys_member_left', actor);
            break;
        case 'group_updated':
            if (actor) return __('js.chat.sys_group_updated', actor);
            break;
        case 'call_started':
            if (actor) return __(meta.video === '1' ? 'js.chat.call_started_video' : 'js.chat.call_started_voice', actor);
            break;
        case 'call_ended': {
            const secs = parseInt(meta.duration, 10) || 0;
            const dur = Math.floor(secs / 60) + ':' + String(secs % 60).padStart(2, '0');
            return __('js.chat.call_ended', dur);
        }
    }
    return String(fallbackText || '');
}

// The "call started" / "call ended" card of a system message, '' for any other.
function chatCallCardHtml(msg) {
    if (msg.system_event !== 'call_started' && msg.system_event !== 'call_ended') return '';
    const meta = chatCallMeta(msg);
    const callId = parseInt(meta.call_id, 10) || 0;
    const video = meta.video === '1';
    const icon = `<i class="fas ${video ? 'fa-video' : 'fa-phone-alt'} u-mr-4"></i>`;
    if (msg.system_event === 'call_ended') {
        const secs = parseInt(meta.duration, 10) || 0;
        const dur = Math.floor(secs / 60) + ':' + String(secs % 60).padStart(2, '0');
        return `<span data-call-ended="${callId}">${icon}${escapeHtml(__('js.chat.call_ended', dur))}</span>`;
    }
    const who = String(msg.sender_name || msg.sender_ext || '');
    const text = escapeHtml(__(video ? 'js.chat.call_started_video' : 'js.chat.call_started_voice', who));
    return `${icon}${text} <button type="button" class="btn btn-xs btn-primary u-r-8 u-ml-8" data-call-join="${callId}" data-call-video="${video ? 1 : 0}" onclick="joinChatCall(${callId}, ${video})">${escapeHtml(__('js.chat.call_join'))}</button>`;
}

// A call that has its "ended" message no longer offers Join.
function markEndedChatCalls() {
    document.querySelectorAll('[data-call-ended]').forEach(function (el) {
        document.querySelectorAll(`[data-call-join="${el.getAttribute('data-call-ended')}"]`).forEach(function (btn) { btn.remove(); });
    });
}


// 15. Lightbox image viewer
function sanitizeAttachmentUrl(url) {
    if (!url || typeof url !== 'string') return '';
    const clean = url.trim();
    if (clean.startsWith('/chat/media/') || clean.startsWith('/media/')) {
        return clean;
    }
    return '';
}

function openSafeLightbox(el) {
    const url = el.getAttribute('data-url');
    if (url) {
        openLightbox(url);
    }
}

function openLightbox(url) {
    const safeUrl = sanitizeAttachmentUrl(url);
    if (!safeUrl) return;

    const modal = document.getElementById('chat-lightbox-modal');
    const img = document.getElementById('chat-lightbox-img');
    const downloadLink = document.getElementById('chat-lightbox-download');

    img.src = safeUrl;
    downloadLink.href = safeUrl;
    modal.style.display = 'flex';
}

function closeLightbox() {
    document.getElementById('chat-lightbox-modal').style.display = 'none';
    document.getElementById('chat-lightbox-img').src = '';
}

// 16. Web Audio notification sound (native ring without a file)
function playNotificationSound() {
    try {
        if (!audioCtx) {
            audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        }
        if (audioCtx.state === 'suspended') {
            audioCtx.resume();
        }
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);

        osc.type = 'sine';
        osc.frequency.setValueAtTime(587.33, audioCtx.currentTime); // D5
        osc.frequency.setValueAtTime(880, audioCtx.currentTime + 0.08); // A5

        gain.gain.setValueAtTime(0.08, audioCtx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, audioCtx.currentTime + 0.3);

        osc.start(audioCtx.currentTime);
        osc.stop(audioCtx.currentTime + 0.3);
    } catch (e) {}
}


function scrollToBottom() {
    const el = document.getElementById('chat-messages-scroll');
    if (el) {
        el.scrollTop = el.scrollHeight;
    }
}

function filterChatList(query) {
    const q = query.toLowerCase().trim();
    if (currentTab === 'convs') {
        const items = document.querySelectorAll('#chat-convs-list > div');
        items.forEach(el => {
            const text = el.textContent.toLowerCase();
            el.style.display = text.includes(q) ? 'flex' : 'none';
        });
    } else if (currentTab === 'contacts') {
        const items = document.querySelectorAll('#chat-contacts-list > div');
        items.forEach(el => {
            const text = el.textContent.toLowerCase();
            el.style.display = text.includes(q) ? 'flex' : 'none';
        });
    }
}

function formatTime(dateStr) {
    if (!dateStr) return '';
    try {
        const d = new Date(dateStr.replace(/-/g, '/'));
        const now = new Date();
        const isToday = d.toDateString() === now.toDateString();
        const h = String(d.getHours()).padStart(2, '0');
        const m = String(d.getMinutes()).padStart(2, '0');
        if (isToday) return `${h}:${m}`;
        const day = String(d.getDate()).padStart(2, '0');
        const mon = String(d.getMonth() + 1).padStart(2, '0');
        return `${day}.${mon} ${h}:${m}`;
    } catch (e) {
        return dateStr;
    }
}

function formatFileSize(bytes) {
    if (!bytes || bytes <= 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
}

// escapeHtml() comes from ui_helper.js (loaded on every page). The copy that
// was here did not escape quotes and, being global, replaced the safe one on
// every page opened after the chat (SPA navigation).

// 18. Group management and helper functions
function getSenderColor(ext) {
    if (!ext) return '#3b82f6';
    const colors = ['#2563eb', '#7c3aed', '#db2777', '#ea580c', '#16a34a', '#0891b2', '#4f46e5', '#d97706'];
    let hash = 0;
    for (let i = 0; i < ext.length; i++) {
        hash = ext.charCodeAt(i) + ((hash << 5) - hash);
    }
    return colors[Math.abs(hash) % colors.length];
}

