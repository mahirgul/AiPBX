<?php
// Central Notification Collector with strict message deduplication
$all_notifications = [];
$seen_messages = [];

if (function_exists('getFlashNotifications')) {
    $flash_items = getFlashNotifications();
    foreach ($flash_items as $item) {
        $msg_text = trim($item['message'] ?? '');
        if (!empty($msg_text) && !isset($seen_messages[$msg_text])) {
            $all_notifications[] = ['message' => $msg_text, 'type' => $item['type'] ?? 'info'];
            $seen_messages[$msg_text] = true;
        }
    }
}

if (!empty($message)) {
    $m_text = trim($message);
    if (!empty($m_text) && !isset($seen_messages[$m_text])) {
        $all_notifications[] = ['message' => $m_text, 'type' => 'success'];
        $seen_messages[$m_text] = true;
    }
}
if (!empty($error)) {
    $e_text = trim($error);
    if (!empty($e_text) && !isset($seen_messages[$e_text])) {
        $all_notifications[] = ['message' => $e_text, 'type' => 'danger'];
        $seen_messages[$e_text] = true;
    }
}
if (!empty($warning)) {
    $w_text = trim($warning);
    if (!empty($w_text) && !isset($seen_messages[$w_text])) {
        $all_notifications[] = ['message' => $w_text, 'type' => 'warning'];
        $seen_messages[$w_text] = true;
    }
}
if (!empty($info)) {
    $i_text = trim($info);
    if (!empty($i_text) && !isset($seen_messages[$i_text])) {
        $all_notifications[] = ['message' => $i_text, 'type' => 'info'];
        $seen_messages[$i_text] = true;
    }
}

// SPA AJAX Response Flusher
$is_spa_request = !empty($_SERVER['HTTP_X_SPA_REQUEST']) || (isset($_GET['spa']) && $_GET['spa'] === '1');
if ($is_spa_request) {
    $spa_content = ob_get_clean();
    echo '<section class="content-area">';
    echo $spa_content;

    // NOTE: the notification script and $extra_js (e.g. cc_agent.php's
    // agent_ui.js) used to be printed AFTER this </section> (i.e. outside
    // .content-area). spa_router.js takes only the innerHTML of
    // doc.querySelector('.content-area') from the SPA response and writes it
    // into the current content area — everything outside was silently dropped
    // (the notification never showed, and agent_ui.js never loaded when going
    // to cc_agent.php via SPA). Printed BEFORE the section closes,
    // executePageScripts() finds and runs them like normal page scripts.
    if (!empty($all_notifications)) {
        echo '<script>';
        foreach ($all_notifications as $item) {
            echo 'if (typeof showFooterToast === "function") showFooterToast('
                . json_encode($item['message'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ', '
                . json_encode($item['type'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');';
        }
        echo '</script>';
    }

    if (isset($extra_js)) echo $extra_js;

    echo '</section>';
    exit;
}
?>

        </section>
    </main>

    <?php if (!empty($_has_right_side) && isset($_render_slot_widgets)): ?>
    <aside class="sidebar sidebar-right <?php echo !empty($is_collapsed_cookie) ? 'collapsed' : ''; ?>" id="<?php echo empty($_has_left_side) ? 'app-sidebar' : 'app-sidebar-right'; ?>">
        <?php if (!empty($_ui_slots['right-top'])): ?><div class="sidebar-slot slot-right-top"><?php $_render_slot_widgets('right-top', 'vertical'); ?></div><?php endif; ?>
        <?php if (!empty($_ui_slots['right-mid'])): ?><div class="sidebar-slot slot-right-mid"><?php $_render_slot_widgets('right-mid', 'vertical'); ?></div><?php endif; ?>
        <?php if (!empty($_ui_slots['right-bottom'])): ?><div class="sidebar-slot slot-right-bottom"><?php $_render_slot_widgets('right-bottom', 'vertical'); ?></div><?php endif; ?>
    </aside>
    <?php endif; ?>
</div>

<!-- Sticky Fixed Bottom Notification & Status Footer Bar -->
<?php if (!empty($_has_footer_top) && isset($_render_slot_widgets)): ?>
<div class="portal-nav-strip portal-nav-strip-bottom slot-footer-top">
    <?php $_render_slot_widgets('footer-top', 'horizontal'); ?>
</div>
<?php endif; ?>
<?php if (!empty($_has_footer_row) && isset($_render_slot_widgets)): ?>
<footer class="app-footer-bar<?php echo !empty($_has_footer_bottom) ? ' has-footer-bottom' : ''; ?>" id="app-footer-bar">
    <div class="footer-left-group footer-slot slot-footer-1"><?php $_render_slot_widgets('footer-1', 'horizontal'); ?></div>
    <div class="footer-center-group footer-slot slot-footer-2"><?php $_render_slot_widgets('footer-2', 'horizontal'); ?></div>
    <div class="footer-right-group footer-slot slot-footer-3"><?php $_render_slot_widgets('footer-3', 'horizontal'); ?></div>
</footer>
<?php endif; ?>
<?php if (!empty($_has_footer_bottom) && isset($_render_slot_widgets)): ?>
<div class="portal-footer-bottom slot-footer-bottom">
    <?php $_render_slot_widgets('footer-bottom', 'horizontal'); ?>
</div>
<?php endif; ?>

<!-- Centered Floating Toast Notification Pill Container (direct child of body so footer stacking context never traps it behind modals) -->
<div class="footer-toast-container" id="footer-toast-container"></div>

<?php
$_licAcceptedAt = function_exists('getSystemSetting') ? (string)getSystemSetting('license_accepted_at', '') : '';
$_licAcceptedBy = function_exists('getSystemSetting') ? (string)getSystemSetting('license_accepted_by', '') : '';
$_licNeedsPrompt = ($_licAcceptedAt === '' && !empty($user) && (function_exists('userHasRole') ? userHasRole('admin') : (($user['role'] ?? '') === 'admin')));
?>
<div id="aipbxLicenseModal" class="modal" style="display:<?php echo $_licNeedsPrompt ? 'flex' : 'none'; ?>; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.72); align-items:center; justify-content:center; padding:16px;">
    <div class="card" style="max-width:620px; width:100%; max-height:90vh; overflow-y:auto; margin:0; padding:24px; border-radius:12px; box-shadow:0 20px 50px rgba(0,0,0,0.35);">
        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:14px;">
            <h3 style="margin:0; font-size:18px; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-balance-scale" style="color:var(--primary);"></i>
                <?php echo htmlspecialchars(t('license.modal_title', 'Open Source License & Telecom Disclaimer')); ?>
            </h3>
            <?php if (!$_licNeedsPrompt): ?>
            <button type="button" onclick="closeAipbxLicenseModal()" class="btn btn-xs btn-secondary" style="border:none; background:transparent; font-size:16px; cursor:pointer;" data-tip="<?php echo h(t('common.close', 'Close')); ?>" aria-label="<?php echo h(t('common.close', 'Close')); ?>">✕</button>
            <?php endif; ?>
        </div>

        <p class="u-fs-13 u-muted" style="margin:0 0 12px 0; line-height:1.55;">
            <?php echo htmlspecialchars(t('license.intro', 'AiPBX is free and open-source software released under the MIT License and provided "AS IS" without warranty of any kind. By operating this PBX system, you acknowledge and agree to the following terms:')); ?>
        </p>

        <ul class="u-fs-13" style="margin:0 0 16px 0; padding-left:20px; line-height:1.6;">
            <li style="margin-bottom:8px;"><?php echo htmlspecialchars(t('license.item_oss', 'No Warranty (MIT License): The authors and contributors shall not be liable for any direct, indirect, or consequential damages arising from the use of this software.')); ?></li>
            <li style="margin-bottom:8px;"><?php echo htmlspecialchars(t('license.item_emergency', 'Emergency Calls (112 / 911 / 999): AiPBX is not a certified emergency call service. Power, internet, or SIP trunk outages may prevent emergency calls. Always maintain an independent emergency line.')); ?></li>
            <li style="margin-bottom:8px;"><?php echo htmlspecialchars(t('license.item_fraud', 'Telecom Billing & Toll Fraud: Securing server access, enforcing strong SIP/admin credentials, and restricting outbound routes are your sole responsibility. The authors are not liable for carrier charges or toll fraud.')); ?></li>
            <li style="margin-bottom:4px;"><?php echo htmlspecialchars(t('license.item_privacy', 'Privacy & Recording Compliance (GDPR / KVKK): Enabling call recording, fax archiving, or AI transcription requires complying with applicable caller-consent and data protection laws in your jurisdiction.')); ?></li>
        </ul>

        <?php if ($_licAcceptedAt !== ''): ?>
        <div class="alert alert-info u-fs-12" style="margin-bottom:14px; padding:8px 12px;">
            <i class="fas fa-check-circle"></i>
            <?php echo htmlspecialchars(t('license.accepted_info', 'Accepted on')) . ': ' . htmlspecialchars($_licAcceptedAt . ($_licAcceptedBy !== '' ? ' — ' . $_licAcceptedBy : '')); ?>
        </div>
        <?php endif; ?>

        <?php if ($_licNeedsPrompt): ?>
        <div style="padding:12px; border:1px solid var(--border-color); border-radius:8px; margin-bottom:16px;">
            <label style="display:flex; align-items:flex-start; gap:10px; cursor:pointer; font-size:13px; font-weight:600; margin:0;">
                <input type="checkbox" id="aipbxLicenseAgreeChk" onchange="this.form && (this.form.querySelector('button').disabled = !this.checked); var b = this.closest('.card').querySelector('[data-license-accept]'); if (b) b.disabled = !this.checked;" style="margin-top:3px;">
                <span><?php echo htmlspecialchars(t('license.checkbox_label', 'I have read, understood, and accept the MIT License and Telecommunications Responsibility Disclaimer.')); ?></span>
            </label>
        </div>
        <div style="display:flex; justify-content:flex-end; gap:8px;">
            <button type="button" data-license-accept="1" class="btn btn-primary" disabled onclick="submitAipbxLicenseAccept(this)">
                <i class="fas fa-check"></i> <?php echo htmlspecialchars(t('license.accept_btn', 'Accept & Continue')); ?>
            </button>
        </div>
        <?php else: ?>
        <div style="display:flex; justify-content:flex-end; gap:8px;">
            <button type="button" class="btn btn-secondary" onclick="closeAipbxLicenseModal()">
                <?php echo htmlspecialchars(t('license.close_btn', 'Close')); ?>
            </button>
        </div>
        <?php endif; ?>
    </div>
</div>
<script>
function openAipbxLicenseModal() {
    var m = document.getElementById('aipbxLicenseModal');
    if (m) m.style.display = 'flex';
}
function closeAipbxLicenseModal() {
    var m = document.getElementById('aipbxLicenseModal');
    if (m) m.style.display = 'none';
}
function submitAipbxLicenseAccept(btn) {
    if (btn) btn.disabled = true;
    var fd = new FormData();
    fd.append('csrf_token', <?php echo jsValue(function_exists('getCSRFToken') ? getCSRFToken() : ($_SESSION['csrf_token'] ?? '')); ?>);
    fetch('/accept-license', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (res && res.success) {
                closeAipbxLicenseModal();
            } else if (btn) {
                btn.disabled = false;
            }
        })
        .catch(function() { if (btn) btn.disabled = false; });
}
</script>

<!-- 100% Offline Local JavaScript Modules -->
<script src="<?php echo asset('/assets/js/theme.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/nav.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/sidebar_search.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/modal.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/qr_login.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/footer_notify.js'); ?>"></script>
<?php $chatUser = $user ?? getCurrentUser(); if (!empty($chatUser['extension']) && (hasModulePermission('chat', 'access') || hasModulePermission('chat', 'view'))): ?><script src="<?php echo asset('/assets/js/chat_global.js'); ?>"></script><?php endif; ?>
<?php if (userHasRole('admin')): ?><script src="<?php echo asset('/assets/js/notices.js'); ?>"></script><?php endif; ?>
<script src="<?php echo asset('/assets/js/datatable_enhancer.js'); ?>"></script>
<script src="<?php echo asset('/assets/js/plugin-settings-tabs.js'); ?>"></script>

<?php if (!empty($all_notifications)): ?>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const notifications = <?php echo json_encode($all_notifications, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        notifications.forEach(function(item, index) {
            setTimeout(function() {
                if (window.notify) {
                    window.notify.show(item.message, item.type);
                } else if (typeof showFooterToast === 'function') {
                    showFooterToast(item.message, item.type);
                }
            }, index * 400);
        });
    });
</script>
<?php endif; ?>

<?php if (isset($extra_js)): echo $extra_js; endif; ?>
</body>
</html>
