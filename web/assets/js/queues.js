/**
 * Multi-Queue Management Client Module
 */
function showLegacyQueueAssignees(members = [], supervisors = []) {
    const assigned = {member: new Set(members), supervisor: new Set(supervisors)};
    document.querySelectorAll('.modal-legacy-assignee').forEach(row => {
        row.style.display = assigned[row.dataset.kind]?.has(row.dataset.ext) ? '' : 'none';
    });
}

function getQueueModalElements() {
    return {
        modalTitle: document.getElementById('queueModalTitle'),
        idEl: document.getElementById('modal_queue_id'),
        nameEl: document.getElementById('modal_queue_name'),
        titleEl: document.getElementById('modal_queue_title'),
        inEl: document.getElementById('modal_internal_number'),
        stratEl: document.getElementById('modal_strategy'),
        timeoutEl: document.getElementById('modal_timeout'),
        retryEl: document.getElementById('modal_retry'),
        wrapEl: document.getElementById('modal_wrapuptime'),
        mohEl: document.getElementById('modal_musicclass'),
        maxlenEl: document.getElementById('modal_maxlen'),
        langEl: document.getElementById('modal_language'),
        annFreqEl: document.getElementById('modal_announce_frequency'),
        annHoldEl: document.getElementById('modal_announce_holdtime'),
        posEl: document.getElementById('modal_announce_position'),
        perFreqEl: document.getElementById('modal_periodic_frequency'),
        joinAnnEl: document.getElementById('modal_join_announce'),
        agentAnnEl: document.getElementById('modal_agent_announce'),
        joinEl: document.getElementById('modal_joinempty'),
        leaveEl: document.getElementById('modal_leavewhenempty'),
        ringEl: document.getElementById('modal_ringinuse'),
        supEl: document.getElementById('modal_supervisor_extension'),
        maxWaitEl: document.getElementById('modal_max_wait_seconds'),
        defPrioEl: document.getElementById('modal_default_priority'),
        fbActionEl: document.getElementById('modal_fallback_action'),
        fbTargetEl: document.getElementById('modal_fallback_target'),
        fbRandEl: document.getElementById('modal_fallback_random'),
        recModeEl: document.getElementById('modal_record_mode'),
        preAiEl: document.getElementById('modal_pre_queue_ai_app_id'),
        actCb: document.getElementById('modal_is_active'),
        cbEnEl: document.getElementById('modal_callback_enabled'),
        cbAutoEl: document.getElementById('modal_callback_auto_enabled'),
        cbAnnEl: document.getElementById('modal_callback_announce'),
    };
}

function openCreateQueueModal() {
    const el = getQueueModalElements();
    el.cbEnEl.checked = false;
    el.cbAutoEl.checked = false;
    el.cbAnnEl.value = '';
    if (el.modalTitle) el.modalTitle.innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.queues.new_title') + '';

    if (el.defPrioEl) el.defPrioEl.value = '0';
    if (el.preAiEl) el.preAiEl.value = '0';
    if (el.idEl) el.idEl.value = '';
    if (el.nameEl) { el.nameEl.value = ''; el.nameEl.readOnly = false; }
    if (el.titleEl) el.titleEl.value = '';
    if (el.inEl) el.inEl.value = '';

    if (el.stratEl) el.stratEl.value = 'rrmemory';
    if (el.timeoutEl) el.timeoutEl.value = 15;
    if (el.retryEl) el.retryEl.value = 5;
    if (el.wrapEl) el.wrapEl.value = 10;
    if (el.mohEl) el.mohEl.value = 'default';
    if (el.maxlenEl) el.maxlenEl.value = 0;
    if (el.langEl) el.langEl.value = '';
    if (el.annFreqEl) el.annFreqEl.value = 30;
    if (el.annHoldEl) el.annHoldEl.value = 'yes';
    if (el.posEl) el.posEl.value = 'yes';
    if (el.perFreqEl) el.perFreqEl.value = 45;
    if (el.joinAnnEl) el.joinAnnEl.value = '';
    if (el.agentAnnEl) el.agentAnnEl.value = '';
    queueSetImprovements({});
    if (el.joinEl) el.joinEl.value = 'yes';
    if (el.leaveEl) el.leaveEl.value = 'no';
    if (el.ringEl) el.ringEl.value = 'no';
    if (el.supEl) el.supEl.value = '';
    if (el.maxWaitEl) el.maxWaitEl.value = 300;
    if (el.fbActionEl) el.fbActionEl.value = 'hangup';
    if (el.fbTargetEl) el.fbTargetEl.value = '';
    queueSetFallbackAnnouncements([]);
    if (el.fbRandEl) el.fbRandEl.checked = false;
    if (el.recModeEl) el.recModeEl.value = 'answer';
    toggleQueueFallbackTarget();
    if (el.actCb) el.actCb.checked = true;

    // Uncheck all agent & supervisor checkboxes
    document.querySelectorAll('.modal-agent-mode').forEach(sel => sel.value = '');
    document.querySelectorAll('.modal-supervisor-checkbox').forEach(cb => cb.checked = false);

    showLegacyQueueAssignees();
    document.querySelector('#queueModal .ui-tab[data-tab="basic"]')?.click();
    UIHelper.openOverlayModal('queueModal');
}

function openEditQueueModal(item) {
    if (!item) return;
    const el = getQueueModalElements();
    el.cbEnEl.checked = parseInt(item.callback_enabled) === 1;
    el.cbAutoEl.checked = parseInt(item.callback_auto_enabled) === 1;
    el.cbAnnEl.value = item.callback_announce || '';

    if (el.modalTitle) el.modalTitle.innerHTML = '<i class="fas fa-edit u-primary"></i> ' + __('js.queues.edit_title') + '' + escapeHtml(item.title || item.queue_name || '');

    if (el.defPrioEl) el.defPrioEl.value = item.default_priority !== undefined && item.default_priority !== null ? String(item.default_priority) : '0';
    if (el.actCb) el.actCb.checked = (parseInt(item.is_active) === 1);

    if (el.idEl) el.idEl.value = item.id || '';
    if (el.nameEl) { el.nameEl.value = item.queue_name || ''; el.nameEl.readOnly = true; }
    if (el.titleEl) el.titleEl.value = item.title || '';
    if (el.inEl) el.inEl.value = (item.internal_number || '');
    if (el.stratEl) el.stratEl.value = item.strategy || 'rrmemory';
    if (el.timeoutEl) el.timeoutEl.value = item.timeout || 15;
    if (el.retryEl) el.retryEl.value = item.retry || 5;
    if (el.wrapEl) el.wrapEl.value = item.wrapuptime || 10;
    if (el.mohEl) el.mohEl.value = item.musicclass || 'default';
    if (el.maxlenEl) el.maxlenEl.value = (item.maxlen !== undefined) ? item.maxlen : 0;
    if (el.langEl) el.langEl.value = item.language || '';
    if (el.annFreqEl) el.annFreqEl.value = (item.announce_frequency !== undefined) ? item.announce_frequency : 30;
    if (el.annHoldEl) el.annHoldEl.value = item.announce_holdtime || 'yes';
    if (el.posEl) el.posEl.value = item.announce_position || 'yes';
    if (el.perFreqEl) el.perFreqEl.value = item.periodic_frequency !== undefined && item.periodic_frequency !== null ? item.periodic_frequency : 45;
    if (el.joinAnnEl) el.joinAnnEl.value = item.join_announce || '';
    if (el.agentAnnEl) el.agentAnnEl.value = item.agent_announce || '';
    queueSetImprovements(item);
    if (el.joinEl) el.joinEl.value = item.joinempty || 'yes';
    if (el.leaveEl) el.leaveEl.value = item.leavewhenempty || 'no';
    if (el.ringEl) el.ringEl.value = item.ringinuse || 'no';
    if (el.supEl) el.supEl.value = item.supervisor_extension || '';
    if (el.maxWaitEl) el.maxWaitEl.value = (item.max_wait_seconds !== undefined && item.max_wait_seconds !== null) ? item.max_wait_seconds : 300;
    const normFbAction = item.fallback_action === 'closed_msg' ? 'announcement' : (item.fallback_action || 'hangup');
    if (el.fbActionEl) el.fbActionEl.value = normFbAction;
    if (el.fbTargetEl) el.fbTargetEl.value = item.fallback_target || '';
    let fbList = [];
    try {
        const parsedFb = JSON.parse(item.fallback_announcements_json || '[]');
        if (Array.isArray(parsedFb)) fbList = parsedFb.map(String);
    } catch (e) { fbList = []; }
    queueSetFallbackAnnouncements(fbList);
    if (el.fbRandEl) el.fbRandEl.checked = parseInt(item.fallback_random || 0, 10) === 1;
    if (el.recModeEl) el.recModeEl.value = (item.record_enabled !== undefined && item.record_enabled !== null && parseInt(item.record_enabled) !== 1) ? 'off' : (item.record_mode === 'enter' ? 'enter' : 'answer');
    if (el.preAiEl) el.preAiEl.value = (item.pre_queue_ai_app_id && parseInt(item.pre_queue_ai_app_id) > 0) ? String(item.pre_queue_ai_app_id) : '0';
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
    if (window.UIHelper && typeof UIHelper.setAudioPickerValues === 'function') {
        UIHelper.setAudioPickerValues('modal_fallback_announcements', picked);
        return;
    }
    const el = document.getElementById('modal_fallback_announcements');
    if (!el) return;
    if (el.tagName === 'SELECT') {
        Array.from(el.options).forEach(o => { o.selected = picked.includes(o.value); });
    } else {
        el.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = picked.includes(cb.value); });
    }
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
    if (window.UIHelper && typeof UIHelper.setAudioPickerValues === 'function') {
        UIHelper.setAudioPickerValues('modal_periodic_announce', picked);
    } else {
        const per = document.getElementById('modal_periodic_announce');
        if (per) {
            if (per.tagName === 'SELECT') {
                Array.from(per.options).forEach(o => { o.selected = picked.includes(o.value); });
            } else {
                per.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = picked.includes(cb.value); });
            }
        }
    }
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
