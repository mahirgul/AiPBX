/* Page script of templates/views/system_update/index.php */

var SU_PAGE = window.SYSTEM_UPDATE_PAGE || { text: {} };
var SU_TEXT = SU_PAGE.text || {};
var suPollTimer = null;

function suToast(msg, type) { if (window.showFooterToast) window.showFooterToast(msg, type); }

function suPost(action, extra) {
    const body = new URLSearchParams(Object.assign({ action: action, csrf_token: window.CSRF_TOKEN || '' }, extra || {}));
    return fetch('/api/system_update.php', { method: 'POST', body: body }).then(r => r.json());
}

function suFormatRebootSchedule(rp) {
    if (!rp || !rp.mode || rp.mode === 'disabled') return '';
    const hh = String(rp.hour != null ? rp.hour : 4).padStart(2, '0');
    const mm = String(rp.minute != null ? rp.minute : 0).padStart(2, '0');
    const tm = hh + ':' + mm;
    if (rp.mode === 'once') return (SU_TEXT.reboot_mode_once || 'Once') + ' · ' + tm;
    if (rp.mode === 'weekly') {
        const day = (SU_PAGE.days && SU_PAGE.days[rp.weekday]) || '';
        return (SU_TEXT.freq_weekly || 'Weekly') + ' · ' + day + ' ' + tm;
    }
    return (SU_TEXT.freq_daily || 'Daily') + ' · ' + tm;
}

function suRender(d) {
    if (!d) return;
    const st = d.status || {};
    const ck = d.check || {};
    const rbSt = d.reboot_status || {};
    const rbReq = !!d.reboot_required;
    const rbActive = rbSt.state === 'rebooting' || rbSt.state === 'waiting';
    if (window.SYSTEM_UPDATE_PAGE.rebooting && !rbReq && !rbActive) {
        window.SYSTEM_UPDATE_PAGE.rebooting = false;
        suToast(SU_TEXT.reboot_complete || 'Server reboot completed.', 'success');
    } else if (rbActive) {
        window.SYSTEM_UPDATE_PAGE.rebooting = true;
    }
    document.getElementById('su-current').textContent = 'v' + d.current;
    document.getElementById('su-latest').textContent = ck.latest || '—';
    const ch = d.channel === 'next' ? 'next' : 'stable';
    window.SYSTEM_UPDATE_PAGE.channel = ch;
    const chSel = document.getElementById('su-channel');
    const autoChSel = document.getElementById('su-auto-channel');
    if (chSel) chSel.value = ch;
    if (autoChSel) autoChSel.value = ch;
    const chBadge = document.getElementById('su-channel-badge');
    if (chBadge) chBadge.hidden = ch !== 'next';
    const curCommitEl = document.getElementById('su-current-commit');
    if (curCommitEl) {
        const showCommit = ch === 'next' && ck.current_commit;
        curCommitEl.hidden = !showCommit;
        curCommitEl.textContent = showCommit ? ('next@' + ck.current_commit) : '';
    }
    const stateEl = document.getElementById('su-state');
    if (st.state) {
        const color = { running: 'var(--info, #0ea5e9)', done: 'var(--success)', failed: 'var(--danger)', rolled_back: 'var(--warning)' }[st.state] || 'inherit';
        stateEl.style.color = color;
        stateEl.textContent = (SU_TEXT[st.state] || st.state) + (st.step ? ' — ' + st.step : '');
    }
    const running = st.state === 'running';
    const aptSt = d.apt_status || {};
    const aptRunning = aptSt.state === 'running';
    const autoSt = d.auto_status || {};
    const autoRunning = autoSt.state === 'running';
    const anyRunning = running || aptRunning || autoRunning || rbActive;
    document.getElementById('su-start-btn').disabled = anyRunning || !ck.available;
    document.getElementById('su-check-btn').disabled = anyRunning;
    if (chSel) chSel.disabled = anyRunning;
    if (autoChSel) autoChSel.disabled = anyRunning;
    const aptBtn = document.getElementById('su-apt-btn');
    if (aptBtn) aptBtn.disabled = anyRunning;
    const autoRunBtn = document.getElementById('su-auto-run-btn');
    if (autoRunBtn) autoRunBtn.disabled = anyRunning;
    // Older updaters do not say: then the update restarts Asterisk.
    const restart = ck.restart !== false;
    const rEl = document.getElementById('su-restart');
    if (rEl) {
        rEl.style.display = ck.available ? '' : 'none';
        rEl.style.color = restart ? 'var(--warning)' : 'var(--success)';
        rEl.textContent = restart ? SU_TEXT.restart_yes.replace('%s', ck.restart_reason || '') : SU_TEXT.restart_no;
    }
    const choice = document.getElementById('su-calls-choice');
    if (choice) choice.style.display = restart && !running ? '' : 'none';
    const waiting = document.getElementById('su-waiting');
    if (waiting) waiting.style.display = running && st.waiting_calls > 0 ? '' : 'none';
    window.SYSTEM_UPDATE_PAGE.restart = restart;
    const notesBox = document.getElementById('su-notes-box');
    if (notesBox) {
        document.getElementById('su-notes').textContent = ck.notes || '';
        notesBox.style.display = (ck.available && ck.notes) ? '' : 'none';
    }
    if (d.log) {
        const logEl = document.getElementById('su-log');
        logEl.textContent = d.log;
        logEl.scrollTop = logEl.scrollHeight;
    }
    const aptBox = document.getElementById('su-apt-box');
    if (aptBox && (aptSt.state || d.apt_log)) {
        aptBox.hidden = false;
        const aptStateEl = document.getElementById('su-apt-state');
        if (aptStateEl && aptSt.state) {
            const color = { running: 'var(--info, #0ea5e9)', done: 'var(--success)', failed: 'var(--danger)' }[aptSt.state] || 'inherit';
            aptStateEl.style.color = color;
            aptStateEl.textContent = (SU_TEXT[aptSt.state] || aptSt.state) + (aptSt.step ? ' — ' + aptSt.step : '');
        }
        if (d.apt_log) {
            const aptLogEl = document.getElementById('su-apt-log');
            aptLogEl.textContent = d.apt_log;
            aptLogEl.scrollTop = aptLogEl.scrollHeight;
        }
    }
    const rebootAlert = document.getElementById('su-reboot-alert');
    if (rebootAlert) {
        rebootAlert.hidden = !(rbReq || rbActive);
    }
    const rebootText = document.getElementById('su-reboot-alert-text');
    if (rebootText) {
        rebootText.textContent = rbSt.state === 'rebooting' ? (SU_TEXT.rebooting || '') : (SU_TEXT.reboot_required || '');
    }
    const rebootPkgs = document.getElementById('su-reboot-pkgs');
    if (rebootPkgs) {
        const pkgs = Array.isArray(d.reboot_packages) ? d.reboot_packages : [];
        rebootPkgs.hidden = pkgs.length === 0;
        rebootPkgs.textContent = pkgs.length ? ('(' + pkgs.join(', ') + ')') : '';
    }
    const rebootBadge = document.getElementById('su-reboot-sched-badge');
    if (rebootBadge) {
        const label = suFormatRebootSchedule(d.reboot_policy);
        rebootBadge.hidden = !label;
        rebootBadge.textContent = label ? (SU_TEXT.reboot_badge || 'Auto reboot: %s').replace('%s', label) : '';
    }
    const rebootNowBtn = document.getElementById('su-reboot-now-btn');
    if (rebootNowBtn) {
        rebootNowBtn.disabled = anyRunning || !rbReq;
    }
    const rebootStateEl = document.getElementById('su-reboot-state');
    if (rebootStateEl) {
        if (rbSt.state) {
            const color = { waiting: 'var(--info, #0ea5e9)', rebooting: 'var(--warning)', deferred: 'var(--warning)', failed: 'var(--danger)' }[rbSt.state] || 'inherit';
            rebootStateEl.hidden = false;
            rebootStateEl.style.color = color;
            rebootStateEl.textContent = (SU_TEXT[rbSt.state] || rbSt.state) + (rbSt.step ? ' — ' + rbSt.step : '');
        } else {
            rebootStateEl.hidden = true;
            rebootStateEl.textContent = '';
        }
    }
    const autoStateEl = document.getElementById('su-auto-state');
    if (autoStateEl && autoSt.state) {
        const color = { running: 'var(--info, #0ea5e9)', done: 'var(--success)', failed: 'var(--danger)', deferred: 'var(--warning)' }[autoSt.state] || 'inherit';
        autoStateEl.style.color = color;
        autoStateEl.textContent = (SU_TEXT[autoSt.state] || autoSt.state) + (autoSt.step ? ' — ' + autoSt.step : '');
    }
    const autoLogBox = document.getElementById('su-auto-log-box');
    if (autoLogBox && (autoSt.state || d.auto_log)) {
        autoLogBox.hidden = false;
        if (d.auto_log) {
            const autoLogEl = document.getElementById('su-auto-log');
            autoLogEl.textContent = d.auto_log;
            autoLogEl.scrollTop = autoLogEl.scrollHeight;
        }
    }
    if (anyRunning || window.SYSTEM_UPDATE_PAGE.rebooting) suPoll(); else suStopPoll();
}

function suRefresh() {
    if (!document.getElementById('su-current')) {
        suStopPoll();
        return Promise.resolve();
    }
    // The update restarts Apache: requests may fail meanwhile, polling just continues.
    return fetch('/api/system_update.php?action=status', { cache: 'no-store' })
        .then(r => r.json()).then(suRender).catch(() => {});
}
function suPoll() { if (!suPollTimer) suPollTimer = setInterval(suRefresh, 3000); }
function suStopPoll() { if (suPollTimer) { clearInterval(suPollTimer); suPollTimer = null; } }

function suSetChannel(newChannel) {
    const prev = window.SYSTEM_UPDATE_PAGE.channel || 'stable';
    const chSel = document.getElementById('su-channel');
    const autoChSel = document.getElementById('su-auto-channel');
    if (newChannel === prev) return;
    if (newChannel === 'next' && !confirm(SU_TEXT.channel_confirm_next)) {
        if (chSel) chSel.value = prev;
        if (autoChSel) autoChSel.value = prev;
        return;
    }
    const checkBtn = document.getElementById('su-check-btn');
    const startBtn = document.getElementById('su-start-btn');
    const wasStartDisabled = startBtn ? startBtn.disabled : false;
    if (chSel) chSel.disabled = true;
    if (autoChSel) autoChSel.disabled = true;
    if (checkBtn) checkBtn.disabled = true;
    if (startBtn) startBtn.disabled = true;
    let channelChanged = false;
    suPost('set_channel', { channel: newChannel }).then(res => {
        if (!res.success) {
            if (chSel) chSel.value = prev;
            if (autoChSel) autoChSel.value = prev;
            suToast(res.error || SU_TEXT.channel_invalid, 'error');
            return;
        }
        channelChanged = true;
        window.SYSTEM_UPDATE_PAGE.channel = res.channel || newChannel;
        suToast(res.check_warning ? (res.message + ' (' + res.check_warning + ')') : (res.message || SU_TEXT.channel_saved), res.check_warning ? 'warning' : 'success');
        suRefresh();
    }).catch(() => {
        if (chSel) chSel.value = prev;
        if (autoChSel) autoChSel.value = prev;
        suToast(SU_TEXT.unreachable, 'error');
    }).finally(() => {
        if (chSel) chSel.disabled = false;
        if (autoChSel) autoChSel.disabled = false;
        if (checkBtn) checkBtn.disabled = false;
        if (startBtn && !channelChanged) startBtn.disabled = wasStartDisabled;
    });
}

function suCheck() {
    const btn = document.getElementById('su-check-btn');
    btn.disabled = true;
    suPost('check').then(res => {
        btn.disabled = false;
        if (!res.success) { suToast(res.error || SU_TEXT.unreachable, 'error'); return; }
        if (!res.check.available) suToast(SU_TEXT.up_to_date, 'success');
        suRefresh();
    }).catch(() => { btn.disabled = false; suToast(SU_TEXT.unreachable, 'error'); });
}

function suStart() {
    const target = document.getElementById('su-latest').textContent;
    const restart = window.SYSTEM_UPDATE_PAGE.restart !== false;
    if (!confirm((restart ? SU_TEXT.confirm : SU_TEXT.confirm_no_restart).replace('%s', target))) return;
    const picked = document.querySelector('input[name="su-calls"]:checked');
    suPost('start', { calls: picked ? picked.value : 'wait' }).then(res => {
        if (!res.success) { suToast(res.error, 'error'); return; }
        suPoll();
        setTimeout(suRefresh, 1500);
    });
}

function suWhileWaiting(action) {
    if (action === 'end_calls' && !confirm(SU_TEXT.confirm_end_calls)) return;
    suPost(action).then(res => {
        if (!res.success) { suToast(res.error, 'error'); return; }
        setTimeout(suRefresh, 1500);
    });
}

function suRebootNow() {
    if (!confirm(SU_TEXT.reboot_confirm)) return;
    const btn = document.getElementById('su-reboot-now-btn');
    if (btn) btn.disabled = true;
    suPost('reboot_now').then(res => {
        if (!res.success) {
            if (btn) btn.disabled = false;
            suToast(res.error || SU_TEXT.reboot_failed, 'error');
            return;
        }
        window.SYSTEM_UPDATE_PAGE.rebooting = true;
        suToast(res.message || SU_TEXT.reboot_started, 'warning');
        const rebootText = document.getElementById('su-reboot-alert-text');
        if (rebootText) rebootText.textContent = SU_TEXT.rebooting || '';
        suPoll();
    }).catch(() => {
        if (btn) btn.disabled = false;
        suToast(SU_TEXT.unreachable, 'error');
    });
}

function suAptUpgrade() {
    if (!confirm(SU_TEXT.confirm_apt)) return;
    const btn = document.getElementById('su-apt-btn');
    if (btn) btn.disabled = true;
    suPost('apt_upgrade').then(res => {
        if (!res.success) {
            if (btn) btn.disabled = false;
            suToast(res.error || SU_TEXT.unreachable, 'error');
            return;
        }
        suToast(SU_TEXT.apt_started, 'success');
        const aptBox = document.getElementById('su-apt-box');
        if (aptBox) aptBox.hidden = false;
        suPoll();
        setTimeout(suRefresh, 1500);
    }).catch(() => { if (btn) btn.disabled = false; suToast(SU_TEXT.unreachable, 'error'); });
}

(function () {
    const l = document.getElementById('su-log'); if (l) l.scrollTop = l.scrollHeight;
    const a = document.getElementById('su-apt-log'); if (a) a.scrollTop = a.scrollHeight;
    const au = document.getElementById('su-auto-log'); if (au) au.scrollTop = au.scrollHeight;

    const freqSel = document.getElementById('su-frequency');
    if (freqSel) {
        freqSel.addEventListener('change', function (event) {
            const wk = document.getElementById('su-weekday-group');
            const md = document.getElementById('su-monthday-group');
            if (wk) wk.hidden = event.target.value !== 'weekly';
            if (md) md.hidden = event.target.value !== 'monthly';
        });
    }

    ['su-channel', 'su-auto-channel'].forEach(function (id) {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('change', function (event) {
                suSetChannel(event.target.value);
            });
        }
    });

    const policyForm = document.getElementById('su-policy-form');
    if (policyForm) {
        policyForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const timeParts = (document.getElementById('su-time')?.value || '03:30').split(':');
            const payload = {
                frequency: document.getElementById('su-frequency')?.value || 'disabled',
                hour: timeParts[0] || '3',
                minute: timeParts[1] || '30',
                weekday: document.getElementById('su-weekday')?.value || '0',
                monthday: document.getElementById('su-monthday')?.value || '1',
                calls_policy: document.getElementById('su-calls-policy')?.value || 'skip',
                update_os: document.getElementById('su-update-os')?.checked ? '1' : '0',
                update_aipbx: document.getElementById('su-update-aipbx')?.checked ? '1' : '0',
                update_plugins: document.getElementById('su-update-plugins')?.checked ? '1' : '0',
                auto_reload: document.getElementById('su-auto-reload')?.checked ? '1' : '0'
            };
            const saveBtn = policyForm.querySelector('button[type="submit"]');
            if (saveBtn) saveBtn.disabled = true;
            suPost('save_policy', payload).then(res => {
                suToast(res.success ? (res.message || SU_TEXT.policy_saved) : (res.error || SU_TEXT.policy_invalid), res.success ? 'success' : 'error');
            }).catch(() => {
                suToast(SU_TEXT.policy_invalid, 'error');
            }).finally(() => {
                if (saveBtn) saveBtn.disabled = false;
            });
        });
    }

    const autoRunBtn = document.getElementById('su-auto-run-btn');
    if (autoRunBtn) {
        autoRunBtn.addEventListener('click', function () {
            if (!confirm(SU_TEXT.confirm_auto_run)) return;
            autoRunBtn.disabled = true;
            suPost('auto_run').then(res => {
                if (!res.success) {
                    autoRunBtn.disabled = false;
                    suToast(res.error || SU_TEXT.unreachable, 'error');
                    return;
                }
                suToast(res.message || SU_TEXT.auto_started, 'success');
                const box = document.getElementById('su-auto-log-box');
                if (box) box.hidden = false;
                suPoll();
                setTimeout(suRefresh, 1500);
            }).catch(() => {
                autoRunBtn.disabled = false;
                suToast(SU_TEXT.unreachable, 'error');
            });
        });
    }

    const rbModeSel = document.getElementById('su-reboot-mode');
    if (rbModeSel) {
        rbModeSel.addEventListener('change', function (event) {
            const v = event.target.value;
            const timeGrp = document.getElementById('su-reboot-time-group');
            const wkGrp = document.getElementById('su-reboot-weekday-group');
            const callsGrp = document.getElementById('su-reboot-calls-group');
            if (timeGrp) timeGrp.hidden = v === 'disabled';
            if (wkGrp) wkGrp.hidden = v !== 'weekly';
            if (callsGrp) callsGrp.hidden = v === 'disabled';
        });
    }

    const rbPolicyForm = document.getElementById('su-reboot-policy-form');
    if (rbPolicyForm) {
        rbPolicyForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const timeParts = (document.getElementById('su-reboot-time')?.value || '04:00').split(':');
            const payload = {
                mode: document.getElementById('su-reboot-mode')?.value || 'disabled',
                hour: timeParts[0] || '4',
                minute: timeParts[1] || '0',
                weekday: document.getElementById('su-reboot-weekday')?.value || '0',
                calls_policy: document.getElementById('su-reboot-calls-policy')?.value || 'skip'
            };
            const saveBtn = rbPolicyForm.querySelector('button[type="submit"]');
            if (saveBtn) saveBtn.disabled = true;
            suPost('save_reboot_policy', payload).then(res => {
                suToast(res.success ? (res.message || SU_TEXT.reboot_policy_saved) : (res.error || SU_TEXT.reboot_policy_invalid), res.success ? 'success' : 'error');
                if (res.success) suRefresh();
            }).catch(() => {
                suToast(SU_TEXT.reboot_policy_invalid, 'error');
            }).finally(() => {
                if (saveBtn) saveBtn.disabled = false;
            });
        });
    }

    if (typeof window.registerSpaCleanup === 'function') {
        window.registerSpaCleanup(suStopPoll);
    }
})();
if (SU_PAGE.running || SU_PAGE.apt_running || SU_PAGE.auto_running || SU_PAGE.rebooting) suPoll();
