<?php
/** @var array $settings */
$secShort = t('common.sec_short', 's');
?>
<div class="card">
    <?php echo uiPageHeaderOpen('fa-satellite-dish', t('siptrace.live_title')); ?>
<?php echo uiPageHeaderActions(); ?>
        <a href="/sip-traffic" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left"></i> <?php echo t('siptrace.back_files'); ?></a>
        <a href="/sip-capture-settings" class="btn btn-secondary btn-sm"><i class="fas fa-sliders"></i> <?php echo t('sidebar.item_sip_capture_settings'); ?></a>
<?php echo uiPageHeaderClose(); ?>

    <?php if (!$settings['capture'] || !$settings['files']): ?>
        <div class="alert alert-warning"><i class="fas fa-info-circle"></i> <?php echo t('siptrace.off_notice'); ?>
            <a href="/sip-capture-settings"><?php echo t('sidebar.item_sip_capture_settings'); ?></a></div>
    <?php endif; ?>

    <div class="u-d-flex u-wrap u-ai-center u-gap-8 u-mb-12">
        <button type="button" id="sipLiveToggle" class="btn btn-secondary btn-sm">
            <i class="fas fa-pause"></i> <span><?php echo t('siptrace.live_pause'); ?></span>
        </button>
        <button type="button" id="sipLiveRefresh" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('common.refresh')); ?>" aria-label="<?php echo h(t('common.refresh')); ?>">
            <i class="fas fa-sync-alt" aria-hidden="true"></i>
        </button>
        <select id="sipLiveInterval" class="form-control form-control-sm u-w-auto" data-tip="<?php echo h(t('common.refresh')); ?>" aria-label="<?php echo h(t('common.refresh')); ?>">
            <option value="5">5<?php echo h($secShort); ?></option>
            <option value="10">10<?php echo h($secShort); ?></option>
            <option value="20">20<?php echo h($secShort); ?></option>
            <option value="60">60<?php echo h($secShort); ?></option>
            <option value="120">120<?php echo h($secShort); ?></option>
        </select>
        <button type="button" id="sipLiveClear" class="btn btn-secondary btn-sm">
            <i class="fas fa-eraser"></i> <?php echo t('siptrace.live_clear'); ?>
        </button>
        <input type="text" id="sipLiveFilter" class="form-control form-control-sm u-maxw-320" placeholder="<?php echo h(t('siptrace.filter_ph')); ?>">
    </div>

    <div class="u-mb-12">
        <div class="u-fs-12 u-muted u-mb-4" id="sipLiveHead"><?php echo t('siptrace.click_message'); ?></div>
        <pre id="sipLiveText" class="u-mono u-fs-12 u-maxh-320 u-of-auto u-white-space-pre-wrap u-bg-bg-input u-p-12 u-r-8 u-m-0"></pre>
    </div>

    <?php echo uiTableOpen([
        t('siptrace.col_time'),
        t('siptrace.col_method'),
        t('siptrace.col_caller'),
        t('siptrace.col_called'),
        ['label' => t('siptrace.col_src'), 'class' => 'col-hide-mobile'],
        ['label' => t('siptrace.col_dst'), 'class' => 'col-hide-mobile'],
    ], ['id' => 'sipLiveTable', 'body_id' => 'sipLiveBody', 'search' => false]); ?>
        <tr id="sipLiveEmpty"><td colspan="6" class="text-muted text-center u-fs-12"><?php echo t('siptrace.live_waiting'); ?></td></tr>
    <?php echo uiTableClose(); ?>

    <div id="sipLivePager" class="u-flex-between u-ai-center u-wrap u-gap-8 u-mt-12">
        <div id="sipLiveStats" class="u-fs-12 u-muted">0 / 0</div>
        <div class="u-d-flex u-ai-center u-gap-6">
            <button type="button" id="sipLivePrev" class="btn btn-secondary btn-sm" disabled>
                <i class="fas fa-chevron-left" aria-hidden="true"></i> <?php echo h(t('cc_agent.prev_page', 'Previous')); ?>
            </button>
            <span id="sipLivePageInfo" class="u-fs-12 u-fw-600 u-px-8">1 / 1</span>
            <button type="button" id="sipLiveNext" class="btn btn-secondary btn-sm" disabled>
                <?php echo h(t('cc_agent.next_page', 'Next')); ?> <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
    </div>
</div>

<script>
(function () {
    const tbody = document.getElementById('sipLiveBody');
    const emptyRow = document.getElementById('sipLiveEmpty');
    const toggleBtn = document.getElementById('sipLiveToggle');
    const refreshBtn = document.getElementById('sipLiveRefresh');
    const intervalSel = document.getElementById('sipLiveInterval');
    const clearBtn = document.getElementById('sipLiveClear');
    const filterInput = document.getElementById('sipLiveFilter');
    const headEl = document.getElementById('sipLiveHead');
    const textEl = document.getElementById('sipLiveText');
    const statsEl = document.getElementById('sipLiveStats');
    const pageInfoEl = document.getElementById('sipLivePageInfo');
    const prevBtn = document.getElementById('sipLivePrev');
    const nextBtn = document.getElementById('sipLiveNext');

    const lblPause = <?php echo json_encode(t('siptrace.live_pause'), JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const lblResume = <?php echo json_encode(t('siptrace.live_resume'), JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const lblClick = <?php echo json_encode(t('siptrace.click_message'), JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    const VALID_INTERVALS = [5, 10, 20, 60, 120];
    const STORAGE_KEY = 'aipbx_sip_live_interval';
    const PAGE_SIZE = 100;
    const MAX_ROWS = 2000;

    let file = '';
    let offset = 0;
    let paused = false;
    let inFlight = false;
    let currentPage = 1;
    let selectedMsg = null;
    let timer = null;
    const rows = []; // stored newest-first

    let savedSec = 5;
    try {
        const raw = Number(localStorage.getItem(STORAGE_KEY));
        if (VALID_INTERVALS.includes(raw)) savedSec = raw;
    } catch (_) {}
    intervalSel.value = String(savedSec);

    function fmtTs(ts) {
        const d = new Date((Number(ts) || 0) * 1000);
        const pad = (n, w = 2) => String(n).padStart(w, '0');
        return pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()) + '.' + pad(d.getMilliseconds(), 3);
    }

    function matches(m, q) {
        if (!q) return true;
        const hay = [m.label, m.src, m.dst, m.from, m.to, m.call_id].join(' ').toLowerCase();
        return hay.includes(q);
    }

    function showMessage(m) {
        selectedMsg = m;
        headEl.textContent = fmtTs(m.ts) + '  ' + (m.src || '') + ' → ' + (m.dst || '') + (m.call_id ? '  [' + m.call_id + ']' : '');
        textEl.textContent = m.text || '';
    }

    function render() {
        const q = (filterInput.value || '').trim().toLowerCase();
        const filtered = q ? rows.filter((m) => matches(m, q)) : rows;
        const total = filtered.length;
        const totalPages = Math.max(1, Math.ceil(total / PAGE_SIZE));
        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        const startIdx = (currentPage - 1) * PAGE_SIZE;
        const pageItems = filtered.slice(startIdx, startIdx + PAGE_SIZE);

        while (tbody.firstChild) tbody.removeChild(tbody.firstChild);
        if (pageItems.length === 0) {
            if (emptyRow) tbody.appendChild(emptyRow);
        } else {
            const frag = document.createDocumentFragment();
            for (const m of pageItems) {
                const tr = document.createElement('tr');
                tr.className = 'u-pointer' + (m === selectedMsg ? ' u-bg-bg-input' : '');
                const cells = [
                    [fmtTs(m.ts), 'u-mono u-fs-12 u-nowrap'],
                    [m.label || '', 'u-fw-600'],
                    [m.from || '', 'u-mono'],
                    [m.to || '', 'u-mono'],
                    [m.src || '', 'col-hide-mobile u-mono u-fs-11'],
                    [m.dst || '', 'col-hide-mobile u-mono u-fs-11']
                ];
                for (const [val, cls] of cells) {
                    const td = document.createElement('td');
                    td.className = cls;
                    td.textContent = val;
                    tr.appendChild(td);
                }
                tr.addEventListener('click', () => {
                    showMessage(m);
                    render();
                });
                frag.appendChild(tr);
            }
            tbody.appendChild(frag);
        }

        const fromN = total === 0 ? 0 : startIdx + 1;
        const toN = startIdx + pageItems.length;
        statsEl.textContent = fromN + '–' + toN + ' / ' + total;
        pageInfoEl.textContent = currentPage + ' / ' + totalPages;
        prevBtn.disabled = currentPage <= 1;
        nextBtn.disabled = currentPage >= totalPages;
    }

    function stopTimer() {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    }

    function startTimer() {
        stopTimer();
        const sec = VALID_INTERVALS.includes(Number(intervalSel.value)) ? Number(intervalSel.value) : 5;
        timer = setInterval(() => {
            if (!document.body.contains(tbody)) {
                cleanup();
                return;
            }
            if (!paused && !document.hidden) poll();
        }, sec * 1000);
    }

    function onVisibilityChange() {
        if (!document.body.contains(tbody)) {
            cleanup();
            return;
        }
        if (!document.hidden && !paused) poll();
    }

    function cleanup() {
        stopTimer();
        document.removeEventListener('visibilitychange', onVisibilityChange);
    }

    async function poll() {
        if (!document.body.contains(tbody)) {
            cleanup();
            return;
        }
        if (inFlight) return;
        inFlight = true;
        try {
            const url = '/sip-live?poll=1&file=' + encodeURIComponent(file) + '&offset=' + encodeURIComponent(String(offset));
            const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
            if (!res.ok) return;
            const data = await res.json();
            if (typeof data.file === 'string') file = data.file;
            if (typeof data.offset === 'number') offset = data.offset;
            if (Array.isArray(data.messages) && data.messages.length > 0) {
                for (const m of data.messages) {
                    rows.unshift(m);
                }
                if (rows.length > MAX_ROWS) {
                    rows.length = MAX_ROWS;
                }
                render();
            }
        } catch (_) {
            // ignore transient network errors
        } finally {
            inFlight = false;
        }
    }

    toggleBtn.addEventListener('click', () => {
        paused = !paused;
        toggleBtn.querySelector('i').className = paused ? 'fas fa-play' : 'fas fa-pause';
        toggleBtn.querySelector('span').textContent = paused ? lblResume : lblPause;
        if (!paused) poll();
    });

    refreshBtn.addEventListener('click', () => {
        poll();
    });

    intervalSel.addEventListener('change', () => {
        const sec = VALID_INTERVALS.includes(Number(intervalSel.value)) ? Number(intervalSel.value) : 5;
        try { localStorage.setItem(STORAGE_KEY, String(sec)); } catch (_) {}
        startTimer();
    });

    clearBtn.addEventListener('click', () => {
        rows.length = 0;
        currentPage = 1;
        selectedMsg = null;
        headEl.textContent = lblClick;
        textEl.textContent = '';
        render();
    });

    filterInput.addEventListener('input', () => {
        currentPage = 1;
        render();
    });

    prevBtn.addEventListener('click', () => {
        if (currentPage > 1) {
            currentPage--;
            render();
        }
    });

    nextBtn.addEventListener('click', () => {
        currentPage++;
        render();
    });

    document.addEventListener('visibilitychange', onVisibilityChange);
    startTimer();
    poll();
})();
</script>
