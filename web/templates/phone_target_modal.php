<?php
/**
 * Web phone: where to transfer / consult. An extension or number can be typed,
 * or a name searched among the extensions and in the phone book.
 * Opened by headerPhonePromptTransfer() / headerPhonePromptConsult().
 */
?>
<div class="modal-overlay" id="phoneTargetModal">
    <div class="modal-card" style="max-width: 480px;">
        <div class="modal-header">
            <h3 class="u-title"><i id="phone-target-icon" class="fas fa-exchange-alt u-primary"></i> <span id="phone-target-title"></span></h3>
            <button type="button" class="btn btn-secondary u-btn-pad" onclick="headerTargetClose()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <input type="text" id="phone-target-input" class="form-control" autocomplete="off"
                   placeholder="<?php echo htmlspecialchars(t('phone_target.placeholder')); ?>"
                   oninput="headerTargetInput(this.value)" onkeydown="headerTargetKeydown(event)">
            <small class="u-muted u-fs-11"><?php echo t('phone_target.help'); ?></small>
            <div id="phone-target-results" class="phone-target-results"></div>
        </div>
        <div class="modal-footer" style="display: flex; justify-content: flex-end; gap: 8px; padding: 0 20px 18px;">
            <button type="button" class="btn btn-secondary" onclick="headerTargetClose()"><?php echo t('phone_target.cancel'); ?></button>
            <button type="button" class="btn btn-primary" id="phone-target-go" onclick="headerTargetConfirm()"></button>
        </div>
    </div>
</div>
