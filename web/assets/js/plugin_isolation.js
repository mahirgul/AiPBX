'use strict';

(() => {
    function initPluginIsolation() {
        const card = document.getElementById('pluginIsolationCard');
        if (!card || card.dataset.bound === '1') {
            return;
        }
        card.dataset.bound = '1';

        const slug = card.dataset.slug || '';
        const csrf = card.dataset.csrf || window.CSRF_TOKEN || '';
        const txt = {
            loading: card.dataset.textLoading || '',
            emptyLogs: card.dataset.textEmptyLogs || '',
            error: card.dataset.textError || '',
            connected: card.dataset.textConnected || '',
            offline: card.dataset.textOffline || '',
            active: card.dataset.textActive || '',
            inactive: card.dataset.textInactive || '',
            failed: card.dataset.textFailed || '',
        };

        const logsBtn = document.getElementById('pluginLogsBtn');
        const logsModal = document.getElementById('pluginLogsModal');
        const logsOutput = document.getElementById('pluginLogsOutput');
        const logsRefreshBtn = document.getElementById('pluginLogsRefreshBtn');
        const logsCloseBtn = document.getElementById('pluginLogsCloseBtn');
        const logsFooterCloseBtn = document.getElementById('pluginLogsFooterCloseBtn');
        const restartForm = document.getElementById('pluginRestartForm');
        const restartBtn = document.getElementById('pluginRestartBtn');
        const unitBadge = document.getElementById('pluginUnitStateBadge');
        const socketBadge = document.getElementById('pluginSocketStateBadge');

        function toast(msg, kind) {
            if (typeof window.showFooterToast === 'function' && msg) {
                window.showFooterToast(msg, kind);
            }
        }

        function setBadge(el, cls, label) {
            if (!el) return;
            el.className = 'badge u-fs-11 ' + cls;
            el.textContent = label;
        }

        function applyStatus(st) {
            if (!st || !st.isolated) return;
            if (unitBadge) {
                const active = st.active_state || 'inactive';
                if (active === 'active') {
                    setBadge(unitBadge, 'badge-success', txt.active + (st.sub_state ? ' (' + st.sub_state + ')' : ''));
                } else if (active === 'failed') {
                    setBadge(unitBadge, 'badge-danger', txt.failed);
                } else {
                    setBadge(unitBadge, 'badge-warning', txt.inactive + (active !== 'inactive' ? ' (' + active + ')' : ''));
                }
            }
            if (socketBadge) {
                if (st.socket_exists && st.health_ok) {
                    setBadge(socketBadge, 'badge-success', txt.connected);
                } else if (st.socket_exists) {
                    setBadge(socketBadge, 'badge-warning', txt.offline);
                } else {
                    setBadge(socketBadge, 'badge-secondary', txt.offline);
                }
            }
        }

        function loadLogs() {
            if (!logsOutput || !slug) return;
            logsOutput.textContent = txt.loading;
            fetch('/api/plugin_service.php?action=logs&slug=' + encodeURIComponent(slug) + '&lines=120', {
                cache: 'no-store',
                credentials: 'same-origin',
            })
                .then((res) => res.json())
                .then((data) => {
                    if (!data || !data.success) {
                        logsOutput.textContent = (data && data.error) ? data.error : txt.error;
                        return;
                    }
                    const text = (data.logs || '').trim();
                    logsOutput.textContent = text !== '' ? text : txt.emptyLogs;
                    logsOutput.scrollTop = logsOutput.scrollHeight;
                })
                .catch(() => {
                    logsOutput.textContent = txt.error;
                });
        }

        if (logsBtn && logsModal) {
            logsBtn.addEventListener('click', () => {
                if (window.UIHelper && typeof window.UIHelper.openOverlayModal === 'function') {
                    window.UIHelper.openOverlayModal(logsModal);
                } else {
                    logsModal.style.display = 'flex';
                    logsModal.classList.add('active');
                }
                loadLogs();
            });
        }

        [logsCloseBtn, logsFooterCloseBtn].forEach((btn) => {
            if (!btn || !logsModal) return;
            btn.addEventListener('click', () => {
                if (window.UIHelper && typeof window.UIHelper.closeOverlayModal === 'function') {
                    window.UIHelper.closeOverlayModal(logsModal);
                } else {
                    logsModal.style.display = 'none';
                    logsModal.classList.remove('active');
                }
            });
        });

        if (logsRefreshBtn) {
            logsRefreshBtn.addEventListener('click', loadLogs);
        }

        if (restartForm) {
            restartForm.addEventListener('submit', (e) => {
                e.preventDefault();
                if (!slug || !restartBtn || restartBtn.disabled) return;
                restartBtn.disabled = true;
                const body = new URLSearchParams({
                    action: 'restart',
                    slug: slug,
                    csrf_token: csrf,
                });
                fetch('/api/plugin_service.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString(),
                })
                    .then((res) => res.json())
                    .then((data) => {
                        restartBtn.disabled = false;
                        if (data && data.success) {
                            toast(data.message || '', 'success');
                            if (data.status) applyStatus(data.status);
                        } else {
                            toast((data && (data.error || data.message)) || txt.error, 'danger');
                        }
                    })
                    .catch(() => {
                        restartBtn.disabled = false;
                        toast(txt.error, 'danger');
                    });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPluginIsolation, { once: true });
    } else {
        initPluginIsolation();
    }
    if (!window._pluginIsolationSpaBound) {
        window._pluginIsolationSpaBound = true;
        document.addEventListener('spa:pageLoaded', initPluginIsolation);
    }
})();
