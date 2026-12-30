/**
 * System Users Client Module
 */
/** Ticks the extra roles of a user; the main role cannot be an extra one as well. */
function setUserExtraRoles(roles) {
    const main = document.getElementById('modal_role').value;
    if (window.UIHelper && typeof UIHelper.setCheckPickerValues === 'function') {
        UIHelper.setCheckPickerValues('modal_extra_roles', roles, { disabledValues: [main] });
        return;
    }
    document.querySelectorAll('#modal_extra_roles input[type="checkbox"]').forEach(cb => {
        cb.checked = roles.includes(cb.value) && cb.value !== main;
        cb.disabled = cb.value === main;
    });
}
if (!window._sysUserRoleListenerBound) {
    window._sysUserRoleListenerBound = true;
    document.addEventListener('change', e => {
        if (e.target && e.target.id === 'modal_role') setUserExtraRoles([...document.querySelectorAll('#modal_extra_roles input:checked')].map(cb => cb.value));
    });
}

function openCreateUserModal() {
    document.getElementById('userModalTitle').innerHTML = '<i class="fas fa-user-plus u-primary"></i> ' + __('js.users.new_title') + '';
    document.getElementById('modal_user_id').value = '0';
    document.getElementById('modal_username').value = '';
    document.getElementById('modal_username').readOnly = false;
    document.getElementById('modal_password_group').style.display = 'block';
    document.getElementById('modal_password').required = false;
    document.getElementById('modal_extension').required = true;
    document.getElementById('modal_password').value = '';
    document.getElementById('modal_full_name').value = '';
    document.getElementById('modal_email').value = '';
    document.getElementById('modal_role').value = 'user';
    setUserExtraRoles([]);
    const extEl = document.getElementById('modal_extension');
    extEl.value = extEl.dataset.suggest || '';
    if (document.getElementById('modal_sip_password')) document.getElementById('modal_sip_password').value = '';
    if (document.getElementById('modal_cid_internal')) document.getElementById('modal_cid_internal').value = '';
    if (document.getElementById('modal_cid_external')) document.getElementById('modal_cid_external').value = '';
    if (document.getElementById('modal_pickup_group')) document.getElementById('modal_pickup_group').value = '';
    ['modal_mode_web', 'modal_mode_mobil', 'modal_mode_sip', 'modal_mode_video'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.checked = true;
    });
    document.getElementById('modal_listen_recordings').checked = false;
    document.getElementById('modal_view_all_cdrs').checked = false;
    if (document.getElementById('modal_view_queue_monitor')) document.getElementById('modal_view_queue_monitor').checked = false;
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = true;

    const tabs = document.getElementById('userModalTabs');
    if (tabs) tabs.hidden = true;
    switchUserModalTab('settings');

    const modal = document.getElementById('userModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function openEditUserModal(u) {
    if (!u) return;

    document.getElementById('userModalTitle').innerHTML = '<i class="fas fa-user-edit u-primary"></i> ' + __('js.users.edit_title') + '' + escapeHtml(u.username || '');
    document.getElementById('modal_user_id').value = u.id;
    document.getElementById('modal_username').value = u.username || '';
    document.getElementById('modal_password_group').style.display = 'none';
    document.getElementById('modal_password').required = false;
    document.getElementById('modal_extension').required = false;
    document.getElementById('modal_password').value = '';
    document.getElementById('modal_full_name').value = u.full_name || '';
    document.getElementById('modal_email').value = u.email || '';
    document.getElementById('modal_role').value = u.role || 'user';
    setUserExtraRoles(String(u.extra_roles || '').split(',').filter(Boolean));
    document.getElementById('modal_extension').value = u.extension || '';
    if (document.getElementById('modal_sip_password')) document.getElementById('modal_sip_password').value = u.sip_password || '';
    if (document.getElementById('modal_cid_internal')) document.getElementById('modal_cid_internal').value = u.cid_internal || '';
    if (document.getElementById('modal_cid_external')) document.getElementById('modal_cid_external').value = u.cid_external || '';
    if (document.getElementById('modal_pickup_group')) document.getElementById('modal_pickup_group').value = u.pickup_group || '';
    
    // Parse allowed_phone_mode into checkboxes
    let modes = ['web', 'mobil', 'sip', 'video'];
    const rawMode = (u.allowed_phone_mode || 'both').trim();
    if (rawMode === 'both') {
        modes = ['web', 'mobil', 'sip', 'video'];
    } else if (rawMode === 'webrtc_only') {
        modes = ['web', 'mobil', 'video'];
    } else if (rawMode === 'sip_only') {
        modes = ['sip'];
    } else {
        modes = rawMode.split(',').map(s => s.trim());
    }
    const modeWebEl = document.getElementById('modal_mode_web');
    if (modeWebEl) modeWebEl.checked = modes.includes('web');
    const modeMobEl = document.getElementById('modal_mode_mobil');
    if (modeMobEl) modeMobEl.checked = modes.includes('mobil');
    const modeSipEl = document.getElementById('modal_mode_sip');
    if (modeSipEl) modeSipEl.checked = modes.includes('sip');
    const modeVidEl = document.getElementById('modal_mode_video');
    if (modeVidEl) modeVidEl.checked = modes.includes('video');

    document.getElementById('modal_listen_recordings').checked = parseInt(u.can_listen_recordings) === 1;
    document.getElementById('modal_view_all_cdrs').checked = parseInt(u.can_view_all_cdrs) === 1;
    if (document.getElementById('modal_view_queue_monitor')) document.getElementById('modal_view_queue_monitor').checked = parseInt(u.can_view_queue_monitor) === 1;
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = (parseInt(u.is_active) === 1);

    const tabs = document.getElementById('userModalTabs');
    if (tabs) tabs.hidden = false;
    const sendUserBtn = document.getElementById('adminQrSendUserBtn');
    if (sendUserBtn) {
        const hasEmail = Boolean((u.email || '').trim());
        sendUserBtn.disabled = !hasEmail;
        sendUserBtn.title = hasEmail ? '' : __('js.users.qr_user_no_email');
    }
    const mailSt = document.getElementById('adminQrMailStatus');
    if (mailSt) { mailSt.hidden = true; mailSt.textContent = ''; }
    const wrap = document.getElementById('adminQrWrapper');
    if (wrap) { wrap.hidden = true; wrap.innerHTML = ''; }
    switchUserModalTab('settings');

    const modal = document.getElementById('userModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

var _adminQrTimer = window._adminQrTimer || null;
if (typeof window.registerSpaCleanup === 'function') {
    window.registerSpaCleanup(() => {
        if (_adminQrTimer) { clearInterval(_adminQrTimer); _adminQrTimer = null; }
    });
}

function switchUserModalTab(tab) {
    const settingsPane = document.getElementById('userModalPaneSettings');
    const qrPane = document.getElementById('userModalPaneQr');
    if (settingsPane) settingsPane.hidden = (tab !== 'settings');
    if (qrPane) qrPane.hidden = (tab !== 'qr');
    document.querySelectorAll('#userModalTabs .tab-btn').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.userTab === tab);
    });
    if (tab === 'qr') {
        loadAdminUserQr();
    } else if (_adminQrTimer) {
        clearInterval(_adminQrTimer);
        _adminQrTimer = null;
    }
}

function _adminCsrfToken() {
    const inp = document.querySelector('#userModalPaneSettings input[name="csrf_token"]');
    return inp ? inp.value : (window.CSRF_TOKEN || '');
}

function loadAdminUserQr() {
    const userId = parseInt(document.getElementById('modal_user_id')?.value || '0', 10);
    if (userId <= 0) return;
    const loading = document.getElementById('adminQrLoading');
    const wrapper = document.getElementById('adminQrWrapper');
    const countdown = document.getElementById('adminQrCountdown');
    if (loading) loading.hidden = false;
    if (wrapper) { wrapper.hidden = true; wrapper.innerHTML = ''; }
    if (_adminQrTimer) { clearInterval(_adminQrTimer); _adminQrTimer = null; }

    const body = new URLSearchParams({ action: 'generate', user_id: String(userId), csrf_token: _adminCsrfToken() });
    fetch('/api/qr_code.php', { method: 'POST', body })
        .then(r => r.json())
        .then(data => {
            if (loading) loading.hidden = true;
            const safeUri = (data && data.qr_data_uri && typeof window.safeDataImageUrl === 'function')
                ? window.safeDataImageUrl(data.qr_data_uri)
                : '';
            if (!data.success || !safeUri) {
                const st = document.getElementById('adminQrMailStatus');
                if (st) {
                    st.hidden = false;
                    st.className = 'u-mt-12 u-fs-13 u-danger';
                    st.textContent = data.error || __('js.users.qr_generate_failed');
                }
                return;
            }
            if (wrapper) {
                const img = document.createElement('img');
                img.src = safeUri;
                img.alt = 'QR';
                img.className = 'u-w-100 u-d-block';
                wrapper.replaceChildren(img);
                wrapper.hidden = false;
            }
            let left = parseInt(data.expires_in || 600, 10);
            const renderTick = () => {
                if (!countdown) return;
                const m = String(Math.floor(left / 60)).padStart(2, '0');
                const s = String(left % 60).padStart(2, '0');
                countdown.textContent = m + ':' + s;
            };
            renderTick();
            _adminQrTimer = setInterval(() => {
                left = Math.max(0, left - 1);
                renderTick();
                if (left === 0) { clearInterval(_adminQrTimer); _adminQrTimer = null; }
            }, 1000);
        })
        .catch(() => {
            if (loading) loading.hidden = true;
        });
}

function emailAdminUserQr(recipient) {
    const userId = parseInt(document.getElementById('modal_user_id')?.value || '0', 10);
    const st = document.getElementById('adminQrMailStatus');
    const btn = document.getElementById(recipient === 'admin' ? 'adminQrSendAdminBtn' : 'adminQrSendUserBtn');
    if (userId <= 0) return;
    if (btn) btn.disabled = true;
    if (st) { st.hidden = true; st.textContent = ''; }

    const body = new URLSearchParams({ action: 'email_qr', user_id: String(userId), recipient, csrf_token: _adminCsrfToken() });
    fetch('/api/qr_code.php', { method: 'POST', body })
        .then(r => r.json())
        .then(data => {
            if (st) {
                st.hidden = false;
                st.className = data.success ? 'u-mt-12 u-fs-13 u-success u-fw-600' : 'u-mt-12 u-fs-13 u-danger';
                st.textContent = data.success ? (data.message || '') : (data.error || __('js.users.qr_mail_failed'));
            }
        })
        .catch(() => {
            if (st) {
                st.hidden = false;
                st.className = 'u-mt-12 u-fs-13 u-danger';
                st.textContent = __('js.users.qr_mail_failed');
            }
        })
        .finally(() => {
            if (btn) btn.disabled = false;
        });
}

function closeUserModal() {
    if (_adminQrTimer) { clearInterval(_adminQrTimer); _adminQrTimer = null; }
    UIHelper.closeOverlayModal('userModal');
}

function openResetUserModal(userId, username) {
    document.getElementById('reset_user_id').value = userId;
    document.getElementById('reset_username_label').innerText = username;
    if (document.getElementById('reset_new_password')) document.getElementById('reset_new_password').value = '';
    if (document.getElementById('reset_new_sip_password')) document.getElementById('reset_new_sip_password').value = '';

    const modal = document.getElementById('resetPasswordModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeResetUserModal() {
    UIHelper.closeOverlayModal('resetPasswordModal');
}

function openRolesModal() {
    const modal = document.getElementById('rolesModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeRolesModal() {
    UIHelper.closeOverlayModal('rolesModal');
}

function editSystemRole(role) {
    if (!role) return;
    document.getElementById('role_modal_id').value = role.id;
    document.getElementById('role_modal_key').value = role.role_key || '';
    document.getElementById('role_modal_key').readOnly = true;
    document.getElementById('role_modal_name').value = role.role_name || '';
    document.getElementById('role_modal_desc').value = role.description || '';
}

function resetRoleForm() {
    document.getElementById('role_modal_id').value = '0';
    document.getElementById('role_modal_key').value = '';
    document.getElementById('role_modal_key').readOnly = false;
    document.getElementById('role_modal_name').value = '';
    document.getElementById('role_modal_desc').value = '';
}

/**
 * Bulk User Selection & Action Functions
 */
function toggleSelectAllUsers(master) {
    const checkboxes = document.querySelectorAll('.user-select-cb');
    checkboxes.forEach(cb => {
        const tr = cb.closest('tr');
        if (!master.checked || !tr || tr.style.display !== 'none') {
            cb.checked = master.checked;
        }
    });
    updateBulkActionState();
}

function updateBulkActionState() {
    const checkboxes = document.querySelectorAll('.user-select-cb:checked');
    const count = checkboxes.length;
    const bar = document.getElementById('bulkActionBar');
    const countSpan = document.getElementById('bulkSelectedCount');
    const input = document.getElementById('bulkSelectedUsersInput');

    if (countSpan) countSpan.textContent = count;

    if (count > 0) {
        if (bar) bar.style.display = 'flex';
        const ids = Array.from(checkboxes).map(cb => cb.value);
        if (input) input.value = ids.join(',');
    } else {
        if (bar) bar.style.display = 'none';
        if (input) input.value = '';
    }

    const master = document.getElementById('selectAllUsers');
    const visibleCbs = Array.from(document.querySelectorAll('.user-select-cb')).filter(cb => {
        const tr = cb.closest('tr');
        return !tr || tr.style.display !== 'none';
    });
    if (master && visibleCbs.length > 0) {
        master.checked = visibleCbs.every(cb => cb.checked);
    } else if (master) {
        master.checked = false;
    }
}

function confirmBulkSendMail() {
    const checkboxes = document.querySelectorAll('.user-select-cb:checked');
    if (checkboxes.length === 0) {
        alert(__('js.users.select_one'));
        return false;
    }
    return confirm(__('js.users.invite_confirm', checkboxes.length));
}


// Bulk user import from CSV modal
function openUserImportModal() {
    const modal = document.getElementById('userImportModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeUserImportModal() {
    UIHelper.closeOverlayModal('userImportModal');
}
