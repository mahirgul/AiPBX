/**
 * Reusable customizable multi-column masonry grid & layout modal controller.
 * Shared by /cc-agent and /cc-board (localStorage-backed, zero full-page reload).
 */
(function () {
    if (window.CardGridLayout) return;

    const activeInstances = new Map();

    function create(opts) {
        const storageKey = opts.storageKey;
        const gridId = opts.gridId;
        const instanceKey = storageKey || gridId;
        if (instanceKey && activeInstances.has(instanceKey)) {
            const prev = activeInstances.get(instanceKey);
            if (prev && typeof prev.destroy === 'function') {
                prev.destroy();
            }
            activeInstances.delete(instanceKey);
        }
        const modalId = opts.modalId;
        const colsWrapId = opts.colsWrapId;
        const listId = opts.listId;
        const defaultOrder = (opts.defaultOrder || []).slice();
        const defaultSpans = Object.assign({}, opts.defaultSpans || {});
        const defaultCols = [1, 2, 3, 4].includes(Number(opts.defaultCols)) ? Number(opts.defaultCols) : 2;
        const onSave = typeof opts.onSave === 'function' ? opts.onSave : null;

        let draft = defaultLayout();
        let observer = null;
        let rafId = 0;

        function defaultLayout() {
            return {
                cols: defaultCols,
                order: defaultOrder.slice(),
                hidden: [],
                spans: Object.assign({}, defaultSpans),
                showTitles: true
            };
        }

        function read() {
            const def = defaultLayout();
            try {
                const raw = localStorage.getItem(storageKey);
                if (!raw) return def;
                const parsed = JSON.parse(raw);
                const cols = [1, 2, 3, 4].includes(Number(parsed && parsed.cols)) ? Number(parsed.cols) : defaultCols;
                const seen = new Set();
                const order = [];
                if (Array.isArray(parsed && parsed.order)) {
                    parsed.order.forEach(id => {
                        const s = String(id);
                        if (defaultOrder.includes(s) && !seen.has(s)) {
                            seen.add(s);
                            order.push(s);
                        }
                    });
                }
                defaultOrder.forEach(id => { if (!seen.has(id)) order.push(id); });

                const hidden = [];
                if (Array.isArray(parsed && parsed.hidden)) {
                    parsed.hidden.forEach(id => {
                        const s = String(id);
                        if (defaultOrder.includes(s) && !hidden.includes(s)) hidden.push(s);
                    });
                }

                const spans = Object.assign({}, defaultSpans);
                if (parsed && parsed.spans && typeof parsed.spans === 'object') {
                    defaultOrder.forEach(id => {
                        const v = Number(parsed.spans[id]);
                        if ([1, 2, 3, 4].includes(v)) spans[id] = v;
                    });
                }
                const showTitles = (parsed && typeof parsed.showTitles === 'boolean') ? parsed.showTitles : def.showTitles;
                return { cols, order, hidden, spans, showTitles };
            } catch (_) {
                return def;
            }
        }

        function write(layout) {
            try {
                localStorage.setItem(storageKey, JSON.stringify(layout));
            } catch (_) { /* storage full or private mode */ }
        }

        function layoutMasonry() {
            const grid = document.getElementById(gridId);
            if (!grid) return;
            const autoRows = typeof window.getComputedStyle === 'function' ? window.getComputedStyle(grid).gridAutoRows : '1px';
            const isSingle = grid.classList.contains('cc-cols-1') || autoRows !== '1px';
            const GAP = 14;
            const updates = [];
            Array.from(grid.children).forEach(el => {
                if (!el.classList || !el.classList.contains('cc-agent-card')) return;
                if (isSingle || el.classList.contains('cc-card-hidden') || el.classList.contains('op-hidden') || el.style.display === 'none') {
                    if (el.style.gridRowEnd !== '') updates.push([el, '']);
                    return;
                }
                const rectH = typeof el.getBoundingClientRect === 'function' ? el.getBoundingClientRect().height : 0;
                const h = Math.ceil(rectH || el.offsetHeight || 0);
                if (h > 0) {
                    const next = 'span ' + (h + GAP);
                    if (el.style.gridRowEnd !== next) updates.push([el, next]);
                }
            });
            for (let i = 0; i < updates.length; i++) {
                updates[i][0].style.gridRowEnd = updates[i][1];
            }
        }

        function scheduleMasonry() {
            if (rafId) return;
            rafId = requestAnimationFrame(() => {
                rafId = 0;
                layoutMasonry();
            });
        }

        function observe() {
            const grid = document.getElementById(gridId);
            if (!grid) return;
            if (observer) {
                observer.disconnect();
                observer = null;
            }
            layoutMasonry();
            if (typeof ResizeObserver === 'function') {
                observer = new ResizeObserver(scheduleMasonry);
                Array.from(grid.children).forEach(el => {
                    if (el.classList && el.classList.contains('cc-agent-card')) {
                        observer.observe(el);
                    }
                });
            }
        }

        function syncTitles(grid, show) {
            grid.classList.toggle('cc-show-titles', !!show);
            if (!show) return;
            Array.from(grid.children).forEach(el => {
                if (!el.classList || !el.classList.contains('cc-agent-card') || typeof el.querySelectorAll !== 'function') return;
                const icons = el.querySelectorAll('.cc-card-ico');
                if (!icons || !icons.length) return;
                icons.forEach(ico => {
                    const parent = ico.parentElement;
                    if (!parent || typeof parent.querySelector !== 'function') return;
                    if (parent.querySelector('.cc-card-title-text')) return;
                    const text = (icons.length === 1 && el.dataset ? (el.dataset.cardTitle || el.dataset.cardLabel) : '')
                        || (ico.dataset ? (ico.dataset.cardTitle || ico.dataset.tip) : '')
                        || (el.dataset ? (el.dataset.cardTitle || el.dataset.cardLabel) : '')
                        || '';
                    if (!text) return;
                    const span = document.createElement('span');
                    span.className = 'cc-card-title-text';
                    span.textContent = text;
                    if (typeof ico.insertAdjacentElement === 'function') {
                        ico.insertAdjacentElement('afterend', span);
                    }
                });
            });
        }

        function apply(layout) {
            const grid = document.getElementById(gridId);
            if (!grid) return;
            const cfg = layout || read();
            const hiddenSet = new Set(cfg.hidden || []);
            grid.classList.remove('cc-cols-1', 'cc-cols-2', 'cc-cols-3', 'cc-cols-4');
            grid.classList.add('cc-cols-' + cfg.cols);

            const cardsById = {};
            Array.from(grid.children).forEach(el => {
                if (el.dataset && el.dataset.cardId) cardsById[el.dataset.cardId] = el;
            });
            let needsReorder = false;
            const orderedEls = [];
            cfg.order.forEach(id => {
                const el = cardsById[id];
                if (!el) return;
                const rawSpan = Number((cfg.spans && cfg.spans[id]) || defaultSpans[id] || 1);
                const effSpan = Math.max(1, Math.min(cfg.cols, rawSpan));
                el.classList.remove('cc-card-span-1', 'cc-card-span-2', 'cc-card-span-3', 'cc-card-span-4');
                el.classList.add('cc-card-span-' + effSpan);
                el.classList.toggle('cc-card-hidden', hiddenSet.has(id));
                if (grid.children[orderedEls.length] !== el) needsReorder = true;
                orderedEls.push(el);
            });
            if (needsReorder) {
                orderedEls.forEach(el => grid.appendChild(el));
            }
            syncTitles(grid, !!cfg.showTitles);
            observe();
        }

        function renderModal() {
            const colsWrap = document.getElementById(colsWrapId);
            if (colsWrap) {
                colsWrap.querySelectorAll('.cc-col-opt').forEach(btn => {
                    const on = Number(btn.dataset.cols) === draft.cols;
                    btn.classList.toggle('is-selected', on);
                    btn.onclick = () => {
                        draft.cols = Number(btn.dataset.cols) || defaultCols;
                        renderModal();
                    };
                });
            }
            const modal = document.getElementById(modalId);
            const titleCb = modal && typeof modal.querySelector === 'function' ? modal.querySelector('[data-layout-show-titles]') : null;
            if (titleCb) {
                titleCb.checked = !!draft.showTitles;
                titleCb.onchange = () => {
                    draft.showTitles = !!titleCb.checked;
                };
            }
            const list = document.getElementById(listId);
            const grid = document.getElementById(gridId);
            if (!list || !grid) return;

            const labels = {};
            Array.from(grid.children).forEach(el => {
                if (el.dataset && el.dataset.cardId) {
                    labels[el.dataset.cardId] = el.dataset.cardLabel || el.dataset.cardId;
                }
            });

            const hiddenSet = new Set(draft.hidden || []);
            const maxSpan = draft.cols;

            list.innerHTML = draft.order.map((id, idx) => {
                const enabled = !hiddenSet.has(id);
                const curSpan = Math.max(1, Math.min(maxSpan, Number((draft.spans && draft.spans[id]) || defaultSpans[id] || 1)));
                let optsHtml = '';
                for (let s = 1; s <= maxSpan; s++) {
                    optsHtml += `<option value="${s}"${s === curSpan ? ' selected' : ''}>${s}</option>`;
                }
                return `
                <div class="cc-order-item${enabled ? '' : ' is-disabled'}" draggable="true" data-card-id="${escapeHtml(id)}" data-idx="${idx}">
                    <span class="cc-order-enable-cell">
                        <input type="checkbox" class="cc-order-toggle" data-toggle-id="${escapeHtml(id)}" ${enabled ? 'checked' : ''} aria-label="${escapeHtml(labels[id] || id)}">
                    </span>
                    <span class="cc-order-label">${escapeHtml(labels[id] || id)}</span>
                    <select class="cc-order-span" data-span-id="${escapeHtml(id)}" ${enabled ? '' : 'disabled'} aria-label="Card size">${optsHtml}</select>
                    <span class="cc-order-arrows">
                        <span class="cc-order-grip"><i class="fas fa-grip-vertical"></i></span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" data-move="-1" ${idx === 0 ? 'disabled' : ''} aria-label="Up"><i class="fas fa-arrow-up"></i></button>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" data-move="1" ${idx === draft.order.length - 1 ? 'disabled' : ''} aria-label="Down"><i class="fas fa-arrow-down"></i></button>
                    </span>
                </div>`;
            }).join('');

            let dragIdx = -1;
            list.querySelectorAll('.cc-order-item').forEach(item => {
                const idx = Number(item.dataset.idx);
                const toggle = item.querySelector('.cc-order-toggle');
                if (toggle) {
                    toggle.addEventListener('change', (e) => {
                        e.stopPropagation();
                        const cid = toggle.dataset.toggleId;
                        const set = new Set(draft.hidden || []);
                        if (toggle.checked) set.delete(cid);
                        else set.add(cid);
                        draft.hidden = Array.from(set);
                        renderModal();
                    });
                }
                const spanSel = item.querySelector('.cc-order-span');
                if (spanSel) {
                    spanSel.addEventListener('change', (e) => {
                        e.stopPropagation();
                        const cid = spanSel.dataset.spanId;
                        draft.spans[cid] = Math.max(1, Math.min(4, Number(spanSel.value) || 1));
                    });
                }
                item.querySelectorAll('button[data-move]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        const delta = Number(btn.dataset.move);
                        const next = idx + delta;
                        if (next < 0 || next >= draft.order.length) return;
                        const moved = draft.order.splice(idx, 1)[0];
                        draft.order.splice(next, 0, moved);
                        renderModal();
                    });
                });
                item.addEventListener('dragstart', (e) => {
                    dragIdx = idx;
                    item.classList.add('is-dragging');
                    if (e.dataTransfer) {
                        e.dataTransfer.effectAllowed = 'move';
                        e.dataTransfer.setData('text/plain', String(idx));
                    }
                });
                item.addEventListener('dragend', () => {
                    dragIdx = -1;
                    list.querySelectorAll('.cc-order-item').forEach(el => el.classList.remove('is-dragging', 'is-drag-over'));
                });
                item.addEventListener('dragover', (e) => {
                    e.preventDefault();
                    if (dragIdx !== -1 && dragIdx !== idx) item.classList.add('is-drag-over');
                });
                item.addEventListener('dragleave', () => item.classList.remove('is-drag-over'));
                item.addEventListener('drop', (e) => {
                    e.preventDefault();
                    item.classList.remove('is-drag-over');
                    if (dragIdx === -1 || dragIdx === idx) return;
                    const moved = draft.order.splice(dragIdx, 1)[0];
                    draft.order.splice(idx, 0, moved);
                    dragIdx = -1;
                    renderModal();
                });
            });
        }

        function openModal() {
            const modal = document.getElementById(modalId);
            if (!modal) return;
            draft = read();
            renderModal();
            modal.style.display = 'flex';
            modal.classList.add('active');
        }

        function closeModal() {
            UIHelper.closeOverlayModal(modalId);
        }

        function saveModal() {
            write(draft);
            apply(draft);
            closeModal();
            if (onSave) onSave();
        }

        function resetModal() {
            draft = defaultLayout();
            renderModal();
        }

        function destroy() {
            if (observer) {
                observer.disconnect();
                observer = null;
            }
            if (rafId && typeof cancelAnimationFrame === 'function') {
                cancelAnimationFrame(rafId);
                rafId = 0;
            }
            if (typeof window.removeEventListener === 'function') {
                window.removeEventListener('resize', scheduleMasonry);
            }
            if (instanceKey && activeInstances.get(instanceKey) === api) {
                activeInstances.delete(instanceKey);
            }
        }

        window.addEventListener('resize', scheduleMasonry);

        const api = { gridId, apply, scheduleMasonry, openModal, closeModal, saveModal, resetModal, destroy };
        if (instanceKey) {
            activeInstances.set(instanceKey, api);
        }
        return api;
    }

    function cleanupDisconnectedInstances() {
        activeInstances.forEach((inst) => {
            if (!inst || !inst.gridId) return;
            const el = document.getElementById(inst.gridId);
            if (!el || !el.isConnected) {
                inst.destroy();
            }
        });
    }

    if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
        document.addEventListener('spa:pageLoaded', cleanupDisconnectedInstances);
    }

    window.CardGridLayout = { create, cleanupDisconnectedInstances };
})();
