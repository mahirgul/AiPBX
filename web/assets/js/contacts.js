/* Page script of templates/views/contacts/index.php */
(() => {
    if (window._contactsPageLoaded) return;
    window._contactsPageLoaded = true;

    const POLL_MS = 5000;
    let pollTimer = null;
    let pbTimer = null;
    let pbSeq = 0;
    let state = {
        contacts: Array.isArray(window.CONTACTS_INITIAL) ? window.CONTACTS_INITIAL : [],
        externalFavorites: Array.isArray(window.CONTACTS_EXTERNAL_FAVORITES) ? window.CONTACTS_EXTERNAL_FAVORITES : [],
        phonebookResults: [],
        status: 'all',
        query: '',
        canChat: !!window.CONTACTS_CAN_CHAT
    };

    function normNum(num) {
        return String(num || '').replace(/[^0-9+*#]/g, '');
    }

    const PRESENCE_META = {
        available: { icon: 'fa-check', key: 'js.contacts.st_available' },
        standby: { icon: 'fa-bell', key: 'js.contacts.st_standby' },
        busy: { icon: 'fa-minus', key: 'js.contacts.st_busy' },
        ringing: { icon: 'fa-bell', key: 'js.contacts.st_ringing' },
        dnd: { icon: 'fa-ban', key: 'js.contacts.st_dnd' },
        offline: { icon: 'fa-circle', key: 'js.contacts.st_offline' },
        unknown: { icon: 'fa-question', key: 'js.contacts.st_unknown' }
    };

    function pageRoot() {
        return document.getElementById('contacts-page');
    }

    function initials(name, ext) {
        const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (parts.length >= 2) {
            return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
        }
        if (parts.length === 1 && parts[0].length >= 2) {
            return parts[0].slice(0, 2).toUpperCase();
        }
        return String(ext || '?').slice(0, 2).toUpperCase();
    }

    function avatarVariant(ext) {
        let sum = 0;
        const s = String(ext || '');
        for (let i = 0; i < s.length; i++) {
            sum += s.charCodeAt(i);
        }
        return sum % 6;
    }

    function matchesFilter(c) {
        if (state.query === '' && state.status === 'all' && !c.is_favorite) return false;
        if (state.status !== 'all') {
            if (state.status === 'busy') {
                if (c.presence !== 'busy' && c.presence !== 'ringing') return false;
            } else if (state.status === 'available') {
                if (c.presence !== 'available' && c.presence !== 'standby') return false;
            } else if (c.presence !== state.status) {
                return false;
            }
        }
        if (state.query !== '') {
            const q = state.query.toLowerCase();
            const name = String(c.name || '').toLowerCase();
            const ext = String(c.extension || '').toLowerCase();
            if (!name.includes(q) && !ext.includes(q)) return false;
        }
        return true;
    }

    function renderContacts() {
        const grid = document.getElementById('contacts-grid');
        if (!grid) return;

        const videoOn = typeof headerVideoAllowed === 'function' ? headerVideoAllowed() : false;
        // Operator panel: during an answered call each colleague offers Transfer and Consult.
        const inCall = typeof window.headerPhoneCanTransfer === 'function' && window.headerPhoneCanTransfer();
        const hint = document.getElementById('contacts-incall-hint');
        if (hint) hint.style.display = inCall ? '' : 'none';

        const allMatches = state.contacts.filter(matchesFilter).sort((a, b) => {
            const favDiff = (b.is_favorite ? 1 : 0) - (a.is_favorite ? 1 : 0);
            if (favDiff !== 0) return favDiff;
            return String(a.name || '').localeCompare(String(b.name || ''));
        });
        const MAX_RENDER = 50;
        const items = allMatches.slice(0, MAX_RENDER);

        // External favorites + phonebook / typed external search results (when status === 'all')
        const extCards = [];
        if (state.status === 'all') {
            const q = state.query.toLowerCase();
            const qNum = normNum(state.query);
            const seenNums = new Set();
            const internalExts = new Set(state.contacts.map(c => normNum(c.extension)));
            const extFavSet = new Set(state.externalFavorites.map(ef => normNum(ef.number)));

            state.externalFavorites.forEach(ef => {
                const n = normNum(ef.number);
                if (!n || seenNums.has(n)) return;
                const lbl = String(ef.label || '');
                if (q !== '' && !lbl.toLowerCase().includes(q) && !n.toLowerCase().includes(qNum || q)) return;
                seenNums.add(n);
                extCards.push({ number: String(ef.number), norm: n, name: lbl || String(ef.number), sub: lbl ? String(ef.number) : '', is_favorite: true });
            });

            if (q !== '') {
                state.phonebookResults.forEach(pb => {
                    const n = normNum(pb.number);
                    if (!n || seenNums.has(n) || internalExts.has(n)) return;
                    seenNums.add(n);
                    extCards.push({
                        number: String(pb.number),
                        norm: n,
                        name: String(pb.name || pb.number),
                        sub: pb.sub || String(pb.number),
                        is_favorite: extFavSet.has(n)
                    });
                });
                if (qNum.length >= 2 && /^[0-9+*#\s()./-]+$/.test(state.query) && !seenNums.has(qNum) && !internalExts.has(qNum)) {
                    seenNums.add(qNum);
                    extCards.push({
                        number: qNum,
                        norm: qNum,
                        name: qNum,
                        sub: '',
                        is_favorite: extFavSet.has(qNum)
                    });
                }
            }
        }

        if (items.length === 0 && extCards.length === 0) {
            const isFavEmpty = state.query === '' && state.status === 'all';
            const promptDesc = __('js.contacts.search_prompt_desc');
            const title = __(isFavEmpty ? 'js.contacts.empty_fav_title' : 'js.contacts.empty_title');
            const desc = isFavEmpty
                ? (promptDesc !== 'js.contacts.search_prompt_desc' ? promptDesc : __('js.contacts.empty_fav_desc'))
                : __('js.contacts.empty_desc');
            const actionBtn = isFavEmpty
                ? `<button type="button" class="btn btn-primary btn-sm" id="contacts-browse-all-btn"><i class="fas fa-search"></i> ${escapeHtml(__('js.contacts.browse_all'))}</button>`
                : '';
            grid.className = '';
            grid.innerHTML = `
                <div class="contacts-empty">
                    <div class="contacts-empty-icon"><i class="fas ${isFavEmpty ? 'fa-star' : 'fa-search'}"></i></div>
                    <div class="contacts-empty-title">${escapeHtml(title)}</div>
                    <div class="contacts-empty-desc">${escapeHtml(desc)}</div>
                    ${actionBtn}
                </div>
            `;
            const browseBtn = document.getElementById('contacts-browse-all-btn');
            if (browseBtn) {
                browseBtn.addEventListener('click', () => {
                    const si = document.getElementById('contacts-search-input');
                    if (si) si.focus();
                });
            }
            return;
        }

        grid.className = 'contacts-grid';
        const internalHtml = items.map(c => {
            const p = PRESENCE_META[c.presence] ? c.presence : 'unknown';
            const meta = PRESENCE_META[p];
            const favClass = c.is_favorite ? ' is-favorite' : '';
            const favIcon = c.is_favorite ? 'fas fa-star' : 'far fa-star';
            const favTitle = __(c.is_favorite ? 'js.contacts.unfavorite' : 'js.contacts.favorite');
            const videoBtn = videoOn
                ? `<button type="button" class="contact-action-btn" data-action="video" data-ext="${escapeHtml(c.extension)}" title="${escapeHtml(__('js.contacts.video_call'))}" aria-label="${escapeHtml(__('js.contacts.video_call'))}"><i class="fas fa-video"></i></button>`
                : '';
            const consultBtn = typeof window.headerConsultStart === 'function'
                ? `<button type="button" class="contact-action-btn is-consult" data-action="consult" data-ext="${escapeHtml(c.extension)}" title="${escapeHtml(__('js.contacts.consult'))}" aria-label="${escapeHtml(__('js.contacts.consult'))}"><i class="fas fa-people-arrows"></i></button>`
                : '';
            const callBtns = inCall
                ? `<button type="button" class="contact-action-btn is-transfer" data-action="transfer" data-ext="${escapeHtml(c.extension)}" title="${escapeHtml(__('js.contacts.transfer'))}" aria-label="${escapeHtml(__('js.contacts.transfer'))}"><i class="fas fa-exchange-alt"></i></button>
                   ${consultBtn}`
                : `<button type="button" class="contact-action-btn" data-action="call" data-ext="${escapeHtml(c.extension)}" title="${escapeHtml(__('js.contacts.call'))}" aria-label="${escapeHtml(__('js.contacts.call'))}"><i class="fas fa-phone"></i></button>`;
            const dimmed = inCall && p !== 'available' && p !== 'standby' ? ' is-not-available' : '';
            const chatBtn = state.canChat
                ? `<a class="contact-action-btn" href="/chat?ext=${encodeURIComponent(c.extension)}" title="${escapeHtml(__('js.contacts.chat'))}" aria-label="${escapeHtml(__('js.contacts.chat'))}"><i class="fas fa-comment-dots"></i></a>`
                : '';

            return `
                <article class="contact-card${dimmed}" data-user-id="${Number(c.id)}">
                    <div class="contact-avatar-wrap">
                        <div class="contact-avatar contact-avatar--${avatarVariant(c.extension)}">${escapeHtml(initials(c.name, c.extension))}</div>
                        <span class="contact-presence-dot is-${p}" title="${escapeHtml(__(meta.key))}"><i class="fas ${meta.icon}"></i></span>
                    </div>
                    <div class="contact-body">
                        <div class="contact-head">
                            <div class="contact-name" title="${escapeHtml(c.name)}">${escapeHtml(c.name)}</div>
                            <button type="button" class="contact-fav-btn${favClass}" data-action="toggle-fav" data-user-id="${Number(c.id)}" title="${escapeHtml(favTitle)}" aria-label="${escapeHtml(favTitle)}">
                                <i class="${favIcon}"></i>
                            </button>
                        </div>
                        <div class="contact-meta">
                            <span class="contact-ext">${escapeHtml(c.extension)}</span>
                            <span>·</span>
                            <span class="contact-state-label is-${p}">${escapeHtml(__(meta.key))}</span>
                        </div>
                        <div class="contact-actions">
                            ${callBtns}
                            ${inCall ? '' : videoBtn}
                            ${chatBtn}
                        </div>
                    </div>
                </article>
            `;
        }).join('');

        const externalHtml = extCards.map(ec => {
            const favClass = ec.is_favorite ? ' is-favorite' : '';
            const favIcon = ec.is_favorite ? 'fas fa-star' : 'far fa-star';
            const favTitle = __(ec.is_favorite ? 'js.contacts.unfavorite' : 'js.contacts.favorite');
            const consultBtn = typeof window.headerConsultStart === 'function'
                ? `<button type="button" class="contact-action-btn is-consult" data-action="consult" data-ext="${escapeHtml(ec.number)}" title="${escapeHtml(__('js.contacts.consult'))}" aria-label="${escapeHtml(__('js.contacts.consult'))}"><i class="fas fa-people-arrows"></i></button>`
                : '';
            const callBtns = inCall
                ? `<button type="button" class="contact-action-btn is-transfer" data-action="transfer" data-ext="${escapeHtml(ec.number)}" title="${escapeHtml(__('js.contacts.transfer'))}" aria-label="${escapeHtml(__('js.contacts.transfer'))}"><i class="fas fa-exchange-alt"></i></button>
                   ${consultBtn}`
                : `<button type="button" class="contact-action-btn" data-action="call" data-ext="${escapeHtml(ec.number)}" title="${escapeHtml(__('js.contacts.call'))}" aria-label="${escapeHtml(__('js.contacts.call'))}"><i class="fas fa-phone"></i></button>`;
            const labelForSave = ec.name !== ec.number ? ec.name : '';

            return `
                <article class="contact-card" data-ext-number="${escapeHtml(ec.norm)}">
                    <div class="contact-avatar-wrap">
                        <div class="contact-avatar contact-avatar--${avatarVariant(ec.norm)}"><i class="fas fa-globe"></i></div>
                    </div>
                    <div class="contact-body">
                        <div class="contact-head">
                            <div class="contact-name" title="${escapeHtml(ec.name)}">${escapeHtml(ec.name)}</div>
                            <button type="button" class="contact-fav-btn${favClass}" data-action="toggle-ext-fav" data-number="${escapeHtml(ec.norm)}" data-label="${escapeHtml(labelForSave)}" title="${escapeHtml(favTitle)}" aria-label="${escapeHtml(favTitle)}">
                                <i class="${favIcon}"></i>
                            </button>
                        </div>
                        <div class="contact-meta">
                            <span class="contact-ext">${escapeHtml(ec.sub || ec.number)}</span>
                        </div>
                        <div class="contact-actions">
                            ${callBtns}
                        </div>
                    </div>
                </article>
            `;
        }).join('');

        grid.innerHTML = internalHtml + externalHtml;
    }

    function dialContact(ext, withVideo) {
        if (!ext) return;
        const input = document.getElementById('header-quick-dial-input');
        if (input) input.value = ext;
        if (typeof headerPhoneMakeCall === 'function') {
            headerPhoneMakeCall(!!withVideo);
        } else if (window.notify) {
            window.notify.warning(__('js.my_phone.webrtc_failed'));
        }
    }

    async function toggleFavorite(targetUserId, btn) {
        if (btn) btn.disabled = true;
        try {
            const body = new FormData();
            body.append('csrf_token', window.CSRF_TOKEN || '');
            body.append('action', 'toggle_favorite');
            body.append('target_user_id', String(targetUserId));
            const res = await fetch('/api/contacts_presence.php', { method: 'POST', body });
            const json = await res.json();
            if (!json.success) {
                if (window.notify) window.notify.error(json.error || __('js.common.connection_error'));
                return;
            }
            const item = state.contacts.find(c => Number(c.id) === Number(targetUserId));
            if (item) {
                item.is_favorite = !!json.is_favorite;
            }
            renderContacts();
        } catch (err) {
            if (window.notify) window.notify.error(__('js.common.connection_error'));
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function toggleExternalFavorite(number, label, btn) {
        const clean = normNum(number);
        if (clean.length < 2) return;
        if (btn) btn.disabled = true;
        try {
            const body = new FormData();
            body.append('csrf_token', window.CSRF_TOKEN || '');
            body.append('action', 'toggle_external_favorite');
            body.append('number', clean);
            body.append('label', label || '');
            const res = await fetch('/api/contacts_presence.php', { method: 'POST', body });
            const json = await res.json();
            if (!json.success) {
                if (window.notify) window.notify.error(json.error || __('js.common.connection_error'));
                return;
            }
            if (json.is_favorite) {
                if (!state.externalFavorites.some(x => normNum(x.number) === clean)) {
                    state.externalFavorites.push({ number: clean, label: json.label || label || '' });
                }
            } else {
                state.externalFavorites = state.externalFavorites.filter(x => normNum(x.number) !== clean);
            }
            renderContacts();
        } catch (err) {
            if (window.notify) window.notify.error(__('js.common.connection_error'));
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function searchPhonebook(q) {
        clearTimeout(pbTimer);
        if (!q) {
            state.phonebookResults = [];
            return;
        }
        const seq = ++pbSeq;
        pbTimer = setTimeout(() => {
            fetch('/api/phonebook_search.php?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    if (seq !== pbSeq || !pageRoot()) return;
                    const out = [];
                    ((data && data.contacts) || []).forEach(c => (c.numbers || []).forEach(n => out.push({
                        name: c.name,
                        sub: [c.company, n.label, n.number].filter(Boolean).join(' · '),
                        number: n.number
                    })));
                    state.phonebookResults = out.slice(0, 20);
                    renderContacts();
                })
                .catch(() => {});
        }, 200);
    }

    async function refreshPresence() {
        const root = pageRoot();
        if (!root || !root.isConnected || document.hidden) return;
        try {
            const res = await fetch('/api/contacts_presence.php', { cache: 'no-store' });
            if (!res.ok) return;
            const json = await res.json();
            if (!json.success || !Array.isArray(json.contacts)) return;
            state.contacts = json.contacts;
            if (Array.isArray(json.external_favorites)) {
                state.externalFavorites = json.external_favorites;
            }
            renderContacts();
        } catch (_) {
            // Transient network error; next poll retries cleanly.
        }
    }

    function startPolling() {
        stopPolling();
        pollTimer = setInterval(refreshPresence, POLL_MS);
    }

    function stopPolling() {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function initContactsPage() {
        const root = pageRoot();
        if (!root) {
            stopPolling();
            return;
        }
        if (root.dataset.contactsInit === '1') {
            return;
        }
        root.dataset.contactsInit = '1';
        if (typeof window.registerSpaCleanup === 'function') {
            window.registerSpaCleanup(stopPolling);
        }
        state.contacts = Array.isArray(window.CONTACTS_INITIAL) ? window.CONTACTS_INITIAL : [];
        state.externalFavorites = Array.isArray(window.CONTACTS_EXTERNAL_FAVORITES) ? window.CONTACTS_EXTERNAL_FAVORITES : [];
        state.phonebookResults = [];
        state.canChat = !!window.CONTACTS_CAN_CHAT;
        state.status = 'all';

        const searchInput = document.getElementById('contacts-search-input');
        state.query = searchInput ? searchInput.value.trim() : '';
        if (searchInput && !searchInput.dataset.bound) {
            searchInput.dataset.bound = '1';
            searchInput.addEventListener('input', () => {
                state.query = searchInput.value.trim();
                renderContacts();
                searchPhonebook(state.query);
            });
        }

        const refreshBtn = document.getElementById('contacts-refresh-btn');
        if (refreshBtn && !refreshBtn.dataset.bound) {
            refreshBtn.dataset.bound = '1';
            refreshBtn.addEventListener('click', refreshPresence);
        }

        root.querySelectorAll('.contacts-filter-pill').forEach(pill => {
            if (pill.dataset.bound) return;
            pill.dataset.bound = '1';
            pill.addEventListener('click', () => {
                state.status = pill.dataset.status || 'all';
                root.querySelectorAll('.contacts-filter-pill').forEach(p => {
                    p.classList.toggle('is-active', p === pill);
                });
                renderContacts();
            });
        });

        const grid = document.getElementById('contacts-grid');
        if (grid && !grid.dataset.bound) {
            grid.dataset.bound = '1';
            grid.addEventListener('click', (e) => {
                const btn = e.target.closest('button[data-action]');
                if (!btn) return;
                const action = btn.dataset.action;
                if (action === 'call') {
                    dialContact(btn.dataset.ext, false);
                } else if (action === 'video') {
                    dialContact(btn.dataset.ext, true);
                } else if (action === 'transfer' && typeof window.headerPhoneTransfer === 'function') {
                    window.headerPhoneTransfer(btn.dataset.ext);
                } else if (action === 'consult' && typeof window.headerConsultStart === 'function') {
                    window.headerConsultStart(btn.dataset.ext);
                } else if (action === 'toggle-fav') {
                    toggleFavorite(Number(btn.dataset.userId), btn);
                } else if (action === 'toggle-ext-fav') {
                    toggleExternalFavorite(btn.dataset.number, btn.dataset.label || '', btn);
                }
            });
        }

        renderContacts();
        startPolling();
    }

    if (!window._contactsPageHooksBound) {
        window._contactsPageHooksBound = true;
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && pageRoot()) refreshPresence();
        });
        document.addEventListener('spa:pageLoaded', initContactsPage);
        document.addEventListener('phone:callstate', () => {
            if (pageRoot()) renderContacts();
        });
    }

    initContactsPage();
})();
