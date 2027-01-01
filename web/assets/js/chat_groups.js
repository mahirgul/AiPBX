/* Group chat modal & member management helpers (split from chat.js). */

function openNewGroupModal() {
    document.getElementById('new-group-title').value = '';
    document.getElementById('new-group-desc').value = '';
    document.getElementById('new-group-search-contacts').value = '';
    newGroupAvatarUrl = '';
    document.getElementById('new-group-avatar-preview').innerHTML = '<i class="fas fa-camera"></i>';
    document.getElementById('new-group-selected-count').textContent = '0';

    const listEl = document.getElementById('new-group-contacts-list');
    listEl.innerHTML = '';

    if (contacts.length === 0) {
        listEl.innerHTML = '<div class="u-p-12 u-ta-center u-muted u-fs-12">' + __('js.chat.no_contacts') + '</div>';
    } else {
        contacts.forEach(u => {
            const row = document.createElement('label');
            row.className = 'chat-group-picker-item';
            row.innerHTML = `
                <input type="checkbox" value="${escapeHtml(u.extension)}" class="new-group-contact-cb u-pointer" onchange="updateNewGroupSelectedCount()">
                <div class="u-w-24 u-h-24 u-r-50pc chat-avatar-primary u-d-flex u-ai-center u-jc-center u-fs-11 u-fw-700">
                    ${escapeHtml((u.full_name || u.extension).charAt(0).toUpperCase())}
                </div>
                <div class="u-flex-1 u-minw-0 u-fs-13 u-text-main u-text-overflow-ellipsis u-of-hidden u-nowrap">
                    ${escapeHtml(u.full_name)} <span class="u-muted u-fs-11">(#${escapeHtml(u.extension)})</span>
                </div>
            `;
            listEl.appendChild(row);
        });
    }

    document.getElementById('chat-new-group-modal').style.display = 'flex';
    document.getElementById('new-group-title').focus();
}

function closeNewGroupModal() {
    document.getElementById('chat-new-group-modal').style.display = 'none';
}

function filterNewGroupContacts(query) {
    const q = query.toLowerCase().trim();
    const rows = document.querySelectorAll('#new-group-contacts-list > label');
    rows.forEach(r => {
        r.style.display = r.textContent.toLowerCase().includes(q) ? 'flex' : 'none';
    });
}

function updateNewGroupSelectedCount() {
    const checked = document.querySelectorAll('.new-group-contact-cb:checked');
    document.getElementById('new-group-selected-count').textContent = checked.length;
}

async function handleNewGroupAvatarSelect(event) {
    const file = event.target.files[0];
    if (!file) return;
    const formData = new FormData();
    formData.append('file', file);
    try {
        const res = await fetch('/chat/api/upload?type=avatar', {
            method: 'POST',
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN },
            body: formData
        });
        const json = await res.json();
        if (json.success && json.attachment_url) {
            newGroupAvatarUrl = json.attachment_url;
            const safe = sanitizeAttachmentUrl(json.attachment_url);
            document.getElementById('new-group-avatar-preview').innerHTML = `<img src="${escapeHtml(safe)}" class="chat-avatar-preview">`;
        } else {
            alert(__('js.chat.err_avatar', json.error || __('js.chat.error')));
        }
    } catch (e) {
        alert(__('js.chat.err_image', e.message));
    } finally {
        event.target.value = '';
    }
}

async function submitCreateGroup() {
    const title = document.getElementById('new-group-title').value.trim();
    const desc = document.getElementById('new-group-desc').value.trim();
    if (!title) {
        alert(__('js.chat.need_name'));
        document.getElementById('new-group-title').focus();
        return;
    }

    const checkedBoxes = document.querySelectorAll('.new-group-contact-cb:checked');
    const members = [];
    checkedBoxes.forEach(cb => members.push(cb.value));

    const submitBtn = document.getElementById('new-group-submit-btn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + __('js.chat.creating');

    try {
        const res = await fetch('/chat/api/conversations/group', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                title: title,
                description: desc,
                avatar_url: newGroupAvatarUrl,
                members: members
            })
        });
        const json = await res.json();
        if (json.success && json.conversation) {
            closeNewGroupModal();
            switchChatTab('convs');
            openConversation(json.conversation);
            loadConversations();
        } else {
            alert(__('js.chat.err_create', json.error || __('js.chat.error')));
        }
    } catch (e) {
        alert(__('js.chat.err_request', e.message));
    } finally {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-check"></i> ' + __('js.chat.create_group');
    }
}

async function fetchGroupDetails(convId) {
    try {
        const res = await fetch(`/chat/api/conversations/group?conversation_id=${convId}`, {
            headers: { 'Authorization': 'Bearer ' + window.CHAT_TOKEN }
        });
        const json = await res.json();
        if (json.success && json.conversation) {
            if (currentConv && currentConv.id === convId) {
                currentConv = Object.assign(currentConv, json.conversation);
                const count = currentConv.member_count || (currentConv.participants ? currentConv.participants.length : 0);
                document.getElementById('active-target-ext').textContent = `${count} ${__('js.chat.members')}`;
            }
            return json.conversation;
        }
    } catch(e) {}
    return null;
}

async function openGroupInfoModal() {
    if (!currentConv || currentConv.type !== 'group') return;
    const modal = document.getElementById('chat-group-info-modal');
    modal.style.display = 'flex';

    // Fetch the details and render
    const conv = await fetchGroupDetails(currentConv.id) || currentConv;
    renderGroupInfo(conv);
}

function closeGroupInfoModal() {
    document.getElementById('chat-group-info-modal').style.display = 'none';
}

function renderGroupInfo(conv) {
    const isApp = typeof isAppNoticeConversation === 'function' && isAppNoticeConversation(conv);
    const avatarBox = document.getElementById('group-info-avatar-box');
    if (conv.avatar_url) {
        avatarBox.style.background = 'transparent';
        avatarBox.innerHTML = `<img src="${escapeHtml(sanitizeAttachmentUrl(conv.avatar_url))}" class="chat-avatar-image">`;
    } else {
        avatarBox.style.background = 'linear-gradient(135deg, #6366f1, #8b5cf6)';
        avatarBox.innerHTML = `<i class="fas ${isApp ? 'fa-bell' : 'fa-users'}"></i>`;
    }

    document.getElementById('group-info-title').textContent = conv.title || __('js.chat.group');
    document.getElementById('group-info-desc').textContent = conv.description || (isApp ? __('js.chat.app_notice_only') : __('js.chat.no_desc'));
    document.getElementById('group-info-meta').textContent = `${__('js.chat.created_by')}: #${conv.created_by || ''} • ${conv.created_at ? formatTime(conv.created_at) : ''}`;

    const isAdmin = conv.my_role === 'admin';
    document.getElementById('group-info-edit-btn').style.display = isAdmin ? 'inline-block' : 'none';
    document.getElementById('group-info-add-member-btn').style.display = isAdmin ? 'inline-block' : 'none';
    document.getElementById('group-info-delete-btn').style.display = isAdmin ? 'inline-block' : 'none';

    const participants = conv.participants || [];
    document.getElementById('group-info-members-count').textContent = participants.length;

    const listEl = document.getElementById('group-info-members-list');
    listEl.innerHTML = '';

    participants.forEach(p => {
        const row = document.createElement('div');
        row.className = 'chat-group-member';

        const isMe = p.extension === window.MY_EXT;
        const roleBadge = p.role === 'admin' 
            ? '<span class="badge chat-admin-badge">' + __('js.chat.admin') + '</span>'
            : '';

        let actionsHtml = '';
        if (isAdmin && !isMe) {
            const safeExtAttr = escapeJsAttr(p.extension);
            const safeNameAttr = escapeJsAttr(p.full_name);
            const toggleRoleAction = p.role === 'admin'
                ? `<button class="btn btn-sm btn-outline-secondary chat-member-action" onclick="updateMemberRole('${safeExtAttr}', '${safeNameAttr}', 'member')" title="${__('js.chat.remove_admin')}"><i class="fas fa-user-minus"></i></button>`
                : `<button class="btn btn-sm btn-outline-primary chat-member-action" onclick="updateMemberRole('${safeExtAttr}', '${safeNameAttr}', 'admin')" title="${__('js.chat.make_admin')}"><i class="fas fa-user-shield"></i></button>`;

            actionsHtml = `
                <div class="u-d-flex u-ai-center u-gap-4">
                    ${toggleRoleAction}
                    <button class="btn btn-sm btn-outline-danger chat-member-action" onclick="removeMemberFromGroup('${safeExtAttr}', '${safeNameAttr}')" title="${__('js.chat.remove_member')}">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            `;
        }

        row.innerHTML = `
            <div class="u-d-flex u-ai-center u-gap-10 u-minw-0">
                <div class="u-relative u-w-32 u-h-32 u-r-50pc chat-avatar-primary u-d-flex u-ai-center u-jc-center u-fs-12 u-fw-700 u-flex-shrink-0">
                    ${escapeHtml((p.full_name || p.extension).charAt(0).toUpperCase())}
                    <span class="chat-presence chat-presence-8${p.is_online ? ' is-online' : ''}"></span>
                </div>
                <div class="u-minw-0">
                    <div class="u-fs-13 u-fw-600 u-text-main u-text-overflow-ellipsis u-of-hidden u-nowrap">
                        ${escapeHtml(p.full_name)} ${isMe ? '<span class="u-muted u-fs-11">(Siz)</span>' : ''}
                    </div>
                    <div class="u-muted u-fs-11">
                        #${escapeHtml(p.extension)}
                    </div>
                </div>
            </div>
            <div class="u-d-flex u-ai-center u-gap-6 u-flex-shrink-0">
                ${roleBadge}
                ${actionsHtml}
            </div>
        `;
        listEl.appendChild(row);
    });
}

async function promptEditGroupInfo() {
    if (!currentConv) return;
    const newTitle = prompt(__('js.chat.prompt_name'), currentConv.title || '');
    if (newTitle === null) return;
    const trimmedTitle = newTitle.trim();
    if (!trimmedTitle) {
        alert(__('js.chat.name_empty'));
        return;
    }
    const newDesc = prompt(__('js.chat.prompt_desc'), currentConv.description || '') || '';

    try {
        const res = await fetch('/chat/api/conversations/group/update', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                conversation_id: currentConv.id,
                title: trimmedTitle,
                description: newDesc.trim(),
                avatar_url: currentConv.avatar_url || ''
            })
        });
        const json = await res.json();
        if (json.success) {
            currentConv.title = trimmedTitle;
            currentConv.description = newDesc.trim();
            document.getElementById('active-target-name').textContent = trimmedTitle;
            renderGroupInfo(currentConv);
            loadConversations();
        } else {
            alert(__('js.chat.err_update', json.error || __('js.chat.error')));
        }
    } catch(e) {
        alert(__('js.chat.err_request', e.message));
    }
}

function openAddMembersModal() {
    if (!currentConv) return;
    const modal = document.getElementById('chat-add-members-modal');
    document.getElementById('add-members-search').value = '';
    const listEl = document.getElementById('add-members-contacts-list');
    listEl.innerHTML = '';

    const currentMemberExts = new Set((currentConv.participants || []).map(p => p.extension));
    const availableContacts = contacts.filter(u => !currentMemberExts.has(u.extension));

    if (availableContacts.length === 0) {
        listEl.innerHTML = '<div class="u-p-14 u-ta-center u-muted u-fs-12">' + __('js.chat.no_more_users') + '</div>';
    } else {
        availableContacts.forEach(u => {
            const row = document.createElement('label');
            row.className = 'chat-group-picker-item';
            row.innerHTML = `
                <input type="checkbox" value="${escapeHtml(u.extension)}" class="add-members-cb u-pointer">
                <div class="u-w-24 u-h-24 u-r-50pc chat-avatar-primary u-d-flex u-ai-center u-jc-center u-fs-11 u-fw-700">
                    ${escapeHtml((u.full_name || u.extension).charAt(0).toUpperCase())}
                </div>
                <div class="u-flex-1 u-minw-0 u-fs-13 u-text-main u-text-overflow-ellipsis u-of-hidden u-nowrap">
                    ${escapeHtml(u.full_name)} <span class="u-muted u-fs-11">(#${escapeHtml(u.extension)})</span>
                </div>
            `;
            listEl.appendChild(row);
        });
    }

    modal.style.display = 'flex';
}

function closeAddMembersModal() {
    document.getElementById('chat-add-members-modal').style.display = 'none';
}

function filterAddMembersContacts(query) {
    const q = query.toLowerCase().trim();
    const rows = document.querySelectorAll('#add-members-contacts-list > label');
    rows.forEach(r => {
        r.style.display = r.textContent.toLowerCase().includes(q) ? 'flex' : 'none';
    });
}

async function submitAddMembers() {
    if (!currentConv) return;
    const checked = document.querySelectorAll('.add-members-cb:checked');
    const exts = [];
    checked.forEach(cb => exts.push(cb.value));

    if (exts.length === 0) {
        alert(__('js.chat.select_one'));
        return;
    }

    const btn = document.getElementById('add-members-submit-btn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + __('js.chat.adding') + '';

    try {
        const res = await fetch('/chat/api/conversations/group/members/add', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                conversation_id: currentConv.id,
                extensions: exts
            })
        });
        const json = await res.json();
        if (json.success) {
            closeAddMembersModal();
            const updated = await fetchGroupDetails(currentConv.id);
            if (updated) renderGroupInfo(updated);
            loadConversations();
        } else {
            alert(__('js.chat.err_add', json.error || __('js.chat.error')));
        }
    } catch(e) {
        alert(__('js.chat.err_request', e.message));
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-user-plus"></i> ' + __('js.chat.add') + '';
    }
}

async function removeMemberFromGroup(targetExt, targetName) {
    if (!currentConv) return;
    if (!confirm(__('js.chat.confirm_remove', targetName || ('#' + targetExt)))) {
        return;
    }

    try {
        const res = await fetch('/chat/api/conversations/group/members/remove', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                conversation_id: currentConv.id,
                extension: targetExt
            })
        });
        const json = await res.json();
        if (json.success) {
            const updated = await fetchGroupDetails(currentConv.id);
            if (updated) renderGroupInfo(updated);
            loadConversations();
        } else {
            alert(__('js.chat.err_remove', json.error || __('js.chat.error')));
        }
    } catch(e) {
        alert(__('js.chat.err_request', e.message));
    }
}

async function updateMemberRole(targetExt, targetName, newRole) {
    if (!currentConv) return;
    const roleText = newRole === 'admin' ? __('js.chat.role_admin') : __('js.chat.role_member');
    if (!confirm(__('js.chat.confirm_role', targetName || ('#' + targetExt), roleText))) {
        return;
    }

    try {
        const res = await fetch('/chat/api/conversations/group/members/role', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                conversation_id: currentConv.id,
                extension: targetExt,
                role: newRole
            })
        });
        const json = await res.json();
        if (json.success) {
            const updated = await fetchGroupDetails(currentConv.id);
            if (updated) renderGroupInfo(updated);
        } else {
            alert(__('js.chat.err_role', json.error || __('js.chat.error')));
        }
    } catch(e) {
        alert(__('js.chat.err_request', e.message));
    }
}

async function confirmLeaveGroup() {
    if (!currentConv) return;
    if (!confirm(__('js.chat.confirm_leave', currentConv.title))) {
        return;
    }

    try {
        const res = await fetch('/chat/api/conversations/group/leave', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ conversation_id: currentConv.id })
        });
        const json = await res.json();
        if (json.success) {
            closeActiveConversation();
            loadConversations();
        } else {
            alert(__('js.chat.err_leave', json.error || __('js.chat.error')));
        }
    } catch(e) {
        alert(__('js.chat.err_request', e.message));
    }
}

async function confirmDeleteGroup() {
    if (!currentConv) return;
    if (!confirm(__('js.chat.confirm_delete', currentConv.title))) {
        return;
    }

    try {
        const res = await fetch('/chat/api/conversations/group/delete', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + window.CHAT_TOKEN,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ conversation_id: currentConv.id })
        });
        const json = await res.json();
        if (json.success) {
            closeActiveConversation();
            loadConversations();
        } else {
            alert(__('js.chat.err_delete', json.error || __('js.chat.error')));
        }
    } catch(e) {
        alert(__('js.chat.err_request', e.message));
    }
}
