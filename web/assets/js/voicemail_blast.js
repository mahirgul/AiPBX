/* Page script of templates/views/voicemail_blast/index.php */

function setVmBlastMembersSelection(members) {
    var selected = {};
    if (Array.isArray(members)) {
        members.forEach(function (ext) {
            selected[String(ext)] = true;
        });
    }
    document.querySelectorAll('.js-vmblast-member').forEach(function (cb) {
        cb.checked = !!selected[String(cb.value)];
    });
}

function toggleAllVmBlastMembers(checked) {
    document.querySelectorAll('.js-vmblast-member').forEach(function (cb) {
        cb.checked = !!checked;
    });
}

function openCreateVmBlastModal() {
    document.getElementById('vmblastModalTitle').innerHTML =
        '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.vmblast.new_title');
    document.getElementById('modal_vmb_id').value = '0';
    document.getElementById('modal_vmb_internal').value = '';
    document.getElementById('modal_vmb_name').value = '';
    document.getElementById('modal_vmb_announcement').value = '0';
    document.getElementById('modal_vmb_skip').checked = false;
    document.getElementById('modal_vmb_active').checked = true;
    setVmBlastMembersSelection([]);
    UIHelper.openOverlayModal('vmblastModal');
}

function openEditVmBlastModal(g) {
    document.getElementById('vmblastModalTitle').innerHTML =
        '<i class="fas fa-edit u-primary"></i> ' + __('js.vmblast.edit_title') + escapeHtml(g.name || '');
    document.getElementById('modal_vmb_id').value = g.id || '0';
    document.getElementById('modal_vmb_internal').value = g.internal_number || '';
    document.getElementById('modal_vmb_name').value = g.name || '';
    document.getElementById('modal_vmb_announcement').value = g.announcement_id || '0';
    document.getElementById('modal_vmb_skip').checked = (g.skip_instructions == 1);
    document.getElementById('modal_vmb_active').checked = (g.is_active == 1);

    var members = [];
    if (Array.isArray(g.members)) {
        members = g.members;
    } else if (typeof g.members_json === 'string' && g.members_json !== '') {
        try {
            members = JSON.parse(g.members_json) || [];
        } catch (e) {
            members = [];
        }
    }
    setVmBlastMembersSelection(members);
    UIHelper.openOverlayModal('vmblastModal');
}
