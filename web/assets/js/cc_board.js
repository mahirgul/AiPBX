/* Page script of templates/views/cc_board/index.php */

var CAN_SPY = window.CC_BOARD_CAN_SPY;
var boardState;
var boardVisibilityBound = false;
var boardUnifiedClockTimer = null;

function formatBoardSeconds(secs) {
    secs = Math.max(0, parseInt(secs, 10) || 0);
    const m = Math.floor(secs / 60);
    const s = secs % 60;
    return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
}

function fetchBoardData(state) {
    const qFilterEl = document.getElementById('board-queue-filter');
    const rFilterEl = document.getElementById('board-range-filter');
    if (!qFilterEl || !rFilterEl) return;

    const queueFilter = qFilterEl.value;
    const rangeFilter = rFilterEl.value;
    const current = () => state.root.isConnected && qFilterEl.value === queueFilter && rFilterEl.value === rangeFilter;
    const filter = JSON.stringify([queueFilter, rangeFilter]);
    const full = !state.live() || state.filter !== filter || Date.now() - state.historyAt >= 25000;
    const icon = document.getElementById('board-refresh-icon');
    if (icon) icon.classList.add('fa-spin');

    // 1. Board KPI statistics
    const p1 = UIHelper.ccGet('get_board_stats', '&queue=' + encodeURIComponent(queueFilter) + '&range=' + encodeURIComponent(rangeFilter) + (full ? '' : '&live_only=1'))
        .then(data => {
            if (!data || !data.success) throw new Error('Board statistics request failed');
            if (!current()) return;

            const waitEl = document.getElementById('board-waiting-calls');
            if (waitEl) {
                waitEl.innerText = data.waiting_calls;
                waitEl.style.color = (parseInt(data.waiting_calls, 10) > 0) ? 'var(--danger)' : 'var(--text-main)';
            }
            const agLogEl = document.getElementById('board-agents-logged-in');
            if (agLogEl) agLogEl.innerText = data.agents_logged_in;
            const agTotEl = document.getElementById('board-agents-total');
            if (agTotEl) agTotEl.innerText = data.agents_total;
            const agAvailEl = document.getElementById('board-agents-available');
            if (agAvailEl) agAvailEl.innerText = data.agents_available;
            const actCallEl = document.getElementById('board-active-calls');
            if (actCallEl) actCallEl.innerText = data.active_calls;

            if (!full) return;
            state.filter = filter;
            state.historyAt = Date.now();
            const avgWaitEl = document.getElementById('board-avg-wait');
            if (avgWaitEl) avgWaitEl.innerText = formatBoardSeconds(data.avg_wait);
            const avgTalkEl = document.getElementById('board-avg-talk');
            if (avgTalkEl) avgTalkEl.innerText = formatBoardSeconds(data.avg_talk);
            const maxWaitEl = document.getElementById('board-max-wait');
            if (maxWaitEl) maxWaitEl.innerText = formatBoardSeconds(data.max_wait);

            const missedEl = document.getElementById('board-missed-calls');
            if (missedEl) missedEl.innerText = data.missed_calls;
            const abanEl = document.getElementById('board-abandoned-calls');
            if (abanEl) abanEl.innerText = data.abandoned_calls;
            const ansEl = document.getElementById('board-answered-calls');
            if (ansEl) ansEl.innerText = data.answered_calls;
            const totEl = document.getElementById('board-total-calls');
            if (totEl) totEl.innerText = data.total_calls;

            const slaPctEl = document.getElementById('board-sla-pct');
            if (slaPctEl) slaPctEl.innerText = data.sla_pct;
            const slaThreshEl = document.getElementById('board-sla-threshold');
            if (slaThreshEl) slaThreshEl.innerText = data.sla_threshold;

            const ansRateEl = document.getElementById('board-answered-rate');
            if (ansRateEl) ansRateEl.innerText = data.answered_rate;
            const misRateEl = document.getElementById('board-missed-rate');
            if (misRateEl) misRateEl.innerText = data.missed_rate;
            const abRateEl = document.getElementById('board-abandon-rate');
            if (abRateEl) abRateEl.innerText = data.abandon_rate;
            renderBoardQa(data.qa_agents || []);
        });

    // 2. Live waiting calls
    const p2 = fetch('/api/cc.php?action=get_live_calls')
        .then(res => res.json())
        .then(data => {
            if (!data || !data.success) throw new Error('Live calls request failed');
            if (current()) renderWaitingCalls(data.calls || [], queueFilter);
        });

    // 3. Live agent states
    const p3 = fetch('/api/cc.php?action=get_supervisor_agents')
        .then(res => res.json())
        .then(data => {
            if (!data || !data.success) throw new Error('Agent states request failed');
            if (current()) renderAgentsStatus(data.agents || [], queueFilter);
        });

    return Promise.allSettled([p1, p2, p3]).then(results => results.every(result => result.status === 'fulfilled')).finally(() => {
        if (icon) icon.classList.remove('fa-spin');
    });
}

function renderWaitingCalls(calls, queueFilter) {
    const tbody = document.getElementById('sup-waiting-calls-tbody');
    const badge = document.getElementById('waiting-badge');
    if (!tbody) return;

    let filtered = calls;
    if (queueFilter && queueFilter !== 'ALL') {
        filtered = calls.filter(c => c.queue === queueFilter);
    }

    if (badge) badge.innerText = __('js.cc.waiting_count', filtered.length);

    if (!filtered || filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted u-p-24"><i class="fas fa-check-circle" style="color: var(--success); margin-right: 6px;"></i> ' + __('js.cc.no_waiting_queues') + '</td></tr>';
        return;
    }

    let html = '';
    filtered.forEach(c => {
        html += `
            <tr>
                <td style="font-weight: 700; color: var(--text-main); font-size: 13px;">
                    <i class="fas fa-phone-alt" style="color: var(--danger); margin-right: 6px;"></i> ${escapeHtml(c.caller)}
                </td>
                <td><span class="badge badge-info">${escapeHtml(c.queue_title || c.queue)}</span></td>
                <td style="font-weight: 700; color: var(--warning); font-family: monospace;"><span ${UIHelper.ccTimerAttrs(c.wait_time)}>${escapeHtml(c.wait_time)}</span> ${__('js.common.sec')}</td>
                <td class="text-right">
                    <button class="btn btn-success btn-sm" onclick="pickupCall('${escapeJsAttr(c.channel)}')" style="font-weight: 600; padding: 4px 8px; font-size: 12px;">
                        <i class="fas fa-hand-holding-medical"></i> ${__('js.cc.pickup')}
                    </button>
                </td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderAgentsStatus(agents, queueFilter) {
    const tbody = document.getElementById('sup-agents-tbody');
    const countBadge = document.getElementById('agents-count-badge');
    if (!tbody) return;

    let filtered = agents;
    if (queueFilter && queueFilter !== 'ALL') {
        filtered = agents.filter(a => (a.queues || []).includes(queueFilter));
    }

    if (countBadge) countBadge.innerText = filtered.length + ' Temsilci';

    if (!filtered || filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="' + (CAN_SPY ? 5 : 4) + '" class="text-center text-muted u-p-24"><i class="fas fa-info-circle" style="margin-right: 6px;"></i> ' + __('js.cc.no_agents') + '</td></tr>';
        return;
    }

    let html = '';
    filtered.forEach(a => {
        let statusBadge = '<span class="badge badge-secondary">' + __('js.cc.offline') + '</span>';
        let detail = '-';

        if (a.is_in_call) {
            statusBadge = '<span class="badge badge-danger"><i class="fas fa-phone"></i> ' + __('js.cc.in_call') + '</span>';
            const partner = a.connected_number || a.call_partner;
            const dur = a.duration_formatted ? ` <span class="badge badge-secondary" ${UIHelper.ccTimerAttrs(a.duration_formatted)} style="font-family: monospace; font-size: 10px; margin-left: 4px;">${escapeHtml(a.duration_formatted)}</span>` : '';
            detail = partner ? `<span style="color: var(--danger); font-weight: 700;"><i class="fas fa-phone-volume"></i> ${escapeHtml(partner)}</span>${dur}` : __('js.cc.in_call');
        } else if (a.is_ringing) {
            // The phone is ringing: the call has not started yet, no listen buttons.
            statusBadge = '<span class="badge badge-info"><i class="fas fa-bell"></i> ' + __('js.cc.ringing') + '</span>';
            detail = '<span style="color: var(--info, #0ea5e9); font-weight: 600;">' + __('js.cc.call_ringing') + '</span>';
        } else if (a.is_paused) {
            statusBadge = '<span class="badge badge-warning"><i class="fas fa-pause"></i> ' + __('js.cc.paused') + '</span>';
            detail = `<span class="u-warning u-fw-600">${escapeHtml(a.pause_reason || __('js.cc.break'))}</span>`;
            if (a.pause_duration) detail += ` (<span ${UIHelper.ccTimerAttrs(a.pause_duration)}>${escapeHtml(a.pause_duration)}</span>)`;
        } else if (a.is_logged_in) {
            statusBadge = '<span class="badge badge-success"><i class="fas fa-check"></i> ' + __('js.cc.idle') + '</span>';
            detail = '<span style="color: var(--success); font-weight: 500;">' + __('js.cc.waiting_for_call') + '</span>';
        }

        let actions = '';
        if (CAN_SPY && a.is_in_call) {
            const ext = escapeJsAttr(a.extension);
            actions = `
                <div style="display: inline-flex; gap: 4px;">
                    <button class="btn btn-outline-info btn-sm" onclick="spyCall('${ext}', 'spy')" title="${__('js.cc.spy_title')}" style="padding: 2px 8px; font-size: 11px;"><i class="fas fa-headphones"></i> ${__('js.cc.spy')}</button>
                    <button class="btn btn-outline-warning btn-sm" onclick="spyCall('${ext}', 'whisper')" title="${__('js.cc.whisper_title')}" style="padding: 2px 8px; font-size: 11px;"><i class="fas fa-comment-dots"></i> ${__('js.cc.whisper')}</button>
                    <button class="btn btn-outline-danger btn-sm" onclick="spyCall('${ext}', 'barge')" title="${__('js.cc.barge_title')}" style="padding: 2px 8px; font-size: 11px;"><i class="fas fa-users"></i> ${__('js.cc.barge')}</button>
                </div>`;
        }

        html += `
            <tr>
                <td style="font-weight: 700; font-family: monospace; color: var(--text-main); font-size: 13px;">${escapeHtml(a.extension)}</td>
                <td class="u-fw-600">${escapeHtml(a.full_name || a.extension)}</td>
                <td style="white-space: nowrap;">${statusBadge}</td>
                <td class="u-fs-12">${detail}</td>
                ${CAN_SPY ? `<td class="text-right" style="white-space: nowrap;">${actions}</td>` : ''}
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function spyCall(targetExt, mode) {
    const modeNames = { spy: __('js.cc.mode_spy'), whisper: __('js.cc.mode_whisper'), barge: __('js.cc.mode_barge') };
    if (!confirm(__('js.cc.spy_confirm', targetExt, modeNames[mode] || mode))) return;

    fetch('/api/cc.php?action=spy_call', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'csrf_token=' + encodeURIComponent(window.CSRF_TOKEN || '') + '&target_ext=' + encodeURIComponent(targetExt) + '&mode=' + encodeURIComponent(mode)
    })
    .then(res => res.json())
    .then(data => {
        if (window.showFooterToast) window.showFooterToast(data.success ? data.message : (data.error || __('js.cc.action_failed')), data.success ? 'success' : 'error');
    })
    .catch(e => { if (window.showFooterToast) window.showFooterToast('' + __('js.cc.request_failed') + '' + e, 'error'); });
}

function pickupCall(channel) {
    if (!confirm(__('js.cc.pickup_confirm'))) return;

    fetch('/api/cc.php?action=pickup_call', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'csrf_token=' + encodeURIComponent(window.CSRF_TOKEN || '') + '&channel=' + encodeURIComponent(channel)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            if (window.showFooterToast) window.showFooterToast(data.message, 'success');
            loadAllBoardData();
        } else {
            if (window.showFooterToast) window.showFooterToast(data.error || __('js.cc.pickup_failed'), 'error');
        }
    });
}

function updateBoardClock() {
    const now = new Date();
    const clockEl = document.getElementById('board-clock');
    const dayEl = document.getElementById('board-day');
    if (clockEl) {
        const hh = String(now.getHours()).padStart(2, '0');
        const mm = String(now.getMinutes()).padStart(2, '0');
        clockEl.innerText = hh + ':' + mm;
    }
    if (dayEl) {
        dayEl.innerText = now.toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'short' });
    }
}

function toggleBoardFullscreen() {
    const icon = document.getElementById('board-fullscreen-icon');
    if (!document.fullscreenElement) {
        document.documentElement.requestFullscreen().then(() => {
            if (icon) icon.className = 'fas fa-compress';
        }).catch(() => {});
    } else {
        document.exitFullscreen().then(() => {
            if (icon) icon.className = 'fas fa-expand';
        }).catch(() => {});
    }
}

async function loadAllBoardData() {
    const state = boardState;
    if (!state?.root.isConnected) return;
    clearTimeout(state.timer);
    if (state.loading) {
        state.queued = true;
        return;
    }
    state.loading = true;
    try {
        state.failures = await fetchBoardData(state) ? 0 : state.failures + 1;
    } catch (_) {
        state.failures++;
    } finally {
        state.loading = false;
        if (state !== boardState || !state.root.isConnected) return;
        const delay = state.queued ? 0 : UIHelper.pollDelay(state.failures, state.live() && state.failures === 0 ? 25000 : 5000);
        state.queued = false;
        state.timer = setTimeout(loadAllBoardData, delay);
    }
}

function initUnifiedBoardPage() {
    const root = document.getElementById('cc-board-root');
    if (!root || root === boardState?.root) return;
    clearTimeout(boardState?.timer);
    const state = {root, failures: 0, loading: false, queued: false, timer: null, filter: '', historyAt: 0};
    boardState = state;
    state.live = UIHelper.watchCcLive(root, loadAllBoardData);

    loadAllBoardData();
    updateBoardClock();

    if (!boardVisibilityBound) {
        boardVisibilityBound = true;
        // Back in front: show the current state at once instead of waiting for the slow turn of a hidden tab.
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) loadAllBoardData();
        });
    }

    if (boardUnifiedClockTimer) clearInterval(boardUnifiedClockTimer);
    boardUnifiedClockTimer = setInterval(() => {
        if (document.getElementById('cc-board-root')) {
            updateBoardClock();
        } else {
            clearInterval(boardUnifiedClockTimer);
        }
    }, 15000);
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
    initUnifiedBoardPage();
} else {
    document.addEventListener('DOMContentLoaded', initUnifiedBoardPage);
}
document.addEventListener('spa:pageLoaded', initUnifiedBoardPage);

/** Call quality review per agent: the card stays hidden while no call was reviewed. */
function renderBoardQa(rows) {
    const card = document.getElementById('board-qa-card');
    const tbody = document.getElementById('board-qa-tbody');
    if (!card || !tbody) return;
    card.style.display = rows.length ? '' : 'none';
    tbody.innerHTML = '';
    rows.forEach(r => {
        const tr = document.createElement('tr');
        const badge = r.avg >= 80 ? 'badge-success' : (r.avg >= 60 ? 'badge-warning' : 'badge-danger');
        [r.extension, r.name, String(r.calls)].forEach(v => {
            const td = document.createElement('td');
            td.textContent = v;
            tr.appendChild(td);
        });
        const avg = document.createElement('td');
        const b = document.createElement('span');
        b.className = 'badge ' + badge;
        b.textContent = String(r.avg);
        avg.appendChild(b);
        tr.appendChild(avg);
        [r.resolved_pct === null ? '—' : '%' + r.resolved_pct, String(r.negative)].forEach(v => {
            const td = document.createElement('td');
            td.textContent = v;
            tr.appendChild(td);
        });
        tbody.appendChild(tr);
    });
}
