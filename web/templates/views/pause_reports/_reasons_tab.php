<?php
/**
 * Break Reasons tab pane inside templates/views/pause_reports/index.php.
 *
 * @var string $csrf
 * @var list<array<string, mixed>> $reasons
 */
$canEditReasons = isset($can_edit_reasons) ? (bool) $can_edit_reasons : (hasNonReadOnlyModulePermission('pause_reports', 'edit') || hasNonReadOnlyModulePermission('pause_reasons', 'edit'));
$canDeleteReasons = isset($can_delete_reasons) ? (bool) $can_delete_reasons : (hasNonReadOnlyModulePermission('pause_reports', 'delete') || hasNonReadOnlyModulePermission('pause_reasons', 'delete'));
?>
<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-mug-hot"></i> <?php echo h(t('pause_reports.tab_reasons', 'Break Reasons')); ?></div>
        <div class="page-actions">
            <?php if ($canEditReasons): ?>
                <button type="button" class="btn btn-icon btn-primary btn-sm" onclick="openPauseReasonModal(null)" data-tip="<?php echo h(t('common.add_new')); ?>" aria-label="<?php echo h(t('common.add_new')); ?>">
                    <i class="fas fa-plus" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php echo uiTableOpen([
        ['label' => '#', 'class' => 'u-w-60'],
        t('pause_reports.col_reason'),
        ['label' => t('common.actions'), 'class' => 'text-right'],
    ]); ?>
        <?php if (empty($reasons)): ?>
            <?php echo uiTableEmptyRow(3, t('common.no_records'), 'fa-mug-hot'); ?>
        <?php else: ?>
            <?php foreach ($reasons as $r): ?>
                <tr>
                    <td><code class="u-fw-700 u-primary"><?php echo h($r['code']); ?></code></td>
                    <td>
                        <span class="u-fs-18 u-mr-6"><?php echo h(!empty($r['icon']) ? $r['icon'] : '☕'); ?></span>
                        <strong><?php echo h((string) ($r['display_name'] ?? $r['name'])); ?></strong>
                        <?php if (!empty($r['max_minutes'])): ?>
                            <span class="badge badge-info u-fs-11 u-ml-6"><?php echo (int) $r['max_minutes']; ?> <?php echo h(t('common.min_short')); ?></span>
                            <?php if (!empty($r['warn_on_exceed'])): ?>
                                <span class="badge badge-warning u-fs-11" data-tip="<?php echo h(t('pause_reasons.warn_on_exceed')); ?>" aria-label="<?php echo h(t('pause_reasons.warn_on_exceed')); ?>"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i></span>
                            <?php endif; ?>
                            <?php if (!empty($r['auto_unpause'])): ?>
                                <span class="badge badge-success u-fs-11" data-tip="<?php echo h(t('pause_reasons.auto_unpause')); ?>" aria-label="<?php echo h(t('pause_reasons.auto_unpause')); ?>"><i class="fas fa-rotate-left" aria-hidden="true"></i></span>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (!empty($r['block_direct_calls'])): ?>
                            <span class="badge badge-danger u-fs-11 u-ml-6" data-tip="<?php echo h(t('pause_reasons.block_direct_calls')); ?>" aria-label="<?php echo h(t('pause_reasons.block_direct_calls')); ?>"><i class="fas fa-phone-slash" aria-hidden="true"></i></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-right">
                        <div class="table-actions-cell">
                            <?php echo uiStatusToggleForm((int) $r['id'], (int) $r['is_active'], 'reason_id', 'toggle_status', '1', $canEditReasons); ?>
                            <button type="button" class="btn btn-secondary btn-sm" onclick='openPauseReasonModal(<?php echo jsArg($r); ?>)' data-tip="<?php echo h($canEditReasons ? t('common.edit') : t('common.view')); ?>" aria-label="<?php echo h($canEditReasons ? t('common.edit') : t('common.view')); ?>"><i class="fas <?php echo $canEditReasons ? 'fa-edit' : 'fa-eye'; ?>" aria-hidden="true"></i></button>
                            <?php if ($canDeleteReasons): ?>
                                <?php echo uiDeleteForm((int) $r['id'], 'reason_id', 'delete_reason', t('common.confirm_delete', 'Delete?'), t('common.delete'), 'fa-trash-alt', ['_tab' => 'reasons'], '', true); ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</div>

<div class="modal-overlay" id="pauseReasonModal">
    <div class="modal-card u-maxw-480">
        <div class="modal-header">
            <h3 class="u-title" id="pauseReasonModalTitle"><i class="fas fa-mug-hot u-primary"></i> <?php echo h(t('pause_reports.tab_reasons', 'Break Reasons')); ?></h3>
            <button type="button" class="btn btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('pauseReasonModal')" data-tip="<?php echo h(t('common.close')); ?>" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" autocomplete="off">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
                <input type="hidden" name="save_reason" value="1">
                <input type="hidden" name="_tab" value="reasons">
                <input type="hidden" name="id" id="pr_id" value="0">
                <div class="u-grid-2 u-gap-12">
                    <div class="form-group">
                        <label class="form-label" for="pr_code"><?php echo h(t('pause_reasons.code')); ?></label>
                        <input type="text" name="code" id="pr_code" class="form-control u-mono" maxlength="16" required placeholder="1">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pr_sort"><?php echo h(t('pause_reasons.sort_order')); ?></label>
                        <input type="number" name="sort_order" id="pr_sort" class="form-control" value="10">
                    </div>
                </div>
                <div class="u-grid-2 u-gap-12">
                    <div class="form-group">
                        <label class="form-label" for="pr_name"><?php echo h(t('pause_reports.col_reason')); ?></label>
                        <input type="text" name="name" id="pr_name" class="form-control" maxlength="80" required placeholder="<?php echo h(t('pause_reasons.name_placeholder')); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pr_icon"><?php echo h(t('pause_reasons.icon_unicode')); ?></label>
                        <input type="text" name="icon" id="pr_icon" class="form-control" maxlength="16" placeholder="☕ 🍽️ 📅 🎓">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="pr_max"><?php echo h(t('pause_reasons.max_minutes')); ?></label>
                    <input type="number" name="max_minutes" id="pr_max" class="form-control" min="1" max="1440" placeholder="15">
                </div>
                <div class="form-group">
                    <label class="u-check-label u-mb-6">
                        <input type="checkbox" name="warn_on_exceed" id="pr_warn" value="1" class="u-check" checked>
                        <span><?php echo h(t('pause_reasons.warn_on_exceed_label')); ?></span>
                    </label>
                    <label class="u-check-label u-mb-6">
                        <input type="checkbox" name="auto_unpause" id="pr_auto_unpause" value="1" class="u-check">
                        <span><?php echo h(t('pause_reasons.auto_unpause_label')); ?></span>
                    </label>
                    <label class="u-check-label u-mb-6">
                        <input type="checkbox" name="block_direct_calls" id="pr_block_direct" value="1" class="u-check">
                        <span><?php echo h(t('pause_reasons.block_direct_calls_label')); ?></span>
                    </label>
                    <label class="u-check-label">
                        <input type="checkbox" name="is_active" id="pr_active" value="1" class="u-check" checked>
                        <span><?php echo h(t('common.active')); ?></span>
                    </label>
                </div>
            </div>
            <?php echo uiModalFooter("UIHelper.closeOverlayModal('pauseReasonModal')", null, '', 'fa-save', null, $canEditReasons); ?>
        </form>
    </div>
</div>

<script>
window.openPauseReasonModal = function (row) {
    document.getElementById('pr_id').value = row ? (row.id || 0) : 0;
    document.getElementById('pr_code').value = row ? (row.code || '') : '';
    document.getElementById('pr_name').value = row ? (row.name || '') : '';
    document.getElementById('pr_icon').value = row ? (row.icon || '☕') : '☕';
    document.getElementById('pr_max').value = row && row.max_minutes ? row.max_minutes : '';
    document.getElementById('pr_sort').value = row ? (row.sort_order ?? 10) : 10;
    document.getElementById('pr_warn').checked = row ? Number(row.warn_on_exceed ?? 1) === 1 : true;
    document.getElementById('pr_auto_unpause').checked = row ? Number(row.auto_unpause ?? 0) === 1 : false;
    document.getElementById('pr_block_direct').checked = row ? Number(row.block_direct_calls ?? 0) === 1 : false;
    document.getElementById('pr_active').checked = row ? Number(row.is_active) === 1 : true;
    UIHelper.openOverlayModal('pauseReasonModal');
};
</script>
