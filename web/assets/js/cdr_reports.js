/**
 * CDR Reports WaveSurfer 7 Audio Visualizer & Filter UI Logic
 */
var wavesurferCdr = window.wavesurferCdr || null;
var currentCdrAudioId = window.currentCdrAudioId || 0;

function toggleCustomDates() {
    const sel = document.getElementById('date_range_select').value;
    const inputs = document.getElementById('custom_date_inputs');
    if (inputs) {
        inputs.style.display = (sel === 'custom') ? 'flex' : 'none';
    }
}

function playCdrAudio(cdrId, callerNum, dateTime) {
    currentCdrAudioId = cdrId;
    const titleEl = document.getElementById('cdrModalTitle');
    const infoEl = document.getElementById('cdrModalInfo');
    const dlLink = document.getElementById('cdrDownloadLink');
    const modalEl = document.getElementById('cdrAudioModal');
    const loadingEl = document.getElementById('cdrWaveformLoading');

    if (titleEl) titleEl.innerText = __('js.cdr.recording_title') + cdrId;
    if (infoEl) infoEl.innerText = __('js.cdr.caller') + callerNum + ' | ' + dateTime;
    if (dlLink) dlLink.href = '/api/cc_audio.php?id=' + cdrId + '&download=1';
    loadCdrAudioAi(cdrId);
    
    if (modalEl) modalEl.classList.add('active');
    if (loadingEl) loadingEl.style.display = 'flex';

    if (wavesurferCdr) {
        wavesurferCdr.destroy();
    }

    wavesurferCdr = WaveSurfer.create({
        container: '#cdrWaveform',
        waveColor: '#94a3b8',
        progressColor: '#00f2fe',
        cursorColor: '#3b82f6',
        barWidth: 2,
        barRadius: 2,
        cursorWidth: 2,
        height: 80
    });

    const audioUrl = '/api/cc_audio.php?id=' + cdrId;
    wavesurferCdr.load(audioUrl);

    wavesurferCdr.on('ready', function () {
        if (loadingEl) loadingEl.style.display = 'none';
        const dur = wavesurferCdr.getDuration();
        const totalDurEl = document.getElementById('cdrTotalDuration');
        const playBtn = document.getElementById('cdrWavePlayBtn');
        if (totalDurEl) totalDurEl.innerText = formatSeconds(dur);
        wavesurferCdr.play();
        if (playBtn) playBtn.innerHTML = '<i class="fas fa-pause"></i>';
    });

    wavesurferCdr.on('audioprocess', function () {
        const time = wavesurferCdr.getCurrentTime();
        const curTimeEl = document.getElementById('cdrCurrentTime');
        if (curTimeEl) curTimeEl.innerText = formatSeconds(time);
    });

    wavesurferCdr.on('finish', function () {
        const playBtn = document.getElementById('cdrWavePlayBtn');
        if (playBtn) playBtn.innerHTML = '<i class="fas fa-play"></i>';
    });
}

var currentCdrAiItem = window.currentCdrAiItem || null;

function renderCdrAudioAi(item, errorMsg) {
    const box = document.getElementById('cdrAudioAiBox');
    const btn = document.getElementById('cdrAudioAiBtn');
    const sumEl = document.getElementById('cdrAudioAiSummary');
    const txtEl = document.getElementById('cdrAudioAiText');
    if (!box || !btn || !sumEl || !txtEl) return;

    currentCdrAiItem = item || null;
    btn.disabled = false;
    if (errorMsg) {
        btn.textContent = box.dataset.labelTranscribe || 'Transcribe';
        sumEl.style.display = 'none';
        txtEl.textContent = errorMsg;
        return;
    }
    if (!item || (!item.transcript && !item.summary)) {
        renderCdrAudioQa(box, null);
        btn.textContent = box.dataset.labelTranscribe || 'Transcribe';
        sumEl.style.display = 'none';
        txtEl.textContent = box.dataset.labelEmpty || '';
        return;
    }
    btn.textContent = box.dataset.labelRetranscribe || 'Re-transcribe';
    if (item.summary) {
        sumEl.textContent = (box.dataset.labelSummary ? box.dataset.labelSummary + ': ' : '') + item.summary;
        sumEl.style.display = '';
    } else {
        sumEl.style.display = 'none';
    }
    txtEl.textContent = item.transcript || '';
    renderCdrAudioQa(box, item);
}

/** The quality review of the call: score, mood, resolved, why. */
function renderCdrAudioQa(box, item) {
    const qaEl = document.getElementById('cdrAudioAiQa');
    if (!qaEl) return;
    if (!item || item.qa_score === null || item.qa_score === undefined) {
        qaEl.style.display = 'none';
        return;
    }
    let labels = {};
    try { labels = JSON.parse(box.dataset.labelQaLabels || '{}'); } catch (e) { labels = {}; }
    const parts = [(box.dataset.labelQa || 'Quality') + ': ' + item.qa_score + '/100'];
    if (item.qa_sentiment) parts.push(labels[item.qa_sentiment] || item.qa_sentiment);
    if (item.qa_resolved === true || item.qa_resolved === false) parts.push(labels[item.qa_resolved ? 'resolved' : 'unresolved']);
    qaEl.textContent = parts.join(' · ') + (item.qa_notes ? ' — ' + item.qa_notes : '');
    qaEl.style.display = '';
}

function loadCdrAudioAi(cdrId) {
    const box = document.getElementById('cdrAudioAiBox');
    const btn = document.getElementById('cdrAudioAiBtn');
    const sumEl = document.getElementById('cdrAudioAiSummary');
    const txtEl = document.getElementById('cdrAudioAiText');
    if (!box || !btn || !sumEl || !txtEl) return;

    currentCdrAiItem = null;
    btn.disabled = true;
    btn.textContent = '...';
    sumEl.style.display = 'none';
    txtEl.textContent = '';

    fetch('/api/cdr_ai.php?id=' + encodeURIComponent(cdrId), { credentials: 'same-origin' })
        .then(r => r.json())
        .then(d => {
            if (currentCdrAudioId !== cdrId) return;
            renderCdrAudioAi(d && d.ok ? d.item : null, '');
        })
        .catch(() => {
            if (currentCdrAudioId === cdrId) renderCdrAudioAi(null, '');
        });
}

function transcribeCdrAudio() {
    const box = document.getElementById('cdrAudioAiBox');
    const btn = document.getElementById('cdrAudioAiBtn');
    if (!box || !btn || !currentCdrAudioId) return;

    const targetId = currentCdrAudioId;
    btn.disabled = true;
    btn.textContent = box.dataset.labelTranscribing || 'Transcribing...';

    const body = new URLSearchParams({
        id: String(targetId),
        csrf_token: box.dataset.csrf || (window.CSRF_TOKEN || ''),
        force: currentCdrAiItem ? '1' : '0'
    });
    fetch('/api/cdr_ai.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
    })
        .then(r => r.json())
        .then(d => {
            if (currentCdrAudioId !== targetId) return;
            if (d && d.ok && d.item) {
                renderCdrAudioAi(d.item, '');
            } else {
                renderCdrAudioAi(currentCdrAiItem, (d && d.error) || box.dataset.labelFailed || 'Failed');
            }
        })
        .catch(() => {
            if (currentCdrAudioId === targetId) {
                renderCdrAudioAi(currentCdrAiItem, box.dataset.labelFailed || 'Failed');
            }
        });
}

function toggleCdrWavePlay() {
    if (!wavesurferCdr) return;
    const playBtn = document.getElementById('cdrWavePlayBtn');
    if (wavesurferCdr.isPlaying()) {
        wavesurferCdr.pause();
        if (playBtn) playBtn.innerHTML = '<i class="fas fa-play"></i>';
    } else {
        wavesurferCdr.play();
        if (playBtn) playBtn.innerHTML = '<i class="fas fa-pause"></i>';
    }
}

function cdrWaveSkip(sec) {
    if (!wavesurferCdr) return;
    wavesurferCdr.skip(sec);
}

function setCdrVolume(val) {
    if (!wavesurferCdr) return;
    wavesurferCdr.setVolume(val);
}

function toggleCdrMute() {
    if (!wavesurferCdr) return;
    const isMuted = typeof wavesurferCdr.getMuted === 'function' ? wavesurferCdr.getMuted() : false;
    if (typeof wavesurferCdr.setMuted === 'function') {
        wavesurferCdr.setMuted(!isMuted);
    }
    const muteIcon = document.getElementById('cdrMuteIcon');
    if (muteIcon) {
        muteIcon.className = isMuted ? 'fas fa-volume-up' : 'fas fa-volume-mute';
    }
}

function closeCdrAudioModal() {
    if (wavesurferCdr) {
        wavesurferCdr.pause();
    }
    UIHelper.closeOverlayModal('cdrAudioModal');
}

function formatSeconds(secs) {
    const s = Math.floor(secs);
    const m = Math.floor(s / 60);
    const r = s % 60;
    return (m < 10 ? '0' + m : m) + ':' + (r < 10 ? '0' + r : r);
}

function toggleCallJourney(id) {
    const row = document.getElementById('journey-row-' + id);
    const btn = document.getElementById('journey-btn-' + id);
    if (!row) return;
    const isHidden = (row.style.display === 'none' || !row.style.display);
    row.style.display = isHidden ? 'table-row' : 'none';
    if (btn) {
        const icon = btn.querySelector('.journey-icon');
        if (icon) {
            icon.style.transform = isHidden ? 'rotate(180deg)' : 'rotate(0deg)';
        }
        if (isHidden) {
            btn.classList.add('active');
            btn.classList.remove('btn-outline-primary');
            btn.classList.add('btn-primary');
        } else {
            btn.classList.remove('active');
            btn.classList.remove('btn-primary');
            btn.classList.add('btn-outline-primary');
        }
    }
}

function bindCdrAudioModalBackdrop() {
    const modalEl = document.getElementById('cdrAudioModal');
    if (!modalEl) {
        if (wavesurferCdr) {
            try { wavesurferCdr.destroy(); } catch (e) {}
            wavesurferCdr = null;
            window.wavesurferCdr = null;
        }
        return;
    }
    if (modalEl.dataset.cdrModalBound !== '1') {
        modalEl.dataset.cdrModalBound = '1';
        modalEl.addEventListener('click', function (e) {
            if (e.target === this) {
                closeCdrAudioModal();
            }
        });
    }
    if (typeof window.registerSpaCleanup === 'function') {
        window.registerSpaCleanup(function () {
            if (wavesurferCdr) {
                try { wavesurferCdr.destroy(); } catch (e) {}
                wavesurferCdr = null;
                window.wavesurferCdr = null;
            }
        });
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindCdrAudioModalBackdrop, { once: true });
} else {
    bindCdrAudioModalBackdrop();
}
if (!window._cdrSpaBound) {
    window._cdrSpaBound = true;
    document.addEventListener('spa:pageLoaded', bindCdrAudioModalBackdrop);
}
