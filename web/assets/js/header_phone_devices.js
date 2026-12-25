/* Audio device selection & phone settings modal (split from header_phone.js). */

// =========================================================================
// 5. PHONE SETTINGS (MICROPHONE/SPEAKER CHOICE, RING VOLUME)
// =========================================================================
// Preferences are stored per browser (localStorage) — never sent to the
// server. Managed through the modal that opens when the phone status badge
// in the header is clicked (see templates/phone_settings_modal.php).

let _hasCommMicDevice = false;

function refreshPhoneAudioCapabilities() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return;
    navigator.mediaDevices.enumerateDevices().then(devs => {
        _hasCommMicDevice = devs.some(d => d.kind === "audioinput" && d.deviceId === "communications");
    }).catch(() => {});
}

refreshPhoneAudioCapabilities();
if (navigator.mediaDevices && typeof navigator.mediaDevices.addEventListener === "function") {
    navigator.mediaDevices.addEventListener("devicechange", () => {
        refreshPhoneAudioCapabilities();
        applySavedSpeakerDevice();
    });
}

function getPreferredMicConstraint() {
    const savedId = localStorage.getItem("phone_mic_device_id");
    // Avoid sampleRate/channelCount ideal constraints: Chrome's fitness-distance
    // solver can prefer unrelated virtual inputs (e.g. Stereo Mix) over the OS
    // default or communications mic when scoring extra ideal constraints.
    const constraints = {
        echoCancellation: true,
        noiseSuppression: true,
        autoGainControl: true
    };
    if (savedId && savedId !== "default") {
        constraints.deviceId = { exact: savedId };
    } else if (_hasCommMicDevice) {
        // Windows Chrome/Edge exposes the "Default Communications Device" (headset mic)
        // as deviceId "communications". Use exact so Chrome cannot pick Stereo Mix.
        constraints.deviceId = { exact: "communications" };
    }
    return constraints;
}

function isSpeakerSelectionSupported() {
    const remoteAudio = document.getElementById("globalRemoteAudio");
    return !!(remoteAudio && typeof remoteAudio.setSinkId === "function");
}

function setAudioSink(el, deviceId, what) {
    if (!el || typeof el.setSinkId !== "function") return Promise.resolve();
    if (deviceId && deviceId !== "default") {
        if (el.sinkId === deviceId) return Promise.resolve();
        return el.setSinkId(deviceId).catch(err => console.warn("Could not set the saved " + what + ":", err));
    }
    // System default: on Windows/Chrome prefer the "communications" output (headset) when present,
    // otherwise "" (the browser's standard default output).
    const applyDefault = (sink) => {
        if (el.sinkId === sink) return Promise.resolve();
        return el.setSinkId(sink).catch(() => {
            if (sink !== "") return el.setSinkId("").catch(() => {});
        });
    };
    if (navigator.mediaDevices && navigator.mediaDevices.enumerateDevices) {
        return navigator.mediaDevices.enumerateDevices().then(devs => {
            const hasComm = devs.some(d => d.kind === "audiooutput" && d.deviceId === "communications");
            return applyDefault(hasComm ? "communications" : "");
        }).catch(() => applyDefault(""));
    }
    return applyDefault("");
}

// The ringtone can ring on another output than the call audio (PC speakers while the call
// stays on a headset). An empty or missing phone_ringer_device_id means "same as speaker".
function getRingerDeviceId() {
    const ringerId = localStorage.getItem("phone_ringer_device_id");
    return ringerId ? ringerId : (localStorage.getItem("phone_speaker_device_id") || "default");
}

function applySavedSpeakerDevice() {
    const speakerId = localStorage.getItem("phone_speaker_device_id") || "default";
    setAudioSink(document.getElementById("globalRemoteAudio"), speakerId, "speaker");
    setAudioSink(ringbackAudio, speakerId, "ringback speaker");
    setAudioSink(ringerAudio, getRingerDeviceId(), "ringer speaker");
}

function logActivePhoneAudioDevices(stage, sessionOverride) {
    const sess = sessionOverride || (typeof headerJsSipSession !== "undefined" ? headerJsSipSession : null);
    const saved = {
        mic: localStorage.getItem("phone_mic_device_id") || "(unset -> default)",
        speaker: localStorage.getItem("phone_speaker_device_id") || "(unset -> default)",
        ringer: localStorage.getItem("phone_ringer_device_id") || "(same as speaker)"
    };
    const micConstraints = getPreferredMicConstraint();
    const remoteAudio = document.getElementById("globalRemoteAudio");
    const activeSinkId = remoteAudio ? (remoteAudio.sinkId || "(empty -> browser default)") : "(no globalRemoteAudio)";

    let activeMicTracks = [];
    try {
        if (sess && sess.connection && typeof sess.connection.getSenders === "function") {
            activeMicTracks = sess.connection.getSenders()
                .filter(s => s.track && s.track.kind === "audio")
                .map(s => {
                    const t = s.track;
                    const st = (typeof t.getSettings === "function") ? t.getSettings() : {};
                    return {
                        label: t.label,
                        deviceId: st.deviceId || "",
                        groupId: st.groupId || "",
                        enabled: t.enabled,
                        muted: t.muted,
                        readyState: t.readyState
                    };
                });
        }
    } catch (e) {}

    const dump = (devices) => {
        const inputs = (devices || []).filter(d => d.kind === "audioinput").map(d => ({ deviceId: d.deviceId, label: d.label, groupId: d.groupId }));
        const outputs = (devices || []).filter(d => d.kind === "audiooutput").map(d => ({ deviceId: d.deviceId, label: d.label, groupId: d.groupId }));
        const sinkMatch = outputs.find(o => o.deviceId === (remoteAudio ? remoteAudio.sinkId : "")) || outputs.find(o => o.deviceId === "default");
        console.info("[AiPBX Audio]", stage, {
            saved,
            micConstraints,
            activeMicTracks,
            activeSpeakerSinkId: activeSinkId,
            activeSpeakerLabel: sinkMatch ? sinkMatch.label : "(unknown)",
            audioInputs: inputs,
            audioOutputs: outputs
        });
    };

    if (navigator.mediaDevices && navigator.mediaDevices.enumerateDevices) {
        navigator.mediaDevices.enumerateDevices().then(dump).catch(() => dump([]));
    } else {
        dump([]);
    }
}

function applyRingVolume() {
    const saved = parseFloat(localStorage.getItem("phone_ring_volume"));
    const vol = isNaN(saved) ? 1 : Math.min(1, Math.max(0, saved));
    ringerAudio.volume = vol;
    ringbackAudio.volume = vol;
}

function openPhoneSettingsModal() {
    UIHelper.openOverlayModal("phoneSettingsModal");
    populatePhoneDeviceSelects();
}

function closePhoneSettingsModal() {
    UIHelper.closeOverlayModal("phoneSettingsModal");
}

function populatePhoneDeviceSelects() {
    const micSelects = [document.getElementById("phone_mic_select"), document.getElementById("my_phone_mic_select")].filter(Boolean);
    const spkSelects = [document.getElementById("phone_speaker_select"), document.getElementById("my_phone_speaker_select")].filter(Boolean);
    const ringerSelects = [document.getElementById("phone_ringer_select"), document.getElementById("my_phone_ringer_select")].filter(Boolean);
    const ringerWrappers = [document.getElementById("phone_ringer_select_wrapper"), document.getElementById("my_phone_ringer_select_wrapper")].filter(Boolean);
    const spkWrapper = document.getElementById("phone_speaker_select_wrapper");
    const spkUnsupported = document.getElementById("phone_speaker_unsupported");
    const speakerSupported = isSpeakerSelectionSupported();

    if (spkWrapper) spkWrapper.style.display = speakerSupported ? "" : "none";
    if (spkUnsupported) spkUnsupported.style.display = speakerSupported ? "none" : "";
    ringerWrappers.forEach(w => w.style.display = speakerSupported ? "" : "none");
    const ringerFallbackHtml = '<option value="">' + __('js.phone.ringer_same_as_speaker') + '</option>';

    const volSlider = document.getElementById("phone_ring_volume_slider");
    if (volSlider) {
        const savedVol = parseFloat(localStorage.getItem("phone_ring_volume"));
        volSlider.value = isNaN(savedVol) ? 100 : Math.round(savedVol * 100);
    }
    const myVolSlider = document.getElementById("my_phone_ring_slider");
    const myVolLabel = document.getElementById("my-phone-vol-label");
    if (myVolSlider) {
        const savedVol = parseFloat(localStorage.getItem("phone_ring_volume"));
        const pct = isNaN(savedVol) ? 100 : Math.round(savedVol * 100);
        myVolSlider.value = pct;
        if (myVolLabel) myVolLabel.textContent = pct + "%";
    }

    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
        micSelects.forEach(s => s.innerHTML = '<option value="default">' + __('js.phone.system_default') + '</option>');
        spkSelects.forEach(s => s.innerHTML = '<option value="default">' + __('js.phone.system_default') + '</option>');
        ringerSelects.forEach(s => s.innerHTML = ringerFallbackHtml);
        return;
    }

    const applyDevices = (devices) => {
        _hasCommMicDevice = devices.some(d => d.kind === "audioinput" && d.deviceId === "communications");
        const savedMic = localStorage.getItem("phone_mic_device_id") || "default";
        const savedSpk = localStorage.getItem("phone_speaker_device_id") || "default";
        const savedRinger = localStorage.getItem("phone_ringer_device_id") || "";

        if (micSelects.length > 0) {
            let html = '<option value="default"' + (savedMic === "default" ? " selected" : "") + '>' + __('js.phone.system_default') + '</option>';
            let micIdx = 1;
            devices.filter(d => d.kind === "audioinput" && d.deviceId !== "default").forEach(d => {
                const label = d.label || (__('js.phone.mic_prefix') + (micIdx++));
                html += '<option value="' + escapeHtml(d.deviceId) + '"' + (d.deviceId === savedMic ? " selected" : "") + '>' + escapeHtml(label) + '</option>';
            });
            micSelects.forEach(s => s.innerHTML = html);
        }

        if (spkSelects.length > 0) {
            let html = '<option value="default"' + (savedSpk === "default" ? " selected" : "") + '>' + __('js.phone.system_default') + '</option>';
            let spkIdx = 1;
            devices.filter(d => d.kind === "audiooutput" && d.deviceId !== "default").forEach(d => {
                const label = d.label || (__("js.phone.speaker") + " " + (spkIdx++));
                html += '<option value="' + escapeHtml(d.deviceId) + '"' + (d.deviceId === savedSpk ? " selected" : "") + '>' + escapeHtml(label) + '</option>';
            });
            spkSelects.forEach(s => s.innerHTML = html);
        }

        if (ringerSelects.length > 0) {
            let html = '<option value=""' + (savedRinger === "" ? " selected" : "") + '>' + __('js.phone.ringer_same_as_speaker') + '</option>';
            html += '<option value="default"' + (savedRinger === "default" ? " selected" : "") + '>' + __('js.phone.system_default') + '</option>';
            let ringerIdx = 1;
            devices.filter(d => d.kind === "audiooutput" && d.deviceId !== "default").forEach(d => {
                const label = d.label || (__("js.phone.speaker") + " " + (ringerIdx++));
                html += '<option value="' + escapeHtml(d.deviceId) + '"' + (d.deviceId === savedRinger ? " selected" : "") + '>' + escapeHtml(label) + '</option>';
            });
            ringerSelects.forEach(s => s.innerHTML = html);
        }
    };

    navigator.mediaDevices.enumerateDevices().then(devices => {
        const hasLabels = devices.some(d => (d.kind === "audioinput" || d.kind === "audiooutput") && d.label);
        if (hasLabels) {
            applyDevices(devices);
        } else if (navigator.mediaDevices.getUserMedia) {
            navigator.mediaDevices.getUserMedia({ audio: true }).then(stream => {
                stream.getTracks().forEach(t => t.stop());
                return navigator.mediaDevices.enumerateDevices();
            }).catch(() => navigator.mediaDevices.enumerateDevices())
            .then(applyDevices);
        } else {
            applyDevices(devices);
        }
    }).catch(err => {
        console.warn("Could not get the device list:", err);
        micSelects.forEach(s => s.innerHTML = '<option value="default">' + __('js.phone.system_default') + '</option>');
        spkSelects.forEach(s => s.innerHTML = '<option value="default">' + __('js.phone.system_default') + '</option>');
        ringerSelects.forEach(s => s.innerHTML = ringerFallbackHtml);
    });
}

function savePhoneMicDevice(val) {
    localStorage.setItem("phone_mic_device_id", val);
    const m1 = document.getElementById("phone_mic_select");
    const m2 = document.getElementById("my_phone_mic_select");
    if (m1 && m1.value !== val) m1.value = val;
    if (m2 && m2.value !== val) m2.value = val;
    // If a call is active, swap the outbound audio track immediately so the user
    // does not have to hang up and redial for the new microphone to take effect.
    const sess = (typeof headerJsSipSession !== "undefined") ? headerJsSipSession : null;
    if (sess && !sess.isEnded() && sess.connection && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
        const sender = sess.connection.getSenders().find(s => s.track && s.track.kind === "audio");
        if (sender && typeof sender.replaceTrack === "function") {
            let acquiredTrack = null;
            navigator.mediaDevices.getUserMedia({ audio: getPreferredMicConstraint(), video: false })
                .then(stream => {
                    const newTrack = stream.getAudioTracks()[0];
                    if (!newTrack) {
                        stream.getTracks().forEach(t => t.stop());
                        throw new Error("No audio track available");
                    }
                    acquiredTrack = newTrack;
                    if (sess.isEnded() || headerJsSipSession !== sess) {
                        newTrack.stop();
                        if (window.notify) window.notify.success(__('js.phone.mic_saved'));
                        return;
                    }
                    const oldTrack = sender.track;
                    newTrack.enabled = oldTrack ? oldTrack.enabled : true;
                    return sender.replaceTrack(newTrack).then(() => {
                        if (sess._localMediaStream) {
                            try {
                                if (oldTrack && typeof sess._localMediaStream.removeTrack === "function") {
                                    sess._localMediaStream.removeTrack(oldTrack);
                                }
                                if (typeof sess._localMediaStream.addTrack === "function") {
                                    sess._localMediaStream.addTrack(newTrack);
                                }
                            } catch (e) {}
                        }
                        if (oldTrack && oldTrack !== newTrack) {
                            try { oldTrack.stop(); } catch (e) {}
                        }
                        logActivePhoneAudioDevices("mic-switched", sess);
                        if (window.notify) window.notify.success(__('js.phone.mic_saved'));
                    });
                })
                .catch(err => {
                    if (acquiredTrack) {
                        try { acquiredTrack.stop(); } catch (e) {}
                    }
                    console.warn("Could not switch active call microphone:", err);
                    if (window.notify) {
                        window.notify.error(__('js.common.error_occurred') + ((err && err.message) ? err.message : ''));
                    }
                });
            return;
        }
    }
    if (window.notify) window.notify.success(__('js.phone.mic_saved'));
}

function savePhoneSpeakerDevice(val) {
    localStorage.setItem("phone_speaker_device_id", val);
    const s1 = document.getElementById("phone_speaker_select");
    const s2 = document.getElementById("my_phone_speaker_select");
    if (s1 && s1.value !== val) s1.value = val;
    if (s2 && s2.value !== val) s2.value = val;
    applySavedSpeakerDevice();
    if (window.notify) window.notify.success(__('js.phone.speaker_saved'));
}

function savePhoneRingerDevice(val) {
    localStorage.setItem("phone_ringer_device_id", val || "");
    const r1 = document.getElementById("phone_ringer_select");
    const r2 = document.getElementById("my_phone_ringer_select");
    if (r1 && r1.value !== val) r1.value = val;
    if (r2 && r2.value !== val) r2.value = val;
    applySavedSpeakerDevice();
    if (window.notify) window.notify.success(__('js.phone.ringer_saved'));
}

function savePhoneRingVolume(val) {
    const vol = Math.min(100, Math.max(0, parseInt(val, 10) || 0)) / 100;
    localStorage.setItem("phone_ring_volume", String(vol));
    applyRingVolume();
    const v1 = document.getElementById("phone_ring_volume_slider");
    const v2 = document.getElementById("my_phone_ring_slider");
    const pct = Math.round(vol * 100);
    if (v1 && parseInt(v1.value, 10) !== pct) v1.value = pct;
    if (v2 && parseInt(v2.value, 10) !== pct) v2.value = pct;
    const lbl = document.getElementById("my-phone-vol-label");
    if (lbl) lbl.textContent = pct + "%";
}

let _activeTestAudio = null;
let _activeTestAudioTimer = null;

function stopActiveTestAudio() {
    clearTimeout(_activeTestAudioTimer);
    _activeTestAudioTimer = null;
    if (_activeTestAudio) {
        try {
            _activeTestAudio.pause();
            _activeTestAudio.currentTime = 0;
        } catch (e) {}
        _activeTestAudio = null;
    }
}

function testPhoneSpeaker() {
    stopActiveTestAudio();
    const spkSelect = document.getElementById("phone_speaker_select") || document.getElementById("my_phone_speaker_select");
    const savedId = (spkSelect && spkSelect.value) ? spkSelect.value : (localStorage.getItem("phone_speaker_device_id") || "default");
    const testAudio = new Audio(window.WEBRTC_RING_OUTGOING_URL || "/assets/sounds/ring1.mp3");
    _activeTestAudio = testAudio;
    const saved = parseFloat(localStorage.getItem("phone_ring_volume"));
    testAudio.volume = isNaN(saved) ? 1 : Math.min(1, Math.max(0, saved));
    setAudioSink(testAudio, savedId, "test speaker").then(() => {
        if (_activeTestAudio !== testAudio) return;
        testAudio.play().catch(() => {});
    });
}

function testPhoneRinger() {
    stopActiveTestAudio();
    const ringerSelect = document.getElementById("phone_ringer_select") || document.getElementById("my_phone_ringer_select");
    const selected = ringerSelect ? ringerSelect.value : (localStorage.getItem("phone_ringer_device_id") || "");
    const deviceId = selected ? selected : (localStorage.getItem("phone_speaker_device_id") || "default");
    const testAudio = new Audio(window.WEBRTC_RING_INCOMING_URL || "/assets/sounds/ringtone.mp3");
    _activeTestAudio = testAudio;
    const saved = parseFloat(localStorage.getItem("phone_ring_volume"));
    testAudio.volume = isNaN(saved) ? 1 : Math.min(1, Math.max(0, saved));
    setAudioSink(testAudio, deviceId, "test ringer").then(() => {
        if (_activeTestAudio !== testAudio) return;
        testAudio.play().catch(() => {});
        _activeTestAudioTimer = setTimeout(() => {
            if (_activeTestAudio === testAudio) stopActiveTestAudio();
        }, 4000);
    });
}

