<?php
$has_service_account = !empty($settings['push_fcm_service_account']);
$has_apns_key = !empty($settings['push_apns_key']);
$apns_on = ($settings['push_apns_enabled'] ?? '0') === '1';
?>

<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/push_settings.css'); ?>">

<!-- Push Settings Single-Line Fixed Tabs -->
<div class="card tabbed-page">
    <?php echo uiPageHeader('fa-bell', t('push_settings.title')); ?>
<div class="settings-tabs u-mb-20">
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
<div class="card">
    <div class="card-header">
        <div class="card-title">
            <i class="fas fa-bell u-primary"></i> <?php echo t('push.title'); ?>
        </div>
        <?php echo uiHelpButton('pushHelpBox'); ?>
    </div>

        <?php echo uiHelpBoxOpen('pushHelpBox', t('push.help_title')); ?>
        <p><?php echo t('push.help_intro'); ?></p>
        <ul class="u-m-8-0-12-20 u-lh-1-6">
            <li><?php echo t('push.help_layer0'); ?></li>
            <li><?php echo t('push.help_layer1'); ?></li>
        </ul>
        <p class="u-mb-0"><?php echo t('push.help_no_fcm'); ?></p>
<?php echo uiHelpBoxClose(); ?>

    <form method="POST" autocomplete="off" class="push-settings-form">
        <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
        <input type="hidden" name="save_push_settings" value="1">

        <div class="u-d-grid u-gtc-1fr-1fr u-gap-20 u-mb-20">
            <div class="form-group">
                <label class="form-label u-fw-600"><?php echo t('push.push_layer'); ?></label>
                <select name="push_enabled" class="form-control" id="pushEnabledSelect" onchange="togglePushFields()">
                    <option value="1" <?php echo ($settings['push_enabled'] === '1') ? 'selected' : ''; ?>><?php echo t('push.push_on'); ?></option>
                    <option value="0" <?php echo ($settings['push_enabled'] === '0') ? 'selected' : ''; ?>><?php echo t('push.push_off'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('push.push_off_hint'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label u-fw-600"><?php echo t('push.provider'); ?></label>
                <select name="push_provider" class="form-control" id="pushProviderSelect" onchange="togglePushFields()">
                    <option value="none" <?php echo ($settings['push_provider'] === 'none') ? 'selected' : ''; ?>><?php echo t('push.provider_none'); ?></option>
                    <option value="fcm" <?php echo ($settings['push_provider'] === 'fcm') ? 'selected' : ''; ?>>Google Firebase Cloud Messaging (FCM HTTP v1)</option>
                </select>
                <small class="u-hint"><?php echo t('push.provider_hint'); ?></small>
            </div>
        </div>

        <div id="fcmConfigSection"
            data-text-sa-loaded="<?php echo htmlspecialchars(t('push.json_sa_loaded')); ?>"
            data-text-gs-loaded="<?php echo htmlspecialchars(t('push.json_gs_loaded')); ?>"
            data-text-gs-pkg-warn="<?php echo htmlspecialchars(t('push.json_gs_pkg_warn')); ?>"
            data-text-json-invalid="<?php echo htmlspecialchars(t('push.json_invalid')); ?>"
            style="<?php echo ($settings['push_provider'] === 'fcm') ? '' : 'display: none;'; ?> background: var(--bg-surface-secondary, rgba(0,0,0,0.02)); padding: 20px; border-radius: 8px; margin-bottom: 20px; border: 1px solid var(--border-color, #e0e0e0);">
            <h4 class="u-mt-0 u-mb-16 u-primary u-d-flex u-ai-center u-gap-8">
                <i class="fab fa-google"></i> <?php echo t('push.fcm_title'); ?>
            </h4>

            <div class="u-d-grid u-gtc-1fr-1fr u-gap-16 u-mb-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('push.fcm_project'); ?> <span class="u-danger">*</span></label>
                    <input type="text" name="push_fcm_project_id" class="form-control" value="<?php echo htmlspecialchars($settings['push_fcm_project_id'] ?? ''); ?>" placeholder="<?php echo t('push.fcm_project_ph'); ?>">
                    <small class="u-hint"><?php echo t('push.fcm_project_hint'); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('push.wake_wait'); ?></label>
                    <input type="number" name="push_wait_seconds" class="form-control" min="3" max="30" value="<?php echo htmlspecialchars($settings['push_wait_seconds'] ?? '8'); ?>">
                    <small class="u-hint"><?php echo t('push.wake_wait_hint'); ?></small>
                </div>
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
                        <?php if (hasModulePermission('push_settings', 'edit')): ?>
                            <button type="button" class="btn btn-secondary btn-sm" id="btnLoadFcmSaJson">
                                <i class="fas fa-upload"></i> <?php echo htmlspecialchars(t('push.load_sa_json')); ?>
                            </button>
                            <input type="file" id="fcmSaJsonFile" accept=".json,application/json" hidden>
                        <?php endif; ?>
                    </div>
                </div>
                <textarea id="pushFcmSaTextarea" name="push_fcm_service_account" class="form-control u-mono u-fs-12" rows="5" placeholder="<?php echo htmlspecialchars($has_service_account ? t('push.sa_ph_set') : t('push.sa_ph_new')); ?>"></textarea>
                <small class="u-hint"><?php echo t('push.sa_hidden'); ?></small>
            </div>

            <div style="margin-top: 20px; border-top: 1px dashed var(--border-color, #ccc); padding-top: 16px;">
                <div class="u-flex-between u-wrap u-gap-8 u-mb-8">
                    <h5 class="u-m-0 u-fs-13 u-muted u-uppercase u-letter-spacing-0-5">
                        <i class="fas fa-mobile-alt"></i> <?php echo t('push.client_params'); ?>
                    </h5>
                    <?php if (hasModulePermission('push_settings', 'edit')): ?>
                        <button type="button" class="btn btn-secondary btn-sm" id="btnLoadGoogleServicesJson">
                            <i class="fas fa-file-import"></i> <?php echo htmlspecialchars(t('push.load_google_services')); ?>
                        </button>
                        <input type="file" id="fcmGoogleServicesFile" accept=".json,application/json" hidden>
                    <?php endif; ?>
                </div>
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
                <?php if (($settings['push_enabled'] ?? '0') === '1' && ($settings['push_provider'] ?? 'none') === 'fcm' && (empty($settings['push_fcm_app_id']) || empty($settings['push_fcm_api_key']))): ?>
                    <div id="fcmClientMissingWarn" class="alert alert-warning u-mt-12 u-mb-0">
                        <i class="fas fa-exclamation-triangle"></i> <?php echo htmlspecialchars(t('push.client_params_missing_warn')); ?>
                    </div>
                <?php endif; ?>
                <div id="fcmJsonImportNotice" class="u-mt-12" hidden></div>
            </div>
        </div>

        <div style="background: var(--bg-surface-secondary, rgba(0,0,0,0.02)); padding: 20px; border-radius: 8px; margin-bottom: 20px; border: 1px solid var(--border-color, #e0e0e0);">
            <h4 class="u-mt-0 u-mb-16 u-primary u-d-flex u-ai-center u-gap-8">
                <i class="fab fa-apple"></i> <?php echo t('push.apns_title'); ?>
            </h4>

            <div class="form-group u-mb-16">
                <label class="form-label u-fw-600"><?php echo t('push.apns_enabled'); ?></label>
                <select name="push_apns_enabled" class="form-control" id="pushApnsEnabledSelect" onchange="togglePushFields()">
                    <option value="0" <?php echo $apns_on ? '' : 'selected'; ?>><?php echo t('push.apns_off'); ?></option>
                    <option value="1" <?php echo $apns_on ? 'selected' : ''; ?>><?php echo t('push.apns_on'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('push.apns_hint'); ?></small>
            </div>

            <div id="apnsConfigSection" style="<?php echo $apns_on ? '' : 'display: none;'; ?>">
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
                        <input type="text" name="push_apns_bundle_id" class="form-control" value="<?php echo htmlspecialchars($settings['push_apns_bundle_id'] ?? 'com.mhrgl.AiPBX'); ?>" placeholder="com.mhrgl.AiPBX">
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
    <div class="card-header">
        <div class="card-title">
            <i class="fas fa-paper-plane" style="color: var(--success, #28a745);"></i> <?php echo t('push.send_test'); ?>
        </div>
    </div>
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
</div>
<?php endif; ?>

<script src="<?php echo asset('/assets/js/push_settings.js'); ?>"></script>
