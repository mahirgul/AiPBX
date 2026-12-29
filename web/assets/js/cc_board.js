/* Page script of templates/views/cc_board/index.php */

var CAN_SPY = window.CC_BOARD_CAN_SPY;

// Same rule as PHP formatPct(): one decimal, trailing zero trimmed, sign position from the language.
function fmtPct(v) {
    var n = Number(v);
    if (!isFinite(n)) n = 0;
    var txt = (Math.round(n * 10) / 10).toString().replace('.', window.CC_BOARD_PCT_DEC || '.');
    return String(window.CC_BOARD_PCT_FMT || '%s%%').replace('%%', '\u0000').replace('%s', txt).replace('\u0000', '%');
}
var boardState;
var ccBoardLayout = null;
var BOARD_PAGE_SIZE = 10;
var boardCache = { waiting: [], agents: [], qa: [], queueFilter: 'ALL' };
var boardPager = { waiting: 1, agents: 1, qa: 1 };
var boardSearch = { waiting: '', agents: '', qa: '' };

function paginateBoardRows(kind, rows) {
    const total = rows.length;
    const totalPages = Math.max(1, Math.ceil(total / BOARD_PAGE_SIZE));
    const cur = Math.max(1, Math.min(totalPages, boardPager[kind] || 1));
    boardPager[kind] = cur;
    const wrap = document.getElementById('board-' + kind + '-pager');
    if (wrap) wrap.classList.toggle('op-hidden', total <= BOARD_PAGE_SIZE);
    const info = document.getElementById('board-' + kind + '-page-info');
    if (info) info.textContent = cur + ' / ' + totalPages;
    const prev = document.getElementById('board-' + kind + '-prev');
    if (prev) prev.disabled = cur <= 1;
    const next = document.getElementById('board-' + kind + '-next');
    if (next) next.disabled = cur >= totalPages;
    const start = (cur - 1) * BOARD_PAGE_SIZE;
    return rows.slice(start, start + BOARD_PAGE_SIZE);
}

function setBoardSearch(kind, val) {
    boardSearch[kind] = String(val || '').trim().toLowerCase();
    boardPager[kind] = 1;
    if (kind === 'waiting') renderWaitingCalls(boardCache.waiting, boardCache.queueFilter);
    else if (kind === 'agents') renderAgentsStatus(boardCache.agents, boardCache.queueFilter);
    else if (kind === 'qa') renderBoardQa(boardCache.qa);
}

function moveBoardPage(kind, delta) {
    boardPager[kind] = Math.max(1, (boardPager[kind] || 1) + Number(delta || 0));
    if (kind === 'waiting') renderWaitingCalls(boardCache.waiting, boardCache.queueFilter);
    else if (kind === 'agents') renderAgentsStatus(boardCache.agents, boardCache.queueFilter);
    else if (kind === 'qa') renderBoardQa(boardCache.qa);
}

function ensureBoardLayout() {
    if (!ccBoardLayout && window.CardGridLayout) {
        ccBoardLayout = window.CardGridLayout.create({
            storageKey: 'aipbx_cc_board_layout_v3',
            gridId: 'cc-board-cards',
            modalId: 'ccBoardLayoutModal',
            colsWrapId: 'cc-board-layout-cols',
            listId: 'cc-board-order-list',
            defaultCols: 4,
            defaultOrder: [
                'kpi_waiting', 'kpi_answered', 'kpi_missed', 'kpi_abandoned',
                'kpi_avg_wait', 'kpi_avg_talk', 'kpi_agents', 'kpi_sla',
                'waiting_calls', 'agents', 'qa_review'
            ],
            defaultSpans: {
                kpi_waiting: 1, kpi_answered: 1, kpi_missed: 1, kpi_abandoned: 1,
                kpi_avg_wait: 1, kpi_avg_talk: 1, kpi_agents: 1, kpi_sla: 1,
                waiting_calls: 4, agents: 4, qa_review: 4
            },
            onSave: () => loadAllBoardData()
        });
    }
    return ccBoardLayout;
}

function openCcBoardLayoutModal() {
    const l = ensureBoardLayout();
    if (l) l.openModal();
}

function closeCcBoardLayoutModal() {
    const l = ensureBoardLayout();
    if (l) l.closeModal();
}

function saveCcBoardLayoutModal() {
    const l = ensureBoardLayout();
    if (l) l.saveModal();
}

function resetCcBoardLayoutModal() {
    const l = ensureBoardLayout();
    if (l) l.resetModal();
}

function openBoardSlaModal() {
    const input = document.getElementById('board-sla-input');
    const current = document.getElementById('board-sla-threshold');
    if (input && current) {
        const parsed = parseInt(current.textContent || '20', 10);
        input.value = isFinite(parsed) && parsed >= 5 && parsed <= 300 ? String(parsed) : '20';
    }
    UIHelper.openOverlayModal('ccBoardSlaModal');
    if (input) input.focus();
}

function closeBoardSlaModal() {
    UIHelper.closeOverlayModal('ccBoardSlaModal');
}

function saveBoardSlaThreshold(ev) {
    if (ev) ev.preventDefault();
    const input = document.getElementById('board-sla-input');
    const btn = document.getElementById('board-sla-save-btn');
    if (!input) return;
    const val = parseInt(input.value, 10);
    if (!isFinite(val) || val < 5 || val > 300) {
        if (window.showFooterToast) window.showFooterToast(__('js.cc.err_sla_range', 5, 300), 'error');
        return;
    }
    if (btn) btn.disabled = true;
    UIHelper.ccPost('set_sla_threshold', { sla_threshold: String(val) })
        .then(data => {
            if (!data || !data.success) {
                if (window.showFooterToast) window.showFooterToast((data && data.error) || __('js.cc.action_failed'), 'error');
                return;
            }
            const threshEl = document.getElementById('board-sla-threshold');
            if (threshEl) threshEl.innerText = String(data.sla_threshold);
            closeBoardSlaModal();
            if (window.showFooterToast) window.showFooterToast(data.message || '', 'success');
            if (boardState) boardState.historyAt = 0;
            loadAllBoardData();
        })
        .catch(() => {
            if (window.showFooterToast) window.showFooterToast(__('js.cc.action_failed'), 'error');
        })
        .finally(() => {
            if (btn) btn.disabled = false;
        });
}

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
            const agTotVal = Math.max(Number(data.agents_total || 0), Number(data.agents_logged_in || 0));
            const agAvailVal = Math.max(0, Number(data.agents_available || 0));
            const agInactVal = Math.max(0, agTotVal - agAvailVal);
            const agTotEl = document.getElementById('board-agents-total');
            if (agTotEl) agTotEl.innerText = agTotVal;
            const agAvailEl = document.getElementById('board-agents-available');
            if (agAvailEl) agAvailEl.innerText = agAvailVal;
            const agInactEl = document.getElementById('board-agents-inactive');
            if (agInactEl) agInactEl.innerText = agInactVal;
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
            if (slaPctEl) slaPctEl.innerText = fmtPct(data.sla_pct);
            const slaThreshEl = document.getElementById('board-sla-threshold');
            if (slaThreshEl) slaThreshEl.innerText = data.sla_threshold;

            const ansRateEl = document.getElementById('board-answered-rate');
            if (ansRateEl) ansRateEl.innerText = fmtPct(data.answered_rate);
            const misRateEl = document.getElementById('board-missed-rate');
            if (misRateEl) misRateEl.innerText = data.missed_rate;
            const abRateEl = document.getElementById('board-abandon-rate');
            if (abRateEl) abRateEl.innerText = fmtPct(data.abandon_rate);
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
    boardCache.waiting = calls || [];
    boardCache.queueFilter = queueFilter || 'ALL';

    let filtered = boardCache.waiting;
    if (queueFilter && queueFilter !== 'ALL') {
        filtered = filtered.filter(c => c.queue === queueFilter);
    }
    if (boardSearch.waiting) {
        const q = boardSearch.waiting;
        filtered = filtered.filter(c =>
            String(c.caller || '').toLowerCase().includes(q) ||
            String(c.queue_title || c.queue || '').toLowerCase().includes(q)
        );
    }

    if (badge) badge.innerText = __('js.cc.waiting_count', filtered.length);
    const pageRows = paginateBoardRows('waiting', filtered);

    if (!pageRows.length) {
        tbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted u-p-24"><i class="fas fa-check-circle u-success u-mr-6"></i> ' + __('js.cc.no_waiting_queues') + '</td></tr>';
        return;
    }

    let html = '';
    pageRows.forEach(c => {
        html += `
            <tr>
                <td class="u-fw-700 u-text-main u-fs-13">
                    <i class="fas fa-phone-alt u-danger u-mr-6"></i> ${escapeHtml(c.caller)}
                </td>
                <td><span class="badge badge-info">${escapeHtml(c.queue_title || c.queue)}</span></td>
                <td class="u-fw-700 u-warning u-mono"><span ${UIHelper.ccTimerAttrs(c.wait_time)}>${escapeHtml(c.wait_time)}</span> ${__('js.common.sec')}</td>
                <td class="text-right">
                    <button class="btn btn-success btn-sm u-fw-600 u-p-4-8 u-fs-12" onclick="pickupCall('${escapeJsAttr(c.channel)}')">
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
    boardCache.agents = agents || [];
    boardCache.queueFilter = queueFilter || 'ALL';

    let filtered = boardCache.agents;
    if (queueFilter && queueFilter !== 'ALL') {
        filtered = filtered.filter(a => (a.queues || []).includes(queueFilter));
    }
    if (boardSearch.agents) {
        const q = boardSearch.agents;
        filtered = filtered.filter(a =>
            String(a.extension || '').toLowerCase().includes(q) ||
            String(a.full_name || a.name || '').toLowerCase().includes(q) ||
            String(a.queue_title || a.queue_name || '').toLowerCase().includes(q) ||
            String(a.pause_reason_label || a.pause_reason || '').toLowerCase().includes(q) ||
            String(a.pause_reason || '').toLowerCase().includes(q)
        );
    }

    if (countBadge) countBadge.innerText = filtered.length + ' Temsilci';
    const pageRows = paginateBoardRows('agents', filtered);

    if (!pageRows.length) {
        tbody.innerHTML = '<tr><td colspan="' + (CAN_SPY ? 5 : 4) + '" class="text-center text-muted u-p-24"><i class="fas fa-info-circle u-mr-6"></i> ' + __('js.cc.no_agents') + '</td></tr>';
        return;
    }

    let html = '';
    pageRows.forEach(a => {
        let statusBadge = '<span class="badge badge-secondary">' + __('js.cc.offline') + '</span>';
        let detail = '-';

        if (a.is_in_call) {
            statusBadge = '<span class="badge badge-danger"><i class="fas fa-phone"></i> ' + __('js.cc.in_call') + '</span>';
            const partner = a.connected_number || a.call_partner;
            const dur = a.duration_formatted ? ` <span class="badge badge-secondary u-mono u-fs-10 u-ml-4" ${UIHelper.ccTimerAttrs(a.duration_formatted)}>${escapeHtml(a.duration_formatted)}</span>` : '';
            detail = partner ? `<span class="u-danger u-fw-700"><i class="fas fa-phone-volume"></i> ${escapeHtml(partner)}</span>${dur}` : __('js.cc.in_call');
        } else if (a.is_ringing) {
            // The phone is ringing: the call has not started yet, no listen buttons.
            statusBadge = '<span class="badge badge-info"><i class="fas fa-bell"></i> ' + __('js.cc.ringing') + '</span>';
            detail = '<span class="cc-agent-ringing">' + __('js.cc.call_ringing') + '</span>';
        } else if (a.is_paused) {
            statusBadge = '<span class="badge badge-warning"><i class="fas fa-pause"></i> ' + __('js.cc.paused') + '</span>';
            detail = `<span class="u-warning u-fw-600">${escapeHtml(a.pause_reason_label || a.pause_reason || __('js.cc.break'))}</span>`;
            if (a.pause_duration) detail += ` (<span ${UIHelper.ccTimerAttrs(a.pause_duration)}>${escapeHtml(a.pause_duration)}</span>)`;
        } else if (a.is_logged_in) {
            statusBadge = '<span class="badge badge-success"><i class="fas fa-check"></i> ' + __('js.cc.idle') + '</span>';
            detail = '<span class="u-success u-fw-500">' + __('js.cc.waiting_for_call') + '</span>';
        }

        let actions = '';
        if (CAN_SPY && a.is_in_call) {
            const ext = escapeJsAttr(a.extension);
            actions = `
                <div class="u-d-inline-flex u-gap-4">
                    <button class="btn btn-outline-info btn-sm u-p-2-8 u-fs-11" onclick="spyCall('${ext}', 'spy')" title="${__('js.cc.spy_title')}"><i class="fas fa-headphones"></i> ${__('js.cc.spy')}</button>
                    <button class="btn btn-outline-warning btn-sm u-p-2-8 u-fs-11" onclick="spyCall('${ext}', 'whisper')" title="${__('js.cc.whisper_title')}"><i class="fas fa-comment-dots"></i> ${__('js.cc.whisper')}</button>
                    <button class="btn btn-outline-danger btn-sm u-p-2-8 u-fs-11" onclick="spyCall('${ext}', 'barge')" title="${__('js.cc.barge_title')}"><i class="fas fa-users"></i> ${__('js.cc.barge')}</button>
                </div>`;
        }

        const qLabel = a.queue_title || a.queue_name || '-';
        const extTip = a.extension ? ` data-tip="${escapeHtml(a.extension)}" data-tip-tap="1"` : '';
        html += `
            <tr>
                <td class="u-fw-600"><span${extTip}>${escapeHtml(a.full_name || a.extension)}</span></td>
                <td><span class="badge badge-info">${escapeHtml(qLabel)}</span></td>
                <td class="u-nowrap">${statusBadge}</td>
                <td class="u-fs-12">${detail}</td>
                ${CAN_SPY ? `<td class="text-right u-nowrap">${actions}</td>` : ''}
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
    const layout = ensureBoardLayout();
    if (layout) layout.apply();
    clearTimeout(boardState?.timer);
    const state = {root, failures: 0, loading: false, queued: false, timer: null, filter: '', historyAt: 0};
    boardState = state;
    state.live = UIHelper.watchCcLive(root, loadAllBoardData);
    if (typeof window.registerSpaCleanup === 'function') {
        window.registerSpaCleanup(() => {
            clearTimeout(state.timer);
            state.timer = null;
        });
    }

    loadAllBoardData();

    if (!window._ccBoardVisibilityBound) {
        window._ccBoardVisibilityBound = true;
        // Back in front: show the current state at once instead of waiting for the slow turn of a hidden tab.
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) loadAllBoardData();
        });
    }
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
    initUnifiedBoardPage();
} else {
    document.addEventListener('DOMContentLoaded', initUnifiedBoardPage);
}
if (!window._ccBoardSpaBound) {
    window._ccBoardSpaBound = true;
    document.addEventListener('spa:pageLoaded', initUnifiedBoardPage);
}

/** Call quality review per agent: the card stays hidden while no call was reviewed. */
function renderBoardQa(rows) {
    const card = document.getElementById('board-qa-card');
    const tbody = document.getElementById('board-qa-tbody');
    if (!card || !tbody) return;
    boardCache.qa = rows || [];
    card.classList.toggle('op-hidden', !boardCache.qa.length);
    let filtered = boardCache.qa;
    if (boardSearch.qa) {
        const q = boardSearch.qa;
        filtered = filtered.filter(r =>
            String(r.extension || '').toLowerCase().includes(q) ||
            String(r.name || '').toLowerCase().includes(q)
        );
    }
    const pageRows = paginateBoardRows('qa', filtered);
    tbody.innerHTML = '';
    pageRows.forEach(r => {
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
        [r.resolved_pct === null ? '—' : fmtPct(r.resolved_pct), String(r.negative)].forEach(v => {
            const td = document.createElement('td');
            td.textContent = v;
            tr.appendChild(td);
        });
        tbody.appendChild(tr);
    });
    const l = ensureBoardLayout();
    if (l) l.scheduleMasonry();
}
