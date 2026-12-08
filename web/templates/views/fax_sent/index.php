<div class="card">
    <?php echo uiPageHeaderOpen('fa-history', t('fax_sent.header_title'), 'faxSentHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

<?php echo uiPageHeaderClose(); ?>

        <?php echo uiHelpBoxOpen('faxSentHelpBox', t('fax_sent.help_title')); ?>
        <?php echo t('fax_sent.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

    <?php echo uiTableOpen([
        ['label' => '#', 'class' => 'col-hide-mobile u-w-50'],
        t('fax_sent.col_sender'),
        t('fax_sent.col_recipient'),
        t('fax_sent.col_date'),
        ['label' => t('fax_sent.col_completed'), 'class' => 'col-hide-mobile'],
        ['label' => t('fax_sent.col_pages'), 'class' => 'col-hide-mobile'],
        t('fax_sent.col_status'),
        ['label' => t('fax_sent.col_detail'), 'class' => 'col-hide-mobile'],
        ['label' => t('fax_sent.col_actions'), 'class' => 'text-right'],
    ]); ?>
                <?php if (empty($sent_faxes)): ?>
                    <?php echo uiTableEmptyRow(9, t('fax_sent.empty'), 'fa-paper-plane'); ?>
                <?php else: ?>
                    <?php foreach ($sent_faxes as $fax): ?>
                        <tr>
                            <td class="col-hide-mobile text-muted u-fs-12">#<?php echo $fax['id']; ?></td>
                            <td><span class="badge badge-info"><?php echo htmlspecialchars($fax['sender_extension']); ?></span></td>
                            <td class="u-strong"><?php echo htmlspecialchars($fax['destination_number']); ?></td>
                            <td><?php echo htmlspecialchars(formatDateTime($fax['created_at'])); ?></td>
                            <td class="col-hide-mobile"><?php echo $fax['completed_at'] ? htmlspecialchars(formatDateTime($fax['completed_at'])) : '-'; ?></td>
                            <td class="col-hide-mobile"><?php echo $fax['pages']; ?> <?php echo t('fax_sent.pages_suffix'); ?></td>
                            <td>
                                <?php echo uiStatusBadge($fax['status'], ['SUCCESS' => 'success', 'FAILED' => 'danger'], 'warning'); ?>
                            </td>
                            <?php
                                // The "empty error_message -> delivered fine" assumption was
                                // WRONG: a fax still PENDING (not finished yet) also has an
                                // empty error_message, and saying "delivered fine" is
                                // misleading (it has not been delivered yet) — the user
                                // noticed it live (2026-08-31). The text is now chosen by status.
                                if ($fax['error_message']) {
                                    $detail_text = $fax['error_message'];
                                } elseif ($fax['status'] === 'SUCCESS') {
                                    $detail_text = t('fax_sent.delivered_ok');
                                } else {
                                    $detail_text = t('fax_sent.in_progress');
                                }
                            ?>
                            <td class="col-hide-mobile u-muted u-fs-12">
                                <span class="cell-truncate" title="<?php echo htmlspecialchars($detail_text); ?>">
                                    <?php echo htmlspecialchars($detail_text); ?>
                                </span>
                            </td>
                            <td class="text-right">
                                <div class="table-actions-cell">
                                    <?php if ($fax['pdf_path'] && (str_starts_with($fax['pdf_path'], 's3:') || file_exists($fax['pdf_path']))): ?>
                                        <button class="btn btn-icon btn-secondary btn-sm" onclick="viewPdf('/api/fax_download.php?id=<?php echo $fax['id']; ?>&type=sent&view=1')" title="<?php echo t('fax_sent.view_tooltip'); ?>">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                        <a href="/api/fax_download.php?id=<?php echo $fax['id']; ?>&type=sent" class="btn btn-icon btn-primary btn-sm" target="_blank" rel="noopener" title="<?php echo t('fax_sent.download_tooltip'); ?>">
                                            <i class="fas fa-download"></i>
                                        </a>
                                    <?php else: ?>
                                        <span class="u-muted u-fs-11"><?php echo t('fax_sent.no_file'); ?></span>
                                    <?php endif; ?>
                                    <?php if ($fax['status'] === 'FAILED' && hasModulePermission('fax_sent', 'edit')): ?>
                                        <form method="POST" autocomplete="off" class="u-inline" onsubmit="return confirm(<?php echo jsArg(t('fax_sent.resend_confirm')); ?>);">
                                            <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                            <input type="hidden" name="resend_sent_fax" value="1">
                                            <input type="hidden" name="fax_id" value="<?php echo $fax['id']; ?>">
                                            <button type="submit" class="btn btn-icon btn-warning btn-sm" title="<?php echo t('fax_sent.resend_tooltip'); ?>">
                                                <i class="fas fa-redo"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (hasModulePermission('fax_sent', 'delete')): ?>
                                    <form method="POST" autocomplete="off" class="u-inline" onsubmit="return confirm(<?php echo jsArg(t('fax_sent.delete_confirm')); ?>);">
                                        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
                                        <input type="hidden" name="delete_sent_fax" value="1">
                                        <input type="hidden" name="fax_id" value="<?php echo $fax['id']; ?>">
                                        <button type="submit" class="btn btn-icon btn-danger btn-sm" title="<?php echo t('fax_sent.delete_tooltip'); ?>">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>

<!-- PDF Viewer Modal -->
<div class="modal-overlay" id="pdfModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-file-pdf u-danger"></i> <?php echo t('fax_sent.preview_title'); ?></h3>
            <button class="btn btn-secondary u-btn-pad" onclick="closePdfModal()"><i class="fas fa-times"></i> <?php echo t('fax_sent.close'); ?></button>
        </div>
        <div class="modal-body u-p-0 u-minh-500">
            <iframe class="u-w-100 u-h-550 u-bd-none" id="pdfFrame" src=""></iframe>
        </div>
    </div>
</div>
