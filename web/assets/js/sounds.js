/**
 * Sound Prompts & Music on Hold (MOH) Sub-Module Manager JS
 * Features: WaveSurfer 7 Modal Visualizer & Audio Player
 */
// NOTE: when re-run by the SPA, a top-level `let` throws a redeclaration
// SyntaxError (see the same note in cc_supervisor.php/agent_ui.js) —
// `var` is used.
var wavesurfer = null;
var currentPlayingFile = null;
var ringPreviewAudio = null;
var ringPreviewKind = null;
var ringPreviewBtn = null;

function stopRingPreview() {
    if (ringPreviewAudio) {
        try {
            ringPreviewAudio.pause();
            ringPreviewAudio.currentTime = 0;
        } catch (e) {}
        ringPreviewAudio = null;
    }
    if (ringPreviewBtn) {
        var icon = ringPreviewBtn.querySelector('i');
        if (icon) icon.className = 'fas fa-play';
        ringPreviewBtn.classList.remove('btn-primary');
        ringPreviewBtn.classList.add('btn-secondary');
    }
    ringPreviewKind = null;
    ringPreviewBtn = null;
}

function toggleRingPreview(kind, btn) {
    if (ringPreviewAudio && ringPreviewKind === kind) {
        stopRingPreview();
        return;
    }
    stopRingPreview();
    var sel = document.getElementById(kind === 'outgoing' ? 'webrtc_ring_outgoing' : 'webrtc_ring_incoming');
    var val = sel ? String(sel.value || '').trim() : '';
    var src = val
        ? '/api/sound_play.php?file=' + encodeURIComponent(val)
        : (kind === 'outgoing' ? '/assets/sounds/ring1.mp3' : '/assets/sounds/ringtone.mp3');

    var audio = new Audio(src);
    ringPreviewAudio = audio;
    ringPreviewKind = kind;
    ringPreviewBtn = btn || null;

    if (ringPreviewBtn) {
        var icon = ringPreviewBtn.querySelector('i');
        if (icon) icon.className = 'fas fa-stop';
        ringPreviewBtn.classList.remove('btn-secondary');
        ringPreviewBtn.classList.add('btn-primary');
    }

    audio.addEventListener('ended', stopRingPreview);
    audio.addEventListener('error', stopRingPreview);
    var p = audio.play();
    if (p && typeof p.catch === 'function') {
        p.catch(stopRingPreview);
    }
}

function resolveInitialSoundTab() {
    var params = new URLSearchParams(window.location.search);
    var urlTab = params.get('tab');
    if (urlTab && document.getElementById('tab-pane-' + urlTab)) {
        return urlTab;
    }
    var saved = localStorage.getItem('active_sounds_tab') || 'announcements';
    return document.getElementById('tab-pane-' + saved) ? saved : 'announcements';
}

function switchSoundTab(tabName) {
    stopRingPreview();
    document.querySelectorAll('.sub-tab-btn').forEach(btn => btn.classList.remove('active'));
    document.querySelectorAll('.tab-pane').forEach(pane => pane.classList.remove('active'));

    const activeBtn = document.getElementById('tab-btn-' + tabName);
    const activePane = document.getElementById('tab-pane-' + tabName);

    if (activeBtn) activeBtn.classList.add('active');
    if (activePane) activePane.classList.add('active');

    localStorage.setItem('active_sounds_tab', tabName);
}

function openUploadSoundModal() {
    document.getElementById('soundModalTitle').innerHTML = '<i class="fas fa-file-audio u-primary"></i> ' + __('js.sounds.new_title') + '';
    document.getElementById('modal_action_upload').value = '1';
    document.getElementById('modal_action_upload').disabled = false;
    document.getElementById('modal_action_save').value = '0';
    document.getElementById('modal_action_save').disabled = true;
    document.getElementById('modal_anc_id').value = '0';

    document.getElementById('sound_name_group').style.display = 'block';
    document.getElementById('modal_sound_name').required = true;
    document.getElementById('modal_sound_name').value = '';
    document.getElementById('modal_title').value = '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = '';


    document.getElementById('audio_file_label').innerText = __('js.sounds.file_label');
    document.getElementById('modal_audio_file').required = true;
    document.getElementById('modal_audio_file').value = '';
    document.getElementById('audio_file_help').style.display = 'none';
    setDestinationSelection('modal_post_dest_type', 'modal_post_dest_id', 'hangup', 'hangup');

    document.getElementById('modal_sound_submit').innerHTML = '<i class="fas fa-upload"></i> ' + __('js.sounds.upload') + '';

    const modal = document.getElementById('uploadSoundModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function openEditSoundModal(anc) {
    if (!anc) return;

    document.getElementById('soundModalTitle').innerHTML = '<i class="fas fa-edit u-primary"></i> ' + escapeHtml(__('js.sounds.edit_title')) + Number(anc.id);
    document.getElementById('modal_action_upload').value = '0';
    document.getElementById('modal_action_upload').disabled = true;
    document.getElementById('modal_action_save').value = '1';
    document.getElementById('modal_action_save').disabled = false;
    document.getElementById('modal_anc_id').value = anc.id;

    document.getElementById('sound_name_group').style.display = 'none';
    document.getElementById('modal_sound_name').required = false;
    document.getElementById('modal_sound_name').value = anc.audio_file ? anc.audio_file.replace('custom/', '') : '';
    document.getElementById('modal_title').value = anc.title || '';
    var inEl = document.getElementById('modal_internal_number');
    if (inEl) inEl.value = (anc.internal_number || '');


    document.getElementById('audio_file_label').innerText = __('js.sounds.replace_label');
    document.getElementById('modal_audio_file').required = false;
    document.getElementById('modal_audio_file').value = '';
    document.getElementById('audio_file_help').style.display = 'block';
    const postType = anc.post_dest_type || 'hangup';
    setDestinationSelection('modal_post_dest_type', 'modal_post_dest_id', postType, anc.post_dest_id || (postType === 'hangup' ? 'hangup' : ''));

    document.getElementById('modal_sound_submit').innerHTML = '<i class="fas fa-save"></i> ' + __('js.common.update') + '';

    const modal = document.getElementById('uploadSoundModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeUploadSoundModal() {
    UIHelper.closeOverlayModal('uploadSoundModal');
}

/**
 * Modal for uploading music to a MOH class.
 *
 * Before, the button on the MOH row tried to write to an element that was
 * NOT ON THE PAGE AT ALL (upload_moh_class_select); getElementById returned
 * null, the JS stopped on that line and the modal never opened. A silent bug
 * — nobody without the console open could see why. So the upload_moh_file
 * backend was never called either (2026-09-01).
 */
function openMohUploadModal(className) {
    const sel = document.getElementById('upload_moh_class_select');
    if (sel && className) { sel.value = className; }

    const fileInput = document.getElementById('modal_moh_audio');
    if (fileInput) { fileInput.value = ''; }

    const modal = document.getElementById('mohUploadModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeMohUploadModal() {
    UIHelper.closeOverlayModal('mohUploadModal');
}

/**
 * WaveSurfer 7 Audio Player & Modal Visualizer (shared by Announcements & MOH tracks)
 */
function openWaveSurferPlayer(audioUrl, downloadUrl, title, subtitle) {
    document.getElementById('playerModalTitle').innerText = title || '';
    document.getElementById('playerModalFile').innerText = subtitle || '';

    const dlBtn = document.getElementById('waveDownloadBtn');
    if (dlBtn) {
        dlBtn.href = downloadUrl || '#';
    }

    const modal = document.getElementById('audioPlayerModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }

    const loader = document.getElementById('waveformLoading');
    if (loader) loader.style.display = 'flex';

    if (wavesurfer) {
        try {
            wavesurfer.destroy();
        } catch (e) {}
        wavesurfer = null;
    }

    currentPlayingFile = subtitle || title || '';

    // Detect theme primary colors dynamically
    const primaryColor = getComputedStyle(document.documentElement).getPropertyValue('--primary').trim() || '#4f46e5';

    if (typeof WaveSurfer !== 'undefined') {
        wavesurfer = WaveSurfer.create({
            container: '#waveform',
            waveColor: 'rgba(99, 102, 241, 0.35)',
            progressColor: primaryColor,
            cursorColor: '#f59e0b',
            barWidth: 3,
            barGap: 2,
            barRadius: 3,
            height: 90,
            url: audioUrl,
            normalize: true,
        });

        wavesurfer.on('ready', function() {
            if (loader) loader.style.display = 'none';
            const duration = wavesurfer.getDuration();
            document.getElementById('waveTotalDuration').innerText = formatTime(duration);
            document.getElementById('waveCurrentTime').innerText = '00:00';
            
            wavesurfer.play();
            updateWavePlayButton(true);
        });

        wavesurfer.on('audioprocess', function() {
            const time = wavesurfer.getCurrentTime();
            document.getElementById('waveCurrentTime').innerText = formatTime(time);
        });

        wavesurfer.on('play', function() {
            updateWavePlayButton(true);
        });

        wavesurfer.on('pause', function() {
            updateWavePlayButton(false);
        });

        wavesurfer.on('finish', function() {
            updateWavePlayButton(false);
            document.getElementById('waveCurrentTime').innerText = '00:00';
        });

        wavesurfer.on('error', function(err) {
            console.error('WaveSurfer Load Error:', err);
            if (loader) loader.style.display = 'none';
            if (window.notify && window.notify.error) {
                window.notify.error(__('js.sounds.waveform_failed') + err);
            }
        });
    } else {
        if (loader) loader.style.display = 'none';
        console.error('WaveSurfer library is not loaded');
    }
}

function playAnnouncement(soundFile, title) {
    const cleanName = soundFile.replace('custom/', '').replace('.wav', '');
    const audioUrl = '/api/sound_play.php?file=' + encodeURIComponent(cleanName);
    const downloadUrl = '/api/sound_play.php?file=' + encodeURIComponent(cleanName) + '&download=1';
    openWaveSurferPlayer(audioUrl, downloadUrl, title || cleanName, 'custom/' + cleanName + '.wav');
}

function playMohTrack(playUrl, downloadUrl, fileName, className) {
    openWaveSurferPlayer(playUrl, downloadUrl, fileName, (className || 'default') + '/' + fileName);
}

var currentMohTracksClass = '';

function formatMohSize(bytes) {
    const n = Number(bytes || 0);
    if (!isFinite(n) || n <= 0) return '0 B';
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
    return (n / (1024 * 1024)).toFixed(2) + ' MB';
}

function updateMohClassCountBadge(className, count) {
    document.querySelectorAll('[data-moh-count-text]').forEach(el => {
        if (el.getAttribute('data-moh-count-text') === className) {
            el.textContent = String(count) + ' ' + (window.SOUNDS_MOH_TRACK_SUFFIX || '');
        }
    });
    document.querySelectorAll('[data-moh-count-btn]').forEach(btn => {
        if (btn.getAttribute('data-moh-count-btn') !== className) return;
        btn.classList.toggle('btn-secondary', count > 0);
        btn.classList.toggle('btn-outline-warning', count <= 0);
        const ico = btn.querySelector('i');
        if (ico) ico.className = 'fas ' + (count > 0 ? 'fa-music' : 'fa-exclamation-triangle');
    });
}

function renderMohTracksTable(className, tracks) {
    const tbody = document.getElementById('mohTracksTbody');
    if (!tbody) return;
    if (!Array.isArray(tracks) || tracks.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4"><div class="empty-table-box"><i class="fas fa-music"></i><span>' + escapeHtml(__('js.sounds.moh_tracks_empty')) + '</span></div></td></tr>';
        return;
    }
    const canDelete = Boolean(window.SOUNDS_MOH_CAN_DELETE);
    let html = '';
    tracks.forEach(tr => {
        const name = String(tr.name || '');
        const dur = (tr.duration !== null && tr.duration !== undefined && isFinite(Number(tr.duration)))
            ? formatTime(Number(tr.duration))
            : '—';
        const playBtn = tr.playable
            ? `<button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="playMohTrack('${escapeJsAttr(tr.play_url)}', '${escapeJsAttr(tr.download_url)}', '${escapeJsAttr(name)}', '${escapeJsAttr(className)}')" data-tip="${escapeHtml(__('js.sounds.moh_play_tip'))}" aria-label="${escapeHtml(__('js.sounds.moh_play_tip'))}"><i class="fas fa-play" aria-hidden="true"></i></button>`
            : `<button type="button" class="btn btn-icon btn-secondary btn-sm" disabled data-tip="${escapeHtml(__('js.sounds.moh_preview_unsupported'))}" aria-label="${escapeHtml(__('js.sounds.moh_preview_unsupported'))}"><i class="fas fa-play" aria-hidden="true"></i></button>`;
        const dlBtn = `<a href="${escapeHtml(tr.download_url)}" class="btn btn-icon btn-secondary btn-sm" data-tip="${escapeHtml(__('js.sounds.moh_download_tip'))}" aria-label="${escapeHtml(__('js.sounds.moh_download_tip'))}"><i class="fas fa-download" aria-hidden="true"></i></a>`;
        const delBtn = canDelete
            ? `<button type="button" class="btn btn-icon btn-danger btn-sm" onclick="deleteMohTrack('${escapeJsAttr(className)}', '${escapeJsAttr(name)}')" data-tip="${escapeHtml(__('js.sounds.moh_delete_tip'))}" aria-label="${escapeHtml(__('js.sounds.moh_delete_tip'))}"><i class="fas fa-trash-alt" aria-hidden="true"></i></button>`
            : '';
        html += `<tr>
            <td class="u-fw-600"><i class="fas fa-file-audio u-primary u-mr-6" aria-hidden="true"></i> <code>${escapeHtml(name)}</code></td>
            <td class="col-hide-mobile u-fs-12 u-muted">${escapeHtml(formatMohSize(tr.size))}</td>
            <td class="col-hide-mobile u-fs-12 u-mono u-muted">${escapeHtml(dur)}</td>
            <td class="u-text-right u-nowrap"><div class="table-actions-cell">${playBtn}${dlBtn}${delBtn}</div></td>
        </tr>`;
    });
    tbody.innerHTML = html;
}

function openMohTracksModal(className) {
    currentMohTracksClass = String(className || 'default');
    const titleEl = document.getElementById('mohTracksModalTitle');
    if (titleEl) {
        titleEl.textContent = __('js.sounds.moh_tracks_title', currentMohTracksClass);
    }
    const tbody = document.getElementById('mohTracksTbody');
    if (tbody) {
        tbody.innerHTML = '<tr><td colspan="4" class="u-ta-center u-muted u-p-14"><i class="fas fa-spinner fa-spin u-mr-6"></i> ' + escapeHtml(__('js.common.loading')) + '</td></tr>';
    }
    UIHelper.openOverlayModal('mohTracksModal');
    fetch('/api/moh_tracks.php?class=' + encodeURIComponent(currentMohTracksClass), { cache: 'no-store' })
        .then(r => r.json())
        .then(data => {
            if (!data || !data.success) {
                throw new Error((data && data.error) || __('js.sounds.moh_load_failed'));
            }
            renderMohTracksTable(currentMohTracksClass, data.tracks || []);
            updateMohClassCountBadge(currentMohTracksClass, Number(data.count || 0));
        })
        .catch(err => {
            if (tbody) {
                tbody.innerHTML = '<tr><td colspan="4" class="u-ta-center u-danger u-p-14">' + escapeHtml(err.message || __('js.sounds.moh_load_failed')) + '</td></tr>';
            }
        });
}

function closeMohTracksModal() {
    UIHelper.closeOverlayModal('mohTracksModal');
}

function openMohUploadFromTracksModal() {
    const cls = currentMohTracksClass || 'default';
    closeMohTracksModal();
    openMohUploadModal(cls);
}

function deleteMohTrack(className, fileName) {
    if (!confirm(__('js.sounds.moh_delete_confirm', fileName))) return;
    const body = new URLSearchParams({
        action: 'delete',
        csrf_token: window.CSRF_TOKEN || '',
        moh_class: className,
        file: fileName
    });
    fetch('/api/moh_tracks.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
    })
        .then(r => r.json())
        .then(data => {
            if (!data || !data.success) {
                throw new Error((data && data.error) || __('js.sounds.moh_delete_failed'));
            }
            renderMohTracksTable(className, data.tracks || []);
            updateMohClassCountBadge(className, Number(data.count || 0));
            if (window.showFooterToast) window.showFooterToast(data.message || '', 'success');
        })
        .catch(err => {
            if (window.showFooterToast) window.showFooterToast(err.message || __('js.sounds.moh_delete_failed'), 'error');
        });
}

function toggleWavePlay() {
    if (!wavesurfer) return;
    wavesurfer.playPause();
}

function updateWavePlayButton(isPlaying) {
    const btn = document.getElementById('wavePlayBtn');
    if (!btn) return;
    if (isPlaying) {
        btn.innerHTML = '<i class="fas fa-pause"></i> ' + escapeHtml(__('js.sounds.pause'));
        btn.classList.add('btn-warning');
        btn.classList.remove('btn-primary');
    } else {
        btn.innerHTML = '<i class="fas fa-play"></i> ' + escapeHtml(__('js.sounds.play'));
        btn.classList.add('btn-primary');
        btn.classList.remove('btn-warning');
    }
}

function waveSkip(seconds) {
    if (!wavesurfer) return;
    const currentTime = wavesurfer.getCurrentTime();
    const duration = wavesurfer.getDuration();
    let newTime = currentTime + seconds;
    if (newTime < 0) newTime = 0;
    if (newTime > duration) newTime = duration;
    wavesurfer.seekTo(newTime / duration);
}

function setWaveVolume(val) {
    if (!wavesurfer) return;
    wavesurfer.setVolume(parseFloat(val));
    const icon = document.getElementById('muteIcon');
    if (icon) {
        if (val == 0) {
            icon.className = 'fas fa-volume-mute';
        } else {
            icon.className = 'fas fa-volume-up';
        }
    }
}

function toggleWaveMute() {
    if (!wavesurfer) return;
    const isMuted = wavesurfer.getMuted();
    wavesurfer.setMuted(!isMuted);
    const icon = document.getElementById('muteIcon');
    const slider = document.getElementById('volumeSlider');
    if (icon) {
        if (!isMuted) {
            icon.className = 'fas fa-volume-mute';
            if (slider) slider.value = 0;
        } else {
            icon.className = 'fas fa-volume-up';
            if (slider) slider.value = 1;
        }
    }
}

function closeAudioPlayerModal() {
    if (wavesurfer) {
        try {
            wavesurfer.pause();
        } catch (e) {}
    }
    UIHelper.closeOverlayModal('audioPlayerModal');
}

function formatTime(seconds) {
    seconds = Math.floor(seconds || 0);
    const mins = Math.floor(seconds / 60);
    const secs = seconds % 60;
    return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
}

function openMohModal() {
    const modal = document.getElementById('mohModal');
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
}

function closeMohModal() {
    UIHelper.closeOverlayModal('mohModal');
}

function cleanupSoundsAudio() {
    stopRingPreview();
    if (wavesurfer) {
        try { wavesurfer.destroy(); } catch (e) {}
        wavesurfer = null;
    }
}

function initSoundsPage() {
    if (!document.getElementById('mohModal')) {
        cleanupSoundsAudio();
        return;
    }
    if (typeof window.registerSpaCleanup === 'function') {
        window.registerSpaCleanup(cleanupSoundsAudio);
    }
    switchSoundTab(resolveInitialSoundTab());
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSoundsPage, { once: true });
} else {
    initSoundsPage();
}
if (!window._soundsSpaBound) {
    window._soundsSpaBound = true;
    document.addEventListener('spa:pageLoaded', initSoundsPage);
}
