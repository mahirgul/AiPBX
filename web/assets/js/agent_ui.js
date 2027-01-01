/**
 * Dedicated Agent UI Controller Module for /cc-agent
 * NOTE: when re-run by the SPA, a top-level `let` throws a redeclaration
 * SyntaxError; so `var` is used (it can be redeclared).
 */
var agentPageState;
var agentVisibilityBound;
var agentCdrPage = 1;
var agentCdrTotalPages = 1;
var ccAgentLayout = null;
var agentCdrById = {}; // id -> recent call shown, for plugin call actions

function renderAgentCallbacks(data) {
    const body = document.getElementById('callbacks-tbody');
    if (!body) return;
    body.innerHTML = (data.callbacks || []).map(row => `<tr>
        <td>${escapeHtml(row.queue_title)}</td><td>${escapeHtml(row.dial_number)}</td>
        <td>${escapeHtml(row.requested_at)}</td>
        <td>${Number(row.auto_attempts) || 0}</td>
        <td>${escapeHtml(row.last_auto_result ? __('js.agent.callback_result_' + row.last_auto_result) : '—')}
        ${row.last_auto_attempt_at ? `<br><small class="u-muted">${escapeHtml(row.last_auto_attempt_at)}</small>` : ''}</td>
        <td>${escapeHtml(!Number(row.automatic_enabled) ? '—' : (row.last_auto_result === 'customer_answered' && Number(row.calling) ? '—' : (Number(row.automatic_remaining) === 0 ?
            __('js.agent.callback_manual_only') : (row.next_auto_at && Number(row.calling) ?
                row.next_auto_at : __('js.agent.callback_waiting_agent')))))}</td>
        <td><button type="button" class="btn btn-primary btn-xs"
        ${Number(row.calling) ? 'disabled' : ''} onclick="callCallback(${Number(row.id)}, this)">
        <i class="fas fa-phone"></i> ${Number(row.calling) ? __('js.agent.callback_calling') : __('js.agent.callback_call')}</button></td>
        </tr>`).join('') || `<tr><td colspan="7">${escapeHtml(__('js.agent.callbacks_empty'))}</td></tr>`;
}

function callCallback(id, button) {
    button.disabled = true;
    UIHelper.ccPost('originate_callback', { callback_id: id }).then(data => {
        if (data.success) {
            if (window.notify) window.notify.success(data.message);
        } else if (window.notify) window.notify.error(data.error);
    }).catch(() => {
        if (window.notify) window.notify.error(__('js.agent.callback_failed'));
    }).finally(() => {
        button.disabled = false;
        refreshAgentState();
    });
}

function renderAgentQueues(data, container) {
    let html = '';
    // Queue titles for the call in progress (operator_panel.js: plugin call actions).
    const titles = {};
    data.queues.forEach(q => { if (q && q.queue_name) titles[String(q.queue_name)] = String(q.title || q.queue_name); });
    window.CC_QUEUE_TITLES = titles;

    data.queues.forEach(q => {
        if (!q.assigned) return; // Only show queues assigned to this agent

        // Membership (in_queue) and device state (device_offline) are shown separately.
        // Even if the WebRTC registration drops briefly after F5, the agent stays a MEMBER of the queue.
        let statusDotClass = 'is-available';
        let statusText = __('js.agent.active');
        if (!q.in_queue) {
            statusDotClass = 'is-offline';
            statusText = __('js.agent.inactive');
        } else if (q.is_paused) {
            statusDotClass = 'is-ringing';
            statusText = __('js.cc.paused');
        } else if (q.device_offline) {
            statusDotClass = 'is-busy';
            statusText = __('js.agent.device_offline');
        }

        const safeQueueName = escapeJsAttr(q.queue_name);
        const queueTitle = q.title || q.queue_name;
        const queueTip = queueTitle !== q.queue_name
            ? `${queueTitle} (${q.queue_name}) · ${statusText}`
            : `${queueTitle} · ${statusText}`;

        const btnAction = q.is_static
            ? `<span class="cc-queue-static-ico" data-tip="${escapeHtml(__('js.agent.static_title'))}" aria-label="${escapeHtml(__('js.agent.static'))}"><i class="fas fa-thumbtack"></i></span>`
            : q.in_queue
            ? `<button type="button" class="btn btn-icon btn-danger btn-xs" onclick="toggleQueueStatus('${safeQueueName}', 0)" data-tip="${escapeHtml(__('js.agent.leave_title'))}" aria-label="${escapeHtml(__('js.agent.leave'))}"><i class="fas fa-sign-out-alt"></i></button>`
            : `<button type="button" class="btn btn-icon btn-success btn-xs" onclick="toggleQueueStatus('${safeQueueName}', 1)" data-tip="${escapeHtml(__('js.agent.join_title'))}" aria-label="${escapeHtml(__('js.agent.join'))}"><i class="fas fa-sign-in-alt"></i></button>`;

        html += `
            <div class="cc-agent-queue-summary">
                <span class="op-dot ${statusDotClass}" data-tip="${escapeHtml(statusText)}" aria-label="${escapeHtml(statusText)}"></span>
                <span class="cc-queue-name" data-tip="${escapeHtml(queueTip)}">${escapeHtml(queueTitle)}</span>
                ${btnAction}
            </div>
        `;
    });

    if (!html) {
        container.innerHTML = '<div class="text-muted u-p-4 u-fs-12">' + __('js.agent.no_queues') + '</div>';
    } else {
        container.innerHTML = html;
    }
}

function toggleQueueStatus(qName, doLogin) {
    if (!doLogin) {
        sessionStorage.setItem('cc_agent_manual_logout', '1');
    } else {
        sessionStorage.removeItem('cc_agent_manual_logout');
    }
    UIHelper.ccPost('toggle_queue', { queue_name: qName, login: doLogin })
    .then(data => {
        if (data.success) {
            if (window.notify) window.notify.success(data.message || (doLogin ? __('js.agent.joined') : __('js.agent.left')));
            refreshAgentState();
        } else {
            if (window.notify) window.notify.error(data.error || __('js.agent.queue_action_failed'));
        }
    })
    .catch(e => {
        if (window.notify) window.notify.error(__('js.agent.queue_request_failed'));
    });
}

function renderAgentLiveCalls(data) {
    // Render waiting calls
    const wTbody = document.getElementById('waiting-calls-tbody');
    const wBadge = document.getElementById('waiting-count-badge');
    const waiting = data.calls || data.waiting_calls || [];

    if (wBadge) wBadge.innerText = waiting.length;

    if (wTbody) {
        if (waiting.length === 0) {
            wTbody.innerHTML = '<tr><td colspan="4" class="u-ta-center u-muted u-p-14 u-fs-12"><i class="fas fa-check-circle u-success u-mr-6"></i> ' + __('js.agent.no_waiting') + '</td></tr>';
        } else {
            let wHtml = '';
            waiting.forEach(c => {
                const callerNum = c.caller || c.caller_num || __('js.common.unknown');
                const queueTitle = c.queue_title || c.queue_name || c.queue || __('js.agent.queue');
                wHtml += `
                    <tr>
                        <td><span class="badge badge-info">${escapeHtml(queueTitle)}</span></td>
                        <td class="u-fw-700 u-text-main">${escapeHtml(callerNum)}</td>
                        <td class="u-fw-700 u-warning"><span ${UIHelper.ccTimerAttrs(c.wait_time)}>${escapeHtml(c.wait_time)}</span> ${__('js.common.sec')}</td>
                        <td class="u-text-right">
                            <button class="btn btn-success btn-xs u-fw-600" onclick="pickupCall('${escapeJsAttr(c.channel)}')">
                                <i class="fas fa-phone-alt"></i> ${__('js.agent.pickup')}
                            </button>
                        </td>
                    </tr>
                `;
            });
            wTbody.innerHTML = wHtml;
        }
    }

    // Render active calls
    const aTbody = document.getElementById('active-calls-tbody');
    const aBadge = document.getElementById('active-count-badge');
    const active = data.active_calls || [];

    if (aBadge) aBadge.innerText = active.length;

    if (aTbody) {
        if (active.length === 0) {
            aTbody.innerHTML = '<tr><td colspan="5" class="u-ta-center u-muted u-p-14 u-fs-12">' + __('js.agent.no_active') + '</td></tr>';
        } else {
            let aHtml = '';
            active.forEach(ac => {
                const callerNum = ac.caller || ac.caller_num || __('js.common.unknown');
                // The note button is shown only on the own call of the agent owning this screen
                // (the active calls table lists every call in the system).
                const isMine = window.AGENT_EXT && String(ac.exten || '') === String(window.AGENT_EXT);
                const noteBtn = isMine
                    ? `<button class="btn btn-secondary btn-xs" onclick="openNoteModal(null, true)" title="${__('js.agent.note_title_live')}"><i class="fas fa-sticky-note"></i></button>`
                    : '<span class="text-muted u-fs-11">-</span>';
                aHtml += `
                    <tr>
                        <td class="u-fw-700">${escapeHtml(ac.channel)}</td>
                        <td>${escapeHtml(callerNum)}</td>
                        <td><span ${UIHelper.ccTimerAttrs(ac.duration)}>${escapeHtml(ac.duration)}</span> ${__('js.common.sec')}</td>
                        <td><span class="badge badge-success">${__('js.agent.talking')}</span></td>
                        <td class="u-text-right">${noteBtn}</td>
                    </tr>
                `;
            });
            aTbody.innerHTML = aHtml;
        }
    }
}

function pickupCall(channel) {
    UIHelper.ccPost('pickup_call', { channel: channel })
    .then(data => {
        if (data.success) {
            if (window.notify) window.notify.success(data.message || __('js.agent.picked_up'));
            refreshAgentState();
        } else {
            if (window.notify) window.notify.error(data.error || __('js.cc.pickup_failed'));
        }
    });
}

function updateCdrPager(page, totalPages) {
    agentCdrPage = Math.max(1, Number(page) || 1);
    agentCdrTotalPages = Math.max(1, Number(totalPages) || 1);
    const info = document.getElementById('cdr-page-info');
    if (info) info.textContent = agentCdrPage + ' / ' + agentCdrTotalPages;
    const prev = document.getElementById('cdr-prev-btn');
    if (prev) prev.disabled = agentCdrPage <= 1;
    const next = document.getElementById('cdr-next-btn');
    if (next) next.disabled = agentCdrPage >= agentCdrTotalPages;
}

function loadCdrs(page) {
    const tbody = document.getElementById('agent-cdr-table');
    if (!tbody) return;
    const targetPage = Math.max(1, Number(page || agentCdrPage) || 1);

    UIHelper.ccGet('my_cdrs', '&page=' + targetPage + '&per_page=10')
        .then(data => {
            updateCdrPager(data.page || targetPage, data.total_pages || 1);
            if (!data.success || !data.cdrs || data.cdrs.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="u-text-center u-muted u-p-20">' + __('js.agent.no_cdr') + '</td></tr>';
                return;
            }

            let html = '';
            agentCdrById = {};
            data.cdrs.forEach(cdr => {
                const isAnswered = cdr.status === 'ANSWERED';
                const statusBadge = isAnswered
                    ? '<span class="badge badge-success">' + __('js.agent.answered') + '</span>'
                    : '<span class="badge badge-danger">' + __('js.agent.missed') + '</span>';

                let audioBtn = '<span class="text-muted u-fs-11">' + __('js.agent.none') + '</span>';
                if (cdr.has_recording && cdr.can_listen) {
                    if (typeof playCdrAudio === 'function' && cdr.id) {
                        audioBtn = `<button type="button" class="btn btn-icon btn-secondary btn-xs" onclick="playCdrAudio(${Number(cdr.id)}, '${escapeJsAttr(cdr.caller_num || '')}', '${escapeJsAttr(cdr.start_time || '')}')" title="${__('js.cc.spy')}"><i class="fas fa-play"></i></button>`
                            + ` <a href="/api/cc_audio.php?id=${Number(cdr.id)}&download=1" class="btn btn-icon btn-secondary btn-xs" title="Download"><i class="fas fa-download"></i></a>`;
                    } else {
                        const safeAudio = typeof window.safeSameOriginUrl === 'function' ? window.safeSameOriginUrl(cdr.audio_url, '') : '';
                        if (safeAudio) {
                            audioBtn = `<button class="btn btn-secondary btn-xs" onclick="playAudio('${escapeJsAttr(safeAudio)}')"><i class="fas fa-play"></i> ${__('js.cc.spy')}</button>`;
                        }
                    }
                }

                let noteBtn = '<span class="text-muted u-fs-11">-</span>';
                if (cdr.call_id) {
                    noteBtn = `<button class="btn btn-secondary btn-xs" onclick="openNoteModal('${escapeJsAttr(cdr.call_id)}')" title="${__('js.agent.note_title')}"><i class="fas fa-sticky-note"></i></button>`;
                }
                // Plugin actions on the call ("Open ticket"), built by plugin_actions.js.
                const call = agentCdrCall(cdr);
                const callBtns = window.PluginActions && cdr.id ? window.PluginActions.callButtons(call, 'btn btn-secondary btn-xs cc-call-action', Number(cdr.id)) : '';
                if (callBtns) {
                    agentCdrById[Number(cdr.id)] = call;
                    noteBtn = callBtns + ' ' + noteBtn;
                }

                html += `
                    <tr>
                        <td class="u-fs-12">${escapeHtml(cdr.start_time)}</td>
                        <td class="u-fw-700 u-text-main">${agentCdrPartyHtml(cdr)}</td>
                        <td>${escapeHtml(cdr.duration)} ${__('js.common.sec')}</td>
                        <td>${statusBadge}</td>
                        <td class="u-text-right">${audioBtn}</td>
                        <td class="u-text-right">${noteBtn}</td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;
        })
        .catch(e => {
            tbody.innerHTML = '<tr><td colspan="6" class="u-text-center u-muted u-p-20">' + __('js.agent.cdr_load_failed') + '</td></tr>';
        });
}

/**
 * The other party of a recent call: the colleague's or phone book name above the number when
 * there is one (my_cdrs gives peer / peer_name), with an arrow for calls this extension made.
 */
function agentCdrPartyHtml(cdr) {
    const number = String(cdr.peer || cdr.caller_num || '');
    const name = String(cdr.peer_name || '').trim();
    const arrow = cdr.direction === 'out'
        ? `<i class="fas fa-arrow-up u-muted u-fs-10" data-tip="${escapeHtml(__('js.agent.outgoing'))}" aria-label="${escapeHtml(__('js.agent.outgoing'))}"></i> `
        : '';
    if (name === '' || name === number) return arrow + escapeHtml(number);
    return `${arrow}${escapeHtml(name)}<div class="u-fs-11 u-muted u-fw-400">${escapeHtml(number)}</div>`;
}

/** A recent call as plugin call actions read it: the other party, direction, queue, time and id. */
function agentCdrCall(cdr) {
    return {
        number: String(cdr.peer || cdr.caller_num || ''),
        name: String(cdr.peer_name || ''),
        direction: cdr.direction === 'out' ? 'out' : 'in',
        queue: String(cdr.queue_title || ''),
        started_at: String(cdr.start_time || ''),
        duration: Number(cdr.duration),
        call_id: String(cdr.call_id || ''),
    };
}

if (!window.__ccCallActionsBound) {
    window.__ccCallActionsBound = true;
    document.addEventListener('click', function (ev) {
        const btn = ev.target && ev.target.closest ? ev.target.closest('.cc-call-action') : null;
        if (!btn || !window.PluginActions) return;
        ev.preventDefault();
        const url = window.PluginActions.callActionTarget(btn, agentCdrById[Number(btn.getAttribute('data-item-id'))]);
        if (url) window.PluginActions.navigate(url);
    });
}

function playAudio(url) {
    const safeUrl = typeof window.safeSameOriginUrl === 'function' ? window.safeSameOriginUrl(url, '') : '';
    if (!safeUrl) return;
    window.open(safeUrl, '_blank', 'noopener,noreferrer');
}

// --- Call note (callcenter_notes) ---
// isPending=true: the call is still active, no CDR/call_id yet -> stored on the server as
// a "pending" note tied to the agent, linked automatically once the call ends and the CDR exists.
var noteModalPending = false;

function openNoteModal(callId, isPending) {
    const modal = document.getElementById('callNoteModal');
    if (!modal) return;

    noteModalPending = !!isPending;
    document.getElementById('note_call_id').value = isPending ? '' : callId;
    document.getElementById('note_customer_name').value = '';
    document.getElementById('note_phone').value = '';
    document.getElementById('note_disposition').value = '';
    document.getElementById('note_notes').value = '';

    const notePromise = isPending
        ? UIHelper.ccGet('get_pending_note')
        : UIHelper.ccGet('get_call_note', '&call_id=' + encodeURIComponent(callId));

    notePromise
        .then(data => {
            if (data.success && data.note) {
                document.getElementById('note_customer_name').value = data.note.customer_name || '';
                document.getElementById('note_phone').value = data.note.phone || '';
                document.getElementById('note_disposition').value = data.note.disposition || '';
                document.getElementById('note_notes').value = data.note.notes || '';
            }
        })
        .finally(() => {
            modal.style.display = 'flex';
            modal.classList.add('active');
        });
}

function closeNoteModal() {
    UIHelper.closeOverlayModal('callNoteModal');
}

function submitCallNote() {
    const callId = document.getElementById('note_call_id').value;
    if (!callId && !noteModalPending) return;

    UIHelper.ccPost('save_call_note', {
        call_id: callId,
        customer_name: document.getElementById('note_customer_name').value,
        phone: document.getElementById('note_phone').value,
        disposition: document.getElementById('note_disposition').value,
        notes: document.getElementById('note_notes').value
    })
        .then(data => {
            if (data.success) {
                if (window.notify) window.notify.success(data.message || __('js.agent.note_saved'));
                closeNoteModal();
            } else {
                if (window.notify) window.notify.error(data.error || __('js.agent.note_failed'));
            }
        })
        .catch(() => {
            if (window.notify) window.notify.error(__('js.agent.note_failed'));
        });
}

// escapeHtml is provided by ui_helper.js (loaded globally via header.php)


// --- Customizable Multi-Column, Card Visibility, Span & Order Layout (CardGridLayout) ---
function ensureCcAgentLayout() {
    if (!ccAgentLayout && window.CardGridLayout) {
        ccAgentLayout = window.CardGridLayout.create({
            storageKey: 'aipbx_cc_agent_layout_v1',
            gridId: 'cc-agent-cards',
            modalId: 'ccLayoutModal',
            colsWrapId: 'cc-layout-cols',
            listId: 'cc-order-list',
            defaultCols: 2,
            // Plugins' summary cards (data-plugin-card) follow the built-in ones, so the layout keeps them.
            defaultOrder: ['queues', 'favorites', 'recent_contacts', 'recent_chats', 'live_monitor', 'callbacks', 'recent_calls']
                .concat(Array.from(document.querySelectorAll('#cc-agent-cards [data-plugin-card]')).map(el => el.dataset.cardId).filter(Boolean)),
            defaultSpans: { queues: 2, favorites: 1, recent_contacts: 1, recent_chats: 1, live_monitor: 2, callbacks: 2, recent_calls: 2 },
            onSave: () => {
                if (typeof refreshAgentState === 'function') refreshAgentState();
                if (typeof loadCdrs === 'function') loadCdrs(agentCdrPage);
                const rcRefresh = document.getElementById('op-recent-contacts-refresh');
                if (rcRefresh) rcRefresh.click();
            }
        });
    }
    return ccAgentLayout;
}

function applyCcAgentLayout() {
    const l = ensureCcAgentLayout();
    if (l) l.apply();
}

function openCcLayoutModal() {
    const l = ensureCcAgentLayout();
    if (l) l.openModal();
}

function closeCcLayoutModal() {
    const l = ensureCcAgentLayout();
    if (l) l.closeModal();
}

function saveCcLayoutModal() {
    const l = ensureCcAgentLayout();
    if (l) l.saveModal();
}

function resetCcLayoutModal() {
    const l = ensureCcAgentLayout();
    if (l) l.resetModal();
}

function initAgentPage() {
    const root = document.getElementById('agent-queues-list');
    if (!root || root === agentPageState?.root) return;
    applyCcAgentLayout();
    clearTimeout(agentPageState?.timer);
    const state = { root, failures: 0, etag: '', timer: null, loading: false, refreshQueued: false };
    agentPageState = state;
    state.live = UIHelper.watchCcLive(document.getElementById('cc-agent-root') || root, refreshAgentState);

    // WebRTC registration can lag behind page load, so recheck after the first login.
    const refresh = () => {
        if (agentPageState === state) refreshAgentState();
    };
    if (!sessionStorage.getItem('cc_agent_manual_logout')) {
        UIHelper.ccPost('auto_login', { last_queues: '[]' }).catch(() => {}).finally(refresh);
    } else {
        refresh();
    }
    loadCdrs(1);
    setTimeout(refresh, 1500);
    setTimeout(refresh, 3000);

    if (!agentVisibilityBound) {
        agentVisibilityBound = true;
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) refreshAgentState();
        });
    }
}

function refreshAgentState() {
    const state = agentPageState;
    if (!state || state.root !== document.getElementById('agent-queues-list')) return;
    clearTimeout(state.timer);
    if (state.loading) {
        // A successful queue or call action may finish during a read. Refresh after that read.
        state.refreshQueued = true;
        return;
    }

    state.loading = true;
    const headers = state.etag ? { 'If-None-Match': state.etag } : {};
    fetch('/api/cc.php?action=agent_state', { headers, cache: 'no-store' })
        .then(async response => {
            if (response.status !== 304) {
                if (!response.ok) throw new Error('Agent state request failed');
                const data = await response.json();
                if (!data.success) throw new Error('Agent state request failed');
                if (state.root !== document.getElementById('agent-queues-list')) return;
                renderAgentQueues(data, state.root);
                renderAgentCallbacks(data);
                renderAgentLiveCalls(data);
                if (data.break_status) document.dispatchEvent(new CustomEvent('cc:break-status', { detail: data.break_status }));
                state.etag = response.headers.get('ETag') || '';
            }
            state.failures = 0;
        })
        .catch(err => {
            state.failures++;
            console.error('Agent state request failed:', err);
            if (!state.etag && state.root === document.getElementById('agent-queues-list')) {
                state.root.innerHTML = '<div class="text-danger text-center u-p-2">' + escapeHtml(__('js.agent.queue_load_failed')) + '</div>';
            }
        })
        .finally(() => {
            state.loading = false;
            if (state.root !== document.getElementById('agent-queues-list')) return;
            const delay = state.refreshQueued ? 0 : UIHelper.pollDelay(state.failures, state.live() && state.failures === 0 ? 25000 : 5000);
            state.refreshQueued = false;
            state.timer = setTimeout(refreshAgentState, delay);
        });
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
    setTimeout(initAgentPage, 50);
} else {
    document.addEventListener('DOMContentLoaded', initAgentPage);
}
if (!window._ccAgentSpaBound) {
    window._ccAgentSpaBound = true;
    document.addEventListener('spa:pageLoaded', initAgentPage);
}
