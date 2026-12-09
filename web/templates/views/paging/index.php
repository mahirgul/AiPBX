<?php
/**
 * Paging & Intercom management view.
 * Renders pbx_paging_groups and displays active intercom feature-code prefix.
 */
?>

<div class="card">
    <?php echo uiPageHeaderOpen('fa-bullhorn', t('paging.title'), 'pagingHelpBox'); ?>
        <span class="badge badge-secondary u-fs-11 u-ml-8"><?php echo count($groups); ?></span>
        <span class="badge badge-info u-fs-11 u-ml-8" title="<?php echo t('paging.intercom_hint'); ?>">
            <i class="fas fa-microphone-alt"></i> <?php echo t('paging.intercom_code'); ?>: <?php echo htmlspecialchars($intercomCode); ?>
        </span>
    <?php echo uiPageHeaderActions(); ?>
        <?php if (hasModulePermission('paging', 'edit')): ?>
            <button type="button" class="btn btn-primary btn-sm" onclick="openCreatePagingModal()" title="<?php echo t('paging.new_btn'); ?>">
                <i class="fas fa-plus-circle"></i> <?php echo t('paging.new_btn'); ?>
            </button>
        <?php endif; ?>
    <?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('pagingHelpBox', t('paging.help_title')); ?>
        <p><?php echo t('paging.help_body'); ?></p>
        <ul>
            <li><strong><?php echo t('paging.help_paging'); ?></strong> <?php echo t('paging.help_paging_desc'); ?></li>
            <li><strong><?php echo t('paging.help_intercom'); ?></strong> <?php echo sprintf(t('paging.help_intercom_desc'), htmlspecialchars($intercomCode)); ?></li>
            <li><strong><?php echo t('paging.help_duplex'); ?></strong> <?php echo t('paging.help_duplex_desc'); ?></li>
        </ul>
    <?php echo uiHelpBoxClose(); ?>

    <?php echo uiTableOpen([
        ['label' => t('paging.col_ext'), 'class' => 'u-w-90'],
        t('paging.col_name'),
        t('paging.col_members'),
        t('paging.col_options'),
        ['label' => t('paging.col_timeout'), 'class' => 'u-w-90'],
        ['label' => t('common.status'), 'class' => 'u-w-100'],
        ['label' => t('my_phone.col_actions'), 'class' => 'text-right'],
    ]); ?>
        <?php if (empty($groups)): ?>
            <?php echo uiTableEmptyRow(7, t('paging.empty'), 'fa-bullhorn'); ?>
        <?php else: ?>
            <?php foreach ($groups as $pg): ?>
                <?php $members = $pg['members'] ?? []; ?>
                <tr>
                    <td>
                        <?php if (!empty($pg['internal_number'])): ?>
                            <span class="badge badge-info u-fs-12"><i class="fas fa-phone-alt"></i> <?php echo htmlspecialchars($pg['internal_number']); ?></span>
                        <?php else: ?>
                            <span class="text-muted u-fs-11">-</span>
                        <?php endif; ?>
                    </td>
                    <td class="u-strong"><?php echo htmlspecialchars($pg['name']); ?></td>
                    <td>
                        <div class="u-d-flex u-gap-4 u-wrap">
                            <?php foreach ($members as $ext): ?>
                                <span class="badge badge-primary"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($ext); ?></span>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td>
                        <div class="u-d-flex u-gap-4 u-wrap">
                            <?php if (!empty($pg['duplex'])): ?>
                                <span class="badge badge-warning"><?php echo t('paging.opt_duplex'); ?></span>
                            <?php else: ?>
                                <span class="badge badge-secondary"><?php echo t('paging.opt_oneway'); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($pg['skip_busy'])): ?>
                                <span class="badge badge-info"><?php echo t('paging.opt_skip_busy'); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($pg['auto_answer'])): ?>
                                <span class="badge badge-success"><?php echo t('paging.opt_auto_answer'); ?></span>
                            <?php endif; ?>
                            <?php if (empty($pg['beep'])): ?>
                                <span class="badge badge-secondary"><?php echo t('paging.opt_no_beep'); ?></span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td><span class="badge badge-secondary"><?php echo (int) $pg['timeout_sec']; ?> <?php echo t('common.sec_short'); ?></span></td>
                    <td><?php echo uiStatusToggleForm($pg['id'], $pg['is_active'], 'paging_id'); ?></td>
                    <td class="text-right">
                        <?php echo uiRowActions($pg, 'openEditPagingModal', 'paging_id', 'delete_paging_group', t('paging.confirm_delete')); ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</div>

<div class="modal-overlay" id="pagingModal">
    <div class="modal-card u-maxw-600">
        <div class="modal-header">
            <h3 class="u-title" id="pagingModalTitle"><i class="fas fa-bullhorn u-primary"></i> <?php echo t('paging.modal_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('pagingModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_paging_group" value="1">
                <input type="hidden" name="id" id="modal_pg_id" value="0">

                <div class="u-d-grid u-gtc-1fr-2fr u-gap-16">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('paging.internal_number'); ?></label>
                        <input type="text" name="internal_number" id="modal_pg_internal" class="form-control" placeholder="<?php echo t('common.eg'); ?> 7100" pattern="[0-9]{2,6}">
                        <small class="u-hint u-fs-11"><?php echo t('paging.internal_hint'); ?></small>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?php echo t('paging.group_name'); ?></label>
                        <input type="text" name="name" id="modal_pg_name" class="form-control" placeholder="<?php echo t('paging.name_ph'); ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <div class="u-flex-between u-mb-6">
                        <label class="form-label u-m-0"><?php echo t('paging.members_label'); ?></label>
                        <div class="u-d-flex u-gap-6">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAllPagingMembers(true)"><?php echo t('paging.select_all'); ?></button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAllPagingMembers(false)"><?php echo t('paging.clear_all'); ?></button>
                        </div>
                    </div>
                    <div class="u-d-grid u-gtc-repeat-auto-fill-minmax-140-1fr u-gap-8 u-maxh-200 u-overflow-y-auto u-p-8 u-bd-1-solid-border-color u-r-8" id="pagingMembersBox">
                        <?php if (empty($extensions)): ?>
                            <span class="u-muted u-fs-12"><?php echo t('paging.no_extensions'); ?></span>
                        <?php else: ?>
                            <?php foreach ($extensions as $u): ?>
                                <label class="u-check-label u-m-0 u-fs-12">
                                    <input type="checkbox" name="members[]" value="<?php echo htmlspecialchars($u['extension']); ?>" class="u-check js-paging-member">
                                    <span><?php echo htmlspecialchars($u['extension'] . (!empty($u['full_name']) ? ' - ' . $u['full_name'] : '')); ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <small class="u-hint u-fs-11"><?php echo t('paging.members_hint'); ?></small>
                </div>

                <div class="u-grid-2 u-mt-10">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('paging.timeout_sec'); ?></label>
                        <input type="number" name="timeout_sec" id="modal_pg_timeout" class="form-control" value="30" min="5" max="300" required>
                    </div>
                    <div class="form-group u-d-flex u-ai-flex-end u-pb-8">
                        <label class="form-label u-check-label u-m-0">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" id="modal_pg_active" value="1" checked class="u-check">
                            <span class="u-fw-600"><?php echo t('common.group_active'); ?></span>
                        </label>
                    </div>
                </div>

                <div class="u-grid-2 u-gap-8 u-mt-8">
                    <label class="form-label u-check-label u-m-0">
                        <input type="hidden" name="duplex" value="0">
                        <input type="checkbox" name="duplex" id="modal_pg_duplex" value="1" class="u-check">
                        <span><?php echo t('paging.duplex_label'); ?></span>
                    </label>
                    <label class="form-label u-check-label u-m-0">
                        <input type="hidden" name="skip_busy" value="0">
                        <input type="checkbox" name="skip_busy" id="modal_pg_skip_busy" value="1" checked class="u-check">
                        <span><?php echo t('paging.skip_busy_label'); ?></span>
                    </label>
                    <label class="form-label u-check-label u-m-0">
                        <input type="hidden" name="auto_answer" value="0">
                        <input type="checkbox" name="auto_answer" id="modal_pg_auto_answer" value="1" checked class="u-check">
                        <span><?php echo t('paging.auto_answer_label'); ?></span>
                    </label>
                    <label class="form-label u-check-label u-m-0">
                        <input type="hidden" name="beep" value="0">
                        <input type="checkbox" name="beep" id="modal_pg_beep" value="1" checked class="u-check">
                        <span><?php echo t('paging.beep_label'); ?></span>
                    </label>
                </div>

                <?php echo uiModalFooter("UIHelper.closeOverlayModal('pagingModal')", t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>

<script src="<?php echo asset('/assets/js/paging.js'); ?>"></script>
