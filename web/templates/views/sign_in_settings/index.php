<?php
$allowedTabs = ['captcha', 'alerts', 'sso'];
$requestedTab = (string) ($_POST['active_tab'] ?? $_GET['tab'] ?? '');
if ($requestedTab === '') {
    if (isset($_POST['save_login_alert'])) {
        $requestedTab = 'alerts';
    } elseif (isset($_POST['save_sso_only'])) {
        $requestedTab = 'sso';
    } else {
        $requestedTab = 'captcha';
    }
}
$activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'captcha';
$csrf = getCSRFToken();
?>
<div class="card tabbed-page" id="signInSettingsCard">
    <?php echo uiPageHeader('fa-right-to-bracket', t('sign_in_settings.title'), 'signInSettingsHelpBox'); ?>

    <?php echo uiHelpBoxOpen('signInSettingsHelpBox', t('sign_in_settings.title')); ?>
        <p class="u-m-0"><?php echo t('sign_in_settings.desc'); ?></p>
    <?php echo uiHelpBoxClose(); ?>

    <?php echo uiTabs([
        'captcha' => ['label' => t('brand_settings.captcha_title'), 'icon' => 'fa-shield-alt'],
        'alerts'  => ['label' => t('login_alert.title'), 'icon' => 'fa-bell'],
        'sso'     => ['label' => t('sso_only.title'), 'icon' => 'fa-id-badge'],
    ], $activeTab); ?>

    <div data-tab-pane="captcha"<?php echo $activeTab !== 'captcha' ? ' hidden' : ''; ?>>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="save_login_captcha" value="1">
            <input type="hidden" name="active_tab" value="captcha">
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.captcha_provider'); ?> <?php echo uiHint(t('brand_settings.captcha_help')); ?></label>
                <select name="login_captcha_provider" class="form-control">
                    <option value="math" <?php echo $captcha_provider !== 'turnstile' ? 'selected' : ''; ?>><?php echo t('brand_settings.captcha_math'); ?></option>
                    <option value="turnstile" <?php echo $captcha_provider === 'turnstile' ? 'selected' : ''; ?>>Cloudflare Turnstile</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.turnstile_site_key'); ?></label>
                <input type="text" name="login_turnstile_site_key" class="form-control" maxlength="100" value="<?php echo htmlspecialchars($captcha_site_key, ENT_QUOTES); ?>">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.turnstile_secret'); ?></label>
                <input type="password" name="login_turnstile_secret" class="form-control" maxlength="200" autocomplete="new-password" placeholder="<?php echo $captcha_secret_set ? t('brand_settings.turnstile_secret_keep') : ''; ?>">
            </div>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button></div>
        </form>
    </div>

    <div data-tab-pane="alerts"<?php echo $activeTab !== 'alerts' ? ' hidden' : ''; ?>>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="save_login_alert" value="1">
            <input type="hidden" name="active_tab" value="alerts">
            <label class="u-d-flex u-ai-center u-gap-6 u-mb-12 u-fs-13">
                <input type="checkbox" name="login_new_ip_alert" value="1" <?php echo $login_alert_on ? 'checked' : ''; ?>>
                <span><?php echo t('login_alert.enable'); ?></span>
                <?php echo uiHint(t('login_alert.help')); ?>
            </label>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button></div>
        </form>
    </div>

    <div data-tab-pane="sso"<?php echo $activeTab !== 'sso' ? ' hidden' : ''; ?>>
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="save_sso_only" value="1">
            <input type="hidden" name="active_tab" value="sso">
            <div class="form-group">
                <label class="form-label"><?php echo t('sso_only.field_provider'); ?> <?php echo uiHint(t('sso_only.help')); ?></label>
                <select name="auth_sso_provider" class="form-control">
                    <option value="saml" <?php echo $sso_only_provider === 'saml' ? 'selected' : ''; ?> <?php echo $sso_saml_enabled ? '' : 'disabled'; ?>>SAML</option>
                    <option value="oidc" <?php echo $sso_only_provider === 'oidc' ? 'selected' : ''; ?> <?php echo $sso_oidc_enabled ? '' : 'disabled'; ?>>OpenID Connect</option>
                </select>
            </div>
            <label class="u-d-flex u-ai-center u-gap-6 u-mb-12 u-fs-13">
                <input type="checkbox" name="auth_sso_only" value="1" <?php echo $sso_only_on ? 'checked' : ''; ?>>
                <span><?php echo t('sso_only.field_on'); ?></span>
            </label>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button></div>
        </form>
    </div>
</div>
<script>
(function () {
    const card = document.getElementById('signInSettingsCard');
    if (!card) return;
    card.addEventListener('tabchange', function (e) {
        const key = String(e.detail || 'captcha');
        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            window.history.replaceState({ url: url.pathname + url.search }, '', url.pathname + url.search);
        }
    });
})();
</script>
