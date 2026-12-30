/* Page state & event orchestrator for templates/views/chat/index.php
 * Depends on: chat_ws.js, chat_render.js (loaded before this file). */

// Page state variables (kept on window so repeated SPA loads do not collide)
window.currentConvId = null;
window.currentConv = null;
window.currentTargetExt = null;
window.conversations = window.conversations || [];
window.contacts = window.contacts || [];
window.currentTab = 'convs';
window.pendingUpload = null;
window.newGroupAvatarUrl = '';
window.typingTimeout = null;
window.isTypingSent = false;
window.audioCtx = window.audioCtx || null;
window.ws = null;


function initChatPage() {
    const badge = document.getElementById('chat-ws-status-badge');
    if (!badge) {
        return; // do nothing outside the chat page
    }
    if (badge.dataset.chatInit === '1') {
        return;
    }
    badge.dataset.chatInit = '1';
    if (typeof window.registerSpaCleanup === 'function' && typeof cleanupChatWebSocket === 'function') {
        window.registerSpaCleanup(cleanupChatWebSocket);
    }
    initChatWebSocket();
    loadConversations();
    loadContacts();
    const targetExt = new URLSearchParams(window.location.search).get('ext');
    if (targetExt && /^[0-9]{2,8}$/.test(targetExt)) {
        startDirectChatWith(targetExt, '');
    }
}

// SPA page-change listener (registered once)
if (!window._chatSpaHookRegistered) {
    window._chatSpaHookRegistered = true;
    document.addEventListener('spa:pageLoaded', function(e) {
        if (window.location.pathname.startsWith('/chat')) {
            initChatPage();
        } else {
            // Leaving the chat page: close the open socket and clear the timers
            cleanupChatWebSocket();
        }
    });
}

// First load (normal browser refresh)
if (document.readyState === 'complete' || document.readyState === 'interactive') {
    initChatPage();
} else {
    document.addEventListener('DOMContentLoaded', initChatPage, { once: true });
}


// 2. WebSocket Olay Dinleyicisi
function handleWsEvent(evt) {
    if (evt.event === 'new_message') {
        const msg = evt.data;
        // Show it if it belongs to the open conversation
        if (currentConvId && msg.conversation_id === currentConvId) {
            appendMessageToUI(msg);
            scrollToBottom();
            // Mark as read
            markCurrentConversationRead(msg.id);
        } else {
            // Another conversation: play the sound and bump the unread count
            playNotificationSound();
        }
        // Update / refetch the conversation list
        loadConversations();

    } else if (evt.event === 'presence') {
        if (evt.last_seen) chatLastSeen[evt.extension] = evt.last_seen;
        updateUserPresence(evt.extension, evt.is_online);

    } else if (evt.event === 'presence_snapshot') {
        // The snapshot is the full list: everyone not in it is offline.
        Object.assign(chatLastSeen, evt.last_seen || {});
        const online = new Set(Array.isArray(evt.extensions) ? evt.extensions : []);
        document.querySelectorAll('[id^="contact-dot-"]').forEach(function (dot) {
            const ext = dot.id.replace('contact-dot-', '');
            if (!online.has(ext)) updateUserPresence(ext, false);
        });
        if (currentTargetExt && !online.has(currentTargetExt)) updateUserPresence(currentTargetExt, false);
        online.forEach(function (ext) { updateUserPresence(ext, true); });

    } else if (evt.event === 'typing') {
        if (currentConvId && evt.conversation_id === currentConvId) {
            showTypingIndicator(evt.from_name, evt.is_typing);
        }

    } else if (evt.event === 'receipts') {
        if (currentConvId && evt.conversation_id === currentConvId) {
            applyReceipts(evt.read_upto, evt.delivered_upto);
        }

    } else if (evt.event === 'messages_read') {
        if (currentConvId && evt.conversation_id === currentConvId) {
            markUiMessagesAsRead(evt.last_message_id);
        }

    } else if (evt.event === 'group_created') {
        loadConversations();

    } else if (evt.event === 'group_updated') {
        const data = evt.data || {};
        if (currentConv && currentConv.id === data.conversation_id) {
            currentConv.title = data.title;
            currentConv.avatar_url = data.avatar_url;
            currentConv.description = data.description;
            document.getElementById('active-target-name').textContent = data.title;
            if (data.avatar_url) {
                document.getElementById('active-target-avatar').innerHTML = `<img src="${escapeHtml(sanitizeAttachmentUrl(data.avatar_url))}" class="chat-avatar-image">`;
            }
        }
        loadConversations();

    } else if (evt.event === 'group_member_added' || evt.event === 'group_role_updated') {
        const data = evt.data || {};
        if (currentConv && currentConv.id === data.conversation_id) {
            fetchGroupDetails(data.conversation_id);
        }
        loadConversations();

    } else if (evt.event === 'group_member_removed') {
        const data = evt.data || {};
        if (data.extension === window.MY_EXT) {
            if (currentConv && currentConv.id === data.conversation_id) {
                closeActiveConversation();
                alert(__('js.chat.removed'));
            }
        } else if (currentConv && currentConv.id === data.conversation_id) {
            fetchGroupDetails(data.conversation_id);
        }
        loadConversations();

    } else if (evt.event === 'message_deleted') {
        const data = evt.data || {};
        if (currentConvId && data.conversation_id === currentConvId) {
            showMessageDeleted(data.message_id);
        }
        loadConversations();

    } else if (evt.event === 'group_deleted') {
        const data = evt.data || {};
        if (currentConv && currentConv.id === data.conversation_id) {
            closeActiveConversation();
            alert(__('js.chat.group_deleted'));
        }
        loadConversations();

    } else if (evt.event === 'conversation_deleted') {
        const convId = (evt.data && evt.data.conversation_id) || evt.conversation_id || 0;
        if (currentConv && currentConv.id === convId) {
            closeActiveConversation();
        }
        loadConversations();
    }
}

// 3. Fetch conversations and the directory
async function loadConversations() {
    try {
        const res = await fetch('/chat/api/conversations', {
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN }
        });
        const json = await res.json();
        if (json.success) {
            conversations = json.conversations || [];
            renderConversationsList();
        }
    } catch (e) {
        console.error('Could not fetch conversations:', e);
    } finally {
        const loadingEl = document.getElementById('chat-list-loading');
        if (loadingEl) loadingEl.style.display = 'none';
    }
}

async function loadContacts() {
    try {
        const res = await fetch('/chat/api/contacts', {
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN }
        });
        const json = await res.json();
        if (json.success) {
            contacts = json.contacts || [];
            renderContactsList();
        }
    } catch (e) {
        console.error('Could not fetch contacts:', e);
    }
}


// 5. Tab switch (Chats / Directory / Settings)
function switchChatTab(tab) {
    currentTab = tab;
    document.querySelectorAll('#chat-sidebar .ui-tab').forEach((b) => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab ? 'true' : 'false');
    });
    const convsList = document.getElementById('chat-convs-list');
    if (convsList) convsList.style.display = tab === 'convs' ? 'flex' : 'none';
    const contactsList = document.getElementById('chat-contacts-list');
    if (contactsList) contactsList.style.display = tab === 'contacts' ? 'flex' : 'none';
    const loadingEl = document.getElementById('chat-list-loading');
    if (loadingEl && tab === 'settings') loadingEl.style.display = 'none';
    const settingsPane = document.getElementById('chat-settings-pane');
    if (settingsPane) {
        settingsPane.style.display = tab === 'settings' ? 'block' : 'none';
        if (tab === 'settings' && window.compactFormHints) {
            window.compactFormHints(settingsPane);
        }
    }
    const searchWrap = document.getElementById('chat-search-wrap');
    if (searchWrap) {
        searchWrap.style.display = tab === 'settings' ? 'none' : '';
    }
    if (tab === 'convs' && typeof loadConversations === 'function') {
        loadConversations();
    } else if (tab === 'contacts' && typeof loadContacts === 'function') {
        loadContacts();
    }
}

// 6. Start a direct chat
async function startDirectChatWith(targetExt, targetName) {
    try {
        const res = await fetch('/chat/api/conversations/direct', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ target_extension: targetExt })
        });
        const json = await res.json();
        if (json.success && json.conversation) {
            switchChatTab('convs');
            openConversation(json.conversation);
            loadConversations();
        }
    } catch (e) {
        alert(__('js.chat.err_start', e.message));
    }
}

// 7. Open a conversation
async function openConversation(conv, pushHistory = true) {
    currentConvId = conv.id;
    currentReceipts = { read: 0, delivered: 0 };
    currentConv = conv;
    currentTargetExt = conv.target_ext || '';
    const isGroup = conv.type === 'group';
    const isApp = isAppNoticeConversation(conv);
    const inputBar = document.querySelector('.chat-input-bar');
    if (inputBar) inputBar.style.display = isApp ? 'none' : '';
    if (isApp) cancelUploadPreview();

    // Switch to the conversation view on mobile
    const cardWrapper = document.querySelector('.chat-card-wrapper');
    if (cardWrapper) {
        cardWrapper.classList.add('is-chat-open');
    }
    const chatContainer = document.querySelector('.chat-container');
    if (chatContainer) {
        chatContainer.classList.add('is-chat-open');
    }
    if (pushHistory && window.innerWidth <= 768) {
        try {
            window.history.pushState({ chatActive: true, convId: conv.id }, '');
        } catch (e) {}
    }

    const emptyState = document.getElementById('chat-empty-state');
    const activePane = document.getElementById('chat-active-pane');
    if (emptyState) emptyState.style.display = 'none';
    if (activePane) activePane.style.display = 'flex';

    const avatarBox = document.getElementById('active-target-avatar');
    const nameEl = document.getElementById('active-target-name');
    const extEl = document.getElementById('active-target-ext');
    const statusDot = document.getElementById('active-target-status-dot');
    const statusText = document.getElementById('active-target-status-text');
    const callBtn = document.getElementById('active-target-call-btn');
    const groupInfoBtn = document.getElementById('active-group-info-btn');

    if (isGroup) {
        if (avatarBox) {
            if (conv.avatar_url) {
                avatarBox.style.background = 'transparent';
                avatarBox.innerHTML = `<img src="${escapeHtml(sanitizeAttachmentUrl(conv.avatar_url))}" class="chat-avatar-image">`;
            } else {
                avatarBox.innerHTML = `<i class="fas ${isApp ? 'fa-bell' : 'fa-users'} u-fs-18"></i>`;
                avatarBox.style.background = 'linear-gradient(135deg, #6366f1, #8b5cf6)';
            }
        }
        if (statusDot) statusDot.style.display = 'none';
        if (nameEl) nameEl.textContent = conv.title || __('js.chat.group');
        if (extEl) {
            extEl.textContent = `${conv.member_count || 0} ${__('js.chat.members')}`;
            extEl.style.background = 'rgba(99, 102, 241, 0.12)';
            extEl.style.color = '#6366f1';
        }
        if (statusText) {
            statusText.textContent = isApp ? __('js.chat.app_notice_only') : __('js.chat.click_group_info');
            statusText.style.color = 'var(--text-muted)';
        }
        if (callBtn) callBtn.style.display = 'none';
        if (groupInfoBtn) groupInfoBtn.style.display = 'inline-flex';
        setGroupCallButtons(!isApp);

        fetchGroupDetails(conv.id);
    } else {
        setGroupCallButtons(false);
        if (avatarBox) {
            avatarBox.style.background = 'var(--primary)';
            avatarBox.innerHTML = `
                <span id="active-target-initial">${escapeHtml((conv.target_name || conv.target_ext || 'U').charAt(0).toUpperCase())}</span>
                <span id="active-target-status-dot" class="chat-presence chat-presence-11${conv.target_online ? ' is-online' : ''}"></span>
            `;
        }
        // Re-query after innerHTML replacement: opening a group chat removes #active-target-status-dot.
        const freshStatusDot = document.getElementById('active-target-status-dot');
        if (freshStatusDot) freshStatusDot.style.display = 'block';
        if (nameEl) nameEl.textContent = conv.target_name || conv.target_ext;
        if (extEl) {
            extEl.textContent = '#' + conv.target_ext;
            extEl.style.background = 'rgba(0,0,0,0.06)';
            extEl.style.color = 'var(--text-muted)';
        }
        if (statusText) {
            statusText.textContent = conv.target_online ? __('js.chat.online') : __('js.chat.offline');
            statusText.style.color = conv.target_online ? '#10b981' : 'var(--text-muted)';
        }
        if (callBtn) callBtn.style.display = 'inline-flex';
        if (groupInfoBtn) groupInfoBtn.style.display = 'none';
    }

    // Fetch the messages
    await loadMessages(conv.id);

    // Re-render the list (to update the selected background)
    renderConversationsList();

    // Focus the textarea on desktop (only > 768px, so the keyboard does not pop up and cover the screen on mobile)
    if (!isApp && window.innerWidth > 768) {
        const inputEl = document.getElementById('chat-input-textarea');
        if (inputEl) inputEl.focus();
    }
}

// On mobile: close the active chat and go back to the list
function closeActiveChatMobile(popHistory = true) {
    const cardWrapper = document.querySelector('.chat-card-wrapper');
    if (cardWrapper) {
        cardWrapper.classList.remove('is-chat-open');
    }
    const chatContainer = document.querySelector('.chat-container');
    if (chatContainer) {
        chatContainer.classList.remove('is-chat-open');
    }
    currentConvId = null;
    currentConv = null;
    currentTargetExt = null;
    const emptyState = document.getElementById('chat-empty-state');
    const activePane = document.getElementById('chat-active-pane');
    if (emptyState) emptyState.style.display = 'flex';
    if (activePane) activePane.style.display = 'none';
    renderConversationsList();

    if (popHistory && window.history.state && window.history.state.chatActive) {
        window.history.back();
    }
}

// Browser / Android hardware back-button listener
if (!window._chatPopstateHooked) {
    window._chatPopstateHooked = true;
    window.addEventListener('popstate', (e) => {
    const cardWrapper = document.querySelector('.chat-card-wrapper');
    if (cardWrapper && cardWrapper.classList.contains('is-chat-open')) {
        closeActiveChatMobile(false);
    }
    });
}

async function loadMessages(convId) {
    const scrollEl = document.getElementById('chat-messages-scroll');
    scrollEl.innerHTML = '<div class="u-text-center u-muted u-p-20"><i class="fas fa-spinner fa-spin"></i> ' + __('js.chat.loading_messages') + '</div>';

    try {
        const res = await fetch(`/chat/api/messages?conversation_id=${convId}&limit=50`, {
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN }
        });
        const json = await res.json();
        scrollEl.innerHTML = '';
        window.chatMessagesById = {};
        if (json.success && json.messages) {
            if (json.messages.length === 0) {
                scrollEl.innerHTML = '<div class="chat-empty-messages">' + __('js.chat.no_messages') + '</div>';
            } else {
                json.messages.forEach(m => appendMessageToUI(m));
            }
            scrollToBottom();
        }
    } catch (e) {
        scrollEl.innerHTML = '<div class="u-ta-center u-danger u-p-20">' + __('js.chat.err_messages') + '</div>';
    }
}


// 8b. Deleting a message: only your own; everyone then sees "message deleted".
window.chatMessagesById = window.chatMessagesById || {};

async function deleteChatMessage(msgId) {
    if (!msgId || !confirm(__('js.chat.confirm_delete_msg'))) return;
    try {
        const res = await fetch('/chat/api/messages/delete', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ message_id: msgId })
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok || !json.success) {
            const key = res.status === 403 && window.CHAT_DELETE_WINDOW > 0 ? 'js.chat.err_delete_too_late' : 'js.chat.err_delete_msg';
            alert(__(key, window.CHAT_DELETE_WINDOW));
            return;
        }
        // The message_deleted event updates every open screen; this one at once.
        showMessageDeleted(msgId);
    } catch (e) {
        alert(__('js.chat.err_delete_msg', window.CHAT_DELETE_WINDOW));
    }
}


// 9. Send a message
async function sendMessage() {
    const textarea = document.getElementById('chat-input-textarea');
    const text = textarea.value.trim();

    if (!text && !pendingUpload) {
        return;
    }

    if (!currentConvId) {
        return;
    }

    let payload = {
        action: 'send_message',
        conversation_id: currentConvId,
        msg_type: 'text',
        message: text
    };

    if (pendingUpload) {
        payload.msg_type = pendingUpload.msg_type;
        payload.attachment_url = pendingUpload.attachment_url;
        payload.file_name = pendingUpload.file_name;
        payload.file_size = pendingUpload.file_size;
        payload.mime_type = pendingUpload.mime_type;
        cancelUploadPreview();
    }

    textarea.value = '';
    textarea.style.height = 'auto';

    // Send over the socket when the WebSocket is open, otherwise fall back to the REST API
    if (ws && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify(payload));
    } else {
        try {
            await fetch('/chat/api/messages', {
                method: 'POST',
                headers: {
                    'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(payload)
            });
            loadMessages(currentConvId);
        } catch (e) {
            alert(__('js.chat.err_send', e.message));
        }
    }
}

// 10. File selection & upload
async function handleFileSelected(event, type) {
    const file = event.target.files[0];
    if (!file) return;

    // Size check (max 25MB)
    if (file.size > 25 * 1024 * 1024) {
        alert(__('js.chat.too_big'));
        event.target.value = '';
        return;
    }

    const formData = new FormData();
    formData.append('file', file);

    const previewBar = document.getElementById('chat-upload-preview-bar');
    const filenameEl = document.getElementById('chat-upload-filename');
    const filesizeEl = document.getElementById('chat-upload-filesize');

    previewBar.style.display = 'flex';
    filenameEl.textContent = __('js.chat.uploading', file.name);
    filesizeEl.textContent = '(' + formatFileSize(file.size) + ')';

    try {
        const res = await fetch('/chat/api/upload', {
            method: 'POST',
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN },
            body: formData
        });
        const json = await res.json();
        if (json.success) {
            pendingUpload = json;
            filenameEl.textContent = file.name;
        } else {
            alert(__('js.chat.err_upload', json.error || __('js.chat.unknown_error')));
            cancelUploadPreview();
        }
    } catch (e) {
        alert(__('js.chat.err_file', e.message));
        cancelUploadPreview();
    } finally {
        event.target.value = '';
    }
}

function cancelUploadPreview() {
    pendingUpload = null;
    const uploadPreviewBar = document.getElementById('chat-upload-preview-bar');
    if (uploadPreviewBar) uploadPreviewBar.style.display = 'none';
}

// 11. Typing event
function handleInputTyping() {
    if (!currentConvId || !ws || ws.readyState !== WebSocket.OPEN) return;

    if (!isTypingSent) {
        isTypingSent = true;
        ws.send(JSON.stringify({
            action: 'typing',
            conversation_id: currentConvId,
            is_typing: true
        }));
    }

    clearTimeout(typingTimeout);
    typingTimeout = setTimeout(() => {
        isTypingSent = false;
        if (ws && ws.readyState === WebSocket.OPEN) {
            ws.send(JSON.stringify({
                action: 'typing',
                conversation_id: currentConvId,
                is_typing: false
            }));
        }
    }, 2000);
}


// 12. Okundu Bildirimi
function markCurrentConversationRead(lastMsgId) {
    if (!currentConvId) return;
    if (ws && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify({
            action: 'mark_read',
            conversation_id: currentConvId,
            last_message_id: lastMsgId || 0
        }));
    }
}

// Receipts of the open conversation (server "receipts" event), used for own
// messages appended after the event arrived.
window.currentReceipts = { read: 0, delivered: 0 };


// 14. Call the extension directly (PBX integration)
function callTargetExtension() {
    if (!currentTargetExt) return;
    // The portal's softphone (header_phone.js). It used to look for
    // dialNumber()/makeCall(), which did not exist, and opened a tel: link
    // in the browser when they were not found.
    if (typeof headerPhoneMakeCall === 'function') {
        const input = document.getElementById('header-quick-dial-input');
        if (input) input.value = currentTargetExt;
        headerPhoneMakeCall();
    } else {
        window.location.href = 'tel:' + currentTargetExt;
    }
}

// 14b. Conference call of a group chat. The chat service opens the call and
// gives its dial address; joining is an ordinary call from the header phone,
// and the PBX lets only members of the group in.

async function chatCallRequest(body, video) {
    if ((localStorage.getItem('phone_mode') || 'webrtc') === 'sip' || typeof headerPhoneMakeCall !== 'function') {
        if (window.notify) window.notify.warning(__('js.chat.call_needs_webphone'));
        return;
    }
    try {
        const res = await fetch('/chat/api/conversations/call', {
            method: 'POST',
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN, 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });
        const json = await res.json();
        if (!json.success || !json.call || !/^cc[0-9]+$/.test(json.call.dial || '')) {
            if (window.notify) window.notify.error(json.error || __('js.chat.call_failed'));
            return;
        }
        const input = document.getElementById('header-quick-dial-input');
        if (input) input.value = json.call.dial;
        headerPhoneMakeCall(!!json.call.video && video !== false);
        if (input) input.value = '';
    } catch (e) {
        if (window.notify) window.notify.error(__('js.chat.call_failed'));
    }
}

function startChatCall(video) {
    if (!currentConvId) return;
    chatCallRequest({ conversation_id: currentConvId, video: !!video }, !!video);
}

function joinChatCall(callId, video) {
    chatCallRequest({ call_id: callId }, !!video);
}


// 17. Helper functions
function handleInputKeydown(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
    }
}


function closeActiveConversation() {
    currentConvId = null;
    currentConv = null;
    currentTargetExt = null;
    const activePane = document.getElementById('chat-active-pane');
    const emptyState = document.getElementById('chat-empty-state');
    if (activePane) activePane.style.display = 'none';
    if (emptyState) emptyState.style.display = 'flex';
    closeGroupInfoModal();
}

function handleHeaderClick() {
    if (currentConv && currentConv.type === 'group') {
        openGroupInfoModal();
    }
}
