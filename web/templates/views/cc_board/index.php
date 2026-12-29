<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/operator_panel.css'); ?>">
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/cc_board.css'); ?>">
<div class="u-d-flex u-col u-gap-14" id="cc-board-root">

    <!-- Top bar: queue/date filter, layout & full screen -->
    <div class="card page-header-card u-mb-0">
        <?php echo uiPageHeaderOpen('fa-chart-line', t('sidebar.item_cc_board_unified'), 'ccBoardHelpBox'); ?>
        <?php echo uiPageHeaderActions(); ?>
                <select id="board-queue-filter" class="form-control form-control-sm u-w-190 u-fw-600" onchange="loadAllBoardData()">
                    <option value="ALL">🌐 <?php echo t('cc_board.all_my_queues'); ?> (<?php echo count($my_queues); ?>)</option>
                    <?php foreach ($my_queues as $q): ?>
                        <option value="<?php echo h($q['queue_name']); ?>">
                            🎧 <?php echo h($q['title'] ?: $q['queue_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select id="board-range-filter" class="form-control form-control-sm u-w-120 u-fw-600" onchange="loadAllBoardData()">
                    <option value="today"><?php echo t('cc_board.today'); ?></option>
                    <option value="week"><?php echo t('cc_board.this_week'); ?></option>
                    <option value="month"><?php echo t('cc_board.this_month'); ?></option>
                </select>

                <button type="button" class="btn btn-icon btn-secondary btn-sm" id="cc-board-layout-btn" onclick="openCcBoardLayoutModal()" data-tip="<?php echo h(t('cc_agent.layout_btn')); ?>" aria-label="<?php echo h(t('cc_agent.layout_btn')); ?>">
                    <i class="fas fa-th-large"></i>
                </button>
                <button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="toggleBoardFullscreen()" data-tip="<?php echo h(t('cc_board.fullscreen_tooltip')); ?>" aria-label="<?php echo h(t('cc_board.fullscreen_tooltip')); ?>">
                    <i class="fas fa-expand" id="board-fullscreen-icon"></i>
                </button>
                <button type="button" class="btn btn-icon btn-primary btn-sm" onclick="loadAllBoardData()" data-tip="<?php echo h(t('cc_board.refresh_tooltip')); ?>" aria-label="<?php echo h(t('cc_board.refresh')); ?>">
                    <i class="fas fa-sync-alt" id="board-refresh-icon" aria-hidden="true"></i>
                </button>
        <?php echo uiPageHeaderClose(); ?>
        <?php echo uiHelpBoxOpen('ccBoardHelpBox', t('common.module_guide')); ?><?php echo t('cc_board.subtitle'); ?><?php echo uiHelpBoxClose(); ?>
    </div>

    <div id="cc-board-cards" class="cc-agent-grid cc-cols-4">
        <!-- 1. Individual KPI cards (single-row inline X / Y format, matching /dashboard) -->
        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_waiting" data-card-label="<?php echo h(t('cc_board.waiting_call')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-danger" data-tip="<?php echo h(t('cc_board.waiting_call')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.waiting_call')); ?>"><i class="fas fa-phone-volume" aria-hidden="true"></i></span>
                <div class="u-ws-nowrap" data-tip="<?php echo h(t('cc_board.waiting_call') . ' / ' . t('cc_board.max')); ?>" data-tip-tap="1">
                    <span class="cc-board-val-compact u-danger" id="board-waiting-calls">0</span>
                    <span class="u-fs-13 u-fw-600 u-muted u-mono">/ <span id="board-max-wait">00:00</span></span>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_answered" data-card-label="<?php echo h(t('cc_board.answered_call')); ?>" data-card-title="<?php echo h(t('dashboard.live_answered')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('cc_board.answered_call') . ' / ' . t('cc_board.total_call')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.answered_call')); ?>"><i class="fas fa-phone-alt" aria-hidden="true"></i></span>
                <div class="u-ws-nowrap" data-tip="<?php echo h(t('cc_board.answered_call') . ' / ' . t('cc_board.total_call')); ?>" data-tip-tap="1">
                    <span class="cc-board-val-compact u-success" id="board-answered-calls">0</span>
                    <span class="u-fs-13 u-fw-600 u-muted">/ <span id="board-total-calls">0</span></span>
                    <span id="board-answered-rate" class="op-hidden"><?php echo htmlspecialchars(formatPct(0)); ?></span>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_missed" data-card-label="<?php echo h(t('cc_board.missed_call')); ?>" data-card-title="<?php echo h(t('dashboard.live_missed')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-danger" data-tip="<?php echo h(t('cc_board.missed_call')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.missed_call')); ?>"><i class="fas fa-phone-slash" aria-hidden="true"></i></span>
                <div class="u-ws-nowrap">
                    <span class="cc-board-val-compact u-danger" id="board-missed-calls">0</span>
                    <span id="board-missed-rate" class="op-hidden">0</span>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_abandoned" data-card-label="<?php echo h(t('cc_board.abandoned_call')); ?>" data-card-title="<?php echo h(t('cc_board.abandon')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('cc_board.abandoned_call')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.abandoned_call')); ?>"><i class="fas fa-user-times" aria-hidden="true"></i></span>
                <div class="u-ws-nowrap" data-tip="<?php echo h(t('cc_board.abandoned_call')); ?>" data-tip-tap="1">
                    <span class="cc-board-val-compact u-warning" id="board-abandoned-calls">0</span>
                    <span class="u-fs-13 u-fw-600 u-muted">/ <span id="board-abandon-rate"><?php echo htmlspecialchars(formatPct(0)); ?></span></span>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_avg_wait" data-card-label="<?php echo h(t('cc_board.avg_wait')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('cc_board.avg_wait')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.avg_wait')); ?>"><i class="fas fa-hourglass-half" aria-hidden="true"></i></span>
                <div class="cc-board-val-compact u-mono u-text-main" id="board-avg-wait">00:00</div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_avg_talk" data-card-label="<?php echo h(t('cc_board.avg_talk')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico" data-tip="<?php echo h(t('cc_board.avg_talk')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.avg_talk')); ?>"><i class="fas fa-stopwatch" aria-hidden="true"></i></span>
                <div class="cc-board-val-compact u-mono u-text-main" id="board-avg-talk">00:00</div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_agents" data-card-label="<?php echo h(t('cc_board.agents_logged_in')); ?>" data-card-title="<?php echo h(t('cc_board.card_agents')); ?>">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('cc_board.agents_logged_in')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.agents_logged_in')); ?>"><i class="fas fa-headset" aria-hidden="true"></i></span>
                <div class="u-ws-nowrap" data-tip="<?php echo h(t('queue_reports.col_total') . ' / ' . t('cc_board.active') . ' / ' . t('common.inactive')); ?>" data-tip-tap="1">
                    <span class="cc-board-val-compact u-muted" id="board-agents-total">0</span>
                    <span class="u-fs-13 u-fw-600 u-muted">/</span>
                    <span class="cc-board-val-compact u-success" id="board-agents-available">0</span>
                    <span class="u-fs-13 u-fw-600 u-muted">/</span>
                    <span class="cc-board-val-compact u-danger" id="board-agents-inactive">0</span>
                    <span id="board-agents-logged-in" class="op-hidden">0</span>
                    <span id="board-active-calls" class="op-hidden">0</span>
                </div>
            </div>
        </div>

        <div class="card cc-agent-card u-mb-0 u-p-16-20" data-card-id="kpi_sla" data-card-label="SLA">
            <div class="u-flex-between u-ai-center u-gap-10">
                <span class="cc-card-ico" data-tip="SLA" data-tip-tap="1" aria-label="SLA"><i class="fas fa-bullseye" aria-hidden="true"></i></span>
                <div class="u-ws-nowrap u-d-flex u-ai-center u-gap-6" data-tip="SLA" data-tip-tap="1">
                    <span class="cc-board-val-compact u-c-6366f1" id="board-sla-pct"><?php echo htmlspecialchars(formatPct(0)); ?></span>
                    <span class="u-fs-13 u-fw-600 u-muted">/ <span id="board-sla-threshold"><?php echo (int) ($sla_threshold ?? QueueStats::SLA_DEFAULT_SECONDS); ?></span><?php echo t('common.sec_short'); ?></span>
                    <?php if (!empty($can_edit_sla)): ?>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" onclick="openBoardSlaModal()" data-tip="<?php echo h(t('cc_board.sla_edit_tooltip')); ?>" aria-label="<?php echo h(t('cc_board.sla_edit_tooltip')); ?>"><i class="fas fa-edit" aria-hidden="true"></i></button>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- 2. Waiting calls (interactive pickup) -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="waiting_calls" data-card-label="<?php echo h(t('cc_agent.waiting_calls')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('cc_agent.waiting_calls')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_agent.waiting_calls')); ?>"><i class="fas fa-phone-volume"></i></span>
                <div class="cc-board-head-tools">
                    <div class="op-search-input-wrap cc-board-search-wrap">
                        <i class="fas fa-search op-search-icon" aria-hidden="true"></i>
                        <input type="search" id="board-waiting-search" class="form-control op-search-input" autocomplete="off" placeholder="<?php echo h(t('common.search')); ?>" oninput="setBoardSearch('waiting', this.value)">
                    </div>
                    <div class="cc-cdr-pager op-hidden" id="board-waiting-pager">
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="board-waiting-prev" onclick="moveBoardPage('waiting', -1)" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                        <span id="board-waiting-page-info" class="cc-cdr-page-info">1 / 1</span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="board-waiting-next" onclick="moveBoardPage('waiting', 1)" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    </div>
                </div>
            </div>
            <?php echo uiTableOpen([
                t('cc_supervisor.col_caller'),
                t('cc_supervisor.col_queue'),
                t('cc_supervisor.col_wait_time'),
                ['label' => t('common.actions'), 'class' => 'u-text-right'],
            ], ['body_id' => 'sup-waiting-calls-tbody', 'search' => false]); ?>
                        <tr>
                            <td colspan="4" class="u-ta-center u-muted u-p-14 u-fs-12">
                                <i class="fas fa-check-circle u-success u-mr-6"></i> <?php echo t('cc_supervisor.no_waiting_calls'); ?>
                            </td>
                        </tr>
                    <?php echo uiTableClose(); ?>
        </div>

        <!-- 3. Agents (live status & pause tracking) -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="agents" data-card-label="<?php echo h(t('cc_board.card_agents')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('cc_board.card_agents')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.card_agents')); ?>"><i class="fas fa-users-cog"></i></span>
                <div class="cc-board-head-tools">
                    <div class="op-search-input-wrap cc-board-search-wrap">
                        <i class="fas fa-search op-search-icon" aria-hidden="true"></i>
                        <input type="search" id="board-agents-search" class="form-control op-search-input" autocomplete="off" placeholder="<?php echo h(t('common.search')); ?>" oninput="setBoardSearch('agents', this.value)">
                    </div>
                    <div class="cc-cdr-pager op-hidden" id="board-agents-pager">
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="board-agents-prev" onclick="moveBoardPage('agents', -1)" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                        <span id="board-agents-page-info" class="cc-cdr-page-info">1 / 1</span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="board-agents-next" onclick="moveBoardPage('agents', 1)" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    </div>
                </div>
            </div>
            <?php echo uiTableOpen([
                t('cc_supervisor.col_agent_name'),
                t('cc_supervisor.col_queue'),
                t('cc_supervisor.col_status'),
                t('cc_supervisor.col_pause_detail'),
                $can_spy ? ['label' => t('common.actions'), 'class' => 'u-text-right'] : null,
            ], ['body_id' => 'sup-agents-tbody', 'search' => false]); ?>
                        <tr>
                            <td colspan="<?php echo $can_spy ? 5 : 4; ?>" class="u-ta-center u-muted u-p-14 u-fs-12">
                                <?php echo t('cc_supervisor.loading_agents'); ?>
                            </td>
                        </tr>
                    <?php echo uiTableClose(); ?>
        </div>

        <!-- 4. Call quality review per agent (shown when there are reviewed calls) -->
        <div class="card cc-agent-card u-p-16-20 op-hidden" id="board-qa-card" data-card-id="qa_review" data-card-label="<?php echo h(t('cc_board.card_qa')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('cc_board.card_qa')); ?>" data-tip-tap="1" aria-label="<?php echo h(t('cc_board.card_qa')); ?>"><i class="fas fa-clipboard-check"></i></span>
                <div class="cc-board-head-tools">
                    <div class="op-search-input-wrap cc-board-search-wrap">
                        <i class="fas fa-search op-search-icon" aria-hidden="true"></i>
                        <input type="search" id="board-qa-search" class="form-control op-search-input" autocomplete="off" placeholder="<?php echo h(t('common.search')); ?>" oninput="setBoardSearch('qa', this.value)">
                    </div>
                    <div class="cc-cdr-pager op-hidden" id="board-qa-pager">
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="board-qa-prev" onclick="moveBoardPage('qa', -1)" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                        <span id="board-qa-page-info" class="cc-cdr-page-info">1 / 1</span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="board-qa-next" onclick="moveBoardPage('qa', 1)" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    </div>
                </div>
            </div>
            <?php echo uiTableOpen([
                t('cc_supervisor.col_extension'),
                t('cc_supervisor.col_agent_name'),
                t('cc_board.qa_calls'),
                t('cc_board.qa_avg'),
                t('cc_board.qa_resolved'),
                t('cc_board.qa_negative'),
            ], ['body_id' => 'board-qa-tbody', 'search' => false]); ?>
            <?php echo uiTableClose(); ?>
        </div>
    </div>
</div>

<!-- Board Layout Modal -->
<div class="modal-overlay" id="ccBoardLayoutModal">
    <div class="modal-card cc-layout-modal-card">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-th-large u-primary"></i> <?php echo t('cc_agent.layout_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeCcBoardLayoutModal()" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.layout_columns'); ?></label>
                <div class="cc-layout-cols" id="cc-board-layout-cols">
                    <button type="button" class="cc-col-opt" data-cols="1">1</button>
                    <button type="button" class="cc-col-opt" data-cols="2">2</button>
                    <button type="button" class="cc-col-opt" data-cols="3">3</button>
                    <button type="button" class="cc-col-opt" data-cols="4">4</button>
                </div>
                <label class="cc-layout-toggle-row">
                    <input type="checkbox" data-layout-show-titles>
                    <span><?php echo t('cc_agent.layout_show_titles'); ?></span>
                </label>
            </div>
            <div class="form-group u-mb-0">
                <div class="cc-order-head">
                    <span class="cc-order-head-center"><?php echo t('cc_agent.col_enable'); ?></span>
                    <span><?php echo t('cc_agent.col_card_name'); ?></span>
                    <span class="cc-order-head-center"><?php echo t('cc_agent.col_card_size'); ?></span>
                    <span class="cc-order-head-right"><?php echo t('cc_agent.col_order'); ?></span>
                </div>
                <div class="cc-order-list" id="cc-board-order-list"></div>
            </div>
        </div>
        <?php echo uiModalFooter(
            'closeCcBoardLayoutModal()',
            false,
            '',
            'fa-save',
            '<button type="button" class="btn btn-secondary" onclick="resetCcBoardLayoutModal()"><i class="fas fa-undo"></i><span class="btn-label">' . h(t('common.reset')) . '</span></button>'
            . '<button type="button" class="btn btn-primary" onclick="saveCcBoardLayoutModal()"><i class="fas fa-save"></i><span class="btn-label">' . h(t('cc_agent.save')) . '</span></button>'
        ); ?>
    </div>
</div>

<?php if (!empty($can_edit_sla)): ?>
<!-- Board SLA Threshold Modal -->
<div class="modal-overlay" id="ccBoardSlaModal">
    <div class="modal-card u-maxw-420">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-bullseye u-primary"></i> <?php echo h(t('cc_board.sla_modal_title')); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeBoardSlaModal()" data-tip="<?php echo h(t('common.close')); ?>" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form onsubmit="saveBoardSlaThreshold(event)" autocomplete="off">
            <div class="modal-body">
                <div class="form-group u-mb-0">
                    <label class="form-label" for="board-sla-input"><?php echo h(t('cc_board.sla_field_label')); ?> <?php echo uiHint(t('cc_board.sla_field_help')); ?></label>
                    <input type="number" id="board-sla-input" name="sla_threshold" class="form-control" min="<?php echo QueueStats::SLA_MIN_SECONDS; ?>" max="<?php echo QueueStats::SLA_MAX_SECONDS; ?>" value="<?php echo (int) ($sla_threshold ?? QueueStats::SLA_DEFAULT_SECONDS); ?>" required>
                </div>
            </div>
            <?php echo uiModalFooter(
                'closeBoardSlaModal()',
                false,
                '',
                'fa-save',
                '<button type="submit" class="btn btn-primary" id="board-sla-save-btn"><i class="fas fa-save" aria-hidden="true"></i><span class="btn-label">' . h(t('common.save')) . '</span></button>'
            ); ?>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
// Listen / whisper / barge (api/cc.php spy_call allows only admin/cc_manager).
window.CC_BOARD_CAN_SPY = <?php echo json_encode($can_spy); ?>;
// Percent text comes from the language (common.pct_fmt: "%s%%" or "%%%s"), decimal sign from formatPct().
window.CC_BOARD_PCT_FMT = <?php echo json_encode(t('common.pct_fmt', '%s%%')); ?>;
window.CC_BOARD_PCT_DEC = <?php echo json_encode(numberSeparators()[0]); ?>;
</script>
<script src="<?php echo asset('/assets/js/card_grid_layout.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/cc_board.js'); ?>"></script>
