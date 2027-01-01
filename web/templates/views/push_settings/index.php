<?php
$has_service_account = !empty($settings['push_fcm_service_account']);
$has_apns_key = !empty($settings['push_apns_key']);
$push_enabled = (string)($settings['push_enabled'] ?? '0') === '1';
$android_provider = (string)($settings['push_provider'] ?? 'none');
$apns_mode = (string)($settings['push_apns_mode'] ?? 'none');
$privacy_mode = (string)($settings['push_privacy_mode'] ?? '0') === '1';
$using_relay = ($android_provider === 'relay' || $apns_mode === 'relay');
$show_relay_optin = (!$push_enabled || ($android_provider === 'none' && $apns_mode === 'none'))
    && hasModulePermission('push_settings', 'edit');
?>

<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/push_settings.css'); ?>">

<!-- Push Settings Single-Line Fixed Tabs -->
<div class="card tabbed-page">
    <?php echo uiPageHeader('fa-bell', t('push_settings.title'), 'pushHelpBox'); ?>
    <?php echo uiHelpBoxOpen('pushHelpBox', t('push.help_title')); ?>
        <p><?php echo t('push.help_intro'); ?></p>
        <ul class="u-m-8-0-12-20 u-lh-1-6">
            <li><?php echo t('push.help_layer0'); ?></li>
            <li><?php echo t('push.help_layer1'); ?></li>
        </ul>
        <p class="u-mb-0"><?php echo t('push.help_no_fcm'); ?></p>
    <?php echo uiHelpBoxClose(); ?>
<div class="settings-tabs">
    <button type="button" class="settings-tab-btn active" data-tab="config" onclick="switchSettingsTab('config', this)">
        <i class="fas fa-sliders-h"></i> <?php echo t('push_settings.tab_config'); ?>
    </button>
    <?php if (hasModulePermission('push_settings', 'edit')): ?>
    <button type="button" class="settings-tab-btn" data-tab="test" onclick="switchSettingsTab('test', this)">
        <i class="fas fa-paper-plane"></i> <?php echo t('push_settings.tab_test'); ?>
    </button>
    <?php endif; ?>
</div>

<!-- TAB 1: configuration -->
<div id="tab_config" class="settings-tab-pane active">
<?php if ($show_relay_optin): ?>
<div class="ui-surface-box push-relay-optin-card u-p-20 u-mb-20">
    <form method="POST" autocomplete="off" class="push-relay-optin-form">
        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
        <input type="hidden" name="enable_official_relay" value="1">
        <div class="push-relay-optin-row u-flex-between u-wrap u-gap-12">
            <div class="u-d-flex u-fd-column u-gap-8">
                <h4 class="u-m-0 u-primary u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-cloud"></i>
                    <span><?php echo t('push.relay_optin_title'); ?></span>
                    <?php echo uiHint(t('push.relay_optin_hint')); ?>
                </h4>
                <label class="push-optin-check u-d-flex u-ai-center u-gap-8 u-fs-13">
                    <input type="checkbox" name="optin_privacy_mode" value="1" <?php echo $privacy_mode ? 'checked' : ''; ?>>
                    <span><?php echo t('push.relay_optin_privacy_check'); ?></span>
                    <?php echo uiHint(t('push.privacy_mode_hint')); ?>
                </label>
            </div>
            <button type="submit" name="enable_official_relay" class="btn btn-primary">
                <i class="fas fa-bolt"></i> <?php echo t('push.relay_optin_btn'); ?>
            </button>
        </div>
    </form>
</div>
<?php endif; ?>
<div class="card">
    <form method="POST" autocomplete="off" class="push-settings-form">
        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
        <input type="hidden" name="save_push_settings" value="1">

        <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-20 u-mb-20 push-top-grid">
            <div class="form-group">
                <label class="form-label u-fw-600"><?php echo t('push.push_layer'); ?></label>
                <select name="push_enabled" class="form-control" id="pushEnabledSelect" onchange="togglePushFields()">
                    <option value="1" <?php echo $push_enabled ? 'selected' : ''; ?>><?php echo t('push.push_on'); ?></option>
                    <option value="0" <?php echo !$push_enabled ? 'selected' : ''; ?>><?php echo t('push.push_off'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('push.push_off_hint'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label u-fw-600">
                    <?php echo t('push.privacy_mode'); ?>
                    <?php echo uiHint(t('push.privacy_mode_hint')); ?>
                </label>
                <select name="push_privacy_mode" class="form-control" id="pushPrivacyModeSelect">
                    <option value="0" <?php echo !$privacy_mode ? 'selected' : ''; ?>><?php echo t('push.privacy_full'); ?></option>
                    <option value="1" <?php echo $privacy_mode ? 'selected' : ''; ?>><?php echo t('push.privacy_minimal'); ?></option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label u-fw-600"><?php echo t('push.wake_wait'); ?></label>
                <input type="number" name="push_wait_seconds" class="form-control" min="3" max="30" value="<?php echo htmlspecialchars($settings['push_wait_seconds'] ?? '15'); ?>">
                <small class="u-hint"><?php echo t('push.wake_wait_hint'); ?></small>
            </div>
        </div>

        <div class="ui-surface-box u-p-20 u-mb-20">
            <h4 class="u-mt-0 u-mb-16 u-primary u-d-flex u-ai-center u-gap-8">
                <i class="fab fa-android"></i> <?php echo t('push.provider'); ?>
            </h4>
            <div class="form-group u-mb-0">
                <select name="push_provider" class="form-control" id="pushProviderSelect" onchange="togglePushFields()">
                    <option value="relay" <?php echo ($android_provider === 'relay') ? 'selected' : ''; ?>><?php echo t('push.provider_relay'); ?></option>
                    <option value="fcm" <?php echo ($android_provider === 'fcm') ? 'selected' : ''; ?>>Google Firebase Cloud Messaging (FCM HTTP v1)</option>
                    <option value="none" <?php echo ($android_provider === 'none') ? 'selected' : ''; ?>><?php echo t('push.provider_none'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('push.provider_hint'); ?></small>
            </div>

            <div id="fcmConfigSection" class="u-mt-16"
                data-text-sa-loaded="<?php echo htmlspecialchars(t('push.json_sa_loaded')); ?>"
                data-text-gs-loaded="<?php echo htmlspecialchars(t('push.json_gs_loaded')); ?>"
                data-text-gs-pkg-warn="<?php echo htmlspecialchars(t('push.json_gs_pkg_warn')); ?>"
                data-text-json-invalid="<?php echo htmlspecialchars(t('push.json_invalid')); ?>"
                style="<?php echo ($android_provider === 'fcm') ? '' : 'display: none;'; ?>">
                <div class="u-flex-between u-wrap u-gap-12 u-mb-16">
                    <h4 class="u-m-0 u-primary u-d-flex u-ai-center u-gap-8">
                        <i class="fab fa-google"></i> <?php echo t('push.fcm_title'); ?>
                    </h4>
                    <?php if (hasModulePermission('push_settings', 'edit')): ?>
                        <div class="u-d-flex u-ai-center u-gap-8">
                            <button type="button" class="btn btn-secondary btn-sm" id="btnLoadFcmJson">
                                <i class="fas fa-upload"></i> <?php echo htmlspecialchars(t('push.load_sa_json')); ?>
                            </button>
                            <input type="file" id="fcmJsonFile" accept=".json,application/json" multiple hidden>
                        </div>
                    <?php endif; ?>
                </div>
                <div id="fcmJsonImportNotice" class="u-mb-16" hidden></div>

                <div class="form-group u-mb-16">
                    <label class="form-label"><?php echo t('push.fcm_project'); ?> <span class="u-danger">*</span></label>
                    <input type="text" name="push_fcm_project_id" class="form-control" value="<?php echo htmlspecialchars($settings['push_fcm_project_id'] ?? ''); ?>" placeholder="<?php echo t('push.fcm_project_ph'); ?>">
                    <small class="u-hint"><?php echo t('push.fcm_project_hint'); ?></small>
                </div>

                <div class="form-group u-mb-16">
                    <div class="u-flex-between u-wrap u-gap-8 u-mb-4">
                        <label class="form-label u-m-0" for="pushFcmSaTextarea"><?php echo t('push.sa_json'); ?> <span class="u-danger">*</span></label>
                        <div class="u-d-flex u-ai-center u-gap-8">
                            <?php if ($has_service_account): ?>
                                <span class="badge u-bg-28a745 u-c-fff u-fs-11 u-p-4-8 u-r-4">
                                    <i class="fas fa-check-circle"></i> <?php echo t('push.sa_set'); ?>
                                </span>
                            <?php else: ?>
                                <span class="badge u-bg-ffc107 u-c-212529 u-fs-11 u-p-4-8 u-r-4">
                                    <i class="fas fa-exclamation-circle"></i> <?php echo t('push.sa_not_set'); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <textarea id="pushFcmSaTextarea" name="push_fcm_service_account" class="form-control u-mono u-fs-12" rows="5" placeholder="<?php echo htmlspecialchars($has_service_account ? t('push.sa_ph_set') : t('push.sa_ph_new')); ?>"></textarea>
                    <small class="u-hint"><?php echo t('push.sa_hidden'); ?></small>
                </div>

                <div class="ui-divider-dashed">
                    <h5 class="u-m-0 u-mb-8 u-fs-13 u-muted u-uppercase u-letter-spacing-0-5">
                        <i class="fas fa-mobile-alt"></i> <?php echo t('push.client_params'); ?>
                    </h5>
                    <p class="u-fs-12 u-muted u-mb-12">
                        <?php echo t('push.client_params_desc'); ?>
                    </p>
                    <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16">
                        <div class="form-group">
                            <label class="form-label u-fs-12"><?php echo t('push.app_id'); ?></label>
                            <input type="text" name="push_fcm_app_id" class="form-control" value="<?php echo htmlspecialchars($settings['push_fcm_app_id'] ?? ''); ?>" placeholder="1:123456789:android:abcdef">
                        </div>
                        <div class="form-group">
                            <label class="form-label u-fs-12"><?php echo t('push.api_key'); ?></label>
                            <input type="text" name="push_fcm_api_key" class="form-control" value="<?php echo htmlspecialchars($settings['push_fcm_api_key'] ?? ''); ?>" placeholder="AIzaSy...">
                        </div>
                        <div class="form-group">
                            <label class="form-label u-fs-12"><?php echo t('push.sender_id'); ?></label>
                            <input type="text" name="push_fcm_sender_id" class="form-control" value="<?php echo htmlspecialchars($settings['push_fcm_sender_id'] ?? ''); ?>" placeholder="<?php echo t('push.sender_id_ph'); ?>">
                        </div>
                    </div>
                    <?php if (($settings['push_enabled'] ?? '0') === '1' && $android_provider === 'fcm' && (empty($settings['push_fcm_app_id']) || empty($settings['push_fcm_api_key']))): ?>
                        <div id="fcmClientMissingWarn" class="alert alert-warning u-mt-12 u-mb-0">
                            <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars(t('push.client_params_missing_warn')); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="ui-surface-box u-p-20 u-mb-20">
            <h4 class="u-mt-0 u-mb-16 u-primary u-d-flex u-ai-center u-gap-8">
                <i class="fab fa-apple"></i> <?php echo t('push.apns_title'); ?>
            </h4>

            <div class="form-group u-mb-16">
                <label class="form-label u-fw-600"><?php echo t('push.apns_enabled'); ?></label>
                <select name="push_apns_mode" class="form-control" id="pushApnsModeSelect" onchange="togglePushFields()">
                    <option value="relay" <?php echo ($apns_mode === 'relay') ? 'selected' : ''; ?>><?php echo t('push.apns_mode_relay'); ?></option>
                    <option value="direct" <?php echo ($apns_mode === 'direct') ? 'selected' : ''; ?>><?php echo t('push.apns_mode_direct'); ?></option>
                    <option value="none" <?php echo ($apns_mode === 'none') ? 'selected' : ''; ?>><?php echo t('push.apns_off'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('push.apns_hint'); ?></small>
            </div>

            <div id="apnsConfigSection" style="<?php echo ($apns_mode === 'direct') ? '' : 'display: none;'; ?>">
                <div class="u-d-grid u-gtc-1fr-1fr u-gap-16 u-mb-16">
                    <div class="form-group">
                        <label class="form-label"><?php echo t('push.apns_key_id'); ?> <span class="u-danger">*</span></label>
                        <input type="text" name="push_apns_key_id" class="form-control" maxlength="10" value="<?php echo htmlspecialchars($settings['push_apns_key_id'] ?? ''); ?>" placeholder="ABC123DEFG">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('push.apns_team_id'); ?> <span class="u-danger">*</span></label>
                        <input type="text" name="push_apns_team_id" class="form-control" maxlength="10" value="<?php echo htmlspecialchars($settings['push_apns_team_id'] ?? ''); ?>" placeholder="DEF123GHIJ">
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('push.apns_bundle_id'); ?></label>
                        <input type="text" name="push_apns_bundle_id" class="form-control" value="<?php echo htmlspecialchars($settings['push_apns_bundle_id'] ?? 'mhrgl.AiPBX.bid'); ?>" placeholder="mhrgl.AiPBX.bid">
                        <small class="u-hint"><?php echo t('push.apns_bundle_hint'); ?></small>
                    </div>
                    <div class="form-group">
                        <label class="form-label"><?php echo t('push.apns_environment'); ?></label>
                        <select name="push_apns_environment" class="form-control">
                            <option value="production" <?php echo (($settings['push_apns_environment'] ?? 'production') !== 'sandbox') ? 'selected' : ''; ?>><?php echo t('push.apns_env_production'); ?></option>
                            <option value="sandbox" <?php echo (($settings['push_apns_environment'] ?? '') === 'sandbox') ? 'selected' : ''; ?>><?php echo t('push.apns_env_sandbox'); ?></option>
                        </select>
                    </div>
                </div>

                <div class="form-group u-mb-0">
                    <label class="form-label u-flex-between">
                        <span><?php echo t('push.apns_key'); ?> <span class="u-danger">*</span></span>
                        <?php if ($has_apns_key): ?>
                            <span class="badge u-bg-28a745 u-c-fff u-fs-11 u-p-4-8 u-r-4">
                                <i class="fas fa-check-circle"></i> <?php echo t('push.apns_key_set'); ?>
                            </span>
                        <?php else: ?>
                            <span class="badge u-bg-ffc107 u-c-212529 u-fs-11 u-p-4-8 u-r-4">
                                <i class="fas fa-exclamation-circle"></i> <?php echo t('push.sa_not_set'); ?>
                            </span>
                        <?php endif; ?>
                    </label>
                    <textarea name="push_apns_key" class="form-control u-mono u-fs-12" rows="4" placeholder="<?php echo htmlspecialchars($has_apns_key ? t('push.apns_key_ph_set') : t('push.apns_key_ph_new')); ?>"></textarea>
                    <small class="u-hint"><?php echo t('push.apns_key_hint'); ?></small>
                </div>
            </div>
        </div>

        <div id="relayConfigSection" class="ui-surface-box u-p-20 u-mb-20" style="<?php echo $using_relay ? '' : 'display: none;'; ?>">
            <div class="u-flex-between u-wrap u-gap-8 u-mb-12">
                <h4 class="u-m-0 u-primary u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-cloud"></i> <?php echo t('push.relay_title'); ?>
                </h4>
                <span class="badge u-bg-28a745 u-c-fff u-fs-11 u-p-4-8 u-r-4">
                    <i class="fas fa-shield-alt"></i> <?php echo t('push.relay_active_badge'); ?>
                </span>
            </div>
            <div class="form-group u-mb-0">
                <label class="form-label"><?php echo t('push.relay_url'); ?></label>
                <input type="url" name="push_relay_url" class="form-control" value="<?php echo htmlspecialchars($settings['push_relay_url'] ?? 'https://push.aipbx.bid'); ?>" placeholder="https://push.aipbx.bid">
                <small class="u-hint"><?php echo t('push.relay_url_hint'); ?></small>
            </div>
        </div>

        <div class="card u-mb-20">
            <h3 class="u-m-0-0-16 u-fs-16"><i class="fas fa-bell u-primary"></i> <?php echo t('push.web_title'); ?></h3>
            <div class="form-grid">
                <div class="form-group">
                    <label><?php echo t('push.web_enabled'); ?></label>
                    <select name="push_web_enabled" class="form-control">
                        <option value="0" <?php echo ($settings['push_web_enabled'] ?? '0') !== '1' ? 'selected' : ''; ?>><?php echo t('push.apns_off'); ?></option>
                        <option value="1" <?php echo ($settings['push_web_enabled'] ?? '0') === '1' ? 'selected' : ''; ?>><?php echo t('push.apns_on'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('push.web_enabled_hint'); ?></small>
                </div>
                <div class="form-group">
                    <label>
                        <?php echo t('push.web_subject'); ?>
                        <?php if (!empty($settings['push_web_vapid_public'])): ?>
                            <span class="badge u-bg-28a745 u-c-fff u-fs-11 u-p-4-8 u-r-4">
                                <i class="fas fa-check-circle"></i> <?php echo t('push.web_vapid_ready'); ?>
                            </span>
                        <?php endif; ?>
                    </label>
                    <input type="text" name="push_web_vapid_subject" class="form-control" value="<?php echo htmlspecialchars($settings['push_web_vapid_subject'] ?? 'mailto:admin@aipbx.local'); ?>" placeholder="mailto:admin@example.com">
                    <small class="u-hint"><?php echo t('push.web_vapid_auto'); ?></small>
                </div>
            </div>
        </div>

        <?php if (hasModulePermission('push_settings', 'edit')): ?>
        <div class="push-save-actions u-d-flex u-jc-flex-end u-gap-12">
            <button type="submit" name="save_push_settings" class="btn btn-primary">
                <i class="fas fa-save"></i> <?php echo t('common.save'); ?>
            </button>
        </div>
        <?php endif; ?>
    </form>
</div>
</div>

<?php if (hasModulePermission('push_settings', 'edit')): ?>
<!-- TAB 2: Test Bildirimi -->
<div id="tab_test" class="settings-tab-pane" style="display: none;">
<div class="card">
    <div class="push-test-body">
        <p class="u-mt-0 u-muted u-fs-13">
            <?php echo t('push.test_desc'); ?>
        </p>

        <div class="u-d-grid u-gtc-2fr-1fr u-gap-16 u-ai-flex-end">
            <div class="form-group u-mb-0">
                <label class="form-label u-fw-600"><?php echo t('push.test_target'); ?></label>
                <select id="testTargetSelect" class="form-control">
                    <option value=""><?php echo t('push.choose_device'); ?></option>
                    <?php if (empty($devices)): ?>
                        <option value="" disabled><?php echo t('push.no_devices'); ?></option>
                    <?php else: ?>
                        <?php foreach ($devices as $d): ?>
                            <option value="<?php echo htmlspecialchars($d['extension']); ?>">
                                <?php echo t('my_phone.lbl_extension'); ?>: <?php echo htmlspecialchars($d['extension']); ?>
                                <?php if (!empty($d['full_name'])) echo ' (' . htmlspecialchars($d['full_name']) . ')'; ?>
                                - <?php echo htmlspecialchars($d['device_name'] ?: (($d['platform'] ?? '') === 'ios' ? 'iPhone' : 'Android')); ?>
                                [v<?php echo htmlspecialchars($d['app_version'] ?: '1.0'); ?>]
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <button type="button" id="btnTestPush" class="btn btn-success u-w-100" onclick="sendTestPush()">
                    <i class="fas fa-paper-plane"></i> <?php echo t('push.send_test'); ?>
                </button>
            </div>
        </div>

        <div class="u-mt-16" id="testResultBox" style="display: none;"></div>
    </div>
</div>
</div>
<?php endif; ?>
</div>

<script src="<?php echo asset('/assets/js/push_settings.js'); ?>"></script>
