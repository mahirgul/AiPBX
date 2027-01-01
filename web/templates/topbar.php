<?php
/**
 * Header Topbar & Quick Controls Component
 */
?>
<header class="top-bar">
    <div class="top-bar-left">
<?php
$is_collapsed_cookie = $is_collapsed_cookie ?? (isset($_COOKIE['sidebar_collapsed']) && $_COOKIE['sidebar_collapsed'] === 'true');
?>
        <button type="button" class="sidebar-toggle-btn" id="header-sidebar-toggle" onclick="toggleSidebar(event)" title="<?php echo t('sidebar.toggle_tooltip'); ?>">
            <i class="fas <?php echo $is_collapsed_cookie ? 'fa-chevron-right' : 'fa-chevron-left'; ?>" id="header-sidebar-toggle-icon"></i>
        </button>

        <!-- Live Phone Status Badge (clicking opens the phone settings modal) -->
        <div class="header-phone-status-pill" id="header-phone-status-pill" title="<?php echo t('topbar.phone_status_tooltip'); ?>" onclick="openPhoneSettingsModal()">
            <span class="status-dot" id="header-status-dot"></span>
            <span class="status-text" id="header-status-text"><?php echo htmlspecialchars($user['extension'] ?: '3000'); ?></span>
        </div>


        <!-- Break: a pill like the phone status (icon only on a phone); the native list lies over it, invisible -->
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

        <!-- Quick Phone Call & Dynamic Call Control Group -->
        <div class="header-quick-dial-wrapper" id="header-phone-controls">
            <!-- 1. IDLE / READY STATE CONTROLS -->
            <div id="header-idle-controls" class="header-call-controls">
                <!-- Quick Dial Input & Autocomplete Dropdown -->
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

            <!-- 2. INCOMING CALL STATE CONTROLS -->
            <div id="header-incoming-controls" class="header-call-controls" style="display: none;">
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

            <!-- 3. ACTIVE CALL / DIALING STATE CONTROLS -->
            <div id="header-active-controls" class="header-call-controls" style="display: none;">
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
                <span id="header-consult-controls" class="header-call-controls" style="display: none;">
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

    <!-- Top Bar Right: Pending Sync (Uygula) Dropdown & Actions -->
    <div class="top-bar-right">
        <?php if (userHasRole('admin')): /* api/notices.php checks it too */ ?>
            <div class="header-notices-wrapper" id="header-notices">
                <button type="button" class="topbar-btn header-notices-btn" id="header-notices-btn" onclick="toggleNotices(event)"
                        title="<?php echo htmlspecialchars(t('notices.title')); ?>" aria-label="<?php echo htmlspecialchars(t('notices.title')); ?>" aria-expanded="false">
                    <i class="fas fa-bell"></i>
                    <span class="header-notices-count" id="header-notices-count" hidden>0</span>
                </button>
                <div class="header-sync-dropdown header-notices-dropdown" id="header-notices-dropdown" role="dialog" aria-label="<?php echo htmlspecialchars(t('notices.title')); ?>">
                    <div class="header-sync-dropdown-title"><i class="fas fa-bell"></i> <?php echo htmlspecialchars(t('notices.title')); ?></div>
                    <div class="header-notices-list" id="header-notices-list"><div class="header-notices-empty"><?php echo htmlspecialchars(t('notices.loading')); ?></div></div>
                    <a href="/health" class="header-notices-foot" onclick="closeNotices()"><?php echo htmlspecialchars(t('notices.all_checks')); ?> →</a>
                </div>
            </div>
        <?php endif; ?>
        <?php
        if (!isset($pending_sync_count)) {
            require_once __DIR__ . '/../src/asterisk_sync.php';
            $pending_sync_count = hasModulePermission('pending_sync', 'view') ? getPendingSyncCount() : 0;
        }
        ?>
        <?php if (hasModulePermission('pending_sync', 'view')): ?>
            <div class="header-sync-wrapper" id="header-pending-sync-container" style="display: <?php echo $pending_sync_count > 0 ? 'inline-flex' : 'none'; ?>;">
                <button type="button" class="btn header-sync-btn" id="header-sync-btn" onclick="toggleHeaderSyncDropdown(event)" title="<?php echo t('sidebar.pending_sync_tooltip'); ?>">
                    <i class="fas fa-cloud-upload-alt"></i>
                    <span class="header-sync-label"><?php echo t('sidebar.pending_sync_label'); ?></span>
                    <span class="header-sync-count" id="header-pending-sync-count"><?php echo $pending_sync_count; ?></span>
                    <i class="fas fa-chevron-down header-sync-arrow"></i>
                </button>

                <div class="header-sync-dropdown" id="headerSyncDropdown">
                    <div class="header-sync-dropdown-title">
                        <i class="fas fa-tasks"></i> <?php echo t('topbar.pending_changes_title'); ?> (<span id="header-sync-dropdown-count"><?php echo $pending_sync_count; ?></span>)
                    </div>
                    
                    <?php if (hasModulePermission('pending_sync', 'edit')): ?>
                    <button type="button" class="header-sync-dropdown-item" onclick="executeDirectPendingSync(event)">
                        <div class="sync-item-icon sync-item-icon-direct">
                            <i class="fas fa-bolt"></i>
                        </div>
                        <div class="sync-item-text">
                            <div class="sync-item-title"><?php echo t('topbar.direct_apply'); ?></div>
                            <div class="sync-item-desc"><?php echo t('topbar.direct_apply_desc'); ?></div>
                        </div>
                    </button>
                    <?php endif; ?>

                    <a href="/pending-sync" class="header-sync-dropdown-item" onclick="closeHeaderSyncDropdown()">
                        <div class="sync-item-icon sync-item-icon-review">
                            <i class="fas fa-list-check"></i>
                        </div>
                        <div class="sync-item-text">
                            <div class="sync-item-title"><?php echo t('topbar.review_apply'); ?></div>
                            <div class="sync-item-desc"><?php echo t('topbar.review_apply_desc'); ?></div>
                        </div>
                    </a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</header>
