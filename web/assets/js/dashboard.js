/* Page script of templates/views/dashboard/index.php */

var dashLayout = null;

function ensureDashLayout() {
    if (!dashLayout && window.CardGridLayout) {
        dashLayout = window.CardGridLayout.create({
            storageKey: 'aipbx_dashboard_layout_v1',
            gridId: 'dash-cards',
            modalId: 'dashLayoutModal',
            colsWrapId: 'dash-layout-cols',
            listId: 'dash-order-list',
            defaultCols: 2,
            defaultOrder: ['live_kpis', 'summary_counts', 'trunk_usage', 'server_metrics', 'services'],
            defaultSpans: { live_kpis: 2, summary_counts: 2, trunk_usage: 1, server_metrics: 1, services: 2 }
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
        document.querySelectorAll('#dashLive [data-live], [data-live]').forEach(function (el) {
            const k = el.dataset.live;
            if (k in data) el.textContent = data[k];
        });
        const box = document.getElementById('dashTrunkUsage');
        if (!box) return;
        if (!data.trunk_usage || !data.trunk_usage.length) {
            box.innerHTML = '<span class="u-muted u-fs-12">' + escapeHtml(labels.none) + '</span>';
        } else {
            box.innerHTML = data.trunk_usage.map(function (t) {
                const pct = t.max > 0 ? Math.min(100, Math.round(t.in_use * 100 / t.max)) : (t.in_use > 0 ? 100 : 0);
                const txt = t.in_use + (t.max > 0 ? ' / ' + t.max : '') + (t.in_use === 0 ? ' · ' + labels.free : '');
                return '<div class="dash-trunk-row"><span class="dash-trunk-name">' + escapeHtml(t.title) + '</span>'
                    + '<span class="dash-trunk-bar"><span data-pct="' + pct + '"></span></span>'
                    + '<span class="dash-trunk-count">' + escapeHtml(txt) + '</span></div>';
            }).join('');
            box.querySelectorAll('.dash-trunk-bar > span[data-pct]').forEach(function (bar) {
                bar.style.width = bar.dataset.pct + '%';
            });
        }
        const l = ensureDashLayout();
        if (l) l.scheduleMasonry();
    }

    render(cfg.live);
    if (window._dashLiveTimer) clearInterval(window._dashLiveTimer);
    window._dashLiveTimer = setInterval(function () {
        if (!document.getElementById('dashLive')) {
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
