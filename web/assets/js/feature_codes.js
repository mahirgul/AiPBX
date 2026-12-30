/**
 * Feature code management client script
 */
function openEditFeatureCodeModal(item) {
    if (!item) return;

    const title = document.getElementById('featureCodeModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-edit u-primary"></i> ' + __('js.fc.edit_title') + '' + escapeHtml(item.display_title || item.title || '');

    document.getElementById('modal_feature_id').value = item.id || '';
    document.getElementById('modal_title').value = item.title || '';
    document.getElementById('modal_code').value = item.code || '';
    if (window.UIHelper && typeof UIHelper.setCheckPickerValues === 'function') {
        UIHelper.setCheckPickerValues('modal_allowed_roles', item.allowed_roles || '');
    } else {
        const el = document.getElementById('modal_allowed_roles');
        if (el) el.value = item.allowed_roles || '';
    }
    document.getElementById('modal_is_active').checked = String(item.is_active) === '1';

    const modal = document.getElementById('featureCodeModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeFeatureCodeModal() {
    UIHelper.closeOverlayModal('featureCodeModal');
}
