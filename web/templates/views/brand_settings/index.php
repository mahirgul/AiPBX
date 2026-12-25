<form method="POST" autocomplete="off" enctype="multipart/form-data" data-no-spa="true">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="save_brand_settings" value="1">

    <!-- Brand Settings Single-Line Fixed Tabs -->
    <div class="card tabbed-page">
        <?php echo uiPageHeader('fa-palette', t('brand_settings.title'), 'brandHelpBox'); ?>
        <?php echo uiHelpBoxOpen('brandHelpBox', t('brand_settings.help_title')); ?>
            <?php echo t('brand_settings.help_body'); ?>
            <div class="u-mt-10"><strong><?php echo t('common.help_limits'); ?></strong><ul class="u-m-4-0-0-20"><li><?php echo t('brand_settings.limit_turnstile'); ?></li></ul></div>
        <?php echo uiHelpBoxClose(); ?>
    <div class="settings-tabs">
        <button type="button" class="settings-tab-btn active" data-tab="identity" onclick="switchSettingsTab('identity', this)">
            <i class="fas fa-id-card"></i> <?php echo t('brand_settings.tab_identity'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="logo" onclick="switchSettingsTab('logo', this)">
            <i class="fas fa-image"></i> <?php echo t('brand_settings.tab_logo'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="colors" onclick="switchSettingsTab('colors', this)">
            <i class="fas fa-palette"></i> <?php echo t('brand_settings.tab_colors'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="layout" onclick="switchSettingsTab('layout', this)">
            <i class="fas fa-layer-group"></i> <?php echo htmlspecialchars(t('brand_settings.tab_layout', 'Theme & Layout')); ?>
        </button>
    </div>

    <!-- SECTION 1: identity -->
    <div id="tab_identity" class="settings-tab-pane active">
    <div class="card">
        <div class="u-d-grid u-gtc-1fr-1fr u-gap-24">
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.field_site_title'); ?></label>
                <input type="text" name="site_title" class="form-control" value="<?php echo htmlspecialchars($s['site_title']); ?>" required placeholder="AiPBX">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.field_brand_title'); ?></label>
                <input type="text" name="brand_title" class="form-control" value="<?php echo htmlspecialchars($s['brand_title']); ?>" required placeholder="AiPBX">
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.field_brand_sub'); ?></label>
                <input type="text" name="brand_sub" class="form-control" value="<?php echo htmlspecialchars($s['brand_sub']); ?>" required placeholder="PBX & Call Center">
            </div>
            <div class="form-group">
                <label class="form-label"><i class="fas fa-life-ring"></i> <?php echo t('brand_settings.support_title'); ?></label>
                <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-180-1fr u-gap-12">
                    <input type="text" name="support_name" class="form-control" maxlength="80" value="<?php echo htmlspecialchars($s['support_name'] ?? ''); ?>" placeholder="<?php echo htmlspecialchars(t('brand_settings.support_name_ph')); ?>">
                    <input type="email" name="support_email" class="form-control" value="<?php echo htmlspecialchars($s['support_email'] ?? ''); ?>" placeholder="it@example.com">
                    <input type="text" name="support_phone" class="form-control" maxlength="40" value="<?php echo htmlspecialchars($s['support_phone'] ?? ''); ?>" placeholder="+90 212 000 00 00">
                </div>
                <small class="u-hint"><?php echo t('brand_settings.support_help'); ?></small>
            </div>
        </div>
    </div>
    </div>

    <!-- SECTION 2: logo & favicon -->
    <div id="tab_logo" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="u-d-grid u-gtc-1fr-1fr u-gap-24">
            <div>
                <div class="form-group" id="logo_image_field" style="<?php echo $s['site_logo_type'] !== 'image' ? 'display:none;' : ''; ?>">
                    <label class="form-label"><?php echo t('brand_settings.field_logo_file'); ?></label>
                    <input type="file" name="logo_file" class="form-control" accept=".png,.jpg,.jpeg,.svg,.webp" onchange="previewFileInput(this, 'logo_preview_img')">
                    <small class="u-muted u-fs-11"><?php echo t('brand_settings.logo_file_help'); ?></small>
                    <?php if ($s['site_logo_image']): ?>
                        <label class="u-d-flex u-ai-center u-gap-6 u-mt-8 u-fs-12 u-danger u-pointer">
                            <input type="checkbox" name="remove_logo_image" value="1"> <?php echo t('brand_settings.remove_logo'); ?>
                        </label>
                    <?php endif; ?>
                </div>

                <div class="form-group" id="logo_dark_image_field" style="<?php echo $s['site_logo_type'] !== 'image' ? 'display:none;' : ''; ?>">
                    <label class="form-label"><?php echo t('brand_settings.field_logo_dark_file'); ?></label>
                    <input type="file" name="logo_dark_file" class="form-control" accept=".png,.jpg,.jpeg,.svg,.webp" onchange="previewFileInput(this, 'logo_dark_preview_img')">
                    <small class="u-muted u-fs-11"><?php echo t('brand_settings.logo_dark_file_help'); ?></small>
                    <?php if ($s['site_logo_image_dark']): ?>
                        <label class="u-d-flex u-ai-center u-gap-6 u-mt-8 u-fs-12 u-danger u-pointer">
                            <input type="checkbox" name="remove_logo_image_dark" value="1"> <?php echo t('brand_settings.remove_logo_dark'); ?>
                        </label>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label class="form-label"><?php echo t('brand_settings.field_favicon_file'); ?></label>
                    <input type="file" name="favicon_file" class="form-control" accept=".ico,.png" onchange="previewFileInput(this, 'favicon_preview_img')">
                    <small class="u-muted u-fs-11"><?php echo t('brand_settings.favicon_file_help'); ?></small>
                    <?php if ($s['site_favicon_url']): ?>
                        <label class="u-d-flex u-ai-center u-gap-6 u-mt-8 u-fs-12 u-danger u-pointer">
                            <input type="checkbox" name="remove_favicon" value="1"> <?php echo t('brand_settings.remove_favicon'); ?>
                        </label>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <label class="form-label"><?php echo t('brand_settings.preview'); ?></label>
                <div class="u-d-flex u-ai-center u-gap-20 u-bg-bg-input u-bd-1-solid-border-color u-r-12 u-p-20">
                    <div>
                        <div class="u-w-64 u-h-64 u-r-12 u-bg-brand-icon-bg u-bd-1-solid-brand-icon-border u-box-shadow-brand-icon-shadow u-ai-center u-jc-center u-of-hidden u-p-4 u-box-sizing-border-box" style="display: flex;" id="brand_logo_preview_box" data-logo-src="<?php echo htmlspecialchars($logo_preview_url, ENT_QUOTES); ?>">
                            <?php if ($s['site_logo_type'] === 'image' && $logo_preview_url): ?>
                                <img class="u-maxw-100pc u-maxh-100pc u-object-fit-contain" id="logo_preview_img" src="<?php echo htmlspecialchars($logo_preview_url); ?>" alt="Logo">
                            <?php else: ?>
                                <i id="logo_preview_icon" class="fas <?php echo htmlspecialchars($s['site_logo_icon']); ?> u-fs-28 u-primary"></i>
                            <?php endif; ?>
                        </div>
                        <div class="u-fs-11 u-muted u-text-center u-mt-6"><?php echo t('brand_settings.logo_label'); ?></div>
                    </div>
                    <div>
                        <div class="u-w-64 u-h-64 u-r-12 u-bg-1e293b u-bd-1-solid-border-color u-d-flex u-ai-center u-jc-center u-of-hidden u-p-4 u-box-sizing-border-box" id="brand_logo_dark_preview_box" data-logo-src="<?php echo htmlspecialchars($logo_dark_preview_url, ENT_QUOTES); ?>" data-custom-dark="<?php echo !empty($has_custom_dark_logo) ? '1' : '0'; ?>">
                            <?php if ($s['site_logo_type'] === 'image' && $logo_dark_preview_url): ?>
                                <img class="u-maxw-100pc u-maxh-100pc u-object-fit-contain" id="logo_dark_preview_img" src="<?php echo htmlspecialchars($logo_dark_preview_url); ?>" alt="Logo">
                            <?php else: ?>
                                <i id="logo_dark_preview_icon" class="fas <?php echo htmlspecialchars($s['site_logo_icon']); ?> u-fs-28 u-primary"></i>
                            <?php endif; ?>
                        </div>
                        <div class="u-fs-11 u-muted u-text-center u-mt-6"><?php echo t('brand_settings.logo_dark_label'); ?></div>
                    </div>
                    <div>
                        <div class="u-w-48 u-h-48 u-r-8 u-bg-bg-sidebar u-bd-1-solid-border-color u-d-flex u-ai-center u-jc-center u-of-hidden u-p-4 u-box-sizing-border-box">
                            <img class="u-maxw-100pc u-maxh-100pc u-object-fit-contain" id="favicon_preview_img" src="<?php echo htmlspecialchars($favicon_preview_url); ?>" alt="Favicon">
                        </div>
                        <div class="u-fs-11 u-muted u-text-center u-mt-6"><?php echo t('brand_settings.favicon_label'); ?></div>
                    </div>
                    <div class="u-flex-1">
                        <div class="u-fs-13 u-fw-700 u-text-main" id="brand_title_preview"><?php echo htmlspecialchars($s['brand_title']); ?></div>
                        <div class="u-muted u-fs-11" id="brand_sub_preview"><?php echo htmlspecialchars($s['brand_sub']); ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="u-d-grid u-gtc-1fr-1fr u-gap-24 u-mt-20">
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.field_logo_type'); ?></label>
                <select name="site_logo_type" id="logo_type_select" class="form-control" onchange="toggleLogoTypeFields()">
                    <option value="icon" <?php echo $s['site_logo_type'] === 'icon' ? 'selected' : ''; ?>><?php echo t('brand_settings.logo_type_icon'); ?></option>
                    <option value="image" <?php echo $s['site_logo_type'] === 'image' ? 'selected' : ''; ?>><?php echo t('brand_settings.logo_type_image'); ?></option>
                </select>
            </div>

            <div class="form-group" id="logo_icon_field" style="<?php echo $s['site_logo_type'] === 'image' ? 'display:none;' : ''; ?>">
                <label class="form-label"><?php echo t('brand_settings.field_logo_icon'); ?> <?php echo uiHint(t('brand_settings.logo_icon_help')); ?><a href="https://fontawesome.com/search?o=r&m=free" target="_blank" rel="noopener noreferrer" class="ui-hint-icon" data-tip="<?php echo htmlspecialchars(t('brand_settings.icon_library_link'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.icon_library_link'), ENT_QUOTES); ?>"><i class="fas fa-external-link-alt" aria-hidden="true"></i></a></label>
                <input type="text" name="site_logo_icon" id="logo_icon_input" class="form-control" value="<?php echo htmlspecialchars($s['site_logo_icon']); ?>" placeholder="fa-network-wired" oninput="updateBrandPreview()">
            </div>

            <div class="form-group" id="logo_style_field" style="<?php echo $s['site_logo_type'] !== 'image' ? 'display:none;' : ''; ?>">
                <label class="form-label"><?php echo t('brand_settings.logo_style'); ?></label>
                <select name="site_logo_style" class="form-control">
                    <option value="square" <?php echo ($s['site_logo_style'] ?? 'square') !== 'wide' ? 'selected' : ''; ?>><?php echo t('brand_settings.logo_style_square'); ?></option>
                    <option value="wide" <?php echo ($s['site_logo_style'] ?? '') === 'wide' ? 'selected' : ''; ?>><?php echo t('brand_settings.logo_style_wide'); ?></option>
                </select>
                <small class="u-muted u-fs-11"><?php echo t('brand_settings.logo_style_help'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><i class="fas fa-moon"></i> <?php echo t('brand_settings.theme_default'); ?></label>
                <select name="theme_default" class="form-control">
                    <option value="light" <?php echo ($s['theme_default'] ?? 'light') !== 'dark' ? 'selected' : ''; ?>><?php echo t('brand_settings.theme_light'); ?></option>
                    <option value="dark" <?php echo ($s['theme_default'] ?? '') === 'dark' ? 'selected' : ''; ?>><?php echo t('brand_settings.theme_dark'); ?></option>
                </select>
                <small class="u-muted u-fs-11"><?php echo t('brand_settings.theme_default_help'); ?></small>
                <label class="u-d-flex u-ai-center u-gap-6 u-mt-10 u-fs-13 u-pointer">
                    <input type="checkbox" name="theme_locked" value="1" <?php echo ($s['theme_locked'] ?? '0') === '1' ? 'checked' : ''; ?>> <?php echo t('brand_settings.theme_locked'); ?>
                </label>
            </div>

            <div class="form-group">
                <label class="form-label" for="sidebar_layout"><i class="fas fa-columns"></i> <?php echo t('brand_settings.sidebar_layout'); ?></label>
                <select name="sidebar_layout" id="sidebar_layout" class="form-control" aria-describedby="sidebar_layout_help">
                    <option value="split" <?php echo $s['sidebar_layout'] !== 'single' ? 'selected' : ''; ?>><?php echo t('brand_settings.sidebar_layout_split'); ?></option>
                    <option value="single" <?php echo $s['sidebar_layout'] === 'single' ? 'selected' : ''; ?>><?php echo t('brand_settings.sidebar_layout_single'); ?></option>
                </select>
                <small id="sidebar_layout_help" class="u-hint u-fs-11"><?php echo t('brand_settings.sidebar_layout_help'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><i class="fas fa-envelope"></i> <?php echo t('brand_settings.mail_logo_title'); ?></label>
                <select name="mail_logo_variant" class="form-control">
                    <option value="light" <?php echo ($s['mail_logo_variant'] ?? 'light') !== 'dark' ? 'selected' : ''; ?>><?php echo t('brand_settings.mail_logo_light'); ?></option>
                    <option value="dark" <?php echo ($s['mail_logo_variant'] ?? '') === 'dark' ? 'selected' : ''; ?>><?php echo t('brand_settings.mail_logo_dark'); ?></option>
                </select>
                <small class="u-muted u-fs-11"><?php echo t('brand_settings.mail_logo_help'); ?></small>
                <label class="u-d-flex u-ai-center u-gap-6 u-mt-10 u-fs-13 u-pointer">
                    <input type="checkbox" name="mail_show_brand_title" value="1" <?php echo ($s['mail_show_brand_title'] ?? '1') !== '0' ? 'checked' : ''; ?>> <?php echo t('brand_settings.mail_show_title'); ?>
                </label>
            </div>
        </div>
    </div>
    </div>

    <!-- SECTION 3: colours -->
    <div id="tab_colors" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="u-d-grid u-gtc-1fr-1fr u-gap-24">
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.field_primary_color'); ?></label>
                <div class="u-d-flex u-ai-center u-gap-10">
                    <input class="u-w-44 u-h-40 u-r-8 u-bd-1-solid-border-color u-pointer u-p-2" type="color" id="primary_color_picker" value="<?php echo htmlspecialchars($s['brand_color_primary'] ?: '#0284c7'); ?>" onchange="syncColorText('primary')">
                    <input type="text" name="brand_color_primary" id="primary_color_text" class="form-control u-flex-1" value="<?php echo htmlspecialchars($s['brand_color_primary']); ?>" placeholder="<?php echo t('brand_settings.color_placeholder'); ?>" oninput="syncColorPicker('primary')" pattern="^#[0-9A-Fa-f]{6}$">
                </div>
                <small class="u-muted u-fs-11"><?php echo t('brand_settings.color_help'); ?></small>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('brand_settings.field_secondary_color'); ?></label>
                <div class="u-d-flex u-ai-center u-gap-10">
                    <input class="u-w-44 u-h-40 u-r-8 u-bd-1-solid-border-color u-pointer u-p-2" type="color" id="secondary_color_picker" value="<?php echo htmlspecialchars($s['brand_color_secondary'] ?: '#2563eb'); ?>" onchange="syncColorText('secondary')">
                    <input type="text" name="brand_color_secondary" id="secondary_color_text" class="form-control u-flex-1" value="<?php echo htmlspecialchars($s['brand_color_secondary']); ?>" placeholder="<?php echo t('brand_settings.color_placeholder'); ?>" oninput="syncColorPicker('secondary')" pattern="^#[0-9A-Fa-f]{6}$">
                </div>
                <small class="u-muted u-fs-11"><?php echo t('brand_settings.color_help'); ?></small>
            </div>
        </div>

        <div class="u-d-flex u-ai-center u-gap-16 u-mt-16 u-p-16 u-bg-bg-input u-r-12">
            <span class="u-fs-12 u-muted u-fw-700"><?php echo t('brand_settings.live_preview'); ?><?php echo uiHint(t('brand_settings.colors_help')); ?></span>
            <button type="button" class="btn" id="preview_btn_primary" style="background: <?php echo htmlspecialchars($s['brand_color_primary'] ?: 'var(--primary)'); ?>; color: #fff;"><?php echo t('brand_settings.primary_button'); ?></button>
            <button type="button" class="btn" id="preview_btn_secondary" style="background: <?php echo htmlspecialchars($s['brand_color_secondary'] ?: 'var(--secondary)'); ?>; color: #fff;"><?php echo t('brand_settings.secondary_button'); ?></button>
            <?php if (hasModulePermission('brand_settings', 'edit')): ?>
                <button type="button" class="btn btn-secondary btn-icon btn-compact-icon u-ml-auto" onclick="resetBrandColors()" data-tip="<?php echo htmlspecialchars(t('brand_settings.reset_colors'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.reset_colors'), ENT_QUOTES); ?>"><i class="fas fa-undo" aria-hidden="true"></i></button>
            <?php endif; ?>
        </div>
    </div>
    </div>

    <?php
    require_once dirname(__DIR__, 3) . '/src/services/ui/LayoutThemeService.php';
    $availableUiThemes = LayoutThemeService::availableThemes();
    $activeUiThemeId = LayoutThemeService::activeThemeId(true);
    $activeIconStylePref = (string) ($s['ui_icon_style'] ?? 'theme');
    $activeMenuDisplayPref = (string) ($s['ui_menu_display'] ?? 'theme');
    $activeAvatarModePref = (string) ($s['ui_avatar_mode'] ?? 'initials');
    $effectiveSlots = LayoutThemeService::resolvedSlots(true);
    $slotGroups = [
        t('brand_settings.slot_group_header', 'Header') => [
            'header-top'    => t('brand_settings.slot_header_top', 'Header Top'),
            'header-1'      => t('brand_settings.slot_header_1', 'Header Left'),
            'header-2'      => t('brand_settings.slot_header_2', 'Header Center'),
            'header-3'      => t('brand_settings.slot_header_3', 'Header Right'),
            'header-bottom' => t('brand_settings.slot_header_bottom', 'Header Bottom'),
        ],
        t('brand_settings.slot_group_left', 'Left Sidebar') => [
            'left-top'    => t('brand_settings.slot_left_top', 'Left Top'),
            'left-mid'    => t('brand_settings.slot_left_mid', 'Left Middle'),
            'left-bottom' => t('brand_settings.slot_left_bottom', 'Left Bottom'),
        ],
        t('brand_settings.slot_group_right', 'Right Sidebar') => [
            'right-top'    => t('brand_settings.slot_right_top', 'Right Top'),
            'right-mid'    => t('brand_settings.slot_right_mid', 'Right Middle'),
            'right-bottom' => t('brand_settings.slot_right_bottom', 'Right Bottom'),
        ],
        t('brand_settings.slot_group_footer', 'Footer') => [
            'footer-top'    => t('brand_settings.slot_footer_top', 'Footer Top'),
            'footer-1'      => t('brand_settings.slot_footer_1', 'Footer Left'),
            'footer-2'      => t('brand_settings.slot_footer_2', 'Footer Center'),
            'footer-3'      => t('brand_settings.slot_footer_3', 'Footer Right'),
            'footer-bottom' => t('brand_settings.slot_footer_bottom', 'Footer Bottom'),
        ],
    ];
    $_diagramLang = in_array(getUserLanguage(), ['tr', 'de'], true) ? getUserLanguage() : 'en';
    $themeSlotPresetsJson = [];
    foreach ($availableUiThemes as $tid => $tdata) {
        $map = [];
        foreach (array_keys(LayoutThemeService::WIDGETS) as $wid) {
            $map[$wid] = LayoutThemeService::findWidgetSlot($tdata['slots'], $wid) ?? 'hidden';
        }
        $themeSlotPresetsJson[$tid] = $map;
    }
    ?>
    <!-- SECTION 4: layout / theme & CMS slots -->
    <div id="tab_layout" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-body">
            <?php if (LayoutThemeService::hasPersonalAppearancePrefs()): ?>
            <div class="alert alert-info u-d-flex u-ai-center u-jc-space-between u-gap-12 u-mb-20 u-wrap">
                <div class="u-d-flex u-ai-center u-gap-8 u-fs-13">
                    <i class="fas fa-user-cog" aria-hidden="true"></i>
                    <span><?php echo htmlspecialchars(t('brand_settings.personal_theme_active_notice', 'Your personal theme setting (My Phone → Appearance) overrides the system theme for your account.')); ?></span>
                </div>
                <button type="submit" form="brandResetOwnAppearanceForm" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" data-tip="<?php echo htmlspecialchars(t('brand_settings.reset_own_appearance', 'Reset my personal theme to system defaults'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.reset_own_appearance', 'Reset my personal theme to system defaults'), ENT_QUOTES); ?>">
                    <i class="fas fa-undo" aria-hidden="true"></i>
                </button>
            </div>
            <?php endif; ?>
            <div class="u-d-grid u-gtc-1fr-1fr u-gap-24">
                <div class="form-group">
                    <label class="form-label" for="ui_theme_select"><i class="fas fa-swatchbook"></i> <?php echo htmlspecialchars(t('brand_settings.layout_theme', 'Portal Theme & Icons')); ?></label>
                    <div class="u-d-flex u-gap-10 u-wrap">
                        <select name="ui_theme" id="ui_theme_select" class="form-control u-flex-1 u-minw-140" onchange="applyThemePresetToSlots(this.value)">
                            <?php foreach ($availableUiThemes as $tid => $tdata): ?>
                                <option value="<?php echo htmlspecialchars($tid); ?>" <?php echo $activeUiThemeId === $tid ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($tdata['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="ui_icon_style" id="ui_icon_style_select" class="form-control u-flex-1 u-minw-140">
                            <option value="theme" <?php echo $activeIconStylePref === 'theme' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_icon_theme', 'Icons: Theme default')); ?></option>
                            <option value="color" <?php echo $activeIconStylePref === 'color' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_icon_color', 'Icons: Multicolor')); ?></option>
                            <option value="monochrome" <?php echo $activeIconStylePref === 'monochrome' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_icon_mono', 'Icons: Monochrome')); ?></option>
                        </select>
                    </div>
                    <small class="u-muted u-fs-11"><?php echo htmlspecialchars(t('brand_settings.layout_theme_help', 'Classic keeps the default AiPBX layout. Minimal is a clean monochrome topbar theme.')); ?></small>
                </div>

                <div class="form-group">
                    <label class="form-label" for="ui_menu_display_select"><i class="fas fa-sliders-h"></i> <?php echo htmlspecialchars(t('brand_settings.layout_style_label', 'Menu Display & Avatar')); ?><?php echo uiHint(t('brand_settings.layout_style_help', "Minimal uses icon-only menus by default. Gravatar loads the photo from each user's email on gravatar.com.")); ?><a href="https://gravatar.com" target="_blank" rel="noopener noreferrer" class="ui-hint-icon" data-tip="Gravatar.com" aria-label="Gravatar.com"><i class="fas fa-external-link-alt" aria-hidden="true"></i></a></label>
                    <div class="u-d-flex u-gap-10 u-wrap">
                        <select name="ui_menu_display" id="ui_menu_display_select" class="form-control u-flex-1 u-minw-160">
                            <option value="theme" <?php echo $activeMenuDisplayPref === 'theme' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_theme', 'Menu: Theme default')); ?></option>
                            <option value="both" <?php echo $activeMenuDisplayPref === 'both' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_both', 'Menu: Icon + Text')); ?></option>
                            <option value="icon_only" <?php echo $activeMenuDisplayPref === 'icon_only' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_icon', 'Menu: Icon only')); ?></option>
                            <option value="text_only" <?php echo $activeMenuDisplayPref === 'text_only' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_menu_text', 'Menu: Text only')); ?></option>
                        </select>
                        <select name="ui_avatar_mode" id="ui_avatar_mode_select" class="form-control u-flex-1 u-minw-140">
                            <option value="initials" <?php echo $activeAvatarModePref === 'initials' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_avatar_initials', 'Avatar: Initials')); ?></option>
                            <option value="gravatar" <?php echo $activeAvatarModePref === 'gravatar' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_avatar_gravatar', 'Avatar: Gravatar')); ?></option>
                            <option value="icon" <?php echo $activeAvatarModePref === 'icon' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.layout_avatar_icon', 'Avatar: Classic icon')); ?></option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="u-mt-20">
                <div class="u-d-flex u-ai-center u-jc-space-between u-mb-10 u-gap-10 u-wrap">
                    <label class="form-label u-m-0"><i class="fas fa-th-large"></i> <?php echo htmlspecialchars(t('brand_settings.layout_slots_title', 'Module Slot Placement')); ?><?php echo uiHint(t('brand_settings.layout_slots_help', 'Place each module in any Header, Left, Right, or Footer slot. The center Content area is always fixed.')); ?></label>
                    <div class="u-d-flex u-ai-center u-gap-8">
                        <button type="button" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" onclick="openSlotDiagramModal()" data-tip="<?php echo htmlspecialchars(t('brand_settings.layout_show_diagram', 'Show Layout Diagram'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.layout_show_diagram', 'Show Layout Diagram'), ENT_QUOTES); ?>">
                            <i class="fas fa-sitemap" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" onclick="applyThemePresetToSlots(document.getElementById('ui_theme_select').value)" data-tip="<?php echo htmlspecialchars(t('brand_settings.layout_reset_theme', 'Use Theme Defaults'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.layout_reset_theme', 'Use Theme Defaults'), ENT_QUOTES); ?>">
                            <i class="fas fa-undo" aria-hidden="true"></i>
                        </button>
                        <a href="/brand-settings?action=export_theme" data-no-spa="true" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" data-tip="<?php echo htmlspecialchars(t('brand_settings.btn_export_theme', 'Export Theme JSON'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.btn_export_theme', 'Export Theme JSON'), ENT_QUOTES); ?>">
                            <i class="fas fa-download" aria-hidden="true"></i>
                        </a>
                        <?php if (hasModulePermission('brand_settings', 'edit')): ?>
                        <button type="button" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" onclick="var f=document.getElementById('themeImportFile'); if(f){f.value=''; f.click();}" data-tip="<?php echo htmlspecialchars(t('brand_settings.btn_import_theme', 'Import Theme JSON'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.btn_import_theme', 'Import Theme JSON'), ENT_QUOTES); ?>">
                            <i class="fas fa-upload" aria-hidden="true"></i>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="u-d-grid u-gtc-1fr-1fr u-gap-12">
                    <?php foreach (LayoutThemeService::WIDGETS as $widgetId => $widgetLabel):
                        $currentSlot = LayoutThemeService::findWidgetSlot($effectiveSlots, $widgetId) ?? 'hidden';
                    ?>
                    <div class="u-d-flex u-ai-center u-jc-space-between u-gap-10 u-p-10 u-bg-bg-input u-bd-1-solid-border-color u-r-8">
                        <span class="u-fs-13 u-fw-600"><?php echo htmlspecialchars($widgetLabel); ?></span>
                        <select name="ui_widget_slot[<?php echo htmlspecialchars($widgetId); ?>]" id="ui_slot_<?php echo htmlspecialchars($widgetId); ?>" class="form-control form-control-sm u-maxw-240">
                            <?php foreach ($slotGroups as $groupName => $groupSlots): ?>
                                <optgroup label="<?php echo htmlspecialchars($groupName); ?>">
                                    <?php foreach ($groupSlots as $slotKey => $slotTitle): ?>
                                        <option value="<?php echo htmlspecialchars($slotKey); ?>" <?php echo $currentSlot === $slotKey ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($slotTitle); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                            <?php if ($widgetId !== 'nav_menu'): ?>
                                <option value="hidden" <?php echo $currentSlot === 'hidden' ? 'selected' : ''; ?>><?php echo htmlspecialchars(t('brand_settings.slot_hidden', 'Hidden')); ?></option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    </div>

    <div id="slotDiagramModal" class="modal-overlay" style="display: none;" onclick="if(event.target===this) closeSlotDiagramModal();">
        <div class="modal-card u-maxw-960">
            <div class="modal-header">
                <h3 class="u-m-0 u-fs-16 u-d-flex u-ai-center u-gap-8">
                    <i class="fas fa-sitemap u-primary" aria-hidden="true"></i>
                    <?php echo htmlspecialchars(t('brand_settings.layout_diagram_title', 'Layout Slot Diagram')); ?>
                </h3>
                <button type="button" onclick="closeSlotDiagramModal()" class="btn btn-xs btn-secondary btn-icon btn-compact-icon" aria-label="<?php echo htmlspecialchars(t('common.close', 'Close'), ENT_QUOTES); ?>"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
            <div class="modal-body u-ta-center">
                <img src="<?php echo asset('/assets/images/cms_slot_layout_diagram_' . $_diagramLang . '.svg'); ?>" alt="<?php echo htmlspecialchars(t('brand_settings.layout_diagram_title', 'Layout Slot Diagram')); ?>" class="u-maxw-100pc u-h-auto u-r-12 u-bd-1-solid-border-color">
            </div>
        </div>
    </div>
    <script>
    (function () {
        var presets = <?php echo jsValue($themeSlotPresetsJson); ?>;
        window.openSlotDiagramModal = function () {
            var m = document.getElementById('slotDiagramModal');
            if (m) m.style.display = 'flex';
        };
        window.closeSlotDiagramModal = function () {
            var m = document.getElementById('slotDiagramModal');
            if (m) m.style.display = 'none';
        };
        if (!window._aipbxSlotDiagramEscBound) {
            window._aipbxSlotDiagramEscBound = true;
            document.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && typeof window.closeSlotDiagramModal === 'function') {
                    window.closeSlotDiagramModal();
                }
            });
        }
        window.applyThemePresetToSlots = function (themeId) {
            var map = presets[themeId];
            if (!map) return;
            Object.keys(map).forEach(function (wid) {
                var sel = document.getElementById('ui_slot_' + wid);
                if (sel) sel.value = map[wid];
            });
        };
        var navSelEl = document.getElementById('ui_slot_nav_menu');
        if (navSelEl) {
            navSelEl.addEventListener('change', function () {
                var logoSel = document.getElementById('ui_slot_brand_logo');
                if (!logoSel) return;
                if (this.value.indexOf('right-') === 0 && logoSel.value.indexOf('left-') === 0) {
                    logoSel.value = 'right-top';
                } else if (this.value.indexOf('left-') === 0 && logoSel.value.indexOf('right-') === 0) {
                    logoSel.value = 'left-top';
                } else if ((this.value.indexOf('header-') === 0 || this.value.indexOf('footer-') === 0) && (logoSel.value.indexOf('left-') === 0 || logoSel.value.indexOf('right-') === 0)) {
                    logoSel.value = 'header-1';
                }
            });
        }
    })();
    </script>

    <?php if (hasModulePermission('brand_settings', 'edit')): ?>
        <div class="form-actions"><button type="submit" form="brandResetForm" class="btn btn-secondary btn-icon btn-compact-icon" onclick="return confirm(<?php echo jsArg(t('brand_settings.reset_all_confirm')); ?>);" data-tip="<?php echo htmlspecialchars(t('brand_settings.reset_all'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('brand_settings.reset_all'), ENT_QUOTES); ?>">
            <i class="fas fa-undo" aria-hidden="true"></i>
        </button>
        <button type="submit" class="btn btn-primary" title="<?php echo t('brand_settings.save'); ?>">
            <i class="fas fa-save"></i> <?php echo t('brand_settings.save'); ?>
        </button></div>
    <?php endif; ?>
    </div>
</form>

<form method="POST" id="brandResetForm" data-no-spa="true" style="display: none;">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="reset_brand_settings" value="1">
</form>

<form method="POST" id="brandResetOwnAppearanceForm" data-no-spa="true" style="display: none;">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="reset_own_appearance" value="1">
</form>

<?php if (hasModulePermission('brand_settings', 'edit')): ?>
<form method="POST" action="/brand-settings" id="themeImportForm" enctype="multipart/form-data" data-no-spa="true" style="display: none;">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="import_theme_json" value="1">
    <input type="file" id="themeImportFile" name="theme_json" accept=".json,application/json" onchange="if(this.files && this.files.length) this.form.submit();">
</form>
<?php endif; ?>

<script>
(function () {
    var tab = new URLSearchParams(window.location.search).get('tab');
    if (tab === 'theme' || tab === 'layout') {
        var btn = document.querySelector('.settings-tabs .settings-tab-btn[data-tab="layout"]');
        if (btn && typeof switchSettingsTab === 'function') {
            switchSettingsTab('layout', btn);
        }
    }
})();
</script>

<script src="<?php echo asset('/assets/js/brand_settings.js'); ?>"></script>
