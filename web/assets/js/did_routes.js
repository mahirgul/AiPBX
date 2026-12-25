/**
 * DID Inbound Routes Client Module
 */
function openCreateDidModal() {
    document.getElementById('didModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.did.new_title') + '';
    document.getElementById('modal_route_id').value = '0';
    document.getElementById('modal_did_number').value = '';
    document.getElementById('modal_title').value = '';
    setDestinationSelection('modal_dest_type', 'modal_dest_id', 'time_condition');
    const recCb = document.getElementById('modal_record_call');
    if (recCb) recCb.checked = false;
    fillDidFax({});
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = true;
    const langSel = document.getElementById('modal_language');
    if (langSel) langSel.value = '';

    UIHelper.openOverlayModal('didModal');
}

function openEditDidModal(route) {
    if (!route) return;

    document.getElementById('didModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(__('js.did.edit_title')) + Number(route.id);
    document.getElementById('modal_route_id').value = route.id;
    document.getElementById('modal_did_number').value = route.did_number || '';
    document.getElementById('modal_title').value = route.title || '';
    setDestinationSelection('modal_dest_type', 'modal_dest_id', route.dest_type || 'time_condition', route.dest_id);
    const recCb = document.getElementById('modal_record_call');
    if (recCb) recCb.checked = (parseInt(route.record_call) === 1);
    fillDidFax(route);
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = (parseInt(route.is_active) === 1);
    const langSel = document.getElementById('modal_language');
    if (langSel) langSel.value = route.language || '';

    UIHelper.openOverlayModal('didModal');
}

function fillDidFax(route) {
    document.getElementById('modal_fax_detect').checked = parseInt(route.fax_detect) === 1;
    document.getElementById('modal_fax_seconds').value = route.fax_detect_seconds || 10;
    document.getElementById('modal_fax_target').value = route.fax_target || '';
    didFaxDetectChanged();
}

// A route whose destination is the fax has nothing to tell apart.
function didFaxDetectChanged() {
    const isFax = document.getElementById('modal_dest_type').value === 'fax';
    document.getElementById('fax_detect_group').style.display = isFax ? 'none' : '';
    document.getElementById('fax_detect_fields').style.display = document.getElementById('modal_fax_detect').checked ? '' : 'none';
}

(function () {
    const el = document.getElementById('modal_dest_type');
    if (el && !el.dataset.didFaxBound) {
        el.dataset.didFaxBound = '1';
        el.addEventListener('change', didFaxDetectChanged);
    }
})();

function closeDidModal() {
    UIHelper.closeOverlayModal('didModal');
}
