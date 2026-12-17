/* Page script of templates/views/dashboard/index.php */

var dashLayout = null;

function ensureDashLayout() {
    if (!dashLayout && window.CardGridLayout) {
        dashLayout = window.CardGridLayout.create({
            storageKey: 'aipbx_dashboard_layout_v3',
            gridId: 'dash-cards',
            modalId: 'dashLayoutModal',
            colsWrapId: 'dash-layout-cols',
            listId: 'dash-order-list',
            defaultCols: 4,
            defaultOrder: [
                'kpi_active_calls', 'kpi_active_channels', 'kpi_queue_waiting', 'kpi_today_calls',
                'kpi_users', 'kpi_extensions', 'kpi_trunks', 'kpi_fax_in',
                'trunk_usage', 'server_metrics', 'services'
            ],
            defaultSpans: {
                kpi_active_calls: 1, kpi_active_channels: 1, kpi_queue_waiting: 1, kpi_today_calls: 1,
                kpi_users: 1, kpi_extensions: 1, kpi_trunks: 1, kpi_fax_in: 1,
                trunk_usage: 1, server_metrics: 4, services: 4
            }
        });
    }
    return dashLayout;
}

function openDashLayoutModal() {
    const l = ensureDashLayout();
    if (l) l.openModal();
}

function closeDashLayoutModal() {
    const l = ensureDashLayout();
    if (l) l.closeModal();
}

function saveDashLayoutModal() {
    const l = ensureDashLayout();
    if (l) l.saveModal();
}

function resetDashLayoutModal() {
    const l = ensureDashLayout();
    if (l) l.resetModal();
}

(function () {
    const cfg = window.DASHBOARD_PAGE || { labels: { free: '', none: '' }, live: { trunk_usage: [] } };
    const labels = cfg.labels;

    const layout = ensureDashLayout();
    if (layout) layout.apply();

    function render(data) {
        document.querySelectorAll('#dash-cards [data-live]').forEach(function (el) {
            const k = el.dataset.live;
            if (k in data) el.textContent = data[k];
        });
        const box = document.getElementById('dashTrunkUsage');
        const summary = document.getElementById('dashTrunkSummary');
        if (!box) return;
        if (!data.trunk_usage || !data.trunk_usage.length) {
            if (summary) summary.innerHTML = '0 <span class="u-fs-13 u-fw-600 u-muted">/ 0</span>';
            box.innerHTML = '';
            box.classList.add('op-hidden');
        } else {
            let totalInUse = 0;
            let totalMax = 0;
            data.trunk_usage.forEach(function (t) {
                totalInUse += Number(t.in_use || 0);
                totalMax += Number(t.max || 0);
            });
            if (summary) summary.innerHTML = totalInUse + ' <span class="u-fs-13 u-fw-600 u-muted">/ ' + totalMax + '</span>';
            box.innerHTML = data.trunk_usage.map(function (t) {
                const pct = t.max > 0 ? Math.min(100, Math.round(t.in_use * 100 / t.max)) : (t.in_use > 0 ? 100 : 0);
                const txt = t.in_use + (t.max > 0 ? ' / ' + t.max : '');
                return '<div class="dash-trunk-row"><span class="dash-trunk-name">' + escapeHtml(t.title) + '</span>'
                    + '<span class="dash-trunk-bar"><span data-pct="' + pct + '"></span></span>'
                    + '<span class="dash-trunk-count">' + escapeHtml(txt) + '</span></div>';
            }).join('');
            box.querySelectorAll('.dash-trunk-bar > span[data-pct]').forEach(function (bar) {
                bar.style.width = bar.dataset.pct + '%';
            });
            box.classList.remove('op-hidden');
        }
        const l = ensureDashLayout();
        if (l) l.scheduleMasonry();
    }

    render(cfg.live);
    if (window._dashLiveTimer) clearInterval(window._dashLiveTimer);
    window._dashLiveTimer = setInterval(function () {
        if (!document.getElementById('dash-cards')) {
            clearInterval(window._dashLiveTimer);
            window._dashLiveTimer = null;
            return;
        }
        if (document.hidden) return;
        fetch('/api/dashboard_live.php', { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (d.success) render(d); })
            .catch(function () {});
    }, 5000);
})();
