<?php
/**
 * Widget: phone_bar — Live phone status pill, CC break selector, and quick dial / active call controls.
 */
?>
<div class="phone-bar-widget">
<div class="header-phone-status-pill" id="header-phone-status-pill" title="<?php echo t('topbar.phone_status_tooltip'); ?>" onclick="openPhoneSettingsModal()">
    <span class="status-dot" id="header-status-dot"></span>
    <span class="status-text" id="header-status-text"><?php echo htmlspecialchars($user['extension'] ?: '3000'); ?></span>
</div>

<?php if (!empty($is_cc_agent)):
    $breakWorking = trim((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', t('topbar.break_working')));
    $breakOptions = [];
    $breakRows = [];
    if (class_exists('PauseReasonRepository')) {
        try {
            $breakRows = PauseReasonRepository::activeOrdered();
        } catch (\Throwable $e) {
            $breakRows = [];
        }
    }
    foreach ($breakRows as $br) {
        $bRaw = (string) ($br['name'] ?? '');
        if ($bRaw !== '') {
            $bDisp = (string) ($br['display_name'] ?? $bRaw);
            $breakOptions[] = [$bRaw, $bDisp, !empty($br['icon']) ? (string) $br['icon'] : '☕'];
        }
    }
    if ($breakOptions === []) {
        foreach (array_filter(array_map('trim', explode(',', getSystemSetting('cc_break_reasons', t('api_cc.default_break_reasons'))))) as $reason) {
            $breakOptions[] = [$reason, $reason, '⏸️'];
        }
    }
?>
    <label class="header-phone-status-pill header-break-pill" id="header-break-pill" title="<?php echo t('topbar.break_selector_tooltip'); ?>">
        <span class="header-break-emoji" id="header-break-emoji" aria-hidden="true">✅</span>
        <span class="status-text" id="header-break-text"><?php echo htmlspecialchars($breakWorking); ?></span>
        <select id="header-break-select" class="header-break-select" onchange="handleHeaderBreakChange(this.value)" aria-label="<?php echo htmlspecialchars(t('topbar.break_selector_tooltip')); ?>">
            <option value="" data-emoji="✅"><?php echo htmlspecialchars('✅ ' . $breakWorking); ?></option>
            <?php foreach ($breakOptions as [$bRawName, $bDispName, $bIcon]): ?>
                <option value="<?php echo htmlspecialchars($bRawName); ?>" data-emoji="<?php echo htmlspecialchars($bIcon); ?>"><?php echo htmlspecialchars($bIcon . ' ' . $bDispName); ?></option>
            <?php endforeach; ?>
        </select>
    </label>
<?php endif; ?>

<div class="header-quick-dial-wrapper" id="header-phone-controls">
    <div id="header-idle-controls" style="display: flex; align-items: center; gap: 6px;">
        <form id="header-quick-dial-form" class="header-quick-dial-form" action="#" method="get" autocomplete="off" novalidate data-no-spa="true" onsubmit="return handleHeaderQuickDialSubmit(event)">
            <input type="text" id="header-quick-dial-input" name="quick_dial" class="header-quick-dial-input" placeholder="<?php echo htmlspecialchars(t('topbar.quick_dial_placeholder'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('topbar.quick_dial_placeholder'), ENT_QUOTES); ?>" autocomplete="off" autocorrect="off" autocapitalize="none" spellcheck="false" enterkeyhint="go" readonly onpointerdown="this.removeAttribute('readonly')" ontouchstart="this.removeAttribute('readonly')" onfocus="this.removeAttribute('readonly')" onblur="if(!this.value&&!(window.matchMedia&&window.matchMedia('(pointer:coarse)').matches))this.setAttribute('readonly','')" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other" onkeydown="handleHeaderQuickDialKeydown(event)" oninput="handleHeaderQuickDialInput(this.value)">
            <button type="submit" class="header-quick-dial-submit-hidden" tabindex="-1" aria-label="<?php echo htmlspecialchars(t('softphone_drawer.voice_call_tooltip'), ENT_QUOTES); ?>"></button>
        </form>
        <script>if(window.matchMedia&&window.matchMedia('(pointer:coarse)').matches){var _qd=document.getElementById('header-quick-dial-input');if(_qd)_qd.removeAttribute('readonly');}</script>
        <div class="header-autocomplete-dropdown" id="header-autocomplete-dropdown" style="display: none;"></div>
        <?php $alwaysShowKeypad = class_exists('LayoutThemeService') && LayoutThemeService::userPrefFlag('always_show_keypad'); ?>
        <button type="button" id="header-idle-keypad-btn" class="topbar-btn" onclick="toggleHeaderSoftphoneDrawer()" data-tip="<?php echo htmlspecialchars(t('topbar.dtmf_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('topbar.dtmf_tooltip'), ENT_QUOTES); ?>"<?php echo $alwaysShowKeypad ? '' : ' style="display: none;"'; ?>>
            <i class="fas fa-th" aria-hidden="true"></i>
        </button>
        <button type="button" id="header-video-call-btn" class="topbar-btn btn-primary" onclick="headerQuickDialCall(true)" title="<?php echo t('topbar.video_call_tooltip'); ?>" style="display: none;">
            <i class="fas fa-video"></i>
        </button>
    </div>

    <div id="header-incoming-controls" style="display: none; align-items: center; gap: 6px;">
        <button type="button" class="topbar-btn btn-success header-btn-pulse" onclick="headerPhoneAnswerCall()" title="<?php echo t('topbar.answer_tooltip'); ?>">
            <i class="fas fa-phone"></i> <span class="topbar-btn-label"><?php echo t('topbar.answer_label'); ?></span>
        </button>
        <button type="button" id="header-answer-video-btn" class="topbar-btn btn-primary header-btn-pulse" onclick="headerPhoneAnswerCall(true)" title="<?php echo t('topbar.answer_video_tooltip'); ?>" style="display: none;">
            <i class="fas fa-video"></i> <span class="topbar-btn-label"><?php echo t('topbar.answer_video_label'); ?></span>
        </button>
        <button type="button" class="topbar-btn btn-danger" onclick="headerPhoneRejectCall()" title="<?php echo t('topbar.reject_tooltip'); ?>">
            <i class="fas fa-phone-slash"></i> <span class="topbar-btn-label"><?php echo t('topbar.reject_label'); ?></span>
        </button>
    </div>

    <div id="header-active-controls" style="display: none; align-items: center; gap: 6px;">
        <span id="header-call-timer" class="header-call-timer" role="timer" aria-live="off" data-tip="<?php echo htmlspecialchars(t('topbar.call_duration_tooltip'), ENT_QUOTES); ?>">00:00</span>
        <button type="button" class="topbar-btn" onclick="toggleHeaderSoftphoneDrawer()" title="<?php echo t('topbar.dtmf_tooltip'); ?>">
            <i class="fas fa-th"></i>
        </button>
        <button type="button" id="header-camera-btn" class="topbar-btn" onclick="headerPhoneToggleCamera()" title="<?php echo t('topbar.camera_tooltip'); ?>" style="display: none;">
            <i class="fas fa-video"></i>
        </button>
        <button type="button" id="header-hold-btn" class="topbar-btn btn-warning" onclick="headerPhoneToggleHold()" title="<?php echo t('topbar.hold_tooltip'); ?>">
            <i class="fas fa-pause"></i> <span id="header-hold-text" class="topbar-btn-label"><?php echo t('topbar.hold_label'); ?></span>
        </button>
        <button type="button" id="header-transfer-btn" class="topbar-btn btn-primary" onclick="headerPhonePromptTransfer()" title="<?php echo t('topbar.transfer_tooltip'); ?>">
            <i class="fas fa-exchange-alt"></i> <span class="topbar-btn-label"><?php echo t('topbar.transfer_label'); ?></span>
        </button>
        <button type="button" id="header-consult-btn" class="topbar-btn btn-primary" onclick="headerPhonePromptConsult()" title="<?php echo t('topbar.consult_tooltip'); ?>">
            <i class="fas fa-people-arrows"></i> <span class="topbar-btn-label"><?php echo t('topbar.consult_label'); ?></span>
        </button>
        <?php if (hasModulePermission('my_phone', 'view')): ?>
        <a href="/my-phone" id="header-myphone-btn" class="topbar-btn" title="<?php echo htmlspecialchars(t('my_phone.title'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('my_phone.title'), ENT_QUOTES); ?>">
            <i class="fas fa-phone-square" aria-hidden="true"></i>
        </a>
        <?php endif; ?>
        <span id="header-consult-controls" style="display: none; align-items: center; gap: 6px;">
            <button type="button" id="header-consult-complete-btn" class="topbar-btn btn-success" onclick="headerConsultComplete()" title="<?php echo t('topbar.consult_complete_label'); ?>" disabled>
                <i class="fas fa-check"></i> <span class="topbar-btn-label"><?php echo t('topbar.consult_complete_label'); ?></span>
            </button>
            <button type="button" class="topbar-btn btn-warning" onclick="headerConsultBack()" title="<?php echo t('topbar.consult_back_label'); ?>">
                <i class="fas fa-undo"></i> <span class="topbar-btn-label"><?php echo t('topbar.consult_back_label'); ?></span>
            </button>
        </span>
        <button type="button" class="topbar-btn btn-danger" onclick="headerPhoneHangup()" title="<?php echo t('topbar.hangup_tooltip'); ?>">
            <i class="fas fa-phone-slash"></i> <span class="topbar-btn-label"><?php echo t('topbar.hangup_label'); ?></span>
        </button>
    </div>
</div>
</div>
