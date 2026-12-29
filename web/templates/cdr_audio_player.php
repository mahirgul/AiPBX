<?php
// Recording player (WaveSurfer) shared by the call report and the queue log:
// playCdrAudio(asteriskcdr id, caller, date) opens it; /api/cc_audio.php checks access.
?>
<!-- WaveSurfer Audio Player Modal Dialog -->
<div class="modal-overlay" id="cdrAudioModal">
    <div class="modal-card u-maxw-620">
        <div class="modal-header">
            <div class="u-d-flex u-ai-center u-gap-10">
                <div class="cdr-player-icon">
                    <i class="fas fa-file-audio"></i>
                </div>
                <div>
                    <h3 class="u-title u-m-0" id="cdrModalTitle"><?php echo t('cdr_reports.player_title'); ?></h3>
                    <small class="u-muted u-fs-11" id="cdrModalInfo"><?php echo t('cdr_reports.player_caller_prefix'); ?> -</small>
                </div>
            </div>
            <button class="btn btn-secondary u-btn-pad" onclick="closeCdrAudioModal()" title="<?php echo t('cdr_reports.close_tooltip'); ?>"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body u-p-20">
            <!-- Waveform Visualizer Canvas Container -->
            <div class="cdr-waveform-box">
                <div id="cdrWaveform" class="u-w-100 u-minh-90"></div>
                <div id="cdrWaveformLoading" class="cdr-waveform-loading">
                    <i class="fas fa-spinner fa-spin"></i> <?php echo t('cdr_reports.loading_recording'); ?>
                </div>
            </div>

            <!-- Controls bar -->
            <div class="u-d-flex u-ai-center u-jc-space-between u-gap-12 u-wrap">
                <div class="u-flex-center">
                    <button class="btn btn-primary cdr-play-btn" id="cdrWavePlayBtn" onclick="toggleCdrWavePlay()" title="<?php echo t('cdr_reports.play_pause_tooltip'); ?>">
                        <i class="fas fa-play"></i>
                    </button>
                    <button class="btn btn-secondary btn-sm" onclick="cdrWaveSkip(-5)" title="<?php echo t('cdr_reports.back5s_tooltip'); ?>">
                        <i class="fas fa-undo"></i> -5s
                    </button>
                    <button class="btn btn-secondary btn-sm" onclick="cdrWaveSkip(5)" title="<?php echo t('cdr_reports.forward5s_tooltip'); ?>">
                        <i class="fas fa-redo"></i> +5s
                    </button>
                    <a id="cdrDownloadLink" href="#" class="btn btn-secondary btn-sm" title="<?php echo t('cdr_reports.download_tooltip'); ?>">
                        <i class="fas fa-download"></i>
                    </a>
                </div>

                <!-- Time indicator -->
                <div class="cdr-time-pill">
                    <span id="cdrCurrentTime">00:00</span> / <span id="cdrTotalDuration">00:00</span>
                </div>

                <!-- Volume slider -->
                <div class="u-flex-center">
                    <button class="btn btn-secondary btn-sm cdr-mute-btn" id="cdrMuteBtn" onclick="toggleCdrMute()" title="<?php echo t('cdr_reports.mute_tooltip'); ?>">
                        <i class="fas fa-volume-up" id="cdrMuteIcon"></i>
                    </button>
                    <input type="range" id="cdrVolumeSlider" class="u-w-80 u-pointer" min="0" max="1" step="0.05" value="1" oninput="setCdrVolume(this.value)">
                </div>
            </div>

            <div id="cdrAudioAiBox"
                 class="u-mt-12 u-p-12 u-r-8 u-bd-1-solid-border-color u-bg-bg-input"
                 data-csrf="<?php echo htmlspecialchars(getCSRFToken(), ENT_QUOTES); ?>"
                 data-label-transcribe="<?php echo htmlspecialchars(t('cdr_reports.ai_transcribe'), ENT_QUOTES); ?>"
                 data-label-transcribing="<?php echo htmlspecialchars(t('cdr_reports.ai_transcribing'), ENT_QUOTES); ?>"
                 data-label-retranscribe="<?php echo htmlspecialchars(t('cdr_reports.ai_retranscribe'), ENT_QUOTES); ?>"
                 data-label-summary="<?php echo htmlspecialchars(t('cdr_reports.ai_summary'), ENT_QUOTES); ?>"
                 data-label-transcript="<?php echo htmlspecialchars(t('cdr_reports.ai_transcript'), ENT_QUOTES); ?>"
                 data-label-empty="<?php echo htmlspecialchars(t('cdr_reports.ai_empty'), ENT_QUOTES); ?>"
                 data-label-failed="<?php echo htmlspecialchars(t('cdr_reports.ai_failed'), ENT_QUOTES); ?>"
                 data-label-qa="<?php echo htmlspecialchars(t('cdr_reports.qa_score'), ENT_QUOTES); ?>"
                 data-label-qa-labels="<?php echo htmlspecialchars(json_encode(['resolved' => t('cdr_reports.qa_resolved'), 'unresolved' => t('cdr_reports.qa_unresolved'),
                     'positive' => t('cdr_reports.qa_sentiment_positive'), 'neutral' => t('cdr_reports.qa_sentiment_neutral'), 'negative' => t('cdr_reports.qa_sentiment_negative')]), ENT_QUOTES); ?>">
                <div class="u-d-flex u-jc-space-between u-ai-center u-gap-8">
                    <span class="u-fs-12 u-fw-700 u-text-main"><i class="fas fa-wand-magic-sparkles u-primary"></i> <?php echo htmlspecialchars(t('cdr_reports.ai_transcript')); ?></span>
                    <button type="button" class="btn btn-secondary btn-sm" id="cdrAudioAiBtn" onclick="transcribeCdrAudio()"><?php echo htmlspecialchars(t('cdr_reports.ai_transcribe')); ?></button>
                </div>
                <div id="cdrAudioAiSummary" class="u-fs-12 u-text-main u-fw-600 u-mt-8" style="display: none;"></div>
                <div id="cdrAudioAiQa" class="u-fs-12 u-text-main u-mt-8" style="display: none;"></div>
                <div id="cdrAudioAiText" class="u-fs-12 u-muted u-mt-8 u-white-space-normal u-overflow-wrap-anywhere"></div>
            </div>
        </div>
    </div>
</div>

<script src="/assets/js/wavesurfer.min.js"></script>
<script src="<?php echo asset('/assets/js/cdr_reports.js'); ?>"></script>
