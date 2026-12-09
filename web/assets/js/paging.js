/* Page script of templates/views/paging/index.php */

function setPagingMembersSelection(members) {
    var selected = {};
    if (Array.isArray(members)) {
        members.forEach(function (ext) {
            selected[String(ext)] = true;
        });
    }
    document.querySelectorAll('.js-paging-member').forEach(function (cb) {
        cb.checked = !!selected[String(cb.value)];
    });
}

function toggleAllPagingMembers(checked) {
    document.querySelectorAll('.js-paging-member').forEach(function (cb) {
        cb.checked = !!checked;
    });
}

function openCreatePagingModal() {
    document.getElementById('pagingModalTitle').innerHTML =
        '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.paging.new_title');
    document.getElementById('modal_pg_id').value = '0';
    document.getElementById('modal_pg_internal').value = '';
    document.getElementById('modal_pg_name').value = '';
    document.getElementById('modal_pg_timeout').value = '30';
    document.getElementById('modal_pg_duplex').checked = false;
    document.getElementById('modal_pg_skip_busy').checked = true;
    document.getElementById('modal_pg_auto_answer').checked = true;
    document.getElementById('modal_pg_beep').checked = true;
    document.getElementById('modal_pg_active').checked = true;
    setPagingMembersSelection([]);
    UIHelper.openOverlayModal('pagingModal');
}

function openEditPagingModal(pg) {
    document.getElementById('pagingModalTitle').innerHTML =
        '<i class="fas fa-edit u-primary"></i> ' + __('js.paging.edit_title') + escapeHtml(pg.name || '');
    document.getElementById('modal_pg_id').value = pg.id || '0';
    document.getElementById('modal_pg_internal').value = pg.internal_number || '';
    document.getElementById('modal_pg_name').value = pg.name || '';
    document.getElementById('modal_pg_timeout').value = pg.timeout_sec || 30;
    document.getElementById('modal_pg_duplex').checked = (pg.duplex == 1);
    document.getElementById('modal_pg_skip_busy').checked = (pg.skip_busy == 1);
    document.getElementById('modal_pg_auto_answer').checked = (pg.auto_answer == 1);
    document.getElementById('modal_pg_beep').checked = (pg.beep == 1);
    document.getElementById('modal_pg_active').checked = (pg.is_active == 1);

    var members = [];
    if (Array.isArray(pg.members)) {
        members = pg.members;
    } else if (typeof pg.members_json === 'string' && pg.members_json !== '') {
        try {
            members = JSON.parse(pg.members_json) || [];
        } catch (e) {
            members = [];
        }
    }
    setPagingMembersSelection(members);
    UIHelper.openOverlayModal('pagingModal');
}
