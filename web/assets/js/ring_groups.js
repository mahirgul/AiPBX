/* Page script of templates/views/ring_groups/index.php */

function openCreateRgModal() {
    document.getElementById('rgModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.rg.new_title') + '';
    document.getElementById('modal_rg_id').value = '0';
    document.getElementById('modal_rg_number').value = '';
    document.getElementById('modal_rg_name').value = '';
    document.getElementById('modal_rg_numbers').value = '';
    document.getElementById('modal_rg_strategy').value = 'ringall';
    document.getElementById('modal_rg_member_filter').value = 'all';
    document.getElementById('modal_rg_timeout').value = '30';
    document.getElementById('modal_rg_cid_prefix').value = '';
    document.getElementById('modal_rg_record').checked = true;
    document.getElementById('modal_rg_active').checked = true;

    setDestinationSelection('modal_rg_dest_type', 'modal_rg_dest_id', 'hangup', 'busy');
    UIHelper.openOverlayModal('rgModal');
}

function openEditRgModal(rg) {
    document.getElementById('rgModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + __('js.rg.edit_title') + '' + escapeHtml(rg.name || '');
    document.getElementById('modal_rg_id').value = rg.id || '0';
    document.getElementById('modal_rg_number').value = rg.group_number || '';
    document.getElementById('modal_rg_name').value = rg.name || '';
    document.getElementById('modal_rg_numbers').value = rg.numbers_list || '';
    document.getElementById('modal_rg_strategy').value = rg.ring_strategy || 'ringall';
    document.getElementById('modal_rg_member_filter').value = rg.member_filter || 'all';
    document.getElementById('modal_rg_timeout').value = rg.ring_timeout || 30;
    document.getElementById('modal_rg_cid_prefix').value = rg.cid_prefix || '';
    document.getElementById('modal_rg_record').checked = (rg.record_call == 1);
    document.getElementById('modal_rg_active').checked = (rg.is_active == 1);

    setDestinationSelection('modal_rg_dest_type', 'modal_rg_dest_id', rg.fallback_dest_type || 'hangup', rg.fallback_dest_id || 'busy');
    UIHelper.openOverlayModal('rgModal');
}
