<?php
/**
 * Widget: user_menu — User avatar + profile dropdown (opens upward in footer, downward in header).
 */
if (!isset($user) && function_exists('getCurrentUser')) {
    $user = getCurrentUser();
}
if (!empty($user)):
?>
<div class="user-profile-wrapper">
    <div class="user-badge" onclick="toggleUserProfileDropdown(event)" title="<?php echo t('sidebar.user_menu_tooltip'); ?>">
        <?php echo LayoutThemeService::renderUserAvatarHtml($user); ?>
        <div class="user-badge-text">
            <span class="user-badge-name"><?php echo htmlspecialchars($user['full_name']); ?></span>
            <span class="user-badge-role">
                <?php echo htmlspecialchars(localizeRole(['role' => $user['role'], 'role_name' => $user['role_display_name'] ?? $user['role']])['role_name']); ?>
            </span>
        </div>
        <i class="fas fa-chevron-up user-badge-arrow" id="user-dropdown-arrow"></i>
    </div>

    <div class="user-profile-dropdown" id="userProfileDropdown">
        <div style="display: flex; align-items: center; gap: 4px; padding: 6px 8px;">
            <?php if (!portalThemeLocked()): ?>
            <button type="button" class="btn btn-xs" id="theme-toggle-btn" style="flex: 1; border-radius: 6px; padding: 6px; border: none; cursor: pointer; background: transparent;" title="<?php echo t('sidebar.theme_toggle_tooltip'); ?>">
                <i class="fas fa-moon" id="theme-icon"></i>
            </button>
            <div style="width: 1px; height: 18px; background: var(--border-color);"></div>
            <?php endif; ?>
            <button type="button" onclick="setFontSizePref('small')" id="btn-font-small" class="btn btn-xs" style="flex: 1; border-radius: 6px; padding: 6px; font-size: 10px; font-weight: 700; border: none; cursor: pointer;" title="<?php echo t('sidebar.font_small_tooltip'); ?>">
                A
            </button>
            <button type="button" onclick="setFontSizePref('normal')" id="btn-font-normal" class="btn btn-xs" style="flex: 1; border-radius: 6px; padding: 6px; font-size: 13px; font-weight: 700; border: none; cursor: pointer;" title="<?php echo t('sidebar.font_normal_tooltip'); ?>">
                A
            </button>
            <button type="button" onclick="setFontSizePref('large')" id="btn-font-large" class="btn btn-xs" style="flex: 1; border-radius: 6px; padding: 6px; font-size: 16px; font-weight: 700; border: none; cursor: pointer;" title="<?php echo t('sidebar.font_large_tooltip'); ?>">
                A
            </button>
            <div style="width: 1px; height: 18px; background: var(--border-color);"></div>
            <form action="/set-language" method="get" data-no-spa="true" class="user-lang-form" title="<?php echo t('sidebar.language_tooltip'); ?>">
                <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($_SERVER['REQUEST_URI'] ?? '/'); ?>">
                <select name="lang" onchange="if(this.form.elements['redirect']){this.form.elements['redirect'].value=window.location.pathname+window.location.search;}this.form.submit();" aria-label="<?php echo t('sidebar.language_tooltip'); ?>">
                    <?php foreach (UI_LANGUAGES as $code => $label): ?>
                        <option value="<?php echo htmlspecialchars($code); ?>"<?php echo $code === getUserLanguage() ? ' selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <div style="width: 1px; height: 18px; background: var(--border-color);"></div>
            <a href="/security" class="btn btn-xs" style="flex: 1; border-radius: 6px; padding: 6px; border: none; cursor: pointer; background: transparent; color: var(--primary); text-align: center; text-decoration: none;" title="<?php echo t('sidebar.security_settings'); ?>">
                <i class="fas fa-shield-alt"></i>
            </a>
            <div style="width: 1px; height: 18px; background: var(--border-color);"></div>
            <form method="POST" action="/logout" data-no-spa="true" data-logout-form="1" style="flex: 1; display: flex; margin: 0;">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(getCSRFToken(), ENT_QUOTES); ?>">
                <input type="hidden" name="web_push_endpoint" value="">
                <button type="submit" class="btn btn-xs" style="flex: 1; border-radius: 6px; padding: 6px; border: none; cursor: pointer; background: transparent; color: var(--danger); text-align: center;" data-tip="<?php echo htmlspecialchars(t('sidebar.logout_tooltip'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('sidebar.logout_tooltip'), ENT_QUOTES); ?>">
                    <i class="fas fa-sign-out-alt"></i>
                </button>
            </form>
        </div>
        <?php if (LayoutThemeService::activeAvatarMode() === 'gravatar'): ?>
        <div style="border-top: 1px solid var(--border-color); padding: 6px 10px; font-size: 11px; display: flex; align-items: center; justify-content: space-between; gap: 8px;">
            <span class="u-muted"><i class="fas fa-camera" style="margin-right:4px;"></i>Avatar (Gravatar)</span>
            <a href="https://gravatar.com" target="_blank" rel="noopener noreferrer" style="color: var(--primary); text-decoration: none; font-weight: 600; white-space: nowrap;">
                Gravatar.com <i class="fas fa-external-link-alt" style="font-size: 10px;"></i>
            </a>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
