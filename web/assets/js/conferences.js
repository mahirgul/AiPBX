/* Page script of templates/views/conferences/index.php */

var currentActiveRoomNumber = '';

function updateConfDialPreview(val) {
    const el = document.getElementById('modal_conf_number_preview');
    if (el) el.textContent = val ? val.replace(/[^0-9]/g, '') : '...';
}

function openCreateConfModal() {
    document.getElementById('confModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.conf.new_room') + '';
    document.getElementById('modal_conf_id').value = '0';
    document.getElementById('modal_conf_number').value = '';
    updateConfDialPreview('');
    document.getElementById('modal_conf_title').value = '';
    document.getElementById('modal_conf_user_pin').value = '';
    document.getElementById('modal_conf_admin_pin').value = '';
    document.getElementById('modal_conf_max_members').value = '50';
    document.getElementById('modal_conf_moh').value = 'default';
    if (document.getElementById('modal_conf_video_mode')) document.getElementById('modal_conf_video_mode').value = 'none';
    if (document.getElementById('modal_conf_max_video_streams')) document.getElementById('modal_conf_max_video_streams').value = '10';
    document.getElementById('modal_conf_wait_marked').checked = false;
    document.getElementById('modal_conf_end_marked').checked = false;
    document.getElementById('modal_conf_record').checked = false;
    document.getElementById('modal_conf_mute_on_join').checked = false;
    document.getElementById('modal_conf_announce_join').checked = true;
    document.getElementById('modal_conf_announce_count').checked = true;
    document.getElementById('modal_conf_active').checked = true;
    UIHelper.openOverlayModal('confModal');
}

function openEditConfModal(cf) {
    document.getElementById('confModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + __('js.conf.edit_room') + '' + escapeHtml(cf.title || '');
    document.getElementById('modal_conf_id').value = cf.id || '0';
    document.getElementById('modal_conf_number').value = cf.room_number || '';
    updateConfDialPreview(cf.room_number || '');
    document.getElementById('modal_conf_title').value = cf.title || '';
    document.getElementById('modal_conf_user_pin').value = cf.user_pin || '';
    document.getElementById('modal_conf_admin_pin').value = cf.admin_pin || '';
    document.getElementById('modal_conf_max_members').value = cf.max_members || 50;
    document.getElementById('modal_conf_moh').value = cf.music_on_hold || 'default';
    if (document.getElementById('modal_conf_video_mode')) document.getElementById('modal_conf_video_mode').value = cf.video_mode || 'none';
    if (document.getElementById('modal_conf_max_video_streams')) document.getElementById('modal_conf_max_video_streams').value = cf.max_video_streams || 10;
    document.getElementById('modal_conf_wait_marked').checked = (cf.wait_marked == 1);
    document.getElementById('modal_conf_end_marked').checked = (cf.end_marked == 1);
    document.getElementById('modal_conf_record').checked = (cf.record_conference == 1);
    document.getElementById('modal_conf_mute_on_join').checked = (cf.mute_on_join == 1);
    document.getElementById('modal_conf_announce_join').checked = (cf.announce_join_leave == 1);
    document.getElementById('modal_conf_announce_count').checked = (cf.announce_user_count == 1);
    document.getElementById('modal_conf_active').checked = (cf.is_active == 1);
    UIHelper.openOverlayModal('confModal');
}

function showLiveMembers(roomNumber, roomTitle) {
    currentActiveRoomNumber = roomNumber;
    document.getElementById('liveMembersTitle').innerHTML = '<i class="fas fa-users-viewfinder u-primary"></i> ' + __('js.conf.room') + '' + escapeHtml(roomNumber) + ' - ' + escapeHtml(roomTitle);
    UIHelper.openOverlayModal('liveMembersModal');
    refreshLiveMembers();
}

function refreshLiveMembers() {
    if (!currentActiveRoomNumber) return;
    const body = document.getElementById('liveMembersBody');
    body.innerHTML = '<div class="text-center text-muted u-p-20"><i class="fas fa-spinner fa-spin"></i> ' + __('js.conf.loading_members') + '</div>';

    fetch('/api/conferences.php?action=members&room=' + encodeURIComponent(currentActiveRoomNumber))
        .then(r => r.json())
        .then(data => {
            if (!data.success || !data.members || data.members.length === 0) {
                body.innerHTML = '<div class="text-center text-muted u-p-30"><i class="fas fa-coffee fa-2x u-opacity-0-5"></i><br><br>' + __('js.conf.no_members') + '</div>';
                return;
            }

            let html = '<div class="u-d-flex u-col u-gap-8">';
            data.members.forEach(m => {
                html += '<div class="conference-member">';
                html += '<div>';
                html += '<span class="u-fw-700 u-text-main u-fs-13">' + escapeHtml(m.callerid || m.channel) + '</span>';
                if (m.is_admin) html += ' <span class="badge badge-warning u-fs-10"><i class="fas fa-crown"></i> ' + __('js.conf.admin') + '</span>';
                if (m.is_muted) html += ' <span class="badge badge-danger u-fs-10"><i class="fas fa-microphone-slash"></i> ' + __('js.conf.muted') + '</span>';
                html += '<div class="u-fs-11 u-muted u-mono">' + escapeHtml(m.channel) + '</div>';
                html += '</div>';

                const safeChan = escapeJsAttr(m.channel);
                html += '<div class="u-d-inline-flex u-gap-6">';
                if (m.is_muted) {
                    html += '<button type="button" class="btn btn-secondary btn-sm" onclick="toggleMuteMember(\'' + safeChan + '\', false)" title="' + __('js.conf.unmute') + '"><i class="fas fa-microphone"></i> ' + __('js.conf.unmute') + '</button>';
                } else {
                    html += '<button type="button" class="btn btn-warning btn-sm" onclick="toggleMuteMember(\'' + safeChan + '\', true)" title="' + __('js.conf.mute') + '"><i class="fas fa-microphone-slash"></i> ' + __('js.conf.mute') + '</button>';
                }
                html += '<button type="button" class="btn btn-danger btn-sm" onclick="kickMember(\'' + safeChan + '\')" title="' + __('js.conf.kick_title') + '"><i class="fas fa-user-times"></i> ' + __('js.conf.kick') + '</button>';
                html += '</div>';
                html += '</div>';
            });
            html += '</div>';
            body.innerHTML = html;
        })
        .catch(() => {
            body.innerHTML = '<div class="alert alert-danger">' + __('js.conf.members_failed') + '</div>';
        });
}

function kickMember(channel) {
    if (!confirm(__('js.conf.kick_confirm'))) return;
    const form = new FormData();
    form.append('csrf_token', window.CSRF_TOKEN);
    form.append('kick_member', '1');
    form.append('room_number', currentActiveRoomNumber);
    form.append('channel', channel);

    fetch('/conferences', { method: 'POST', body: form })
        .then(() => refreshLiveMembers())
        .catch(() => refreshLiveMembers());
}

function toggleMuteMember(channel, mute) {
    const form = new FormData();
    form.append('csrf_token', window.CSRF_TOKEN);
    form.append('mute_member', '1');
    form.append('room_number', currentActiveRoomNumber);
    form.append('channel', channel);
    form.append('mute_action', mute ? 'mute' : 'unmute');

    fetch('/conferences', { method: 'POST', body: form })
        .then(() => refreshLiveMembers())
        .catch(() => refreshLiveMembers());
}
