<form method="POST" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="save_asterisk_settings" value="1">

    <!-- Settings Single-Line Fixed Tabs -->
    <div class="card tabbed-page">
        <?php echo uiPageHeader('fa-sliders-h', t('asterisk_settings.title')); ?>
    <div class="settings-tabs">
        <button type="button" class="settings-tab-btn active" data-tab="pjsip" onclick="switchSettingsTab('pjsip', this)">
            <i class="fas fa-network-wired"></i> <?php echo t('asterisk_settings.tab_pjsip'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="rtp" onclick="switchSettingsTab('rtp', this)">
            <i class="fas fa-wave-square"></i> <?php echo t('asterisk_settings.tab_rtp'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="t38" onclick="switchSettingsTab('t38', this)">
            <i class="fas fa-fax"></i> <?php echo t('asterisk_settings.tab_t38'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="ring" onclick="switchSettingsTab('ring', this)">
            <i class="fas fa-bell"></i> <?php echo t('asterisk_settings.tab_ring'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="video" onclick="switchSettingsTab('video', this)">
            <i class="fas fa-video"></i> <?php echo t('asterisk_settings.tab_video'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="lang" onclick="switchSettingsTab('lang', this)">
            <i class="fas fa-language"></i> <?php echo t('asterisk_settings.tab_lang'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="amd" onclick="switchSettingsTab('amd', this)">
            <i class="fas fa-robot"></i> <?php echo t('asterisk_settings.tab_amd', 'AMD'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="voicemail" onclick="switchSettingsTab('voicemail', this)">
            <i class="fas fa-voicemail"></i> <?php echo t('asterisk_settings.tab_voicemail'); ?>
        </button>
        <button type="button" class="settings-tab-btn" data-tab="tuning" onclick="switchSettingsTab('tuning', this)">
            <i class="fas fa-sliders-h"></i> <?php echo t('asterisk_settings.tab_tuning'); ?>
        </button>
    </div>

    <!-- SECTION 1: PJSIP, NAT & network global settings -->
    <div id="tab_pjsip" class="settings-tab-pane active">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-network-wired u-primary"></i> <?php echo t('asterisk_settings.section1_title'); ?>
            </div>
            <?php echo uiHelpButton('astHelpBox'); ?>
        </div>

                <?php echo uiHelpBoxOpen('astHelpBox', t('asterisk_settings.help_title')); ?>
            <?php echo t('asterisk_settings.help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

        <p class="u-muted u-fs-12"><i class="fas fa-route"></i> <?php echo t('asterisk_settings.ports_moved'); ?> <a href="/transports"><?php echo t('transports.title'); ?></a></p>

        <div class="u-grid-2 u-mt-12">

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_tls_method'); ?></label>
                <select name="pjsip_tls_method" class="form-control">
                    <option value="tlsv1_2" <?php echo (($s['pjsip_tls_method'] ?? 'tlsv1_2') === 'tlsv1_2') ? 'selected' : ''; ?>><?php echo t('asterisk_settings.tls_method_tlsv1_2'); ?></option>
                    <option value="tlsv1_2,tlsv1_3" <?php echo (($s['pjsip_tls_method'] ?? '') === 'tlsv1_2,tlsv1_3') ? 'selected' : ''; ?>><?php echo t('asterisk_settings.tls_method_tlsv1_2_3'); ?></option>
                    <option value="tlsv1_3" <?php echo (($s['pjsip_tls_method'] ?? '') === 'tlsv1_3') ? 'selected' : ''; ?>><?php echo t('asterisk_settings.tls_method_tlsv1_3'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('asterisk_settings.tls_method_help'); ?></small>
                <small class="u-hint"><?php echo t('asterisk_settings.tls_method_pqc_note'); ?></small>
            </div>
        </div>

        <div class="form-group u-mt-12">
            <label class="form-label"><?php echo t('asterisk_settings.field_tls_domain'); ?></label>
            <input type="text" name="pjsip_tls_domain" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_tls_domain'] ?? ''); ?>" placeholder="sip-tls.example.com">
            <small class="u-hint"><?php echo t('asterisk_settings.tls_domain_help'); ?></small>
        </div>

        <div class="form-group u-mt-12">
            <label class="u-check-label-6">
                <input type="checkbox" name="pjsip_tls_verify_server" value="yes" <?php echo (($s['pjsip_tls_verify_server'] ?? 'no') === 'yes') ? 'checked' : ''; ?>>
                <?php echo t('asterisk_settings.field_tls_verify_server', 'Verify SIP TLS Server Certificates'); ?>
            </label>
            <small class="u-hint"><?php echo t('asterisk_settings.tls_verify_server_help', 'Enforces X.509 certificate verification for outbound TLS SIP connections.'); ?></small>
        </div>


        <div class="form-group u-mt-12">
            <label class="form-label"><?php echo t('asterisk_settings.field_codecs'); ?></label>
            <div class="u-d-flex u-gap-16 u-mt-6">
                <label class="u-check-label-6">
                    <input type="checkbox" name="codecs[]" value="opus" <?php echo in_array('opus', $active_codecs) ? 'checked' : ''; ?>> Opus
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="codecs[]" value="alaw" <?php echo in_array('alaw', $active_codecs) ? 'checked' : ''; ?>> aLaw (PCMA)
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="codecs[]" value="ulaw" <?php echo in_array('ulaw', $active_codecs) ? 'checked' : ''; ?>> uLaw (PCMU)
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="codecs[]" value="g722" <?php echo in_array('g722', $active_codecs) ? 'checked' : ''; ?>> G.722
                </label>
            </div>
            <small class="u-hint"><?php echo t('asterisk_settings.codecs_help'); ?></small>
        </div>


        <div class="form-group u-mt-12">
            <label class="form-label"><?php echo t('asterisk_settings.field_wired_codecs'); ?></label>
            <div class="u-d-flex u-gap-16 u-mt-6">
                <label class="u-check-label-6">
                    <input type="checkbox" name="wired_codecs[]" value="opus" <?php echo in_array('opus', $active_wired_codecs) ? 'checked' : ''; ?>> Opus
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="wired_codecs[]" value="alaw" <?php echo in_array('alaw', $active_wired_codecs) ? 'checked' : ''; ?>> aLaw (PCMA)
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="wired_codecs[]" value="ulaw" <?php echo in_array('ulaw', $active_wired_codecs) ? 'checked' : ''; ?>> uLaw (PCMU)
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="wired_codecs[]" value="g729" <?php echo in_array('g729', $active_wired_codecs) ? 'checked' : ''; ?>> G.729
                </label>
                <label class="u-check-label-6">
                    <input type="checkbox" name="wired_codecs[]" value="g722" <?php echo in_array('g722', $active_wired_codecs) ? 'checked' : ''; ?>> G.722
                </label>
            </div>
            <small class="u-hint"><?php echo t('asterisk_settings.wired_codecs_help'); ?></small>
        </div>

        <div class="form-group u-mt-12">
            <label class="form-label"><?php echo t('asterisk_settings.field_user_agent'); ?></label>
            <input type="text" name="pjsip_user_agent" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_user_agent'] ?? 'Asterisk PBX'); ?>" placeholder="Asterisk PBX">
            <small class="u-hint"><?php echo t('asterisk_settings.user_agent_help'); ?></small>
        </div>

        <div class="u-grid-2 u-mt-12">
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_direct_media'); ?></label>
                <select name="pjsip_direct_media" class="form-control">
                    <option value="no" <?php echo $s['pjsip_direct_media'] === 'no' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.direct_media_no'); ?></option>
                    <option value="yes" <?php echo $s['pjsip_direct_media'] === 'yes' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.direct_media_yes'); ?></option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_rtp_symmetric'); ?></label>
                <select name="pjsip_rtp_symmetric" class="form-control">
                    <option value="yes" <?php echo $s['pjsip_rtp_symmetric'] === 'yes' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.rtp_symmetric_yes'); ?></option>
                    <option value="no" <?php echo $s['pjsip_rtp_symmetric'] === 'no' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.rtp_symmetric_no'); ?></option>
                </select>
            </div>
        </div>

        <div class="u-grid-2 u-mt-12">
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_use_ptime'); ?></label>
                <select name="pjsip_use_ptime" class="form-control">
                    <option value="no" <?php echo ($s['pjsip_use_ptime'] ?? 'no') === 'no' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.use_ptime_no'); ?></option>
                    <option value="yes" <?php echo ($s['pjsip_use_ptime'] ?? 'no') === 'yes' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.use_ptime_yes'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('asterisk_settings.use_ptime_help'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_equal_codec_plc'); ?></label>
                <select name="codecs_genericplc_on_equal_codecs" class="form-control">
                    <option value="false" <?php echo ($s['codecs_genericplc_on_equal_codecs'] ?? 'false') === 'false' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.equal_codec_plc_no'); ?></option>
                    <option value="true" <?php echo ($s['codecs_genericplc_on_equal_codecs'] ?? 'false') === 'true' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.equal_codec_plc_yes'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('asterisk_settings.equal_codec_plc_help'); ?></small>
            </div>
        </div>

        <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16 u-mt-12">
            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_qualify'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.qualify_help'); ?></span></span>
                </label>
                <input type="number" name="pjsip_qualify_frequency" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_qualify_frequency']); ?>" min="0" max="600">
                <small class="u-hint"><?php echo t('asterisk_settings.qualify_unit'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_internal_timeout'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.internal_timeout_help'); ?></span></span>
                </label>
                <input type="number" name="pjsip_internal_dial_timeout" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_internal_dial_timeout']); ?>" min="5" max="120" required>
                <small class="u-hint"><?php echo t('asterisk_settings.internal_timeout_unit'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_external_timeout'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.external_timeout_help'); ?></span></span>
                </label>
                <input type="number" name="pjsip_external_dial_timeout" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_external_dial_timeout']); ?>" min="5" max="180" required>
                <small class="u-hint"><?php echo t('asterisk_settings.external_timeout_unit'); ?></small>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-network-wired u-primary"></i> <?php echo t('netcfg.pbx_addresses_title'); ?></div>
        </div>
        <div class="u-card-pad">
            <div class="u-grid-2">
                <?php if ($netset['server_ip'] !== ''): ?>
                <div class="form-group">
                    <label class="form-label"><?php echo t('netset.server_ip'); ?></label>
                    <input type="text" name="server_ip" class="form-control" list="pbxLocalIps" maxlength="15" value="<?php echo htmlspecialchars((string) $netset['server_ip']); ?>" placeholder="<?php echo htmlspecialchars((string) $netPrimary); ?>">
                    <small class="u-hint"><?php echo t('netset.server_ip_help'); ?></small>
                </div>
                <?php else: ?><input type="hidden" name="server_ip" value=""><?php endif; ?>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_external_ip'); ?></label>
                    <input type="text" name="pjsip_external_ip" class="form-control" maxlength="253" value="<?php echo htmlspecialchars((string) $netset['pjsip_external_ip']); ?>" placeholder="203.0.113.10">
                    <small class="u-hint"><?php echo t('netset.public_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('netset.field_media_ip'); ?></label>
                    <input type="text" name="pjsip_external_media_ip" class="form-control" maxlength="253" value="<?php echo htmlspecialchars((string) $netset['pjsip_external_media_ip']); ?>">
                    <small class="u-hint"><?php echo t('netset.media_ip_help'); ?></small>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_local_net'); ?></label>
                <input type="text" name="pjsip_local_net" class="form-control" maxlength="600" value="<?php echo htmlspecialchars((string) $netset['pjsip_local_net']); ?>" placeholder="192.168.1.0/24,10.0.0.0/24">
                <small class="u-hint"><?php echo t('asterisk_settings.local_net_help'); ?></small>
            </div>
            <small class="u-hint"><?php echo t('netset.apply_note'); ?></small>
        </div>
    </div>

    </div>

    <!-- SECTION: RTP (media) settings -->
    <div id="tab_rtp" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-wave-square u-primary"></i> <?php echo t('asterisk_settings.rtp_section_title'); ?>
            </div>
        </div>

        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <?php echo t('asterisk_settings.rtp_help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

        <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16">
            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_rtp_start'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.rtp_start_help'); ?></span></span>
                </label>
                <input type="number" name="rtp_start" class="form-control" value="<?php echo htmlspecialchars($s['rtp_start']); ?>" min="1024" max="65534" required>
            </div>

            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_rtp_end'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.rtp_end_help'); ?></span></span>
                </label>
                <input type="number" name="rtp_end" class="form-control" value="<?php echo htmlspecialchars($s['rtp_end']); ?>" min="1025" max="65535" required>
            </div>

            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_rtp_strict'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.rtp_strict_help'); ?></span></span>
                </label>
                <select name="rtp_strict" class="form-control">
                    <option value="yes" <?php echo $s['rtp_strict'] === 'yes' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.rtp_strict_yes'); ?></option>
                    <option value="no" <?php echo $s['rtp_strict'] === 'no' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.rtp_strict_no'); ?></option>
                </select>
            </div>
        </div>

        <p class="u-warning u-fs-12 u-mt-12">
            <i class="fas fa-triangle-exclamation"></i> <?php echo t('asterisk_settings.rtp_restart_warning'); ?>
        </p>
    </div>
    </div>

    <!-- SECTION: T.38 UDPTL (fax media) settings -->
    <div id="tab_t38" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-fax u-primary"></i> <?php echo t('asterisk_settings.udptl_section_title'); ?>
            </div>
        </div>

        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <?php echo t('asterisk_settings.udptl_help_body'); ?>
<?php echo uiHelpBoxClose(); ?>

        <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16">
            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_udptl_start'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.udptl_start_help'); ?></span></span>
                </label>
                <input type="number" name="udptl_start" class="form-control" value="<?php echo htmlspecialchars($s['udptl_start'] ?? '4100'); ?>" min="1024" max="65534" required>
            </div>

            <div class="form-group">
                <label class="form-label form-label-help">
                    <span><?php echo t('asterisk_settings.field_udptl_end'); ?></span>
                    <span class="field-help" tabindex="0">?<span class="field-help-tip"><?php echo t('asterisk_settings.udptl_end_help'); ?></span></span>
                </label>
                <input type="number" name="udptl_end" class="form-control" value="<?php echo htmlspecialchars($s['udptl_end'] ?? '4999'); ?>" min="1025" max="65535" required>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_udptl_checksums'); ?></label>
                <select name="udptl_checksums" class="form-control">
                    <option value="yes" <?php echo ($s['udptl_checksums'] ?? 'yes') === 'yes' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.yes_on'); ?></option>
                    <option value="no" <?php echo ($s['udptl_checksums'] ?? 'yes') === 'no' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.no_off'); ?></option>
                </select>
            </div>
        </div>

        <div class="u-grid-2 u-mt-12">
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_udptl_fec_entries'); ?></label>
                <input type="number" name="udptl_fec_entries" class="form-control" value="<?php echo htmlspecialchars($s['udptl_fec_entries'] ?? '3'); ?>" min="0" max="9">
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_udptl_fec_span'); ?></label>
                <input type="number" name="udptl_fec_span" class="form-control" value="<?php echo htmlspecialchars($s['udptl_fec_span'] ?? '3'); ?>" min="0" max="9">
            </div>
        </div>
    </div>
    </div>

    <!-- SECTION: softphone ring & ringback tone -->
    <div id="tab_ring" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-comment-dots u-primary"></i> <?php echo t('asterisk_settings.status_prompt_title'); ?></div>
        </div>
        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <p><?php echo t('asterisk_settings.status_prompt_help'); ?></p>
<?php echo uiHelpBoxClose(); ?>
        <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-16">
            <?php foreach (['busy', 'noanswer', 'unavail'] as $spCase): ?>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.status_prompt_' . $spCase); ?></label>
                    <select name="status_prompt_<?php echo $spCase; ?>" class="form-control">
                        <option value="0" <?php echo ($s['status_prompt_' . $spCase] ?? '0') !== '1' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.status_prompt_tone'); ?></option>
                        <option value="1" <?php echo ($s['status_prompt_' . $spCase] ?? '0') === '1' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.status_prompt_spoken'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('asterisk_settings.status_prompt_' . $spCase . '_text'); ?></small>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-bell u-primary"></i> <?php echo t('asterisk_settings.ring_section_title'); ?>
            </div>
        </div>

        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <?php echo t('asterisk_settings.ring_help'); ?>
<?php echo uiHelpBoxClose(); ?>

        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_ring_incoming'); ?></label>
                <select name="webrtc_ring_incoming" class="form-control">
                    <option value=""><?php echo t('asterisk_settings.default_ringtone'); ?></option>
                    <?php foreach ($ring_sound_options as $opt): $val = str_replace('custom/', '', $opt['audio_file']); ?>
                        <option value="<?php echo htmlspecialchars($val); ?>" <?php echo $s['webrtc_ring_incoming'] === $val ? 'selected' : ''; ?>><?php echo htmlspecialchars($opt['title']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_ring_outgoing'); ?></label>
                <select name="webrtc_ring_outgoing" class="form-control">
                    <option value=""><?php echo t('asterisk_settings.default_ring1'); ?></option>
                    <?php foreach ($ring_sound_options as $opt): $val = str_replace('custom/', '', $opt['audio_file']); ?>
                        <option value="<?php echo htmlspecialchars($val); ?>" <?php echo $s['webrtc_ring_outgoing'] === $val ? 'selected' : ''; ?>><?php echo htmlspecialchars($opt['title']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <?php if (empty($ring_sound_options)): ?>
            <small class="u-muted u-mt-8" style="display: block;"><?php echo t('asterisk_settings.no_sounds_uploaded'); ?> <a href="/sounds"><?php echo t('asterisk_settings.sounds_page_link'); ?></a> <?php echo t('asterisk_settings.sounds_page_link_suffix'); ?></small>
        <?php endif; ?>
    </div>
    </div>

    <!-- SECTION: video calls -->
    <div id="tab_video" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-video u-primary"></i> <?php echo t('asterisk_settings.video_section_title'); ?>
            </div>
        </div>

        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <?php echo t('asterisk_settings.video_calls_help'); ?>
<?php echo uiHelpBoxClose(); ?>

        <div class="u-d-grid u-gtc-1fr-1fr-1fr u-gap-16">
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_video_enabled'); ?></label>
                <select name="video_calls_enabled" class="form-control">
                    <option value="0" <?php echo ($s['video_calls_enabled'] ?? '0') !== '1' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.video_disabled'); ?></option>
                    <option value="1" <?php echo ($s['video_calls_enabled'] ?? '0') === '1' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.video_enabled'); ?></option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_video_codec'); ?></label>
                <select name="video_codec" class="form-control">
                    <option value="vp8" <?php echo ($s['video_codec'] ?? 'vp8') !== 'h264' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.video_codec_vp8'); ?></option>
                    <option value="h264" <?php echo ($s['video_codec'] ?? 'vp8') === 'h264' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.video_codec_h264'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('asterisk_settings.video_codec_help'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_video_resolution'); ?></label>
                <select name="video_max_resolution" class="form-control">
                    <?php foreach (['640x360', '960x540', '1280x720', '1920x1080'] as $res): ?>
                        <option value="<?php echo $res; ?>" <?php echo ($s['video_max_resolution'] ?? '1280x720') === $res ? 'selected' : ''; ?>><?php echo $res; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_video_framerate'); ?></label>
                <select name="video_max_framerate" class="form-control">
                    <?php foreach ([15, 24, 30] as $fps): ?>
                        <option value="<?php echo $fps; ?>" <?php echo intval($s['video_max_framerate'] ?? 24) === $fps ? 'selected' : ''; ?>><?php echo $fps; ?> fps</option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </div>
    </div>

    <!-- SECTION: language settings -->
    <div id="tab_lang" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-language u-primary"></i> <?php echo t('asterisk_settings.lang_section_title'); ?>
            </div>
        </div>

        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <?php echo t('asterisk_settings.lang_help'); ?>
<?php echo uiHelpBoxClose(); ?>

        <div class="form-group u-maxw-320">
            <label class="form-label"><?php echo t('asterisk_settings.field_default_lang'); ?></label>
            <select name="system_default_language" class="form-control">
                <?php foreach (getAvailableLanguages() as $lang_code): ?>
                    <option value="<?php echo htmlspecialchars($lang_code); ?>" <?php echo $s['system_default_language'] === $lang_code ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars(LANGUAGE_LABELS[$lang_code] ?? $lang_code); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small class="u-hint"><?php echo t('asterisk_settings.lang_packs_help'); ?></small>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-globe u-primary"></i> <?php echo t('region.title'); ?></div>
        </div>
        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <?php echo t('region.help'); ?>
<?php echo uiHelpBoxClose(); ?>
        <?php if ($system_timezone !== $portal_timezone): ?>
            <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> <?php echo sprintf(t('region.mismatch'), htmlspecialchars($system_timezone), htmlspecialchars($portal_timezone)); ?></div>
        <?php endif; ?>
        <div class="form-group u-maxw-320">
            <label class="form-label"><?php echo t('region.timezone'); ?></label>
            <select name="system_timezone" id="region_system_timezone" data-initial-zone="<?php echo htmlspecialchars($system_timezone); ?>" form="region-form" class="form-control">
                <?php foreach (DateTimeZone::listIdentifiers() as $zone): ?>
                    <option value="<?php echo htmlspecialchars($zone); ?>" <?php echo $zone === $system_timezone ? 'selected' : ''; ?>><?php echo htmlspecialchars($zone); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group u-maxw-320">
            <label class="form-label"><?php echo t('region.tones'); ?></label>
            <select name="tone_country" form="region-form" class="form-control">
                <?php foreach (RegionSettingsService::TONES as $code => $name): ?>
                    <option value="<?php echo $code; ?>" <?php echo $code === $tone_country ? 'selected' : ''; ?>><?php echo htmlspecialchars($name); ?></option>
                <?php endforeach; ?>
            </select>
            <small class="u-hint"><?php echo t('region.tones_help'); ?></small>
        </div>
        <?php $isPresetDateFormat = array_key_exists($date_format, DATE_FORMAT_PRESETS); ?>
        <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-16 u-maxw-640">
            <div class="form-group">
                <label class="form-label" for="region_date_format"><?php echo t('region.date_format'); ?></label>
                <select name="date_format" id="region_date_format" form="region-form" class="form-control">
                    <?php foreach (DATE_FORMAT_PRESETS as $phpFmt => $labelFmt): ?>
                        <option value="<?php echo htmlspecialchars($phpFmt); ?>" data-tokens="<?php echo htmlspecialchars($labelFmt); ?>" <?php echo $phpFmt === $date_format ? 'selected' : ''; ?>><?php echo htmlspecialchars($labelFmt); ?></option>
                    <?php endforeach; ?>
                    <option value="__custom__" <?php echo !$isPresetDateFormat ? 'selected' : ''; ?>><?php echo t('region.date_format_custom'); ?></option>
                </select>
                <small class="u-hint"><?php echo t('region.date_format_help'); ?></small>
            </div>
            <div class="form-group" id="region_date_custom_group" style="<?php echo $isPresetDateFormat ? 'display:none;' : ''; ?>">
                <label class="form-label" for="region_date_format_custom"><?php echo t('region.date_format_custom'); ?></label>
                <input type="text" name="date_format_custom" id="region_date_format_custom" form="region-form" class="form-control" maxlength="24"
                       value="<?php echo htmlspecialchars($isPresetDateFormat ? dateTimeTokenPattern($date_format) : $date_format); ?>"
                       placeholder="<?php echo htmlspecialchars(t('region.date_format_custom_placeholder')); ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="region_time_format"><?php echo t('region.time_format'); ?></label>
                <select name="time_format" id="region_time_format" form="region-form" class="form-control">
                    <option value="24h" <?php echo $time_format === '24h' ? 'selected' : ''; ?>><?php echo t('region.time_24h'); ?></option>
                    <option value="12h" <?php echo $time_format === '12h' ? 'selected' : ''; ?>><?php echo t('region.time_12h'); ?></option>
                </select>
            </div>
        </div>
        <div class="u-fs-12 u-muted u-mb-12">
            <?php echo t('region.format_preview'); ?>:
            <strong id="region_datetime_preview" class="u-text-main"><?php echo htmlspecialchars(formatDateTime(strtotime('2026-04-09 14:35:09'), true)); ?></strong>
        </div>
        <script>
        (function() {
            var selDate = document.getElementById('region_date_format');
            var customGroup = document.getElementById('region_date_custom_group');
            var customInput = document.getElementById('region_date_format_custom');
            var selTime = document.getElementById('region_time_format');
            var previewEl = document.getElementById('region_datetime_preview');
            if (!selDate || !selTime || !previewEl) return;

            var presetTokens = <?php echo json_encode(DATE_FORMAT_PRESETS, JSON_UNESCAPED_UNICODE); ?>;
            var tokenMap = { YYYY: '2026', YY: '26', MM: '04', M: '4', DD: '09', D: '9' };
            var allowedSeps = new Set(['-', '.', '/', ' ', ',', '年', '月', '日']);

            function compilePreviewDate(pattern) {
                if (!pattern || pattern.length < 4 || pattern.length > 24) return null;
                var out = '', hasY = false, hasM = false, hasD = false, i = 0;
                while (i < pattern.length) {
                    var matched = false;
                    for (var tok in tokenMap) {
                        if (pattern.slice(i, i + tok.length) === tok) {
                            out += tokenMap[tok];
                            if (tok[0] === 'Y') hasY = true;
                            else if (tok[0] === 'M') hasM = true;
                            else hasD = true;
                            i += tok.length;
                            matched = true;
                            break;
                        }
                    }
                    if (!matched) {
                        var ch = pattern[i];
                        if (!allowedSeps.has(ch)) return null;
                        out += ch;
                        i++;
                    }
                }
                return (hasY && hasM && hasD) ? out : null;
            }

            function refreshPreview() {
                var isCustom = selDate.value === '__custom__';
                if (customGroup) customGroup.style.display = isCustom ? '' : 'none';
                var tokens = isCustom ? (customInput ? customInput.value.trim() : '') : (presetTokens[selDate.value] || 'DD.MM.YYYY');
                var datePart = compilePreviewDate(tokens);
                var timePart = selTime.value === '12h' ? '2:35:09 PM' : '14:35:09';
                previewEl.textContent = datePart ? (datePart + ' ' + timePart) : '—';
            }

            selDate.addEventListener('change', refreshPreview);
            if (customInput) customInput.addEventListener('input', refreshPreview);
            selTime.addEventListener('change', refreshPreview);
            refreshPreview();
        })();
        </script>
        <?php if (hasModulePermission('asterisk_settings', 'edit')): ?>
            <label class="u-check-label u-fs-12 u-mb-12" style="display: block;">
                <input type="checkbox" name="end_calls" value="1" form="region-form" class="u-accent"> <?php echo t('region.end_calls'); ?>
            </label>
            <button type="submit" form="region-form" class="btn btn-primary" onclick="var tz=document.getElementById('region_system_timezone'); return !tz || tz.value===tz.dataset.initialZone || confirm(<?php echo jsArg(t('region.confirm')); ?>);">
                <i class="fas fa-save"></i> <?php echo t('region.save'); ?>
            </button>
        <?php endif; ?>
    </div>
    </div>

    <!-- SECTION: AMD (Answering Machine Detection) settings -->
    <div id="tab_amd" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-robot u-primary"></i> <?php echo t('asterisk_settings.amd_section_title', 'Answering Machine Detection (AMD)'); ?>
            </div>
        </div>

        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <p><?php echo t('asterisk_settings.amd_help_body', 'Global timing and word-detection parameters used by Asterisk\'s <code>AMD()</code> application during automated outbound campaigns (Auto Dialer). Times are in milliseconds (ms).'); ?></p>
<?php echo uiHelpBoxClose(); ?>

        <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-16">
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_initial_silence', 'Initial Silence (ms)'); ?></label>
                <input type="number" name="amd_initial_silence" class="form-control" value="<?php echo htmlspecialchars($s['amd_initial_silence'] ?? '2500'); ?>" min="250" max="15000" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_initial_silence_help', 'Max silence before greeting; if exceeded → MACHINE (default: 2500 ms)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_greeting', 'Max Greeting Length (ms)'); ?></label>
                <input type="number" name="amd_greeting" class="form-control" value="<?php echo htmlspecialchars($s['amd_greeting'] ?? '1500'); ?>" min="250" max="15000" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_greeting_help', 'Max length of initial greeting; if exceeded → MACHINE (default: 1500 ms)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_after_greeting_silence', 'After-Greeting Silence (ms)'); ?></label>
                <input type="number" name="amd_after_greeting_silence" class="form-control" value="<?php echo htmlspecialchars($s['amd_after_greeting_silence'] ?? '800'); ?>" min="100" max="10000" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_after_greeting_silence_help', 'Silence after greeting required to classify as HUMAN (default: 800 ms)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_total_analysis_time', 'Total Analysis Time (ms)'); ?></label>
                <input type="number" name="amd_total_analysis_time" class="form-control" value="<?php echo htmlspecialchars($s['amd_total_analysis_time'] ?? '5000'); ?>" min="1000" max="30000" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_total_analysis_time_help', 'Max total decision time before returning NOTSURE (default: 5000 ms)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_min_word_length', 'Min Word Length (ms)'); ?></label>
                <input type="number" name="amd_min_word_length" class="form-control" value="<?php echo htmlspecialchars($s['amd_min_word_length'] ?? '100'); ?>" min="20" max="2000" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_min_word_length_help', 'Minimum continuous voice duration counted as a word (default: 100 ms)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_between_words_silence', 'Between-Words Silence (ms)'); ?></label>
                <input type="number" name="amd_between_words_silence" class="form-control" value="<?php echo htmlspecialchars($s['amd_between_words_silence'] ?? '50'); ?>" min="10" max="2000" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_between_words_silence_help', 'Minimum silence gap separating two words (default: 50 ms)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_maximum_number_of_words', 'Maximum Number of Words'); ?></label>
                <input type="number" name="amd_maximum_number_of_words" class="form-control" value="<?php echo htmlspecialchars($s['amd_maximum_number_of_words'] ?? '2'); ?>" min="1" max="20" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_maximum_number_of_words_help', 'If greeting exceeds this word count → MACHINE (default: 2)'); ?></small>
            </div>

            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_amd_silence_threshold', 'Silence Threshold (1–32767)'); ?></label>
                <input type="number" name="amd_silence_threshold" class="form-control" value="<?php echo htmlspecialchars($s['amd_silence_threshold'] ?? '256'); ?>" min="1" max="32767" required>
                <small class="u-hint"><?php echo t('asterisk_settings.amd_silence_threshold_help', 'Audio noise floor below which samples count as silence (default: 256)'); ?></small>
            </div>
        </div>
    </div>
    </div>

    <!-- SECTION: voicemail limits and PIN rules (VoicemailPolicy) -->
    <div id="tab_voicemail" class="settings-tab-pane" style="display: none;">
    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-voicemail u-primary"></i> <?php echo t('asterisk_settings.vm_title'); ?></div>
        </div>
        <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.info_title')); ?>
            <p><?php echo t('asterisk_settings.vm_help'); ?></p>
            <?php if (($vm_weak_pins ?? 0) > 0): ?>
                <p class="u-warning"><strong><?php echo htmlspecialchars(sprintf(t('asterisk_settings.vm_weak_pins'), (int) $vm_weak_pins)); ?></strong></p>
            <?php endif; ?>
<?php echo uiHelpBoxClose(); ?>
        <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-16">
            <?php foreach (VoicemailPolicy::LIMITS as $vmKey => [$vmDef, $vmMin, $vmMax]): ?>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_' . $vmKey); ?></label>
                    <input type="number" name="<?php echo $vmKey; ?>" class="form-control" value="<?php echo (int) ($vm_settings[$vmKey] ?? $vmDef); ?>" min="<?php echo $vmMin; ?>" max="<?php echo $vmMax; ?>" required>
                    <small class="u-hint"><?php echo htmlspecialchars(sprintf(t('asterisk_settings.vm_range'), $vmMin, $vmMax, $vmDef)); ?></small>
                </div>
            <?php endforeach; ?>
            <div class="form-group">
                <label class="form-label"><?php echo t('asterisk_settings.field_vm_pin_not_extension'); ?></label>
                <select name="vm_pin_not_extension" class="form-control">
                    <option value="1" <?php echo !empty($vm_settings['vm_pin_not_extension']) ? 'selected' : ''; ?>><?php echo t('asterisk_settings.vm_rule_on'); ?></option>
                    <option value="0" <?php echo empty($vm_settings['vm_pin_not_extension']) ? 'selected' : ''; ?>><?php echo t('asterisk_settings.vm_rule_off'); ?></option>
                </select>
            </div>
        </div>
    </div>
    </div>

    <!-- SECTION: Fine Tuning & Maintenance (Roadmap 2.5 & 2.6) -->
    <div id="tab_tuning" class="settings-tab-pane" style="display: none;">
        <div class="card">
            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-sliders-h u-primary"></i> <?php echo t('asterisk_settings.tuning_title'); ?>
                </div>
            </div>
            <?php echo uiHelpBoxOpen('asteriskSettingsHelpBox', t('asterisk_settings.tuning_help_title')); ?>
                <p><?php echo t('asterisk_settings.tuning_help_body'); ?></p>
<?php echo uiHelpBoxClose(); ?>

            <!-- SIP Timers & Limits -->
            <h4 class="u-fs-14 u-fw-700 u-m-16-0-12 u-text-main">
                <i class="fas fa-stopwatch u-primary"></i> <?php echo t('asterisk_settings.sec_sip_timers'); ?>
            </h4>
            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_max_forwards'); ?></label>
                    <input type="number" name="pjsip_max_forwards" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_max_forwards'] ?? '70'); ?>" min="1" max="255" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.max_forwards_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_timer_t1'); ?></label>
                    <input type="number" name="pjsip_timer_t1" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_timer_t1'] ?? '500'); ?>" min="50" max="10000" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.timer_t1_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_timer_b'); ?></label>
                    <input type="number" name="pjsip_timer_b" class="form-control" value="<?php echo htmlspecialchars($s['pjsip_timer_b'] ?? '32000'); ?>" min="500" max="64000" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.timer_b_help'); ?></small>
                </div>
            </div>

            <!-- Jitter Buffer -->
            <h4 class="u-fs-14 u-fw-700 u-m-24-0-12 u-text-main">
                <i class="fas fa-wave-square u-primary"></i> <?php echo t('asterisk_settings.sec_jitter_buffer'); ?>
            </h4>
            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_jitterbuffer_enabled'); ?></label>
                    <select name="jitterbuffer_enabled" class="form-control">
                        <option value="1" <?php echo ($s['jitterbuffer_enabled'] ?? '1') === '1' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.jb_adaptive_on'); ?></option>
                        <option value="0" <?php echo ($s['jitterbuffer_enabled'] ?? '1') === '0' ? 'selected' : ''; ?>><?php echo t('asterisk_settings.jb_off'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('asterisk_settings.jitterbuffer_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_jb_max_size'); ?></label>
                    <input type="number" name="jitterbuffer_max_size" class="form-control" value="<?php echo htmlspecialchars($s['jitterbuffer_max_size'] ?? '200'); ?>" min="50" max="2000">
                    <small class="u-hint"><?php echo t('asterisk_settings.jb_max_size_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_jb_initial_size'); ?></label>
                    <input type="number" name="jitterbuffer_initial_size" class="form-control" value="<?php echo htmlspecialchars($s['jitterbuffer_initial_size'] ?? '100'); ?>" min="20" max="1000">
                    <small class="u-hint"><?php echo t('asterisk_settings.jb_initial_size_help'); ?></small>
                </div>
            </div>

            <!-- Night Restart Window -->
            <h4 class="u-fs-14 u-fw-700 u-m-24-0-12 u-text-main">
                <i class="fas fa-moon u-primary"></i> <?php echo t('asterisk_settings.sec_night_restart'); ?>
            </h4>
            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_night_restart_enabled'); ?></label>
                    <select name="night_restart_enabled" class="form-control">
                        <option value="0" <?php echo ($s['night_restart_enabled'] ?? '0') !== '1' ? 'selected' : ''; ?>><?php echo t('common.passive'); ?></option>
                        <option value="1" <?php echo ($s['night_restart_enabled'] ?? '0') === '1' ? 'selected' : ''; ?>><?php echo t('common.active'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('asterisk_settings.night_restart_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_night_window_start'); ?></label>
                    <input type="text" name="night_restart_window_start" class="form-control" value="<?php echo htmlspecialchars($s['night_restart_window_start'] ?? '03:00'); ?>" placeholder="03:00">
                    <small class="u-hint"><?php echo t('asterisk_settings.night_window_start_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_night_window_end'); ?></label>
                    <input type="text" name="night_restart_window_end" class="form-control" value="<?php echo htmlspecialchars($s['night_restart_window_end'] ?? '05:00'); ?>" placeholder="05:00">
                    <small class="u-hint"><?php echo t('asterisk_settings.night_window_end_help'); ?></small>
                </div>
            </div>

            <!-- Security & ACL Threshold -->
            <h4 class="u-fs-14 u-fw-700 u-m-24-0-12 u-text-main">
                <i class="fas fa-shield-alt u-primary"></i> <?php echo t('asterisk_settings.sec_acl_security'); ?>
            </h4>
            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-16">
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_failed_reg_acl_enabled'); ?></label>
                    <select name="failed_reg_acl_enabled" class="form-control">
                        <option value="0" <?php echo ($s['failed_reg_acl_enabled'] ?? '0') !== '1' ? 'selected' : ''; ?>><?php echo t('common.passive'); ?></option>
                        <option value="1" <?php echo ($s['failed_reg_acl_enabled'] ?? '0') === '1' ? 'selected' : ''; ?>><?php echo t('common.active'); ?></option>
                    </select>
                    <small class="u-hint"><?php echo t('asterisk_settings.failed_reg_acl_enabled_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_failed_reg_threshold'); ?></label>
                    <input type="number" name="failed_reg_threshold" class="form-control" value="<?php echo htmlspecialchars($s['failed_reg_threshold'] ?? '10'); ?>" min="1" max="1000" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.failed_reg_threshold_help'); ?></small>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo t('asterisk_settings.field_failed_reg_acl_duration_min'); ?></label>
                    <input type="number" name="failed_reg_acl_duration_min" class="form-control" value="<?php echo htmlspecialchars($s['failed_reg_acl_duration_min'] ?? '60'); ?>" min="1" max="43200" required>
                    <small class="u-hint"><?php echo t('asterisk_settings.failed_reg_acl_duration_help'); ?></small>
                </div>
            </div>

            <div class="u-mt-16 u-p-12 u-bg-bg-card u-bd-1-solid-border-color u-r-8">
                <div class="u-d-flex u-wrap u-gap-8 u-ai-center u-mb-12">
                    <strong class="u-fs-12"><i class="fas fa-lock u-success"></i> <?php echo t('asterisk_settings.acl_safelist_label'); ?>:</strong>
                    <?php foreach ((array) ($acl_safelist ?? []) as $safeEntry): ?>
                        <span class="badge badge-secondary u-mono u-fs-11"><?php echo htmlspecialchars((string) $safeEntry); ?></span>
                    <?php endforeach; ?>
                </div>

                <?php if (hasModulePermission('asterisk_settings', 'edit')): ?>
                    <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-200-1fr u-gap-8 u-mb-12">
                        <div class="form-group u-mb-0">
                            <label class="form-label u-fs-12"><?php echo t('asterisk_settings.acl_manual_ip'); ?></label>
                            <input type="text" name="ip_cidr" form="acl-add-form" class="form-control u-mono" placeholder="<?php echo t('asterisk_settings.acl_manual_ip_ph'); ?>">
                        </div>
                        <div class="form-group u-mb-0">
                            <label class="form-label u-fs-12"><?php echo t('asterisk_settings.acl_manual_duration'); ?></label>
                            <input type="number" name="duration_min" form="acl-add-form" class="form-control" min="0" max="43200" value="60">
                        </div>
                        <div class="form-group u-mb-0">
                            <label class="form-label u-fs-12"><?php echo t('asterisk_settings.acl_manual_reason'); ?></label>
                            <input type="text" name="reason" form="acl-add-form" class="form-control" maxlength="120" placeholder="<?php echo t('asterisk_settings.acl_manual_reason_ph'); ?>">
                        </div>
                        <div class="form-group u-mb-0 u-d-flex u-ai-flex-end">
                            <button type="submit" form="acl-add-form" class="btn btn-danger btn-sm">
                                <i class="fas fa-ban"></i> <?php echo t('asterisk_settings.acl_btn_block'); ?>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>

                <?php echo uiTableOpen([
                    t('asterisk_settings.acl_col_ip'),
                    t('asterisk_settings.acl_col_source'),
                    t('asterisk_settings.acl_col_reason'),
                    t('asterisk_settings.acl_col_hits'),
                    t('asterisk_settings.acl_col_expires'),
                    t('common.status'),
                    ['label' => t('my_phone.col_actions'), 'class' => 'text-right'],
                ], ['search' => false]); ?>
                    <?php if (empty($acl_blocks)): ?>
                        <?php echo uiTableEmptyRow(7, t('asterisk_settings.acl_empty'), 'fa-shield-alt'); ?>
                    <?php else: ?>
                        <?php foreach ($acl_blocks as $blk): ?>
                            <?php $blkActive = !empty($blk['is_active']); ?>
                            <tr>
                                <td class="u-mono u-strong"><?php echo htmlspecialchars((string) $blk['ip_cidr']); ?></td>
                                <td>
                                    <span class="badge <?php echo ($blk['source'] ?? '') === 'manual' ? 'badge-warning' : 'badge-info'; ?>">
                                        <?php echo htmlspecialchars((string) (($blk['source'] ?? '') === 'manual' ? t('asterisk_settings.acl_source_manual') : t('asterisk_settings.acl_source_auto'))); ?>
                                    </span>
                                </td>
                                <td class="u-fs-12"><?php echo htmlspecialchars((string) ($blk['reason'] ?? '')); ?></td>
                                <td><span class="badge badge-secondary"><?php echo (int) ($blk['failed_count'] ?? 0); ?></span></td>
                                <td class="u-fs-12"><?php echo !empty($blk['expires_at']) ? htmlspecialchars((string) $blk['expires_at']) : htmlspecialchars(t('asterisk_settings.acl_permanent')); ?></td>
                                <td>
                                    <?php if ($blkActive): ?>
                                        <span class="badge badge-danger"><?php echo t('asterisk_settings.acl_state_blocked'); ?></span>
                                    <?php else: ?>
                                        <span class="badge badge-secondary"><?php echo t('asterisk_settings.acl_state_inactive'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <?php if ($blkActive && hasModulePermission('asterisk_settings', 'edit')): ?>
                                        <button type="button" class="btn btn-secondary btn-sm"
                                                onclick='submitAclUnblock(<?php echo (int) $blk['id']; ?>, <?php echo jsArg((string) $blk['ip_cidr']); ?>)'>
                                            <i class="fas fa-unlock"></i> <?php echo t('asterisk_settings.acl_btn_unblock'); ?>
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php echo uiTableClose(); ?>
            </div>

            <!-- Diagnostics & Operations (Buttons) -->
            <h4 class="u-fs-14 u-fw-700 u-m-24-0-12 u-text-main">
                <i class="fas fa-tools u-primary"></i> <?php echo t('asterisk_settings.sec_diagnostics'); ?>
            </h4>
            <div class="u-d-flex u-wrap u-gap-16 u-ai-center u-bg-bg-card u-p-16 u-bd-1-solid-border-color u-r-8">
                <div>
                    <?php
                    $sipDebugUntil = (int)($s['sip_debug_until'] ?? 0);
                    $isDebugActive = ($sipDebugUntil > time());
                    $remainingSec = $isDebugActive ? ($sipDebugUntil - time()) : 0;
                    ?>
                    <?php if ($isDebugActive): ?>
                        <span class="badge badge-success u-mr-8 u-p-8-12">
                            <i class="fas fa-check-circle"></i> <?php echo sprintf(t('asterisk_settings.sip_debug_active'), ceil($remainingSec / 60)); ?>
                        </span>
                        <button type="submit" name="disable_sip_debug" value="1" class="btn btn-warning btn-sm">
                            <i class="fas fa-stop-circle"></i> <?php echo t('asterisk_settings.btn_stop_sip_debug'); ?>
                        </button>
                    <?php else: ?>
                        <button type="submit" name="enable_sip_debug" value="1" class="btn btn-secondary btn-sm">
                            <i class="fas fa-bug"></i> <?php echo t('asterisk_settings.btn_start_sip_debug'); ?>
                        </button>
                    <?php endif; ?>
                    <small class="u-hint u-mt-4" style="display: block;"><?php echo t('asterisk_settings.sip_debug_desc'); ?></small>
                </div>

                <div class="u-border-left-1-solid-border-color u-pl-16">
                    <button type="submit" name="rotate_logs" value="1" class="btn btn-secondary btn-sm">
                        <i class="fas fa-sync-alt"></i> <?php echo t('asterisk_settings.btn_rotate_logs'); ?>
                    </button>
                    <small class="u-hint u-mt-4" style="display: block;"><?php echo t('asterisk_settings.rotate_logs_desc'); ?></small>
                </div>
            </div>
        </div>
    </div>

    <?php if (hasModulePermission('asterisk_settings', 'edit')): ?>
        <div class="form-actions"><button type="submit" class="btn btn-primary" title="<?php echo t('asterisk_settings.save_all_tooltip'); ?>">
            <i class="fas fa-save"></i> <?php echo t('common.save'); ?>
        </button></div>
    <?php endif; ?>
    </div>
</form>

<datalist id="pbxLocalIps">
    <?php foreach ($localIps as $ip): ?><option value="<?php echo htmlspecialchars((string) $ip); ?>"><?php endforeach; ?>
</datalist>

<form id="region-form" method="POST" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="save_region" value="1">
</form>

<form id="acl-add-form" method="POST" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="add_acl_block" value="1">
</form>

<form id="acl-unblock-form" method="POST" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?php echo getCSRFToken(); ?>">
    <input type="hidden" name="unblock_acl" value="1">
    <input type="hidden" name="acl_block_id" id="acl_unblock_id" value="0">
</form>

<script src="<?php echo asset('/assets/js/asterisk_settings.js'); ?>"></script>
