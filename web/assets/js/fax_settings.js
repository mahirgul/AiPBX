/**
 * Fax Units page: an account is a fax user with their numbers.
 */
function fillFaxAccount(item) {
    const set = (id, value) => { document.getElementById(id).value = value; };
    set('modal_did_id', item.id || '0');
    set('modal_department_name', item.department_name || '');
    set('modal_did_extension', (item.numbers || []).join(', '));
    set('modal_notification_email', item.notification_email || '');
    const coverSelect = document.getElementById('modal_fax_cover_choice');
    if (coverSelect) {
        const choice = item.fax_cover_choice || 'inherit';
        coverSelect.value = coverSelect.querySelector('option[value="' + choice.replace(/"/g, '\\"') + '"]') ? choice : 'inherit';
    }
    set('modal_username', item.username || '');
    set('modal_password', '');
    set('modal_outbound_group', item.outbound_group || 1);
    set('modal_cid_external', item.cid_external || '');
    const permEl = document.getElementById('modal_permission_group_id');
    const isExistingAccount = parseInt(item.user_id || 0, 10) > 0;
    const defaultPerm = permEl && permEl.dataset.defaultGroup ? permEl.dataset.defaultGroup : '0';
    set('modal_permission_group_id', isExistingAccount ? String(item.permission_group_id || 0) : String(item.permission_group_id || defaultPerm));
    set('modal_role', item.role || 'fax_user');
    const linked = (item.linked || []).map(String);
    if (window.UIHelper && typeof UIHelper.setCheckPickerValues === 'function') {
        UIHelper.setCheckPickerValues('modal_linked_users', linked);
    } else {
        const el = document.getElementById('modal_linked_users');
        if (el && el.options) {
            Array.prototype.forEach.call(el.options, (o) => { o.selected = linked.includes(o.value); });
        }
    }
    document.getElementById('modal_linked_mail').checked = item.linked_mail === undefined || parseInt(item.linked_mail, 10) === 1;
    // An existing fax login stays; a new unit needs one only if someone has no account to link.
    const hasLogin = parseInt(item.user_id || 0, 10) > 0;
    document.getElementById('modal_create_login').checked = hasLogin;
    document.getElementById('modal_create_login_group').style.display = hasLogin ? 'none' : '';
    faxLoginChanged();
    document.getElementById('modal_fax_mail').checked = item.fax_mail === undefined || parseInt(item.fax_mail, 10) === 1;
    document.getElementById('modal_is_active').checked = item.is_active === undefined || parseInt(item.is_active, 10) === 1;
    UIHelper.openOverlayModal('didModal');
}

function faxLoginChanged() {
    document.getElementById('fax_login_fields').style.display = document.getElementById('modal_create_login').checked ? '' : 'none';
}

function openCreateFaxDidModal() {
    const title = document.getElementById('didModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.fax_settings.title_new');
    fillFaxAccount({});
}

function openEditFaxDidModal(item) {
    if (!item) return;
    const title = document.getElementById('didModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(item.department_name || '');
    fillFaxAccount(item);
}

function closeFaxDidModal() {
    UIHelper.closeOverlayModal('didModal');
}
