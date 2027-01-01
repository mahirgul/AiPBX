/**
 * Header WebRTC Softphone — Call Control, Hold, Ringtone & Notification Layer
 * Depends on header_phone_sip.js (lower-triangular layer 2).
 */

// =========================================================================
// CALL CONTROL ACTIONS (ANSWER, REJECT, HANGUP, MAKE CALL, HOLD)
// =========================================================================

function headerPhoneAnswerCall(withVideo) {
    if (withVideo) {
        // No camera: answer with audio and say why.
        headerCameraAvailable().then((ok) => {
            if (!ok && window.notify) window.notify.warning(__("js.phone.no_camera"));
            headerPhoneAnswerCallNow(ok);
        });
        return;
    }
    headerPhoneAnswerCallNow(false);
}

function headerPhoneAnswerCallNow(withVideo) {
    const remoteAudio = document.getElementById("globalRemoteAudio");
    if (remoteAudio) {
        remoteAudio.play().catch(e => {});
    }

    if (!headerJsSipSession || headerJsSipSession.isEnded()) {
        if (window.notify) window.notify.warning(__('js.phone.no_call_to_answer'));
        headerPhoneResetUI();
        return;
    }

    stopRingtone();
    stopRingback();
    clearDesktopNotification();

    const options = {
        mediaConstraints: { audio: getPreferredMicConstraint(), video: withVideo ? headerVideoConstraint() : false },
        pcConfig: { iceServers: HEADER_PHONE_ICE_SERVERS },
        sessionTimersExpires: 120
    };

    if (typeof applySavedSpeakerDevice === "function") applySavedSpeakerDevice();
    if (typeof logActivePhoneAudioDevices === "function") logActivePhoneAudioDevices("incoming-answer-before", headerJsSipSession);

    try {
        headerJsSipSession.answer(options);
        updateHeaderPhoneStatus("in_call", "var(--success)");
        hideIncomingCallBanner();

        // Switch to /cc-agent ONLY when the user has cc_agent permission, is an agent,
        // and the incoming call came from a queue (X-AiPBX-Queue header).
        if (window.IS_CC_AGENT && window.CAN_VIEW_CC_AGENT && window.headerIncomingQueue && !window.location.pathname.startsWith('/cc-agent')) {
            if (typeof window.loadSPAPage === 'function') {
                window.loadSPAPage('/cc-agent', true);
            }
        }
    } catch (e) {
        console.error("JsSIP Answer error:", e);
        headerPhoneHangup();
    }
}

function headerPhoneRejectCall() {
    stopRingtone();
    stopRingback();
    clearDesktopNotification();

    if (headerJsSipSession && !headerJsSipSession.isEnded()) {
        try {
            headerJsSipSession.terminate({
                status_code: 486,
                reason_phrase: "Busy Here"
            });
        } catch (e) {}
    }
    headerPhoneHangup();
}

function headerPhoneHangup() {
    if (headerConsult) {
        headerConsultBack();
        return;
    }
    headerIsOnHold = false;
    _headerCallRinging = false;
    stopRingtone();
    stopRingback();
    clearDesktopNotification();
    stopTitleBlink();
    hideIncomingCallBanner();

    const sessToClean = headerJsSipSession;
    if (sessToClean) {
        if (typeof headerStopLocalAudioTracks === "function") {
            headerStopLocalAudioTracks(sessToClean);
        }
        if (!sessToClean.isEnded()) {
            try {
                sessToClean.terminate();
            } catch (e) {
                console.warn("JsSIP Hangup error:", e);
            }
        }
        if (typeof headerStopLocalAudioTracks === "function") {
            headerStopLocalAudioTracks(sessToClean);
        }
        headerJsSipSession = null;
    }

    // Parallel Server-Side AMI Hangup — in "SIP desk phone" (AMI Originate)
    // mode this is the ONLY signal telling the PBX the call ended.
    if (window.CAN_USE_AMI_CALL_CONTROL !== false) {
        UIHelper.ccPost('hangup').then(res => {
            if (!res || !res.success) {
                if (window.notify) window.notify.warning(__('js.phone.hangup_check'));
            }
        }).catch(err => {
            if (window.notify) window.notify.warning(__('js.phone.hangup_check'));
        });
    }

    // Clear and stop remote audio stream
    const remoteAudio = document.getElementById("globalRemoteAudio");
    if (remoteAudio) {
        try {
            if (remoteAudio.srcObject) {
                const stream = remoteAudio.srcObject;
                if (typeof stream.getTracks === "function") {
                    stream.getTracks().forEach(t => t.stop());
                }
                remoteAudio.srcObject = null;
            }
            remoteAudio.pause();
            remoteAudio.currentTime = 0;
        } catch(e) {}
    }

    headerPhoneResetUI();
}

// forceMode "webrtc" places the call from this browser whatever the saved phone mode
// (the web phone icon of a search result).
function headerPhoneMakeCall(withVideo, forceMode) {
    if (headerCallInProgress) return;
    withVideo = !!withVideo && headerVideoAllowed();

    const display = document.getElementById("header-phone-display");
    const input = document.getElementById("header-quick-dial-input");
    const target = (input && input.value.trim()) ? input.value.trim() : (display ? display.value.trim() : headerPhoneDigits);
    if (!target) {
        if (window.notify) window.notify.warning(__('js.phone.enter_number'));
        return;
    }

    headerCallInProgress = true;
    setTimeout(function () { headerCallInProgress = false; }, 3000);

    const phoneMode = forceMode || localStorage.getItem("phone_mode") || "webrtc";
    if (phoneMode === "sip") {
        headerPhoneMakeCallAMI(target);
        return;
    }

    if (headerJsSipUA && headerSipRegistered) {
        const sipTarget = String(target).replace(/[\r\n<>@"';\s]/g, "");
        if (!sipTarget) {
            headerCallInProgress = false;
            if (window.notify) window.notify.warning(__('js.phone.enter_number'));
            return;
        }
        if (typeof ensureFreshHeaderPhoneTurn === "function") {
            ensureFreshHeaderPhoneTurn();
        }
        const targetUri = "sip:" + sipTarget + "@" + window.location.hostname;
        updateHeaderPhoneStatus("calling", "var(--warning)");
        if (typeof applySavedSpeakerDevice === "function") applySavedSpeakerDevice();
        if (typeof logActivePhoneAudioDevices === "function") logActivePhoneAudioDevices("outgoing-call-before");
        try {
            const options = {
                mediaConstraints: { audio: getPreferredMicConstraint(), video: withVideo ? headerVideoConstraint() : false },
                pcConfig: { iceServers: HEADER_PHONE_ICE_SERVERS },
                sessionTimersExpires: 120,
                // Wire peerconnection listener via eventHandlers before call() runs.
                eventHandlers: {
                    peerconnection: (e) => attachPeerConnectionHandlers(e.peerconnection)
                }
            };
            headerJsSipSession = headerJsSipUA.call(targetUri, options);
            headerVideoPeer = target;
            if (withVideo) headerShowVideoPanel(target);
            if (window.notify) window.notify.success(__("js.phone.webrtc_calling", target));
        } catch (err) {
            console.error("JsSIP Call error, falling back to AMI:", err);
            headerPhoneMakeCallAMI(target);
        }
    } else {
        headerPhoneMakeCallAMI(target);
    }
}

// device: "" rings every device of the user's extension, "sip" only the desk phone,
// "mob" only the mobile app; the PBX calls the number once that device answers.
function headerPhoneMakeCallAMI(target, device) {
    if (window.CAN_USE_AMI_CALL_CONTROL === false) {
        if (window.notify) window.notify.error(__('js.phone.err_call_short'));
        return;
    }
    device = device === "sip" || device === "mob" ? device : "";
    updateHeaderPhoneStatus("calling", "var(--warning)");

    UIHelper.ccPost('originate', device ? { to: target, device } : { to: target })
    .then(data => {
        if (data.success) {
            updateHeaderPhoneStatus("in_call_pbx", "var(--success)");
            if (window.notify) {
                const key = device === "sip" ? "js.phone.ringing_desk" : device === "mob" ? "js.phone.ringing_app" : "js.phone.pbx_calling";
                window.notify.success(__(key, target));
            }
        } else {
            if (window.notify) {
                window.notify.error(data.error || __('js.phone.err_call_short'));
            }
            headerPhoneHangup();
        }
    })
    .catch(err => {
        console.error("Phone Originate Error:", err);
        if (window.notify) {
            window.notify.error(__('js.phone.err_call_server'));
        }
        headerPhoneHangup();
    });
}

let headerHoldBusy = false;
let headerHoldBusyTimer = null;

function headerSetHoldBusy(busy) {
    headerHoldBusy = !!busy;
    clearTimeout(headerHoldBusyTimer);
    // Safety net: never leave the button disabled when no event comes back.
    if (headerHoldBusy) headerHoldBusyTimer = setTimeout(() => headerSetHoldBusy(false), 5000);
    const holdBtn = document.getElementById("header-hold-btn");
    if (holdBtn) holdBtn.disabled = headerHoldBusy;
}

function headerPhoneToggleHold() {
    if (!headerJsSipSession || headerHoldBusy || headerConsult) return;
    // Lock until the transaction callback fires (plus a 5s safety timer) so UI state never drifts (#191).
    const wantHold = !headerIsOnHold;
    headerSetHoldBusy(true);
    let sent = false;
    const onDone = () => headerSetHoldBusy(false);
    try {
        sent = wantHold
            ? headerJsSipSession.hold({ useUpdate: true }, onDone)
            : headerJsSipSession.unhold({ useUpdate: true }, onDone);
    } catch (e) {}
    if (sent === false) {
        headerSetHoldBusy(false);
        return;
    }
    if (window.CAN_USE_AMI_CALL_CONTROL !== false) {
        UIHelper.ccPost('hold').catch(err => {});
    }
}

function updateHoldButtonUI(isOnHold) {
    const holdBtn = document.getElementById("header-hold-btn");
    const holdText = document.getElementById("header-hold-text");
    if (isOnHold) {
        if (holdText) holdText.textContent = __("js.phone.resume");
        if (holdBtn) {
            holdBtn.className = "topbar-btn btn-info";
            const icon = holdBtn.querySelector("i");
            if (icon) icon.className = "fas fa-play";
        }
    } else {
        if (holdText) holdText.textContent = __('js.phone.hold');
        if (holdBtn) {
            holdBtn.className = "topbar-btn btn-warning";
            const icon = holdBtn.querySelector("i");
            if (icon) icon.className = "fas fa-pause";
        }
    }
}

// For other pages (the operator panel on the agent page): is there an answered
// call that can be transferred now? "phone:callstate" is fired on the document
// whenever this may have changed.
function headerPhoneCanTransfer() {
    const consulting = typeof headerConsult !== "undefined" && !!headerConsult;
    return !!(headerJsSipSession && !headerJsSipSession.isEnded()
        && typeof headerJsSipSession.isEstablished === "function" && headerJsSipSession.isEstablished()
        && !consulting);
}
window.headerPhoneCanTransfer = headerPhoneCanTransfer;

// For other pages (the operator panel's call actions): the answered call in progress, or null.
// number/name are the other party as the web phone sees it; queue is the X-AiPBX-Queue header.
function headerPhoneCurrentCall() {
    const s = headerJsSipSession;
    if (!s || s.isEnded() || typeof s.isEstablished !== "function" || !s.isEstablished()) return null;
    const rid = s.remote_identity || null;
    const incoming = s.direction === "incoming";
    return {
        number: rid && rid.uri ? String(rid.uri.user || "") : "",
        name: rid ? String(rid.display_name || "") : "",
        direction: incoming ? "in" : "out",
        queue: incoming ? String(window.headerIncomingQueue || "") : "",
        connectedAt: typeof headerCallConnectedAt === "number" ? headerCallConnectedAt : null,
    };
}
window.headerPhoneCurrentCall = headerPhoneCurrentCall;

function headerPhoneCallStateChanged() {
    document.dispatchEvent(new CustomEvent("phone:callstate", { detail: { canTransfer: headerPhoneCanTransfer() } }));
}

// =========================================================================
// RINGTONE, RINGBACK, TITLE BLINK & DESKTOP NOTIFICATIONS
// =========================================================================

function playRingtone() {
    try {
        if (typeof _restoreRingerAfterUnlock === "function") {
            _restoreRingerAfterUnlock(false);
        }
        ringerAudio.currentTime = 0;
        const p = ringerAudio.play();
        if (p !== undefined) {
            p.catch(function(e) {});
        }
    } catch (e) {}
}

function stopRingtone() {
    try {
        ringerAudio.pause();
        ringerAudio.currentTime = 0;
    } catch (e) {}
}

function playRingback() {
    try {
        ringbackAudio.currentTime = 0;
        const p = ringbackAudio.play();
        if (p !== undefined) {
            p.catch(function(e) {});
        }
    } catch (e) {}
}

function stopRingback() {
    try {
        ringbackAudio.pause();
        ringbackAudio.currentTime = 0;
    } catch (e) {}
}

var _origDocTitle = document.title;
var _titleBlinkInterval = null;

function startTitleBlink(callerInfo) {
    if (_titleBlinkInterval) return;
    _origDocTitle = document.title;
    let toggle = false;
    _titleBlinkInterval = setInterval(() => {
        document.title = toggle ? "📞 " + __("js.phone.st_incoming") + ": " + (callerInfo || __("js.phone.pbx")) : "🔔 " + __("js.phone.call_coming");
        toggle = !toggle;
    }, 800);
}

function stopTitleBlink() {
    if (_titleBlinkInterval) {
        clearInterval(_titleBlinkInterval);
        _titleBlinkInterval = null;
        document.title = _origDocTitle;
    }
}

var _desktopNotifyTimer = null;

function isExtHandlingCallNotifications() {
    const ds = document.documentElement && document.documentElement.dataset;
    if (!ds) return false;
    const until = Number(ds.aipbxBrowserExtNoticesUntil || 0);
    if (until > Date.now()) return true;
    return ds.aipbxBrowserExtNotices === "1";
}

function showDesktopNotification(callerInfo) {
    if (!("Notification" in window) || Notification.permission !== "granted") return;
    // Do not show an OS/Chrome notification when the AiPBX tab is already active and in front of the user.
    if (!document.hidden && document.hasFocus()) return;
    // If the AiPBX Browser extension is active and handling call notifications (Answer/Decline),
    // skip the duplicate page notification.
    if (isExtHandlingCallNotifications()) return;
    clearTimeout(_desktopNotifyTimer);
    _desktopNotifyTimer = setTimeout(() => {
        _desktopNotifyTimer = null;
        if (!_headerCallRinging) return;
        if (!document.hidden && document.hasFocus()) return;
        if (isExtHandlingCallNotifications()) return;
        try {
            if (activeCallNotification) activeCallNotification.close();
            activeCallNotification = new Notification("📞 " + __("js.phone.st_incoming") + ": " + (callerInfo || __("js.phone.pbx_call")), {
                body: __("js.phone.click_to_answer"),
                icon: "/favicon.ico",
                tag: "aipbx-incoming-call",
                requireInteraction: true
            });
            activeCallNotification.onclick = function() {
                window.focus();
                headerPhoneAnswerCall();
                activeCallNotification.close();
            };
        } catch (e) {}
    }, 450);
}

function clearDesktopNotification() {
    clearTimeout(_desktopNotifyTimer);
    _desktopNotifyTimer = null;
    if (activeCallNotification) {
        try {
            activeCallNotification.close();
            activeCallNotification = null;
        } catch (e) {}
    }
    if ("serviceWorker" in navigator && navigator.serviceWorker.ready) {
        navigator.serviceWorker.ready.then((reg) => {
            if (typeof reg.getNotifications !== "function") return;
            return reg.getNotifications({ tag: "aipbx-incoming-call" }).then((list) => {
                list.forEach((n) => { try { n.close(); } catch (_) {} });
            });
        }).catch(() => {});
    }
}
