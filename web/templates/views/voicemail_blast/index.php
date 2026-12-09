<?php
/**
 * Voicemail Blast groups management view.
 * Renders pbx_voicemail_blast_groups with active voicemail mailbox selectors.
 */
?>

<div class="card">
    <?php echo uiPageHeaderOpen('fa-inbox', t('vmblast.title'), 'vmblastHelpBox'); ?>
        <span class="badge badge-secondary u-fs-11 u-ml-8"><?php echo count($groups); ?></span>
    <?php echo uiPageHeaderActions(); ?>
        <?php if (hasModulePermission('voicemail_blast', 'edit')): ?>
            <button type="button" class="btn btn-primary btn-sm" onclick="openCreateVmBlastModal()" title="<?php echo t('vmblast.new_btn'); ?>">
                <i class="fas fa-plus-circle"></i> <?php echo t('vmblast.new_btn'); ?>
            </button>
        <?php endif; ?>
    <?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('vmblastHelpBox', t('vmblast.help_title')); ?>
        <p><?php echo t('vmblast.help_body'); ?></p>
        <ul>
            <li><strong><?php echo t('vmblast.help_mailboxes'); ?></strong> <?php echo t('vmblast.help_mailboxes_desc'); ?></li>
            <li><strong><?php echo t('vmblast.help_prompt'); ?></strong> <?php echo t('vmblast.help_prompt_desc'); ?></li>
        </ul>
    <?php echo uiHelpBoxClose(); ?>

    <?php echo uiTableOpen([
        ['label' => t('vmblast.col_ext'), 'class' => 'u-w-90'],
        t('vmblast.col_name'),
        t('vmblast.col_members'),
        t('vmblast.col_announcement'),
        t('vmblast.col_mode'),
        ['label' => t('common.status'), 'class' => 'u-w-100'],
        ['label' => t('my_phone.col_actions'), 'class' => 'text-right'],
    ]); ?>
        <?php if (empty($groups)): ?>
            <?php echo uiTableEmptyRow(7, t('vmblast.empty'), 'fa-inbox'); ?>
        <?php else: ?>
            <?php foreach ($groups as $g): ?>
                <?php $members = $g['members'] ?? []; ?>
                <tr>
                    <td>
                        <?php if (!empty($g['internal_number'])): ?>
                            <span class="badge badge-info u-fs-12"><i class="fas fa-phone-alt"></i> <?php echo htmlspecialchars($g['internal_number']); ?></span>
                        <?php else: ?>
                            <span class="text-muted u-fs-11">-</span>
                        <?php endif; ?>
                    </td>
                    <td class="u-strong"><?php echo htmlspecialchars($g['name']); ?></td>
                    <td>
                        <div class="u-d-flex u-gap-4 u-wrap">
                            <?php foreach ($members as $ext): ?>
                                <span class="badge badge-primary"><i class="fas fa-envelope"></i> <?php echo htmlspecialchars($ext); ?></span>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td>
                        <?php if (!empty($g['announcement_title'])): ?>
                            <span class="badge badge-secondary"><i class="fas fa-volume-up"></i> <?php echo htmlspecialchars($g['announcement_title']); ?></span>
                        <?php else: ?>
                            <span class="text-muted u-fs-11">-</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($g['skip_instructions'])): ?>
                            <span class="badge badge-warning"><?php echo t('vmblast.mode_skip'); ?></span>
                        <?php else: ?>
                            <span class="badge badge-secondary"><?php echo t('vmblast.mode_standard'); ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo uiStatusToggleForm($g['id'], $g['is_active'], 'vmblast_id'); ?></td>
                    <td class="text-right">
                        <?php echo uiRowActions($g, 'openEditVmBlastModal', 'vmblast_id', 'delete_vmblast_group', t('vmblast.confirm_delete')); ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php echo uiTableClose(); ?>
</div>

<div class="modal-overlay" id="vmblastModal">
    <div class="modal-card u-maxw-600">
        <div class="modal-header">
            <h3 class="u-title" id="vmblastModalTitle"><i class="fas fa-inbox u-primary"></i> <?php echo t('vmblast.modal_title'); ?></h3>
            <button type="button" class="btn btn-icon btn-secondary u-btn-pad" onclick="UIHelper.closeOverlayModal('vmblastModal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                <input type="hidden" name="save_vmblast_group" value="1">
                <input type="hidden" name="id" id="modal_vmb_id" value="0">

                <div class="u-d-grid u-gtc-1fr-2fr u-gap-16">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('vmblast.internal_number'); ?></label>
                        <input type="text" name="internal_number" id="modal_vmb_internal" class="form-control" placeholder="<?php echo t('common.eg'); ?> 7200" pattern="[0-9]{2,6}">
                        <small class="u-hint u-fs-11"><?php echo t('vmblast.internal_hint'); ?></small>
                    </div>

                    <div class="form-group">
                        <label class="form-label"><?php echo t('vmblast.group_name'); ?></label>
                        <input type="text" name="name" id="modal_vmb_name" class="form-control" placeholder="<?php echo t('vmblast.name_ph'); ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <div class="u-flex-between u-mb-6">
                        <label class="form-label u-m-0"><?php echo t('vmblast.members_label'); ?></label>
                        <div class="u-d-flex u-gap-6">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAllVmBlastMembers(true)"><?php echo t('vmblast.select_all'); ?></button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAllVmBlastMembers(false)"><?php echo t('vmblast.clear_all'); ?></button>
                        </div>
                    </div>
                    <div class="u-d-grid u-gtc-repeat-auto-fill-minmax-140-1fr u-gap-8 u-maxh-200 u-overflow-y-auto u-p-8 u-bd-1-solid-border-color u-r-8">
                        <?php if (empty($extensions)): ?>
                            <span class="u-muted u-fs-12"><?php echo t('vmblast.no_mailboxes'); ?></span>
                        <?php else: ?>
                            <?php foreach ($extensions as $u): ?>
                                <label class="u-check-label u-m-0 u-fs-12">
                                    <input type="checkbox" name="members[]" value="<?php echo htmlspecialchars($u['extension']); ?>" class="u-check js-vmblast-member">
                                    <span><?php echo htmlspecialchars($u['extension'] . (!empty($u['full_name']) ? ' - ' . $u['full_name'] : '')); ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <small class="u-hint u-fs-11"><?php echo t('vmblast.members_hint'); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('vmblast.announcement_label'); ?></label>
                    <select name="announcement_id" id="modal_vmb_announcement" class="form-control">
                        <option value="0"><?php echo t('vmblast.announcement_none'); ?></option>
                        <?php foreach ($announcements as $ann): ?>
                            <option value="<?php echo (int) $ann['id']; ?>"><?php echo htmlspecialchars($ann['title']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="u-grid-2 u-mt-10">
                    <label class="form-label u-check-label u-m-0">
                        <input type="hidden" name="skip_instructions" value="0">
                        <input type="checkbox" name="skip_instructions" id="modal_vmb_skip" value="1" class="u-check">
                        <span><?php echo t('vmblast.skip_instructions_label'); ?></span>
                    </label>
                    <label class="form-label u-check-label u-m-0">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" id="modal_vmb_active" value="1" checked class="u-check">
                        <span class="u-fw-600"><?php echo t('common.group_active'); ?></span>
                    </label>
                </div>

                <?php echo uiModalFooter("UIHelper.closeOverlayModal('vmblastModal')", t('common.save'), '', 'fa-save'); ?>
            </form>
        </div>
    </div>
</div>

<script src="<?php echo asset('/assets/js/voicemail_blast.js'); ?>"></script>
