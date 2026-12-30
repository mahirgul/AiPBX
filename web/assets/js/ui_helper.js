/**
 * AI PBX Universal UI & Frontend Helper Suite
 */
const UIHelper = {
    /**
     * POST to /api/cc.php?action=X with CSRF token + form-urlencoded params.
     * cc.php reads $_POST, so the body must stay form-urlencoded (not JSON).
     */
    ccPost(action, params = {}) {
        const body = new URLSearchParams({ csrf_token: window.CSRF_TOKEN || '', ...params });
        return fetch('/api/cc.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(res => res.json());
    },

    /**
     * Drag-and-drop row ordering for tables whose rows carry data-id and a
     * .row-drag-handle cell; the new order is saved to /api/reorder.php.
     */
    enableRowReorder(table, entity) {
        const tbody = table && table.querySelector('tbody');
        if (!tbody || tbody.dataset.reorder === '1') return;
        tbody.dataset.reorder = '1';
        const order = () => Array.from(tbody.querySelectorAll('tr[data-id]')).map(r => r.dataset.id);
        let dragging = null;
        let before = '';

        tbody.addEventListener('mousedown', e => {
            const tr = e.target.closest('tr[data-id]');
            if (tr) tr.draggable = !!e.target.closest('.row-drag-handle');
        });
        tbody.addEventListener('dragstart', e => {
            dragging = e.target.closest('tr[data-id]');
            if (!dragging) return;
            before = order().join(',');
            dragging.classList.add('row-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', dragging.dataset.id);
        });
        tbody.addEventListener('dragover', e => {
            if (!dragging) return;
            e.preventDefault();
            const over = e.target.closest('tr[data-id]');
            if (!over || over === dragging) return;
            const box = over.getBoundingClientRect();
            tbody.insertBefore(dragging, e.clientY > box.top + box.height / 2 ? over.nextSibling : over);
        });
        tbody.addEventListener('dragend', () => {
            if (!dragging) return;
            dragging.classList.remove('row-dragging');
            dragging.draggable = false;
            dragging = null;
            const ids = order();
            if (ids.join(',') === before) return;
            const body = new URLSearchParams({ csrf_token: window.CSRF_TOKEN || '', entity: entity });
            ids.forEach(id => body.append('ids[]', id));
            fetch('/api/reorder.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            }).then(r => r.json()).then(res => {
                if (!res.success) throw new Error(res.error || 'save failed');
            }).catch(err => {
                alert(__('js.ui.order_save_failed') + err.message);
                location.reload();
            });
        });
    },

    /**
     * GET from /api/cc.php?action=X (optionally with an extra query string suffix)
     */
    ccGet(action, extraQuery = '') {
        return fetch('/api/cc.php?action=' + action + extraQuery, {
            headers: { 'X-CSRF-Token': window.CSRF_TOKEN || '' }
        }).then(res => res.json());
    },

    /**
     * Milliseconds until a screen that refreshes itself asks the server again. A tab in front asks every
     * `visibleMs`; after failed requests it waits twice as long each time (at most 30 s); a tab behind another
     * one asks every 45 s, which still keeps the session from idling out. The +-10 % spread keeps the agents'
     * screens from all asking in the same second.
     */
    pollDelay(failures = 0, visibleMs = 5000) {
        const base = document.hidden ? 45000 : Math.min(visibleMs * Math.pow(2, failures), 30000);
        return base * (0.9 + Math.random() * 0.2);
    },

    ccTimerAttrs(value) {
        const text = String(value ?? '');
        if (!/^\d+(?::\d{2}){0,2}$/.test(text)) return '';
        const parts = text.split(':');
        const seconds = parts.reduce((total, part) => total * 60 + Number(part), 0);
        if (!Number.isSafeInteger(seconds)) return '';
        return `data-cc-timer="${Date.now() - seconds * 1000}" data-cc-clock="${parts.length}"`;
    },

    updateCcTimers(root) {
        const now = Date.now();
        root.querySelectorAll('[data-cc-timer]').forEach(el => {
            const seconds = Math.max(0, Math.floor((now - Number(el.dataset.ccTimer)) / 1000));
            const pad = part => String(part).padStart(2, '0');
            const minutes = Math.floor(seconds / 60);
            const clock = Number(el.dataset.ccClock);
            el.textContent = clock === 1 ? String(seconds)
                : clock === 2 ? `${pad(minutes)}:${pad(seconds % 60)}`
                    : `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}:${pad(seconds % 60)}`;
        });
    },

    watchCcLive(root, refresh, revisionKey = 'revision') {
        const feed = this.ccLiveFeed ??= this.openCcLive();
        let revision = null;
        let live = false;
        let queued = null;
        let lastRefresh = 0;
        const update = (state) => {
            const nextLive = state.live && Number.isSafeInteger(state[revisionKey]);
            const nextRevision = nextLive ? state[revisionKey] : null;
            if (nextLive === live && nextRevision === revision) return;
            live = nextLive;
            revision = nextRevision;
            if (queued !== null || document.hidden || !root.isConnected) return;
            queued = setTimeout(() => {
                queued = null;
                if (document.hidden || !root.isConnected) return;
                lastRefresh = Date.now();
                refresh();
            }, Math.max(0, 750 - (Date.now() - lastRefresh)));
        };
        const checkRoot = () => {
            if (!root.isConnected) {
                clearInterval(clock);
                clearTimeout(queued);
                document.removeEventListener('spa:pageLoaded', checkRoot);
                feed.listeners.delete(update);
                if (!feed.listeners.size) {
                    feed.close();
                    this.ccLiveFeed = null;
                }
            } else if (revisionKey === 'revision' && !document.hidden) {
                this.updateCcTimers(root);
            }
        };
        const clock = setInterval(checkRoot, 1000);
        document.addEventListener('spa:pageLoaded', checkRoot);
        feed.listeners.add(update);
        update(feed.state);
        return () => live;
    },

    openCcLive() {
        const feed = { listeners: new Set(), state: { live: false } };
        let socket, retry, heartbeat;
        let stopped = false, connecting = false;
        let failures = 0;
        const active = () => !stopped && !document.hidden;
        const update = (state) => {
            feed.state = state;
            for (const listener of feed.listeners) listener(state);
        };

        const reconnect = () => {
            if (!active() || retry) return;
            const delay = Math.min(1000 * Math.pow(2, failures++), 30000);
            retry = setTimeout(() => {
                retry = null;
                connect();
            }, delay);
        };

        const connect = async () => {
            if (!active() || connecting || socket) return;
            connecting = true;
            try {
                const response = await fetch('/api/cc.php?action=live_ticket', {cache: 'no-store'});
                if (!response.ok) throw new Error('No live update ticket');
                const {ticket} = await response.json();
                if (!ticket) throw new Error('No live update ticket');
                if (!active()) return;
                const url = new URL('/chat/ws', window.location.href);
                url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
                const ws = new WebSocket(url, ['aipbx-cc-live', ticket]);
                socket = ws;
                const watchHeartbeat = () => {
                    clearTimeout(heartbeat);
                    heartbeat = setTimeout(() => {
                        if (socket === ws) {
                            update({ live: false });
                            ws.close();
                        }
                    }, 8500);
                };
                watchHeartbeat();
                ws.onmessage = (event) => {
                    if (socket !== ws || !active()) return;
                    let state;
                    try { state = JSON.parse(event.data); } catch (_) { return; }
                    if (typeof state.live !== 'boolean' || !Number.isSafeInteger(state.revision)) return;
                    watchHeartbeat();
                    failures = 0;
                    update(state);
                };
                ws.onclose = () => {
                    if (socket !== ws) return;
                    socket = null;
                    clearTimeout(heartbeat);
                    update({ live: false });
                    reconnect();
                };
            } catch (_) {
                reconnect();
            } finally {
                connecting = false;
            }
        };

        const suspend = () => {
            clearTimeout(retry);
            clearTimeout(heartbeat);
            retry = null;
            update({ live: false });
            const ws = socket;
            socket = null;
            if (ws) ws.close();
        };
        const visibility = () => {
            if (active()) connect();
            else suspend();
        };
        feed.close = () => {
            stopped = true;
            suspend();
            document.removeEventListener('visibilitychange', visibility);
        };
        document.addEventListener('visibilitychange', visibility);
        connect();
        return feed;
    },

    /**
     * Universal Table Search Filter
     */
    filterTable(inputId, tableId) {
        const input = typeof inputId === 'string' ? document.getElementById(inputId) : inputId;
        const table = typeof tableId === 'string' ? document.getElementById(tableId) : tableId;
        if (!input || !table) return;

        input.addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            const rows = table.querySelectorAll('tbody tr');

            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(filter) ? '' : 'none';
            });
        });
    },

    /**
     * Universal Clipboard Copying with Toast Notification
     */
    copyToClipboard(text, successMsg) {
        const say = (msg, kind) => { if (window.showFooterToast && msg) showFooterToast(msg, kind); };
        // The clipboard API exists only on HTTPS; a portal opened as http://<address> copies the old way.
        const oldWay = () => {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            let ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            ta.remove();
            if (ok) say(successMsg, 'success'); else say(typeof __ === 'function' ? __('js.common.copy_manual') : '', 'warning');
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(() => say(successMsg, 'success')).catch(oldWay);
        } else {
            oldWay();
        }
    },

    /**
     * Standardized Delete Confirmation
     */
    confirmDelete(msg = __('js.ui.delete_confirm'), onConfirm) {
        if (confirm(msg)) {
            if (typeof onConfirm === 'function') onConfirm();
        }
    },

    /**
     * Show/hide a `.modal-overlay` element. This matches the convention every real modal in the
     * app actually uses (classList 'active' + display:flex) — NOT showModal()/closeModal() above,
     * which use a different '.show'/display:block convention that nothing currently calls.
     */
    /** Shows a tab of uiTabs() and its pane (data-tab-pane). The tabs' parent holds both; the bar fires 'tabchange'. */
    selectTab(btn) {
        const bar = btn.closest('.ui-tabs');
        if (!bar) return;
        bar.querySelectorAll('.ui-tab').forEach((tab) => {
            const on = tab === btn;
            tab.classList.toggle('active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        const root = bar.parentElement;
        let panes = root ? Array.from(root.querySelectorAll(':scope > [data-tab-pane]')) : [];
        if (panes.length === 0 && root && root.parentElement) {
            panes = Array.from(root.parentElement.querySelectorAll(':scope > [data-tab-pane]'));
        }
        let activePane = null;
        panes.forEach((pane) => {
            const hide = pane.getAttribute('data-tab-pane') !== btn.getAttribute('data-tab');
            pane.hidden = hide;
            if (!hide) activePane = pane;
        });
        if (activePane) {
            if (typeof window.enhanceAllDataTables === 'function') {
                window.enhanceAllDataTables(activePane);
            }
            if (typeof window.applySystemUiPolish === 'function') {
                window.applySystemUiPolish(activePane);
            }
        }
        // A page that does more on a tab (remember it, load data) listens for this.
        bar.dispatchEvent(new CustomEvent('tabchange', { bubbles: true, detail: btn.getAttribute('data-tab') }));
    },

    openOverlayModal(modalId) {
        const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
        if (modal) {
            modal.style.display = 'flex';
            modal.classList.add('active');
        }
    },

    closeOverlayModal(modalId) {
        this.stopAudioPickerPreview();
        const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
        if (modal) {
            modal.style.display = 'none';
            modal.classList.remove('active');
        }
    },

    _audioPickerAudio: null,
    _audioPickerBtn: null,
    _audioPickerSelectId: null,
    _audioPickerQueue: [],

    stopAudioPickerPreview() {
        if (this._audioPickerAudio) {
            try {
                this._audioPickerAudio.pause();
                this._audioPickerAudio.currentTime = 0;
            } catch (e) {}
            this._audioPickerAudio = null;
        }
        if (this._audioPickerBtn) {
            const icon = this._audioPickerBtn.querySelector('i');
            if (icon) icon.className = 'fas fa-play';
            this._audioPickerBtn.classList.remove('btn-primary');
            this._audioPickerBtn.classList.add('btn-secondary');
        }
        this._audioPickerBtn = null;
        this._audioPickerSelectId = null;
        this._audioPickerQueue = [];
    },

    toggleAudioPickerPreview(selectId, btn) {
        if (this._audioPickerAudio && this._audioPickerSelectId === selectId) {
            this.stopAudioPickerPreview();
            return;
        }
        this.stopAudioPickerPreview();
        const el = document.getElementById(selectId);
        if (!el) return;
        const files = (el.tagName === 'SELECT'
            ? Array.from(el.selectedOptions || [])
            : Array.from(el.querySelectorAll('input[type="checkbox"]:checked'))
        )
            .map(o => String(o.getAttribute('data-audio-file') || '').trim())
            .filter(Boolean);
        if (!files.length) {
            if (window.showFooterToast) {
                window.showFooterToast(__('js.sounds.picker_select_first'), 'warning');
            }
            return;
        }
        this._startAudioPickerQueue(selectId, files, btn);
    },

    toggleAudioFilePreview(audioFile, btn) {
        const clean = String(audioFile || '').trim();
        if (!clean) return;
        const key = 'file:' + clean;
        if (this._audioPickerAudio && this._audioPickerSelectId === key && this._audioPickerBtn === btn) {
            this.stopAudioPickerPreview();
            return;
        }
        this.stopAudioPickerPreview();
        this._startAudioPickerQueue(key, [clean], btn);
    },

    setAudioPickerValues(pickerId, values) {
        const picked = new Set((Array.isArray(values) ? values : []).map(String).filter(Boolean));
        const el = document.getElementById(pickerId);
        if (!el) return;
        if (el.tagName === 'SELECT') {
            Array.from(el.options).forEach(o => { o.selected = picked.has(o.value); });
        } else {
            el.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = picked.has(cb.value); });
        }
    },

    refreshCheckPicker(pickerOrId) {
        const el = typeof pickerOrId === 'string' ? document.getElementById(pickerOrId) : pickerOrId;
        if (!el) return;
        const boxes = el.querySelectorAll('input[type="checkbox"]');
        let checked = 0;
        boxes.forEach(cb => { if (cb.checked) checked++; });
        const countEl = el.querySelector('[data-check-picker-count]');
        if (countEl) countEl.textContent = checked + ' / ' + boxes.length;
    },

    setCheckPickerValues(pickerId, values, options = {}) {
        const rawList = Array.isArray(values)
            ? values
            : String(values || '').split(',');
        const picked = new Set(rawList.map(v => String(v).trim()).filter(Boolean));
        const disabledSet = new Set(
            (Array.isArray(options.disabledValues) ? options.disabledValues : [])
                .map(v => String(v).trim())
                .filter(Boolean)
        );
        const el = document.getElementById(pickerId);
        if (!el) return;
        if (el.tagName === 'SELECT') {
            Array.from(el.options).forEach(o => { o.selected = picked.has(o.value); });
            return;
        }
        const search = el.querySelector('[data-check-picker-search]');
        if (search) {
            search.value = '';
            el.querySelectorAll('.ui-check-picker-item').forEach(item => { item.hidden = false; });
        }
        el.querySelectorAll('input[type="checkbox"]').forEach(cb => {
            const isDisabled = disabledSet.has(cb.value);
            cb.disabled = isDisabled;
            cb.checked = !isDisabled && picked.has(cb.value);
        });
        this.refreshCheckPicker(el);
    },

    _startAudioPickerQueue(key, files, btn) {
        this._audioPickerBtn = btn || null;
        this._audioPickerSelectId = key;
        this._audioPickerQueue = files.slice();
        if (this._audioPickerBtn) {
            const icon = this._audioPickerBtn.querySelector('i');
            if (icon) icon.className = 'fas fa-stop';
            this._audioPickerBtn.classList.remove('btn-secondary');
            this._audioPickerBtn.classList.add('btn-primary');
        }
        const playNext = () => {
            if (!this._audioPickerQueue.length || this._audioPickerSelectId !== key) {
                this.stopAudioPickerPreview();
                return;
            }
            const nextFile = this._audioPickerQueue.shift();
            const audio = new Audio('/api/sound_play.php?file=' + encodeURIComponent(nextFile));
            this._audioPickerAudio = audio;
            audio.addEventListener('ended', playNext);
            audio.addEventListener('error', () => this.stopAudioPickerPreview());
            const p = audio.play();
            if (p && typeof p.catch === 'function') {
                p.catch(() => this.stopAudioPickerPreview());
            }
        };
        playNext();
    }
};

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

// escapeHtml() alone is not safe for values embedded inside an inline
// onclick="fn('${...}')" handler: it neutralizes HTML but not the JS
// single-quoted string context, so a value containing a literal quote can
// still break out of the JS string. Use this instead for that specific case
// (JS-escape first, then HTML-escape the result for the surrounding attribute).
function escapeJsAttr(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/\\/g, '\\\\')
        .replace(/'/g, "\\'")
        .replace(/\n/g, '\\n')
        .replace(/\r/g, '\\r')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function safeSameOriginUrl(url, fallback) {
    const fb = typeof fallback === 'string' ? fallback : '/';
    if (typeof url !== 'string') return fb;
    const raw = url.trim();
    if (!raw || /[\x00-\x1f\x7f\\]/.test(raw)) return fb;
    try {
        const base = (window.location && window.location.origin && window.location.origin !== 'null')
            ? window.location.origin
            : (window.location && window.location.href ? new URL(window.location.href).origin : 'http://localhost');
        const parsed = new URL(raw, base);
        if ((parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.origin !== base) {
            return fb;
        }
        return parsed.pathname + parsed.search + parsed.hash;
    } catch (_) {
        return fb;
    }
}

function safeHttpUrl(url) {
    if (typeof url !== 'string') return '';
    const raw = url.trim();
    if (!raw || /[\x00-\x1f\x7f]/.test(raw)) return '';
    try {
        const parsed = new URL(raw, window.location ? window.location.href : 'http://localhost');
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return '';
        return parsed.href;
    } catch (_) {
        return '';
    }
}

function safeDataImageUrl(url) {
    if (typeof url !== 'string') return '';
    const raw = url.trim();
    if (/^data:image\/(?:png|jpeg|jpg|gif|webp|svg\+xml);base64,[A-Za-z0-9+/=\s]+$/i.test(raw)) {
        return raw;
    }
    return '';
}

window.safeSameOriginUrl = safeSameOriginUrl;
window.safeHttpUrl = safeHttpUrl;
window.safeDataImageUrl = safeDataImageUrl;

/**
 * Lazy-loads active extensions for quick-dial, transfer picker & operator search
 * instead of embedding every system user in every HTML layout payload.
 */
function ensureSystemExtensions() {
    if (Array.isArray(window.SYSTEM_EXTENSIONS) && window.SYSTEM_EXTENSIONS.length > 0 && window._systemExtensionsLoaded) {
        return Promise.resolve(window.SYSTEM_EXTENSIONS);
    }
    if (window._systemExtensionsPromise) {
        return window._systemExtensionsPromise;
    }
    if (typeof fetch !== 'function') {
        return Promise.resolve(Array.isArray(window.SYSTEM_EXTENSIONS) ? window.SYSTEM_EXTENSIONS : []);
    }
    window._systemExtensionsPromise = fetch('/api/extensions_lookup.php', {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
    })
        .then(r => (r.ok ? r.json() : null))
        .then(data => {
            if (data && data.success && Array.isArray(data.extensions)) {
                window.SYSTEM_EXTENSIONS = data.extensions;
                window._systemExtensionsLoaded = true;
                return window.SYSTEM_EXTENSIONS;
            }
            window._systemExtensionsPromise = null;
            return Array.isArray(window.SYSTEM_EXTENSIONS) ? window.SYSTEM_EXTENSIONS : [];
        })
        .catch(() => {
            window._systemExtensionsPromise = null;
            return Array.isArray(window.SYSTEM_EXTENSIONS) ? window.SYSTEM_EXTENSIONS : [];
        });
    return window._systemExtensionsPromise;
}
window.ensureSystemExtensions = ensureSystemExtensions;

// Unsubscribe browser Web Push cleanly before logout so shared workstations
// never receive another user's incoming-call / chat push notifications.
if (!window._aipbxLogoutPushBound) {
    window._aipbxLogoutPushBound = true;
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form || !form.matches || !form.matches('form[data-logout-form="1"]')) return;
        if (form.dataset.pushCleaned === '1') return;
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;
        e.preventDefault();
        form.dataset.pushCleaned = '1';
        let submitted = false;
        const finish = () => {
            if (submitted) return;
            submitted = true;
            if (typeof HTMLFormElement !== 'undefined' && HTMLFormElement.prototype && typeof HTMLFormElement.prototype.submit === 'function') {
                form.submit();
            }
        };
        const timer = setTimeout(finish, 400);
        navigator.serviceWorker.ready
            .then(reg => (reg && reg.pushManager ? reg.pushManager.getSubscription() : null))
            .then(sub => {
                if (!sub) return null;
                const endpointInput = form.querySelector('input[name="web_push_endpoint"]');
                if (endpointInput && sub.endpoint) {
                    endpointInput.value = String(sub.endpoint);
                }
                return sub.unsubscribe().catch(() => {});
            })
            .catch(() => {})
            .finally(() => {
                clearTimeout(timer);
                finish();
            });
    }, true);
}

// Legacy .field-help elements are upgraded by upgradeLegacyTooltips() to use
// the unified #aipbx-tooltip ([data-tip-tap="1"]) engine below.

// Bind Escape key listener to close active non-form overlay modals
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const openModals = document.querySelectorAll('.modal-overlay.active');
        openModals.forEach(m => { if (!m.querySelector('form')) UIHelper.closeOverlayModal(m); });
    }
});

/**
 * Generates a strong, complex SIP password (16 characters, cryptographically random).
 * Used by the "generate" buttons in system_users.php and extensions.php.
 */
function generateSipPassword(length = 16) {
    const chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*_-';
    let pwd = '';
    if (window.crypto && window.crypto.getRandomValues) {
        const array = new Uint8Array(length);
        window.crypto.getRandomValues(array);
        for (let i = 0; i < length; i++) {
            pwd += chars.charAt(array[i] % chars.length);
        }
    } else {
        for (let i = 0; i < length; i++) {
            pwd += chars.charAt(Math.floor(Math.random() * chars.length));
        }
    }
    return pwd;
}

/**
 * Header "Apply" (pending sync) dropdown & direct apply handling
 */
function toggleHeaderSyncDropdown(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const dropdown = document.getElementById('headerSyncDropdown');
    const btn = document.getElementById('header-sync-btn');
    if (!dropdown) return;
    
    const isOpen = dropdown.classList.contains('show');
    if (isOpen) {
        closeHeaderSyncDropdown();
    } else {
        dropdown.classList.add('show');
        if (btn) btn.classList.add('active');
    }
}

function closeHeaderSyncDropdown() {
    const dropdown = document.getElementById('headerSyncDropdown');
    const btn = document.getElementById('header-sync-btn');
    if (dropdown) dropdown.classList.remove('show');
    if (btn) btn.classList.remove('active');
}

// A change saved by a full page load: apply it now when "apply changes at once" is on.
document.addEventListener('DOMContentLoaded', function() {
    if (window.PENDING_AUTO_APPLY) executeDirectPendingSync(null, true);
});

// Close the menu when clicking outside the dropdown
document.addEventListener('click', function(e) {
    const container = document.getElementById('header-pending-sync-container');
    if (container && !container.contains(e.target)) {
        closeHeaderSyncDropdown();
    }
});

/** The welcome card's "Do not show again": closed for this user for good. */
function dismissWelcomeCard() {
    const card = document.getElementById('welcomeCard');
    if (card) card.remove();
    fetch('/api/welcome.php', {
        method: 'POST',
        headers: { 'X-CSRF-Token': window.CSRF_TOKEN || '', 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'csrf_token=' + encodeURIComponent(window.CSRF_TOKEN || '')
    }).catch(() => {});
}

/** Covers the page while changes are applied on their own ("apply changes at once"). */
function showApplyLock() {
    const lock = document.createElement('div');
    lock.className = 'modal-overlay active';
    lock.innerHTML = '<div class="card u-p-16 u-fw-600"><i class="fas fa-spinner fa-spin u-primary"></i> ' + __('js.ui.applying') + '</div>';
    document.body.appendChild(lock);
    return () => lock.remove();
}

function executeDirectPendingSync(event, lockScreen) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    closeHeaderSyncDropdown();

    const btn = document.getElementById('header-sync-btn');
    if (!btn || btn.disabled) return;

    const originalContent = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span class="d-none d-sm-inline">' + (window.LANG_APPLYING || __('js.ui.applying')) + '</span>';
    const unlock = lockScreen ? showApplyLock() : () => {};

    fetch('/api/pending_sync.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': window.CSRF_TOKEN || ''
        },
        body: JSON.stringify({ action: 'apply', csrf_token: window.CSRF_TOKEN || '' })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalContent;
        unlock();

        if (data.success) {
            if (typeof showFooterToast === 'function') {
                showFooterToast(data.message || __('js.ui.applied'), 'success');
            }
            if (typeof headerPhoneFollowExtension === 'function') {
                headerPhoneFollowExtension(data.user_extension || '');
            }
            // Success: hide the badges in the header and sidebar, reset the counters
            const headerContainer = document.getElementById('header-pending-sync-container');
            if (headerContainer) headerContainer.style.display = 'none';

            const sidebarBadge = document.getElementById('pending-sync-badge');
            if (sidebarBadge) sidebarBadge.style.display = 'none';

            const headerCount = document.getElementById('header-pending-sync-count');
            if (headerCount) headerCount.textContent = '0';
            const sidebarCount = document.getElementById('pending-sync-count');
            if (sidebarCount) sidebarCount.textContent = '0';
            const dropdownCount = document.getElementById('header-sync-dropdown-count');
            if (dropdownCount) dropdownCount.textContent = '0';

            const pageData = document.getElementById('spa-page-data');
            if (pageData) pageData.setAttribute('data-pending-sync-count', '0');

            // If we are on the /pending-sync page right now, reload that page too
            if (window.location.pathname === '/pending-sync') {
                if (typeof loadSPAPage === 'function') {
                    loadSPAPage('/pending-sync', false);
                } else {
                    window.location.reload();
                }
            }
        } else {
            if (typeof showFooterToast === 'function') {
                showFooterToast(data.error || __('js.ui.apply_failed'), 'danger');
            }
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = originalContent;
        unlock();
        console.error('Pending sync apply error:', err);
        if (typeof showFooterToast === 'function') {
            showFooterToast('' + __('js.common.connection_error_colon') + '' + err.message, 'danger');
        }
    });
}

/**
 * Universal Settings Tab Switcher
 */
function switchSettingsTab(tabKey, btn) {
    if (!btn) return;
    const tabContainer = btn.closest('.settings-tabs');
    if (tabContainer) {
        tabContainer.querySelectorAll('.settings-tab-btn').forEach(b => b.classList.remove('active'));
    }
    btn.classList.add('active');

    // Panes
    const root = btn.closest('form') || btn.closest('.spa-content-area') || document;
    root.querySelectorAll('.settings-tab-pane').forEach(p => {
        p.classList.remove('active');
        p.style.display = 'none';
    });

    const target = document.getElementById('tab_' + tabKey);
    if (target) {
        target.classList.add('active');
        target.style.display = 'block';
        if (typeof window.enhanceAllDataTables === 'function') {
            window.enhanceAllDataTables(target);
        }
        if (typeof window.applySystemUiPolish === 'function') {
            window.applySystemUiPolish(target);
        }
    }

    try {
        sessionStorage.setItem('active_settings_tab_' + window.location.pathname, tabKey);
    } catch(e) {}
}

// Restore saved settings tab on page load
document.addEventListener('DOMContentLoaded', () => {
    try {
        const savedTab = sessionStorage.getItem('active_settings_tab_' + window.location.pathname);
        if (savedTab) {
            const btn = document.querySelector(`.settings-tab-btn[data-tab="${savedTab}"]`);
            if (btn) btn.click();
        }
    } catch(e) {}
});

// Auto-switch to tab containing invalid input on form submission
document.addEventListener('invalid', function(e) {
    const pane = e.target.closest('.settings-tab-pane, .modal-tab-pane, .trunk-tab-pane, [data-tab-pane]');
    if (pane && (pane.style.display === 'none' || getComputedStyle(pane).display === 'none')) {
        const tabKey = pane.dataset.tabPane;
        const btn = tabKey === undefined
            ? document.querySelector(`[data-tab="${pane.id.replace(/^tab_/, '').replace(/^trunk_tab_/, '')}"]`)
            : Array.from(pane.parentElement.querySelectorAll('.ui-tab')).find(tab => tab.dataset.tab === tabKey);
        if (btn) btn.click();
        setTimeout(() => {
            try { e.target.focus(); } catch(err) {}
        }, 50);
    }
}, true);

// Global Floating Tooltip Engine & System-Wide UI Polish
(function () {
    if (window._aipbxTooltipInit) return;
    window._aipbxTooltipInit = true;

    const NATIVE_TITLE_SEL = '[title]:not(iframe):not(link):not(style):not(meta):not([data-native-title])';
    const BADGE_VARIANTS = ['badge-success', 'badge-danger', 'badge-warning', 'badge-info', 'badge-primary', 'badge-secondary'];
    const BADGE_STATUS_CLASS = {
        'badge-success': 'status-success',
        'badge-danger': 'status-danger',
        'badge-warning': 'status-warning',
        'badge-info': 'status-info',
        'badge-primary': 'status-info',
        'badge-secondary': 'status-muted'
    };

    let tooltipEl = null;
    let activeTarget = null;
    let pinnedTarget = null;

    function ensureTooltip(target) {
        const host = (target && typeof target.closest === 'function' ? target.closest('dialog[open]') : null) || document.body;
        if (!tooltipEl) {
            tooltipEl = document.createElement('div');
            tooltipEl.id = 'aipbx-tooltip';
            tooltipEl.setAttribute('role', 'tooltip');
        }
        if (tooltipEl.parentNode !== host) {
            host.appendChild(tooltipEl);
        }
        return tooltipEl;
    }

    function positionTooltip(target, el) {
        const rect = target.getBoundingClientRect();
        const tipRect = el.getBoundingClientRect();
        const gap = 8;
        let top = rect.top - tipRect.height - gap;
        if (top < 8) {
            top = rect.bottom + gap;
        }
        if (top + tipRect.height > window.innerHeight - 8) {
            top = Math.max(8, window.innerHeight - tipRect.height - 8);
        }
        let left = rect.left + (rect.width / 2) - (tipRect.width / 2);
        const maxLeft = Math.max(10, window.innerWidth - tipRect.width - 10);
        left = Math.min(Math.max(10, left), maxLeft);
        el.style.top = Math.round(top) + 'px';
        el.style.left = Math.round(left) + 'px';
    }

    function showTooltip(target) {
        if (!target) return;
        const text = (target.getAttribute('data-tip') || '').trim();
        if (!text) return;
        const el = ensureTooltip(target);
        el.textContent = text;
        el.classList.remove('is-visible');
        el.style.top = '-9999px';
        el.style.left = '-9999px';
        activeTarget = target;
        positionTooltip(target, el);
        el.classList.add('is-visible');
    }

    function hideTooltip() {
        if (tooltipEl) {
            tooltipEl.classList.remove('is-visible');
        }
        activeTarget = null;
        pinnedTarget = null;
    }

    function promoteNativeTitle(el) {
        if (!el || !el.hasAttribute || !el.hasAttribute('title')) return;
        const title = (el.getAttribute('title') || '').replace(/\s+/g, ' ').trim();
        el.removeAttribute('title');
        if (!title) return;
        const fromTitle = el.getAttribute('data-tip-from-title') === '1';
        if (fromTitle || !el.hasAttribute('data-tip') || !(el.getAttribute('data-tip') || '').trim()) {
            el.setAttribute('data-tip', title);
            el.setAttribute('data-tip-from-title', '1');
        }
        if (el.matches('a, button, [role="button"]') &&
            !el.hasAttribute('aria-label') &&
            !el.hasAttribute('aria-labelledby') &&
            !(el.textContent || '').trim()) {
            el.setAttribute('aria-label', title);
        }
        if (!el.closest('a, button, input, select, textarea, label, summary, [onclick], [role="button"], [tabindex]')) {
            el.setAttribute('data-tip-tap', '1');
        }
    }

    function ensureIconButtonAriaLabels(root) {
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('button[data-tip], a[data-tip], [role="button"][data-tip]').forEach((el) => {
            if (el.hasAttribute('aria-label') || el.hasAttribute('aria-labelledby')) return;
            if ((el.textContent || '').replace(/\s+/g, '').trim() !== '') return;
            const tip = (el.getAttribute('data-tip') || '').replace(/\s+/g, ' ').trim();
            if (tip) {
                el.setAttribute('aria-label', tip);
            }
        });
        const closeLabel = (window.I18N && (window.I18N['js.common.close'] || window.I18N['common.close'])) || 'Close';
        scope.querySelectorAll('.modal-header button').forEach((btn) => {
            if (btn.hasAttribute('aria-label') || btn.hasAttribute('aria-labelledby')) return;
            if ((btn.textContent || '').replace(/\s+/g, '').trim() !== '') return;
            if (!btn.querySelector('i.fa-times, i.fa-xmark')) return;
            btn.setAttribute('aria-label', closeLabel);
            if (!btn.hasAttribute('data-tip')) {
                btn.setAttribute('data-tip', closeLabel);
            }
        });
    }

    function upgradeNativeTitles(root) {
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll(NATIVE_TITLE_SEL).forEach(promoteNativeTitle);
    }

    function upgradeLegacyTooltips(root) {
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('.field-help').forEach((el) => {
            if (el.dataset.legacyTipUpgraded === '1') return;
            const tipNode = el.querySelector('.field-help-tip');
            const tipText = ((tipNode ? tipNode.textContent : '') ||
                el.getAttribute('data-tip') ||
                el.getAttribute('data-tooltip') ||
                el.getAttribute('title') || '').replace(/\s+/g, ' ').trim();
            if (tipNode) tipNode.remove();
            if (!tipText) return;
            el.setAttribute('data-tip', tipText);
            el.setAttribute('data-tip-tap', '1');
            el.setAttribute('aria-label', tipText);
            el.removeAttribute('title');
            el.removeAttribute('data-tooltip');
            el.classList.add('ui-hint-icon');
            el.innerHTML = '<i class="fas fa-info-circle" aria-hidden="true"></i>';
            el.dataset.legacyTipUpgraded = '1';
        });

        scope.querySelectorAll('[data-tooltip]').forEach((el) => {
            const tipText = (el.getAttribute('data-tooltip') || '').replace(/\s+/g, ' ').trim();
            el.removeAttribute('data-tooltip');
            if (!tipText) return;
            if (!el.hasAttribute('data-tip') || !(el.getAttribute('data-tip') || '').trim()) {
                el.setAttribute('data-tip', tipText);
            }
            if (el.hasAttribute('title')) el.removeAttribute('title');
            if (!el.matches('a, button, input, select, textarea, [onclick]')) {
                el.setAttribute('data-tip-tap', '1');
            }
        });
    }

    function compactHeaderStatusBadges(root) {
        if (window.location && window.location.pathname && window.location.pathname.indexOf('/ui-kit') === 0) {
            return;
        }
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('.card-header > .card-title > .badge').forEach((badge) => {
            if (badge.dataset.badgeCompacted === '1') return;
            if (badge.classList.contains('keep-badge') || badge.hasAttribute('data-keep-badge')) return;
            if ((badge.id || '').trim() !== '') return;
            if (badge.querySelector('a, button, input, select')) return;

            const text = (badge.textContent || '').replace(/\s+/g, ' ').trim();
            if (!text) return;
            if (/^\d+(\s|$|\+)/.test(text) || /^v?\d+\.\d+/i.test(text) || /^#/.test(text) || /[—–]/.test(text)) {
                return;
            }

            const variant = BADGE_VARIANTS.find((cls) => badge.classList.contains(cls));
            if (!variant) return;

            const alwaysCompact = variant === 'badge-success' || variant === 'badge-danger' || variant === 'badge-warning';
            if (!alwaysCompact) {
                const looksVerboseStatus = text.includes(':') ||
                    text.length >= 14 ||
                    /^(off|inactive|passive|disabled|kapalı|pasif|devre dışı|çalışmıyor|inaktiv|aus)$/i.test(text);
                if (!looksVerboseStatus) return;
            }

            const origTitle = (badge.getAttribute('data-tip') || badge.getAttribute('title') || '').replace(/\s+/g, ' ').trim();
            const tip = (origTitle && origTitle.toLowerCase() !== text.toLowerCase()) ? (text + ' — ' + origTitle) : text;
            const statusCls = BADGE_STATUS_CLASS[variant] || 'status-muted';

            const pill = document.createElement('button');
            pill.type = 'button';
            pill.className = 'ui-status-icon-pill ' + statusCls;
            pill.setAttribute('data-tip', tip);
            pill.setAttribute('data-tip-tap', '1');
            pill.setAttribute('aria-label', tip);
            pill.dataset.badgeCompacted = '1';

            const existingIcon = badge.querySelector('i');
            if (existingIcon) {
                const icon = existingIcon.cloneNode(true);
                icon.setAttribute('aria-hidden', 'true');
                icon.style.removeProperty('color');
                icon.classList.remove('u-success', 'u-danger', 'u-warning', 'u-primary', 'u-info', 'u-muted');
                pill.appendChild(icon);
            } else {
                let iconClass = 'fas fa-pause-circle';
                if (variant === 'badge-warning' && /experimental|deneysel|experimentell/i.test(text)) {
                    iconClass = 'fas fa-flask';
                } else if (variant === 'badge-success') {
                    iconClass = 'fas fa-check-circle';
                } else if (variant === 'badge-danger') {
                    iconClass = 'fas fa-exclamation-triangle';
                } else if (variant === 'badge-warning') {
                    iconClass = 'fas fa-exclamation-circle';
                } else if (variant === 'badge-info' || variant === 'badge-primary') {
                    iconClass = 'fas fa-info-circle';
                }
                const icon = document.createElement('i');
                icon.className = iconClass;
                icon.setAttribute('aria-hidden', 'true');
                pill.appendChild(icon);
            }

            badge.replaceWith(pill);
        });
    }

    function compactRedundantTabHeaders(root) {
        if (window.location && window.location.pathname && window.location.pathname.indexOf('/ui-kit') === 0) {
            return;
        }
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('[data-tab-pane], .settings-tab-pane').forEach((pane) => {
            const firstCard = pane.querySelector(':scope > .card:first-of-type, :scope > form > .card:first-of-type');
            const header = firstCard
                ? firstCard.querySelector(':scope > .card-header')
                : pane.querySelector(':scope > .card-header');
            if (!header || header.dataset.tabHeaderCompacted === '1') return;
            if (header.classList.contains('keep-header') || header.hasAttribute('data-keep-header')) return;
            // Never hide headers that contain interactive controls or status badges/pills
            if (header.querySelector('button, a, form, input, select, .badge, .ui-status-icon-pill')) return;
            header.hidden = true;
            header.classList.add('tab-header-compacted');
            header.dataset.tabHeaderCompacted = '1';
        });
    }

    function compactVerboseButtons(root) {
        if (window.location && window.location.pathname && window.location.pathname.indexOf('/ui-kit') === 0) {
            return;
        }
        const scope = root && root.querySelectorAll ? root : document;
        const selector = (scope !== document && scope.closest && scope.closest('.content-area'))
            ? '.btn'
            : '.content-area .btn';
        scope.querySelectorAll(selector).forEach((btn) => {
            if (btn.dataset.verboseBtnCompacted === '1') return;
            if (btn.classList.contains('keep-label') || btn.hasAttribute('data-keep-label')) return;
            if (btn.classList.contains('ui-tab') || btn.classList.contains('settings-tab-btn') ||
                btn.classList.contains('btn-help') || btn.classList.contains('ui-hint-icon') ||
                btn.classList.contains('ui-status-icon-pill') || btn.classList.contains('dt-page-btn') ||
                btn.classList.contains('btn-icon') || btn.classList.contains('btn-compact-icon')) {
                return;
            }
            if (!btn.querySelector(':scope > i')) return;
            if (btn.querySelector('input, select')) return;

            const btnText = (btn.textContent || '').replace(/\s+/g, ' ').trim();
            // Keep single-word buttons (e.g. Save, Cancel, Delete, Add, Search) as-is; compact 2+ words
            if (!btnText || !/\s/.test(btnText)) return;

            const existingTip = (btn.getAttribute('data-tip') || btn.getAttribute('title') || btn.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim();
            const tip = (existingTip && existingTip.length >= btnText.length) ? existingTip : btnText;

            btn.setAttribute('data-tip', tip);
            btn.setAttribute('aria-label', btnText);
            if (btn.hasAttribute('title')) {
                btn.removeAttribute('title');
            }
            Array.from(btn.childNodes).forEach((node) => {
                if (node.nodeType === Node.TEXT_NODE) {
                    node.remove();
                } else if (node.nodeType === Node.ELEMENT_NODE && !node.matches('i, svg, .badge')) {
                    node.remove();
                }
            });
            btn.classList.add('btn-icon', 'btn-compact-icon');
            btn.dataset.verboseBtnCompacted = '1';
        });
    }

    function compactHeaderButtons(root) {
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll(':is(.card-header, .page-actions) .btn').forEach((btn) => {
            if (btn.classList.contains('keep-label') || btn.hasAttribute('data-keep-label')) return;
            if (!btn.querySelector(':scope > i')) return;

            const btnText = (btn.textContent || '').replace(/\s+/g, ' ').trim();
            const existingTip = (btn.getAttribute('data-tip') || btn.getAttribute('title') || btn.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim();
            const tip = (existingTip && existingTip.length >= btnText.length) ? existingTip : (btnText || existingTip);

            if (tip) {
                btn.setAttribute('data-tip', tip);
                btn.setAttribute('aria-label', btnText || tip);
            }
            if (btn.hasAttribute('title')) {
                btn.removeAttribute('title');
            }
            Array.from(btn.childNodes).forEach((node) => {
                if (node.nodeType === Node.TEXT_NODE) {
                    node.remove();
                } else if (node.nodeType === Node.ELEMENT_NODE && !node.matches('i, svg, .badge')) {
                    node.remove();
                }
            });
            btn.classList.add('btn-icon', 'btn-compact-icon');
            btn.dataset.headerBtnCompacted = '1';
        });
    }

    let lastTouchAt = 0;
    document.addEventListener('touchstart', () => {
        lastTouchAt = Date.now();
    }, { passive: true, capture: true });

    document.addEventListener('pointerdown', (e) => {
        if (e.pointerType === 'touch') {
            lastTouchAt = Date.now();
        }
        const tapTarget = e.target && e.target.closest ? e.target.closest('.ui-hint-icon, [data-tip-tap="1"]') : null;
        if (!tapTarget) {
            hideTooltip();
        }
    }, true);

    document.addEventListener('mouseover', (e) => {
        // A tap fires mouseover too, right after its touch events: that is what lastTouchAt skips.
        // No (hover: none) test here: Chrome reports it for a real mouse in remote desktop
        // sessions and virtual machines, and the icon buttons then had no tooltip at all.
        if (Date.now() - lastTouchAt < 700) return;
        const titled = e.target && e.target.closest ? e.target.closest(NATIVE_TITLE_SEL) : null;
        if (titled) promoteNativeTitle(titled);
        const target = e.target && e.target.closest ? e.target.closest('[data-tip]') : null;
        if (!target) return;
        if (target !== activeTarget) {
            showTooltip(target);
        }
    });

    document.addEventListener('mouseout', (e) => {
        const fromTip = e.target && e.target.closest ? e.target.closest('[data-tip]') : null;
        if (!fromTip) return;
        const toTip = e.relatedTarget && e.relatedTarget.closest ? e.relatedTarget.closest('[data-tip]') : null;
        if (toTip !== fromTip && pinnedTarget !== fromTip) {
            hideTooltip();
        }
    });

    document.addEventListener('focusin', (e) => {
        if (Date.now() - lastTouchAt < 700) return;
        const titled = e.target && e.target.closest ? e.target.closest(NATIVE_TITLE_SEL) : null;
        if (titled) promoteNativeTitle(titled);
        const target = e.target && e.target.closest ? e.target.closest('[data-tip]') : null;
        if (!target) return;
        try {
            if (!target.matches(':focus-visible')) return;
        } catch (_) {}
        showTooltip(target);
    });

    document.addEventListener('focusout', (e) => {
        const fromTip = e.target && e.target.closest ? e.target.closest('[data-tip]') : null;
        if (fromTip && pinnedTarget !== fromTip) {
            hideTooltip();
        }
    });

    document.addEventListener('click', (e) => {
        const tapTarget = e.target && e.target.closest ? e.target.closest('.ui-hint-icon, [data-tip-tap="1"]') : null;
        if (tapTarget) {
            e.preventDefault();
            e.stopPropagation();
            if (pinnedTarget === tapTarget && tooltipEl && tooltipEl.classList.contains('is-visible')) {
                hideTooltip();
            } else {
                pinnedTarget = tapTarget;
                showTooltip(tapTarget);
            }
            return;
        }
        hideTooltip();
    });

    document.addEventListener('scroll', hideTooltip, true);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') hideTooltip();
    });

    function createHintButton(text) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ui-hint-icon';
        btn.setAttribute('data-tip', text);
        btn.setAttribute('data-tip-tap', '1');
        btn.setAttribute('aria-label', text);
        btn.innerHTML = '<i class="fas fa-info-circle" aria-hidden="true"></i>';
        return btn;
    }

    function markHintCompacted(el) {
        el.hidden = true;
        el.classList.add('ui-hint-compacted');
        el.dataset.hintCompacted = '1';
    }

    function extractHintText(el, minLen) {
        if (!el || el.dataset.hintCompacted) return '';
        if (el.classList.contains('keep-hint') || el.hasAttribute('data-keep-hint')) return '';
        if (el.classList.contains('u-danger') || el.classList.contains('text-danger') ||
            el.classList.contains('u-success') || el.classList.contains('u-warning') ||
            el.classList.contains('alert')) return '';
        if ((el.id || '').trim() !== '') return '';
        if (el.querySelector('a, button, input, select, textarea')) return '';

        const text = (el.textContent || '').replace(/\s+/g, ' ').trim();
        return text.length >= minLen ? text : '';
    }

    function attachHintToTarget(target, text) {
        if (!target || !text) return;
        const existing = target.querySelector('.ui-hint-icon');
        if (existing) {
            const prevTip = (existing.getAttribute('data-tip') || '').trim();
            if (prevTip && prevTip.toLowerCase().indexOf(text.toLowerCase()) === -1) {
                const merged = prevTip + ' — ' + text;
                existing.setAttribute('data-tip', merged);
                existing.setAttribute('aria-label', merged);
            }
            return;
        }
        target.appendChild(createHintButton(text));
    }

    function compactFormHints(root) {
        const scope = root && root.querySelectorAll ? root : document;

        // Pass A: .form-group hints
        scope.querySelectorAll('.form-group small, .form-group .u-hint, .form-group .form-hint, .form-group .help-text').forEach((el) => {
            const text = extractHintText(el, 25);
            if (!text) return;

            const group = el.closest('.form-group');
            if (!group) return;
            let label = group.querySelector('.form-label');
            if (!label) {
                label = Array.from(group.children).find((child) => child.tagName === 'LABEL') || null;
            }
            if (!label) return;

            // Append inline inside <label> (including checkbox/radio labels) and merge if an (i) icon already exists
            attachHintToTarget(label, text);
            markHintCompacted(el);
        });

        // Pass B: on/off setting descriptions (.dpr-setting-desc)
        scope.querySelectorAll('.dpr-setting-desc').forEach((el) => {
            const text = extractHintText(el, 25);
            if (!text) return;
            const row = el.closest('.dpr-setting');
            const titleEl = row ? row.querySelector('.dpr-setting-title') : null;
            if (!titleEl) return;
            attachHintToTarget(titleEl, text);
            markHintCompacted(el);
        });

        // Pass C: section muted descriptions directly below a heading or sub-card header
        scope.querySelectorAll('.card p.u-muted, .card p.text-muted, .card p.u-hint, .card div.u-muted, .card div.u-hint').forEach((el) => {
            const text = extractHintText(el, 35);
            if (!text) return;
            if (el.closest('.form-group, .alert, .module-help-box, .empty-table-box, .table-responsive, table, .cc-board-kpi-grid, #dashLive')) {
                return;
            }
            const card = el.closest('.card');
            if (!card || !card.querySelector('form, table, .form-group, select, input, .u-grid-2, .grid-2')) {
                return;
            }
            const prev = el.previousElementSibling;
            if (!prev) return;

            if (prev.matches('h3, h4, .u-fw-700')) {
                attachHintToTarget(prev, text);
                markHintCompacted(el);
            } else if (prev.matches('.card-header') && !prev.hidden && !card.classList.contains('page-header-card') &&
                       card.closest('.tabbed-page, .settings-tab-pane, .tab-pane, [data-tab-pane]')) {
                const titleEl = prev.querySelector('.card-title');
                if (titleEl) {
                    attachHintToTarget(titleEl, text);
                    markHintCompacted(el);
                }
            }
        });

        // Pass D: inline hints directly below action buttons outside .form-group
        scope.querySelectorAll('button + small.u-hint, a.btn + small.u-hint').forEach((el) => {
            if (el.closest('.form-group')) return;
            const text = extractHintText(el, 25);
            if (!text) return;
            const prevBtn = el.previousElementSibling;
            if (!prevBtn) return;
            prevBtn.insertAdjacentElement('afterend', createHintButton(text));
            markHintCompacted(el);
        });

        // Pass E: long informational <small> / <p> hints outside .form-group inside tabs or cards
        scope.querySelectorAll(':is([data-tab-pane], .settings-tab-pane, .card-body, .card) :is(small.u-muted, small.text-muted, small.u-hint, p.u-muted, p.text-muted, p.u-hint)').forEach((el) => {
            if (el.closest('.form-group, .alert, .module-help-box, .empty-table-box, .table-responsive, table, .cc-board-kpi-grid, #dashLive, .modal-footer')) {
                return;
            }
            const text = extractHintText(el, 25);
            if (!text) return;

            let anchor = null;
            let sib = el.previousElementSibling;
            while (sib) {
                if (!sib.hidden && !sib.classList.contains('ui-hint-compacted') && !sib.classList.contains('tab-header-compacted')) {
                    if (sib.matches('h3, h4, label, .form-label, .u-fw-700, .u-fw-600')) {
                        anchor = sib;
                        break;
                    }
                    if (sib.matches('.card-header')) {
                        anchor = sib.querySelector('.card-title');
                        if (anchor) break;
                    }
                    const innerHeading = sib.querySelector('label.form-label, h3, h4');
                    if (innerHeading && !innerHeading.closest('.form-group')) {
                        anchor = innerHeading;
                        break;
                    }
                }
                sib = sib.previousElementSibling;
            }

            if (anchor) {
                attachHintToTarget(anchor, text);
            } else {
                el.insertAdjacentElement('beforebegin', createHintButton(text));
            }
            markHintCompacted(el);
        });
    }

    function attachTruncatedTitleTooltips(root) {
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('.page-title-text').forEach((el) => {
            if (el.hasAttribute('data-tip')) return;
            if (el.scrollWidth > el.clientWidth + 1) {
                const text = (el.textContent || '').replace(/\s+/g, ' ').trim();
                if (text) {
                    el.setAttribute('data-tip', text);
                    el.setAttribute('data-tip-tap', '1');
                }
            }
        });
    }

    function mergeTabHeaderIntoTableToolbar(root) {
        if (window.location && window.location.pathname && window.location.pathname.indexOf('/ui-kit') === 0) {
            return;
        }
        const scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('[data-tab-pane], .settings-tab-pane, .tab-pane').forEach((pane) => {
            const bars = pane.querySelectorAll('.dt-controls-bar');
            // Only merge when the tab pane has a single DataTable (never hide headers of multi-table stacked panes)
            if (bars.length !== 1) return;
            const lengthBox = bars[0].querySelector('.dt-length-box');
            if (!lengthBox) return;

            const firstCard = pane.querySelector(':scope > .card:first-of-type, :scope > form > .card:first-of-type');
            const header = firstCard
                ? firstCard.querySelector(':scope > .card-header')
                : pane.querySelector(':scope > .card-header');
            if (!header || header.dataset.dtHeaderMerged === '1') return;
            if (header.classList.contains('keep-header') || header.hasAttribute('data-keep-header')) return;
            if (header.closest('.page-header-card')) return;

            const titleEl = header.querySelector('.card-title');
            if (titleEl && titleEl.querySelector('.badge, .ui-status-icon-pill')) {
                return;
            }

            let actionsBox = lengthBox.querySelector('.dt-toolbar-actions');
            if (!actionsBox) {
                actionsBox = document.createElement('div');
                actionsBox.className = 'dt-toolbar-actions';
                lengthBox.appendChild(actionsBox);
            }

            // 1. Move any (i) hint icon from the title (or immediately after the header) and style as standard [?] help button
            const hintButtons = [];
            if (titleEl) {
                titleEl.querySelectorAll('.ui-hint-icon').forEach((hb) => hintButtons.push(hb));
            }
            const nextSib = header.nextElementSibling;
            if (nextSib && nextSib.classList && nextSib.classList.contains('ui-hint-icon')) {
                hintButtons.push(nextSib);
            }
            hintButtons.forEach((hb) => {
                hb.classList.remove('ui-hint-icon');
                hb.classList.add('btn-help');
                const icon = hb.querySelector('i');
                if (icon) {
                    icon.className = 'fas fa-question-circle';
                }
                actionsBox.appendChild(hb);
            });

            // 2. Move all action controls (help buttons, + Add buttons, links, forms) via appendChild to preserve event listeners
            Array.from(header.children).forEach((child) => {
                if (child === titleEl) return;
                if (child.matches('button, a, form, select')) {
                    actionsBox.appendChild(child);
                } else {
                    Array.from(child.children).forEach((grandChild) => {
                        actionsBox.appendChild(grandChild);
                    });
                }
            });

            if (actionsBox.children.length === 0) {
                actionsBox.remove();
            }

            header.hidden = true;
            header.classList.add('tab-header-compacted');
            header.dataset.tabHeaderCompacted = '1';
            header.dataset.dtHeaderMerged = '1';
        });
    }

    function applySystemUiPolish(root) {
        compactHeaderStatusBadges(root);
        compactHeaderButtons(root);
        compactRedundantTabHeaders(root);
        compactVerboseButtons(root);
        upgradeLegacyTooltips(root);
        upgradeNativeTitles(root);
        ensureIconButtonAriaLabels(root);
        attachTruncatedTitleTooltips(root);
        compactFormHints(root);
        mergeTabHeaderIntoTableToolbar(root);
    }

    function markDirtyForm(e) {
        if (!e.isTrusted) return;
        const target = e.target;
        if (!target || !target.closest) return;
        const form = target.closest('.content-area form');
        if (!form || form.classList.contains('no-dirty-track')) return;
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
        if (target.closest('.dt-controls-bar, [data-dt-before], [data-dt-after], [data-check-picker-search]')) return;
        form.dataset.uiDirty = '1';
    }
    document.addEventListener('input', markDirtyForm, true);
    document.addEventListener('change', markDirtyForm, true);

    // Delegated interactions for uiCheckPicker (filter, select all, clear, live counter)
    document.addEventListener('input', (e) => {
        const input = e.target && e.target.closest ? e.target.closest('[data-check-picker-search]') : null;
        if (!input) return;
        const picker = input.closest('[data-check-picker]');
        if (!picker) return;
        const q = String(input.value || '').trim().toLowerCase();
        picker.querySelectorAll('.ui-check-picker-item').forEach(item => {
            const hay = String(item.dataset.checkSearch || item.textContent || '').toLowerCase();
            item.hidden = q !== '' && hay.indexOf(q) === -1;
        });
    }, true);

    document.addEventListener('change', (e) => {
        const cb = e.target && e.target.matches && e.target.matches('[data-check-picker] input[type="checkbox"]') ? e.target : null;
        if (!cb) return;
        const picker = cb.closest('[data-check-picker]');
        if (picker && window.UIHelper) window.UIHelper.refreshCheckPicker(picker);
    }, true);

    document.addEventListener('click', (e) => {
        const allBtn = e.target && e.target.closest ? e.target.closest('[data-check-picker-all], [data-check-picker-none]') : null;
        if (!allBtn) return;
        const picker = allBtn.closest('[data-check-picker]');
        if (!picker) return;
        const want = allBtn.hasAttribute('data-check-picker-all');
        let changed = false;
        picker.querySelectorAll('.ui-check-picker-item').forEach(item => {
            if (item.hidden) return;
            const cb = item.querySelector('input[type="checkbox"]');
            if (!cb || cb.disabled || cb.checked === want) return;
            cb.checked = want;
            changed = true;
        });
        if (window.UIHelper) window.UIHelper.refreshCheckPicker(picker);
        if (changed) {
            const form = picker.closest('.content-area form');
            if (form && !form.classList.contains('no-dirty-track')) form.dataset.uiDirty = '1';
            const firstCb = picker.querySelector('input[type="checkbox"]');
            if (firstCb) firstCb.dispatchEvent(new Event('change', { bubbles: true }));
        }
    });

    document.addEventListener('click', (e) => {
        if (!e.isTrusted) return;
        const btn = e.target && e.target.closest ? e.target.closest('button.ui-tab[data-tab]') : null;
        if (!btn || btn.disabled) return;
        if (window.location && window.location.pathname && window.location.pathname.indexOf('/ui-kit') === 0) return;
        if (btn.closest('form, .modal-card, #chat-sidebar, #contacts-page, [data-plugin-settings-tabs], [data-messaging-admin], [data-admin-tabs], [data-no-tab-refresh]')) return;
        if (btn.hasAttribute('data-no-tab-refresh')) return;
        const tabBar = btn.closest('.ui-tabs');
        const tabBarParent = tabBar && tabBar.parentElement;
        const hasServerPanes = !!(tabBarParent && (
            tabBarParent.querySelector(':scope > [data-tab-pane]')
            || (tabBarParent.parentElement && tabBarParent.parentElement.querySelector(':scope > [data-tab-pane]'))
        ));
        if (!hasServerPanes) return;

        const tabKey = (btn.getAttribute('data-tab') || '').trim();
        if (!tabKey) return;

        const url = new URL(window.location.href);
        url.searchParams.set('tab', tabKey);
        const targetUrl = url.pathname + url.search + url.hash;
        window.history.replaceState({ url: targetUrl }, '', targetUrl);
        if (typeof window._spaSyncCurrentUrl === 'function') {
            window._spaSyncCurrentUrl(targetUrl);
        }
    });

    window.compactFormHints = compactFormHints;
    window.mergeTabHeaderIntoTableToolbar = mergeTabHeaderIntoTableToolbar;
    window.applySystemUiPolish = applySystemUiPolish;
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => applySystemUiPolish(document));
    } else {
        applySystemUiPolish(document);
    }
    document.addEventListener('spa:pageLoaded', () => {
        if (window.UIHelper && typeof window.UIHelper.stopAudioPickerPreview === 'function') {
            window.UIHelper.stopAudioPickerPreview();
        }
        hideTooltip();
        applySystemUiPolish(document);
    });
})();


