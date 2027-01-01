// Local AI page (/ai-local): separate TTS and STT tabs. Data: window.AI_LOCAL (the view).
(function () {
    const D = window.AI_LOCAL || {};
    const CSRF = D.csrf;
    const TAB_STORAGE_KEY = 'ail_active_tab';
    const safeHttpUrl = u => /^https?:\/\//i.test(String(u || '').trim()) ? String(u).trim() : '';
    const toast = (m, t) => { if (window.showFooterToast) window.showFooterToast(m, t || 'info'); };
    let localModels = D.models;
    let lastModelsSnap = JSON.stringify(Array.isArray(localModels) ? localModels : []);
    let pendingAfterRuntime = null;

    function pageAlive() {
        return Boolean(document.getElementById('ail-tts-tbody') || document.getElementById('ail-stt-tbody'));
    }

    function stopRuntimePolling() {
        if (window._ailRuntimePollTimer) {
            clearInterval(window._ailRuntimePollTimer);
            window._ailRuntimePollTimer = null;
        }
    }

    function startRuntimePolling() {
        if (!pageAlive()) {
            stopRuntimePolling();
            return;
        }
        if (window._ailRuntimePollTimer) return;
        window._ailRuntimePollTimer = setInterval(() => {
            if (!pageAlive()) {
                stopRuntimePolling();
                return;
            }
            if (typeof window.ailRefreshStatus === 'function') {
                window.ailRefreshStatus();
            }
        }, 3000);
    }

    // Clear any stale poll timer or SPA listener left behind by an earlier SPA visit.
    stopRuntimePolling();
    if (window._ailSpaCleanup) {
        document.removeEventListener('spa:pageLoaded', window._ailSpaCleanup);
    }
    window._ailSpaCleanup = function () {
        if (!pageAlive()) {
            stopRuntimePolling();
            document.removeEventListener('spa:pageLoaded', window._ailSpaCleanup);
            window._ailSpaCleanup = null;
        }
    };
    document.addEventListener('spa:pageLoaded', window._ailSpaCleanup);

    function emptyRowHtml(colspan, msg) {
        return `<tr><td colspan="${colspan}"><div class="empty-table-box"><i class="fas fa-inbox"></i><span>${escapeHtml(msg)}</span></div></td></tr>`;
    }

    function ailReenhanceTable(tableId) {
        const tbl = document.getElementById(tableId);
        if (!tbl) return;
        const parent = tbl.parentNode;
        if (parent) {
            parent.querySelectorAll(':scope > .dt-controls-bar, :scope > .dt-pagination-bar').forEach(el => el.remove());
        }
        if (tbl.dataset.dtEnhanced === 'true') {
            const thead = tbl.querySelector('thead');
            if (thead) {
                const clone = thead.cloneNode(true);
                clone.querySelectorAll('th').forEach(th => {
                    th.classList.remove('sortable', 'sort-asc', 'sort-desc');
                    th.style.cursor = '';
                    th.style.userSelect = '';
                    th.querySelectorAll('.dt-sort-icon').forEach(ic => ic.remove());
                });
                thead.replaceWith(clone);
            }
            delete tbl.dataset.dtEnhanced;
        }
        delete tbl.dataset.noDt;
        if (window.enhanceAllDataTables) window.enhanceAllDataTables();
    }

    window.ailApi = function (action, extra) {
        const fd = new URLSearchParams(Object.assign({ action: action, csrf_token: CSRF }, extra || {}));
        return fetch('/api/ai_models.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(r => r.json())
            .then(res => {
                if (!res || !res.success) {
                    toast((res && res.error) || 'Error', 'danger');
                } else {
                    if (res.message) toast(res.message, 'success');
                    if (res.runtime_installing && ['model_install', 'add_piper', 'add_tinyasr', 'model_run'].includes(action)) {
                        pendingAfterRuntime = { action: action, extra: extra || {}, at: Date.now() / 1000 };
                        startRuntimePolling();
                    } else if (action === 'runtime_install') {
                        startRuntimePolling();
                    }
                    ailRefreshStatus();
                }
                return res;
            })
            .catch(() => toast('Request failed', 'danger'));
    };

    window.ailRefreshStatus = function () {
        if (!pageAlive()) {
            stopRuntimePolling();
            return;
        }
        fetch('/api/ai_models.php?action=status', { credentials: 'same-origin' })
            .then(r => r.json())
            .then(s => {
                if (!s || !s.success) return;
                if (!pageAlive()) {
                    stopRuntimePolling();
                    return;
                }
                if (Array.isArray(s.models)) {
                    const snap = JSON.stringify(s.models);
                    localModels = s.models;
                    if (snap !== lastModelsSnap) {
                        lastModelsSnap = snap;
                        ailRender();
                    }
                    const busy = s.models.some(m => m.state === 'downloading' || m.state === 'loading');
                    if (busy) startRuntimePolling();
                }
                const rt = document.getElementById('ail-runtime-badge');
                if (s.runtime) {
                    const rst = s.runtime.state || 'absent';
                    if (rt) {
                        const rStatus = { installed: 'status-success', installing: 'status-warning', failed: 'status-danger' }[rst] || 'status-muted';
                        const rIcon = { installed: 'fa-check-circle', installing: 'fa-spinner', failed: 'fa-exclamation-triangle' }[rst] || 'fa-pause-circle';
                        const rTip = (rt.dataset.label ? rt.dataset.label + ': ' : '') + rst;
                        rt.className = 'ui-status-icon-pill ' + rStatus;
                        rt.setAttribute('data-tip', rTip);
                        rt.setAttribute('aria-label', rTip);
                        const icon = rt.querySelector('i');
                        if (icon) icon.className = 'fas ' + rIcon;
                    }
                    const pend = pendingAfterRuntime;
                    const fresh = pend && Number(s.runtime.started || 0) >= pend.at - 5;
                    const anyBusy = Array.isArray(s.models) && s.models.some(m => m.state === 'downloading' || m.state === 'loading');
                    if (rst === 'installing' || anyBusy || (pend && rst !== 'installed' && !fresh && Date.now() / 1000 - pend.at < 90)) {
                        startRuntimePolling();
                    } else {
                        stopRuntimePolling();
                        if (rst === 'installed' && pend) {
                            pendingAfterRuntime = null;
                            ailApi(pend.action, pend.extra);
                        } else if (pend) {
                            pendingAfterRuntime = null;
                            toast(s.runtime.error || 'Runtime installation failed', 'danger');
                        }
                    }
                }
            });
    };

    let piperVoices = null;
    let tinyasrCatalog = null;
    const HF_TXT = {
        recommended: D.t_badge_recommended, download: D.t_btn_download, cancel: D.t_btn_cancel_download, run: D.t_btn_run, stop: D.t_btn_stop,
        remove: D.t_confirm_model_remove, license: D.t_license,
        tts: D.t_tts_settings, speed: D.t_tts_speed, speaker: D.t_tts_speaker, pause: D.t_tts_pause, start: D.t_tts_start,
        pauses: { short: D.t_tts_pause_short, normal: D.t_tts_pause_normal, long: D.t_tts_pause_long },
        save: D.t_btn_save, noncommercial: D.t_noncommercial, none: D.t_no_records
    };

    window.ailLoad = function () {
        Promise.all([
            fetch('/api/ai_models.php?action=piper_catalog', { credentials: 'same-origin' }).then(r => r.json()).catch(() => null),
            fetch('/api/ai_models.php?action=tinyasr_catalog', { credentials: 'same-origin' }).then(r => r.json()).catch(() => null),
        ]).then(([pRes, tRes]) => {
            piperVoices = (pRes && pRes.success) ? (pRes.voices || []) : [];
            tinyasrCatalog = (tRes && tRes.success) ? (tRes.models || []) : [];
            ailRender();
        });
    };

    function ailTtsSettings(m) {
        if (m.kind !== 'tts' || !m.tts || !['installed', 'ready', 'loading'].includes(m.state)) return '';
        const speakers = m.speakers || [];
        const cur = m.tts.speaker === null || m.tts.speaker === undefined ? '' : String(m.tts.speaker);
        const speakerHtml = m.tts_options && speakers.length
            ? `<label class="u-fs-11">${escapeHtml(HF_TXT.speaker)} <select class="form-control form-control-sm" data-tts="speaker"><option value=""></option>`
                + speakers.map(s => `<option value="${escapeHtml(String(s.id))}"${String(s.id) === cur ? ' selected' : ''}>${escapeHtml(s.name)}</option>`).join('') + '</select></label>'
            : '';
        const pauseHtml = m.tts_options
            ? `<label class="u-fs-11">${escapeHtml(HF_TXT.pause)} <select class="form-control form-control-sm" data-tts="pause">`
                + ['short', 'normal', 'long'].map(p => `<option value="${p}"${m.tts.pause === p ? ' selected' : ''}>${escapeHtml(HF_TXT.pauses[p])}</option>`).join('')
                + '</select></label>'
            : '';
        return `<details class="u-mt-6"><summary class="u-fs-11 u-muted">${escapeHtml(HF_TXT.tts)}</summary>
            <div class="u-d-flex u-gap-8 u-wrap u-ai-center u-mt-6" data-tts-box data-id="${escapeHtml(m.id)}" data-speaker="${escapeHtml(cur)}" data-pause="${escapeHtml(m.tts.pause)}">
                <label class="u-fs-11">${escapeHtml(HF_TXT.speed)} (×) <input type="number" class="form-control form-control-sm u-maxw-100" data-tts="speed" min="0.5" max="2" step="0.01" value="${escapeHtml(String(m.tts.speed))}" required></label>
                ${speakerHtml}
                ${pauseHtml}
                <button type="button" class="btn btn-primary btn-xs" data-ail-action="tts_settings"><i class="fas fa-save"></i> ${escapeHtml(HF_TXT.save)}</button>
            </div></details>`;
    }

    function ailModelActions(m) {
        const id = escapeHtml(m.id), st = m.state || 'absent';
        if (st === 'absent' || st === 'error') {
            return `<button type="button" class="btn btn-primary btn-xs" data-ail-action="model_install" data-id="${id}"><i class="fas fa-download"></i> ${escapeHtml(HF_TXT.download)}</button>`
                + (st === 'error' ? ` <button type="button" class="btn btn-danger btn-xs" data-ail-action="model_remove" data-id="${id}"><i class="fas fa-trash"></i></button>` : '');
        }
        if (st === 'downloading') {
            return `<button type="button" class="btn btn-warning btn-xs" data-ail-action="model_cancel" data-id="${id}"><i class="fas fa-ban"></i> ${escapeHtml(HF_TXT.cancel)}</button>`;
        }
        if (st === 'loading') return '';
        return (st === 'ready'
            ? `<button type="button" class="btn btn-warning btn-xs" data-ail-action="model_stop" data-id="${id}"><i class="fas fa-stop"></i> ${escapeHtml(HF_TXT.stop)}</button> `
            : `<button type="button" class="btn btn-success btn-xs" data-ail-action="model_run" data-id="${id}"><i class="fas fa-play"></i> ${escapeHtml(HF_TXT.run)}</button> `)
            + `<button type="button" class="btn btn-danger btn-xs" data-ail-action="model_remove" data-id="${id}"><i class="fas fa-trash"></i></button>`;
    }

    function stateBadge(st) {
        const cls = { ready: 'badge-success', installed: 'badge-success', downloading: 'badge-info', loading: 'badge-info', error: 'badge-danger' }[st] || 'badge-secondary';
        return `<span class="badge ${cls} u-fs-10">${escapeHtml(st)}</span>`;
    }

    function sortOrder(st) {
        return st === 'ready' || st === 'loading' ? 0 : (st === 'installed' || st === 'downloading' ? 1 : (st === 'error' ? 2 : 3));
    }

    function statsLine(m) {
        const parts = [];
        if (m.measured?.memory_mb) parts.push('RAM: ' + escapeHtml(m.measured.memory_mb) + ' MB');
        if (m.measured?.realtime_factor) parts.push(escapeHtml(m.measured.realtime_factor) + '× RT');
        return parts.length ? '<div class="u-fs-11 u-muted">' + parts.join(' · ') + '</div>' : '';
    }

    window.ailRender = function () {
        const ttsBody = document.getElementById('ail-tts-tbody');
        const sttBody = document.getElementById('ail-stt-tbody');
        if (!ttsBody && !sttBody) return;

        const ttsRows = [];
        const sttRows = [];

        for (const m of localModels || []) {
            const st = m.state || 'absent';
            const licUrl = safeHttpUrl(m.license_url);
            const sub = escapeHtml(HF_TXT.license) + ': ' + (licUrl ? `<a href="${escapeHtml(licUrl)}" target="_blank" rel="noopener">${escapeHtml(m.license || '?')}</a>` : escapeHtml(m.license || '?'))
                + (m.commercial === false ? ' <span class="badge badge-warning u-fs-10">' + escapeHtml(HF_TXT.noncommercial) + '</span>' : '')
                + (m.kind !== 'tts' ? `<div class="u-fs-11 u-muted">${escapeHtml(m.note || '')}</div>` : '');
            const order = sortOrder(st);
            const sizeCell = `<td class="u-fs-12 u-mono">${escapeHtml((st === 'absent' ? m.download_mb : (m.disk_mb || m.download_mb)) + ' MB')}${statsLine(m)}</td>`;
            const stateCell = `<td>${stateBadge(st)}${st === 'downloading' ? ' ' + escapeHtml((m.progress || 0) + '%') : ''}${st === 'error' && m.error ? '<div class="u-fs-11 u-danger">' + escapeHtml(m.error) + '</div>' : ''}</td>`;

            if (m.kind === 'tts') {
                ttsRows.push({ order, html: `<tr>
                    <td><strong>${escapeHtml(m.title || m.id)}</strong><div class="u-fs-11 u-muted">${sub}</div>${ailTtsSettings(m)}</td>
                    <td class="u-fs-12">${escapeHtml((m.languages || []).join(', '))}</td>
                    ${sizeCell}
                    ${stateCell}
                    <td class="u-text-right u-nowrap">${ailModelActions(m)}</td></tr>` });
            } else if (['stt', 'vad', 'turn'].includes(m.kind)) {
                sttRows.push({ order, html: `<tr>
                    <td><strong>${escapeHtml(m.title || m.id)}</strong><div class="u-fs-11 u-muted">${sub}</div></td>
                    <td class="u-fs-12">${escapeHtml(String(m.kind).toUpperCase())}</td>
                    <td class="u-fs-12">${escapeHtml((m.languages || []).join(', '))}</td>
                    ${sizeCell}
                    ${stateCell}
                    <td class="u-text-right u-nowrap">${ailModelActions(m)}</td></tr>` });
            }
        }

        for (const v of piperVoices || []) {
            if (v.registered) continue;
            const cardUrl = safeHttpUrl(v.card_url);
            ttsRows.push({ order: 4, html: `<tr>
                <td><strong>Piper ${escapeHtml(v.name)}</strong> <span class="u-fs-11 u-muted">${escapeHtml(v.quality)}</span>${cardUrl ? `<div class="u-fs-11"><a href="${escapeHtml(cardUrl)}" target="_blank" rel="noopener">${escapeHtml(HF_TXT.license)}</a></div>` : ''}</td>
                <td class="u-fs-12">${escapeHtml(v.language_name)}${v.country ? ' (' + escapeHtml(v.country) + ')' : ''}</td>
                <td class="u-fs-12 u-mono">${escapeHtml(v.size_mb + ' MB')}</td>
                <td>${stateBadge('absent')}</td>
                <td class="u-text-right"><button type="button" class="btn btn-primary btn-xs" data-ail-action="add_piper" data-key="${escapeHtml(v.key)}"><i class="fas fa-download"></i> ${escapeHtml(HF_TXT.download)}</button></td></tr>` });
        }

        for (const t of tinyasrCatalog || []) {
            if (t.registered) continue;
            const licUrl = safeHttpUrl(t.license_url);
            sttRows.push({ order: 4, html: `<tr>
                <td><strong>${escapeHtml(t.title || t.id)}</strong><div class="u-fs-11 u-muted">${escapeHtml(HF_TXT.license)}: ${licUrl ? `<a href="${escapeHtml(licUrl)}" target="_blank" rel="noopener">${escapeHtml(t.license || 'GPL-3.0-or-later')}</a>` : escapeHtml(t.license || 'GPL-3.0-or-later')}</div></td>
                <td class="u-fs-12">STT</td>
                <td class="u-fs-12">${escapeHtml(t.language_names || (t.languages || []).join(', '))}</td>
                <td class="u-fs-12 u-mono">${escapeHtml(t.size_mb + ' MB')}</td>
                <td>${stateBadge('absent')}</td>
                <td class="u-text-right"><button type="button" class="btn btn-primary btn-xs" data-ail-action="add_tinyasr" data-key="${escapeHtml(t.key)}"><i class="fas fa-download"></i> ${escapeHtml(HF_TXT.download)}</button></td></tr>` });
        }

        if (ttsBody) {
            ttsRows.sort((x, y) => x.order - y.order);
            ttsBody.innerHTML = ttsRows.length ? ttsRows.map(r => r.html).join('') : emptyRowHtml(5, HF_TXT.none);
            ailReenhanceTable('ail-tts-table');
        }
        if (sttBody) {
            sttRows.sort((x, y) => x.order - y.order);
            sttBody.innerHTML = sttRows.length ? sttRows.map(r => r.html).join('') : emptyRowHtml(6, HF_TXT.none);
            ailReenhanceTable('ail-stt-table');
        }
    };

    const card = document.getElementById('ail-card');
    if (card) {
        card.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-ail-action]');
            if (!btn) return;
            const act = btn.dataset.ailAction;
            if (act === 'model_install') ailApi('model_install', { id: btn.dataset.id || '', accept_license: 1 });
            else if (act === 'model_cancel') ailApi('model_cancel', { id: btn.dataset.id || '' });
            else if (act === 'model_run') ailApi('model_run', { id: btn.dataset.id || '' });
            else if (act === 'model_stop') ailApi('model_stop', { id: btn.dataset.id || '' });
            else if (act === 'model_remove' && confirm(HF_TXT.remove)) ailApi('model_remove', { id: btn.dataset.id || '' });
            else if (act === 'tts_settings') {
                const box = btn.closest('[data-tts-box]');
                const speed = box.querySelector('[data-tts="speed"]');
                if (!speed.reportValidity()) return;
                ailApi('tts_settings', {
                    id: box.dataset.id,
                    speed: speed.value,
                    speaker: box.querySelector('[data-tts="speaker"]')?.value ?? box.dataset.speaker,
                    pause: box.querySelector('[data-tts="pause"]')?.value ?? box.dataset.pause,
                });
            }
            else if (act === 'add_piper') ailApi('add_piper', { key: btn.dataset.key || '', accept_license: 1 });
            else if (act === 'add_tinyasr') ailApi('add_tinyasr', { key: btn.dataset.key || '', accept_license: 1 });
        });

        card.addEventListener('tabchange', (e) => {
            if (e.detail === 'tts' || e.detail === 'stt') {
                try { sessionStorage.setItem(TAB_STORAGE_KEY, e.detail); } catch (_) {}
            }
        });

        // Restore last active tab when no explicit ?tab= parameter was passed.
        if (!D.explicit_tab) {
            try {
                const saved = sessionStorage.getItem(TAB_STORAGE_KEY);
                if (saved === 'stt' || saved === 'tts') {
                    const tabBtn = card.querySelector(`.ui-tabs .ui-tab[data-tab="${saved}"]`);
                    if (tabBtn && window.UIHelper && typeof window.UIHelper.selectTab === 'function') {
                        window.UIHelper.selectTab(tabBtn);
                    }
                }
            } catch (_) {}
        }
    }

    ailLoad();
})();
