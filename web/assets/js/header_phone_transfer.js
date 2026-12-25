/* Blind transfer, target picker modal, and attended consult (split from header_phone.js). */

function headerPhonePromptTransfer() {
    headerTargetOpen("transfer");
}

// -------------------------------------------------------------------------
// Transfer target picker: type an extension or number, or a name; matches
// come from the extensions (window.SYSTEM_EXTENSIONS) and from the phone book
// (api/phonebook_search.php). headerTargetOpen("consult") serves an attended
// transfer (headerConsultStart) when the web phone has one.
// -------------------------------------------------------------------------
let headerTargetMode = null;   // "transfer" | "consult"
let headerTargetItems = [];    // [{name, sub, number}]
let headerTargetIndex = -1;
let headerTargetTimer = null;
let headerTargetSeq = 0;

function headerTargetOpen(mode) {
    headerTargetMode = mode;
    const consult = mode === "consult";
    document.getElementById("phone-target-title").textContent = __(consult ? "js.phone.target_title_consult" : "js.phone.target_title_transfer");
    document.getElementById("phone-target-icon").className = "fas " + (consult ? "fa-people-arrows" : "fa-exchange-alt") + " u-primary";
    document.getElementById("phone-target-go").textContent = __(consult ? "js.phone.target_go_consult" : "js.phone.target_go_transfer");
    const input = document.getElementById("phone-target-input");
    input.value = "";
    headerTargetRender([], "");
    if (typeof window.ensureSystemExtensions === "function") {
        window.ensureSystemExtensions();
    }
    UIHelper.openOverlayModal("phoneTargetModal");
    setTimeout(() => input.focus(), 50);
}

function headerTargetClose() {
    headerTargetMode = null;
    clearTimeout(headerTargetTimer);
    UIHelper.closeOverlayModal("phoneTargetModal");
}

function headerTargetInput(val) {
    const q = val.trim();
    const ql = q.toLowerCase();
    if (q && (!window.SYSTEM_EXTENSIONS || !window.SYSTEM_EXTENSIONS.length) && typeof window.ensureSystemExtensions === "function") {
        window.ensureSystemExtensions().then((list) => {
            const inp = document.getElementById("phone-target-input");
            if (headerTargetMode && inp && inp.value.trim() === q && Array.isArray(list) && list.length) {
                headerTargetInput(inp.value);
            }
        });
    }
    const exts = (q && window.SYSTEM_EXTENSIONS) ? window.SYSTEM_EXTENSIONS.filter(e =>
        (e.extension && String(e.extension).toLowerCase().includes(ql)) ||
        (e.full_name && e.full_name.toLowerCase().includes(ql))
    ).slice(0, 6).map(e => ({ group: "ext", name: e.full_name || e.extension, sub: "", number: String(e.extension) })) : [];
    headerTargetRender(exts, q);
    clearTimeout(headerTargetTimer);
    if (q.length < 2) return;
    const seq = ++headerTargetSeq;
    headerTargetTimer = setTimeout(() => {
        fetch("/api/phonebook_search.php?q=" + encodeURIComponent(q), { credentials: "same-origin" })
            .then(r => r.json())
            .then(data => {
                if (seq !== headerTargetSeq || !headerTargetMode) return;
                const book = [];
                (data && data.contacts || []).forEach(c => (c.numbers || []).forEach(n => book.push({
                    group: "book", name: c.name, sub: [c.company, n.label].filter(Boolean).join(" · "), number: n.number
                })));
                headerTargetRender(exts.concat(book.slice(0, 12)), q);
            })
            .catch(() => {});
    }, 250);
}

function headerTargetRender(items, q) {
    headerTargetItems = items;
    headerTargetIndex = items.length ? 0 : -1;
    const box = document.getElementById("phone-target-results");
    if (!box) return;
    if (!items.length) {
        box.innerHTML = q && !/^[0-9+*#\s]+$/.test(q) ? '<div class="phone-target-empty">' + escapeHtml(__("js.phone.target_no_results")) + "</div>" : "";
        return;
    }
    let html = "", last = "";
    items.forEach((it, i) => {
        if (it.group !== last) {
            last = it.group;
            html += '<div class="phone-target-group">' + escapeHtml(__(it.group === "ext" ? "js.phone.target_group_extensions" : "js.phone.target_group_phonebook")) + "</div>";
        }
        html += '<div class="phone-target-item' + (i === headerTargetIndex ? " selected" : "") + '" data-i="' + i + '" onclick="headerTargetPick(' + i + ')">'
            + "<div><div class=\"phone-target-name\">" + escapeHtml(it.name) + "</div>"
            + (it.sub ? '<div class="phone-target-sub">' + escapeHtml(it.sub) + "</div>" : "") + "</div>"
            + '<div class="phone-target-number">' + escapeHtml(it.number) + "</div></div>";
    });
    box.innerHTML = html;
}

function headerTargetHighlight() {
    document.querySelectorAll("#phone-target-results .phone-target-item").forEach(el => {
        const on = Number(el.getAttribute("data-i")) === headerTargetIndex;
        el.classList.toggle("selected", on);
        if (on) el.scrollIntoView({ block: "nearest" });
    });
}

function headerTargetKeydown(e) {
    const n = headerTargetItems.length;
    if (e.key === "ArrowDown" && n) {
        e.preventDefault(); headerTargetIndex = (headerTargetIndex + 1) % n; headerTargetHighlight();
    } else if (e.key === "ArrowUp" && n) {
        e.preventDefault(); headerTargetIndex = (headerTargetIndex - 1 + n) % n; headerTargetHighlight();
    } else if (e.key === "Enter") {
        e.preventDefault(); headerTargetConfirm();
    } else if (e.key === "Escape") {
        e.preventDefault(); headerTargetClose();
    }
}

function headerTargetPick(i) {
    const it = headerTargetItems[i];
    if (it) headerTargetGo(it.number);
}

// Enter / the button: a typed number is used as it is; a name takes the highlighted match.
function headerTargetConfirm() {
    const typed = document.getElementById("phone-target-input").value.trim();
    if (/^[0-9+*#\s()./-]+$/.test(typed) && typed.replace(/[^0-9]/g, "") !== "") {
        const exact = headerTargetItems.find(it => it.number === typed);
        if (exact || headerTargetIndex < 0 || !headerTargetItems[headerTargetIndex] || headerTargetItems[headerTargetIndex].number.indexOf(typed) === -1) {
            headerTargetGo(typed.replace(/[\s()./-]/g, ""));
            return;
        }
    }
    if (headerTargetIndex >= 0) {
        headerTargetPick(headerTargetIndex);
    } else if (typed) {
        if (window.notify) window.notify.warning(__("js.phone.target_no_results"));
    }
}

function headerTargetGo(number) {
    const mode = headerTargetMode;
    headerTargetClose();
    if (!number) return;
    if (mode === "consult" && typeof headerConsultStart === "function") headerConsultStart(number);
    else headerPhoneTransfer(number);
}

function headerPhoneTransfer(target) {
    if (!target) return;

    // Server-side transfer (AMI Redirect of the caller). It is only a fallback for
    // when SIP signalling gives no answer: it does not check that the target exists,
    // so sending it next to a REFER the PBX rejected used to move the caller to a
    // missing extension and drop the call (no "i" handler in cc-internal).
    const amiTransfer = () => {
        if (window.CAN_USE_AMI_CALL_CONTROL === false) {
            if (window.notify) window.notify.error(__('js.phone.err_transfer'));
            return;
        }
        UIHelper.ccPost('transfer', { to: target })
        .then(data => {
            if (data.success) {
                if (window.notify) window.notify.success(__("js.phone.transferring", target));
            } else {
                if (window.notify) window.notify.error(data.error || __('js.phone.err_transfer'));
            }
        })
        .catch(err => {
            if (window.notify) window.notify.error(__('js.phone.err_transfer_req'));
        });
    };

    if (headerJsSipSession && typeof headerJsSipSession.refer === "function") {
        const sipTarget = String(target).replace(/[\r\n<>@"';\s]/g, "");
        if (!sipTarget) {
            if (window.notify) window.notify.error(__('js.phone.err_transfer'));
            return;
        }
        try {
            const targetUri = "sip:" + sipTarget + "@" + window.location.hostname;
            let settled = false;
            // RFC 3515: a REFER must carry a Contact. JsSIP 3.1.2 does not add one and
            // Asterisk (pjsip evsub) answers "400 Missing Contact header", so every
            // REFER failed and only the server-side transfer used to move the call.
            const contact = headerJsSipSession._contact
                || (headerJsSipUA && headerJsSipUA.contact ? headerJsSipUA.contact.toString() : "");
            headerJsSipSession.refer(targetUri, {
                extraHeaders: contact ? ["Contact: " + contact] : [],
                eventHandlers: {
                    // 202 Accepted only means Asterisk will try: the result comes later
                    // in a NOTIFY (refer_blind_progress), e.g. "404" for a missing target.
                    requestSucceeded: () => {
                        if (settled) return;
                        settled = true;
                        if (window.notify) window.notify.info(__("js.phone.transferring", target));
                    },
                    failed: (e) => {
                        const line = e && e.status_line;
                        const why = line ? (line.status_code + (line.reason_phrase ? " " + line.reason_phrase : "")) : "";
                        if (window.notify) window.notify.error(__('js.phone.err_transfer') + (why ? " (" + why + ")" : ""));
                    },
                    requestFailed: (e) => {
                        if (settled) return;
                        settled = true;
                        if (e && e.response) {
                            // The PBX answered with a final error (e.g. 404: no such
                            // extension). The call stays with this phone: no fallback.
                            const why = e.response.status_code + (e.response.reason_phrase ? " " + e.response.reason_phrase : "");
                            if (window.notify) window.notify.error(__('js.phone.err_transfer') + " (" + why + ")");
                        } else {
                            // No answer at all (timeout, connection error): try the server side.
                            console.warn("JsSIP transfer got no answer (" + (e && e.cause) + "), trying the server-side transfer");
                            amiTransfer();
                        }
                    }
                }
            });
            return;
        } catch (e) {
            console.warn("JsSIP transfer error:", e);
        }
    }

    amiTransfer();
}

// -------------------------------------------------------------------------
// Transfer with consultation, run by the web phone itself: the caller is put
// on hold and a second call goes to the target. When the target does not
// answer, is busy or does not exist, the second call fails and the caller is
// taken back automatically. "Complete" joins the two calls with a REFER that
// carries Replaces (attended transfer, done by Asterisk).
// -------------------------------------------------------------------------
const HEADER_CONSULT_RING_TIMEOUT_MS = 25000;
let headerConsult = null;          // { main, leg, target, answered, completing, timer }
let headerConsultCreating = false; // set while UA.call() fires newRTCSession for the leg

function headerPhonePromptConsult() {
    if (headerConsult) return;
    if (document.getElementById("phoneTargetModal") && typeof headerTargetOpen === "function") {
        headerTargetOpen("consult");
        return;
    }
    const target = prompt(__("js.phone.consult_prompt"));
    if (!target || !target.trim()) return;
    headerConsultStart(target.trim());
}

function headerConsultStart(target) {
    const main = headerJsSipSession;
    const mainEstablished = main && typeof main.isEstablished === "function" ? main.isEstablished() : true;
    if (!main || main.isEnded() || !mainEstablished || !headerJsSipUA || headerConsult) {
        if (window.notify) window.notify.error(__("js.phone.err_consult"));
        return;
    }
    const dial = String(target).replace(/^\+/, "00").replace(/[^0-9*#]/g, "");
    if (!dial) return;

    if (typeof ensureFreshHeaderPhoneTurn === "function") {
        ensureFreshHeaderPhoneTurn();
    }

    // The caller hears music on hold while we talk to the target; abort if hold fails.
    if (!headerIsOnHold) {
        let held = false;
        try { held = main.hold({ useUpdate: true }) !== false; } catch (e) { held = false; }
        if (!held) {
            if (window.notify) window.notify.error(__("js.phone.err_consult"));
            return;
        }
    }

    headerConsult = { main: main, leg: null, target: target, answered: false, completing: false, timer: null, completeTimer: null };
    headerSetConsultUI("ringing");

    const options = {
        mediaConstraints: { audio: getPreferredMicConstraint(), video: false },
        pcConfig: { iceServers: HEADER_PHONE_ICE_SERVERS },
        sessionTimersExpires: 120,
        eventHandlers: {
            peerconnection: (e) => attachPeerConnectionHandlers(e.peerconnection),
            progress: () => {
                if (headerConsult && headerConsult.leg) playRingback();
            },
            confirmed: () => {
                if (!headerConsult) return;
                stopRingback();
                clearTimeout(headerConsult.timer);
                headerConsult.answered = true;
                headerSetConsultUI("talking");
            },
            failed: (e) => {
                // Busy, no answer, no such number, or cancelled by us.
                stopRingback();
                if (headerConsult && headerConsult.leg && typeof headerStopLocalAudioTracks === "function") {
                    headerStopLocalAudioTracks(headerConsult.leg);
                }
                if (!headerConsult || headerConsult.completing) return;
                const cancelledByUs = e && e.originator === "local";
                if (!cancelledByUs && window.notify) {
                    window.notify.warning(__("js.phone.consult_no_answer", headerConsult.target) + (e && e.cause ? " (" + e.cause + ")" : ""));
                }
                headerConsultResumeCaller();
            },
            ended: () => {
                // The target hung up, or the transfer completed.
                if (headerConsult && headerConsult.leg && typeof headerStopLocalAudioTracks === "function") {
                    headerStopLocalAudioTracks(headerConsult.leg);
                }
                if (!headerConsult) return;
                if (headerConsult.completing) return;
                headerConsultResumeCaller();
            }
        }
    };
    try {
        headerConsultCreating = true;
        headerConsult.leg = headerJsSipUA.call("sip:" + dial + "@" + window.location.hostname, options);
    } catch (err) {
        console.warn("Consultation call failed:", err);
        if (window.notify) window.notify.error(__("js.phone.err_consult"));
        headerConsultResumeCaller();
        return;
    } finally {
        headerConsultCreating = false;
    }
    headerConsult.timer = setTimeout(() => {
        if (headerConsult && !headerConsult.answered && headerConsult.leg && !headerConsult.leg.isEnded()) {
            try { headerConsult.leg.terminate(); } catch (e) {}
            if (window.notify) window.notify.warning(__("js.phone.consult_no_answer", headerConsult.target));
        }
    }, HEADER_CONSULT_RING_TIMEOUT_MS);
    if (window.notify) window.notify.info(__("js.phone.consult_started", target));
}
window.headerConsultStart = headerConsultStart;

// "Back to caller": drop the target's leg and take the caller back.
function headerConsultBack() {
    if (!headerConsult) return;
    headerConsult.completing = false;
    clearTimeout(headerConsult.completeTimer);
    headerConsult.completeTimer = null;
    const leg = headerConsult.leg;
    if (leg && !leg.isEnded()) {
        try { leg.terminate(); } catch (e) {}   // its failed/ended handler resumes the caller
    } else {
        headerConsultResumeCaller();
    }
}

function headerConsultResumeCaller() {
    if (!headerConsult) return;
    const main = headerConsult.main;
    const leg = headerConsult.leg;
    clearTimeout(headerConsult.timer);
    clearTimeout(headerConsult.completeTimer);
    stopRingback();
    if (leg && typeof headerStopLocalAudioTracks === "function") {
        headerStopLocalAudioTracks(leg);
    }
    headerConsult = null;
    headerSetConsultUI(null);
    if (main && !main.isEnded()) {
        headerJsSipSession = main;
        headerAttachSessionAudio(main);
        const tryUnhold = (attempt) => {
            if (!main || main.isEnded() || headerConsult) return;
            if (attempt > 0 && typeof main.isOnHold === "function" && !main.isOnHold().local) return;
            let ok = false;
            try { ok = main.unhold({ useUpdate: true }) !== false; } catch (e) {}
            if (!ok && attempt < 6) {
                setTimeout(() => tryUnhold(attempt + 1), 250);
            }
        };
        tryUnhold(0);
    }
}

// "Complete": the caller goes to the target (REFER with Replaces).
function headerConsultComplete() {
    if (!headerConsult || !headerConsult.answered || headerConsult.completing) return;
    const main = headerConsult.main;
    const leg = headerConsult.leg;
    const dialog = leg && leg._dialog && leg._dialog.id;
    if (!main || main.isEnded() || !dialog) {
        if (window.notify) window.notify.error(__("js.phone.err_transfer"));
        return;
    }
    headerConsult.completing = true;
    const completeBtn = document.getElementById("header-consult-complete-btn");
    if (completeBtn) completeBtn.disabled = true;
    // From Asterisk's side (the recipient of Replaces) its local tag is our remote tag.
    const replaces = { request: { call_id: dialog.call_id }, to_tag: dialog.remote_tag, from_tag: dialog.local_tag };
    const contact = main._contact || (headerJsSipUA && headerJsSipUA.contact ? headerJsSipUA.contact.toString() : "");
    const fail = (why) => {
        if (!headerConsult) return;
        clearTimeout(headerConsult.completeTimer);
        headerConsult.completeTimer = null;
        headerConsult.completing = false;
        const btn = document.getElementById("header-consult-complete-btn");
        if (btn) btn.disabled = !headerConsult.answered;
        if (window.notify) window.notify.error(__("js.phone.err_transfer") + (why ? " (" + why + ")" : ""));
    };
    headerConsult.completeTimer = setTimeout(() => {
        if (headerConsult && headerConsult.completing) {
            fail("timeout");
        }
    }, 15000);
    try {
        main.refer(leg.remote_identity.uri.toString(), {
            replaces: replaces,
            extraHeaders: contact ? ["Contact: " + contact] : [],
            eventHandlers: {
                requestFailed: (e) => fail(e && e.response ? e.response.status_code + " " + (e.response.reason_phrase || "") : (e && e.cause)),
                failed: (e) => fail(e && e.status_line ? e.status_line.status_code + " " + (e.status_line.reason_phrase || "") : ""),
                accepted: () => {
                    // NOTIFY "200 OK": the caller is now talking to the target. As a
                    // desk phone does (RFC 5589), we hang up both of our calls ourselves:
                    // Asterisk does not, and the phone stayed in the consultation state.
                    if (headerConsult) {
                        clearTimeout(headerConsult.completeTimer);
                        headerConsult.completeTimer = null;
                    }
                    if (window.notify) window.notify.success(__("js.phone.transferring", headerConsult ? headerConsult.target : ""));
                    headerConsultFinish();
                }
            }
        });
    } catch (e) {
        console.warn("Attended transfer failed:", e);
        fail("");
    }
}

// Attended transfer done: drop both of our calls and go back to the idle phone.
function headerConsultFinish() {
    const c = headerConsult;
    if (!c) return;
    clearTimeout(c.timer);
    clearTimeout(c.completeTimer);
    headerConsult = null;
    [c.leg, c.main].forEach(sess => {
        if (sess && typeof headerStopLocalAudioTracks === "function") {
            headerStopLocalAudioTracks(sess);
        }
        if (sess && !sess.isEnded()) { try { sess.terminate(); } catch (e) {} }
    });
    headerSetConsultUI(null);
    headerJsSipSession = null;
    headerPhoneResetUI();
}

// The caller hung up while we were consulting: the target's leg becomes the call.
function headerConsultOnMainEnded(session) {
    if (!headerConsult || session !== headerConsult.main) return false;
    const leg = headerConsult.leg;
    const completing = headerConsult.completing;
    const answered = headerConsult.answered;
    clearTimeout(headerConsult.timer);
    clearTimeout(headerConsult.completeTimer);
    headerConsult = null;
    headerSetConsultUI(null);
    if (!answered && typeof stopRingback === "function") {
        stopRingback();
    }
    if (completing || !leg || leg.isEnded()) {
        // Transfer done (Asterisk hangs up both legs) or nothing left: normal end.
        if (leg && typeof headerStopLocalAudioTracks === "function") {
            headerStopLocalAudioTracks(leg);
        }
        if (leg && !leg.isEnded()) { try { leg.terminate(); } catch (e) {} }
        headerJsSipSession = null;
        headerPhoneResetUI();
        return true;
    }
    if (window.notify) window.notify.info(__("js.phone.consult_caller_left"));
    headerJsSipSession = leg;
    headerIsOnHold = false;
    updateHoldButtonUI(false);
    // From now on the leg behaves as the call: hanging up, hold/unhold, or its end resets the phone.
    leg.on("hold", () => {
        if (headerJsSipSession === leg) {
            headerIsOnHold = true;
            updateHoldButtonUI(true);
        }
    });
    leg.on("unhold", () => {
        if (headerJsSipSession === leg) {
            headerIsOnHold = false;
            updateHoldButtonUI(false);
        }
    });
    leg.on("ended", () => {
        if (typeof headerStopLocalAudioTracks === "function") headerStopLocalAudioTracks(leg);
        if (headerJsSipSession === leg) headerPhoneResetUI();
    });
    leg.on("failed", () => {
        if (typeof headerStopLocalAudioTracks === "function") headerStopLocalAudioTracks(leg);
        if (headerJsSipSession === leg) headerPhoneResetUI();
    });
    headerPhoneCallStateChanged();
    return true;
}

function headerConsultClear() {
    if (!headerConsult) return;
    clearTimeout(headerConsult.timer);
    clearTimeout(headerConsult.completeTimer);
    const leg = headerConsult.leg;
    headerConsult = null;
    if (leg && typeof headerStopLocalAudioTracks === "function") {
        headerStopLocalAudioTracks(leg);
    }
    if (leg && !leg.isEnded()) { try { leg.terminate(); } catch (e) {} }
    headerSetConsultUI(null);
}

function headerAttachSessionAudio(session) {
    const audioEl = document.getElementById("globalRemoteAudio");
    const pc = session && session.connection;
    if (!audioEl || !pc || typeof pc.getReceivers !== "function") return;
    const tracks = pc.getReceivers().map(r => r.track).filter(t => t && t.kind === "audio");
    if (!tracks.length) return;
    audioEl.srcObject = new MediaStream(tracks);
    audioEl.play().catch(() => {});
}

// state: null (normal call), "ringing" (target not answered yet), "talking".
function headerSetConsultUI(state) {
    const bar = document.getElementById("header-consult-controls");
    if (bar) bar.style.display = state ? "flex" : "none";
    const complete = document.getElementById("header-consult-complete-btn");
    if (complete) complete.disabled = state !== "talking";
    ["header-transfer-btn", "header-consult-btn", "header-hold-btn"].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.style.display = state ? "none" : "";
    });
    headerPhoneCallStateChanged();
}

