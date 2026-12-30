/**
 * Role & Permission Matrix UI Logic
 */
// Admin-only modules have no checkboxes at all (the matrix shows them locked);
// for "admin only edit" modules the edit/delete boxes are locked for other roles;
// for "read_only_admin" every edit/delete box is locked so the UI matches backend enforcement.
// Both lists come from RoleRepository::modulesDefinition().
function setPermCheckboxLock(el, locked, tip) {
    if (!el) return;
    el.disabled = locked;
    if (locked) {
        el.checked = false;
    }
    const cell = el.parentElement;
    if (locked && tip) {
        el.setAttribute('data-tip', tip);
        if (cell) cell.setAttribute('data-tip', tip);
    } else {
        el.removeAttribute('data-tip');
        if (cell) cell.removeAttribute('data-tip');
    }
    el.removeAttribute('title');
}

function applyAdminOnlyModuleLock(roleKey) {
    const isAdmin = (roleKey === 'admin');
    const isReadOnlyAdmin = (roleKey === 'read_only_admin');

    document.querySelectorAll('.perm-cb').forEach(cb => {
        setPermCheckboxLock(cb, false, '');
    });

    if (isReadOnlyAdmin) {
        const roTip = __('js.roles.read_only_locked');
        document.querySelectorAll('.perm-edit, .perm-delete').forEach(cb => {
            setPermCheckboxLock(cb, true, roTip);
        });
    }

    if (!isAdmin) {
        const adminTip = __('js.roles.admin_only');
        (window.ADMIN_ONLY_EDIT_MODULES || []).forEach(modKey => {
            ['edit', 'delete'].forEach(action => {
                const el = document.getElementById(`p_${modKey}_${action}`);
                setPermCheckboxLock(el, true, adminTip);
            });
        });
    }
}

function openCreateRoleModal() {
    document.getElementById('roleModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.roles.new_title') + '';
    document.getElementById('modal_role_id').value = '';
    document.getElementById('modal_role_key').value = '';
    document.getElementById('modal_role_key').readOnly = false;
    document.getElementById('modal_role_name').value = '';
    document.getElementById('modal_description').value = '';
    document.getElementById('modal_system_role_hint').style.display = 'none';

    // Reset locks first, then clear all checkboxes and apply default non-admin locks
    applyAdminOnlyModuleLock('');
    toggleAllPerms(false);

    document.getElementById('roleModal').style.display = 'flex';
}

function openEditRoleModal(role) {
    document.getElementById('roleModalTitle').innerHTML = '<i class="fas fa-user-shield u-warning"></i> ' + __('js.roles.edit_title') + '' + escapeHtml(role.role_name || '');
    document.getElementById('modal_role_id').value = role.id;
    document.getElementById('modal_role_key').value = role.role_key;
    document.getElementById('modal_role_key').readOnly = (role.is_system == 1);
    document.getElementById('modal_role_name').value = role.role_name;
    document.getElementById('modal_description').value = role.description || '';
    document.getElementById('modal_system_role_hint').style.display = (role.is_system == 1) ? 'block' : 'none';

    // Load permission checkboxes for this role.
    // Match auth.php fallback: for 'admin', a newly added delegable module with no DB row yet defaults to allowed.
    const allPerms = window.ALL_PERMISSIONS || {};
    const rolePerms = allPerms[role.role_key] || {};
    const isAdminRole = (role.role_key === 'admin');

    document.querySelectorAll('.perm-cb').forEach(cb => {
        const modKey = cb.dataset.module || '';
        const action = cb.dataset.action || '';
        if (modKey && Object.prototype.hasOwnProperty.call(rolePerms, modKey)) {
            cb.checked = Boolean(rolePerms[modKey][action]);
        } else {
            cb.checked = isAdminRole;
        }
    });

    applyAdminOnlyModuleLock(role.role_key);

    document.getElementById('roleModal').style.display = 'flex';
}

function closeRoleModal() {
    UIHelper.closeOverlayModal('roleModal');
}

function toggleAllPerms(state) {
    document.querySelectorAll('.perm-cb').forEach(cb => {
        if (cb.disabled) return;
        cb.checked = state;
    });
}
