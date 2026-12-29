/**
 * Multi-Queue Management Client Module
 */
function showLegacyQueueAssignees(members = [], supervisors = []) {
    const assigned = {member: new Set(members), supervisor: new Set(supervisors)};
    document.querySelectorAll('.modal-legacy-assignee').forEach(row => {
        row.style.display = assigned[row.dataset.kind]?.has(row.dataset.ext) ? '' : 'none';
    });
}

function openCreateQueueModal() {
    document.getElementById('modal_callback_enabled').checked = false;
    document.getElementById('modal_callback_auto_enabled').checked = false;
    document.getElementById('modal_callback_announce').value = '';
    const title = document.getElementById('queueModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.queues.new_title') + '';

    const idEl = document.getElementById('modal_queue_id');
    const nameEl = document.getElementById('modal_queue_name');
    const titleEl = document.getElementById('modal_queue_title');
    const stratEl = document.getElementById('modal_strategy');
    const timeoutEl = document.getElementById('modal_timeout');
    const retryEl = document.getElementById('modal_retry');
    const wrapEl = document.getElementById('modal_wrapuptime');
    const mohEl = document.getElementById('modal_musicclass');
    const maxlenEl = document.getElementById('modal_maxlen');
    const annFreqEl = document.getElementById('modal_announce_frequency');
    const annHoldEl = document.getElementById('modal_announce_holdtime');
    const joinEl = document.getElementById('modal_joinempty');
    const leaveEl = document.getElementById('modal_leavewhenempty');
    const ringEl = document.getElementById('modal_ringinuse');
    const supEl = document.getElementById('modal_supervisor_extension');
    const maxWaitEl = document.getElementById('modal_max_wait_seconds');
    const defPrioEl = document.getElementById('modal_default_priority');
    if (defPrioEl) defPrioEl.value = '0';
    const fbActionEl = document.getElementById('modal_fallback_action');
    const fbTargetEl = document.getElementById('modal_fallback_target');
    const recModeEl = document.getElementById('modal_record_mode');
    const preAiEl = document.getElementById('modal_pre_queue_ai_app_id');
    if (preAiEl) preAiEl.value = '0';
    const langEl = document.getElementById('modal_language');

    if (idEl) idEl.value = '';
    if (nameEl) { nameEl.value = ''; nameEl.readOnly = false; }
    if (titleEl) titleEl.value = '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = '';

    if (stratEl) stratEl.value = 'rrmemory';
    if (timeoutEl) timeoutEl.value = 15;
    if (retryEl) retryEl.value = 5;
    if (wrapEl) wrapEl.value = 10;
    if (mohEl) mohEl.value = 'default';
    if (maxlenEl) maxlenEl.value = 0;
    if (langEl) langEl.value = '';
    if (annFreqEl) annFreqEl.value = 30;
    if (annHoldEl) annHoldEl.value = 'yes';
    const posEl = document.getElementById('modal_announce_position');
    if (posEl) posEl.value = 'yes';
    const perFreqEl = document.getElementById('modal_periodic_frequency');
    if (perFreqEl) perFreqEl.value = 45;
    const joinAnnEl = document.getElementById('modal_join_announce');
    if (joinAnnEl) joinAnnEl.value = '';
    const agentAnnEl = document.getElementById('modal_agent_announce');
    if (agentAnnEl) agentAnnEl.value = '';
    queueSetImprovements({});
    if (joinEl) joinEl.value = 'yes';
    if (leaveEl) leaveEl.value = 'no';
    if (ringEl) ringEl.value = 'no';
    if (supEl) supEl.value = '';
    if (maxWaitEl) maxWaitEl.value = 300;
    if (fbActionEl) fbActionEl.value = 'hangup';
    if (fbTargetEl) fbTargetEl.value = '';
    queueSetFallbackAnnouncements([]);
    const fbRandEl = document.getElementById('modal_fallback_random');
    if (fbRandEl) fbRandEl.checked = false;
    if (recModeEl) recModeEl.value = 'answer';
    toggleQueueFallbackTarget();
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = true;

    // Uncheck all agent & supervisor checkboxes
    document.querySelectorAll('.modal-agent-mode').forEach(sel => sel.value = '');
    document.querySelectorAll('.modal-supervisor-checkbox').forEach(cb => cb.checked = false);

    showLegacyQueueAssignees();
    document.querySelector('#queueModal .ui-tab[data-tab="basic"]')?.click();
    UIHelper.openOverlayModal('queueModal');
}

function openEditQueueModal(item) {
    if (!item) return;
    document.getElementById('modal_callback_enabled').checked = parseInt(item.callback_enabled) === 1;
    document.getElementById('modal_callback_auto_enabled').checked = parseInt(item.callback_auto_enabled) === 1;
    document.getElementById('modal_callback_announce').value = item.callback_announce || '';

    const title = document.getElementById('queueModalTitle');
    if (title) title.innerHTML = '<i class="fas fa-edit u-primary"></i> ' + __('js.queues.edit_title') + '' + escapeHtml(item.title || item.queue_name || '');

    const idEl = document.getElementById('modal_queue_id');
    const nameEl = document.getElementById('modal_queue_name');
    const titleEl = document.getElementById('modal_queue_title');
    const stratEl = document.getElementById('modal_strategy');
    const timeoutEl = document.getElementById('modal_timeout');
    const retryEl = document.getElementById('modal_retry');
    const wrapEl = document.getElementById('modal_wrapuptime');
    const mohEl = document.getElementById('modal_musicclass');
    const maxlenEl = document.getElementById('modal_maxlen');
    const annFreqEl = document.getElementById('modal_announce_frequency');
    const annHoldEl = document.getElementById('modal_announce_holdtime');
    const joinEl = document.getElementById('modal_joinempty');
    const leaveEl = document.getElementById('modal_leavewhenempty');
    const ringEl = document.getElementById('modal_ringinuse');
    const supEl = document.getElementById('modal_supervisor_extension');
    const maxWaitEl = document.getElementById('modal_max_wait_seconds');
    const defPrioEl = document.getElementById('modal_default_priority');
    if (defPrioEl) defPrioEl.value = item.default_priority !== undefined && item.default_priority !== null ? String(item.default_priority) : '0';
    const fbActionEl = document.getElementById('modal_fallback_action');
    const fbTargetEl = document.getElementById('modal_fallback_target');
    const recModeEl = document.getElementById('modal_record_mode');
    const langEl = document.getElementById('modal_language');
    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = (parseInt(item.is_active) === 1);

    if (idEl) idEl.value = item.id || '';
    if (nameEl) { nameEl.value = item.queue_name || ''; nameEl.readOnly = true; }
    if (titleEl) titleEl.value = item.title || '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = (item.internal_number || '');
    if (stratEl) stratEl.value = item.strategy || 'rrmemory';
    if (timeoutEl) timeoutEl.value = item.timeout || 15;
    if (retryEl) retryEl.value = item.retry || 5;
    if (wrapEl) wrapEl.value = item.wrapuptime || 10;
    if (mohEl) mohEl.value = item.musicclass || 'default';
    if (maxlenEl) maxlenEl.value = (item.maxlen !== undefined) ? item.maxlen : 0;
    if (langEl) langEl.value = item.language || '';
    if (annFreqEl) annFreqEl.value = (item.announce_frequency !== undefined) ? item.announce_frequency : 30;
    if (annHoldEl) annHoldEl.value = item.announce_holdtime || 'yes';
    const posEl = document.getElementById('modal_announce_position');
    if (posEl) posEl.value = item.announce_position || 'yes';
    const perFreqEl = document.getElementById('modal_periodic_frequency');
    if (perFreqEl) perFreqEl.value = item.periodic_frequency !== undefined && item.periodic_frequency !== null ? item.periodic_frequency : 45;
    const joinAnnEl = document.getElementById('modal_join_announce');
    if (joinAnnEl) joinAnnEl.value = item.join_announce || '';
    const agentAnnEl = document.getElementById('modal_agent_announce');
    if (agentAnnEl) agentAnnEl.value = item.agent_announce || '';
    queueSetImprovements(item);
    if (joinEl) joinEl.value = item.joinempty || 'yes';
    if (leaveEl) leaveEl.value = item.leavewhenempty || 'no';
    if (ringEl) ringEl.value = item.ringinuse || 'no';
    if (supEl) supEl.value = item.supervisor_extension || '';
    if (maxWaitEl) maxWaitEl.value = (item.max_wait_seconds !== undefined && item.max_wait_seconds !== null) ? item.max_wait_seconds : 300;
    const normFbAction = item.fallback_action === 'closed_msg' ? 'announcement' : (item.fallback_action || 'hangup');
    if (fbActionEl) fbActionEl.value = normFbAction;
    if (fbTargetEl) fbTargetEl.value = item.fallback_target || '';
    let fbList = [];
    try {
        const parsedFb = JSON.parse(item.fallback_announcements_json || '[]');
        if (Array.isArray(parsedFb)) fbList = parsedFb.map(String);
    } catch (e) { fbList = []; }
    queueSetFallbackAnnouncements(fbList);
    const fbRandEl = document.getElementById('modal_fallback_random');
    if (fbRandEl) fbRandEl.checked = parseInt(item.fallback_random || 0, 10) === 1;
    if (recModeEl) recModeEl.value = (item.record_enabled !== undefined && item.record_enabled !== null && parseInt(item.record_enabled) !== 1) ? 'off' : (item.record_mode === 'enter' ? 'enter' : 'answer');
    const preAiEl = document.getElementById('modal_pre_queue_ai_app_id');
    if (preAiEl) preAiEl.value = (item.pre_queue_ai_app_id && parseInt(item.pre_queue_ai_app_id) > 0) ? String(item.pre_queue_ai_app_id) : '0';
    toggleQueueFallbackTarget();

    // Check assigned agent checkboxes
    let members = [];
    try {
        members = JSON.parse(item.members_json || '[]');
    } catch(e) { members = []; }

    let staticMembers = [];
    try {
        staticMembers = JSON.parse(item.static_members_json || '[]');
    } catch(e) { staticMembers = []; }
    members = members.map(String);
    staticMembers = staticMembers.map(String);

    document.querySelectorAll('.modal-agent-mode').forEach(sel => {
        const ext = sel.dataset.ext;
        sel.value = !members.includes(ext) ? '' : (staticMembers.includes(ext) ? 'static' : 'dynamic');
    });

    // Check assigned supervisor checkboxes
    let supervisors = [];
    try {
        supervisors = JSON.parse(item.supervisors_json || '[]');
    } catch(e) { supervisors = []; }
    if (supervisors.length === 0 && item.supervisor_extension) {
        supervisors = [item.supervisor_extension];
    }

    document.querySelectorAll('.modal-supervisor-checkbox').forEach(cb => {
        cb.checked = supervisors.map(String).includes(cb.value);
    });

    showLegacyQueueAssignees(members, supervisors.map(String));
    document.querySelector('#queueModal .ui-tab[data-tab="basic"]')?.click();
    UIHelper.openOverlayModal('queueModal');
}

function queueSetFallbackAnnouncements(list) {
    const picked = Array.isArray(list) ? list.map(String) : [];
    const sel = document.getElementById('modal_fallback_announcements');
    if (sel) Array.from(sel.options).forEach(o => { o.selected = picked.includes(o.value); });
}

function toggleQueueFallbackTarget() {
    const actionEl = document.getElementById('modal_fallback_action');
    const targetGroup = document.getElementById('modal_fallback_target_group');
    const annGroup = document.getElementById('modal_fallback_announcements_group');
    if (!actionEl) return;
    if (targetGroup) targetGroup.style.display = (actionEl.value === 'forward') ? 'block' : 'none';
    if (annGroup) annGroup.style.display = (actionEl.value === 'announcement') ? 'block' : 'none';
}

function closeQueueModal() {
    UIHelper.closeOverlayModal('queueModal');
}


/** Queue modal: periodic announcements (several), random order, survey and member levels. */
function queueSetImprovements(item) {
    const picked = String(item.periodic_announce || '').split(',').filter(Boolean);
    const per = document.getElementById('modal_periodic_announce');
    if (per) Array.from(per.options).forEach(o => { o.selected = picked.includes(o.value); });
    const rnd = document.getElementById('modal_periodic_random');
    if (rnd) rnd.checked = parseInt(item.periodic_random || 0) === 1;
    const sv = document.getElementById('modal_survey_enabled');
    if (sv) sv.checked = parseInt(item.survey_enabled || 0) === 1;
    const sa = document.getElementById('modal_survey_announce');
    if (sa) sa.value = item.survey_announce || '';
    let levels = {};
    try { levels = JSON.parse(item.member_levels_json || '{}') || {}; } catch (e) { levels = {}; }
    document.querySelectorAll('.modal-agent-level').forEach(sel => { sel.value = String(levels[sel.dataset.ext] || 0); });
}
