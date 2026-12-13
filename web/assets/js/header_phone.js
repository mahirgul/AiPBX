/**
 * Persistent Header WebRTC Softphone Engine (Powered by JsSIP)
 * Enables Direct WebRTC Calling over WSS (WebSocket) for all users/admins
 * AI PBX — PBX, fax & call center portal
 */

// Only TURNS (TLS/TCP, 5349) is used — plain STUN/TURN (UDP/plain TCP) was
// removed because the network edge filters it by protocol signature
// (see api/sip_credentials.php). Extra candidate attempts added delay, so the
// single path verified to work was kept.
var HEADER_PHONE_ICE_SERVERS = [];

// The TURN credential is valid for 1 HOUR (see api/sip_credentials.php:
// username = (time()+3600) + ":" + extension). It used to be fetched only
// once on page load and never refreshed. A call-center tab stays open for
// hours, so the credential expired and coturn rejected it:
//
//   check_stun_auth: Cannot find credentials of user <1789423958:19000>
//   ... error 401: Unauthorized
//   peer usage: rp=0, rb=0, sp=0, sb=0      <- ZERO packets from the relay
//
// Result: the media relay was never set up, the call stayed silent from
// start to end and Asterisk closed the channel with rtp_timeout. Measured on
// 2026-09-15: 19000's credential had expired 40 minutes before, 3002's 17.
//
// The credential is now refreshed periodically. The array is updated IN
// PLACE: pcConfig reads it on every call (headerPhoneMakeCall and answering
// an incoming call), so no extra request/delay is needed at call time.
var HEADER_PHONE_TURN_INDEX = -1;
var HEADER_PHONE_TURN_TIMER = null;
const HEADER_PHONE_TURN_REFRESH_MS = 30 * 60 * 1000; // 30 dk < 1 saatlik omur

function applyHeaderPhoneTurn(turn) {
    if (!turn || !turn.urls) return;
    const entry = { urls: turn.urls, username: turn.username, credential: turn.credential };
    if (HEADER_PHONE_TURN_INDEX >= 0) {
        HEADER_PHONE_ICE_SERVERS[HEADER_PHONE_TURN_INDEX] = entry;
    } else {
        HEADER_PHONE_TURN_INDEX = HEADER_PHONE_ICE_SERVERS.push(entry) - 1;
    }
}

function refreshHeaderPhoneTurn() {
    fetch("/api/sip_credentials.php", {
        method: "POST",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-CSRF-Token": window.CSRF_TOKEN || ""
        },
        body: "csrf_token=" + encodeURIComponent(window.CSRF_TOKEN || "")
    })
    .then(res => res.json())
    .then(data => {
        if (data && data.success && data.turn) applyHeaderPhoneTurn(data.turn);
    })
    .catch(err => console.warn("TURN kimligi tazelenemedi:", err));
}

function startHeaderPhoneTurnRefresh() {
    if (HEADER_PHONE_TURN_TIMER) return;
    HEADER_PHONE_TURN_TIMER = setInterval(refreshHeaderPhoneTurn, HEADER_PHONE_TURN_REFRESH_MS);
}

var headerPhoneDigits = window.headerPhoneDigits || "";
var headerJsSipUA = window.headerJsSipUA || null;
var headerJsSipSession = window.headerJsSipSession || null;
// A call in progress moves its audio to the new network when the network changes.
var headerIceWatch = window.AiPBXIce ? AiPBXIce.watchNetwork(() => headerJsSipSession, () => headerJsSipUA) : null;
var headerSipRegistered = window.headerSipRegistered || false;
var headerIsOnHold = false;
var headerCallInProgress = false;
var _headerCallRinging = false;
var _headerCallerCardSeq = 0;
var selectedAutocompleteIndex = -1;

// The ring/ringback tone can be chosen in the admin panel (PBX Settings);
// otherwise the default files are used (see header.php).
var ringerAudio = new Audio(window.WEBRTC_RING_INCOMING_URL || "/assets/sounds/ringtone.mp3");
ringerAudio.loop = true;
// A tone for the "ringing" state of outgoing calls, separate from the incoming ring.
var ringbackAudio = new Audio(window.WEBRTC_RING_OUTGOING_URL || "/assets/sounds/ring1.mp3");
ringbackAudio.loop = true;
var activeCallNotification = null;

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
            btnWeb.style.color = "#ffffff";
            btnSip.style.background = "transparent";
            btnSip.style.color = "var(--text-muted)";
        }
    }
}

function handleHeaderBreakChange(reason) {
    if (!reason || reason === "") {
        // End break (working)
        UIHelper.ccPost('unpause')
        .then(data => {
            if (data.success) {
                if (window.notify) window.notify.success(__('js.phone.break_end'));
                // Refresh the agent screen at once if it is open (there was no checkAgentStatus function).
                if (typeof refreshAgentState === "function") refreshAgentState();
            } else {
                if (window.notify) window.notify.error(data.error || __('js.phone.err_break_end'));
            }
            // Reflect the real state on the server: success or failure, the
            // dropdown must not stay stuck on a wrongly pre-selected value.
            syncHeaderBreakStatus();
        })
        .catch(() => {
            if (window.notify) window.notify.error(__('js.phone.err_break_end_conn'));
            syncHeaderBreakStatus();
        });
    } else {
        // Start break (Mola Ver)
        UIHelper.ccPost('pause', { reason: reason })
        .then(data => {
            if (data.success) {
                if (window.notify) window.notify.warning(__("js.phone.break_started", reason));
                // Refresh the agent screen at once if it is open (there was no checkAgentStatus function).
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
function showHeaderBreak(selectEl, paused, reason) {
    const opt = selectEl.options[selectEl.selectedIndex];
    const known = opt && (!paused || opt.value === reason);   // a reason no longer in the list still shows
    const emoji = document.getElementById("header-break-emoji");
    const text = document.getElementById("header-break-text");
    const pill = document.getElementById("header-break-pill");
    if (emoji) emoji.textContent = known ? (opt.dataset.emoji || "⏸️") : "⏸️";
    if (text) text.textContent = known ? opt.textContent.replace(/^\S+\s+/, "") : reason;
    if (pill) pill.classList.toggle("is-paused", paused);
}

function updateHeaderBreakStatus(data) {
    const selectEl = document.getElementById("header-break-select");
    if (!selectEl) return;
    const reason = data.is_paused && data.pause_reason ? data.pause_reason : "";
    selectEl.value = reason;
    showHeaderBreak(selectEl, !!data.is_paused, reason);
}

function syncHeaderBreakStatus() {
    if (!window.IS_CC_AGENT || !document.getElementById("header-break-select") ||
        document.hidden) return;
    // The agent screen already includes break status in its refresh.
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

// =========================================================================
// 2. SOFTPHONE DRAWER & DTMF
// =========================================================================

function toggleHeaderSoftphoneDrawer() {
    const drawer = document.getElementById("headerSoftphoneDrawer");
    if (drawer) {
        drawer.style.display = (drawer.style.display === "flex") ? "none" : "flex";
    }
}

function closeHeaderSoftphoneDrawer() {
    const drawer = document.getElementById("headerSoftphoneDrawer");
    if (drawer) {
        drawer.style.display = "none";
    }
}

function headerPhonePressKey(digit) {
    headerPhoneDigits += digit;
    const display = document.getElementById("header-phone-display");
    if (display) display.value = headerPhoneDigits;
    const input = document.getElementById("header-quick-dial-input");
    if (input) input.value = headerPhoneDigits;

    if (headerJsSipSession && typeof headerJsSipSession.sendDTMF === "function") {
        try {
            headerJsSipSession.sendDTMF(digit);
        } catch (e) {}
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
// 3. JSSIP WEBRTC CORE INITIALIZATION
// =========================================================================

/**
 * The user's extension was changed and applied: register again with the new one,
 * without reloading the page. A call in progress is left alone; the move waits for its end.
 */
function headerPhoneFollowExtension(ext) {
    if (!ext || ext === window.CURRENT_USER_EXT) return;
    if (headerJsSipSession && !headerJsSipSession.isEnded()) {
        setTimeout(() => headerPhoneFollowExtension(ext), 5000);
        return;
    }
    window.CURRENT_USER_EXT = ext;
    if (headerJsSipUA) {
        try { headerJsSipUA.stop(); } catch (e) {}
        headerJsSipUA = null;
    }
    headerSipRegistered = false;
    const previousRequest = headerPhoneSetupRequest;
    headerPhoneSetupRequest = null;
    previousRequest?.abort();
    clearTimeout(headerPhoneSetupTimer);
    headerPhoneSetupTimer = null;
    headerPhoneSetupState = "idle";
    headerPhoneSetupAttempt = 0;
    initHeaderWebRTCPhone();
}

let headerPhoneSetupState = "idle";
let headerPhoneSetupAttempt = 0;
let headerPhoneSetupTimer = null;
let headerPhoneSetupRequest = null;

async function initHeaderWebRTCPhone() {
    if (headerJsSipUA || headerPhoneSetupState !== "idle" || !window.CURRENT_USER_EXT) return;

    const request = new AbortController();
    headerPhoneSetupRequest = request;
    headerPhoneSetupState = "connecting";
    updateHeaderPhoneStatus("connecting", "var(--warning)");
    const deadline = setTimeout(() => request.abort(), 15000);
    try {
        const response = await fetch("/api/sip_credentials.php", {
            method: "POST",
            signal: request.signal,
            headers: {
                "Content-Type": "application/x-www-form-urlencoded",
                "X-CSRF-Token": window.CSRF_TOKEN || ""
            },
            body: "csrf_token=" + encodeURIComponent(window.CSRF_TOKEN || "")
        });
        if (headerPhoneSetupRequest !== request) return;
        if (response.redirected || response.status === 401 || response.status === 403) {
            headerPhoneSetupState = "blocked";
            updateHeaderPhoneStatus("session_required", "var(--danger)");
            return;
        }
        if (response.status === 429 || response.status >= 500) throw new Error("SIP credentials temporarily unavailable");
        const data = response.ok ? await response.json() : null;
        if (headerPhoneSetupRequest !== request) return;
        if (!data?.success || !data.sip_password || !data.sip_username) {
            headerPhoneSetupState = "blocked";
            updateHeaderPhoneStatus(data?.disabled ? "ready" : "unavailable", "var(--text-muted)");
            return;
        }
        initHeaderJsSIPPhone(data.extension || window.CURRENT_USER_EXT, data.sip_username, data.sip_password);
        if (!headerJsSipUA) {
            headerPhoneSetupState = "blocked";
            updateHeaderPhoneStatus("unavailable", "var(--danger)");
            return;
        }
        applyHeaderPhoneTurn(data.turn);
        if (data.turn?.urls) startHeaderPhoneTurnRefresh();
        headerPhoneSetupState = "started";
        headerPhoneSetupAttempt = 0;
    } catch (error) {
        if (headerPhoneSetupRequest !== request) return;
        console.warn("WebRTC setup will retry:", error.message);
        headerPhoneSetupState = "retry";
        updateHeaderPhoneStatus("retrying", "var(--warning)");
        const delay = Math.min(60000, 2000 * (2 ** headerPhoneSetupAttempt));
        headerPhoneSetupAttempt = Math.min(5, headerPhoneSetupAttempt + 1);
        headerPhoneSetupTimer = setTimeout(() => {
            headerPhoneSetupTimer = null;
            headerPhoneSetupState = "idle";
            initHeaderWebRTCPhone();
        }, delay);
    } finally {
        clearTimeout(deadline);
        if (headerPhoneSetupRequest === request) headerPhoneSetupRequest = null;
    }
}

// Wires the remote/local media event listeners of an RTCPeerConnection.
// The same function is used for outgoing calls (headerPhoneMakeCall ->
// eventHandlers.peerconnection) and incoming calls (newRTCSession ->
// session.on("peerconnection")) — see the note in initHeaderJsSIPPhone.
function attachPeerConnectionHandlers(pc) {
    if (window.AiPBXIce) AiPBXIce.capGathering(pc);
    pc.ontrack = (event) => {
        // event.streams[0] can be empty in some SDP/negotiation cases; then a
        // MediaStream is built from the track by hand (so the browser can
        // still play the audio).
        const stream = (event.streams && event.streams[0]) ? event.streams[0] : new MediaStream([event.track]);
        if (event.track.kind === "video") {
            headerAttachRemoteVideo(event.track, stream);
            return;
        }
        const audioEl = document.getElementById("globalRemoteAudio");
        if (!audioEl) return;
        audioEl.srcObject = stream;
        audioEl.play().catch((err) => console.warn("Remote audio playback failed:", err));
    };
    pc.onaddstream = (event) => {
        const audioEl = document.getElementById("globalRemoteAudio");
        if (audioEl && event.stream) {
            audioEl.srcObject = event.stream;
            audioEl.play().catch(() => {});
        }
    };
}

function initHeaderJsSIPPhone(ext, webrtcUsername, pass) {
    if (typeof JsSIP === "undefined") {
        console.warn("JsSIP library not loaded. Falling back to AMI Originate Mode.");
        return;
    }

    try {
        if (JsSIP.debug && typeof JsSIP.debug.disable === "function") {
            JsSIP.debug.disable();
        }
    } catch (e) {}

    // Ensure Global Remote Audio Element
    let remoteAudio = document.getElementById("globalRemoteAudio");
    if (!remoteAudio) {
        remoteAudio = document.createElement("audio");
        remoteAudio.id = "globalRemoteAudio";
        remoteAudio.autoplay = true;
        document.body.appendChild(remoteAudio);
    }

    const host = window.location.hostname;
    const wsProto = window.location.protocol === "https:" ? "wss://" : "ws://";
    const wsPath = window.PORTAL_WS_PATH || "/ws";
    const wsUrl = wsProto + window.location.host + wsPath;

    try {
        const socket = new JsSIP.WebSocketInterface(wsUrl);
        const configuration = {
            sockets: [socket],
            uri: "sip:" + webrtcUsername + "@" + host,
            password: pass,
            display_name: __('js.phone.user_prefix') + ext,
            register: true,
            // SIP session timers (as in the mobile apps): a call whose browser
            // went away ends on the PBX within a few minutes, also when the
            // RTP timeout is off (video calls).
            session_timers: true,
            session_timers_refresh_method: "update",
            // Avoid JsSIP's default random *.invalid Contact host, which makes
            // Asterisk netsock2 log getaddrinfo("...invalid"): Name or service not known.
            // RFC 5737 TEST-NET-1 is a valid IPv4 literal rewritten by rewrite_contact=yes.
            contact_uri: "sip:" + webrtcUsername + "@192.0.2.1;transport=ws",
            connection_recovery_min_interval: 2,
            connection_recovery_max_interval: 30
        };

        headerJsSipUA = new JsSIP.UA(configuration);
        // A UA stopped by headerPhoneFollowExtension() still reports its end; only the current one counts.
        const thisUA = headerJsSipUA;

        // Connection Lifecycle Events
        headerJsSipUA.on("connecting", () => {
            updateHeaderPhoneStatus("connecting", "var(--warning)");
        });

        headerJsSipUA.on("connected", () => {
            if (headerIceWatch) headerIceWatch.onConnected();
        });

        headerJsSipUA.on("disconnected", () => {
            if (thisUA !== headerJsSipUA) return;
            headerSipRegistered = false;
            updateHeaderPhoneStatus("offline", "var(--danger)");
        });

        headerJsSipUA.on("registered", () => {
            headerSipRegistered = true;
            updateHeaderPhoneStatus("online", "var(--success)");
            const videoBtn = document.getElementById("header-video-call-btn");
            if (videoBtn) videoBtn.style.display = headerVideoAllowed() ? "" : "none";
            syncAgentAutoLogin();
            document.dispatchEvent(new CustomEvent("phone:registered"));
        });

        headerJsSipUA.on("unregistered", () => {
            if (thisUA !== headerJsSipUA) return;
            headerSipRegistered = false;
            updateHeaderPhoneStatus("offline", "var(--danger)");
        });

        headerJsSipUA.on("registrationFailed", (e) => {
            if (thisUA !== headerJsSipUA) return;
            headerSipRegistered = false;
            console.warn("JsSIP Registration Failed:", e.cause);
            updateHeaderPhoneStatus("offline", "var(--danger)");
        });

        // Incoming / Outgoing Call Event
        headerJsSipUA.on("newRTCSession", (data) => {
            const session = data.session;
            // The consultation leg has its own handlers (headerConsultStart): it must
            // not become the main call nor reset the UI when it ends.
            if (headerConsultCreating) return;
            // The web phone has one line: a call arriving while another one is up is
            // refused as busy, so the PBX applies the extension's busy handling
            // (busy forward / voicemail on busy / status prompt). It used to replace
            // the call in progress, which was then lost (#193).
            if (session.direction === "incoming" && (headerConsult || (headerJsSipSession && !headerJsSipSession.isEnded()))) {
                try { session.terminate({ status_code: 486, reason_phrase: "Busy Here" }); } catch (e) {}
                return;
            }
            headerJsSipSession = session;

            // Stream / Media Attachment
            session.on("peerconnection", (e) => attachPeerConnectionHandlers(e.peerconnection));

            if (session.direction === "incoming") {
                _headerCallRinging = true;
                _headerCallerCardSeq += 1;
                const cardSeq = _headerCallerCardSeq;
                const remoteId = session.remote_identity ? (session.remote_identity.display_name || session.remote_identity.uri.user) : __('js.phone.incoming_call');
                window.CURRENT_INCOMING_CALLER = remoteId;
                updateHeaderPhoneStatus("incoming", "var(--warning)", remoteId);
                playRingtone();
                showDesktopNotification(remoteId);
                startTitleBlink(remoteId);
                const isVideo = headerVideoAllowed() && headerOfferHasVideo(data.request);
                headerIncomingVideo = isVideo;
                headerVideoPeer = remoteId;
                const answerVideoBtn = document.getElementById("header-answer-video-btn");
                if (answerVideoBtn) answerVideoBtn.style.display = isVideo ? "" : "none";
                showIncomingCallBanner(remoteId, isVideo);
                headerCallerCard(session.remote_identity ? session.remote_identity.uri.user : '', remoteId, cardSeq);
            } else {
                updateHeaderPhoneStatus("calling", "var(--warning)");
            }

            // Local media is ready (outgoing: before the INVITE): show our own camera.
            session.on("connecting", () => headerUpdateLocalPreview());

            session.on("progress", () => {
                if (session.direction === "outgoing") {
                    updateHeaderPhoneStatus("ringing", "var(--warning)");
                    playRingback();
                }
            });

            session.on("accepted", () => {
                _headerCallRinging = false;
                stopRingtone();
                stopRingback();
                clearDesktopNotification();
                stopTitleBlink();
                hideIncomingCallBanner();
                updateHeaderPhoneStatus("in_call", "var(--success)");
                headerUpdateLocalPreview();
                if (window.notify) window.notify.success(__('js.phone.answered'));
            });

            session.on("confirmed", () => {
                headerPhoneCallStateChanged();
                _headerCallRinging = false;
                stopRingtone();
                stopRingback();
                clearDesktopNotification();
                stopTitleBlink();
                hideIncomingCallBanner();
                updateHeaderPhoneStatus("in_call", "var(--success)");
                headerUpdateLocalPreview();
            });

            session.on("ended", () => {
                if (headerConsultOnMainEnded(session)) return;
                if (_headerCallRinging) {
                    if (window.notify) window.notify.info(__('js.phone.incoming_ended'));
                }
                headerPhoneResetUI();
            });

            session.on("failed", (e) => {
                if (headerConsultOnMainEnded(session)) return;
                if (session.direction === "incoming") {
                    if (_headerCallRinging && window.notify) {
                        window.notify.info(__('js.phone.incoming_ended_other'));
                    }
                } else {
                    // The outgoing WebRTC call failed (e.g. the connection/
                    // registration was unstable right then, ICE/DTLS could not
                    // be set up) — there used to be no notice here at all and
                    // users complained "I called but nothing happened" because
                    // the interface reset silently.
                    const cause = (e && e.cause) ? e.cause : "";
                    if (window.notify) {
                        window.notify.error(__("js.phone.err_call", cause ? " (" + cause + ")" : ""));
                    }
                }
                _headerCallRinging = false;
                headerPhoneResetUI();
            });

            session.on("hold", () => {
                headerIsOnHold = true;
                updateHoldButtonUI(true);
            });

            session.on("unhold", () => {
                headerIsOnHold = false;
                updateHoldButtonUI(false);
            });
        });

        // Start UA
        headerJsSipUA.start();

    } catch (err) {
        headerJsSipUA = null;
        console.error("JsSIP Init Error:", err);
    }
}

// =========================================================================
// 4. CALL CONTROL ACTIONS (ANSWER, REJECT, HANGUP, MAKE CALL)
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

    try {
        headerJsSipSession.answer(options);
        updateHeaderPhoneStatus("in_call", "var(--success)");
        hideIncomingCallBanner();

        // If the agent is on another page, switch to the customer & notes screen (cc-agent) via SPA without dropping the call
        if (window.IS_CC_AGENT && !window.location.pathname.startsWith('/cc-agent')) {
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

    if (headerJsSipSession && !headerJsSipSession.isEnded()) {
        try {
            headerJsSipSession.terminate();
        } catch (e) {
            console.warn("JsSIP Hangup error:", e);
        }
        headerJsSipSession = null;
    }

    // Parallel Server-Side AMI Hangup — in "SIP desk phone" (AMI Originate)
    // mode this is the ONLY signal telling the PBX the call ended (no JsSIP
    // session exists). This request used to be swallowed silently (ccPost()
    // never rejects on HTTP 200 + {success:false}, only on network errors) —
    // the interface showed "ended" and reset the UI in every case, while on
    // the PBX the channel could stay open/bridged. Now the user is warned on
    // both {success:false} and network errors.
    UIHelper.ccPost('hangup').then(res => {
        if (!res || !res.success) {
            if (window.notify) window.notify.warning(__('js.phone.hangup_check'));
        }
    }).catch(err => {
        if (window.notify) window.notify.warning(__('js.phone.hangup_check'));
    });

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

function headerPhoneMakeCall(withVideo) {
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

    const phoneMode = localStorage.getItem("phone_mode") || "webrtc";
    if (phoneMode === "sip") {
        headerPhoneMakeCallAMI(target);
        return;
    }

    if (headerJsSipUA && headerSipRegistered) {
        const targetUri = "sip:" + target + "@" + window.location.hostname;
        updateHeaderPhoneStatus("calling", "var(--warning)");
        try {
            const options = {
                mediaConstraints: { audio: getPreferredMicConstraint(), video: withVideo ? headerVideoConstraint() : false },
                pcConfig: { iceServers: HEADER_PHONE_ICE_SERVERS },
                sessionTimersExpires: 120,
                // For outgoing calls JsSIP creates the RTCPeerConnection
                // synchronously inside call() and fires 'peerconnection' at
                // once, before session.on("peerconnection", ...) could be
                // attached — so the listener is wired here through
                // eventHandlers before call() runs (see attachPeerConnectionHandlers).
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

function headerPhoneMakeCallAMI(target) {
    updateHeaderPhoneStatus("calling", "var(--warning)");

    UIHelper.ccPost('originate', { to: target })
    .then(data => {
        if (data.success) {
            updateHeaderPhoneStatus("in_call_pbx", "var(--success)");
            if (window.notify) {
                window.notify.success(__("js.phone.pbx_calling", target));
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

function headerPhoneToggleHold() {
    if (!headerJsSipSession || headerHoldBusy || headerConsult) return;
    // A second click while the re-INVITE/UPDATE of the first is still running was
    // dropped by JsSIP (hold()/unhold() return false). JsSIP fires "hold"/"unhold"
    // synchronously at the start of hold()/unhold(), so we lock until the transaction
    // callback fires (plus a 5s safety timer) so UI state never drifts (#191).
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
    UIHelper.ccPost('hold').catch(err => {});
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

// =========================================================================
// 6. UI STATE & RINGTONE
// =========================================================================

function playRingtone() {
    try {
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
 * on the ringing banner (outside numbers only; the PBX already put the contact's name in
 * the caller ID).
 */
function headerCallerCard(number, shown, seq) {
    const digits = String(number || '').replace(/\D/g, '');
    if (digits.length < 5) return;
    fetch('/api/contact_lookup.php?number=' + encodeURIComponent(number), { credentials: 'same-origin' })
        .then(r => r.ok ? r.json() : null)
        .then(res => {
            const el = document.getElementById('incomingCallContact');
            if (!res || !el || seq !== _headerCallerCardSeq || window.CURRENT_INCOMING_CALLER !== shown) return; // that call is over
            const c = res.contact;
            const parts = [];
            if (c && c.display_name && !String(shown || '').includes(c.display_name)) {
                parts.push(escapeHtml(c.display_name));
            }
            parts.push(escapeHtml(number));
            if (c && c.company && !String(shown || '').includes(c.company)) parts.push(escapeHtml(c.company));
            let link = '';
            if (c && c.external_url) {
                link = `<a href="${escapeHtml(c.external_url)}" target="_blank" rel="noopener" class="u-fs-11"><i class="fas fa-arrow-up-right-from-square"></i> ${__('js.phone.contact_open')}</a>`;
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

function syncAgentAutoLogin() {
    if (window.IS_CC_AGENT) {
        // Do not force an automatic login if the agent logged out by hand in this session
        if (sessionStorage.getItem('cc_agent_manual_logout') === '1') {
            return;
        }
        UIHelper.ccPost('auto_login', { last_queues: '[]' }).catch(() => {});
    }
}

function showDesktopNotification(callerInfo) {
    if (!("Notification" in window) || Notification.permission !== "granted") return;
    try {
        if (activeCallNotification) activeCallNotification.close();
        activeCallNotification = new Notification("📞 " + __("js.phone.st_incoming") + ": " + (callerInfo || __("js.phone.pbx_call")), {
            body: __("js.phone.click_to_answer"),
            icon: "/favicon.ico",
            tag: "ai_pbx_call",
            requireInteraction: true
        });
        activeCallNotification.onclick = function() {
            window.focus();
            headerPhoneAnswerCall();
            activeCallNotification.close();
        };
    } catch (e) {}
}

function clearDesktopNotification() {
    if (activeCallNotification) {
        try {
            activeCallNotification.close();
            activeCallNotification = null;
        } catch (e) {}
    }
}

// state: ready | connecting | offline | online | incoming | calling | ringing |
// in_call | in_call_pbx — the UI logic below works on the code, the user sees
// the translated text (the Turkish text used to be both).
function updateHeaderPhoneStatus(state, color, detail) {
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

    // Switch Header Call Control Groups
    const idleCtrls = document.getElementById("header-idle-controls");
    const incomingCtrls = document.getElementById("header-incoming-controls");
    const activeCtrls = document.getElementById("header-active-controls");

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

function headerPhoneCallStateChanged() {
    document.dispatchEvent(new CustomEvent("phone:callstate", { detail: { canTransfer: headerPhoneCanTransfer() } }));
}

function headerPhoneResetUI() {
    headerConsultClear();
    headerSetHoldBusy(false);
    setTimeout(headerPhoneCallStateChanged, 0);
    headerHideVideo();
    headerIncomingVideo = false;
    const answerVideoBtn = document.getElementById("header-answer-video-btn");
    if (answerVideoBtn) answerVideoBtn.style.display = "none";
    headerIsOnHold = false;
    _headerCallRinging = false;
    stopRingtone();
    stopRingback();
    clearDesktopNotification();
    stopTitleBlink();
    hideIncomingCallBanner();
    updateHoldButtonUI(false);
    updateHeaderPhoneStatus(headerSipRegistered ? "online" : "ready", headerSipRegistered ? "var(--success)" : "var(--text-muted)");
    headerPhoneClear();
}

// =========================================================================
// 8. EVENT LISTENERS & BACKGROUND WATCHDOG
// =========================================================================

let _webPushSynced = false;

function _urlBase64ToUint8Array(base64String) {
    const padding = "=".repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, "+").replace(/_/g, "/");
    const raw = atob(base64);
    const out = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
}

async function syncWebPushSubscription() {
    if (_webPushSynced) return;
    if (!("serviceWorker" in navigator) || !("PushManager" in window) || !("Notification" in window)) return;
    if (Notification.permission !== "granted") return;
    _webPushSynced = true;
    try {
        const cfgRes = await fetch("/api/web_push.php?action=vapid_key", { credentials: "same-origin" });
        if (!cfgRes.ok) return;
        const cfg = await cfgRes.json();
        if (!cfg || !cfg.enabled || !cfg.public_key) return;

        const reg = await navigator.serviceWorker.ready;
        let sub = await reg.pushManager.getSubscription();
        if (!sub) {
            sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: _urlBase64ToUint8Array(cfg.public_key),
            });
        }
        const json = sub.toJSON ? sub.toJSON() : null;
        if (!json || !json.endpoint || !json.keys) return;
        await fetch("/api/web_push.php", {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-Token": window.CSRF_TOKEN || "",
            },
            body: JSON.stringify({
                action: "subscribe",
                endpoint: json.endpoint,
                keys: json.keys,
            }),
        });
    } catch (_) {}
}

function ensureNotificationPermission() {
    if (!("Notification" in window)) return;
    if (Notification.permission === "granted") {
        syncWebPushSubscription();
        return;
    }
    if (Notification.permission === "default") {
        try {
            Notification.requestPermission().then((perm) => {
                if (perm === "granted") syncWebPushSubscription();
            }).catch(() => {});
        } catch (e) {}
    }
}

document.addEventListener("click", function _unlockAudioAndNotify() {
    ensureNotificationPermission();
    if (ringerAudio) {
        try {
            const p = ringerAudio.play();
            if (p !== undefined) {
                p.then(() => {
                    ringerAudio.pause();
                    ringerAudio.currentTime = 0;
                }).catch(() => {});
            }
        } catch (e) {}
    }
    const remote = document.getElementById("globalRemoteAudio");
    if (remote) {
        try { remote.play().catch(() => {}); } catch (e) {}
    }
    document.removeEventListener("click", _unlockAudioAndNotify);
}, { once: true });

// WebRTC connection & registration watch (recovers automatically if the WebSocket drops in a background tab)
setInterval(() => {
    if (headerJsSipUA) {
        if (!headerJsSipUA.isConnected()) {
            try { headerJsSipUA.start(); } catch (e) {}
        } else if (!headerSipRegistered) {
            try { headerJsSipUA.register(); } catch (e) {}
        }
    }
}, 15000);

document.addEventListener("visibilitychange", () => {
    if (!document.hidden && headerJsSipUA) {
        if (!headerSipRegistered) {
            try { headerJsSipUA.register(); } catch (e) {}
        }
    }
});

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
    initHeaderWebRTCPhone();
    applyRingVolume();
    applySavedSpeakerDevice();
    syncAgentAutoLogin();
});

document.addEventListener("click", function(e) {
    const wrapper = document.querySelector(".header-quick-dial-wrapper");
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    if (dropdown && wrapper && !wrapper.contains(e.target)) {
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
