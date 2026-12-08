<?php
/**
 * Header Phone Settings Modal (Microphone/Speaker Device Selection, Ring Volume)
 * Opens when the phone status badge in the header is clicked (see topbar.php).
 */
?>
<div class="modal-overlay" id="phoneSettingsModal">
    <div class="modal-card" style="max-width: 460px;">
        <div class="modal-header">
            <h3 class="u-title"><i class="fas fa-sliders-h u-primary"></i> <?php echo t('phone_settings.title'); ?></h3>
            <button class="btn btn-secondary u-btn-pad" onclick="closePhoneSettingsModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label"><i class="fas fa-microphone"></i> <?php echo t('phone_settings.field_mic'); ?></label>
                <select id="phone_mic_select" class="form-control" onchange="savePhoneMicDevice(this.value)">
                    <option value="default"><?php echo t('phone_settings.loading'); ?></option>
                </select>
                <small class="u-muted u-fs-11"><?php echo t('phone_settings.mic_help'); ?></small>
            </div>

            <div class="form-group" id="phone_speaker_select_wrapper">
                <label class="form-label"><i class="fas fa-volume-up"></i> <?php echo t('phone_settings.field_speaker'); ?></label>
                <div class="u-flex-gap">
                    <select id="phone_speaker_select" class="form-control u-flex-1" onchange="savePhoneSpeakerDevice(this.value)">
                        <option value="default"><?php echo t('phone_settings.loading'); ?></option>
                    </select>
                    <button type="button" class="btn btn-secondary" onclick="testPhoneSpeaker()" title="<?php echo t('phone_settings.test_sound_tooltip'); ?>"><i class="fas fa-play"></i></button>
                </div>
            </div>
            <div class="form-group" id="phone_ringer_select_wrapper">
                <label class="form-label"><i class="fas fa-bell"></i> <?php echo t('phone_settings.field_ringer'); ?></label>
                <div class="u-flex-gap">
                    <select id="phone_ringer_select" class="form-control u-flex-1" onchange="savePhoneRingerDevice(this.value)">
                        <option value=""><?php echo t('phone_settings.ringer_same_as_speaker'); ?></option>
                    </select>
                    <button type="button" class="btn btn-secondary" onclick="testPhoneRinger()" title="<?php echo t('phone_settings.test_sound_tooltip'); ?>"><i class="fas fa-play"></i></button>
                </div>
                <small class="u-muted u-fs-11"><?php echo t('phone_settings.ringer_help'); ?></small>
            </div>
            <div class="form-group" id="phone_speaker_unsupported" style="display: none;">
                <small class="u-muted u-fs-11"><i class="fas fa-info-circle"></i> <?php echo t('phone_settings.speaker_unsupported'); ?></small>
            </div>

            <div class="form-group u-mb-0">
                <label class="form-label"><i class="fas fa-bell"></i> <?php echo t('phone_settings.field_ring_volume'); ?></label>
                <input type="range" id="phone_ring_volume_slider" min="0" max="100" value="100" style="width: 100%;" oninput="savePhoneRingVolume(this.value)">
            </div>

            <div class="form-group u-mb-0 u-mt-16">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closePhoneSettingsModal(); openQrLoginModal();">
                    <i class="fas fa-qrcode"></i> <?php echo t('my_phone.show_qr'); ?>
                </button>
                <small class="u-muted u-fs-11 u-mt-6" style="display: block;"><?php echo t('phone_settings.qr_help'); ?></small>
            </div>
        </div>
    </div>
</div>
