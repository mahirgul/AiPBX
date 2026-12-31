/* Page script of templates/views/phones/index.php */

let currentPhoneInactiveUsers = {};

function clearPreservedPhoneOptions(select) {
    if (!select) return;
    Array.from(select.querySelectorAll('option[data-inactive-preserved="1"]')).forEach(opt => opt.remove());
}

function ensurePhoneSelectOption(select, userId) {
    const uid = String(userId || '0');
    if (!select || uid === '0') return;
    if (Array.from(select.options).some(o => o.value === uid)) return;
    const opt = document.createElement('option');
    opt.value = uid;
    opt.dataset.inactivePreserved = '1';
    opt.textContent = (currentPhoneInactiveUsers && currentPhoneInactiveUsers[uid]) || ('#' + uid);
    select.appendChild(opt);
}

function openCreatePhoneModal() {
    currentPhoneInactiveUsers = {};
    const primarySel = document.getElementById('phone_user');
    clearPreservedPhoneOptions(primarySel);
    document.getElementById('phoneModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + escapeHtml(__('js.phones.add'));
    document.getElementById('phone_id').value = '0';
    document.getElementById('phone_mac').value = '';
    primarySel.value = '0';
    document.getElementById('phone_notes').value = '';
    document.getElementById('phone_extra').value = '';
    const region = document.getElementById('phone_region');
    region.value = region.dataset.default;
    setPhoneExtraAccounts([]);
    UIHelper.openOverlayModal('phoneModal');
}

function openEditPhoneModal(p) {
    currentPhoneInactiveUsers = (p && p.inactive_users && typeof p.inactive_users === 'object') ? p.inactive_users : {};
    const primarySel = document.getElementById('phone_user');
    clearPreservedPhoneOptions(primarySel);
    document.getElementById('phoneModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(__('js.phones.edit') + ' ' + (p.mac || ''));
    document.getElementById('phone_id').value = p.id || '0';
    document.getElementById('phone_mac').value = p.mac || '';
    document.getElementById('phone_model').value = p.model || '';
    const primaryUid = String(p.user_id || 0);
    ensurePhoneSelectOption(primarySel, primaryUid);
    primarySel.value = primaryUid;
    document.getElementById('phone_notes').value = p.notes || '';
    document.getElementById('phone_extra').value = p.extra_settings || '';
    const region = document.getElementById('phone_region');
    region.value = String(p.region_id || region.dataset.default);
    setPhoneExtraAccounts(Array.isArray(p.extra_user_ids) ? p.extra_user_ids : []);
    UIHelper.openOverlayModal('phoneModal');
}

function phoneMaxAccounts() {
    const model = document.getElementById('phone_model');
    if (!model) return 1;
    return Number((window.PHONE_MODEL_ACCOUNTS || {})[model.value] || 1);
}

function setPhoneExtraAccounts(userIds) {
    const container = document.getElementById('phone_extra_accounts');
    if (!container) return;
    container.replaceChildren();
    for (const uid of userIds) {
        if (Number(uid) > 0) {
            addPhoneAccountRow(String(uid), true);
        }
    }
    syncPhoneAccountCapacity();
}

function nextAvailablePhoneUserValue() {
    const primary = document.getElementById('phone_user');
    const container = document.getElementById('phone_extra_accounts');
    if (!primary || !container) return '0';
    const used = new Set();
    if (primary.value && primary.value !== '0') {
        used.add(primary.value);
    }
    const selects = Array.from(container.querySelectorAll('select'));
    for (const sel of selects) {
        if (sel.value && sel.value !== '0') {
            used.add(sel.value);
        }
    }
    const lastVal = selects.length > 0 ? selects[selects.length - 1].value : primary.value;
    const opts = Array.from(primary.options).filter(o => o.value !== '0');
    const lastIdx = opts.findIndex(o => o.value === lastVal);
    if (lastIdx >= 0) {
        for (let i = lastIdx + 1; i < opts.length; i++) {
            if (!used.has(opts[i].value)) return opts[i].value;
        }
    }
    for (const o of opts) {
        if (!used.has(o.value)) return o.value;
    }
    return '0';
}

function addPhoneAccountRow(selectedUserId, skipSync) {
    const container = document.getElementById('phone_extra_accounts');
    const tpl = document.getElementById('phoneAccountOptionTpl');
    if (!container || !tpl) return;
    const max = phoneMaxAccounts();
    if (!skipSync && container.children.length >= Math.max(0, max - 1)) {
        return;
    }
    const initialValue = selectedUserId !== undefined ? String(selectedUserId) : nextAvailablePhoneUserValue();
    const row = document.createElement('div');
    row.className = 'phone-account-row';

    const badge = document.createElement('span');
    badge.className = 'badge badge-secondary phone-account-slot';

    const select = document.createElement('select');
    select.name = 'extra_user_ids[]';
    select.className = 'form-control form-control-sm';
    select.innerHTML = tpl.innerHTML;
    ensurePhoneSelectOption(select, initialValue);
    select.value = initialValue;

    const removeLabel = __('js.phones.remove_account');
    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'btn btn-icon btn-danger btn-sm';
    removeBtn.setAttribute('data-tip', removeLabel);
    removeBtn.setAttribute('aria-label', removeLabel);
    removeBtn.innerHTML = '<i class="fas fa-trash-alt" aria-hidden="true"></i>';
    removeBtn.addEventListener('click', () => {
        row.remove();
        syncPhoneAccountCapacity();
    });

    row.append(badge, select, removeBtn);
    container.appendChild(row);
    if (!skipSync) {
        syncPhoneAccountCapacity();
    }
}

function syncPhoneAccountCapacity() {
    const group = document.getElementById('phoneExtraAccountsGroup');
    const container = document.getElementById('phone_extra_accounts');
    const cap = document.getElementById('phone_accounts_cap');
    const addBtn = document.getElementById('phone_add_account_btn');
    if (!group || !container) return;
    const max = phoneMaxAccounts();
    group.hidden = max <= 1;
    if (cap) {
        cap.textContent = __('js.phones.accounts_max').replace('%d', String(max));
    }
    const rows = Array.from(container.children);
    rows.forEach((row, idx) => {
        const slot = idx + 2;
        const badge = row.querySelector('.phone-account-slot');
        const select = row.querySelector('select');
        if (badge) badge.textContent = '#' + slot;
        if (select) select.setAttribute('aria-label', __('js.phones.account_slot').replace('%d', String(slot)));
        row.hidden = slot > max;
        if (select) select.disabled = slot > max;
    });
    if (addBtn) {
        addBtn.disabled = rows.filter(r => !r.hidden).length >= Math.max(0, max - 1);
    }
}

function copyProvisionUrl(btn) {
    UIHelper.copyToClipboard(btn.getAttribute('data-url') || '', __('js.phones.url_copied'));
}

// ---- The file a phone gets (passwords hidden until asked for) ----
var phoneFile = { id: 0, mac: '', files: [], current: 0, revealed: false };

function showPhoneFile(phoneId, mac, reveal, index) {
    const form = new FormData();
    form.append('csrf_token', window.CSRF_TOKEN);
    form.append('action', 'preview');
    form.append('phone_id', String(phoneId));
    if (reveal) form.append('reveal', '1');
    fetch('/phones', { method: 'POST', body: form })
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                alert(data.message || __('js.phones.failed'));
                return;
            }
            Object.assign(phoneFile, { id: phoneId, mac: mac, files: data.files || [], current: index || 0, revealed: !!data.revealed });
            renderPhoneFile();
            UIHelper.openOverlayModal('phoneFileModal');
        })
        .catch(() => alert(__('js.phones.failed')));
}

function renderPhoneFile() {
    const f = phoneFile.files[phoneFile.current] || { name: '', content: '' };
    document.getElementById('phoneFileTitle').textContent = phoneFile.mac + ' · ' + f.name;
    document.getElementById('phoneFileContent').textContent = f.content;
    const tabs = document.getElementById('phoneFileTabs');
    tabs.innerHTML = '';
    if (phoneFile.files.length > 1) {
        phoneFile.files.forEach((file, i) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm ' + (i === phoneFile.current ? 'btn-primary' : 'btn-secondary');
            b.textContent = file.name;
            b.onclick = () => { phoneFile.current = i; renderPhoneFile(); };
            tabs.appendChild(b);
        });
    }
    document.getElementById('phoneFileNote').textContent = phoneFile.revealed ? '' : __('js.phones.passwords_hidden');
    const rb = document.getElementById('phoneFileReveal');
    if (rb) {
        rb.querySelector('i').className = phoneFile.revealed ? 'fas fa-eye-slash' : 'fas fa-eye';
        rb.querySelector('span').textContent = phoneFile.revealed ? __('js.phones.hide_passwords') : __('js.phones.show_passwords');
    }
}

function togglePhoneFilePasswords() {
    showPhoneFile(phoneFile.id, phoneFile.mac, !phoneFile.revealed, phoneFile.current);
}

function copyPhoneFile() {
    const f = phoneFile.files[phoneFile.current];
    if (f) UIHelper.copyToClipboard(f.content, __('js.phones.file_copied'));
}

function showPhoneAdminPassword(phoneId) {
    const form = new FormData();
    form.append('csrf_token', window.CSRF_TOKEN);
    form.append('action', 'admin_password');
    form.append('phone_id', String(phoneId));
    fetch('/phones', { method: 'POST', body: form })
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                alert(data.message || __('js.phones.failed'));
                return;
            }
            window.prompt(__('js.phones.admin_password'), data.password);
        })
        .catch(() => alert(__('js.phones.failed')));
}

function phonesShowModelSettings() {
    const model = document.getElementById('modelSettingsModel');
    const text = document.getElementById('modelSettingsText');
    if (model && text) text.value = (window.PHONE_MODEL_SETTINGS || {})[model.value] || '';
}
