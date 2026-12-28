/**
 * Extension (subscriber) management client script
 */

function showExtensionModal() {
    const modal = document.getElementById('extensionModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeExtensionModal() {
    UIHelper.closeOverlayModal('extensionModal');
}

function openExtensionImportModal() {
    const modal = document.getElementById('extensionImportModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeExtensionImportModal() {
    UIHelper.closeOverlayModal('extensionImportModal');
}

function switchExtensionTab(tabKey, btn) {
    const panes = document.querySelectorAll('.ext-tab-pane');
    panes.forEach(pane => {
        pane.style.display = 'none';
        pane.classList.remove('active');
    });

    const target = document.getElementById('ext_tab_' + tabKey);
    if (target) {
        target.style.display = 'block';
        target.classList.add('active');
    }

    const buttons = document.querySelectorAll('.ext-tab-btn, .extension-tab-btn');
    buttons.forEach(b => {
        b.classList.remove('active');
    });
    if (btn) {
        btn.classList.add('active');
    }
}

function toggleExtensionTypeFields() {
    const typeEl = document.getElementById('modal_extension_type');
    const authGroup = document.getElementById('sip_auth_digest_group');
    const authEl = document.getElementById('modal_sip_auth_digest');
    const pwGroup = document.getElementById('sip_password_group');
    const pwEl = document.getElementById('modal_sip_password');
    if (!typeEl || !pwGroup || !pwEl) return;

    const isFax = typeEl.value === 'fax';
    if (authGroup) authGroup.style.display = isFax ? 'none' : '';
    const paiGroup = document.getElementById('sip_send_pai_group');
    if (paiGroup) paiGroup.style.display = isFax ? 'none' : '';
    const sipOptions = document.getElementById('sip_options_group');
    if (sipOptions) sipOptions.style.display = isFax ? 'none' : '';

    const vmGroup = document.getElementById('voicemail_settings_group');
    if (vmGroup) vmGroup.style.display = isFax ? 'none' : '';

    if (isFax) {
        pwGroup.style.display = 'none';
        pwEl.required = false;
    } else {
        const isAuthOff = authEl && authEl.value === '0';
        pwGroup.style.display = '';
        pwEl.required = !isAuthOff;
    }
}

function toggleAuthDigestFields() {
    toggleExtensionTypeFields();
}

function fillSipOptions(stored) {
    document.querySelectorAll('.sip-option').forEach((field) => {
        field.value = stored[field.name] || '';
    });
}

function openCreateExtensionModal() {
    fillSipOptions({});
    const title = document.getElementById('extensionModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.ext.new_title') + '';

    const firstTabBtn = document.querySelector('.ext-tab-btn[data-tab="basic"], .extension-tab-btn[data-tab="basic"]');
    if (firstTabBtn) switchExtensionTab('basic', firstTabBtn);

    document.getElementById('modal_user_id').value = '';
    document.getElementById('modal_full_name').value = '';
    const extEl = document.getElementById('modal_extension');
    extEl.value = extEl.dataset.suggest || '';
    document.getElementById('modal_extension_type').value = 'sip';
    const authEl = document.getElementById('modal_sip_auth_digest');
    if (authEl) authEl.value = '1';
    const paiEl = document.getElementById('modal_sip_send_pai');
    if (paiEl) paiEl.checked = true;
    const obEl = document.getElementById('modal_outbound_group');
    if (obEl) obEl.value = '1';
    document.getElementById('modal_cid_internal').value = '';
    document.getElementById('modal_cid_external').value = '';
    const actEl = document.getElementById('modal_is_active');
    if (actEl) actEl.checked = true;
    const devEl = document.getElementById('modal_is_device');
    if (devEl) devEl.checked = false;

    const dndEl = document.getElementById('modal_dnd_enabled');
    if (dndEl) dndEl.checked = false;
    const cfAlways = document.getElementById('modal_call_forward_number');
    if (cfAlways) cfAlways.value = '';
    const cfBusy = document.getElementById('modal_cf_busy_number');
    if (cfBusy) cfBusy.value = '';
    const cfNoans = document.getElementById('modal_cf_noanswer_number');
    if (cfNoans) cfNoans.value = '';
    const cfTimeout = document.getElementById('modal_cf_noanswer_timeout');
    if (cfTimeout) cfTimeout.value = '20';
    extSetFollowMe({});
    const pickupEl = document.getElementById('modal_pickup_group');
    if (pickupEl) pickupEl.value = '';
    const pbxLangEl = document.getElementById('modal_pbx_language');
    if (pbxLangEl) pbxLangEl.value = '';
    const recPolicyEl = document.getElementById('modal_record_policy');
    if (recPolicyEl) recPolicyEl.value = '';

    const permEl = document.getElementById('modal_permission_group_id');
    if (permEl) permEl.value = '1';
    const bsgEl = document.getElementById('modal_boss_secretary_group_id');
    if (bsgEl) bsgEl.value = '';

    const vmEn = document.getElementById('modal_voicemail_enabled');
    if (vmEn) vmEn.checked = true;
    const vmNotify = document.getElementById('modal_voicemail_email_notify');
    if (vmNotify) vmNotify.checked = true;
    const vmAttach = document.getElementById('modal_voicemail_attach_audio');
    if (vmAttach) vmAttach.checked = true;
    const vmPin = document.getElementById('modal_voicemail_pin');
    if (vmPin) vmPin.value = '';
    const vmEmail = document.getElementById('modal_voicemail_email');
    if (vmEmail) vmEmail.value = '';
    const vmNa = document.getElementById('modal_vm_on_noanswer');
    if (vmNa) vmNa.checked = false;
    const vmBusy = document.getElementById('modal_vm_on_busy');
    if (vmBusy) vmBusy.checked = false;
    const vmUnavail = document.getElementById('modal_vm_on_unavail');
    if (vmUnavail) vmUnavail.checked = false;
    const vmAlways = document.getElementById('modal_vm_always');
    if (vmAlways) vmAlways.checked = false;

    const pwEl = document.getElementById('modal_sip_password');
    pwEl.value = generateSipPassword();
    pwEl.type = 'text';

    toggleExtensionTypeFields();
    showExtensionModal();
}

function openEditExtensionModal(item) {
    if (!item) return;

    const title = document.getElementById('extensionModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-edit u-primary"></i> ' + __('js.ext.edit_title') + '' + escapeHtml(item.extension || '');

    const firstTabBtn = document.querySelector('.ext-tab-btn[data-tab="basic"], .extension-tab-btn[data-tab="basic"]');
    if (firstTabBtn) switchExtensionTab('basic', firstTabBtn);

    document.getElementById('modal_user_id').value = item.id || '';
    document.getElementById('modal_full_name').value = item.full_name || '';
    document.getElementById('modal_extension').value = item.extension || '';
    document.getElementById('modal_extension_type').value = item.extension_type === 'fax' ? 'fax' : 'sip';
    const authEl = document.getElementById('modal_sip_auth_digest');
    if (authEl) {
        authEl.value = (item.sip_auth_digest !== undefined && parseInt(item.sip_auth_digest, 10) === 0) ? '0' : '1';
    }
    const paiEl = document.getElementById('modal_sip_send_pai');
    if (paiEl) paiEl.checked = !(item.sip_send_pai !== undefined && parseInt(item.sip_send_pai, 10) === 0);
    fillSipOptions(item.sip_options || {});
    const obEl = document.getElementById('modal_outbound_group');
    if (obEl) obEl.value = item.outbound_group || 1;
    document.getElementById('modal_cid_internal').value = item.cid_internal || '';
    document.getElementById('modal_cid_external').value = item.cid_external || '';
    const actEl = document.getElementById('modal_is_active');
    if (actEl) actEl.checked = (item.is_active == 1);
    const devEl = document.getElementById('modal_is_device');
    if (devEl) devEl.checked = (item.is_device == 1);

    const dndEl = document.getElementById('modal_dnd_enabled');
    if (dndEl) dndEl.checked = (item.dnd_enabled == 1);
    const cfAlways = document.getElementById('modal_call_forward_number');
    if (cfAlways) cfAlways.value = item.call_forward_number || '';
    const cfBusy = document.getElementById('modal_cf_busy_number');
    if (cfBusy) cfBusy.value = item.cf_busy_number || '';
    const cfNoans = document.getElementById('modal_cf_noanswer_number');
    if (cfNoans) cfNoans.value = item.cf_noanswer_number || '';
    const cfTimeout = document.getElementById('modal_cf_noanswer_timeout');
    if (cfTimeout) cfTimeout.value = item.cf_noanswer_timeout || '20';
    extSetFollowMe(item);
    const pickupEl = document.getElementById('modal_pickup_group');
    if (pickupEl) pickupEl.value = item.pickup_group || '';
    const pbxLangEl = document.getElementById('modal_pbx_language');
    if (pbxLangEl) pbxLangEl.value = item.pbx_language || '';
    const recPolicyEl = document.getElementById('modal_record_policy');
    if (recPolicyEl) recPolicyEl.value = item.record_policy || '';

    const permEl = document.getElementById('modal_permission_group_id');
    if (permEl) permEl.value = item.permission_group_id || '1';
    const bsgEl = document.getElementById('modal_boss_secretary_group_id');
    if (bsgEl) bsgEl.value = item.boss_secretary_group_id || '';

    const vmEn = document.getElementById('modal_voicemail_enabled');
    if (vmEn) vmEn.checked = (item.voicemail_enabled == 1 || item.voicemail_enabled === undefined);
    const vmNotify = document.getElementById('modal_voicemail_email_notify');
    if (vmNotify) vmNotify.checked = (item.voicemail_email_notify === undefined || item.voicemail_email_notify == 1);
    const vmAttach = document.getElementById('modal_voicemail_attach_audio');
    if (vmAttach) vmAttach.checked = (item.voicemail_attach_audio === undefined || item.voicemail_attach_audio == 1);
    const vmPin = document.getElementById('modal_voicemail_pin');
    if (vmPin) vmPin.value = item.voicemail_pin || '';
    const vmEmail = document.getElementById('modal_voicemail_email');
    if (vmEmail) vmEmail.value = item.voicemail_email || '';
    const vmNa = document.getElementById('modal_vm_on_noanswer');
    if (vmNa) vmNa.checked = (item.vm_on_noanswer == 1);
    const vmBusy = document.getElementById('modal_vm_on_busy');
    if (vmBusy) vmBusy.checked = (item.vm_on_busy == 1);
    const vmUnavail = document.getElementById('modal_vm_on_unavail');
    if (vmUnavail) vmUnavail.checked = (item.vm_on_unavail == 1);
    const vmAlways = document.getElementById('modal_vm_always');
    if (vmAlways) vmAlways.checked = (item.vm_always == 1);

    const pwEl = document.getElementById('modal_sip_password');
    pwEl.value = item.sip_password || '';
    pwEl.type = 'password';

    toggleExtensionTypeFields();
    showExtensionModal();
}

// generateSipPassword() is now a shared helper in ui_helper.js
// (loaded on every page; system_users.php and extensions.php both use it).

function toggleSipPasswordField() {
    const el = document.getElementById('modal_sip_password');
    if (el) el.type = (el.type === 'password') ? 'text' : 'password';
}

/** Puts the row's SIP password on the clipboard without showing it. */
function copyRowPassword(btn) {
    const code = btn.parentElement ? btn.parentElement.querySelector('code') : null;
    if (code && code.dataset.pw) UIHelper.copyToClipboard(code.dataset.pw, __('js.my_phone.sip_copied'));
}

function toggleRowPassword(btn) {
    const code = btn.parentElement ? btn.parentElement.querySelector('code') : null;
    if (!code) return;

    if (code.dataset.revealed === '1') {
        code.textContent = '••••••';
        code.dataset.revealed = '0';
        btn.innerHTML = '<i class="fas fa-eye"></i>';
    } else {
        code.textContent = code.dataset.pw || '';
        code.dataset.revealed = '1';
        btn.innerHTML = '<i class="fas fa-eye-slash"></i>';
    }
}


/** Extension modal: the Follow Me fields of a user ({} for a new one). */
function extSetFollowMe(item) {
    const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
    set('modal_followme_numbers', (item.followme_numbers || '').split(',').filter(Boolean).join(', '));
    set('modal_followme_mode', item.followme_mode === 'parallel' ? 'parallel' : 'sequential');
    set('modal_followme_ring_time', item.followme_ring_time || 20);
    const c = document.getElementById('modal_followme_confirm');
    if (c) c.checked = item.followme_confirm === undefined || parseInt(item.followme_confirm) === 1;
}

// Refresh live PJSIP status badges after load (resolves full-page reload race for
// the user's own web phone in issue #198) and keep statuses live while visible.
(() => {
    if (window._extStatusHooks) {
        if (typeof window._initExtStatusPolling === 'function') window._initExtStatusPolling();
        return;
    }
    window._extStatusHooks = true;

    const POLL_MS = 10000;
    let pollTimer = null;
    let initTimer = null;
    let regTimer = null;

    const badges = () => document.querySelectorAll('[data-ext-status]');

    async function refreshStatuses() {
        const nodes = badges();
        if (!nodes.length || document.hidden) return;
        try {
            const res = await fetch('/api/extensions_status.php', { cache: 'no-store', credentials: 'same-origin' });
            if (!res.ok) return;
            const json = await res.json();
            if (!json.success || !json.statuses) return;
            nodes.forEach((el) => {
                const info = json.statuses[el.getAttribute('data-ext-status') || ''];
                if (!info) return;
                el.className = 'badge ' + info.badge;
                el.textContent = info.label;
            });
        } catch (_) {}
    }

    function stopTimers() {
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        if (initTimer) { clearTimeout(initTimer); initTimer = null; }
        if (regTimer) { clearTimeout(regTimer); regTimer = null; }
    }

    function initExtStatusPolling() {
        stopTimers();
        if (!badges().length) return;
        if (typeof window.registerSpaCleanup === 'function') {
            window.registerSpaCleanup(stopTimers);
        }
        initTimer = setTimeout(refreshStatuses, 1500);
        pollTimer = setInterval(refreshStatuses, POLL_MS);
    }
    window._initExtStatusPolling = initExtStatusPolling;

    document.addEventListener('spa:pageLoaded', initExtStatusPolling);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && badges().length) refreshStatuses();
    });
    document.addEventListener('phone:registered', () => {
        if (!badges().length) return;
        if (regTimer) clearTimeout(regTimer);
        regTimer = setTimeout(refreshStatuses, 600);
    });
    initExtStatusPolling();
})();
