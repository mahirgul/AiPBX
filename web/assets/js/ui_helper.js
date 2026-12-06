/**
 * AI PBX Universal UI & Frontend Helper Suite
 */
const UIHelper = {
    /**
     * Show Modal Element
     */
    showModal(modalId) {
        const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
        if (modal) {
            modal.classList.add('show');
            modal.style.display = 'block';
            document.body.classList.add('modal-open');
        }
    },

    /**
     * Hide Modal Element
     */
    closeModal(modalId) {
        const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
        if (modal) {
            modal.classList.remove('show');
            modal.style.display = 'none';
            document.body.classList.remove('modal-open');
        }
    },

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
        panes.forEach((pane) => {
            pane.hidden = pane.getAttribute('data-tab-pane') !== btn.getAttribute('data-tab');
        });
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
        const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
        if (modal) {
            modal.style.display = 'none';
            modal.classList.remove('active');
        }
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

// Field-level help icons (.field-help): tap-to-toggle for touch devices,
// since CSS :hover alone doesn't work on tap. Delegated so it also covers
// icons inside modals that aren't in the DOM's visible area yet.
document.addEventListener('click', function(e) {
    const icon = e.target.closest ? e.target.closest('.field-help') : null;
    document.querySelectorAll('.field-help.active').forEach(el => {
        if (el !== icon) el.classList.remove('active');
    });
    if (icon) {
        icon.classList.toggle('active');
        e.preventDefault();
    }
});

// Bind Escape key listener to close active modals
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const openModals = document.querySelectorAll('.modal[style*="display: block"]');
        openModals.forEach(m => { if (!m.querySelector('form')) UIHelper.closeModal(m); });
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

