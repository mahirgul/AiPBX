<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/operator_panel.css'); ?>">
<div id="cc-agent-root" class="u-d-flex u-col u-gap-14">
    <div class="card page-header-card u-mb-0">
        <?php echo uiPageHeaderOpen('fa-headset', t('cc_agent.title'), 'ccAgentHelpBox'); ?>
        <?php echo uiPageHeaderActions(); ?>
            <button type="button" class="btn btn-icon btn-secondary" id="cc-layout-btn" onclick="openCcLayoutModal()" data-tip="<?php echo h(t('cc_agent.layout_btn')); ?>" aria-label="<?php echo h(t('cc_agent.layout_btn')); ?>">
                <i class="fas fa-th-large"></i>
            </button>
        <?php echo uiPageHeaderClose(); ?>
        <?php echo uiHelpBoxOpen('ccAgentHelpBox', t('common.module_guide')); ?><?php echo t('cc_agent.help_body'); ?><?php echo uiHelpBoxClose(); ?>
    </div>

    <!-- Inline Mini Chat (opens when clicking chat on any colleague card) -->
    <div id="operator-chat" class="card u-p-16-20 u-mb-0 op-hidden">
        <div class="op-chat-head">
            <div class="op-chat-title"><i class="fas fa-comment-dots"></i> <span id="op-chat-title"></span></div>
            <div class="op-actions" id="op-chat-actions"></div>
            <button type="button" class="op-btn" id="op-chat-close" data-tip="<?php echo h(t('common.close')); ?>" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times"></i></button>
        </div>
        <div id="op-chat-list" class="op-chat-list"></div>
        <div class="op-chat-input-row">
            <input type="text" id="op-chat-input" class="form-control" autocomplete="off" placeholder="<?php echo h(t('operator_panel.chat_placeholder')); ?>">
            <button type="button" class="btn btn-primary btn-icon" id="op-chat-send" data-tip="<?php echo h(t('chat.send')); ?>" aria-label="<?php echo h(t('chat.send')); ?>"><i class="fas fa-paper-plane"></i></button>
        </div>
    </div>

    <div id="cc-agent-cards" class="cc-agent-grid cc-cols-2">
        <!-- 1. Agent Queue Status & Multi-Queue Panel -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="queues" data-card-label="<?php echo h(t('cc_agent.card_queues')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('cc_agent.card_queues')); ?>" aria-label="<?php echo h(t('cc_agent.card_queues')); ?>"><i class="fas fa-headset"></i></span>
            </div>
            <div id="agent-queues-list" class="u-d-flex u-wrap u-gap-8">
                <div class="u-muted u-p-4 u-fs-12">
                    <?php echo t('cc_agent.queues_loading'); ?>
                </div>
            </div>
        </div>

        <!-- 2. Favourites (with inline header search, star-to-favorite dropdown & >10 pager) -->
        <div class="card cc-agent-card cc-card-overflow-visible u-p-16-20" id="operator-panel" data-card-id="favorites" data-card-label="<?php echo h(t('operator_panel.favorites')); ?>">
            <div class="op-fav-header">
                <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('operator_panel.favorites')); ?>" aria-label="<?php echo h(t('operator_panel.favorites')); ?>"><i class="fas fa-star"></i></span>
                <div class="cc-card-head-right">
                    <div class="op-search op-search-inline" id="operator-search-wrap">
                        <div class="op-search-input-wrap">
                            <i class="fas fa-search op-search-icon" aria-hidden="true"></i>
                            <input type="text" id="operator-search" class="form-control op-search-input" autocomplete="off" placeholder="<?php echo h(t('operator_panel.search_placeholder')); ?>">
                        </div>
                        <div id="operator-results" class="op-results"></div>
                    </div>
                    <div class="cc-cdr-pager op-hidden" id="fav-pager">
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="fav-prev-btn" data-op="page" data-pager="fav" data-delta="-1" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                        <span id="fav-page-info" class="cc-cdr-page-info">1 / 1</span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="fav-next-btn" data-op="page" data-pager="fav" data-delta="1" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    </div>
                </div>
            </div>
            <div id="operator-incall-hint" class="op-hint op-hidden"><i class="fas fa-phone-volume"></i> <?php echo t('operator_panel.incall_hint'); ?><span id="operator-incall-actions" class="op-actions op-incall-actions"></span></div>
            <div id="operator-favorites" class="op-favorites"></div>
        </div>

        <!-- 3. Recent Contacts (CDR + Phonebook/Extension match & >10 pager) -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="recent_contacts" data-card-label="<?php echo h(t('operator_panel.recent_contacts')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('operator_panel.recent_contacts')); ?>" aria-label="<?php echo h(t('operator_panel.recent_contacts')); ?>"><i class="fas fa-address-book"></i></span>
                <div class="cc-card-head-right">
                    <div class="cc-cdr-pager op-hidden" id="rc-pager">
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="rc-prev-btn" data-op="page" data-pager="rc" data-delta="-1" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                        <span id="rc-page-info" class="cc-cdr-page-info">1 / 1</span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="rc-next-btn" data-op="page" data-pager="rc" data-delta="1" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    </div>
                    <button type="button" class="btn btn-icon btn-secondary btn-xs" id="op-recent-contacts-refresh" data-tip="<?php echo h(t('cc_agent.refresh_tooltip')); ?>" aria-label="<?php echo h(t('cc_agent.refresh_tooltip')); ?>"><i class="fas fa-sync-alt"></i></button>
                </div>
            </div>
            <div id="operator-recent-contacts" class="op-favorites"></div>
        </div>

        <!-- 4. Recent Chats (>10 pager) -->
        <div class="card cc-agent-card u-p-16-20" id="operator-recent-wrap" data-card-id="recent_chats" data-card-label="<?php echo h(t('operator_panel.recent_chats')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('operator_panel.recent_chats')); ?>" aria-label="<?php echo h(t('operator_panel.recent_chats')); ?>"><i class="fas fa-comments"></i></span>
                <div class="cc-card-head-right">
                    <div class="cc-cdr-pager op-hidden" id="rchat-pager">
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="rchat-prev-btn" data-op="page" data-pager="rchat" data-delta="-1" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                        <span id="rchat-page-info" class="cc-cdr-page-info">1 / 1</span>
                        <button type="button" class="btn btn-icon btn-secondary btn-xs" id="rchat-next-btn" data-op="page" data-pager="rchat" data-delta="1" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    </div>
                </div>
            </div>
            <div id="operator-recent" class="op-favorites"></div>
        </div>

        <?php foreach (($plugin_cards ?? []) as $pc): ?>
        <!-- Plugin summary card (PluginManager::operatorSummaryCards(), drawn by plugin_summary_cards.js) -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="<?php echo h('plugin_' . $pc['slug']); ?>" data-card-label="<?php echo h($pc['label']); ?>" data-plugin-card data-plugin-slug="<?php echo h($pc['slug']); ?>" data-summary-url="<?php echo h($pc['url']); ?>" data-plugin-href="<?php echo h($pc['href']); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h($pc['label']); ?>" aria-label="<?php echo h($pc['label']); ?>"><i class="<?php echo h($pc['icon']); ?>"></i></span>
                <div class="cc-card-head-right">
                    <span class="badge badge-warning op-hidden" data-plugin-count></span>
                    <a class="btn btn-icon btn-secondary btn-xs" href="<?php echo h($pc['href']); ?>" data-tip="<?php echo h(t('operator_panel.plugin_summary_open')); ?>" aria-label="<?php echo h(t('operator_panel.plugin_summary_open')); ?>"><i class="fas fa-external-link-alt"></i></a>
                </div>
            </div>
            <div class="op-favorites op-plugin-summary" data-plugin-list>
                <div class="u-muted u-p-4 u-fs-12"><?php echo t('common.loading'); ?></div>
            </div>
            <template data-plugin-empty><?php echo h(t('operator_panel.plugin_summary_empty')); ?></template>
            <template data-plugin-error><?php echo h(t('operator_panel.plugin_summary_error')); ?></template>
        </div>
        <?php endforeach; ?>

        <!-- 5. Live Monitor: Queue Waiting Calls & Active Calls -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="live_monitor" data-card-label="<?php echo h(t('cc_agent.card_live_monitor')); ?>">
            <div class="u-d-grid u-gtc-1fr u-gap-16">
                <div>
                    <div class="u-mb-8 u-d-flex u-ai-center u-gap-8">
                        <span class="cc-card-ico is-warn" data-tip="<?php echo h(t('cc_agent.waiting_calls')); ?>" aria-label="<?php echo h(t('cc_agent.waiting_calls')); ?>"><i class="fas fa-clock"></i></span>
                        <span id="waiting-count-badge" class="badge badge-warning">0</span>
                    </div>
                    <?php echo uiTableOpen([
                        t('cc_agent.col_queue'),
                        t('cc_agent.col_caller'),
                        t('cc_agent.col_wait'),
                        ['label' => t('common.actions'), 'class' => 'u-text-right'],
                    ], ['body_id' => 'waiting-calls-tbody', 'search' => false]); ?>
                                <tr>
                                    <td colspan="4" class="u-ta-center u-muted u-p-14 u-fs-12">
                                        <?php echo t('cc_agent.no_waiting_calls'); ?>
                                    </td>
                                </tr>
                            <?php echo uiTableClose(); ?>
                </div>

                <div>
                    <div class="u-mb-8 u-d-flex u-ai-center u-gap-8">
                        <span class="cc-card-ico is-ok" data-tip="<?php echo h(t('cc_agent.active_calls')); ?>" aria-label="<?php echo h(t('cc_agent.active_calls')); ?>"><i class="fas fa-phone-alt"></i></span>
                        <span id="active-count-badge" class="badge badge-success">0</span>
                    </div>
                    <?php echo uiTableOpen([
                        t('cc_agent.col_extension'),
                        t('cc_agent.col_number'),
                        t('cc_agent.col_duration'),
                        t('cc_agent.col_status'),
                        ['label' => t('cc_agent.col_note'), 'class' => 'u-text-right'],
                    ], ['body_id' => 'active-calls-tbody', 'search' => false]); ?>
                                <tr>
                                    <td colspan="5" class="u-ta-center u-muted u-p-14 u-fs-12">
                                        <?php echo t('cc_agent.no_active_calls'); ?>
                                    </td>
                                </tr>
                            <?php echo uiTableClose(); ?>
                </div>
            </div>
        </div>

        <!-- 6. Callbacks -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="callbacks" data-card-label="<?php echo h(t('cc_agent.callbacks')); ?>" data-card-title="<?php echo h(t('web_widgets.kind_callback')); ?>">
            <div class="cc-card-head-row">
                <div class="cc-card-head-left">
                    <span class="cc-card-ico" data-tip="<?php echo h(t('cc_agent.callbacks')); ?>" aria-label="<?php echo h(t('cc_agent.callbacks')); ?>"><i class="fas fa-phone-volume"></i></span>
                    <?php echo uiHint(t('cc_agent.callbacks_help')); ?>
                </div>
            </div>
            <?php echo uiTableOpen([
                t('cc_agent.col_queue'), t('cc_agent.col_caller'), t('cc_agent.col_date'),
                t('cc_agent.callback_attempts'), t('cc_agent.callback_last_result'), t('cc_agent.callback_next'), t('common.actions'),
            ], ['body_id' => 'callbacks-tbody', 'search' => false]); ?>
            <tr><td colspan="7"><?php echo t('cc_agent.callbacks_empty'); ?></td></tr>
            <?php echo uiTableClose(); ?>
        </div>

        <!-- 7. Recent Calls & Recordings (compact 10-per-page header pager) -->
        <div class="card cc-agent-card u-p-16-20" data-card-id="recent_calls" data-card-label="<?php echo h(t('cc_agent.recent_calls')); ?>" data-card-title="<?php echo h(t('call_quality.col_calls')); ?>">
            <div class="cc-card-head-row">
                <span class="cc-card-ico" data-tip="<?php echo h(t('cc_agent.recent_calls')); ?>" aria-label="<?php echo h(t('cc_agent.recent_calls')); ?>"><i class="fas fa-history"></i></span>
                <div class="cc-cdr-pager">
                    <button type="button" class="btn btn-icon btn-secondary btn-xs" id="cdr-prev-btn" onclick="loadCdrs(agentCdrPage - 1)" data-tip="<?php echo h(t('cc_agent.prev_page')); ?>" aria-label="<?php echo h(t('cc_agent.prev_page')); ?>" disabled><i class="fas fa-chevron-left"></i></button>
                    <span id="cdr-page-info" class="cc-cdr-page-info">1 / 1</span>
                    <button type="button" class="btn btn-icon btn-secondary btn-xs" id="cdr-next-btn" onclick="loadCdrs(agentCdrPage + 1)" data-tip="<?php echo h(t('cc_agent.next_page')); ?>" aria-label="<?php echo h(t('cc_agent.next_page')); ?>" disabled><i class="fas fa-chevron-right"></i></button>
                    <button type="button" class="btn btn-icon btn-secondary btn-xs" onclick="loadCdrs(agentCdrPage)" data-tip="<?php echo h(t('cc_agent.refresh_tooltip')); ?>" aria-label="<?php echo h(t('cc_agent.refresh_tooltip')); ?>"><i class="fas fa-sync-alt"></i></button>
                </div>
            </div>
            <?php echo uiTableOpen([
                t('cc_agent.col_date'),
                t('cc_agent.col_caller'),
                t('cc_agent.col_duration'),
                t('cc_agent.col_status'),
                ['label' => t('cc_agent.col_recording'), 'class' => 'u-text-right'],
                ['label' => t('cc_agent.col_note'), 'class' => 'u-text-right'],
            ], ['body_id' => 'agent-cdr-table', 'search' => false]); ?>
                        <tr>
                            <td colspan="6" class="u-text-center u-muted u-p-20">
                                <?php echo t('cc_agent.loading_calls'); ?>
                            </td>
                        </tr>
                    <?php echo uiTableClose(); ?>
        </div>
    </div>
</div>

<!-- Layout & Card Order Modal -->
<div class="modal-overlay" id="ccLayoutModal">
    <div class="modal-card cc-layout-modal-card">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-th-large u-primary"></i> <?php echo t('cc_agent.layout_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeCcLayoutModal()" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.layout_columns'); ?></label>
                <div class="cc-layout-cols" id="cc-layout-cols">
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
                <div class="cc-order-list" id="cc-order-list"></div>
            </div>
        </div>
        <?php echo uiModalFooter(
            'closeCcLayoutModal()',
            false,
            '',
            'fa-save',
            '<button type="button" class="btn btn-secondary" onclick="resetCcLayoutModal()"><i class="fas fa-undo"></i><span class="btn-label">' . h(t('common.reset')) . '</span></button>'
            . '<button type="button" class="btn btn-primary" onclick="saveCcLayoutModal()"><i class="fas fa-save"></i><span class="btn-label">' . h(t('cc_agent.save')) . '</span></button>'
        ); ?>
    </div>
</div>

<!-- Call note modal -->
<div class="modal-overlay" id="callNoteModal">
    <div class="modal-card u-maxw-480">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-sticky-note u-primary"></i> <?php echo t('cc_agent.note_modal_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="closeNoteModal()" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="note_call_id" value="">
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.field_customer_name'); ?></label>
                <input type="text" id="note_customer_name" class="form-control" placeholder="<?php echo h(t('cc_agent.field_customer_name_placeholder')); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.field_phone'); ?></label>
                <input type="text" id="note_phone" class="form-control" placeholder="<?php echo h(t('cc_agent.field_phone_placeholder')); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.field_disposition'); ?></label>
                <input type="text" id="note_disposition" class="form-control" placeholder="<?php echo h(t('cc_agent.field_disposition_placeholder')); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('cc_agent.field_note'); ?></label>
                <textarea id="note_notes" class="form-control" rows="4" placeholder="<?php echo h(t('cc_agent.field_note_placeholder')); ?>"></textarea>
            </div>
        </div>
        <?php echo uiModalFooter('closeNoteModal()', t('cc_agent.save'), 'onclick="submitCallNote()"'); ?>
    </div>
</div>

<?php require dirname(__DIR__, 2) . '/cdr_audio_player.php'; ?>

<script src="<?php echo asset('/assets/js/operator_panel.js'); ?>"></script>
