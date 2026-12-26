/**
 * Persistent Header WebRTC Softphone — DOM, Keypad, Break Status & Bootstrap Orchestrator
 * Depends on header_phone_sip.js (layer 1) and header_phone_call.js (layer 2).
 * AI PBX — PBX, fax & call center portal
 */

// =========================================================================
// 1. PHONE MODE & BREAK STATUS MANAGEMENT
// =========================================================================

function getActivePhoneModes() {
    if (Array.isArray(window.USER_PHONE_MODES) && window.USER_PHONE_MODES.length > 0) {
        return window.USER_PHONE_MODES;
    }
    const raw = (window.ALLOWED_PHONE_MODE || 'both').trim();
    if (raw === 'both') return ['web', 'mobil', 'sip', 'video'];
    if (raw === 'webrtc_only') return ['web', 'mobil', 'video'];
    if (raw === 'sip_only') return ['sip'];
    return raw.split(',').map(s => s.trim());
}

function setHeaderPhoneMode(mode) {
    const modes = getActivePhoneModes();
    const hasWeb = modes.includes('web');
    const hasSip = modes.includes('sip');

    if (hasWeb && !hasSip) {
        mode = "webrtc";
    } else if (hasSip && !hasWeb) {
        mode = "sip";
    }
    localStorage.setItem("phone_mode", mode);
    updateHeaderPhoneModeUI();
    if (window.notify) {
        window.notify.success(mode === "sip" ? __('js.phone.mode_sip') : __('js.phone.mode_webrtc'));
    }
}

function updateHeaderPhoneModeUI() {
    let mode = localStorage.getItem("phone_mode") || "webrtc";
    const modes = getActivePhoneModes();
    const hasWeb = modes.includes('web');
    const hasSip = modes.includes('sip');

    if (hasWeb && !hasSip) {
        mode = "webrtc";
    } else if (hasSip && !hasWeb) {
        mode = "sip";
    }

    const btnWeb = document.getElementById("header-mode-webrtc");
    const btnSip = document.getElementById("header-mode-sip");

    if (btnWeb && btnSip) {
        if (mode === "sip") {
            btnWeb.style.background = "transparent";
            btnWeb.style.color = "var(--text-muted)";
            btnSip.style.background = "var(--secondary)";
            btnSip.style.color = "#ffffff";
        } else {
            btnWeb.style.background = "var(--primary)";
            btnWeb.style.color = "var(--btn-primary-text, var(--text-inverse, #ffffff))";
            btnSip.style.background = "transparent";
            btnSip.style.color = "var(--text-muted)";
        }
    }
    const canVideo = headerCanPlaceVideoCall();
    const topbarVideoBtn = document.getElementById("header-video-call-btn");
    if (topbarVideoBtn) {
        topbarVideoBtn.style.display = (canVideo && typeof headerSipRegistered !== "undefined" && headerSipRegistered) ? "" : "none";
    }
    syncHeaderDrawerCallButtons(headerEffectiveCallState() || headerPhoneCurrentState);
}

function getHeaderBreakDisplayLabel(selectEl, rawReason, explicitLabel) {
    if (explicitLabel) return explicitLabel;
    if (selectEl && rawReason) {
        const opts = selectEl.options || [];
        for (let i = 0; i < opts.length; i++) {
            if (opts[i].value === rawReason) {
                return String(opts[i].textContent || rawReason).replace(/^\S+\s+/, "");
            }
        }
    }
    return rawReason;
}

function handleHeaderBreakChange(reason) {
    if (!reason || reason === "") {
        UIHelper.ccPost('unpause')
        .then(data => {
            if (data.success) {
                if (window.notify) window.notify.success(__('js.phone.break_end'));
                if (typeof refreshAgentState === "function") refreshAgentState();
            } else {
                if (window.notify) window.notify.error(data.error || __('js.phone.err_break_end'));
            }
            syncHeaderBreakStatus();
        })
        .catch(() => {
            if (window.notify) window.notify.error(__('js.phone.err_break_end_conn'));
            syncHeaderBreakStatus();
        });
    } else {
        const selectEl = document.getElementById("header-break-select");
        UIHelper.ccPost('pause', { reason: reason })
        .then(data => {
            if (data.success) {
                const label = getHeaderBreakDisplayLabel(selectEl, reason, data.reason_label || "");
                if (window.notify) window.notify.warning(__("js.phone.break_started", label));
                if (typeof refreshAgentState === "function") refreshAgentState();
            } else {
                if (window.notify) window.notify.error(data.error || __('js.phone.err_break'));
            }
            syncHeaderBreakStatus();
        })
        .catch(() => {
            if (window.notify) window.notify.error(__('js.phone.err_break_conn'));
            syncHeaderBreakStatus();
        });
    }
}

var _syncHeaderBreakStatusInFlight = false;
var _syncHeaderBreakStatusQueued = false;
var _headerBreakStatusHealthy = false;

/** The pill shows the chosen option's icon and name (only the icon on a phone). */
function showHeaderBreak(selectEl, paused, reason, label) {
    const opt = selectEl.options[selectEl.selectedIndex];
    const known = opt && (!paused || opt.value === reason);
    const emoji = document.getElementById("header-break-emoji");
    const text = document.getElementById("header-break-text");
    const pill = document.getElementById("header-break-pill");
    if (emoji) emoji.textContent = known ? (opt.dataset.emoji || "⏸️") : "⏸️";
    if (text) text.textContent = known ? opt.textContent.replace(/^\S+\s+/, "") : (label || reason);
    if (pill) pill.classList.toggle("is-paused", paused);
}

function updateHeaderBreakStatus(data) {
    const selectEl = document.getElementById("header-break-select");
    if (!selectEl) return;
    const reason = data.is_paused && data.pause_reason ? data.pause_reason : "";
    const label = data.is_paused && data.pause_reason_label ? data.pause_reason_label : "";
    selectEl.value = reason;
    showHeaderBreak(selectEl, !!data.is_paused, reason, label);
}

function syncHeaderBreakStatus() {
    if (!window.IS_CC_AGENT || !document.getElementById("header-break-select") ||
        document.hidden) return;
    if (document.getElementById('agent-queues-list')) return;
    if (_syncHeaderBreakStatusInFlight) {
        _syncHeaderBreakStatusQueued = true;
        return;
    }
    _syncHeaderBreakStatusInFlight = true;
    UIHelper.ccGet('break_status')
        .then(data => {
            _headerBreakStatusHealthy = !!data.success;
            if (data.success && !document.getElementById('agent-queues-list')) updateHeaderBreakStatus(data);
        })
        .catch(() => { _headerBreakStatusHealthy = false; })
        .finally(() => {
            _syncHeaderBreakStatusInFlight = false;
            if (_syncHeaderBreakStatusQueued) {
                _syncHeaderBreakStatusQueued = false;
                syncHeaderBreakStatus();
            }
        });
}

function syncAgentAutoLogin() {
    if (window.IS_CC_AGENT) {
        if (sessionStorage.getItem('cc_agent_manual_logout') === '1') {
            return;
        }
        UIHelper.ccPost('auto_login', { last_queues: '[]' }).catch(() => {});
    }
}

// =========================================================================
// 2. SOFTPHONE DRAWER & DTMF KEYPAD
// =========================================================================

function toggleHeaderSoftphoneDrawer() {
    const drawer = document.getElementById("headerSoftphoneDrawer");
    if (drawer) {
        const opening = drawer.style.display !== "flex";
        drawer.style.display = opening ? "flex" : "none";
        if (opening) {
            syncHeaderDrawerCallButtons(headerEffectiveCallState() || headerPhoneCurrentState);
        }
    }
}

function closeHeaderSoftphoneDrawer() {
    const drawer = document.getElementById("headerSoftphoneDrawer");
    if (drawer) {
        drawer.style.display = "none";
    }
}

function headerPhonePressKey(digit) {
    const input = document.getElementById("header-quick-dial-input");
    if (input && !headerJsSipSession) {
        headerPhoneDigits = String(input.value || "") + digit;
    } else {
        headerPhoneDigits += digit;
    }
    const display = document.getElementById("header-phone-display");
    if (display) display.value = headerPhoneDigits;
    if (input) input.value = headerPhoneDigits;

    if (headerJsSipSession && typeof headerJsSipSession.sendDTMF === "function") {
        try {
            headerJsSipSession.sendDTMF(digit);
        } catch (e) {}
    }
}

var headerPhoneCurrentState = "ready";

function headerCanPlaceVideoCall() {
    if (typeof headerVideoAllowed === "function") {
        return !!headerVideoAllowed();
    }
    const mode = (typeof localStorage !== "undefined" && localStorage.getItem("phone_mode")) || "webrtc";
    return !!(window.VIDEO_CALLS && window.VIDEO_CALLS.enabled) && mode !== "sip";
}

function syncHeaderDrawerCallButtons(state) {
    const isInCallState = HEADER_PHONE_CALL_STATES.includes(state);
    const drawerCallBtn = document.getElementById("header-phone-drawer-call")
        || (typeof document.querySelector === "function" ? document.querySelector(".header-phone-drawer-call") : null);
    if (drawerCallBtn) {
        drawerCallBtn.style.display = isInCallState ? "none" : "";
    }
    const drawerVideoBtn = document.getElementById("header-phone-drawer-video-call");
    if (drawerVideoBtn) {
        drawerVideoBtn.style.display = (!isInCallState && headerCanPlaceVideoCall()) ? "" : "none";
    }
}

function headerPhoneDrawerCall(withVideo) {
    const hasActiveSession = !!(headerJsSipSession && (typeof headerJsSipSession.isEnded !== "function" || !headerJsSipSession.isEnded()));
    if (hasActiveSession || headerCallInProgress || HEADER_PHONE_CALL_STATES.includes(headerPhoneCurrentState)) {
        return;
    }
    const input = document.getElementById("header-quick-dial-input");
    const display = document.getElementById("header-phone-display");
    const target = (input && input.value.trim()) ? input.value.trim() : (display ? display.value.trim() : String(headerPhoneDigits || "").trim());
    if (!target) {
        if (window.notify) window.notify.warning(__('js.phone.enter_number'));
        return;
    }
    if (input && !input.value.trim()) input.value = target;
    if (typeof headerQuickDialCall === "function") {
        const wantVideo = withVideo === true && headerCanPlaceVideoCall();
        headerQuickDialCall(wantVideo);
        closeHeaderSoftphoneDrawer();
    }
}

function headerPhoneClear() {
    headerPhoneDigits = "";
    const display = document.getElementById("header-phone-display");
    if (display) display.value = "";
    const input = document.getElementById("header-quick-dial-input");
    if (input) input.value = "";
}

// =========================================================================
// 3. INCOMING CALL BANNER, CALLER CARD & STATUS UI
// =========================================================================

function showIncomingCallBanner(caller, isVideo) {
    let banner = document.getElementById("globalIncomingCallBanner");
    if (!banner) {
        banner = document.createElement("div");
        banner.id = "globalIncomingCallBanner";
        document.body.appendChild(banner);
    }
    const safeCaller = escapeHtml(caller || __("js.phone.pbx_call"));
    banner.innerHTML = `
        <div class="u-d-flex u-ai-center u-gap-12">
            <div class="header-btn-pulse header-incoming-icon">
                <i class="fas fa-phone-volume"></i>
            </div>
            <div class="u-flex-1 u-of-hidden">
                <div class="header-incoming-kind">${isVideo ? '<i class="fas fa-video"></i> ' + __("js.phone.incoming_video") : __("js.phone.st_incoming")}</div>
                <div class="header-incoming-caller">${safeCaller}</div>
                <div id="incomingCallContact" class="u-fs-12 u-muted"></div>
            </div>
        </div>
        <div class="u-d-flex u-gap-10 u-mt-4">
            ${isVideo ? `<button type="button" class="btn btn-primary header-incoming-action" onclick="headerPhoneAnswerCall(true)">
                <i class="fas fa-video"></i> ${__("js.phone.answer_video")}
            </button>` : ""}
            <button type="button" class="btn btn-success header-incoming-action" onclick="headerPhoneAnswerCall()">
                <i class="fas fa-phone"></i> ${__("js.phone.answer")}
            </button>
            <button type="button" class="btn btn-danger header-incoming-action" onclick="headerPhoneRejectCall()">
                <i class="fas fa-phone-slash"></i> ${__("js.phone.reject")}
            </button>
        </div>
    `;
    banner.style.display = "flex";
}

/**
 * The caller card: the number, the company and a link to the address book under the name
 * on the ringing banner (outside numbers only).
 */
function headerCallerCard(number, shown, seq) {
    const digits = String(number || '').replace(/\D/g, '');
    if (digits.length < 5) return;
    fetch('/api/contact_lookup.php?number=' + encodeURIComponent(number), { credentials: 'same-origin' })
        .then(r => r.ok ? r.json() : null)
        .then(res => {
            const el = document.getElementById('incomingCallContact');
            if (!res || !el || seq !== _headerCallerCardSeq || window.CURRENT_INCOMING_CALLER !== shown) return;
            const c = res.contact;
            const parts = [];
            if (c && c.display_name && !String(shown || '').includes(c.display_name)) {
                parts.push(escapeHtml(c.display_name));
            }
            parts.push(escapeHtml(number));
            if (c && c.company && !String(shown || '').includes(c.company)) parts.push(escapeHtml(c.company));
            let link = '';
            const extUrl = (c && c.external_url && typeof window.safeHttpUrl === 'function')
                ? window.safeHttpUrl(c.external_url)
                : '';
            if (extUrl) {
                link = `<a href="${escapeHtml(extUrl)}" target="_blank" rel="noopener noreferrer" class="u-fs-11"><i class="fas fa-arrow-up-right-from-square"></i> ${__('js.phone.contact_open')}</a>`;
            } else if (c && res.can_access !== false) {
                link = `<a href="/phonebook" class="u-fs-11"><i class="fas fa-address-book"></i> ${__('js.phone.contact_open')}</a>`;
            } else if (!c && res.can_add) {
                link = `<a href="/phonebook?add=${encodeURIComponent(number)}" class="u-fs-11"><i class="fas fa-user-plus"></i> ${__('js.phone.contact_save')}</a>`;
            }
            el.innerHTML = parts.join(' · ') + (link ? ' &nbsp; ' + link : '');
        })
        .catch(() => {});
}

function hideIncomingCallBanner() {
    _headerCallerCardSeq += 1;
    window.CURRENT_INCOMING_CALLER = null;
    const banner = document.getElementById("globalIncomingCallBanner");
    if (banner) {
        banner.style.display = "none";
    }
}

const HEADER_PHONE_CALL_STATES = ["incoming", "calling", "ringing", "in_call", "in_call_pbx"];
var headerCallConnectedAt = null;
var headerCallTimerInterval = null;

function formatHeaderCallDuration(totalSeconds) {
    const sec = Math.max(0, Math.floor(Number(totalSeconds) || 0));
    const hrs = Math.floor(sec / 3600);
    const mins = Math.floor((sec % 3600) / 60);
    const rem = sec % 60;
    const pad = (n) => String(n).padStart(2, "0");
    return hrs > 0 ? (pad(hrs) + ":" + pad(mins) + ":" + pad(rem)) : (pad(mins) + ":" + pad(rem));
}
window.formatHeaderCallDuration = formatHeaderCallDuration;

function updateHeaderCallTimerDisplay() {
    const el = document.getElementById("header-call-timer");
    if (!el) return;
    if (headerCallConnectedAt !== null) {
        const elapsed = Math.max(0, Math.floor((Date.now() - headerCallConnectedAt) / 1000));
        el.textContent = formatHeaderCallDuration(elapsed);
        if (el.classList) el.classList.add("is-live");
    } else {
        el.textContent = "00:00";
        if (el.classList) el.classList.remove("is-live");
    }
}

function startHeaderCallTimer() {
    if (headerCallConnectedAt === null) {
        headerCallConnectedAt = Date.now();
    }
    updateHeaderCallTimerDisplay();
    if (!headerCallTimerInterval) {
        headerCallTimerInterval = setInterval(updateHeaderCallTimerDisplay, 1000);
    }
}

function stopHeaderCallTimer() {
    if (headerCallTimerInterval) {
        clearInterval(headerCallTimerInterval);
        headerCallTimerInterval = null;
    }
    headerCallConnectedAt = null;
    updateHeaderCallTimerDisplay();
}

function headerHasLiveWebRtcSession() {
    const consulting = typeof headerConsult !== "undefined" && !!headerConsult;
    const liveSess = typeof headerJsSipSession !== "undefined" && !!headerJsSipSession
        && (typeof headerJsSipSession.isEnded !== "function" || !headerJsSipSession.isEnded());
    return consulting || liveSess;
}
window.headerHasLiveWebRtcSession = headerHasLiveWebRtcSession;

function headerHasActiveCall() {
    if (headerHasLiveWebRtcSession()) return true;
    if (typeof _headerCallRinging !== "undefined" && _headerCallRinging) return true;
    return headerPhoneCurrentState === "in_call_pbx";
}
window.headerHasActiveCall = headerHasActiveCall;

function headerEffectiveCallState() {
    if (typeof headerConsult !== "undefined" && headerConsult) return "in_call";
    if (typeof headerJsSipSession !== "undefined" && headerJsSipSession
        && (typeof headerJsSipSession.isEnded !== "function" || !headerJsSipSession.isEnded())) {
        if (typeof _headerCallRinging !== "undefined" && _headerCallRinging) return "incoming";
        if (typeof headerJsSipSession.isEstablished === "function" && headerJsSipSession.isEstablished()) return "in_call";
        if (HEADER_PHONE_CALL_STATES.includes(headerPhoneCurrentState)) return headerPhoneCurrentState;
        return headerJsSipSession.direction === "incoming" ? "incoming" : "calling";
    }
    if (headerPhoneCurrentState === "in_call_pbx") return "in_call_pbx";
    return null;
}

function applyHeaderCallControlsVisibility(state) {
    const idleCtrls = document.getElementById("header-idle-controls");
    const incomingCtrls = document.getElementById("header-incoming-controls");
    const activeCtrls = document.getElementById("header-active-controls");

    syncHeaderDrawerCallButtons(state);

    if (state === "incoming") {
        if (idleCtrls) idleCtrls.style.display = "none";
        if (incomingCtrls) incomingCtrls.style.display = "flex";
        if (activeCtrls) activeCtrls.style.display = "none";
    } else if (["calling", "ringing", "in_call", "in_call_pbx"].includes(state)) {
        if (idleCtrls) idleCtrls.style.display = "none";
        if (incomingCtrls) incomingCtrls.style.display = "none";
        if (activeCtrls) activeCtrls.style.display = "flex";
    } else {
        if (idleCtrls) idleCtrls.style.display = "flex";
        if (incomingCtrls) incomingCtrls.style.display = "none";
        if (activeCtrls) activeCtrls.style.display = "none";
    }
}

function syncHeaderCallControls() {
    const liveState = headerEffectiveCallState();
    if (!liveState) return;
    applyHeaderCallControlsVisibility(liveState);
    if (liveState === "in_call" || liveState === "in_call_pbx") {
        startHeaderCallTimer();
    } else {
        updateHeaderCallTimerDisplay();
    }
}
window.syncHeaderCallControls = syncHeaderCallControls;

// state: ready | connecting | offline | online | incoming | calling | ringing | in_call | in_call_pbx
function updateHeaderPhoneStatus(state, color, detail) {
    const myPhoneWebrtc = document.getElementById("my-phone-webrtc-text");
    const myPhoneWebrtcPill = document.getElementById("my-phone-webrtc-pill");
    if (myPhoneWebrtc || myPhoneWebrtcPill) {
        let label = null;
        let statusCls = null;
        if (headerSipRegistered) {
            label = __("js.phone.online");
            statusCls = "status-success";
        } else if (state === "connecting") {
            label = __("js.phone.connecting");
            statusCls = "status-warning";
        } else if (state === "offline") {
            label = __("js.phone.offline");
            statusCls = "status-danger";
        }
        if (label !== null) {
            if (myPhoneWebrtc) {
                myPhoneWebrtc.textContent = label;
            }
            if (myPhoneWebrtcPill) {
                myPhoneWebrtcPill.classList.remove("status-success", "status-warning", "status-danger", "status-info", "status-muted");
                myPhoneWebrtcPill.classList.add(statusCls);
                const tipText = "WebRTC: " + label;
                myPhoneWebrtcPill.setAttribute("data-tip", tipText);
                myPhoneWebrtcPill.setAttribute("aria-label", tipText);
            }
        }
    }

    const isCallState = HEADER_PHONE_CALL_STATES.includes(state);
    // Never let background SIP re-registration or WebSocket reconnect events
    // overwrite active call controls while a call is still in progress (#264).
    if (!isCallState && headerHasActiveCall()) {
        syncHeaderCallControls();
        return;
    }

    headerPhoneCurrentState = state;
    const text = __("js.phone.st_" + state) + (detail ? ": " + detail : "");
    const stateEl = document.getElementById("header-phone-state");
    if (stateEl) {
        stateEl.textContent = text;
        stateEl.style.color = color;
    }

    const textEl = document.getElementById("header-status-text");
    const dotEl = document.getElementById("header-status-dot");
    const pillEl = document.getElementById("header-phone-status-pill");

    const ext = window.CURRENT_USER_EXT || "3000";
    if (textEl) textEl.textContent = ext;
    if (dotEl) dotEl.style.background = color || "var(--text-muted)";
    if (pillEl) {
        pillEl.style.borderColor = color ? color : "var(--border-color)";
        pillEl.title = __("js.phone.status") + ": " + text;
    }

    applyHeaderCallControlsVisibility(state);

    if (state === "in_call" || state === "in_call_pbx") {
        startHeaderCallTimer();
    } else if (state === "calling" || state === "ringing") {
        updateHeaderCallTimerDisplay();
    } else if (!isCallState) {
        stopHeaderCallTimer();
    }
}

function headerPhoneResetUI() {
    if (typeof headerStopLocalAudioTracks === "function") {
        headerStopLocalAudioTracks(headerJsSipSession);
    }
    const remoteAudio = document.getElementById("globalRemoteAudio");
    if (remoteAudio) {
        try {
            if (remoteAudio.srcObject && typeof remoteAudio.srcObject.getTracks === "function") {
                remoteAudio.srcObject.getTracks().forEach(t => { try { t.stop(); } catch (_) {} });
            }
            remoteAudio.srcObject = null;
            if (typeof remoteAudio.pause === "function") remoteAudio.pause();
        } catch (_) {}
    }
    headerJsSipSession = null;
    if (typeof headerConsultClear === "function") headerConsultClear();
    if (typeof headerSetHoldBusy === "function") headerSetHoldBusy(false);
    if (typeof headerPhoneCallStateChanged === "function") setTimeout(headerPhoneCallStateChanged, 0);
    if (typeof headerHideVideo === "function") headerHideVideo();
    headerIncomingVideo = false;
    const answerVideoBtn = document.getElementById("header-answer-video-btn");
    if (answerVideoBtn) answerVideoBtn.style.display = "none";
    headerIsOnHold = false;
    _headerCallRinging = false;
    headerPhoneCurrentState = "ready";
    stopHeaderCallTimer();
    if (typeof stopRingtone === "function") stopRingtone();
    if (typeof stopRingback === "function") stopRingback();
    if (typeof clearDesktopNotification === "function") clearDesktopNotification();
    if (typeof stopTitleBlink === "function") stopTitleBlink();
    hideIncomingCallBanner();
    if (typeof updateHoldButtonUI === "function") updateHoldButtonUI(false);
    updateHeaderPhoneStatus(headerSipRegistered ? "online" : "ready", headerSipRegistered ? "var(--success)" : "var(--text-muted)");
    headerPhoneClear();
}

// =========================================================================
// 4. BOOTSTRAP & OUTSIDE-CLICK DROPDOWN DISMISSAL
// =========================================================================

document.addEventListener("DOMContentLoaded", () => {
    updateHeaderPhoneModeUI();
    const breakPill = document.getElementById('header-break-pill');
    if (window.IS_CC_AGENT && breakPill) {
        document.addEventListener('cc:break-status', event => updateHeaderBreakStatus(event.detail));
        const live = UIHelper.watchCcLive(breakPill, syncHeaderBreakStatus, 'agent_revision');
        syncHeaderBreakStatus();
        setInterval(() => { if (!live() || !_headerBreakStatusHealthy) syncHeaderBreakStatus(); }, 15000);
        document.addEventListener('visibilitychange', syncHeaderBreakStatus);
        document.addEventListener('spa:pageLoaded', syncHeaderBreakStatus);
    }
    document.addEventListener('spa:pageLoaded', syncHeaderCallControls);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) syncHeaderCallControls();
    });
    initHeaderWebRTCPhone();
    applyRingVolume();
    applySavedSpeakerDevice();
    syncAgentAutoLogin();
});

window.addEventListener("beforeunload", function(e) {
    if (headerHasLiveWebRtcSession()) {
        e.preventDefault();
        e.returnValue = "";
    }
});

document.addEventListener("click", function(e) {
    const wrapper = document.querySelector(".header-quick-dial-wrapper");
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    if (dropdown && wrapper && !wrapper.contains(e.target)) {
        if (typeof cancelHeaderQuickDialBookSearch === "function") cancelHeaderQuickDialBookSearch();
        dropdown.style.display = "none";
    }

    const userWrapper = document.querySelector(".user-profile-wrapper");
    const userDropdown = document.getElementById("userProfileDropdown");
    const userArrow = document.getElementById("user-dropdown-arrow");
    if (userDropdown && userWrapper && !userWrapper.contains(e.target)) {
        userDropdown.style.display = "none";
        if (userArrow) userArrow.style.transform = "rotate(0deg)";
    }
});
