/*
 * Operator panel on the call center agent page (templates/views/cc_agent/index.php).
 *
 * The page opens by itself when an agent answers, so a receptionist who is a
 * queue member lands here with the caller on the line. From here she can:
 *   - search an extension, a number or a name (extensions + phone book) and
 *   - press a favourite colleague (live presence, from Contacts & favourites)
 * to transfer the call (blind) or consult first; with no call, to call them.
 * "Consult" appears when the web phone supports attended transfer
 * (headerConsultStart); the call state comes from the web phone through
 * headerPhoneCanTransfer() and the "phone:callstate" event.
 */
(() => {
    const POLL_MS = 5000;
    let pollTimer = null;
    let favorites = [];
    let results = [];
    let resultIndex = -1;
    let searchTimer = null;
    let searchSeq = 0;

    const root = () => document.getElementById('operator-panel');
    const inCall = () => typeof window.headerPhoneCanTransfer === 'function' && window.headerPhoneCanTransfer();
    const canConsult = () => typeof window.headerConsultStart === 'function';

    function act(action, number) {
        if (!number) return;
        if (action === 'transfer' && typeof window.headerPhoneTransfer === 'function') {
            window.headerPhoneTransfer(number);
        } else if (action === 'consult' && canConsult()) {
            window.headerConsultStart(number);
        } else if (action === 'call') {
            const input = document.getElementById('header-quick-dial-input');
            if (input) input.value = number;
            if (typeof window.headerPhoneMakeCall === 'function') window.headerPhoneMakeCall(false);
        }
        const search = document.getElementById('operator-search');
        if (search) search.value = '';
        renderResults([], '');
    }

    function buttons(number) {
        const n = escapeHtml(number);
        if (!inCall()) {
            return `<button type="button" class="op-btn" data-op="call" data-number="${n}" title="${escapeHtml(__('js.operator.call'))}"><i class="fas fa-phone"></i></button>`;
        }
        let html = `<button type="button" class="op-btn op-btn-go" data-op="transfer" data-number="${n}" title="${escapeHtml(__('js.operator.transfer'))}"><i class="fas fa-exchange-alt"></i></button>`;
        if (canConsult()) {
            html += `<button type="button" class="op-btn op-btn-go" data-op="consult" data-number="${n}" title="${escapeHtml(__('js.operator.consult'))}"><i class="fas fa-people-arrows"></i></button>`;
        }
        return html;
    }

    // ---- favourites with presence ----------------------------------------
    function renderFavorites() {
        const box = document.getElementById('operator-favorites');
        if (!box) return;
        const hint = document.getElementById('operator-incall-hint');
        if (hint) hint.style.display = inCall() ? '' : 'none';
        if (!favorites.length) {
            box.innerHTML = `<div class="op-empty">${escapeHtml(__('js.operator.no_favorites'))}</div>`;
            return;
        }
        box.innerHTML = favorites.map(c => {
            const p = c.presence || 'unknown';
            const dim = inCall() && p !== 'available' ? ' is-not-available' : '';
            return `<div class="op-fav${dim}">
                <span class="op-dot is-${escapeHtml(p)}"></span>
                <div class="op-fav-text"><div class="op-fav-name" title="${escapeHtml(c.name)}">${escapeHtml(c.name)}</div>
                <div class="op-fav-ext">${escapeHtml(c.extension)}</div></div>
                <div class="op-actions">${buttons(String(c.extension))}</div>
            </div>`;
        }).join('');
    }

    async function refreshFavorites() {
        if (!root() || document.hidden) return;
        try {
            const res = await fetch('/api/contacts_presence.php', { cache: 'no-store', credentials: 'same-origin' });
            if (!res.ok) return;
            const json = await res.json();
            if (!json.success || !Array.isArray(json.contacts)) return;
            favorites = json.contacts.filter(c => c.is_favorite);
            renderFavorites();
        } catch (_) { /* next poll retries */ }
    }

    // ---- search: extensions + phone book --------------------------------
    function renderResults(items, q) {
        results = items;
        resultIndex = items.length ? 0 : -1;
        const box = document.getElementById('operator-results');
        if (!box) return;
        if (!items.length) {
            box.innerHTML = q && !/^[0-9+*#\s]+$/.test(q) ? `<div class="op-empty">${escapeHtml(__('js.operator.no_results'))}</div>` : '';
            return;
        }
        let html = '', last = '';
        items.forEach((it, i) => {
            if (it.group !== last) {
                last = it.group;
                html += `<div class="op-group">${escapeHtml(__(it.group === 'ext' ? 'js.operator.group_extensions' : 'js.operator.group_phonebook'))}</div>`;
            }
            html += `<div class="op-result${i === resultIndex ? ' selected' : ''}" data-i="${i}">
                <div class="op-fav-text"><div class="op-fav-name">${escapeHtml(it.name)}</div>${it.sub ? `<div class="op-fav-ext">${escapeHtml(it.sub)}</div>` : ''}</div>
                <span class="op-number">${escapeHtml(it.number)}</span>
                <div class="op-actions">${buttons(it.number)}</div>
            </div>`;
        });
        box.innerHTML = html;
    }

    function onSearch(val) {
        const q = val.trim();
        const ql = q.toLowerCase();
        const exts = (q && window.SYSTEM_EXTENSIONS) ? window.SYSTEM_EXTENSIONS.filter(e =>
            (e.extension && String(e.extension).toLowerCase().includes(ql)) ||
            (e.full_name && e.full_name.toLowerCase().includes(ql))
        ).slice(0, 6).map(e => ({ group: 'ext', name: e.full_name || e.extension, sub: '', number: String(e.extension) })) : [];
        renderResults(exts, q);
        clearTimeout(searchTimer);
        if (q.length < 2) return;
        const seq = ++searchSeq;
        searchTimer = setTimeout(() => {
            fetch('/api/phonebook_search.php?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    if (seq !== searchSeq || !root()) return;
                    const book = [];
                    ((data && data.contacts) || []).forEach(c => (c.numbers || []).forEach(n => book.push({
                        group: 'book', name: c.name, sub: [c.company, n.label].filter(Boolean).join(' · '), number: n.number
                    })));
                    renderResults(exts.concat(book.slice(0, 12)), q);
                })
                .catch(() => {});
        }, 250);
    }

    // Enter: a typed number is used as it is, otherwise the highlighted match.
    // In a call it consults (the caller comes back if nobody answers), else it calls.
    function onSearchKey(e) {
        const n = results.length;
        if (e.key === 'ArrowDown' && n) {
            e.preventDefault(); resultIndex = (resultIndex + 1) % n; highlight();
        } else if (e.key === 'ArrowUp' && n) {
            e.preventDefault(); resultIndex = (resultIndex - 1 + n) % n; highlight();
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const typed = e.target.value.trim();
            let number = '';
            if (/^[0-9+*#\s()./-]+$/.test(typed) && /[0-9]/.test(typed)) number = typed.replace(/[\s()./-]/g, '');
            else if (resultIndex >= 0) number = results[resultIndex].number;
            if (!number) return;
            act(inCall() ? (canConsult() ? 'consult' : 'transfer') : 'call', number);
        } else if (e.key === 'Escape') {
            e.target.value = ''; renderResults([], '');
        }
    }

    function highlight() {
        document.querySelectorAll('#operator-results .op-result').forEach(el => {
            const on = Number(el.dataset.i) === resultIndex;
            el.classList.toggle('selected', on);
            if (on) el.scrollIntoView({ block: 'nearest' });
        });
    }

    function rerender() {
        renderFavorites();
        const search = document.getElementById('operator-search');
        if (search && search.value.trim()) renderResults(results, search.value.trim());
    }

    function init() {
        const r = root();
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        if (!r) return;
        if (!r.dataset.bound) {
            r.dataset.bound = '1';
            r.addEventListener('click', (e) => {
                const btn = e.target.closest('button[data-op]');
                if (btn) act(btn.dataset.op, btn.dataset.number);
            });
            const search = document.getElementById('operator-search');
            if (search) {
                search.addEventListener('input', () => onSearch(search.value));
                search.addEventListener('keydown', onSearchKey);
            }
        }
        renderFavorites();
        refreshFavorites();
        pollTimer = setInterval(refreshFavorites, POLL_MS);
    }

    if (!window._operatorPanelHooks) {
        window._operatorPanelHooks = true;
        document.addEventListener('phone:callstate', () => { if (root()) rerender(); });
        document.addEventListener('spa:pageLoaded', init);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && root()) refreshFavorites(); });
    }
    init();
})();
