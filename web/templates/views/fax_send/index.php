<div class="card fax-send-card">
    <?php echo uiPageHeaderOpen('fa-fax', t('sidebar.group_fax'), 'faxSendHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>

<?php echo uiPageHeaderClose(); ?>
    <?php $faxActiveTab = 'send'; require dirname(__DIR__) . '/fax_inbox/_fax_tabs_bar.php'; ?>

        <?php echo uiHelpBoxOpen('faxSendHelpBox', t('fax_send.help_title')); ?>
        <?php echo t('fax_send.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>



    <!-- Send mode tabs: Upload PDF / Write text -->
    <div class="fax-compose-tabs u-m-12-20-0">
        <button type="button" class="fax-compose-tab-btn active" data-mode="pdf" onclick="switchFaxComposeMode('pdf')">
            <i class="fas fa-file-pdf"></i> <?php echo t('fax_send.tab_pdf'); ?>
        </button>
        <button type="button" class="fax-compose-tab-btn" data-mode="text" onclick="switchFaxComposeMode('text')">
            <i class="fas fa-align-left"></i> <?php echo t('fax_send.tab_text'); ?>
        </button>
    </div>

    <?php
    // Who has no fax number to send from (issue #154) is told so, instead of a number the server refuses.
    $canSend = $user_role === 'admin' ? ($fax_users !== [] || $user_ext !== '') : $own_numbers !== [];
    ?>
    <?php if (!$canSend): ?>
        <div class="alert alert-warning u-m-16-20"><i class="fas fa-triangle-exclamation"></i> <?php echo t('fax_send.no_number'); ?></div>
    <?php endif; ?>
    <form method="POST" autocomplete="off" enctype="multipart/form-data" id="faxSendForm">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
        <input type="hidden" name="compose_mode" id="fax_compose_mode_input" value="pdf">
        <input type="hidden" name="fax_text_content" id="fax_text_content_input">

        <div class="fax-send-fields">
        <div class="form-group">
            <label class="form-label"><?php echo t('fax_send.field_sender'); ?></label>
            <?php if ($user_role === 'admin' && !empty($fax_users)): ?>
                <select name="sender_did" id="fax_sender_did" class="form-control" required>
                    <option value=""><?php echo t('fax_send.sender_select_placeholder'); ?></option>
                    <?php foreach ($fax_users as $fu): ?>
                        <option value="<?php echo htmlspecialchars($fu['extension']); ?>"><?php echo htmlspecialchars($fu['full_name']); ?> (<?php echo htmlspecialchars($fu['extension']); ?>)</option>
                    <?php endforeach; ?>
                </select>
                <small class="u-hint u-fs-11"><?php echo t('fax_send.sender_admin_help'); ?></small>
            <?php elseif (count($own_numbers) > 1): ?>
                <select name="sender_did" id="fax_sender_did" class="form-control" required>
                    <?php foreach ($own_numbers as $number): ?>
                        <option value="<?php echo htmlspecialchars($number); ?>"<?php echo $number === (string) $user_ext ? ' selected' : ''; ?>><?php echo htmlspecialchars($number); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php else: ?>
                <input type="text" name="sender_did" id="fax_sender_did" class="form-control u-opacity-0-8" value="<?php echo htmlspecialchars($user_role === 'admin' ? $user_ext : ($own_numbers[0] ?? '')); ?>" readonly>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label class="form-label"><?php echo t('fax_send.field_dest'); ?></label>
            <div class="u-relative">
                <i class="fas fa-phone-alt u-pos-absolute u-left-16 u-top-15 u-muted"></i>
                <input type="text" name="dest_number" class="form-control u-pl-44" required>
            </div>
            <small class="u-hint u-fs-11"><?php echo t('fax_send.dest_help'); ?></small>
        </div>

        </div>

        <div id="fax-compose-pdf" class="fax-compose-panel">
            <div class="form-group">
                <label class="form-label"><?php echo t('fax_send.field_pdf'); ?></label>
                <input type="file" name="pdf_file" id="fax_pdf_file_input" class="form-control" accept=".pdf">
                <small class="u-hint u-fs-11"><?php echo t('fax_send.pdf_help'); ?></small>
            </div>
        </div>

        <div id="fax-compose-text" class="fax-compose-panel" style="display: none;">
            <div class="form-group">
                <label class="form-label"><?php echo t('fax_send.field_text'); ?></label>
                <div id="fax-text-toolbar">
                    <select class="ql-font">
                        <option value="dejavusans" selected>Sans</option>
                        <option value="dejavuserif">Serif</option>
                        <option value="dejavusansmono"><?php echo t('fax_send.font_mono'); ?></option>
                    </select>
                    <select class="ql-size">
                        <option value="10px">10</option>
                        <option value="12px" selected>12</option>
                        <option value="14px">14</option>
                        <option value="16px">16</option>
                        <option value="18px">18</option>
                        <option value="20px">20</option>
                        <option value="24px">24</option>
                    </select>
                    <button class="ql-bold"></button>
                    <button class="ql-italic"></button>
                    <button class="ql-underline"></button>
                    <select class="ql-align"></select>
                    <button class="ql-list" value="ordered"></button>
                    <button class="ql-list" value="bullet"></button>
                </div>
                <div id="fax-text-editor" data-placeholder="<?php echo htmlspecialchars(t('fax_send.text_placeholder')); ?>"></div>
                <small class="u-hint u-fs-11"><?php echo t('fax_send.text_help'); ?></small>
            </div>
        </div>

        <?php
        $sharedTemplates = $shared_templates ?? [];
        $unitCovers = $unit_covers ?? [];
        $initialPolicy = $initial_cover_policy ?? ['mode' => $cover['mode'], 'template_id' => 0];
        $anyUnitCoverOn = $cover['mode'] !== 'off';
        foreach ($unitCovers as $uc) {
            if (($uc['mode'] ?? 'off') !== 'off') {
                $anyUnitCoverOn = true;
                break;
            }
        }
        $hasAnyTemplates = !empty($sharedTemplates);
        ?>
        <?php if ($anyUnitCoverOn): ?>
        <div id="fax-cover-panel" class="form-group u-bd-1-solid-border-color u-r-8 u-p-16" style="<?php echo $initialPolicy['mode'] === 'off' ? 'display: none;' : ''; ?>">
            <label class="u-d-flex u-ai-center u-gap-8 u-fw-600 u-fs-13">
                <input type="checkbox" name="cover_enabled" id="fax_cover_enabled" value="1" checked <?php echo $initialPolicy['mode'] === 'required' ? 'disabled' : ''; ?>>
                <span id="fax_cover_enabled_label"><?php echo t($initialPolicy['mode'] === 'required' ? 'fax_cover.field_required' : 'fax_cover.field_enabled'); ?></span>
            </label>
            <div id="fax-cover-fields">
            <?php if ($hasAnyTemplates || $user_role === 'admin'): ?>
            <div class="form-group u-mt-12 u-mb-0">
                <label class="form-label" for="fax_cover_template"><?php echo t('fax_cover.field_template'); ?></label>
                <div class="u-d-flex u-gap-8 u-ai-center">
                    <select name="cover_template" id="fax_cover_template" class="form-control u-flex-1">
                        <option value="0"><?php echo t('fax_cover.template_org'); ?></option>
                        <?php foreach ($sharedTemplates as $tpl): ?>
                            <option value="<?php echo (int) $tpl['id']; ?>"<?php echo (int) $initialPolicy['template_id'] === (int) $tpl['id'] ? ' selected' : ''; ?>><?php echo h((string) $tpl['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($user_role === 'admin'): ?>
                        <a href="/fax-mail-settings?tab=cover" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo h(t('fax_cover.shared_templates')); ?>" aria-label="<?php echo h(t('fax_cover.shared_templates')); ?>">
                            <i class="fas fa-sliders" aria-hidden="true"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            <div class="u-grid-2 u-mt-12">
                <div class="form-group u-mb-0">
                    <label class="form-label"><?php echo t('fax_cover.label_to'); ?></label>
                    <input type="text" name="cover_to" class="form-control" maxlength="120">
                </div>
                <div class="form-group u-mb-0">
                    <label class="form-label"><?php echo t('fax_cover.label_subject'); ?></label>
                    <input type="text" name="cover_subject" class="form-control" maxlength="200">
                </div>
            </div>
            <div class="form-group u-mt-12 u-mb-0">
                <label class="form-label"><?php echo t('fax_cover.field_message'); ?></label>
                <textarea name="cover_message" class="form-control" rows="3" maxlength="2000"></textarea>
            </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (hasModulePermission('fax_send', 'edit')): ?>
        <div class="form-actions">
            <button type="submit" class="btn btn-secondary keep-label" name="cover_preview" value="1" formaction="/fax-send" formtarget="_blank" formnovalidate data-no-spa="true">
                <i class="fas fa-eye" aria-hidden="true"></i> <?php echo h(t('fax_cover.preview')); ?>
            </button>
            <button type="submit" class="btn btn-primary keep-label"<?php echo $canSend ? '' : ' disabled'; ?>>
                <i class="fas fa-paper-plane" aria-hidden="true"></i> <?php echo h(t('fax_send.send_tooltip')); ?>
            </button>
        </div>
        <?php else: ?>
        <div class="u-mt-16 u-p-12 u-r-8 u-bg-bg-card u-bd-1-solid-border-color u-ta-center u-muted u-fs-13">
            <i class="fas fa-info-circle"></i> <?php echo t('common.readonly_mode'); ?>
        </div>
        <?php endif; ?>
    </form>
</div>

<script>
window.FAX_UNIT_COVERS = <?php echo jsValue($unit_covers ?? []); ?>;
window.FAX_COVER_GLOBAL = <?php echo jsValue(['mode' => $cover['mode'] ?? 'off', 'template_id' => 0]); ?>;
window.FAX_COVER_I18N = {
    optional: <?php echo jsValue(t('fax_cover.field_enabled')); ?>,
    required: <?php echo jsValue(t('fax_cover.field_required')); ?>
};
</script>
<link rel="stylesheet" href="<?php echo asset('/assets/css/quill.snow.css'); ?>">
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/fax_send.css'); ?>">
<script src="<?php echo asset('/assets/js/quill.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/fax_send.js'); ?>"></script>
