/**
 * Time Conditions & Time Groups Client Module (Multi-Rule Support)
 */
var ruleCounter = window.ruleCounter || 0;

function openCreateTcModal() {
    document.getElementById('tcModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.tc.new_title') + '';
    document.getElementById('modal_tc_id').value = '0';
    document.getElementById('modal_title').value = '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = '';
    var tzEl = document.getElementById('modal_timezone');
    if (tzEl) tzEl.value = '';
    var ovEl = document.getElementById('modal_override_code');
    if (ovEl) ovEl.value = '';

    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = true;

    setDestinationSelection('modal_nomatch_dest_type', 'modal_nomatch_dest_id', 'announcement');

    const container = document.getElementById('tc_rules_container');
    if (container) container.innerHTML = '';
    ruleCounter = 0;

    // Add initial default rule
    addTcRuleRow();

    UIHelper.openOverlayModal('tcModal');
}

function openEditTcModal(tc) {
    if (!tc) return;

    document.getElementById('tcModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(__('js.tc.edit_title')) + Number(tc.id);
    document.getElementById('modal_tc_id').value = tc.id;
    document.getElementById('modal_title').value = tc.title || '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = (tc.internal_number || '');
    var tzEl = document.getElementById('modal_timezone');
    if (tzEl) tzEl.value = (tc.timezone || '');
    var ovEl = document.getElementById('modal_override_code');
    if (ovEl) ovEl.value = (tc.override_code || '');

    const actCb = document.getElementById('modal_is_active');
    if (actCb) actCb.checked = (parseInt(tc.is_active) === 1);

    setDestinationSelection('modal_nomatch_dest_type', 'modal_nomatch_dest_id', tc.nomatch_dest_type || 'announcement', tc.nomatch_dest_id);

    const container = document.getElementById('tc_rules_container');
    if (container) container.innerHTML = '';
    ruleCounter = 0;

    let rules = [];
    if (tc.rules_json) {
        try {
            rules = JSON.parse(tc.rules_json);
        } catch (e) {
            rules = [];
        }
    }

    if (!Array.isArray(rules) || rules.length === 0) {
        // Legacy single rule fallback
        rules = [{
            time_group_id: tc.time_group_id || 1,
            match_dest_type: tc.match_dest_type || 'queue',
            match_dest_id: tc.match_dest_id || '',
            nomatch_dest_type: '',
            nomatch_dest_id: ''
        }];
    }

    rules.forEach(r => {
        addTcRuleRow(r);
    });

    UIHelper.openOverlayModal('tcModal');
}

function addTcRuleRow(ruleData = null) {
    const container = document.getElementById('tc_rules_container');
    if (!container) return;

    ruleCounter++;
    const idx = ruleCounter;

    const row = document.createElement('div');
    row.className = 'tc-rule-card u-gap-10 u-ai-center u-bg-bg-card u-bd-1-solid-border-color u-r-8 u-p-8 u-mb-6';
    row.id = 'rule_row_' + idx;

    const tgList = window.TIME_GROUPS_LIST || [];
    const modList = window.DEST_MODULES_LIST || [];

    const tgOptionsHtml = tgList.map(tg => {
        const selected = ruleData && String(ruleData.time_group_id) === String(tg.id) ? ' selected' : '';
        const times = escapeHtml(tg.time_start.slice(0, 5) + '–' + tg.time_end.slice(0, 5));
        return `<option value="${escapeHtml(tg.id)}"${selected}>${escapeHtml(tg.title)} (${times})</option>`;
    }).join('');
    const modOptionsHtml = modList.map(m =>
        `<option value="${escapeHtml(m.key)}">${escapeHtml(m.name)}</option>`
    ).join('');

    row.innerHTML = `
        <span class="u-fw-700 u-fs-13 u-primary">#${idx}</span>
        <select name="rules[${idx}][time_group_id]" class="form-control" aria-label="${escapeHtml(__('js.tc.tab_groups'))}" required>
            ${tgOptionsHtml}
        </select>
        <select name="rules[${idx}][match_dest_type]" id="rule_m_type_${idx}" class="form-control" aria-label="${escapeHtml(__('js.tc.field_dest_type'))}">
            ${modOptionsHtml}
        </select>
        <select name="rules[${idx}][match_dest_id]" id="rule_m_id_${idx}" class="form-control" aria-label="${escapeHtml(__('js.common.target'))}"></select>
        <button type="button" class="btn btn-danger btn-icon" data-tip="${escapeHtml(__('js.tc.delete_rule'))}" aria-label="${escapeHtml(__('js.tc.delete_rule'))}">
            <i class="fas fa-trash-alt"></i>
        </button>
    `;
    row.querySelector('button').addEventListener('click', () => removeTcRuleRow(idx));
    container.appendChild(row);
    setDestinationSelection('rule_m_type_' + idx, 'rule_m_id_' + idx,
        ruleData?.match_dest_type || 'queue', ruleData?.match_dest_id || '');
}

function removeTcRuleRow(idx) {
    const rows = document.querySelectorAll('.tc-rule-card');
    if (rows.length <= 1) {
        alert(__('js.tc.need_rule'));
        return;
    }
    const row = document.getElementById('rule_row_' + idx);
    if (row) row.remove();
}

function closeTcModal() {
    UIHelper.closeOverlayModal('tcModal');
}

/* Time Group Modal Handlers */
function openCreateTgModal() {
    document.getElementById('tgModalTitle').innerHTML = '<i class="fas fa-plus-circle u-primary"></i> ' + __('js.tc.new_group_title') + '';
    document.getElementById('modal_tg_id').value = '0';
    document.getElementById('modal_tg_title').value = '';
    document.getElementById('modal_tg_time_start').value = '08:30';
    document.getElementById('modal_tg_time_end').value = '17:30';
    document.getElementById('modal_tg_holidays').value = '';
    const actCb = document.getElementById('modal_tg_is_active');
    if (actCb) actCb.checked = true;
    tgSetHolidayCalendars('');

    for (let i = 1; i <= 7; i++) {
        const chk = document.getElementById('day_chk_' + i);
        if (chk) chk.checked = (i <= 5);
    }
    tgSetDates('', '');

    UIHelper.openOverlayModal('tgModal');
}

function openEditTgModal(tg) {
    if (!tg) return;

    document.getElementById('tgModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(__('js.tc.edit_group_title')) + Number(tg.id);
    document.getElementById('modal_tg_id').value = tg.id;
    document.getElementById('modal_tg_title').value = tg.title || '';
    document.getElementById('modal_tg_time_start').value = (tg.time_start || '08:30:00').substring(0, 5);
    document.getElementById('modal_tg_time_end').value = (tg.time_end || '17:30:00').substring(0, 5);
    const actCb = document.getElementById('modal_tg_is_active');
    if (actCb) actCb.checked = ((tg.is_active === undefined) || parseInt(tg.is_active) === 1);

    let hStr = '';
    if (tg.holidays_json) {
        try {
            const arr = JSON.parse(tg.holidays_json);
            if (Array.isArray(arr)) hStr = arr.join(', ');
        } catch (e) {
            hStr = tg.holidays_json;
        }
    }
    document.getElementById('modal_tg_holidays').value = hStr;
    tgSetHolidayCalendars(tg.holiday_calendar_ids || '');

    const daysArr = (tg.days_of_week || '1,2,3,4,5').split(',');
    for (let i = 1; i <= 7; i++) {
        const chk = document.getElementById('day_chk_' + i);
        if (chk) chk.checked = daysArr.includes(String(i));
    }
    tgSetDates(tg.days_of_month || '', tg.months || '');

    UIHelper.openOverlayModal('tgModal');
}

function closeTgModal() {
    UIHelper.closeOverlayModal('tgModal');
}

/** Time group modal: days of the month ("24,31") and the month boxes ("12" or a range such as "11-2"). */
function tgSetDates(days, months) {
    const dom = document.getElementById('modal_tg_days_of_month');
    if (dom) dom.value = String(days || '').split(',').filter(Boolean).join(', ');
    const on = new Set();
    String(months || '').split(',').filter(Boolean).forEach(function (part) {
        const ends = part.split('-').map(function (n) { return parseInt(n, 10); });
        const a = ends[0], b = ends.length > 1 ? ends[1] : ends[0];
        if (!(a >= 1 && a <= 12 && b >= 1 && b <= 12)) return;
        for (let m = a, guard = 0; guard < 12; m = (m % 12) + 1, guard++) {
            on.add(m);
            if (m === b) break;
        }
    });
    for (let m = 1; m <= 12; m++) {
        const chk = document.getElementById('month_chk_' + m);
        if (chk) chk.checked = on.has(m);
    }
}

/** Time group modal: tick the holiday calendars the group uses ("1,3"). */
function tgSetHolidayCalendars(csv) {
    const ids = String(csv || '').split(',').filter(Boolean);
    document.querySelectorAll('.tg-holiday-cal').forEach(cb => { cb.checked = ids.includes(cb.value); });
}

/** Holiday calendar modal: null opens an empty one. */
function openHcModal(hc) {
    document.getElementById('modal_hc_id').value = hc ? hc.id : '0';
    document.getElementById('modal_hc_name').value = hc ? (hc.name || '') : '';
    document.getElementById('modal_hc_url').value = hc ? (hc.ics_url || '') : '';
    const pm = document.getElementById('modal_hc_parse_mode');
    if (pm) pm.value = hc && hc.ics_parse_mode === 'all_closed' ? 'all_closed' : 'auto';
    document.getElementById('modal_hc_dates').value = hc ? (hc.dates_text || '') : '';
    const wd = document.getElementById('modal_hc_work_days');
    if (wd) wd.value = hc ? (hc.work_days_text || '') : '';
    document.getElementById('modal_hc_file').value = '';
    UIHelper.openOverlayModal('hcModal');
}

function closeHcModal() {
    UIHelper.closeOverlayModal('hcModal');
}
