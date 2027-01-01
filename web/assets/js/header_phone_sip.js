/**
 * Header WebRTC Softphone — SIP Transport, TURN Refresh & Registration Layer
 * Loaded before header_phone_call.js and header_phone.js (lower-triangular layer 1).
 */

// Only TURNS (TLS/TCP, 5349) is used — plain STUN/TURN (UDP/plain TCP) was
// removed because the network edge filters it by protocol signature
// (see api/sip_credentials.php). Extra candidate attempts added delay, so the
// single path verified to work was kept.
var HEADER_PHONE_ICE_SERVERS = [];

// The TURN credential is valid for 1 HOUR (see api/sip_credentials.php:
// username = (time()+3600) + ":" + extension). Refreshed in place every 30 min
// so pcConfig reads fresh credentials on every call without extra delay.
var HEADER_PHONE_TURN_INDEX = -1;
var HEADER_PHONE_TURN_TIMER = null;
var HEADER_PHONE_TURN_EXPIRES_AT = 0;
var HEADER_PHONE_TURN_RETRY_TIMER = null;
var HEADER_PHONE_TURN_RETRY_ATTEMPT = 0;
var HEADER_PHONE_TURN_INFLIGHT = null;
var headerAuthBlocked = false;
const HEADER_PHONE_TURN_REFRESH_MS = 30 * 60 * 1000;
const HEADER_PHONE_TURN_LEAD_MS = 10 * 60 * 1000;

function parseTurnExpiryMs(username) {
    const raw = String(username || "").split(":")[0];
    const sec = parseInt(raw, 10);
    return Number.isFinite(sec) && sec > 1_000_000_000 ? sec * 1000 : 0;
}

function applyHeaderPhoneTurn(turn) {
    if (!turn || !turn.urls) return;
    const entry = { urls: turn.urls, username: turn.username, credential: turn.credential };
    if (HEADER_PHONE_TURN_INDEX >= 0) {
        HEADER_PHONE_ICE_SERVERS[HEADER_PHONE_TURN_INDEX] = entry;
    } else {
        HEADER_PHONE_TURN_INDEX = HEADER_PHONE_ICE_SERVERS.push(entry) - 1;
    }
    const exp = parseTurnExpiryMs(turn.username);
    HEADER_PHONE_TURN_EXPIRES_AT = exp || (Date.now() + 55 * 60 * 1000);
    HEADER_PHONE_TURN_RETRY_ATTEMPT = 0;
    clearTimeout(HEADER_PHONE_TURN_RETRY_TIMER);
    HEADER_PHONE_TURN_RETRY_TIMER = null;
}

function scheduleHeaderPhoneTurnRetry() {
    if (HEADER_PHONE_TURN_RETRY_TIMER || headerAuthBlocked) return;
    const delay = Math.min(120000, 10000 * (2 ** HEADER_PHONE_TURN_RETRY_ATTEMPT));
    HEADER_PHONE_TURN_RETRY_ATTEMPT = Math.min(4, HEADER_PHONE_TURN_RETRY_ATTEMPT + 1);
    HEADER_PHONE_TURN_RETRY_TIMER = setTimeout(() => {
        HEADER_PHONE_TURN_RETRY_TIMER = null;
        refreshHeaderPhoneTurn();
    }, delay);
}

function refreshHeaderPhoneTurn() {
    if (HEADER_PHONE_TURN_INFLIGHT) return HEADER_PHONE_TURN_INFLIGHT;
    HEADER_PHONE_TURN_INFLIGHT = fetch("/api/sip_credentials.php", {
        method: "POST",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-CSRF-Token": window.CSRF_TOKEN || ""
        },
        body: "csrf_token=" + encodeURIComponent(window.CSRF_TOKEN || "")
    })
    .then(res => {
        if (res.status === 401 || res.status === 403) {
            headerAuthBlocked = true;
            if (res.status === 401 && typeof window.handleSessionExpired === 'function') {
                window.handleSessionExpired(true);
            }
            return null;
        }
        if (!res.ok) throw new Error("HTTP " + res.status);
        return res.json();
    })
    .then(data => {
        if (data && data.success && data.turn) {
            applyHeaderPhoneTurn(data.turn);
        } else if (data && data.success) {
            // Valid credentials without TURN configured; avoid tight retry loop.
            HEADER_PHONE_TURN_RETRY_ATTEMPT = 0;
        } else if (data !== null) {
            scheduleHeaderPhoneTurnRetry();
        }
    })
    .catch(err => {
        console.warn("TURN credential refresh failed:", err);
        scheduleHeaderPhoneTurnRetry();
    })
    .finally(() => {
        HEADER_PHONE_TURN_INFLIGHT = null;
    });
    return HEADER_PHONE_TURN_INFLIGHT;
}

function ensureFreshHeaderPhoneTurn() {
    if (headerAuthBlocked) return;
    if (!HEADER_PHONE_TURN_EXPIRES_AT || Date.now() >= (HEADER_PHONE_TURN_EXPIRES_AT - HEADER_PHONE_TURN_LEAD_MS)) {
        refreshHeaderPhoneTurn();
    }
}

function startHeaderPhoneTurnRefresh() {
    if (HEADER_PHONE_TURN_TIMER) return;
    HEADER_PHONE_TURN_TIMER = setInterval(() => ensureFreshHeaderPhoneTurn(), HEADER_PHONE_TURN_REFRESH_MS);
}

// Shared softphone runtime state
var headerPhoneDigits = window.headerPhoneDigits || "";
var headerJsSipUA = window.headerJsSipUA || null;
var headerJsSipSession = window.headerJsSipSession || null;
// Calls in progress (including consultation leg) move audio to the new network when the network changes.
var headerIceWatch = window.AiPBXIce ? AiPBXIce.watchNetwork(() => {
    const list = [];
    if (headerJsSipSession) list.push(headerJsSipSession);
    if (typeof headerConsult !== "undefined" && headerConsult && headerConsult.leg && headerConsult.leg !== headerJsSipSession) {
        list.push(headerConsult.leg);
    }
    return list;
}, () => headerJsSipUA) : null;
var headerSipRegistered = window.headerSipRegistered || false;
var headerIsOnHold = false;
var headerCallInProgress = false;
var _headerCallRinging = false;
var _headerCallerCardSeq = 0;
var selectedAutocompleteIndex = -1;

// The ring/ringback tone can be chosen in the admin panel (PBX Settings);
// otherwise the default files are used (see app_header.php).
var ringerAudio = new Audio(window.WEBRTC_RING_INCOMING_URL || "/assets/sounds/ringtone.mp3");
ringerAudio.loop = true;
// Evaluates whether an incoming SIP call should be auto-answered (#205).
// Returns { answer: true, video: bool } or null.
function headerShouldAutoAnswer(callerUser, hasVideoOffer, cfg) {
    if (!cfg || (cfg.mode !== 'audio' && cfg.mode !== 'video')) return null;
    const rawAllowed = String(cfg.allowed || '').trim();
    if (rawAllowed !== '') {
        const caller = String(callerUser || '').trim();
        const callerDigits = caller.replace(/\D/g, '');
        const list = rawAllowed.split(',').map(s => s.trim()).filter(Boolean);
        const matched = list.some(entry => {
            if (entry === caller) return true;
            const entryDigits = entry.replace(/\D/g, '');
            if (entryDigits.length >= 10 && callerDigits.length >= 10) {
                return callerDigits.endsWith(entryDigits) || entryDigits.endsWith(callerDigits);
            }
            return entryDigits !== '' && entryDigits === callerDigits;
        });
        if (!matched) return null;
    }
    const wantVideo = cfg.mode === 'video' && (typeof headerVideoAllowed === 'function' ? headerVideoAllowed() : false) && !!hasVideoOffer;
    return { answer: true, video: wantVideo };
}

// Stops all local audio & video sender tracks and _localMediaStream tracks for a session
// so swapped microphone/camera tracks can never leak after hangup/ended/failed/reset.
function headerStopLocalAudioTracks(sessionOverride) {
    const sess = sessionOverride || (typeof headerJsSipSession !== "undefined" ? headerJsSipSession : null);
    if (!sess) return;
    try {
        const pc = sess.connection;
        if (pc && typeof pc.getSenders === "function") {
            pc.getSenders().forEach(s => {
                if (s && s.track && (s.track.kind === "audio" || s.track.kind === "video")) {
                    try { s.track.stop(); } catch (e) {}
                }
            });
        }
    } catch (e) {}
    try {
        const localStream = sess._localMediaStream;
        if (localStream && typeof localStream.getTracks === "function") {
            localStream.getTracks().forEach(t => {
                try { t.stop(); } catch (e) {}
            });
        }
    } catch (e) {}
}

// A tone for the "ringing" state of outgoing calls, separate from the incoming ring.
var ringbackAudio = new Audio(window.WEBRTC_RING_OUTGOING_URL || "/assets/sounds/ring1.mp3");
ringbackAudio.loop = true;
var activeCallNotification = null;

// =========================================================================
// JSSIP WEBRTC CORE INITIALIZATION & REGISTRATION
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
        startHeaderPhoneTurnRefresh();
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
// Shared by outgoing calls (headerPhoneMakeCall -> eventHandlers.peerconnection)
// and incoming calls (newRTCSession -> session.on("peerconnection")).
function attachPeerConnectionHandlers(pc) {
    if (window.AiPBXIce) AiPBXIce.capGathering(pc);
    pc.ontrack = (event) => {
        const stream = (event.streams && event.streams[0]) ? event.streams[0] : new MediaStream([event.track]);
        if (event.track.kind === "video") {
            headerAttachRemoteVideo(event.track, stream);
            return;
        }
        const audioEl = document.getElementById("globalRemoteAudio");
        if (!audioEl) return;
        if (typeof applySavedSpeakerDevice === "function") applySavedSpeakerDevice();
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
    if (typeof applySavedSpeakerDevice === "function") applySavedSpeakerDevice();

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
            // SIP session timers: a call whose browser went away ends on the PBX
            // within a few minutes, also when the RTP timeout is off (video calls).
            session_timers: true,
            session_timers_refresh_method: "update",
            // Avoid JsSIP's default random *.invalid Contact host, which makes
            // Asterisk netsock2 log getaddrinfo("...invalid"): Name or service not known.
            // RFC 5737 TEST-NET-1 is a valid IPv4 literal rewritten by rewrite_contact=yes.
            contact_uri: "sip:" + webrtcUsername + "@192.0.2.1;transport=ws",
            connection_recovery_min_interval: 2,
            connection_recovery_max_interval: 30
        };

        headerAuthBlocked = false;
        headerJsSipUA = new JsSIP.UA(configuration);
        // A UA stopped by headerPhoneFollowExtension() still reports its end; only the current one counts.
        const thisUA = headerJsSipUA;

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
            headerAuthBlocked = false;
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
            const code = e && e.response ? Number(e.response.status_code) : 0;
            if (code === 401 || code === 403) {
                headerAuthBlocked = true;
            }
            console.warn("JsSIP Registration Failed:", e.cause);
            updateHeaderPhoneStatus("offline", "var(--danger)");
        });

        // Incoming / Outgoing Call Event
        headerJsSipUA.on("newRTCSession", (data) => {
            const session = data.session;
            // The consultation leg has its own handlers (headerConsultStart): it must
            // not become the main call nor reset the UI when it ends.
            if (headerConsultCreating) return;
            // One-line web phone: refuse a second incoming call as 486 Busy Here (#193).
            if (session.direction === "incoming" && (headerConsult || (headerJsSipSession && !headerJsSipSession.isEnded()))) {
                try { session.terminate({ status_code: 486, reason_phrase: "Busy Here" }); } catch (e) {}
                return;
            }
            headerJsSipSession = session;

            session.on("peerconnection", (e) => attachPeerConnectionHandlers(e.peerconnection));

            if (session.direction === "incoming") {
                _headerCallRinging = true;
                _headerCallerCardSeq += 1;
                const cardSeq = _headerCallerCardSeq;
                const remoteId = session.remote_identity ? (session.remote_identity.display_name || session.remote_identity.uri.user) : __('js.phone.incoming_call');
                window.CURRENT_INCOMING_CALLER = remoteId;
                window.headerIncomingQueue = (data.request && typeof data.request.getHeader === 'function')
                    ? String(data.request.getHeader('X-AiPBX-Queue') || '').trim()
                    : '';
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
                const callerUser = session.remote_identity ? session.remote_identity.uri.user : '';
                headerCallerCard(callerUser, remoteId, cardSeq);
                const autoDecision = headerShouldAutoAnswer(callerUser, isVideo, window.AUTO_ANSWER);
                if (autoDecision && autoDecision.answer) {
                    setTimeout(() => {
                        if (headerJsSipSession === session && !session.isEnded() && _headerCallRinging) {
                            if (typeof headerPhoneAnswerCall === 'function') {
                                headerPhoneAnswerCall(autoDecision.video);
                            }
                        }
                    }, 250);
                }
            } else {
                window.headerIncomingQueue = '';
                updateHeaderPhoneStatus("calling", "var(--warning)");
            }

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
                if (typeof applySavedSpeakerDevice === "function") applySavedSpeakerDevice();
                if (typeof logActivePhoneAudioDevices === "function") {
                    setTimeout(() => logActivePhoneAudioDevices("call-confirmed", session), 300);
                }
            });

            session.on("ended", () => {
                headerStopLocalAudioTracks(session);
                if (headerConsultOnMainEnded(session)) return;
                if (_headerCallRinging) {
                    if (window.notify) window.notify.info(__('js.phone.incoming_ended'));
                }
                headerPhoneResetUI();
            });

            session.on("failed", (e) => {
                headerStopLocalAudioTracks(session);
                if (headerConsultOnMainEnded(session)) return;
                if (session.direction === "incoming") {
                    if (_headerCallRinging && window.notify) {
                        window.notify.info(__('js.phone.incoming_ended_other'));
                    }
                } else {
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

        headerJsSipUA.start();

    } catch (err) {
        headerJsSipUA = null;
        console.error("JsSIP Init Error:", err);
    }
}

// =========================================================================
// WEB PUSH, AUDIO UNLOCK & CONNECTION WATCHDOG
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

let _ringerUnlockActive = false;
let _ringerUnlockSavedVol = null;
let _ringerUnlockSavedMuted = false;

function _restoreRingerAfterUnlock(stopPlayback) {
    if (!_ringerUnlockActive || !ringerAudio) return;
    _ringerUnlockActive = false;
    if (stopPlayback && !_headerCallRinging) {
        try {
            ringerAudio.pause();
            ringerAudio.currentTime = 0;
        } catch (e) {}
    }
    ringerAudio.muted = _ringerUnlockSavedMuted;
    if (_ringerUnlockSavedVol !== null) {
        ringerAudio.volume = _ringerUnlockSavedVol;
    }
    _ringerUnlockSavedVol = null;
}

document.addEventListener("click", function _unlockAudioAndNotify() {
    ensureNotificationPermission();
    if (ringerAudio && !_headerCallRinging && ringerAudio.paused !== false) {
        _ringerUnlockSavedVol = ringerAudio.volume;
        _ringerUnlockSavedMuted = !!ringerAudio.muted;
        _ringerUnlockActive = true;
        try {
            ringerAudio.muted = true;
            ringerAudio.volume = 0;
            const p = ringerAudio.play();
            if (p !== undefined && typeof p.then === "function") {
                p.then(() => {
                    _restoreRingerAfterUnlock(true);
                }).catch(() => {
                    _restoreRingerAfterUnlock(false);
                });
            } else {
                _restoreRingerAfterUnlock(true);
            }
        } catch (e) {
            _restoreRingerAfterUnlock(false);
        }
    }
    const remote = document.getElementById("globalRemoteAudio");
    if (remote) {
        try {
            const rp = remote.play();
            if (rp !== undefined && typeof rp.catch === "function") {
                rp.catch(() => {});
            }
        } catch (e) {}
    }
    document.removeEventListener("click", _unlockAudioAndNotify);
}, { once: true });

// WebRTC connection & registration watch (recovers automatically if the WebSocket drops in a background tab)
setInterval(() => {
    if (headerJsSipUA && !headerAuthBlocked) {
        if (!headerJsSipUA.isConnected()) {
            try { headerJsSipUA.start(); } catch (e) {}
        } else if (!headerSipRegistered) {
            try { headerJsSipUA.register(); } catch (e) {}
        }
    }
}, 15000);

window.addEventListener("online", () => {
    if (headerJsSipUA && !headerAuthBlocked) {
        ensureFreshHeaderPhoneTurn();
    }
});

document.addEventListener("visibilitychange", () => {
    if (!document.hidden && headerJsSipUA && !headerAuthBlocked) {
        ensureFreshHeaderPhoneTurn();
        if (!headerSipRegistered) {
            try { headerJsSipUA.register(); } catch (e) {}
        }
    }
});

window.addEventListener("pagehide", () => {
    if (typeof headerConsult !== "undefined" && headerConsult && headerConsult.leg) {
        headerStopLocalAudioTracks(headerConsult.leg);
    }
    headerStopLocalAudioTracks(headerJsSipSession);
    if (headerJsSipUA) {
        try { headerJsSipUA.stop(); } catch (e) {}
    }
});
