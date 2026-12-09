/* Page script of templates/views/asterisk_settings/index.php */

function submitAclUnblock(blockId, ipCidr) {
    var msg = (__('js.acl.confirm_unblock') || 'Unblock IP %s?').replace('%s', String(ipCidr || ''));
    if (!window.confirm(msg)) {
        return;
    }
    var idEl = document.getElementById('acl_unblock_id');
    var form = document.getElementById('acl-unblock-form');
    if (idEl && form) {
        idEl.value = String(blockId || 0);
        form.submit();
    }
}
