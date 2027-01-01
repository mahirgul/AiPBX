<?php
/**
 * Fax Cover Page tab pane inside templates/views/fax_mail_settings/index.php.
 * Holds both the organization default cover page settings and reusable
 * shared cover templates that can be assigned to individual Fax Units.
 *
 * @var array{mode: string, company: string, notice: string, logo: bool} $cover
 * @var bool $coverLogoFound
 * @var list<array<string, mixed>> $sharedCoverTemplates
 */
$canEditCover = $canEditFull ?? hasNonReadOnlyModulePermission('fax_mail_settings', 'edit');
$canDeleteCover = $canDeleteFull ?? hasNonReadOnlyModulePermission('fax_mail_settings', 'delete');
?>
<div class="card" id="fax-cover">
    <div class="card-header keep-header">
        <div class="card-title"><i class="fas fa-file-alt u-primary"></i> <?php echo h(t('fax_cover.title')); ?> <?php echo uiHint(t('fax_cover.limit_colour')); ?></div>
    </div>
    <form method="POST" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
        <input type="hidden" name="save_fax_cover" value="1">
        <input type="hidden" name="_tab" value="cover">
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label" for="fax_cover_mode"><?php echo t('fax_cover.field_mode'); ?></label>
                <select name="fax_cover_mode" id="fax_cover_mode" class="form-control">
                    <?php foreach (['off', 'optional', 'required'] as $mode): ?>
                        <option value="<?php echo $mode; ?>" <?php echo $cover['mode'] === $mode ? 'selected' : ''; ?>><?php echo t('fax_cover.mode_' . $mode); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="fax_cover_company"><?php echo t('fax_cover.field_company'); ?></label>
                <input type="text" name="fax_cover_company" id="fax_cover_company" class="form-control" maxlength="120" value="<?php echo h($cover['company']); ?>">
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="fax_cover_notice"><?php echo t('fax_cover.field_notice'); ?></label>
            <textarea name="fax_cover_notice" id="fax_cover_notice" class="form-control" rows="3" maxlength="1000"><?php echo h($cover['notice']); ?></textarea>
        </div>
        <div class="form-group">
            <label class="u-d-flex u-ai-center u-gap-6 u-fs-13">
                <input type="checkbox" name="fax_cover_logo" value="1" class="u-accent" <?php echo $cover['logo'] ? 'checked' : ''; ?>>
                <span><?php echo t('fax_cover.field_logo'); ?></span>
                <?php echo uiHint(t($coverLogoFound ? 'fax_cover.logo_help' : 'fax_cover.logo_missing')); ?>
            </label>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-secondary keep-label" name="cover_preview" value="1" formaction="/fax-mail-settings" formtarget="_blank" formnovalidate data-no-spa="true"><i class="fas fa-eye" aria-hidden="true"></i> <?php echo h(t('fax_cover.preview')); ?></button>
            <?php if ($canEditCover): ?>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> <?php echo h(t('common.save')); ?></button>
            <?php endif; ?>
        </div>
    </form>
</div>

<div class="card" id="fax-cover-templates">
    <div class="card-header keep-header">
        <div class="card-title"><i class="fas fa-clone u-primary"></i> <?php echo h(t('fax_cover.shared_templates')); ?> <?php echo uiHint(t('fax_cover.shared_templates_help')); ?></div>
        <div class="page-actions">
            <?php if ($canEditCover): ?>
                <button type="button" class="btn btn-icon btn-primary btn-sm" onclick="openSharedCoverTemplateModal(null)" data-tip="<?php echo h(t('fax_cover.template_add')); ?>" aria-label="<?php echo h(t('fax_cover.template_add')); ?>">
                    <i class="fas fa-plus" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php echo uiTableOpen([
        t('fax_cover.template_name'),
        t('fax_cover.template_company'),
        ['label' => t('fax_cover.col_logo'), 'class' => 'col-hide-mobile'],
        ['label' => t('common.actions'), 'class' => 'text-right'],
    ]); ?>
        <?php if (empty($sharedCoverTemplates)): ?>
            <?php echo uiTableEmptyRow(4, t('common.no_records'), 'fa-file-alt'); ?>
        <?php else: ?>
            <?php foreach ($sharedCoverTemplates as $tpl):
                $hasLogo = (int) ($tpl['logo'] ?? 0) === 1;
            ?>
                <tr>
                    <td class="u-strong"><?php echo h((string) $tpl['name']); ?></td>
                    <td class="u-muted u-fs-12"><?php echo h((string) ($tpl['company'] ?: '-')); ?></td>
                    <td class="col-hide-mobile">
                        <span class="ui-status-icon <?php echo $hasLogo ? 'is-active' : 'is-muted'; ?>" data-tip="<?php echo h($hasLogo ? t('common.yes') : t('common.no')); ?>" aria-label="<?php echo h($hasLogo ? t('common.yes') : t('common.no')); ?>">
                            <i class="fas <?php echo $hasLogo ? 'fa-check-circle' : 'fa-minus-circle'; ?>" aria-hidden="true"></i>
                        </span>
                    </td>
                    <td class="text-right">
                        <div class="table-actions-cell">
                            <form method="POST" action="/fax-mail-settings" target="_blank" data-no-spa="true" class="u-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                <input type="hidden" name="cover_preview" value="1">
                                <input type="hidden" name="cover_template" value="<?php echo (int) $tpl['id']; ?>">
                                <button type="submit" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('fax_cover.preview')); ?>" aria-label="<?php echo h(t('fax_cover.preview')); ?>"><i class="fas fa-eye" aria-hidden="true"></i></button>
                            </form>
                            <?php if ($canEditCover): ?>
                                <button type="button" class="btn btn-secondary btn-sm" onclick='openSharedCoverTemplateModal(<?php echo jsArg($tpl); ?>)' data-tip="<?php echo h(t('common.edit')); ?>" aria-label="<?php echo h(t('common.edit')); ?>"><i class="fas fa-edit" aria-hidden="true"></i></button>
                            <?php endif; ?>
                            <?php if ($canDeleteCover): ?>
                                <?php echo uiDeleteForm((int) $tpl['id'], 'template_id', 'delete_shared_cover_template', t('fax_cover.template_delete_confirm'), t('common.delete'), 'fa-trash-alt', ['_tab' => 'cover'], '', true); ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</div>

<div class="modal-overlay" id="sharedCoverTemplateModal">
    <div class="modal-card u-maxw-520">
        <div class="modal-header">
            <h3 class="u-title" id="sharedCoverModalTitle"><i class="fas fa-file-alt u-primary"></i> <?php echo h(t('fax_cover.shared_templates')); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('sharedCoverTemplateModal')" data-tip="<?php echo h(t('common.close')); ?>" aria-label="<?php echo h(t('common.close')); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" autocomplete="off">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_shared_cover_template" value="1">
                <input type="hidden" name="_tab" value="cover">
                <input type="hidden" name="template_id" id="shared_tpl_id" value="0">
                <div class="form-group">
                    <label class="form-label" for="shared_tpl_name"><?php echo t('fax_cover.template_name'); ?></label>
                    <input type="text" name="template_name" id="shared_tpl_name" class="form-control" maxlength="60" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="shared_tpl_company"><?php echo t('fax_cover.template_company'); ?></label>
                    <input type="text" name="template_company" id="shared_tpl_company" class="form-control" maxlength="120">
                </div>
                <div class="form-group">
                    <label class="form-label" for="shared_tpl_notice"><?php echo t('fax_cover.template_notice'); ?></label>
                    <textarea name="template_notice" id="shared_tpl_notice" class="form-control" rows="3" maxlength="1000"></textarea>
                </div>
                <div class="form-group">
                    <label class="u-check-label">
                        <input type="checkbox" name="template_logo" id="shared_tpl_logo" value="1" class="u-accent">
                        <span><?php echo t('fax_cover.template_logo'); ?></span>
                    </label>
                </div>
            </div>
            <?php echo uiModalFooter("UIHelper.closeOverlayModal('sharedCoverTemplateModal')", null, '', 'fa-save', null, $canEditCover); ?>
        </form>
    </div>
</div>

<script>
window.openSharedCoverTemplateModal = function (row) {
    document.getElementById('shared_tpl_id').value = row ? (row.id || 0) : 0;
    document.getElementById('shared_tpl_name').value = row ? (row.name || '') : '';
    document.getElementById('shared_tpl_company').value = row ? (row.company || '') : '';
    document.getElementById('shared_tpl_notice').value = row ? (row.notice || '') : '';
    document.getElementById('shared_tpl_logo').checked = row ? parseInt(row.logo || 0, 10) === 1 : false;
    UIHelper.openOverlayModal('sharedCoverTemplateModal');
};
</script>
