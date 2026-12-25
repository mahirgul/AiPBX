<?php
/**
 * Top half of the shared layout of the application pages (head + sidebar + topbar).
 * Included ONLY by BaseController::renderPage(); the session and module
 * permission checks happen there — this template makes no security decision.
 *
 * Expected variables (set by renderPage): $page_title
 */
$db = getDB();
require_once dirname(__DIR__, 2) . '/src/ui_helpers.php';

$user = getCurrentUser();
$role = userHasRole('admin') ? 'admin' : ($_SESSION['user_role'] ?? 'user');
$theme = portalTheme($_SESSION['theme'] ?? null);
require_once dirname(__DIR__, 2) . '/src/services/ui/LayoutThemeService.php';
$_ui_theme_id = LayoutThemeService::activeThemeId();
$_ui_icon_style = LayoutThemeService::activeIconStyle();
$_ui_menu_display = LayoutThemeService::activeMenuDisplay();
$_ui_slots = LayoutThemeService::resolvedSlots();
$_has_header_top = !empty($_ui_slots['header-top']);
$_has_header_row = !empty($_ui_slots['header-1']) || !empty($_ui_slots['header-2']) || !empty($_ui_slots['header-3']);
$_has_header_bottom = !empty($_ui_slots['header-bottom']);
$_has_left_side = !empty($_ui_slots['left-top']) || !empty($_ui_slots['left-mid']) || !empty($_ui_slots['left-bottom']);
$_has_right_side = !empty($_ui_slots['right-top']) || !empty($_ui_slots['right-mid']) || !empty($_ui_slots['right-bottom']);
$_has_footer_top = !empty($_ui_slots['footer-top']);
$_has_footer_row = !empty($_ui_slots['footer-1']) || !empty($_ui_slots['footer-2']) || !empty($_ui_slots['footer-3']);
$_has_footer_bottom = !empty($_ui_slots['footer-bottom']);
$_has_any_sidebar = $_has_left_side || $_has_right_side;
$active_page = basename($_SERVER['PHP_SELF']);
$request_uri = $_SERVER['REQUEST_URI'] ?? '';

// Sidebar groups, their visibility and open state: templates/sidebar_menu.php.

// Fetch Dynamic Branding Settings
$site_title = getSystemSetting('site_title', 'AiPBX');
$brand_title = getSystemSetting('brand_title', 'AiPBX');
$brand_sub = getSystemSetting('brand_sub', 'PBX & Call Center');
$site_logo_type = getSystemSetting('site_logo_type', 'image');
$site_logo_icon = getSystemSetting('site_logo_icon', 'fa-network-wired');
$site_logo_image = getSystemSetting('site_logo_image', BRAND_DEFAULT_LOGO_URL);
$site_logo_image_dark = getSystemSetting('site_logo_image_dark', '');
$site_logo_wide = $site_logo_type === 'image' && !empty($site_logo_image) && getSystemSetting('site_logo_style', 'square') === 'wide';
$site_favicon_url = getSystemSetting('site_favicon_url', '');

// SPA Single-Page App AJAX Buffer Interceptor
$is_spa_request = !empty($_SERVER['HTTP_X_SPA_REQUEST']) || (isset($_GET['spa']) && $_GET['spa'] === '1');
if ($is_spa_request) {
    // The SPA response never prints the sidebar (only .content-area) — so the
    // "Apply" badge in the sidebar was never refreshed on normal SPA
    // navigations/form submissions (2026-08-31, user finding: after pressing
    // Apply the badge kept the old count until the page was reloaded). The
    // current pending-change count travels here as a data attribute;
    // spa_router.js reads it after every SPA navigation/form submission and
    // updates the sidebar badge with JS — sidebar.php itself does not run on
    // this request, so the needed function is required here separately (the
    // same defensive pattern as in sidebar.php).
    require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
    $pending_sync_count_for_spa = hasModulePermission('pending_sync', 'view') ? getPendingSyncCount() : 0;
    ob_start();
    // A plugin was switched on/off: the sidebar's plugin pages changed, and
    // spa_router.js fetches the new sidebar (it is not in this response).
    $menu_changed_for_spa = class_exists('PluginManager', false) && PluginManager::$menuChanged;
    echo '<div id="spa-page-data" data-title="' . htmlspecialchars(($page_title ?? '') . ' - ' . $site_title) . '" data-page="' . htmlspecialchars($active_page) . '" data-pending-sync-count="' . (int)$pending_sync_count_for_spa . '"'
        . ($menu_changed_for_spa ? ' data-menu-changed="1"' : '')
        . (pendingSyncAutoApplyNow() ? ' data-auto-apply="1"' : '')
        . ' data-user-ext="' . htmlspecialchars(currentUserExtension()) . '"></div>';
    return;
}
$is_read_only_viewer = (array_diff(userRoles(), ['read_only_admin']) === []);
$user_ext_str = (string) ($user['extension'] ?? '');
$is_cc_agent = !$is_read_only_viewer
    && (userHasRole('cc_agent') || ($user_ext_str !== '' && userExtensionInActiveQueue($user_ext_str)));
$can_use_ami_phone = !$is_read_only_viewer
    && (hasNonReadOnlyModulePermission('my_phone', 'edit')
        || canOperateOwnCallCenterAgent($user_ext_str)
        || hasNonReadOnlyModulePermission('queue_monitor', 'access')
        || hasNonReadOnlyModulePermission('queue_monitor', 'edit'));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(getUserLanguage()); ?>" data-theme="<?php echo htmlspecialchars($theme); ?>" data-theme-source="user" data-theme-locked="<?php echo portalThemeLocked() ? '1' : '0'; ?>" data-ui-theme="<?php echo htmlspecialchars($_ui_theme_id); ?>" data-icon-style="<?php echo htmlspecialchars($_ui_icon_style); ?>" data-menu-display="<?php echo htmlspecialchars($_ui_menu_display); ?>">
<head>
<?php echo jsI18nScript(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(getCSRFToken()); ?>">
    <title><?php echo isset($page_title) ? htmlspecialchars($page_title) . ' - ' : ''; ?><?php echo htmlspecialchars($site_title); ?></title>
    <link rel="shortcut icon" href="<?php echo !empty($site_favicon_url) ? htmlspecialchars($site_favicon_url) : '/favicon.ico'; ?>">

    <!-- PWA: installable app support -->
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="<?php echo htmlspecialchars(getSystemSetting('brand_color_primary', '#0284c7')); ?>">
    <link rel="apple-touch-icon" href="/assets/images/apple-touch-icon.png">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="AI PBX">

    <!-- 100% Offline Local Assets & WebRTC Engine -->
    <script>
        (function() {
            // A closed menu is remembered for this browser session only (assets/js/nav.js).
            var collapsed = sessionStorage.getItem('sidebar_collapsed');
            document.cookie = "sidebar_collapsed=" + (collapsed === 'true' ? 'true' : 'false') + "; path=/; SameSite=Lax";
            var savedFont = localStorage.getItem('font_size_pref') || 'normal';
            document.documentElement.setAttribute('data-font-size', savedFont);
        })();
        window.CSRF_TOKEN = "<?php echo getCSRFToken(); ?>";
        window.PENDING_AUTO_APPLY = <?php require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php'; echo pendingSyncAutoApplyNow() ? 'true' : 'false'; ?>;
        window.CURRENT_USER_EXT = "<?php echo htmlspecialchars($user['extension'] ?? ''); ?>";
        window.IS_CC_AGENT = <?php echo $is_cc_agent ? 'true' : 'false'; ?>;
        window.CAN_VIEW_CC_AGENT = <?php echo hasModulePermission('cc_agent', 'view') ? 'true' : 'false'; ?>;
        window.CAN_USE_AMI_CALL_CONTROL = <?php echo $can_use_ami_phone ? 'true' : 'false'; ?>;
        // The WebSocket path comes from sys_settings (no static value in code)
        window.PORTAL_WS_PATH = "<?php echo htmlspecialchars(getSystemSetting('pjsip_ws_path', '/ws')); ?>";
        // The SIP password is not embedded in the page source; it is fetched from /api/sip_credentials.php when needed
        window.ALLOWED_PHONE_MODE = "<?php echo htmlspecialchars($user['allowed_phone_mode'] ?? 'both'); ?>";
        window.USER_PHONE_MODES = <?php echo json_encode(parsePhoneModes($user['allowed_phone_mode'] ?? 'both')); ?>;
        window.SYSTEM_EXTENSIONS = <?php echo json_encode($db->query("SELECT extension, full_name FROM sys_users WHERE extension IS NOT NULL AND extension != '' ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        // Softphone ring/ringback tone — if none is chosen in the admin panel, header_phone.js uses its own default
        <?php $ring_in = getSystemSetting('webrtc_ring_incoming', ''); $ring_out = getSystemSetting('webrtc_ring_outgoing', ''); ?>
        window.WEBRTC_RING_INCOMING_URL = "<?php echo $ring_in !== '' ? '/api/sound_play.php?file=' . urlencode($ring_in) : ''; ?>";
        window.WEBRTC_RING_OUTGOING_URL = "<?php echo $ring_out !== '' ? '/api/sound_play.php?file=' . urlencode($ring_out) : ''; ?>";
        // Video calls: on for the PBX (Admin -> Asterisk -> Video) and allowed for this user (phone modes).
        window.VIDEO_CALLS = <?php echo json_encode([
            'enabled' => getSystemSetting('video_calls_enabled', '0') === '1' && in_array('video', parsePhoneModes($user['allowed_phone_mode'] ?? 'both'), true),
            'resolution' => getSystemSetting('video_max_resolution', '1280x720'),
            'fps' => (int) getSystemSetting('video_max_framerate', '24'),
        ]); ?>;
        // Per-user WebRTC auto-answer preference (My Phone -> Call Settings, #205).
        window.AUTO_ANSWER = <?php echo json_encode([
            'mode' => (string) ($user['auto_answer_mode'] ?? 'off'),
            'allowed' => (string) ($user['auto_answer_allowed'] ?? ''),
        ]); ?>;
        window.LANG_APPLYING = <?php echo json_encode(t('topbar.applying'), JSON_UNESCAPED_UNICODE); ?>;
        window.AIPBX_DATETIME_FORMAT = <?php echo json_encode(dateTimeFormatJsConfig(), JSON_UNESCAPED_UNICODE); ?>;
        if ("serviceWorker" in navigator && window.isSecureContext) {
            var isSelfSignedHost = location.protocol === 'https:' && (location.hostname === 'localhost' || location.hostname === '127.0.0.1' || /^\d+\.\d+\.\d+\.\d+$/.test(location.hostname));
            if (!isSelfSignedHost) {
                window.addEventListener("load", function () {
                    navigator.serviceWorker.register("/sw.js").catch(function () {});
                });
            }
        }
    </script>
    <link rel="stylesheet" href="<?php echo asset('/assets/css/variables.css'); ?>">
    <?php renderBrandColorOverrideCSS(); ?>
    <link rel="stylesheet" href="<?php echo asset('/assets/css/layout.css'); ?>">
    <?php echo uiStylesheets(); ?>
    <link rel="stylesheet" href="<?php echo asset('/assets/css/fontawesome.min.css'); ?>">
    <link rel="stylesheet" href="<?php echo asset('/assets/css/style.css'); ?>">
    <link rel="stylesheet" href="<?php echo asset('/assets/css/themes_slots.css'); ?>">
    <?php echo LayoutThemeService::renderThemeTokensCss(); ?>
    <audio id="globalRemoteAudio" autoplay></audio>
    <script src="<?php echo asset('/assets/js/jssip.min.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/ui_helper.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/webrtc_ice.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/header_phone_sip.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/header_phone_call.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/header_phone.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/header_phone_transfer.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/header_phone_devices.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/header_phone_video.js'); ?>"></script>
    <script src="<?php echo asset('/assets/js/spa_router.js'); ?>"></script>
</head>
<body>
<?php
$is_collapsed_cookie = isset($_COOKIE['sidebar_collapsed']) && $_COOKIE['sidebar_collapsed'] === 'true';
$_render_widget = static function (string $widgetId, string $orientation) use ($db, $user, $role, $theme, $active_page, $request_uri, $site_title, $brand_title, $brand_sub, $site_logo_type, $site_logo_icon, $site_logo_image, $site_logo_image_dark, $site_logo_wide, $site_favicon_url, $is_cc_agent, $is_collapsed_cookie): void {
    $_slot_orientation = $orientation;
    $file = dirname(__DIR__) . '/widgets/' . $widgetId . '.php';
    if (is_file($file)) {
        require $file;
    }
};
$_render_slot_widgets = static function (string $slotName, string $orientation, array $skipWidgets = []) use (&$_ui_slots, $_render_widget): void {
    foreach ($_ui_slots[$slotName] ?? [] as $widgetId) {
        if (in_array($widgetId, $skipWidgets, true)) {
            continue;
        }
        $_render_widget($widgetId, $orientation);
    }
};
$_container_classes = 'app-container'
    . (!$_has_any_sidebar ? ' no-sidebar' : '')
    . ($_has_right_side ? ' has-right-sidebar' : '')
    . ($_has_footer_top ? ' has-bottom-nav-strip' : '')
    . ($_has_header_top ? ' has-header-top' : '');
?>
<?php if ($_has_header_top): ?>
<div class="portal-header-top" id="portal-header-top">
    <?php $_render_slot_widgets('header-top', 'horizontal'); ?>
</div>
<?php endif; ?>
<?php if ($_has_header_row): ?>
<header class="top-bar slot-top-bar">
    <div class="top-bar-left top-bar-slot slot-header-1"><?php $_render_slot_widgets('header-1', 'horizontal'); ?></div>
    <div class="top-bar-center top-bar-slot slot-header-2"><?php $_render_slot_widgets('header-2', 'horizontal'); ?></div>
    <div class="top-bar-right top-bar-slot slot-header-3"><?php $_render_slot_widgets('header-3', 'horizontal'); ?></div>
</header>
<?php endif; ?>
<?php if ($_has_header_bottom): ?>
<div class="portal-nav-strip portal-nav-strip-top slot-header-bottom">
    <?php $_render_slot_widgets('header-bottom', 'horizontal'); ?>
</div>
<?php endif; ?>
<div class="<?php echo $_container_classes; ?>">
    <?php if ($_has_left_side): ?>
    <aside class="sidebar <?php echo $is_collapsed_cookie ? 'collapsed' : ''; ?>" id="app-sidebar">
        <?php if (!empty($_ui_slots['left-top'])): ?><div class="sidebar-slot slot-left-top"><?php $_render_slot_widgets('left-top', 'vertical'); ?></div><?php endif; ?>
        <?php if (!empty($_ui_slots['left-mid'])): ?><div class="sidebar-slot slot-left-mid"><?php $_render_slot_widgets('left-mid', 'vertical'); ?></div><?php endif; ?>
        <?php if (!empty($_ui_slots['left-bottom'])): ?><div class="sidebar-slot slot-left-bottom"><?php $_render_slot_widgets('left-bottom', 'vertical'); ?></div><?php endif; ?>
    </aside>
    <?php endif; ?>

    <!-- Mobile Overlay Backdrop -->
    <div class="mobile-sidebar-overlay" id="mobile-sidebar-overlay" onclick="closeMobileSidebar()"></div>

    <!-- Main Content Area -->
    <main class="main-wrapper">
        <?php if ($_has_any_sidebar): ?>
        <button type="button" class="sidebar-edge-toggle<?php echo (!$_has_left_side && $_has_right_side) ? ' is-right' : ''; ?>" id="header-sidebar-toggle" onclick="toggleSidebar(event)" data-tip="<?php echo htmlspecialchars(t('sidebar.toggle_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('sidebar.toggle_tooltip'), ENT_QUOTES); ?>">
            <i class="fas <?php echo $is_collapsed_cookie ? 'fa-chevron-right' : 'fa-chevron-left'; ?>" id="header-sidebar-toggle-icon" aria-hidden="true"></i>
        </button>
        <?php endif; ?>
        <?php require_once dirname(__DIR__) . '/softphone_drawer.php'; ?>
        <?php require_once dirname(__DIR__) . '/phone_settings_modal.php'; ?>
        <?php require_once dirname(__DIR__) . '/phone_target_modal.php'; ?>
        <?php require_once dirname(__DIR__) . '/qr_login_modal.php'; ?>

        <section class="content-area">
