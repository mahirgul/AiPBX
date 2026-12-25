/**
 * IVR Management Client Module
 */
function toggleDirectDialTimeout() {
    const cb = document.getElementById('modal_allow_direct_dial');
    const dtInput = document.getElementById('modal_digit_timeout');
    if (cb && dtInput) {
        dtInput.disabled = !cb.checked;
        dtInput.classList.toggle('u-opacity-0-5', dtInput.disabled);
    }
}

function openCreateIvrModal() {
    document.getElementById('ivrModalTitle').innerHTML = '<i class="fas fa-microphone-alt u-primary"></i> ' + __('js.ivr.new_title') + '';
    document.getElementById('modal_ivr_id').value = '0';
    document.getElementById('modal_title').value = '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = '';

    document.getElementById('modal_prompt_file').value = 'custom/welcome';
    document.getElementById('modal_timeout_seconds').value = '10';
    document.getElementById('modal_max_failures').value = '3';
    document.getElementById('modal_timeout_repeat').checked = false;
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = true;
    const directCb = document.getElementById('modal_allow_direct_dial');
    if (directCb) directCb.checked = true;
    const digitTimeout = document.getElementById('modal_digit_timeout');
    if (digitTimeout) digitTimeout.value = '3';
    toggleDirectDialTimeout();
    const langSel = document.getElementById('modal_language');
    if (langSel) langSel.value = '';

    setDestinationSelection('modal_timeout_dest_type', 'modal_timeout_dest_id', 'queue');
    setDestinationSelection('modal_invalid_dest_type', 'modal_invalid_dest_id', 'hangup');

    UIHelper.openOverlayModal('ivrModal');
}

function openEditIvrModal(ivr) {
    if (!ivr) return;

    document.getElementById('ivrModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(__('js.ivr.edit_title')) + Number(ivr.id);
    document.getElementById('modal_ivr_id').value = ivr.id;
    document.getElementById('modal_title').value = ivr.title || '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = (ivr.internal_number || '');

    document.getElementById('modal_prompt_file').value = ivr.prompt_file || 'custom/welcome';
    document.getElementById('modal_timeout_seconds').value = ivr.timeout_seconds || '10';
    document.getElementById('modal_max_failures').value = ivr.max_failures || '3';
    document.getElementById('modal_timeout_repeat').checked = parseInt(ivr.timeout_repeat || 0) === 1;
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = (parseInt(ivr.is_active) === 1);
    const directCb = document.getElementById('modal_allow_direct_dial');
    if (directCb) directCb.checked = (parseInt(ivr.allow_direct_dial) === 1);
    const digitTimeout = document.getElementById('modal_digit_timeout');
    if (digitTimeout) digitTimeout.value = ivr.digit_timeout || '3';
    toggleDirectDialTimeout();
    const langSel = document.getElementById('modal_language');
    if (langSel) langSel.value = ivr.language || '';

    setDestinationSelection('modal_timeout_dest_type', 'modal_timeout_dest_id', ivr.timeout_dest_type || 'queue', ivr.timeout_dest_id);
    setDestinationSelection('modal_invalid_dest_type', 'modal_invalid_dest_id', ivr.invalid_dest_type || 'hangup', ivr.invalid_dest_id);

    UIHelper.openOverlayModal('ivrModal');
}

function closeIvrModal() {
    UIHelper.closeOverlayModal('ivrModal');
}

function openIvrEntriesModal(ivrId, title) {
    document.getElementById('entries_ivr_id').value = ivrId;
    document.getElementById('entries_title_label').innerText = title;

    // Current key list: of the hidden blocks printed on the server for every
    // IVR, show only the relevant one. The modal used to be ONLY an add form;
    // you could not see which keys were taken and there was no way to delete a
    // mapping (the delete_ivr_entry backend was written but never called from
    // the interface).
    document.querySelectorAll('.ivr-entries-list').forEach(function (el) {
        el.style.display = 'none';
    });
    const list = document.getElementById('entries_list_' + ivrId);
    if (list) { list.style.display = 'block'; }

    // Warn up front that a taken key will be overwritten — the save silently
    // overwrote it with INSERT ... ON DUPLICATE KEY UPDATE.
    const digitSel = document.querySelector('#ivrEntriesModal select[name="digit"]');
    const warn = document.getElementById('entry_overwrite_warning');
    if (digitSel && warn) {
        const used = (list && list.dataset.digits ? list.dataset.digits.split(',') : []).filter(Boolean);
        const syncVisibility = function () {
            warn.style.display = used.indexOf(digitSel.value) !== -1 ? 'block' : 'none';
        };
        digitSel.onchange = syncVisibility;
        syncVisibility();
    }

    bindDestinationSelector('modal_entry_dest_type', 'modal_entry_dest_id');
    loadDestinationOptions('modal_entry_dest_type', 'modal_entry_dest_id', '');

    UIHelper.openOverlayModal('ivrEntriesModal');
}

function closeIvrEntriesModal() {
    UIHelper.closeOverlayModal('ivrEntriesModal');
}

/* Call flow diagram (#16): the trees are printed on the server; show one. */
function openIvrFlowModal(ivrId, title) {
    document.getElementById('flow_title_label').innerText = title;
    document.querySelectorAll('.ivr-flow-wrap').forEach(function (el) {
        el.style.display = 'none';
    });
    const wrap = document.getElementById('flow_' + ivrId);
    if (wrap) { wrap.style.display = 'block'; }

    const editBtn = document.getElementById('flow_edit_keys_btn');
    if (editBtn) {
        editBtn.onclick = function () {
            closeIvrFlowModal();
            openIvrEntriesModal(ivrId, title);
        };
    }

    UIHelper.openOverlayModal('ivrFlowModal');
}

function closeIvrFlowModal() {
    UIHelper.closeOverlayModal('ivrFlowModal');
}
