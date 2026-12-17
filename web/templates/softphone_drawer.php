<?php
/**
 * Header Softphone DTMF Keypad Drawer Component
 */
?>
<!-- Floating Header Softphone Keypad Drawer -->
<div class="header-phone-drawer" id="headerSoftphoneDrawer">
    <div class="header-phone-drawer-head">
        <div class="header-phone-drawer-title">
            <i class="fas fa-th u-primary"></i> <?php echo t('softphone_drawer.title'); ?>
        </div>
        <button type="button" class="btn btn-icon btn-compact-icon btn-secondary" onclick="closeHeaderSoftphoneDrawer()" data-tip="<?php echo htmlspecialchars(t('softphone_drawer.close_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('softphone_drawer.close_tooltip'), ENT_QUOTES); ?>">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </div>

    <div class="header-phone-keypad">
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('1')">1</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('2')">2</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('3')">3</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('4')">4</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('5')">5</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('6')">6</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('7')">7</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('8')">8</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('9')">9</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('*')">*</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('0')">0</button>
        <button type="button" class="header-phone-key" onclick="headerPhonePressKey('#')">#</button>
    </div>

    <div class="header-phone-drawer-foot">
        <button type="button" class="btn btn-secondary header-phone-drawer-clear" onclick="headerPhoneClear()" data-tip="<?php echo htmlspecialchars(t('softphone_drawer.clear_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('softphone_drawer.clear_tooltip'), ENT_QUOTES); ?>">
            <i class="fas fa-backspace" aria-hidden="true"></i> <?php echo t('softphone_drawer.clear_label'); ?>
        </button>
        <button type="button" id="header-phone-drawer-call" class="btn btn-success header-phone-drawer-call" onclick="headerPhoneDrawerCall()" data-tip="<?php echo htmlspecialchars(t('my_phone.btn_call'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.btn_call'), ENT_QUOTES); ?>">
            <i class="fas fa-phone" aria-hidden="true"></i>
        </button>
    </div>
</div>
